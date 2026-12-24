<?php
/**
 * KZM automatic card receipt approvals and daily revenue report.
 * Uses ONLY the existing rewardReport.php cron (every minute).
 * No HTTP input is accepted as an approval, user ID, or callback.
 */

// Same direct-host HTTPS policy as the existing warnusers worker.
// A forged curl User-Agent or forwarded header is not sufficient.
function kzmAutoSelfOrigin(array $request): bool {
    if (($request['REQUEST_METHOD']??'')!=='GET' || ($request['QUERY_STRING']??'')!=='') return false;
    if (!in_array(strtolower((string)($request['HTTPS']??'')),['on','1'],true)) return false;
    if (!preg_match('~^curl/[0-9]+(?:\.[0-9]+)+$~D',(string)($request['HTTP_USER_AGENT']??''))) return false;
    foreach (['HTTP_FORWARDED','HTTP_X_FORWARDED_FOR','HTTP_X_FORWARDED_HOST','HTTP_X_FORWARDED_PROTO',
              'HTTP_X_REAL_IP','HTTP_CF_CONNECTING_IP','HTTP_TRUE_CLIENT_IP','HTTP_VIA','HTTP_X_PROXYUSER_IP',
              'HTTP_X_CLIENT_IP','HTTP_X_CLUSTER_CLIENT_IP'] as $header) {
        if (isset($request[$header])) return false;
    }
    $remote=$request['REMOTE_ADDR']??''; $local=$request['SERVER_ADDR']??'';
    $flags=defined('FILTER_FLAG_GLOBAL_RANGE')?FILTER_FLAG_GLOBAL_RANGE:(FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE);
    if (!filter_var($remote,FILTER_VALIDATE_IP,$flags)||!filter_var($local,FILTER_VALIDATE_IP,$flags)) return false;
    $r=inet_pton($remote); $l=inet_pton($local);
    if ($r===false||$l===false||$r!==$l) return false;
    if (strlen($r)===16 && substr($r,0,12)===str_repeat("\0",10)."\xff\xff") return false;
    if (strlen($r)===4 && ord($r[0])===100 && (ord($r[1])&192)===64) return false;
    return true;
}
if (PHP_SAPI!=='cli') {
    header('Cache-Control: no-store, private');
    if (!kzmAutoSelfOrigin($_SERVER)) { http_response_code(403); exit('Forbidden: local cron only'); }
    ini_set('display_errors','0');
    if (function_exists('ignore_user_abort')) ignore_user_abort(true);
    if (function_exists('set_time_limit')) @set_time_limit(120);
}

function kzmAutoMinutes(array $state): int {
    $n=filter_var($state['cartToCartAutoAcceptTime']??10,FILTER_VALIDATE_INT);
    return ($n!==false && $n>=1 && $n<=10080)?$n:10;
}
function kzmAutoState(): array {
    $rows=kzmRRows("SELECT value FROM setting WHERE type='BOT_STATES' ORDER BY id DESC LIMIT 1");
    $v=json_decode($rows[0]['value']??'',true);
    return is_array($v)?$v:[];
}
function kzmAutoHandler(array $p): ?string {
    // Web receipts need a real bank check; no timer-based approval.
    if(preg_match('/^mw[a-f0-9]{24}$/D',(string)($p['hash_id']??''))) return null;
    switch ((string)($p['type']??'')) {
        case 'INCREASE_WALLET': return 'kzmApproveWallet';
        case 'BUY_SUB': return ((int)($p['volume']??0)>0 || (int)($p['day']??0)>0)?'kzmApproveCustom':'kzmApproveBuy';
        case 'RENEW_SCONFIG': return 'kzmApproveBuy';
        case 'RENEW_ACCOUNT': return 'kzmApproveRenew';
    }
    if (preg_match('/^INCREASE_DAY_[0-9]+_[0-9]+$/D',(string)($p['type']??''))) return 'kzmApproveDay';
    if (preg_match('/^INCREASE_VOLUME_[0-9]+_[0-9]+$/D',(string)($p['type']??''))) return 'kzmApproveVolume';
    return null;
}
function kzmAutoEligibleFor(array $p,array $u,array $state,int $now): bool {
    $scope=(string)($state['cartToCartAutoAcceptType']??'2');
    $agent=(int)($u['is_agent']??0)===1;
    return ($state['cartToCartAutoAcceptState']??'off')==='on'
        && in_array($scope,['0','1','2'],true)
        && ($scope==='2'||($scope==='0'&&$agent)||($scope==='1'&&!$agent))
        && ($p['state']??'')==='have_sent'
        && (int)($p['receipt_sent_at']??0)>0
        && (int)$p['receipt_sent_at']<=$now-kzmAutoMinutes($state)*60
        && preg_match('/^[1-9][0-9]{0,18}$/D',(string)($p['chat_id']??''))
        && preg_match('/^[1-9][0-9]{0,18}$/D',(string)($p['message_id']??''))
        && kzmAutoHandler($p)!==null;
}
// Called inside the same transaction that locks pays and the customer's wallet.
function kzmAutoEligible(array $p,array $u): bool {
    return kzmAutoEligibleFor($p,$u,kzmAutoState(),time())
        && !kzmRRows('SELECT pay_id FROM kzm_auto_receipt_events WHERE pay_id=?','i',(int)$p['id']);
}

function kzmAutoEnsureSchema(): void {
    global $connection;
    $connection->query("CREATE TABLE IF NOT EXISTS kzm_auto_receipt_events (
        pay_id INT NOT NULL PRIMARY KEY,
        source_chat VARCHAR(40) NOT NULL,
        source_message VARCHAR(40) NOT NULL,
        photo_file VARCHAR(512) NULL,
        outcome VARCHAR(32) NOT NULL DEFAULT 'processing',
        report_text TEXT NULL,
        delivery_json TEXT NULL,
        receipt_marked TINYINT NOT NULL DEFAULT 0,
        attempts INT NOT NULL DEFAULT 0,
        next_attempt BIGINT NOT NULL DEFAULT 0,
        completed TINYINT NOT NULL DEFAULT 0,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY pending_notices (completed,next_attempt)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $rows=kzmRRows("SELECT ENGINE AS e FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='kzm_auto_receipt_events'");
    if (strtoupper($rows[0]['e']??'')!=='INNODB') throw new RuntimeException('Automatic receipt event table must be InnoDB');
}
function kzmAutoCreateEvent(array $p): void {
    // Capture the original receipt before the existing payment log is changed to 'reserved'.
    $rows=kzmRRows('SELECT detail FROM kzm_payment_log WHERE pay_id=?','i',(int)$p['id']);
    $meta=json_decode($rows[0]['detail']??'',true);
    $file=is_array($meta)?($meta['receipt_file_id']??null):null;
    if (!is_string($file)||strlen($file)>512) $file=null;
    $s=kzmSql("INSERT INTO kzm_auto_receipt_events (pay_id,source_chat,source_message,photo_file)
        VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE source_chat=VALUES(source_chat),
        source_message=VALUES(source_message),photo_file=COALESCE(VALUES(photo_file),photo_file),
        outcome='processing',report_text=NULL,delivery_json=NULL,receipt_marked=0,attempts=0,next_attempt=0,completed=0",
        'isss',(int)$p['id'],(string)$p['chat_id'],(string)$p['message_id'],$file);
    $s->close();
}
function kzmAutoOutcome(int $id,string $outcome): void {
    $s=kzmSql('UPDATE kzm_auto_receipt_events SET outcome=?,next_attempt=0 WHERE pay_id=?','si',$outcome,$id);
    $changed=$s->affected_rows;$s->close();
    if ($changed!==1) throw new RuntimeException('Automatic receipt outcome was not recorded');
}
function kzmAutoSetReport(int $id,string $report): void {
    $s=kzmSql('UPDATE kzm_auto_receipt_events SET report_text=? WHERE pay_id=?','si',$report,$id);$s->close();
}
// While the DB scheduler lock is held, no previous auto worker can still own its
// claim. A hard-killed PHP request must be reviewed, never blindly retried.
function kzmAutoRecover(): void {
    global $connection;
    $connection->begin_transaction();
    try {
        $rows=kzmRRows("SELECT e.pay_id,p.state FROM kzm_auto_receipt_events e JOIN pays p ON p.id=e.pay_id WHERE e.outcome='processing' FOR UPDATE");
        foreach ($rows as $row) {
            $id=(int)$row['pay_id'];
            if ($row['state']==='processing') {
                $s=kzmSql("UPDATE pays SET state='review_required' WHERE id=? AND state='processing'",'i',$id);$s->close();
                $s=kzmSql("UPDATE kzm_payment_log SET stage='review_required' WHERE pay_id=?",'i',$id);$s->close();
            }
            kzmAutoOutcome($id,'review_required');
        }
        $connection->commit();
    } catch (Throwable $e) { $connection->rollback(); throw $e; }
}

function kzmAutoEscape($x): string {return htmlspecialchars((string)$x,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function kzmAutoFallbackReport(array $e): string {
    $p=kzmRRows('SELECT * FROM pays WHERE id=?','i',(int)$e['pay_id'])[0]??[];
    $u=kzmRRows('SELECT name,username,phone,wallet FROM users WHERE userid=?','s',(string)($p['user_id']??''))[0]??[];
    $l=kzmRRows('SELECT wallet_before,detail FROM kzm_payment_log WHERE pay_id=?','i',(int)$e['pay_id'])[0]??[];
    $ok=$e['outcome']==='approved';
    $type=(string)($p['type']??'');
    $kind=['BUY_SUB'=>'خرید سرویس','RENEW_ACCOUNT'=>'تمدید سرویس','RENEW_SCONFIG'=>'تمدید سرویس','INCREASE_WALLET'=>'شارژ کیف پول'][$type]??(strpos($type,'INCREASE_DAY_')===0?'افزایش مدت':'افزایش حجم');
    $lines=[
        $ok?'⚠️ <b>رسید به‌صورت خودکار تأیید شد</b>':'⚠️ <b>خطای تأیید خودکار رسید؛ نیازمند بررسی مدیریت</b>',
        $ok?'🟢 وضعیت: تکمیل شده':'🔴 وضعیت: نامطمئن؛ پرداخت یا تأیید مجدد انجام نشود',
        '🛒 نوع سفارش: '.kzmAutoEscape($kind),
        '💳 مبلغ: '.number_format((int)($p['price']??0)).' تومان',
        '👤 نام: <b>'.kzmAutoEscape(kzmRDisplayName($u['name']??'ثبت نشده',80)).'</b>',
        '▫️ نام کاربری: '.kzmAutoEscape($u['username']??'ثبت نشده'),
        '🆔 آیدی عددی: <code>'.kzmAutoEscape($p['user_id']??'').'</code>',
        '📱 شماره تماس: '.kzmAutoEscape($u['phone']??'ثبت نشده'),
        '👛 موجودی قبل: '.number_format((int)($l['wallet_before']??0)).' تومان',
        '💵 موجودی فعلی: '.number_format((int)($u['wallet']??0)).' تومان',
        '🔖 شناسه پرداخت: <code>'.kzmAutoEscape($p['hash_id']??$e['pay_id']).'</code>',
        '🕒 زمان ارسال رسید: '.date('Y-m-d H:i:s',(int)($p['receipt_sent_at']??0)),
        '⌛ مدت انتظار: '.max(0,(int)floor((strtotime($e['created_at']??'now')-(int)($p['receipt_sent_at']??0))/60)).' دقیقه',
        '🤖 انجام‌دهنده: سیستم خودکار، بدون بررسی بانکی',
    ];
    $planId=(int)($p['plan_id']??0);
    $orderId=$type==='RENEW_ACCOUNT'?$planId:0;
    if (preg_match('/^INCREASE_(DAY|VOLUME)_([0-9]+)_([0-9]+)$/D',$type,$m)) {
        $orderId=(int)$m[2];
        $table=$m[1]==='DAY'?'increase_day':'increase_plan';
        $extra=kzmRRows("SELECT volume FROM ".$table." WHERE id=?",'i',(int)$m[3])[0]??[];
        if (isset($extra['volume'])) $lines[]='📦 مقدار افزایشی: '.kzmAutoEscape($extra['volume']).($m[1]==='DAY'?' روز':' گیگابایت');
    }
    if ($orderId>0) {
        $order=kzmRRows('SELECT remark,fileid FROM orders_list WHERE id=?','i',$orderId)[0]??[];
        if ($order) {
            $lines[]='🔗 نام سرویس: '.kzmAutoEscape($order['remark']);
            $planId=(int)$order['fileid'];
        } else $planId=0;
    }
    if ($type==='RENEW_SCONFIG') {
        $desc=json_decode($p['description']??'',true);
        if (!empty($desc['remark'])) $lines[]='🔗 نام سرویس: '.kzmAutoEscape($desc['remark']);
    }
    if ($planId>0 && $type!=='INCREASE_WALLET') {
        $plan=kzmRRows('SELECT title,volume,days FROM server_plans WHERE id=?','i',$planId)[0]??[];
        if ($plan) {
            $lines[]='💎 پلن: '.kzmAutoEscape($plan['title']);
            if ($type==='BUY_SUB'||$type==='RENEW_ACCOUNT'||$type==='RENEW_SCONFIG') {
                $lines[]='📶 حجم: '.kzmAutoEscape($type==='BUY_SUB'&&(int)$p['volume']>0?$p['volume']:$plan['volume']).' GB';
                $lines[]='⏱ مدت: '.kzmAutoEscape($type==='BUY_SUB'&&(int)$p['day']>0?$p['day']:$plan['days']).' روز';
            }
        }
    }
    if (!empty($p['agent_count'])) $lines[]='🔢 تعداد: '.(int)$p['agent_count'];
    if(!$ok && preg_match_all('/^stopped_phase=([a-z0-9_]+)(?:; failure=([A-Za-z0-9 _.=|:-]{1,180}))?$/m',(string)($l['detail']??''),$matches,PREG_SET_ORDER)){
        $last=end($matches);
        $lines[]='مرحله: '.kzmAutoEscape($last[1]);
        if(!empty($last[2]))$lines[]='خطا: '.kzmAutoEscape($last[2]);
    }
    return implode("\n",$lines);
}
function kzmAutoRevenueChannelId(array $state): string {
    $id=trim((string)($state['rewardChannel']??''));
    // Full receipts contain personal payment data. Require a channel ID;
    // kzmAutoPrivateChannel verifies the channel is private before delivery.
    return preg_match('/^-100[0-9]{5,16}$/D',$id)?$id:'';
}
function kzmAutoSyncRevenueTarget(array $targets,array $state): array {
    $channel=kzmAutoRevenueChannelId($state);
    // Migrate queued notifications away from any previously stored backup
    // channel. Preserve the progress of the owner/admin and current channel.
    foreach ($targets as $id=>$target) {
        if ((!empty($target['channel']) || strpos((string)$id,'-')===0) && (string)$id!==$channel) unset($targets[$id]);
    }
    if ($channel!=='' && !isset($targets[$channel])) {
        $targets[$channel]=['photo'=>0,'report'=>false,'channel'=>true];
    }
    if ($channel!=='') $targets[$channel]['channel']=true;
    return $targets;
}
function kzmAutoRecipients(array $state): array {
    global $admin;
    $targets=[];
    foreach (array_merge([(string)$admin,(string)($state['receiptSupportId']??'')],array_column(kzmRRows('SELECT DISTINCT userid FROM users WHERE isAdmin=1'),'userid')) as $id) {
        $id=(string)$id;
        if (preg_match('/^[1-9][0-9]{0,18}$/D',$id)) $targets[$id]=['photo'=>0,'report'=>false,'channel'=>false];
    }
    return kzmAutoSyncRevenueTarget($targets,$state);
}
function kzmAutoSaveDelivery(int $id,array $targets): void {
    $s=kzmSql('UPDATE kzm_auto_receipt_events SET delivery_json=? WHERE pay_id=?','si',json_encode($targets,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$id);$s->close();
}
function kzmAutoPrivateChannel(string $id): bool {
    static $verified=[];
    if (isset($verified[$id])) return $verified[$id];
    $r=bot('getChat',['chat_id'=>$id]);
    $c=$r->result??null;
    return $verified[$id]=(!empty($r->ok) && ($c->type??'')==='channel' &&
        (string)($c->id??'')===$id && empty($c->username) && empty($c->active_usernames));
}
function kzmAutoDeliver(array $event,float $deadline): void {
    $id=(int)$event['pay_id']; $report=$event['report_text']?:kzmAutoFallbackReport($event);
    // Keep an immutable fallback message for retries, even if a wallet later changes.
    if (!$event['report_text']) kzmAutoSetReport($id,$report);
    $state=kzmAutoState();
    $previousTargets=json_decode($event['delivery_json']??'',true);
    $targets=is_array($previousTargets)&&$previousTargets
        ? kzmAutoSyncRevenueTarget($previousTargets,$state)
        : kzmAutoRecipients($state);
    // Remove any stale backup-channel warning from saved, still-pending reports.
    $oldReport=$report;
    $report=str_replace(["\n⚠️ کانال خصوصی بکاپ معتبر در تنظیمات پنل پیدا نشد.",
        "\n⚠️ آیدی کانال خصوصی گزارش درآمد در تنظیمات ربات وارد نشده است."],'',$report);
    if (kzmAutoRevenueChannelId($state)==='') {
        $report.="\n⚠️ آیدی کانال خصوصی گزارش درآمد در تنظیمات ربات وارد نشده است.";
    }
    if ($report!==$oldReport) kzmAutoSetReport($id,$report);
    if ($targets!==$previousTargets) kzmAutoSaveDelivery($id,$targets);
    // Disable original approve/reject buttons after the auto outcome is known.
    if (!(int)$event['receipt_marked'] && microtime(true)<$deadline) {
        $label=$event['outcome']==='approved'?'🤖 تأیید خودکار شد':'⚠️ نیازمند بررسی';
        $r=bot('editMessageReplyMarkup',[
            'chat_id'=>$event['source_chat'],'message_id'=>$event['source_message'],
            'reply_markup'=>json_encode(['inline_keyboard'=>[[['text'=>$label,'callback_data'=>'dontsendanymore']]]],JSON_UNESCAPED_UNICODE)
        ]);
        if (!empty($r->ok) || stripos((string)($r->description??''),'message is not modified')!==false) {
            $s=kzmSql('UPDATE kzm_auto_receipt_events SET receipt_marked=1 WHERE pay_id=?','i',$id);$s->close();
        }
    }
    $attempted=false;
    foreach ($targets as $chat=>&$target) {
        if (microtime(true)>=$deadline) break;
        if (!empty($target['photo'])&&!empty($target['report'])) continue;
        $chat=(string)$chat;
        $attempted=true;
        // Recheck privacy on delivery; never forward receipts to a public channel.
        if (!empty($target['channel'])&&!kzmAutoPrivateChannel($chat)) {
            error_log('KZM auto receipt: revenue channel private verification or access failed');
            continue;
        }
        if (empty($target['photo'])) {
            // The original support receipt has its full original caption.
            $r=forwardmessage($chat,$event['source_chat'],$event['source_message']);
            if (empty($r->ok) && microtime(true)<$deadline) {
                $r=bot('copyMessage',['chat_id'=>$chat,'from_chat_id'=>$event['source_chat'],'message_id'=>$event['source_message']]);
            }
            if (empty($r->ok) && !empty($event['photo_file']) && microtime(true)<$deadline) {
                $r=sendPhoto($event['photo_file'],'🧾 تصویر رسید | #'.$id,null,null,$chat);
            }
            if (!empty($r->ok) && !empty($r->result->message_id)) {
                $target['photo']=(int)$r->result->message_id;
                kzmAutoSaveDelivery($id,$targets);
            }
        }
        if (empty($target['report']) && microtime(true)<$deadline) {
            // Reply to the forwarded image for easy correlation; fall back to a
            // standalone report if the image could not be forwarded.
            $r=bot('sendMessage',['chat_id'=>$chat,'text'=>$report,'parse_mode'=>'HTML',
                'reply_to_message_id'=>$target['photo']?:null,'allow_sending_without_reply'=>true]);
            if (!empty($r->ok)) {
                $target['report']=true;
                kzmAutoSaveDelivery($id,$targets);
            }
        }
    }
    unset($target);
    $done=(bool)$targets;
    foreach ($targets as $target) if (empty($target['photo'])||empty($target['report'])) $done=false;
    $attempts=(int)$event['attempts']+($attempted?1:0);
    $next=time()+min(3600,60*max(1,$attempts));
    // Keep failed deliveries queued; successful recipients are not sent again.
    $s=kzmSql('UPDATE kzm_auto_receipt_events SET attempts=?,next_attempt=?,completed=? WHERE pay_id=?','iiii',$attempts,$next,(int)$done,$id);$s->close();
    $s=kzmSql("UPDATE kzm_payment_log SET report_status=? WHERE pay_id=?",'si',$done?'sent':'uncertain',$id);$s->close();
}
function kzmAutoDrain(float $deadline): void {
    $events=kzmRRows("SELECT * FROM kzm_auto_receipt_events WHERE completed=0 AND outcome IN ('approved','review_required') AND next_attempt<=? ORDER BY next_attempt,pay_id LIMIT 10",'i',time());
    foreach ($events as $event) {
        if (microtime(true)>=$deadline) break;
        try { kzmAutoDeliver($event,$deadline); }
        catch(Throwable $e) {
            error_log('KZM auto report '.$event['pay_id'].': '.$e->getMessage());
            $s=kzmSql('UPDATE kzm_auto_receipt_events SET next_attempt=? WHERE pay_id=?','ii',time()+120,(int)$event['pay_id']);$s->close();
        }
    }
}
function kzmAutoRevenueReport(array $state): void {
    // At-most-once daily report: reserve by Tehran date BEFORE contacting Telegram.
    $channel=$state['rewardChannel']??null;
    if (!$channel || (int)date('H')!==1 || (int)date('i')>1) return;
    $date=date('Y-m-d');
    if(!kzmSchemaTableExists('kzm_daily_revenue_report')){
        $connection=$GLOBALS['connection'];
        if(!$connection->query("CREATE TABLE IF NOT EXISTS kzm_daily_revenue_report (report_date DATE PRIMARY KEY,status VARCHAR(16) NOT NULL) ENGINE=InnoDB"))throw new RuntimeException('Daily report table initialization failed');
    }
    $rows=kzmRRows("SELECT SUM(price) AS total FROM pays WHERE request_date>=? AND state IN ('paid','approved')",'i',time()-86400);
    $s=kzmSql("INSERT IGNORE INTO kzm_daily_revenue_report (report_date,status) VALUES (?,'reserved')",'s',$date);
    $fresh=$s->affected_rows===1;$s->close();
    if(!$fresh)return;
    $r=sendMessage("🔰 درآمد ربات در ۲۴ ساعت گذشته\n\n💰 مبلغ : ".number_format((int)($rows[0]['total']??0))." تومان\n🕐 بازه ارسال گزارش : بین 01:00 تا 01:01 بامداد",null,null,$channel);
    $status=!empty($r->ok)?'sent':'uncertain';
    $s=kzmSql("UPDATE kzm_daily_revenue_report SET status=? WHERE report_date=?",'ss',$status,$date);$s->close();
    if($status!=='sent')error_log('KZM daily revenue: delivery uncertain for '.$date.'; no automatic duplicate');
}
function kzmAutoRun(): void {
    global $connection,$dbName,$botState,$admin,$from_id,$message_id,$markup,$time;
    $deadline=microtime(true)+45;
    $lock='kzm_auto_'.substr(hash('sha256',(string)$dbName),0,48);
    $locked=false;
    try {
        mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
        $locked=(int)(kzmRRows('SELECT GET_LOCK(?,0) AS ok','s',$lock)[0]['ok']??0)===1;
        if (!$locked) return;
        $botState=kzmAutoState();
        try { kzmAutoRevenueReport($botState); } catch(Throwable $e) { error_log('KZM daily revenue: '.$e->getMessage()); }
        $enabled=($botState['cartToCartAutoAcceptState']??'off')==='on';
        // Do not require/migrate payment tables simply to send daily revenue
        // while automatic approval is disabled and no previous events exist.
        $exists=kzmRRows("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='kzm_auto_receipt_events'");
        if (!$enabled && !$exists) return;
        kzmRequirePaymentSchema();
        kzmAutoEnsureSchema();
        kzmAutoRecover();
        // Drain previous reports even after the operator switches auto approval off.
        kzmAutoDrain(min($deadline,microtime(true)+8));
        if (!$enabled || microtime(true)>=$deadline) return;
        kzmEnsureReceiptTime();
        $cutoff=time()-kzmAutoMinutes($botState)*60;
        $scope=(string)($botState['cartToCartAutoAcceptType']??'2');
        if (!in_array($scope,['0','1','2'],true)) return;
        $candidates=kzmRRows("SELECT p.* FROM pays p
            WHERE p.state='have_sent' AND p.hash_id NOT REGEXP '^mw[a-f0-9]{24}$' AND p.receipt_sent_at>0 AND p.receipt_sent_at<=?
            AND p.message_id>0 AND p.chat_id>0
            AND NOT EXISTS (SELECT 1 FROM kzm_auto_receipt_events e WHERE e.pay_id=p.id)
            AND (p.type IN ('INCREASE_WALLET','BUY_SUB','RENEW_ACCOUNT','RENEW_SCONFIG')
                 OR p.type REGEXP '^INCREASE_(DAY|VOLUME)_[0-9]+_[0-9]+$')
            AND EXISTS (SELECT 1 FROM users u WHERE u.userid=CAST(p.user_id AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_persian_ci
                AND (?='2' OR (?='0' AND u.is_agent=1) OR (?='1' AND u.is_agent<>1)))
            ORDER BY p.receipt_sent_at,p.id LIMIT 10",'isss',$cutoff,$scope,$scope,$scope);
        foreach ($candidates as $p) {
            if (microtime(true)>=$deadline) break;
            $handler=kzmAutoHandler($p);
            if (!$handler) continue;
            $from_id=(int)$admin; $message_id=(int)$p['message_id']; $markup=[]; $time=time();
            $GLOBALS['kzmAutoContext']=true;
            try {
                $handler([0=>'internal',1=>(string)$p['hash_id']]);
            } catch(Throwable $e) {
                error_log('KZM auto receipt #'.$p['id'].': '.$e->getMessage());
            } finally {
                // Incomplete attempts are explicitly reviewed. On a fatal
                // shutdown the existing payment guard performs the same cleanup.
                if (!empty($GLOBALS['kzmActivePayment'])) kzmPaymentShutdown();
                unset($GLOBALS['kzmAutoContext'],$GLOBALS['kzmCompletedPayment']);
            }
            if (!empty($GLOBALS['kzmActivePayment'])) break;
        }
        // Separate budget for delivery so normal sales do not wait another minute.
        kzmAutoDrain(microtime(true)+35);
    } catch(Throwable $e) {
        error_log('KZM auto worker: '.$e->getMessage());
    } finally {
        if ($locked) {
            try { kzmRRows('SELECT RELEASE_LOCK(?) AS released','s',$lock); } catch(Throwable $ignored) {}
        }
    }
}

// This constant is set ONLY after trusted scheduler authentication above.
// Bot.php then loads actual approval functions and jumps directly into kzmAutoRun.
define('KZM_AUTO_CRON',true);
date_default_timezone_set('Asia/Tehran');
chdir(dirname(__DIR__));
require __DIR__.'/../bot.php';
