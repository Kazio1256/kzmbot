<?php
// Loaded by bot.php only. The existing rewardReport scheduler owns payments.
if (!defined('KZM_WEBHOOK_ENTRY')) exit;
require_once __DIR__.'/auto_service_common.php';

function kzmAsWrite($sql,$types='',...$args): int {
    $s=kzmSql($sql,$types,...$args);
    try { return $s->affected_rows; } finally {$s->close();}
}
function kzmAsSchema(): void {
    global $connection;
    static $ready=false;
    if($ready)return;
    $connection->query("CREATE TABLE IF NOT EXISTS kzm_auto_service (
        order_id INT NOT NULL PRIMARY KEY, identity_hash CHAR(64) NOT NULL,
        enabled TINYINT NOT NULL DEFAULT 0, due_at BIGINT NOT NULL DEFAULT 0,
        next_try BIGINT NOT NULL DEFAULT 0, last_notice BIGINT NOT NULL DEFAULT 0,
        notice_reason VARCHAR(32) NOT NULL DEFAULT '',
        KEY queue (enabled,due_at,next_try)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $connection->query("CREATE TABLE IF NOT EXISTS kzm_auto_service_events (
        pay_id INT NOT NULL PRIMARY KEY, order_id INT NOT NULL, identity_hash CHAR(64) NOT NULL,
        remark VARCHAR(100) NOT NULL, kind VARCHAR(16) NOT NULL,
        target_expire BIGINT NOT NULL, target_limit BIGINT NOT NULL,
        wallet_after BIGINT NOT NULL, outcome VARCHAR(32) NOT NULL DEFAULT 'processing',
        customer_sent TINYINT NOT NULL DEFAULT 0, owner_sent TINYINT NOT NULL DEFAULT 0,
        next_notice BIGINT NOT NULL DEFAULT 0,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY pending_notices (outcome,next_notice), KEY service_events (order_id,pay_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $rows=kzmRRows("SELECT TABLE_NAME AS tn,ENGINE AS en FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME IN ('kzm_auto_service','kzm_auto_service_events','orders_list','increase_order','server_plans','increase_plan')");
    $engines=[];foreach($rows as $r)$engines[strtolower($r['tn'])]=strtoupper($r['en']);
    foreach(['kzm_auto_service','kzm_auto_service_events','orders_list','increase_order','server_plans','increase_plan'] as $table)
        if(($engines[$table]??'')!=='INNODB')throw new RuntimeException('Automatic service requires InnoDB: '.$table);
    $ready=true;
}
function kzmAsLock(array $o): string {
    return 'kzm_'.substr(hash('sha256',(string)$GLOBALS['dbName'].'|'.$o['server_id'].'|'.$o['remark']),0,56);
}
function kzmAsAcquire(string $lock): bool {
    return (int)(kzmRRows('SELECT GET_LOCK(?,0) AS ok','s',$lock)[0]['ok']??0)===1;
}
function kzmAsRelease(string $lock): void {
    kzmRRows('SELECT RELEASE_LOCK(?) AS ok','s',$lock);
}
function kzmAsOrder(int $id,?string $uid=null,bool $locked=false): ?array {
    $sql='SELECT * FROM orders_list WHERE id=? AND status=1';
    $rows=$uid===null?kzmRRows($sql.($locked?' FOR UPDATE':''),'i',$id):
        kzmRRows($sql.' AND userid=?'.($locked?' FOR UPDATE':''),'is',$id,$uid);
    return count($rows)===1?$rows[0]:null;
}
function kzmAsServer(array $o): ?array {
    $r=kzmRRows("SELECT * FROM server_config WHERE id=? AND type='marzban'",'i',(int)$o['server_id']);
    return count($r)===1?$r[0]:null;
}
function kzmAsPaid(array $o): bool {
    return (int)$o['amount']>0 || !empty($o['agent_bought']);
}
function kzmAsPlan(array $o): ?array {
    $p=kzmRRows('SELECT * FROM server_plans WHERE id=? AND server_id=? AND active=1 AND price>0 AND days>0 AND volume>=0',
        'ii',(int)$o['fileid'],(int)$o['server_id'])[0]??null;
    if(!$p || (float)$p['days']!==(float)(int)$p['days'] || (float)$p['volume']!==(float)(int)$p['volume'] ||
       (float)$p['days']*86400>2147483647-time() || (float)$p['volume']*1073741824>PHP_INT_MAX) return null;
    // Current price, but never silently substitute a changed quota/duration for
    // the most recent paid renewal. Old invoices without snapshots use fileid.
    $last=kzmRRows("SELECT id,description,volume,day,plan_id,type FROM pays WHERE user_id=?
        AND state IN ('paid','approved','paid_with_wallet') AND (
            (type='RENEW_ACCOUNT' AND plan_id=?) OR
            (type='RENEW_SCONFIG' AND BINARY JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(description),description,'{}'),'$.remark'))=BINARY ?)
        ) ORDER BY id DESC LIMIT 1",'sis',(string)$o['userid'],(int)$o['id'],(string)$o['remark'])[0]??null;
    if($last && $last['type']==='RENEW_SCONFIG' && (int)$last['plan_id']!==(int)$p['id'])return null;
    if($last && preg_match('/^KZMRENEW:([1-9][0-9]*)$/D',(string)$last['description'],$m) &&
       ((int)$m[1] !== (int)$p['id'] || (int)$last['volume'] !== (int)$p['volume'] || (int)$last['day'] !== (int)$p['days'])) return null;
    // A custom purchase can have a different quota than its underlying plan.
    if(!$last && preg_match('/^midgardpay:([0-9]+):[0-9]+$/D',(string)($o['transid']??''),$m)) {
        $buy=kzmRRows("SELECT volume,day FROM pays WHERE id=? AND type='BUY_SUB' AND user_id=?",'is',(int)$m[1],(string)$o['userid'])[0]??null;
        if($buy && ((int)$buy['day']>0 || (int)$buy['volume']>0) &&
            ((int)$buy['day']!==(int)$p['days'] || (int)$buy['volume']!==(int)$p['volume'])) return null;
    }
    return $p;
}
function kzmAsVolumePlan(): ?array {
    // Exact 1 GB package, never infer a tariff from a bigger bundle.
    return kzmRRows('SELECT id,price FROM increase_plan WHERE volume=1 AND price>0 ORDER BY price,id LIMIT 1')[0]??null;
}
function kzmAsPrice(array $u,int $gross,int $plan,int $server): int {
    if($gross<=0 || $gross>2147483647)throw new DomainException('قیمت پلن معتبر نیست.');
    $cfg=kzmRSettings();
    $rate=kzmRCalc($u,kzmRStats($u['userid'],$cfg,(int)$u['is_agent']===1),$cfg,$plan,$server,kzmRPlanCap($plan));
    return kzmRNetAtUnits($gross,$rate['rate_units']);
}
function kzmAsPending(array $o): bool {
    $id=(int)$o['id'];$pattern='^INCREASE_(DAY|VOLUME)_'.$id.'_[0-9]+$';
    $rows=kzmRRows("SELECT type,plan_id,description FROM pays WHERE user_id=? AND
        (state IN ('processing','review_required','have_sent','sending_receipt') OR (state='pending' AND request_date>=?))
        AND (type IN ('RENEW_ACCOUNT','RENEW_SCONFIG') OR type REGEXP ?)",
        'sis',(string)$o['userid'],time()-600,$pattern);
    foreach($rows as $r){
        if($r['type']==='RENEW_ACCOUNT' && (int)$r['plan_id']===$id)return true;
        if(preg_match('/'.$pattern.'/D',(string)$r['type']))return true;
        if($r['type']==='RENEW_SCONFIG'){
            $d=json_decode((string)$r['description'],true);
            if(!is_array($d)||(string)($d['remark']??'')===(string)$o['remark'])return true;
        }
    }
    return false;
}
// A lower panel expiry right after a paid renewal could be a stale read.
// In that case wait rather than buy the same renewal again. Check completion
// time as well as request time, since manual receipt approval may be delayed.
function kzmAsRecentRenewal(array $o): bool {
    $cutoff=time()-600;
    return (bool)kzmRRows("SELECT p.id FROM pays p
        LEFT JOIN kzm_payment_log l ON l.pay_id=p.id
        LEFT JOIN kzm_reward_sales r ON r.pay_id=p.id
        WHERE p.user_id=? AND p.state IN ('paid','approved','paid_with_wallet')
        AND ((p.type='RENEW_ACCOUNT' AND p.plan_id=?) OR
             (p.type='RENEW_SCONFIG' AND BINARY JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(p.description),p.description,'{}'),'$.remark'))=BINARY ?))
        AND (p.request_date>=? OR UNIX_TIMESTAMP(l.updated_at)>=? OR UNIX_TIMESTAMP(r.completed_at)>=?)
        LIMIT 1",'sisiii',(string)$o['userid'],(int)$o['id'],(string)$o['remark'],$cutoff,$cutoff,$cutoff);
}
function kzmAsKeys(int $oid): array {
    return [
        [['text'=>'✅ فعال‌سازی','callback_data'=>'as:on:'.$oid,'style'=>'success']],
        [['text'=>'❎ غیرفعال‌سازی','callback_data'=>'as:off:'.$oid,'style'=>'primary']],
        [['text'=>'💳 شارژ کیف پول','callback_data'=>'increaseMyWallet','style'=>'success']],
        [['text'=>'🔙 بازگشت','callback_data'=>'refreshOrderDetails'.$oid,'style'=>'danger']]
    ];
}
function kzmAsDispatch(): void {
    global $data,$from_id,$chat_id,$chat_type,$update,$botState,$message_id;
    if(!preg_match('/^as:(menu|on|off):([1-9][0-9]{0,9})$/D',(string)$data,$m))return;
    if(!isset($update->callback_query)||(string)$chat_id!==(string)$from_id||($chat_type??'')!=='private')
        kzmStop('لطفاً در گفتگوی خصوصی ربات اقدام کنید.');
    $uid=(string)$from_id;$oid=(int)$m[2];$lock=null;
    try{
        kzmAsSchema();
        $o=kzmAsOrder($oid,$uid);
        if(!$o||!($server=kzmAsServer($o))||!kzmAsPaid($o))throw new DomainException('اشتراک قابل مدیریت نیست.');
        if($m[1]!=='menu'){
            $key=kzmAsLock($o);
            if(!kzmAsAcquire($key))throw new DomainException('عملیات دیگری روی این اشتراک در حال اجراست؛ کمی صبر کنید.');
            $lock=$key;
            $o=kzmAsOrder($oid,$uid);
            if(!$o||!($server=kzmAsServer($o)))throw new DomainException('اشتراک یافت نشد.');
        }
        $identity=kzmAsIdentity($o,$server);
        $u=kzmRRows('SELECT * FROM users WHERE userid=?','s',$uid)[0]??null;
        if(!$u)throw new DomainException('حساب کاربری یافت نشد.');
        if($m[1]==='off'){
            kzmAsWrite('UPDATE kzm_auto_service SET enabled=0,due_at=0,next_try=0 WHERE order_id=? AND identity_hash=?','is',$oid,$identity);
        }
        try {
            $p=kzmAsPlan($o);$v=kzmAsVolumePlan();
            $renew=$p?kzmRMoney(kzmAsPrice($u,(int)$p['price'],(int)$o['fileid'],(int)$o['server_id'])):'ناموجود';
            $volume=$v?kzmRMoney(kzmAsPrice($u,(int)$v['price'],(int)$o['fileid'],(int)$o['server_id'])):'ناموجود';
        } catch(Throwable $e) {
            if($m[1]==='on')throw $e;
            $p=$v=null;$renew=$volume='موقتاً نامشخص';
        }
        if($m[1]==='on'){
            if(!$p || ((int)$p['volume']>0&&!$v))throw new DomainException('پلن تمدید یا پلن افزایش حجم دقیقاً یک گیگابایت در دسترس نیست؛ با پشتیبانی تماس بگیرید.');
            if(($botState['walletState']??'')!=='on'||($botState['sellState']??'')!=='on'||($botState['renewAccountState']??'')!=='on'||((int)$p['volume']>0&&($botState['increaseVolumeState']??'')!=='on'))
                throw new DomainException('خرید با کیف پول یا تمدید و افزایش حجم موقتاً غیرفعال است.');
            kzmAsWrite("INSERT INTO kzm_auto_service(order_id,identity_hash,enabled,due_at) VALUES(?,?,1,UNIX_TIMESTAMP())
                ON DUPLICATE KEY UPDATE due_at=IF(enabled=1 AND identity_hash=VALUES(identity_hash) AND due_at>0,due_at,UNIX_TIMESTAMP()),
                next_try=0,last_notice=0,notice_reason='',identity_hash=VALUES(identity_hash),enabled=1",'is',$oid,$identity);
        }
        $pref=kzmRRows('SELECT enabled FROM kzm_auto_service WHERE order_id=? AND identity_hash=?','is',$oid,$identity)[0]??[];
        $enabled=!empty($pref['enabled']);
        $msg="<b>🤖 تمدید و افزایش حجم خودکار ⚡️</b>\n\n💳 <b>موجودی کیف پول: ".kzmRMoney($u['wallet'])."</b>\n".
            "👤 اشتراک: ".kzmREscape($o['remark'])."\nوضعیت تمدید خودکار: <b>".($enabled?'🟢 فعال':'🔴 غیرفعال')."</b>\n\n".
            "<b>هیچ وقت قطع نشو !</b>\n\n".
            "📅 با رسیدن زمان باقی‌مانده به ۲۴ ساعت یا کمتر، به صورت خوکار اشتراک مطابق آخرین پلن تمدید می‌شود\n\n".
            "📊 با رسیدن حجم باقی‌مانده به ۲ گیگابایت یا کمتر، به صورت خوکار یک گیگابایت حجم برای  شما خریداری می‌شود.\n\n".
            "💳 هزینه از کیف پول کسر و فاکتور در همین گفتگو ارسال می‌شود. تخفیف باشگاه اعمال می‌شود.\n\n".
            "🏷 قیمت فعلی تمدید: <b>".$renew."</b>".($p?" (".(int)$p['volume']." گیگ / ".(int)$p['days']." روز)":"").
            "\n🏷 قیمت فعلی هر گیگ: <b>".$volume."</b>";
        if($lock!==null){kzmAsRelease($lock);$lock=null;}
        setUser();
        kzmSvcShow($msg,kzmAsKeys($oid),true,'HTML');
        alert($enabled?'تمدید خودکار فعال است':'تمدید خودکار غیرفعال است');
    }catch(DomainException $e){if($lock!==null)kzmAsRelease($lock);kzmStop($e->getMessage());}
    catch(Throwable $e){if($lock!==null)kzmAsRelease($lock);error_log('KZM auto service menu: '.$e->getMessage());kzmStop('تنظیم تمدید خودکار موقتاً امکان‌پذیر نیست.');}
    exit;
}

function kzmAsSend(string $uid,string $text,array $keys=[]): bool {
    $data=['chat_id'=>$uid,'text'=>$text,'parse_mode'=>'HTML','disable_web_page_preview'=>'true'];
    if($keys)$data['reply_markup']=json_encode(['inline_keyboard'=>$keys],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    $res=bot('sendMessage',$data,4000);
    return !empty($res->ok);
}
function kzmAsDefer(array $pref,array $o,string $reason,string $message,int $delay=60): bool {
    $oid=(int)$o['id'];$now=time();
    kzmAsWrite('UPDATE kzm_auto_service SET next_try=? WHERE order_id=?','ii',$now+$delay,$oid);
    // Successful notices: 12h cooldown per reason. Failed/uncertain sends:
    // retry after 5 minutes, but never treat them as delivered for deletion.
    $last=(string)($pref['notice_reason']??'');$elapsed=$now-(int)$pref['last_notice'];
    if(($last===$reason && $elapsed<43200)||($last==='try_'.$reason && $elapsed<300))return false;
    $ok=kzmAsSend((string)$o['userid'],"⚠️ <b>تمدید و افزایش حجم خودکار</b>\n\n👤 اشتراک: <code>".kzmREscape($o['remark'])."</code>\n\n".$message,
        [[['text'=>'💳 شارژ کیف پول','callback_data'=>'increaseMyWallet','style'=>'success']],
         [['text'=>'🤖 مدیریت تمدید خودکار','callback_data'=>'as:menu:'.$oid,'style'=>'primary']],
         [['text'=>'📦 مشاهده سرویس','callback_data'=>'kzmWarnDetails'.$oid,'style'=>'primary']],
         [['text'=>'🔙 بازگشت به منوی اصلی','callback_data'=>'mainMenu','style'=>'danger']]]);
    kzmAsWrite('UPDATE kzm_auto_service SET last_notice=?,notice_reason=? WHERE order_id=?','isi',time(),$ok?$reason:'try_'.$reason,$oid);
    return $ok;
}
function kzmAsWalletMessage(string $kind,int $wallet,int $price,?string $final): string {
    $action=$kind==='renew'?'تمدید کامل اشتراک':'افزایش ۱ گیگابایت حجم';
    $msg="💳 <b>موجودی کیف پول کافی نیست!</b>\n\n".
        "📦 عملیات مورد نیاز: ".$action."\n".
        "💰 موجودی فعلی کیف پول: <b>".kzmRMoney($wallet)."</b>\n".
        "🧾 هزینه با تخفیف فعلی: <b>".kzmRMoney($price)."</b>\n".
        "➕ مبلغ مورد نیاز برای شارژ کیف پول: <b>".kzmRMoney(max(0,$price-$wallet))."</b>\n\n".
        "پس از شارژ کیف پول، خرید خودکار مجدداً بررسی می‌شود.";
    if($final!==null){
        $msg.="\n\n🔴 ".($final==='time'?'زمان اشتراک به پایان رسیده است.':'حجم اشتراک به پایان رسیده است.').
            " اگر همچنان بدون اعتبار باقی بماند، پس از مهلت <b>۵ روزه (۱۲۰ ساعت)</b> و تأیید مجدد شرایط حذف خواهد شد.".
            " مهلت از اولین هشدار نهایی موفق همین دوره محاسبه می‌شود.";
    }
    return $msg;
}
// Called under the same per-service named lock as warnusers. The warning
// worker owns deletion; this only records confirmed notification and current
// insufficient-balance evidence. No schema migration/extra cron is needed.
function kzmAsRecordFinalWallet(array $o,array $server,array $snap,string $reason,int $wallet,int $price,bool $sent): void {
    try {
        $table=kzmRRows("SELECT ENGINE AS e FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='kzm_warn_state'")[0]??null;
        if(strtoupper((string)($table['e']??''))!=='INNODB')return;
        $id=(int)$o['id'];$identity=kzmAsWarnIdentity($o,$server);
        $row=kzmRRows('SELECT identity_hash,state_json,deleted_at FROM kzm_warn_state WHERE order_id=?','i',$id)[0]??null;
        // Never overwrite another identity or its deletion outbox. The
        // warning scanner will establish a fresh state on its next scan.
        if($row && ($row['identity_hash']!==$identity || (int)$row['deleted_at']>0))return;
        $state=$row?json_decode((string)$row['state_json'],true):[];
        if(!is_array($state))$state=[];
        $state=kzmAsWalletFinalState($state,$snap,$reason,$wallet,$price,$sent,time());
        $json=json_encode($state,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        kzmAsWrite("INSERT INTO kzm_warn_state(order_id,identity_hash,state_json,deleted_at,notify_pending) VALUES(?,?,?,0,0)
            ON DUPLICATE KEY UPDATE state_json=IF(identity_hash=VALUES(identity_hash) AND deleted_at=0,VALUES(state_json),state_json)",
            'iss',$id,$identity,$json);
    } catch(Throwable $e){error_log('KZM auto wallet final state deferred: '.$e->getMessage());}
}
function kzmAsTargetUnique(array $o,array $server): bool {
    $rows=kzmRRows("SELECT COUNT(*) AS n FROM orders_list o LEFT JOIN server_config s ON s.id=o.server_id
        WHERE o.status=1 AND BINARY o.remark=BINARY ? AND (o.server_id=? OR TRIM(TRAILING '/' FROM s.panel_url)=?)",
        'sis',(string)$o['remark'],(int)$o['server_id'],rtrim((string)$server['panel_url'],'/'));
    return (int)($rows[0]['n']??0)===1;
}
function kzmAsFreshState(): array {
    $r=kzmRRows("SELECT value FROM setting WHERE type='BOT_STATES' ORDER BY id DESC LIMIT 1")[0]??[];
    $v=json_decode((string)($r['value']??''),true);
    return is_array($v)?$v:[];
}
function kzmAsAllowed(array $state,string $kind): bool {
    return ($state['botState']??'on')==='on' && ($state['sellState']??'off')==='on' &&
        ($state['walletState']??'off')==='on' && ($state[$kind==='renew'?'renewAccountState':'increaseVolumeState']??'off')==='on';
}
// Durable processing row, wallet reservation and referral reservation are one
// transaction. No customer callback can claim the auto invoice (never pending).
function kzmAsReserve(array $pref,array $o,array $server,array $snap,string $kind,array $plan): ?array {
    global $connection,$botState;
    $oid=(int)$o['id'];$uid=(string)$o['userid'];$hash='as'.bin2hex(random_bytes(16));
    $gross=(int)$plan['price'];$fid=(int)$o['fileid'];$sid=(int)$o['server_id'];
    $volume=$kind==='renew'?(int)$plan['volume']:1;$days=$kind==='renew'?(int)$plan['days']:0;
    $type=$kind==='renew'?'RENEW_ACCOUNT':'INCREASE_VOLUME_'.$oid.'_'.(int)$plan['id'];
    $desc=$kind==='renew'?'KZMRENEW:'.$fid:'KZMAUTO:'.$oid;
    $targetExpire=$kind==='renew'?time()+$days*86400:$snap['expire'];
    $targetLimit=$kind==='renew'?$volume*1073741824:$snap['limit']+1073741824;
    if($targetExpire>2147483647 || !is_int($targetLimit) || $targetLimit<0)throw new DomainException('Invalid automatic service target');
    $connection->begin_transaction();
    try{
        $current=kzmAsOrder($oid,$uid,true);
        $prefs=kzmRRows('SELECT * FROM kzm_auto_service WHERE order_id=? FOR UPDATE','i',$oid);
        $u=kzmRRows('SELECT * FROM users WHERE userid=? FOR UPDATE','s',$uid);
        if(!$current || count($prefs)!==1 || !$prefs[0]['enabled'] || $prefs[0]['identity_hash']!==kzmAsIdentity($current,$server) ||
           (int)$current['fileid']!==$fid || (int)$current['expire_date']!==(int)$o['expire_date'] ||
           count($u)!==1 || ($u[0]['step']??'')==='banned' || !kzmAsPaid($current) || kzmAsPending($current)){
            $connection->rollback();return null;
        }
        $botState=kzmAsFreshState();
        $newPlan=$kind==='renew'?kzmAsPlan($current):kzmAsVolumePlan();
        if(!kzmAsAllowed($botState,$kind)||!$newPlan || (int)$newPlan['id']!==(int)$plan['id'] ||
           (int)$newPlan['price']!==$gross || ($kind==='renew'&&((int)$newPlan['volume']!==$volume||(int)$newPlan['days']!==$days))){
            $connection->rollback();return null;
        }
        $price=kzmAsPrice($u[0],$gross,$fid,$sid);
        $before=(int)$u[0]['wallet'];
        if($before<$price){$connection->rollback();return ['low'=>true,'price'=>$price,'wallet'=>$before];}
        if($price>0 && kzmAsWrite('UPDATE users SET wallet=wallet-? WHERE userid=? AND wallet>=?','isi',$price,$uid,$price)!==1)
            throw new RuntimeException('Automatic wallet reservation failed');
        $s=kzmSql("INSERT INTO pays(hash_id,description,user_id,type,plan_id,volume,day,price,request_date,state,kzm_reward_gross)
            VALUES(?,?,?,?,?,?,?,?,?,'processing',?)",'ssssiiiiii',$hash,$desc,$uid,$type,$kind==='renew'?$oid:0,$volume,$days,$price,time(),$gross);
        $payId=(int)$s->insert_id;$s->close();
        if($payId<=0)throw new RuntimeException('Automatic invoice insert failed');
        $detail=json_encode(['auto_service'=>true,'order_id'=>$oid,'server_id'=>$sid,'kind'=>$kind,'remark'=>$o['remark'],
            'before_expire'=>$snap['expire'],'before_limit'=>$snap['limit'],'target_expire'=>$targetExpire,'target_limit'=>$targetLimit],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        kzmAsWrite("INSERT INTO kzm_payment_log(pay_id,hash_id,user_id,actor_id,method,amount,wallet_before,stage,previous_state,detail)
            VALUES(?,?,?,'0','wallet',?,?,'reserved','automatic_service',?)",'issiis',$payId,$hash,$uid,$price,$before,$detail);
        kzmAsWrite("INSERT INTO kzm_auto_service_events(pay_id,order_id,identity_hash,remark,kind,target_expire,target_limit,wallet_after)
            VALUES(?,?,?,?,?,?,?,?)",'iisssiii',$payId,$oid,$pref['identity_hash'],(string)$o['remark'],$kind,$targetExpire,$targetLimit,$before-$price);
        kzmReferralReserve(['id'=>$payId,'type'=>$type,'price'=>$price,'user_id'=>$uid],$u[0]);
        $connection->commit();
        return ['id'=>$payId,'price'=>$price,'gross'=>$gross,'days'=>$days,'volume'=>$volume,'expire'=>$targetExpire,'limit'=>$targetLimit];
    }catch(Throwable $e){$connection->rollback();throw $e;}
}
// Only the existing system worker invokes this. Exactly one claim per event;
// a killed/ambiguous remote operation is NEVER replayed or auto-refunded.
function kzmAsResolveInterrupted(int $payId): void {
    global $connection;
    $connection->begin_transaction();
    try{
        $r=kzmRRows("SELECT p.user_id,p.price,p.state,l.stage,e.order_id FROM kzm_auto_service_events e
            JOIN pays p ON p.id=e.pay_id JOIN kzm_payment_log l ON l.pay_id=p.id
            WHERE e.pay_id=? AND e.outcome='processing' FOR UPDATE",'i',$payId)[0]??null;
        if(!$r){$connection->rollback();return;}
        if($r['state']!=='processing')throw new RuntimeException('Auto payment interrupted state mismatch');
        $reserved=$r['stage']==='reserved';
        if($reserved && (int)$r['price']>0 && kzmAsWrite('UPDATE users SET wallet=wallet+? WHERE userid=?','is',(int)$r['price'],(string)$r['user_id'])!==1)
            throw new RuntimeException('Automatic wallet release failed');
        $outcome=$reserved?'released':'review_required';
        kzmAsWrite("UPDATE pays SET state=? WHERE id=? AND state='processing'",'si',$reserved?'declined':'review_required',$payId);
        kzmAsWrite('UPDATE kzm_payment_log SET stage=? WHERE pay_id=?','si',$outcome,$payId);
        kzmAsWrite('UPDATE kzm_auto_service_events SET outcome=?,next_notice=0 WHERE pay_id=?','si',$outcome,$payId);
        kzmAsWrite('UPDATE kzm_auto_service SET next_try=?,due_at=0,enabled=IF(?=1,enabled,0) WHERE order_id=?','iii',time()+300,(int)$reserved,(int)$r['order_id']);
        if($reserved)kzmAsWrite("UPDATE kzm_referral_rewards SET stage='skipped' WHERE pay_id=? AND stage='pending'",'i',$payId);
        $connection->commit();
    }catch(Throwable $e){$connection->rollback();throw $e;}
}
function kzmAsFinish(array $o,array $job,string $kind,int $expiry): void {
    global $connection;
    $id=(int)$job['id'];$oid=(int)$o['id'];
    $connection->begin_transaction();
    try{
        $fresh=kzmAsOrder($oid,(string)$o['userid'],true);
        if(!$fresh || (string)$fresh['remark']!==(string)$o['remark'] || (int)$fresh['server_id']!==(int)$o['server_id'] ||
            (int)$fresh['fileid']!==(int)$o['fileid'])throw new RuntimeException('Automatic order changed');
        if($kind==='renew')kzmAsWrite('UPDATE orders_list SET expire_date=?,notif=0 WHERE id=?','ii',$expiry,$oid);
        else kzmAsWrite('UPDATE orders_list SET notif=0 WHERE id=?','i',$oid);
        kzmAsWrite('INSERT INTO increase_order(userid,server_id,inbound_id,remark,amount,date) VALUES(?,?,?,?,?,?)',
            'siisii',(string)$o['userid'],(int)$o['server_id'],(int)$o['inbound_id'],(string)$o['remark'],(int)$job['price'],time());
        if(kzmAsWrite("UPDATE pays SET state='paid_with_wallet' WHERE id=? AND state='processing'",'i',$id)!==1)
            throw new RuntimeException('Automatic payment finalization conflict');
        kzmAsWrite("UPDATE kzm_payment_log SET stage='completed' WHERE pay_id=?",'i',$id);
        kzmRRecord($id);kzmReferralSettle($id);
        kzmAsWrite("UPDATE kzm_auto_service_events SET target_expire=?,outcome='completed',next_notice=0 WHERE pay_id=?",'ii',$expiry,$id);
        kzmAsWrite("UPDATE kzm_auto_service SET due_at=0,next_try=?,last_notice=0,notice_reason='' WHERE order_id=?",'ii',time()+60,$oid);
        $connection->commit();
    }catch(Throwable $e){$connection->rollback();throw $e;}
}
function kzmAsProcess(array $pref): void {
    global $botState;
    $oid=(int)$pref['order_id'];$o=kzmAsOrder($oid);
    if(!$o){kzmAsWrite('UPDATE kzm_auto_service SET enabled=0,due_at=0 WHERE order_id=?','i',$oid);return;}
    $lock=kzmAsLock($o);
    if(!kzmAsAcquire($lock))return;
    $job=null;
    try{
        $o=kzmAsOrder($oid);
        $pref=kzmRRows('SELECT * FROM kzm_auto_service WHERE order_id=? AND enabled=1 AND due_at>0 AND next_try<=?','ii',$oid,time())[0]??null;
        if(!$o||!$pref)return;
        $server=kzmAsServer($o);
        if(!$server||!kzmAsPaid($o)||$pref['identity_hash']!==kzmAsIdentity($o,$server)){
            kzmAsWrite('UPDATE kzm_auto_service SET enabled=0,due_at=0 WHERE order_id=?','i',$oid);return;
        }
        if(!kzmAsTargetUnique($o,$server)||kzmAsPending($o)){
            kzmAsWrite('UPDATE kzm_auto_service SET next_try=? WHERE order_id=?','ii',time()+60,$oid);return;
        }
        $botState=kzmAsFreshState();
        if(!kzmAsAllowed($botState,'renew')&&!kzmAsAllowed($botState,'volume')){
            kzmAsWrite('UPDATE kzm_auto_service SET next_try=? WHERE order_id=?','ii',time()+60,$oid);return;
        }
        $snap=kzmAsSnapshot(getMarzbanUser((int)$o['server_id'],$o['remark']),$o,true);
        if(!$snap){
            kzmAsWrite('UPDATE kzm_auto_service SET next_try=? WHERE order_id=?','ii',time()+60,$oid);return;
        }
        $kind=kzmAsDue($snap,time());
        if($kind===null){kzmAsWrite('UPDATE kzm_auto_service SET due_at=0 WHERE order_id=?','i',$oid);return;}
        if(kzmAsExpiryBehindLocal($snap,$o,time())){
            // The admin may have intentionally shortened this user's expiry
            // in Marzban. Confirm twice under the shared service lock, and
            // never override the recent-payment or pending-payment protections.
            // Keep the longer local expiry for deletion safety until a
            // successful renewal establishes a new local expiry.
            if(kzmAsRecentRenewal($o)){
                kzmAsWrite('UPDATE kzm_auto_service SET next_try=? WHERE order_id=?','ii',time()+60,$oid);return;
            }
            $confirmed=kzmAsSnapshot(getMarzbanUser((int)$o['server_id'],$o['remark']),$o,true);
            if(!$confirmed || !kzmAsSameBillingSnapshot($snap,$confirmed) || kzmAsDue($confirmed,time())!==$kind){
                kzmAsWrite('UPDATE kzm_auto_service SET next_try=? WHERE order_id=?','ii',time()+60,$oid);return;
            }
            $snap=$confirmed;
        }
        if(!kzmAsAllowed($botState,$kind)){
            kzmAsDefer($pref,$o,'disabled','خرید خودکار فعلاً در تنظیمات ربات غیرفعال است.',300);return;
        }
        $plan=$kind==='renew'?kzmAsPlan($o):kzmAsVolumePlan();
        if(!$plan){kzmAsDefer($pref,$o,'plan','پلن قبلی تغییر کرده یا پلن دقیقاً یک گیگابایت موجود نیست. لطفاً از پشتیبانی یا منوی تمدید دستی اقدام کنید.',300);return;}
        $job=kzmAsReserve($pref,$o,$server,$snap,$kind,$plan);
        if(!$job){kzmAsWrite('UPDATE kzm_auto_service SET next_try=? WHERE order_id=?','ii',time()+60,$oid);return;}
        if(!empty($job['low'])){
            $final=kzmAsInactiveReason($snap,time(),(int)$o['expire_date']);
            $reason=$final!==null?'wallet_final_'.$final:'wallet_'.$kind;
            $sent=kzmAsDefer($pref,$o,$reason,kzmAsWalletMessage($kind,(int)$job['wallet'],(int)$job['price'],$final));
            if($final!==null)kzmAsRecordFinalWallet($o,$server,$snap,$final,(int)$job['wallet'],(int)$job['price'],$sent);
            return;
        }
        if(kzmAsWrite("UPDATE kzm_payment_log SET stage='remote_started' WHERE pay_id=? AND stage='reserved'",'i',(int)$job['id'])!==1)
            throw new RuntimeException('Automatic remote stage conflict');
        $info=$kind==='renew'?['remark'=>$o['remark'],'days'=>$job['days'],'volume'=>$job['volume']]:['remark'=>$o['remark'],'plus_volume'=>1];
        $response=editMarzbanConfig((int)$o['server_id'],$info,null,$snap);
        // This distinct guard result comes from a read-only check, before
        // reset/enable/PUT. It is the only post-start result safe to release.
        if(($response->reason??'')==='auto_snapshot_changed'){
            kzmAsWrite("UPDATE kzm_payment_log SET stage='reserved' WHERE pay_id=? AND stage='remote_started'",'i',(int)$job['id']);
            kzmAsResolveInterrupted((int)$job['id']);return;
        }
        if(empty($response->success) || !isset($response->data_limit,$response->expire) ||
           (int)$response->data_limit!==(int)$job['limit'] ||
           abs((int)$response->expire-(int)$job['expire'])>($kind==='renew'?120:0))
            throw new RuntimeException('Automatic mutation unconfirmed');
        kzmAsFinish($o,$job,$kind,(int)$response->expire);
    }catch(Throwable $e){
        error_log('KZM automatic service #'.$oid.': '.$e->getMessage());
        if(!empty($job['id']))kzmAsResolveInterrupted((int)$job['id']);
        else kzmAsWrite('UPDATE kzm_auto_service SET next_try=? WHERE order_id=?','ii',time()+60,$oid);
    }finally{kzmAsRelease($lock);}
}

function kzmAsDrain(float $deadline): void {
    global $admin;
    $rows=kzmRRows("SELECT e.*,p.user_id,p.hash_id,p.price,p.volume,p.day,p.kzm_reward_gross,
        l.wallet_before,u.name,u.username,u.phone
        FROM kzm_auto_service_events e JOIN pays p ON p.id=e.pay_id JOIN kzm_payment_log l ON l.pay_id=p.id
        LEFT JOIN users u ON u.userid=CAST(p.user_id AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_persian_ci
        WHERE e.outcome IN ('completed','review_required','released') AND (e.customer_sent=0 OR e.owner_sent=0)
        AND e.next_notice<=? ORDER BY e.next_notice,e.pay_id LIMIT 10",'i',time());
    foreach($rows as $r){
        if(microtime(true)>=$deadline)break;
        $id=(int)$r['pay_id'];$uid=(string)$r['user_id'];$kind=$r['kind']==='renew'?'تمدید خودکار اشتراک':'افزایش حجم خودکار';
        $name=kzmREscape($r['remark']);$money=kzmRMoney($r['price']);
        $ref="\n🔖 شناسه پرداخت: <code>".kzmREscape($r['hash_id'])."</code>";
        if($r['outcome']==='completed'){
            $desc=$r['kind']==='renew'?"📦 حجم: ".(int)$r['volume']." گیگابایت\n📅 مدت: ".(int)$r['day']." روز":"📦 حجم اضافه‌شده: ۱ گیگابایت";
            $msg="✅ <b>".$kind." با موفقیت انجام شد!</b>\n\n👤 نام اشتراک: <code>".$name."</code>\n".$desc.
                "\n💳 مبلغ کسرشده از کیف پول: <b>".$money."</b>\n🎁 تخفیف: ".kzmRMoney(max(0,(int)$r['kzm_reward_gross']-(int)$r['price'])).
                "\n💰 موجودی کیف پول پس از خرید: <b>".kzmRMoney($r['wallet_after'])."</b>".$ref;
        }elseif($r['outcome']==='review_required'){
            $msg="⚠️ <b>".$kind." نیازمند بررسی مدیریت است.</b>\nاشتراک: <code>".$name."</code>\nمبلغ رزروشده: ".$money.
                "\nنتیجه عملیات پنل قطعی نیست؛ برای جلوگیری از برداشت تکراری، تمدید خودکار متوقف شده است؛ بعد از بررسی مدیریت دوباره فعال کنید.".$ref;
        }else{
            $msg="⚠️ <b>".$kind." قبل از عملیات پنل متوقف شد.</b>\nاشتراک: <code>".$name."</code>\nمبلغ ".$money." به کیف پول برگشت.".$ref;
        }
        if(!(int)$r['customer_sent'] && kzmAsSend($uid,$msg,[[['text'=>'🤖 تمدید خودکار','callback_data'=>'as:menu:'.(int)$r['order_id']]]]))
            kzmAsWrite('UPDATE kzm_auto_service_events SET customer_sent=1 WHERE pay_id=?','i',$id);
        if(!(int)$r['owner_sent'] && microtime(true)<$deadline){
            $report=$msg."\n\n👤 مشتری: <b>".kzmREscape($r['name']??$uid)."</b>\nنام کاربری: ".kzmREscape($r['username']??'').
                "\nشماره تماس: <code>".kzmREscape($r['phone']??'')."</code>\nآیدی: <a href=\"tg://user?id=".kzmREscape($uid)."\">".kzmREscape($uid)."</a>".
                "\n🧾 شماره فاکتور: #".$id."\n👛 موجودی قبل: ".kzmRMoney($r['wallet_before']);
            if($r['outcome']==='review_required')$report.="\n🎯 حجم کل مورد انتظار: ".round((int)$r['target_limit']/1073741824,2)." گیگابایت".
                "\n📅 انقضای مورد انتظار: ".((int)$r['target_expire']>0?date('Y-m-d H:i:s',(int)$r['target_expire']):'نامحدود').
                "\nپس از بررسی پنل، فقط در صورت تحویل کامل: <code>/payresolve ".$id." done CONFIRM</code>".
                "\nاگر عدم تحویل قطعی است: <code>/payresolve ".$id." refund CONFIRM</code>";
            if(kzmAsSend((string)$admin,$report)){
                kzmAsWrite('UPDATE kzm_auto_service_events SET owner_sent=1 WHERE pay_id=?','i',$id);
                kzmAsWrite("UPDATE kzm_payment_log SET report_status='sent' WHERE pay_id=?",'i',$id);
            }
        }
        kzmAsWrite('UPDATE kzm_auto_service_events SET next_notice=? WHERE pay_id=?','ii',time()+300,$id);
    }
}
function kzmAsRun(): void {
    global $dbName,$botState;
    if(!defined('KZM_AUTO_CRON'))return;
    $lock='kzm_as_'.substr(hash('sha256',(string)$dbName),0,48);
    $held=false;$original=$botState;
    try{
        $held=kzmAsAcquire($lock);if(!$held)return;
        kzmAsSchema();
        kzmAsWrite('UPDATE kzm_auto_service a LEFT JOIN orders_list o ON o.id=a.order_id AND o.status=1
            SET a.enabled=0,a.due_at=0 WHERE a.enabled=1 AND o.id IS NULL');
        // Don't require finance schemas or contact Marzban when nobody opted in.
        $work=kzmRRows("SELECT order_id FROM kzm_auto_service WHERE enabled=1 LIMIT 1");
        $pending=kzmRRows("SELECT pay_id FROM kzm_auto_service_events WHERE outcome='processing' OR customer_sent=0 OR owner_sent=0 LIMIT 1");
        if(!$work&&!$pending)return;
        kzmRequirePaymentSchema();kzmRRequireSchema();kzmReferralEnsureSchema();
        // Scheduler lock proves these records are from an interrupted run.
        foreach(kzmRRows("SELECT pay_id FROM kzm_auto_service_events WHERE outcome='processing' ORDER BY pay_id LIMIT 20") as $r)
            kzmAsResolveInterrupted((int)$r['pay_id']);
        $deadline=microtime(true)+25;
        foreach(kzmRRows('SELECT * FROM kzm_auto_service WHERE enabled=1 AND due_at>0 AND next_try<=?
            ORDER BY next_try,due_at,order_id LIMIT 10','i',time()) as $pref){
            if(microtime(true)>=$deadline)break;
            kzmAsProcess($pref);
        }
        kzmAsDrain(microtime(true)+8);
    }catch(Throwable $e){error_log('KZM automatic service worker: '.$e->getMessage());}
    finally{$botState=$original;if($held)kzmAsRelease($lock);}
}
// A manual paid mutation must not change a service with an unsettled automatic
// invoice. Runs under the same per-service named lock before remote_started.
function kzmAsBlockManualMutation(int $server,string $remark): void {
    if(!kzmSchemaTableExists('kzm_auto_service_events'))return;
    $rows=kzmRRows("SELECT e.pay_id FROM kzm_auto_service_events e JOIN orders_list o ON o.id=e.order_id
        JOIN pays p ON p.id=e.pay_id WHERE o.server_id=? AND BINARY o.remark=BINARY ?
        AND p.state IN ('processing','review_required') LIMIT 1",'is',$server,$remark);
    if($rows)kzmStop('پرداخت خودکار قبلی این سرویس در حال بررسی است؛ دوباره پرداخت نکنید.');
}

// Called only inside existing administrator payment-resolution transaction.
// If the admin confirms delivery, repair the local order and legacy sales log
// exactly once before the ordinary pays/rewards/referral reconciliation.
function kzmAsManualResolve(int $id,string $action,array $payment): void {
    if(!kzmSchemaTableExists('kzm_auto_service_events'))return;
    $e=kzmRRows('SELECT * FROM kzm_auto_service_events WHERE pay_id=? FOR UPDATE','i',$id)[0]??null;
    if(!$e)return;
    if($e['outcome']!=='review_required' || !in_array($action,['done','refund'],true))
        throw new RuntimeException('Automatic service reconciliation conflict');
    if($action==='done'){
        $o=kzmAsOrder((int)$e['order_id'],(string)$payment['user_id'],true);
        if(!$o||!($server=kzmAsServer($o))||kzmAsIdentity($o,$server)!==$e['identity_hash'])
            throw new RuntimeException('Automatic service identity changed; cannot reconcile');
        if($e['kind']==='renew')kzmAsWrite('UPDATE orders_list SET expire_date=GREATEST(expire_date,?),notif=0 WHERE id=?','ii',(int)$e['target_expire'],(int)$o['id']);
        else kzmAsWrite('UPDATE orders_list SET notif=0 WHERE id=?','i',(int)$o['id']);
        kzmAsWrite('INSERT INTO increase_order(userid,server_id,inbound_id,remark,amount,date) VALUES(?,?,?,?,?,?)',
            'siisii',(string)$o['userid'],(int)$o['server_id'],(int)$o['inbound_id'],(string)$o['remark'],(int)$payment['price'],time());
    }else{
        kzmAsWrite("UPDATE kzm_referral_rewards SET stage='skipped' WHERE pay_id=? AND stage='pending'",'i',$id);
    }
    kzmAsWrite('UPDATE kzm_auto_service_events SET outcome=?,customer_sent=1,owner_sent=1 WHERE pay_id=?','si',$action==='done'?'resolved_done':'resolved_refund',$id);
}

function kzmAsLockManualOrder(array $o): void {
    $lock=kzmAsLock($o);
    if(!kzmAsAcquire($lock))kzmStop('عملیات دیگری روی این سرویس در حال اجراست؛ کمی صبر کنید.');
    $fresh=kzmRRows('SELECT * FROM orders_list WHERE id=? AND userid=?','is',(int)$o['id'],(string)$o['userid'])[0]??null;
    if(!$fresh || (string)$fresh['remark']!==(string)$o['remark'] || (int)$fresh['server_id']!==(int)$o['server_id'])
        kzmStop('مشخصات سرویس تغییر کرده است.');
    kzmAsBlockManualMutation((int)$o['server_id'],(string)$o['remark']);
    // The existing webhook uses a nonpersistent connection; request completion
    // releases this mutex after the legacy mutation and local writes finish.
}
