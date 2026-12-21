<?php
// KZM broadcast worker. Keeps the existing send_list and Telegram admin menus.
// Install in settings/messagewizwiz.php; existing HTTP/CLI cron stays unchanged.
define('KZM_BROADCAST_CRON', true);
ignore_user_abort(true);
@set_time_limit(55);
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$kzmBcDeadline = microtime(true) + 50;
require_once __DIR__ . '/../config.php';

function kzmBcQuery($sql, $types = '', ...$params) {
    global $connection;
    $stmt = $connection->prepare($sql);
    try {
        if ($types !== '') $stmt->bind_param($types, ...$params);
        $stmt->execute();
        if ($stmt->field_count > 0) return $stmt->get_result();
        return $stmt->affected_rows;
    } finally {
        $stmt->close();
    }
}

function kzmBcOne($sql, $types = '', ...$params) {
    return kzmBcQuery($sql, $types, ...$params)->fetch_assoc();
}

function kzmBcSchema() {
    global $connection;
    // New tables are created automatically only when needed. No ALTER of legacy tables.
    $connection->query("CREATE TABLE IF NOT EXISTS kzm_broadcast_jobs (
        job_id INT NOT NULL PRIMARY KEY,
        started_at BIGINT UNSIGNED NOT NULL,
        finished_at BIGINT UNSIGNED DEFAULT NULL,
        not_before BIGINT UNSIGNED NOT NULL DEFAULT 0,
        start_reported TINYINT NOT NULL DEFAULT 0,
        stop_reason VARCHAR(32) NOT NULL DEFAULT '',
        legacy_offset INT UNSIGNED NOT NULL DEFAULT 0,
        report_attempts INT UNSIGNED NOT NULL DEFAULT 0,
        KEY finished_at (finished_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $connection->query("CREATE TABLE IF NOT EXISTS kzm_broadcast_recipients (
        job_id INT NOT NULL,
        userid BIGINT UNSIGNED NOT NULL,
        status ENUM('pending','sending','sent','blocked','failed','unknown') NOT NULL DEFAULT 'pending',
        attempts INT UNSIGNED NOT NULL DEFAULT 0,
        error_code INT NOT NULL DEFAULT 0,
        user_deleted TINYINT UNSIGNED NOT NULL DEFAULT 0,
        PRIMARY KEY (job_id, userid),
        KEY next_recipient (job_id, status, userid)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Upgrade the previous broadcast table automatically. Legacy business tables
    // are not altered. Existing blocked records retain user_deleted=0.
    $column = kzmBcOne("SELECT COUNT(*) AS n FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='kzm_broadcast_recipients'
          AND COLUMN_NAME='user_deleted'");
    if ((int)($column['n'] ?? 0) === 0) {
        $connection->query("ALTER TABLE kzm_broadcast_recipients
            ADD COLUMN user_deleted TINYINT UNSIGNED NOT NULL DEFAULT 0");
    }
}

function kzmBcCleanup() {
    // Keep individual broadcast outcomes for 7 days.
    $cutoff = time() - 7 * 86400;
    kzmBcQuery("DELETE r FROM kzm_broadcast_recipients r
        JOIN kzm_broadcast_jobs j ON j.job_id=r.job_id
        LEFT JOIN send_list s ON s.id=j.job_id
        WHERE (j.finished_at IS NOT NULL AND j.finished_at<?)
           OR (s.id IS NULL AND j.started_at<? AND j.finished_at IS NULL)", 'ii', $cutoff, $cutoff);
    kzmBcQuery("DELETE j FROM kzm_broadcast_jobs j
        LEFT JOIN send_list s ON s.id=j.job_id
        WHERE (j.finished_at IS NOT NULL AND j.finished_at<?)
           OR (s.id IS NULL AND j.started_at<? AND j.finished_at IS NULL)", 'ii', $cutoff, $cutoff);
}

function kzmBcInitJob($info) {
    global $connection;
    $id = (int)$info['id'];
    $connection->begin_transaction();
    try {
        $job = kzmBcOne("SELECT * FROM kzm_broadcast_jobs WHERE job_id=? FOR UPDATE", 'i', $id);
        if ($job && $job['finished_at'] === null) {
            $connection->commit();
            return $job;
        }
        // Handle a reused send_list ID after a manual reset of that table.
        if ($job) {
            kzmBcQuery("DELETE FROM kzm_broadcast_recipients WHERE job_id=?", 'i', $id);
            kzmBcQuery("DELETE FROM kzm_broadcast_jobs WHERE job_id=?", 'i', $id);
        }
        $oldOffset = max(0, (int)$info['offset']);
        // Old offsets record attempts, not verified deliveries. Never blindly replay them.
        $reason = $oldOffset > 0 ? 'legacy' : '';
        kzmBcQuery("INSERT INTO kzm_broadcast_jobs (job_id,started_at,stop_reason,legacy_offset)
            VALUES (?,?,?,?)", 'iisi', $id, time(), $reason, $oldOffset);
        if ($reason === '') {
            // Fixed audience snapshot. DISTINCT avoids duplicate Telegram IDs.
            kzmBcQuery("INSERT INTO kzm_broadcast_recipients (job_id,userid)
                SELECT DISTINCT ?, CAST(userid AS UNSIGNED) FROM users
                WHERE userid REGEXP '^[0-9]{1,19}$' AND CAST(userid AS UNSIGNED)>0", 'i', $id);
        }
        $job = kzmBcOne("SELECT * FROM kzm_broadcast_jobs WHERE job_id=?", 'i', $id);
        $connection->commit();
        return $job;
    } catch (Throwable $e) {
        $connection->rollback();
        throw $e;
    }
}

function kzmBcCall($method, $params, $deadline) {
    // Leave room to persist the response before the worker exits. Cap throughput
    // below Telegram's shared free-broadcast ceiling; other bot traffic still exists.
    static $lastCall = 0.0;
    $delay = 0.080 - (microtime(true) - $lastCall);
    if ($delay > 0) usleep((int)ceil($delay * 1000000));
    $ms = (int)floor(($deadline - microtime(true) - 0.8) * 1000);
    if ($ms < 1000) return null; // No request attempted.
    $lastCall = microtime(true);
    return bot($method, $params, min(8000, $ms));
}

function kzmBcOutcome($response) {
    if ($response === null) return ['kind'=>'not_attempted','code'=>0,'wait'=>0];
    $meta = $response->kzm_broadcast ?? null;
    $valid = !empty($meta->valid_response);
    $http = (int)($meta->http_code ?? 0);
    $code = (int)($response->error_code ?? ($http ?: 0));
    $description = strtolower((string)($response->description ?? ''));
    if ($valid && $response->ok === true) return ['kind'=>'sent','code'=>0,'wait'=>0];
    // Telegram explicitly rejects flood-limited requests. Retry only after retry_after.
    if (($valid && $code === 429) || ($http === 429 && (int)($meta->curl_errno ?? 0) === 0)) {
        return ['kind'=>'retry','code'=>429,'wait'=>max(1, (int)($response->parameters->retry_after ?? 60)) + 1];
    }
    if ($valid && $code === 401) return ['kind'=>'retry','code'=>401,'wait'=>300];
    // DNS/connect failures with no HTTP response cannot have reached Telegram.
    $errno = (int)($meta->curl_errno ?? 0);
    if ($http === 0 && in_array($errno, [5,6,7], true)) {
        return ['kind'=>'retry','code'=>$errno,'wait'=>60];
    }
    // A timeout, bad/partial response, or upstream server error may have sent
    // the message. Do not retry automatically: Telegram has no send idempotency key.
    if (!$valid || $code >= 500 || $code === 0) return ['kind'=>'unknown','code'=>$code,'wait'=>60];
    if ($valid && $response->ok === false && (int)($response->error_code ?? 0) === 403 &&
        $http === 403 && preg_match('/^(?:forbidden:\s*)?bot was blocked by the user\.?$/i', trim($description))) {
        return ['kind'=>'blocked','code'=>$code,'wait'=>0];
    }
    // Invalid source/content affects the whole campaign, not individual recipients.
    if ($code === 400 && preg_match("/message to forward not found|message can.t be forwarded|protected content|wrong (?:remote )?file identifier|wrong file id|file_id is invalid|file identifier is not specified|message text is empty|message is too long|caption is too long|there is no text in the message/i", $description)) {
        return ['kind'=>'fatal','code'=>$code,'wait'=>0];
    }
    return ['kind'=>'failed','code'=>$code,'wait'=>0];
}

function kzmBcDelay($id, $seconds) {
    kzmBcQuery("UPDATE kzm_broadcast_jobs SET not_before=GREATEST(not_before,?) WHERE job_id=?",
        'ii', time() + max(1, (int)$seconds), $id);
}

function kzmBcStop($id, $reason) {
    kzmBcQuery("UPDATE kzm_broadcast_jobs SET stop_reason=? WHERE job_id=?", 'si', $reason, $id);
}

// Deletions must not cascade into any service/payment/history tables or run on
// a nontransactional users table. Check the actual server schema, not just a dump.
function kzmBcSafeUserDeleteSchema() {
    static $safe = null;
    if ($safe !== null) return $safe;
    $table = kzmBcOne("SELECT ENGINE AS engine FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users'");
    if (strtolower((string)($table['engine'] ?? '')) !== 'innodb') return $safe = false;
    $foreign = kzmBcOne("SELECT COUNT(*) AS n FROM information_schema.REFERENTIAL_CONSTRAINTS
        WHERE UNIQUE_CONSTRAINT_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME='users'
          AND DELETE_RULE IN ('CASCADE','SET NULL','SET DEFAULT')");
    $triggers = kzmBcOne("SELECT COUNT(*) AS n FROM information_schema.TRIGGERS
        WHERE EVENT_OBJECT_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE='users'
          AND EVENT_MANIPULATION='DELETE'");
    return $safe = ($foreign !== null && $triggers !== null &&
        (int)$foreign['n'] === 0 && (int)$triggers['n'] === 0);
}

function kzmBcDeleteBlockedUser($userid, $expectedUserRowId) {
    global $admin;
    // The owner, database admins, and designated receipt support are protected.
    if ((string)$userid === (string)$admin || $expectedUserRowId <= 0) return 0;
    if (!kzmBcSafeUserDeleteSchema()) return 0;
    $settings = kzmBcOne("SELECT value FROM setting WHERE type='BOT_STATES' LIMIT 1");
    $state = json_decode((string)($settings['value'] ?? ''), true);
    if (!is_array($state)) return 0; // Cannot safely determine the support role.
    if ((string)($state['receiptSupportId'] ?? $admin) === (string)$userid) return 0;
    // Lock matching user rows only for the short DB transaction, not during the
    // Telegram request. If the account was recreated while sending, do not delete it.
    $rows = kzmBcQuery("SELECT id,isAdmin FROM users WHERE userid=? FOR UPDATE", 's', $userid);
    $latestId = 0;
    while ($row = $rows->fetch_assoc()) {
        if ((int)$row['isAdmin'] !== 0) return 0;
        $latestId = max($latestId, (int)$row['id']);
    }
    if ($latestId !== (int)$expectedUserRowId) return 0;
    // Deliberate hard deletion authorized by the owner. Never delete orders,
    // transactions, payment logs, services, or the user's Marzban account.
    $deleted = kzmBcQuery("DELETE FROM users WHERE userid=? AND isAdmin=0 AND id<=?",
        'si', $userid, $latestId);
    return $deleted > 0 ? 1 : 0; // Count accounts, not duplicate rows.
}

function kzmBcFinishRecipient($id, $userid, $status, $code, $wait = 0, $stopReason = '', $expectedUserRowId = 0) {
    global $connection;
    $connection->begin_transaction();
    try {
        $changed = kzmBcQuery("UPDATE kzm_broadcast_recipients SET status=?,error_code=?
            WHERE job_id=? AND userid=? AND status='sending'", 'siis', $status, $code, $id, $userid);
        if ($changed !== 1) throw new RuntimeException('Unexpected broadcast recipient state');
        if ($status === 'blocked' && $code === 403 && $expectedUserRowId > 0) {
            // The claim result, account removal and deletion count commit together.
            // If deletion is prohibited or a normal SQL error occurs, record blocked
            // without claiming removal. A deadlock/connection failure rolls back all.
            $connection->query("SAVEPOINT kzm_bc_delete");
            try {
                if (kzmBcDeleteBlockedUser($userid, $expectedUserRowId) === 1) {
                    kzmBcQuery("UPDATE kzm_broadcast_recipients SET user_deleted=1
                        WHERE job_id=? AND userid=? AND status='blocked'", 'is', $id, $userid);
                }
            } catch (Throwable $e) {
                $connection->query("ROLLBACK TO SAVEPOINT kzm_bc_delete");
                error_log('KZM broadcast: blocked account could not be deleted; job ' . $id);
            }
            $connection->query("RELEASE SAVEPOINT kzm_bc_delete");
        }
        // Legacy offset remains a count of terminal results, not a cursor.
        if ($status !== 'pending') {
            kzmBcQuery("UPDATE send_list SET `offset`=`offset`+1 WHERE id=?", 'i', $id);
        }
        // Commit retry/stop decisions atomically with the recipient result.
        if ($wait > 0) kzmBcDelay($id, $wait);
        if ($stopReason !== '') kzmBcStop($id, $stopReason);
        $connection->commit();
    } catch (Throwable $e) {
        $connection->rollback();
        throw $e;
    }
}

function kzmBcRecover($id) {
    global $connection;
    // Under the exclusive worker lock, any leftover 'sending' is an interrupted
    // request. Never resend it blindly, and count it as delivery unknown.
    $connection->begin_transaction();
    try {
        $n = kzmBcQuery("UPDATE kzm_broadcast_recipients SET status='unknown',error_code=0
            WHERE job_id=? AND status='sending'", 'i', $id);
        if ($n > 0) kzmBcQuery("UPDATE send_list SET `offset`=`offset`+? WHERE id=?", 'ii', $n, $id);
        $connection->commit();
    } catch (Throwable $e) {
        $connection->rollback();
        throw $e;
    }
}

function kzmBcCounts($id) {
    $counts = ['pending'=>0,'sending'=>0,'sent'=>0,'blocked'=>0,'failed'=>0,'unknown'=>0];
    $result = kzmBcQuery("SELECT status,COUNT(*) AS n FROM kzm_broadcast_recipients
        WHERE job_id=? GROUP BY status", 'i', $id);
    while ($row = $result->fetch_assoc()) $counts[$row['status']] = (int)$row['n'];
    return $counts;
}

function kzmBcRequest($info, $userid) {
    global $buttonValues;
    $type = $info['type'];
    if ($type === 'forwardall') {
        return ['forwardMessage', [
            'chat_id'=>$userid, 'from_chat_id'=>$info['chat_id'], 'message_id'=>$info['message_id']
        ]];
    }
    $params = ['chat_id'=>$userid, 'reply_markup'=>json_encode(['inline_keyboard'=>[
        [['text'=>$buttonValues['start_bot'], 'callback_data'=>'mainMenu']]
    ]], JSON_UNESCAPED_UNICODE)];
    if ($type === 'text') {
        $params['text'] = (string)$info['text'];
        return ['sendMessage', $params];
    }
    $map = [
        'music'=>['sendAudio','audio'], 'voice'=>['sendVoice','voice'],
        'video'=>['sendVideo','video'], 'document'=>['sendDocument','document'],
        'photo'=>['sendPhoto','photo']
    ];
    [$method, $field] = $map[$type] ?? $map['document'];
    $params[$field] = $info['file_id'];
    $params['caption'] = (string)($info['text'] ?? '');
    return [$method, $params];
}

function kzmBcReport($info, $job, $counts, $deadline) {
    global $admin, $connection;
    $id = (int)$info['id'];
    $label = $info['type'] === 'forwardall' ? 'فوروارد همگانی' : 'ارسال پیام همگانی';
    $reason = $job['stop_reason'];
    $total = array_sum($counts);
    $elapsed = max(0, time() - (int)$job['started_at']);
    $deleted = kzmBcOne("SELECT COUNT(*) AS n FROM kzm_broadcast_recipients
        WHERE job_id=? AND status='blocked' AND user_deleted=1", 'i', $id);
    $deletedCount = (int)($deleted['n'] ?? 0);
    $blockedKept = max(0, $counts['blocked'] - $deletedCount);
    if ($reason === 'legacy') {
        $message = "⚠️ عملیات قدیمی {$label} متوقف شد.\n"
            . "تعداد تلاش‌های ثبت‌شده نسخه قبلی: {$job['legacy_offset']}\n"
            . "نتیجه ارسال‌های قبلی قابل تأیید نیست. برای جلوگیری از ارسال تکراری، ادامه خودکار انجام نشد.";
    } else {
        $message = ($reason === '' ? "✅ عملیات {$label} به پایان رسید" : "⚠️ عملیات {$label} متوقف شد")
            . "\n\n👥 تعداد مخاطبان: {$total}"
            . "\n🟢 پذیرفته شده توسط تلگرام: {$counts['sent']}"
            . "\n🚫 ربات مسدود شده: {$counts['blocked']}"
            . "\n🗑 کاربران بلاک‌کننده حذف‌شده: {$deletedCount}"
            . "\n🛡 کاربران بلاک‌کننده حذف‌نشده: {$blockedKept}"
            . "\n🔴 ارسال ناموفق: {$counts['failed']}"
            . "\n❔ نتیجه نامشخص: {$counts['unknown']}"
            . "\n⏸ ارسال نشده: {$counts['pending']}"
            . "\n⏱ مدت عملیات (ثانیه): {$elapsed}";
        if ($reason !== '') $message .= "\n\nخطا در پیام یا فایل مبدا؛ ارسال به باقی مخاطبان متوقف شد.";
        if ($counts['unknown'] > 0) $message .= "\nموارد نامشخص برای جلوگیری از ارسال تکراری، دوباره ارسال نمی‌شوند.";
    }
    $result = kzmBcOutcome(kzmBcCall('sendMessage', ['chat_id'=>$admin,'text'=>$message], $deadline));
    if ($result['kind'] === 'not_attempted') return;
    if ($result['kind'] === 'retry') {
        kzmBcDelay($id, $result['wait']);
        return;
    }
    if ($result['kind'] === 'unknown' && (int)$job['report_attempts'] < 2) {
        kzmBcQuery("UPDATE kzm_broadcast_jobs SET report_attempts=report_attempts+1 WHERE job_id=?", 'i', $id);
        kzmBcDelay($id, 60);
        return;
    }
    if ($result['kind'] !== 'sent') error_log('KZM broadcast: owner report unavailable for job ' . $id);
    // Keep diagnostic rows for seven days. The admin menu is free for a new job.
    $connection->begin_transaction();
    try {
        kzmBcQuery("UPDATE kzm_broadcast_jobs SET finished_at=? WHERE job_id=?", 'ii', time(), $id);
        kzmBcQuery("DELETE FROM send_list WHERE id=? AND state=1", 'i', $id);
        $connection->commit();
    } catch (Throwable $e) {
        $connection->rollback();
        throw $e;
    }
}

function kzmBcWork($deadline) {
    $info = kzmBcOne("SELECT * FROM send_list WHERE state=1 ORDER BY id LIMIT 1");
    if (!$info) {
        // Hourly cleanup even when no campaign is running. Do not create tables
        // merely because an idle cron ran before the first campaign.
        if ((int)date('i') === 0) {
            $tables = kzmBcOne("SELECT COUNT(*) AS n FROM information_schema.tables
                WHERE table_schema=DATABASE() AND table_name IN ('kzm_broadcast_jobs','kzm_broadcast_recipients')");
            if ((int)($tables['n'] ?? 0) === 2) kzmBcCleanup();
        }
        return;
    }
    kzmBcSchema();
    kzmBcCleanup();
    $id = (int)$info['id'];
    $job = kzmBcInitJob($info);
    kzmBcRecover($id);
    if ((int)$job['not_before'] > time()) return;
    if ($job['stop_reason'] === '' && !(int)$job['start_reported']) {
        $total = array_sum(kzmBcCounts($id));
        $label = $info['type'] === 'forwardall' ? 'فوروارد همگانی' : 'ارسال پیام همگانی';
        $start = kzmBcOutcome(kzmBcCall('sendMessage', [
            'chat_id'=>$GLOBALS['admin'], 'text'=>"🚀 عملیات {$label} شروع شد.\n👥 تعداد مخاطبان: {$total}"
        ], $deadline));
        if ($start['kind'] === 'not_attempted') return;
        if ($start['kind'] === 'retry') {
            kzmBcDelay($id, $start['wait']);
            return;
        }
        kzmBcQuery("UPDATE kzm_broadcast_jobs SET start_reported=1 WHERE job_id=?", 'i', $id);
        if ($start['kind'] === 'unknown') {
            kzmBcDelay($id, 60);
            return;
        }
    }

    if ($job['stop_reason'] === '') {
        // Stable key-based queue: no OFFSET, no per-run changes to the audience.
        $pending = kzmBcQuery("SELECT userid FROM kzm_broadcast_recipients
            WHERE job_id=? AND status='pending' ORDER BY userid LIMIT 300", 'i', $id);
        while ($row = $pending->fetch_assoc()) {
            if ($deadline - microtime(true) < 2) break;
            $userid = (string)$row['userid'];
            // If the user was removed after the snapshot, skip without messaging.
            $exists = kzmBcOne("SELECT MAX(id) AS user_row_id FROM users WHERE userid=?", 's', $userid);
            $userRowId = (int)($exists['user_row_id'] ?? 0);
            if ($userRowId <= 0) {
                // A snapshot entry that no longer exists must not be sent.
                $claim = kzmBcQuery("UPDATE kzm_broadcast_recipients r JOIN send_list s ON s.id=r.job_id
                    SET r.status='sending',r.attempts=r.attempts+1
                    WHERE r.job_id=? AND r.userid=? AND r.status='pending' AND s.state=1", 'is', $id, $userid);
                if ($claim !== 1) return;
                kzmBcFinishRecipient($id, $userid, 'failed', 0);
                continue;
            }
            [$method, $params] = kzmBcRequest($info, $userid);
            // Persist the claim before sending. A crash after Telegram accepts the
            // request cannot cause an automatic duplicate on the next cron run.
            $claim = kzmBcQuery("UPDATE kzm_broadcast_recipients r JOIN send_list s ON s.id=r.job_id
                SET r.status='sending',r.attempts=r.attempts+1
                WHERE r.job_id=? AND r.userid=? AND r.status='pending' AND s.state=1", 'is', $id, $userid);
            if ($claim !== 1) return;
            $outcome = kzmBcOutcome(kzmBcCall($method, $params, $deadline));
            $kind = $outcome['kind'];
            if ($kind === 'not_attempted' || $kind === 'retry') {
                kzmBcFinishRecipient($id, $userid, 'pending', $outcome['code'], $outcome['wait']);
                return;
            }
            kzmBcFinishRecipient($id, $userid, $kind === 'fatal' ? 'failed' : $kind,
                $outcome['code'], $outcome['wait'], $kind === 'fatal' ? 'invalid_source' : '', $userRowId);
            if ($kind === 'fatal') break;
            if ($kind === 'unknown') return; // Do not turn a network outage into hundreds of unknown results.
        }
    }
    $job = kzmBcOne("SELECT * FROM kzm_broadcast_jobs WHERE job_id=?", 'i', $id);
    if (!kzmBcOne("SELECT 1 AS found FROM send_list WHERE id=? AND state=1", 'i', $id)) return;
    $counts = kzmBcCounts($id);
    if ($job['stop_reason'] !== '' || ($counts['pending'] === 0 && $counts['sending'] === 0)) {
        kzmBcReport($info, $job, $counts, $deadline);
    }
}

function kzmBcRefreshRates($deadline) {
    // Preserve the original hourly price refresh, independently of message dispatch.
    // A failed rate lookup never overwrites the existing prices or blocks the queue.
    $remainingMs = (int)(($deadline - microtime(true) - 0.5) * 1000);
    if ($remainingMs < 1200) return;
    $row = kzmBcOne("SELECT value FROM setting WHERE type='BOT_STATES' LIMIT 1");
    if (!$row) return;
    $state = json_decode($row['value'], true);
    if (!is_array($state) || (int)($state['rateLimit'] ?? 0) >= time()) return;
    $ch = curl_init('https://api.pooleno.ir/v1/currency/short-name/trx?type=buy');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER=>true, CURLOPT_CONNECTTIMEOUT_MS=>1000,
        CURLOPT_TIMEOUT_MS=>min(3000, $remainingMs), CURLOPT_NOSIGNAL=>true,
        CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2
    ]);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code !== 200 || !is_string($raw)) return;
    $rate = json_decode($raw, true);
    if (!is_array($rate) || !is_numeric($rate['priceUsdt'] ?? null) || !is_numeric($rate['priceFiat'] ?? null)) return;
    $usd = round((float)$rate['priceUsdt'], 2);
    $trx = round((float)$rate['priceFiat'] / 10, 2);
    if (!is_finite($usd) || !is_finite($trx) || $usd <= 0 || $trx <= 0) return;
    // Read-modify-write only these three keys, without overwriting other settings.
    kzmBcQuery("UPDATE setting SET value=JSON_SET(value,'$.USDRate',?,'$.TRXRate',?,'$.rateLimit',?)
        WHERE type='BOT_STATES' AND JSON_VALID(value)", 'ddi', $usd, $trx, time()+3600);
}

$kzmBcLock = 'kzm_bc_' . substr(hash('sha256', (string)$dbName), 0, 48);
$kzmBcLocked = false;
try {
    // A MySQL named lock is shared by HTTP and CLI workers and automatically
    // released if the connection dies. Never run two broadcast workers at once.
    $connection->query("SET SESSION innodb_lock_wait_timeout=3");
    $connection->query("SET SESSION lock_wait_timeout=3");
    $lockRow = kzmBcOne("SELECT GET_LOCK(?,0) AS acquired", 's', $kzmBcLock);
    $kzmBcLocked = (int)($lockRow['acquired'] ?? 0) === 1;
    if ($kzmBcLocked) {
        try {
            kzmBcWork($kzmBcDeadline - 4);
        } catch (Throwable $e) {
            error_log('KZM broadcast worker failed: ' . $e->getMessage());
            http_response_code(500);
        }
        try {
            kzmBcRefreshRates($kzmBcDeadline);
        } catch (Throwable $e) {
            error_log('KZM currency refresh failed: ' . $e->getMessage());
        }
    }
} catch (Throwable $e) {
    error_log('KZM broadcast lock failed: ' . $e->getMessage());
    http_response_code(500);
} finally {
    if ($kzmBcLocked) {
        try { kzmBcOne("SELECT RELEASE_LOCK(?) AS released", 's', $kzmBcLock); }
        catch (Throwable $e) { error_log('KZM broadcast lock release failed'); }
    }
}
