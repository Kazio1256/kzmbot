<?php
// Loaded only by the trusted bot entry point. No direct HTTP/CLI operation.
if (!defined('KZM_WEBHOOK_ENTRY')) exit;

function kzmRequirePurchaseSchema(): void {
    static $ready=false;
    if($ready) return;
    $rows=kzmRRows("SELECT TABLE_NAME AS tn,ENGINE AS en FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('orders_list','server_info','server_plans')");
    $engines=[];
    foreach($rows as $row) $engines[strtolower($row['tn'])]=strtoupper($row['en']);
    foreach(['orders_list','server_info','server_plans'] as $name)
        if(($engines[$name]??'')!=='INNODB')
            throw new RuntimeException('Purchase transaction schema requires InnoDB: '.$name);
    $ready=true;
}

function kzmPaymentDetail(int $id,string $line): void {
    $s=kzmSql("UPDATE kzm_payment_log SET detail=CONCAT_WS(CHAR(10),detail,?) WHERE pay_id=?",'si',$line,$id);
    $s->close();
}
function kzmPaymentPhase(string $phase): void {
    if(!empty($GLOBALS['kzmActivePayment'])) $GLOBALS['kzmActivePayment']['phase']=$phase;
}
// Safe metadata only: no bearer tokens, subscription URLs, raw HTTP bodies or SQL inputs.
function kzmPaymentFailureLabel($response): string {
    if(!is_object($response)) return 'invalid_response';
    $http=(int)($response->http_code??0);
    $curl=(int)($response->curl_errno??0);
    $reason=(string)($response->reason??'panel_rejected_or_unknown');
    if(!preg_match('/^[a-z0-9_]{1,60}$/D',$reason)) $reason='unknown';
    return $reason.' HTTP='.$http.' cURL='.$curl;
}

// Called inside the per-service lock. An unguessable marker in Marzban's note
// ties a later GET to exactly this POST; never adopt somebody else's account.
function kzmPaidMarzbanCreate($server,$remark,$volume,$days,$fid) {
    $p=$GLOBALS['kzmActivePayment']??null;
    if(!$p) throw new RuntimeException('Missing paid creation claim');
    // Legacy plans store volume/days as FLOAT: preserve fractional quotas/durations.
    if(!is_numeric($volume)||!is_numeric($days)||!is_finite((float)$volume)||!is_finite((float)$days)||
       $volume<0||$days<0||$volume*1073741824>PHP_INT_MAX||$days*86400>PHP_INT_MAX-time())
        throw new RuntimeException('Invalid purchased quota');
    $now=time();
    $snapshot=[
        'server'=>(int)$server,'remark'=>(string)$remark,'plan'=>(int)$fid,
        'volume'=>0+$volume,'days'=>0+$days,
        'data_limit'=>(int)round($volume*1073741824),'expire'=>$now+(int)round(86400*$days),
        'marker'=>'midgard-pay:'.$p['id'].':'.bin2hex(random_bytes(16)),
        'started_at'=>$now
    ];
    kzmPaymentPhase('marzban_create');
    kzmPaymentDetail((int)$p['id'],'create_snapshot='.json_encode($snapshot,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
    $result=addMarzbanUser($server,$remark,$volume,$days,$fid,null,$snapshot);
    if(!empty($result->success)) return $result;
    kzmPaymentDetail((int)$p['id'],'create_result='.kzmPaymentFailureLabel($result));
    if(empty($result->uncertain)) return $result;

    // A read-only recovery, NEVER a second POST. If it cannot prove the result,
    // the existing review_required guard keeps the invoice locked and money reserved.
    kzmPaymentPhase('marzban_verify_after_timeout');
    $live=getMarzbanUserInfo($server,$remark);
    $verified=kzmMarzbanPaidResult($live,$snapshot,true);
    if($verified===null){
        kzmPaymentDetail((int)$p['id'],'recovery=unverified '.kzmPaymentFailureLabel($live));
        return $result;
    }
    kzmPaymentDetail((int)$p['id'],'recovery=verified_existing_user');
    $verified->recovered=true;
    return $verified;
}

// Each account's order + capacity adjustment commit together, before any QR.
// The transid tag is internal, and deterministic for this invoice/account.
// It provides an idempotent checkpoint if PHP stops before final payment commit.
function kzmStorePaidPurchase(array $pay,int $seq,array $o,string $expected='processing'): int {
    global $connection;
    kzmRequirePurchaseSchema();
    $id=(int)$pay['id'];
    $uid=(string)$pay['user_id'];
    $count=max(1,(int)($pay['agent_count']??0));
    if($seq<1 || $seq>$count || $uid!==(string)$o['uid'] || (int)$pay['plan_id']!==(int)$o['fid'])
        throw new RuntimeException('Purchase snapshot mismatch');
    $tag='midgardpay:'.$id.':'.$seq;
    kzmPaymentPhase('local_order');
    $connection->begin_transaction();
    try {
        $locked=kzmRRows("SELECT user_id,type,state,plan_id,price,agent_count FROM pays WHERE id=? FOR UPDATE",'i',$id);
        if(count($locked)!==1 || $locked[0]['state']!==$expected || $locked[0]['type']!=='BUY_SUB'
            || (string)$locked[0]['user_id']!==$uid || (int)$locked[0]['plan_id']!==(int)$o['fid']
            || (int)$locked[0]['price']!==(int)$pay['price'] || max(1,(int)$locked[0]['agent_count'])!==$count)
            throw new RuntimeException('Purchase state changed');
        $rows=kzmRRows("SELECT id,userid,fileid,server_id,remark,transid,amount FROM orders_list
            WHERE transid=? OR (server_id=? AND remark=?)",'sis',$tag,(int)$o['server_id'],(string)$o['remark']);
        if($rows){
            $r=$rows[0];
            if(count($rows)!==1 || $r['transid']!==$tag || (string)$r['userid']!==$uid ||
               (int)$r['fileid']!==(int)$o['fid'] || (int)$r['server_id']!==(int)$o['server_id'] ||
               $r['remark']!==(string)$o['remark'] || (int)$r['amount']!==(int)$o['amount'])
                throw new RuntimeException('Existing local order does not belong to this purchase');
            $connection->commit();
            return (int)$r['id']; // order and capacity were already committed together
        }
        $s=kzmSql("INSERT INTO orders_list
            (userid,token,transid,fileid,server_id,inbound_id,remark,uuid,protocol,expire_date,link,amount,status,date,notif,rahgozar,agent_bought)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,1,?,0,?,?)",'sssiiisssisiiii',
            $uid,(string)$o['token'],$tag,(int)$o['fid'],(int)$o['server_id'],(int)$o['inbound_id'],
            (string)$o['remark'],(string)$o['uniqid'],(string)$o['protocol'],(int)$o['expire_date'],
            (string)$o['vray_link'],(int)$o['amount'],(int)$o['date'],(int)$o['rahgozar'],(int)$o['agent_bought']);
        $orderId=(int)$s->insert_id;$s->close();
        if($orderId<=0) throw new RuntimeException('Local order insert failed');
        $s=(int)$o['inbound_id']===0
            ? kzmSql("UPDATE server_info SET ucount=ucount-1 WHERE id=?",'i',(int)$o['server_id'])
            : kzmSql("UPDATE server_plans SET acount=acount-1 WHERE id=?",'i',(int)$o['fid']);
        $changed=$s->affected_rows;$s->close();
        if($changed!==1) throw new RuntimeException('Purchase capacity update failed');
        kzmPaymentDetail($id,'local_order_id='.$orderId.'; sequence='.$seq);
        $connection->commit();
        return $orderId;
    } catch(Throwable $e) {
        $connection->rollback();
        throw $e;
    }
}

function kzmPurchaseCheckComplete(array $p): void {
    if(($p['type']??'')!=='BUY_SUB') return;
    $n=max(1,(int)$p['count']);
    $rows=kzmRRows("SELECT transid FROM orders_list WHERE userid=? AND transid LIKE ?",
        'ss',(string)$p['uid'],'midgardpay:'.(int)$p['id'].':%');
    $actual=array_column($rows,'transid');
    $expected=[];
    for($i=1;$i<=$n;$i++) $expected[]='midgardpay:'.(int)$p['id'].':'.$i;
    sort($actual);sort($expected);
    if($actual!==$expected) throw new RuntimeException('Purchase local fulfillment is incomplete');
}

function kzmQueuePurchaseDelivery($uid,$links,$protocol,$remark,$volume,$days,$serverType,$subLink): void {
    $GLOBALS['kzmPurchaseDelivery'][]=compact('uid','links','protocol','remark','volume','days','serverType','subLink');
}

// Presentation is best effort, strictly AFTER the invoice is final. A failed
// QR/background/Telegram request cannot undo a sale. Fall back to the same text.
function kzmSendPurchaseDelivery(array $d): void {
    global $botState,$buttonValues,$botUrl;
    $escape=static fn($x)=>htmlspecialchars((string)$x,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $links=is_array($d['links'])&&$d['links']?$d['links']:[''];
    foreach($links as $link){
        $link=(string)$link;
        $caption="\n😍 سفارش جدید شما\n📡 پروتکل: ".$escape($d['protocol']).
            "\n🔮 نام سرویس: ".$escape($d['remark'])."\n🔋حجم سرویس: ".$escape($d['volume']).
            " گیگ\n⏰ مدت سرویس: ".$escape($d['days'])." روز\n";
        if(($botState['configLinkState']??'on')!=='off' && $d['serverType']!=='marzban')
            $caption.="\n💝 config : <code>".$escape($link)."</code>";
        if(($botState['subLinkState']??'off')==='on')
            $caption.="\n🌐 subscription : <code>".$escape($d['subLink'])."</code>";
        $keys=json_encode(['inline_keyboard'=>[[['text'=>$buttonValues['back_to_main'],'callback_data'=>'mainMenu']]]],JSON_UNESCAPED_UNICODE);
        $file=null;$sent=false;
        try {
            if($link==='') throw new RuntimeException('No QR content');
            require_once __DIR__.'/../phpqrcode/qrlib.php';
            if(!defined('IMAGE_WIDTH')) define('IMAGE_WIDTH',540);
            if(!defined('IMAGE_HEIGHT')) define('IMAGE_HEIGHT',540);
            $file=bin2hex(random_bytes(16)).'.png';
            $path=dirname(__DIR__).'/'.$file;
            QRcode::png($link,$path,'L',11,0);
            if(!is_file($path)||filesize($path)===0) throw new RuntimeException('QR generation failed');
            addBorderImage($path);
            $bg=imagecreatefromjpeg(__DIR__.'/QRCode.jpg');
            $qr=imagecreatefrompng($path);
            if($bg===false || $qr===false) throw new RuntimeException('QR background unavailable');
            if(!imagecopy($bg,$qr,300,300,0,0,imagesx($qr),imagesy($qr)) || !imagepng($bg,$path))
                throw new RuntimeException('QR image rendering failed');
            imagedestroy($bg);imagedestroy($qr);
            $r=sendPhoto($botUrl.$file,$caption,$keys,'HTML',$d['uid']);
            $sent=!empty($r->ok);
        } catch(Throwable $e) {
            error_log('MIDGARD purchase QR delivery failed: '.get_class($e).' line='.$e->getLine());
        } finally {
            if($file!==null && is_file(dirname(__DIR__).'/'.$file)) @unlink(dirname(__DIR__).'/'.$file);
        }
        if(!$sent){
            $r=sendMessage($caption,$keys,'HTML',$d['uid']);
            if(empty($r->ok)) error_log('MIDGARD purchase delivery uncertain; order is already registered');
        }
    }
}

function kzmFlushPurchaseDelivery(): void {
    $queue=$GLOBALS['kzmPurchaseDelivery']??[];
    unset($GLOBALS['kzmPurchaseDelivery']);
    foreach($queue as $d){
        try{kzmSendPurchaseDelivery($d);}
        catch(Throwable $e){error_log('MIDGARD purchase delivery error: '.get_class($e).' line='.$e->getLine());}
    }
}

// Serialize manual review/recovery commands against one another, including the
// existing /payresolve refund/retry/done command.
function kzmManualPayLock(int $id): string {
    $key='kzm_review_'.substr(hash('sha256',(string)($GLOBALS['dbName']??'').'|'.$id),0,48);
    $r=kzmRRows('SELECT GET_LOCK(?,0) AS ok','s',$key);
    if((int)($r[0]['ok']??0)!==1) throw new DomainException('عملیات بررسی دیگری برای این سفارش در حال اجراست.');
    return $key;
}
function kzmReleasePayLock(string $key): void {
    try{kzmRRows('SELECT RELEASE_LOCK(?) AS released','s',$key);}catch(Throwable $ignored){}
}

function kzmRecoveryPurchaseRow(int $id): array {
    $rows=kzmRRows("SELECT p.*,l.method AS log_method,l.stage AS log_stage,l.amount AS log_amount,
        l.user_id AS log_uid,l.actor_id AS log_actor,l.wallet_before AS log_before,l.detail AS log_detail,
        UNIX_TIMESTAMP(l.updated_at) AS log_time
        FROM pays p JOIN kzm_payment_log l ON l.pay_id=p.id WHERE p.id=?",'i',$id);
    $p=$rows[0]??null;
    $review=$p && $p['state']==='review_required' && $p['log_stage']==='review_required';
    // Hard-killed manual workers can leave processing. Only a stale recorded
    // remote attempt may be reviewed, never an active or merely reserved one.
    $stale=$p && $p['state']==='processing' && $p['log_stage']==='remote_started' &&
        (string)$p['log_actor']!=='0' && (int)$p['log_time']>0 && (int)$p['log_time']<time()-600;
    if(count($rows)!==1 || $p['type']!=='BUY_SUB' || (!$review && !$stale) ||
       !in_array($p['log_method'],['card','wallet'],true) ||
       (int)$p['price']!==(int)$p['log_amount'] || (string)$p['user_id']!==(string)$p['log_uid'] ||
       max(1,(int)$p['agent_count'])!==1)
        throw new DomainException('فقط خرید تکی اشتراک در وضعیت نیازمند بررسی با ثبت پرداخت معتبر قابل بازیابی است.');
    return $p;
}

function kzmRecoveryTarget(array $p): array {
    $targets=[];$snapshots=[];
    foreach(explode("\n",(string)$p['log_detail']) as $line){
        if(preg_match('/^server=([1-9][0-9]*); remark=([A-Za-z0-9_-]{3,100})$/D',$line,$m))
            $targets[]=['server'=>(int)$m[1],'remark'=>$m[2]];
        if(strpos($line,'create_snapshot=')===0){
            $x=json_decode(substr($line,16),true);
            if(!is_array($x)) throw new DomainException('مشخصات ثبت‌شده عملیات کامل نیست.');
            $snapshots[]=$x;
        }
    }
    if(count($targets)!==1 || count($snapshots)>1)
        throw new DomainException('هدف یکتای عملیات مرزبان در گزارش مشخص نیست؛ بررسی دستی لازم است.');
    $target=$targets[0];$snapshot=$snapshots[0]??null;
    if($snapshot!==null && ((int)($snapshot['server']??0)!==$target['server'] ||
        ($snapshot['remark']??null)!==$target['remark'] || (int)($snapshot['plan']??0)!==(int)$p['plan_id'] ||
        !preg_match('/^midgard-pay:'.(int)$p['id'].':[a-f0-9]{32}$/D',(string)($snapshot['marker']??'')) ||
        !isset($snapshot['volume'],$snapshot['days'],$snapshot['data_limit'],$snapshot['expire'],$snapshot['started_at']) ||
        !is_numeric($snapshot['volume']) || !is_numeric($snapshot['days']) ||
        !is_numeric($snapshot['data_limit']) || !is_numeric($snapshot['expire']) || !is_numeric($snapshot['started_at'])))
        throw new DomainException('شناسه عملیات با سفارش مطابقت ندارد.');
    return [$target,$snapshot];
}

function kzmRecoverPurchase(int $id,bool $confirm): void {
    global $connection,$from_id,$chat_id,$botState;
    if(!kzmIsManager() || (string)$from_id!==(string)$chat_id) return;
    $locks=[];$tx=false;$committed=false;
    try {
        $p=kzmRecoveryPurchaseRow($id);
        [$target,$snapshot]=kzmRecoveryTarget($p);
        if($confirm){
            kzmRequirePaymentSchema();kzmRequirePurchaseSchema();kzmRRequireSchema();kzmReferralEnsureSchema();
            $locks[]=kzmManualPayLock($id);
            $fresh=kzmRecoveryPurchaseRow($id);
            if($fresh['log_detail']!==$p['log_detail']) throw new DomainException('گزارش سفارش تغییر کرده؛ دوباره بررسی کنید.');
            $p=$fresh;
            // Same service lock as kzmPanelCall.
            $key='kzm_'.substr(hash('sha256',(string)($GLOBALS['dbName']??'').'|'.$target['server'].'|'.$target['remark']),0,56);
            if((int)(kzmRRows('SELECT GET_LOCK(?,0) AS ok','s',$key)[0]['ok']??0)!==1)
                throw new DomainException('عملیات دیگری روی این سرویس در حال اجراست.');
            $locks[]=$key;
        }
        $plans=kzmRRows('SELECT id,server_id,inbound_id,volume,days,protocol,rahgozar,title FROM server_plans WHERE id=?','i',(int)$p['plan_id']);
        $servers=kzmRRows('SELECT id,type,panel_url FROM server_config WHERE id=?','i',$target['server']);
        $plan=$plans[0]??null;$server=$servers[0]??null;
        if(count($plans)!==1 || count($servers)!==1 || $server['type']!=='marzban' ||
           (int)$plan['inbound_id']!==0 || (int)$plan['server_id']!==$target['server'])
            throw new DomainException('پلن و سرور اصلی با سفارش مطابقت ندارند.');
        $live=getMarzbanUserInfo($target['server'],$target['remark']);
        if(!is_object($live) || (string)($live->username??'')!==$target['remark'] || !isset($live->expire))
            throw new DomainException('اطلاعات اشتراک موجود از مرزبان دریافت نشد؛ هیچ تغییری انجام نشد.');
        if($snapshot!==null){
            $volume=0+$snapshot['volume'];$days=0+$snapshot['days'];
            $verified=kzmMarzbanPaidResult($live,$snapshot,true);
            $date=(int)$snapshot['started_at'];
        }else{
            // Legacy incident: there is no note marker. Require the exact target
            // recorded before the request, an actual invoice, matching quota and
            // creation time near the original attempt plus explicit manager approval.
            $custom=(int)$p['volume']!==0 || (int)$p['day']!==0;
            $volume=$custom?(int)$p['volume']:0+$plan['volume'];
            $days=$custom?(int)$p['day']:0+$plan['days'];
            $description=trim((string)($p['description']??''));
            if($description!=='' && $description!==$target['remark'])
                throw new DomainException('نام ثبت‌شده سفارش با سرویس یکسان نیست؛ بررسی دستی لازم است.');
            if(empty($live->created_at) || !is_string($live->created_at))
                throw new DomainException('زمان ساخت اشتراک قابل اثبات نیست؛ بررسی دستی لازم است.');
            try{$date=(new DateTimeImmutable($live->created_at,new DateTimeZone('UTC')))->getTimestamp();}
            catch(Throwable $e){throw new DomainException('زمان ساخت اشتراک قابل خواندن نیست.');}
            $logged=(int)$p['log_time'];
            if($logged<=0 || $date<(int)$p['request_date']-60 || abs($date-$logged)>600 ||
                abs((int)$live->expire-($date+$days*86400))>180)
                throw new DomainException('زمان ساخت یا تاریخ انقضای اشتراک با سفارش قدیمی هم‌خوانی ندارد.');
            $verified=kzmMarzbanPaidResult($live,[
                'remark'=>$target['remark'],'marker'=>(string)($live->note??''),
                'expire'=>(int)$live->expire,'data_limit'=>(int)round($volume*1073741824)
            ],false);
        }
        if($verified===null) throw new DomainException('شناسه، حجم، انقضا یا لینک اشتراک با سفارش تأیید نشد.');
        $uid=(string)$p['user_id'];
        if(count(kzmRRows('SELECT userid FROM users WHERE userid=?','s',$uid))!==1)
            throw new DomainException('حساب کاربر در ربات معتبر نیست.');
        $existing=kzmRRows('SELECT id,userid,transid,server_id,remark,fileid,amount FROM orders_list WHERE transid=? OR (server_id=? AND remark=?)',
            'sis','midgardpay:'.$id.':1',$target['server'],$target['remark']);
        if($existing && (count($existing)!==1 || (string)$existing[0]['userid']!==$uid ||
            $existing[0]['transid']!=='midgardpay:'.$id.':1' ||
            (int)$existing[0]['server_id']!==$target['server'] || $existing[0]['remark']!==$target['remark'] ||
            (int)$existing[0]['fileid']!==(int)$p['plan_id']||(int)$existing[0]['amount']!==(int)$p['price']))
            throw new DomainException('رکورد محلی متعارض وجود دارد؛ بازیابی خودکار مجاز نیست.');
        if(!$confirm){
            $msg="✅ اشتراک موجود و مشخصات خرید تأیید شد.\nسفارش: #".$id."\nکاربر: ".$uid.
                "\nنام سرویس: ".$target['remark']."\nمبلغ: ".number_format((int)$p['price'])." تومان".
                "\nحجم: ".$volume." گیگ\nمدت: ".$days." روز\nرکورد محلی: ".($existing?'قبلاً ثبت شده':'ثبت نشده').
                "\nهیچ مبلغی کسر یا برگردانده نشد.\nپس از بررسی نهایی برای بازیابی همین سرویس:\n/payrecover ".$id." CONFIRM";
            sendMessage($msg,null,null);
            return;
        }

        $token=str_replace('/sub/','',$verified->sub_link);
        if($token==='' || strlen($token)>1000) throw new DomainException('توکن اشتراک قابل ثبت نیست.');
        $o=[
            'uid'=>$uid,'token'=>$token,'fid'=>(int)$p['plan_id'],'server_id'=>$target['server'],'inbound_id'=>0,
            'remark'=>$target['remark'],'uniqid'=>$token,'protocol'=>$plan['protocol'],'expire_date'=>(int)$verified->expire,
            'vray_link'=>json_encode($verified->vray_links,JSON_THROW_ON_ERROR),'amount'=>(int)$p['price'],
            'date'=>$date,'rahgozar'=>(int)$plan['rahgozar'],'agent_bought'=>(int)$p['agent_bought']
        ];
        if($p['state']==='processing'){
            // The same remote service lock is held, the payment lock excludes
            // other managers, and the original worker has been stale >10 min.
            $connection->begin_transaction();$tx=true;
            $s=kzmSql("UPDATE pays SET state='review_required' WHERE id=? AND state='processing'",'i',$id);
            $n=$s->affected_rows;$s->close();
            if($n!==1) throw new RuntimeException('Stale payment state changed');
            $s=kzmSql("UPDATE kzm_payment_log SET stage='review_required' WHERE pay_id=? AND stage='remote_started'",'i',$id);
            $n=$s->affected_rows;$s->close();
            if($n!==1) throw new RuntimeException('Stale payment log changed');
            kzmPaymentDetail($id,'manual_stale_review');
            $connection->commit();$tx=false;
        }
        // Idempotent checkpoint: even if finalization aborts, a second confirm
        // recognizes this tag and cannot add another order or decrement twice.
        $orderId=kzmStorePaidPurchase($p,1,$o,'review_required');
        $connection->begin_transaction();$tx=true;
        $rows=kzmRRows("SELECT p.state,p.user_id,p.price,l.stage,l.method FROM pays p JOIN kzm_payment_log l ON l.pay_id=p.id WHERE p.id=? FOR UPDATE",'i',$id);
        $r=$rows[0]??null;
        if(count($rows)!==1 || $r['state']!=='review_required' || $r['stage']!=='review_required' ||
           $r['method']!==$p['log_method'] || (string)$r['user_id']!==$uid || (int)$r['price']!==(int)$p['price'])
            throw new RuntimeException('Recovery payment state changed');
        kzmPurchaseCheckComplete(['id'=>$id,'uid'=>$uid,'type'=>'BUY_SUB','count'=>1]);
        $state=$p['log_method']==='wallet'?'paid_with_wallet':'approved';
        $s=kzmSql("UPDATE pays SET state=? WHERE id=? AND state='review_required'",'si',$state,$id);
        $changed=$s->affected_rows;$s->close();
        if($changed!==1) throw new RuntimeException('Recovery finalization failed');
        $s=kzmSql("UPDATE kzm_payment_log SET stage='manual_done' WHERE pay_id=?",'i',$id);$s->close();
        kzmPaymentDetail($id,'manual_recovered_order='.$orderId.'; manager='.(string)$from_id);
        kzmRRecord($id);
        $referral=kzmReferralSettle($id);
        $connection->commit();$tx=false;$committed=true;
        foreach(array_reverse($locks) as $key) kzmReleasePayLock($key);
        $locks=[];
        sendMessage("✅ سفارش #".$id." بازیابی شد. اشتراک موجود ثبت شد؛ کسر مجدد کیف پول انجام نشد.",null,null);
        $subLink=($botState['subLinkState']??'off')==='on'?rtrim((string)$server['panel_url'],'/').$verified->sub_link:'';
        kzmSendPurchaseDelivery(['uid'=>$uid,'links'=>[$subLink],'protocol'=>$plan['protocol'],'remark'=>$target['remark'],
            'volume'=>$volume,'days'=>$days,'serverType'=>'marzban','subLink'=>$subLink]);
        $GLOBALS['kzmCompletedPayment']=['id'=>$id,'hash'=>(string)$p['hash_id'],'uid'=>$uid,'actor'=>(string)$from_id,
            'method'=>$p['log_method'],'amount'=>(int)$p['price'],'before'=>(int)$p['log_before'],'automatic'=>false,'manual_recovery'=>true];
        ownerSaleReport($uid,(int)$p['price'],'خرید',$p['log_method']==='wallet'?'کیف پول':'کارت‌به‌کارت',
            $target['remark'],$volume,$days,$plan['title']);
        if($referral) kzmReferralNotify($id,microtime(true)+12);
    } catch(Throwable $e) {
        if($tx) {try{$connection->rollback();}catch(Throwable $ignored){}}
        unset($GLOBALS['kzmCompletedPayment']);
        error_log('MIDGARD purchase recovery #'.$id.': '.get_class($e).' line='.$e->getLine());
        $msg=$committed?'سفارش بازیابی و پرداخت ثبت شد؛ ارسال اعلان نیازمند بررسی است.':
            ($e instanceof DomainException?$e->getMessage():'بازیابی نهایی نشد. مبلغ دوباره کسر نشد؛ سفارش را بررسی کنید.');
        sendMessage($msg,null,null);
    } finally {
        foreach(array_reverse($locks) as $key) kzmReleasePayLock($key);
    }
}
