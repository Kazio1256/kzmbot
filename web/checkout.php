<?php
if(!defined('KZM_WEBHOOK_ENTRY')&&!defined('MIDGARD_WEB_ENTRY'))exit;
require_once __DIR__.'/shared.php';
function mwOrigin(string $hash): bool {return preg_match('/^mw[a-f0-9]{24}$/D',$hash)===1;}
function mwPolicy(string $type): void {
    global $botState;
    if(($botState['sellState']??'off')!=='on')throw new DomainException('فروش موقتاً غیرفعال است.');
    $flag=match(true){$type==='RENEW_ACCOUNT'=>'renewAccountState',str_starts_with($type,'INCREASE_VOLUME_')=>'increaseVolumeState',str_starts_with($type,'INCREASE_DAY_')=>'increaseTimeState',default=>null};
    if($flag!==null&&($botState[$flag]??'off')!=='on')throw new DomainException('این امکان فعلاً غیرفعال است.');
}
function mwPaidOrder(string $uid,int $oid): array {
    $o=kzmSvcOrder($oid,$uid);
    if((float)$o['amount']<=0&&empty($o['agent_bought']))throw new DomainException('این اشتراک قابل تمدید یا افزایش نیست.');
    if(kzmSvcServer($o)['type']!=='marzban')throw new DomainException('سرور معتبر نیست.');
    return $o;
}
function mwSnapshot(array $p): string {
    $type=(string)$p['type'];$uid=(string)$p['user_id'];
    $x=[$type,$uid,(int)$p['plan_id'],(int)$p['day'],(int)$p['volume'],(int)$p['kzm_reward_gross'],(string)$p['description']];
    if($type==='BUY_SUB'){
        $r=mwRows('SELECT id,server_id,inbound_id,protocol,days,volume,price,custom_sni FROM server_plans WHERE id=?','i',(int)$p['plan_id']);
        if(count($r)!==1)throw new DomainException('پلن حذف شده؛ با پشتیبانی تماس بگیرید.');
        $x[]=$r[0];
    }elseif($type==='RENEW_ACCOUNT'){
        $o=mwPaidOrder($uid,(int)$p['plan_id']);
        kzmRenewSnapshot($p,$o);
        $x[]=[(int)$o['server_id'],(string)$o['remark'],(string)$o['uuid']];
    }elseif(preg_match('/^INCREASE_(DAY|VOLUME)_([1-9][0-9]*)_([1-9][0-9]*)$/D',$type,$m)){
        $o=mwPaidOrder($uid,(int)$m[2]);
        $t=$m[1]==='DAY'?'increase_day':'increase_plan';
        $r=mwRows('SELECT id,volume,price FROM '.$t.' WHERE id=?','i',(int)$m[3]);
        if(count($r)!==1)throw new DomainException('پلن افزایشی حذف شده است.');
        $x[]=[(int)$o['server_id'],(string)$o['remark'],(string)$o['uuid'],$r[0]];
    }elseif($type!=='INCREASE_WALLET')throw new DomainException('نوع فاکتور معتبر نیست.');
    return hash('sha256',json_encode($x,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
}
function mwInvoice(string $uid,string $kind,string $v,string $request,string $name=''): string {
    global $connection,$userInfo,$botState;
    if(!preg_match('/^[a-f0-9]{32}$/D',$request))throw new DomainException('درخواست نامعتبر.');
    kzmRequirePaymentSchema();kzmRRequireSchema();
    $connection->begin_transaction();
    try {
        $users=mwRows('SELECT * FROM users WHERE userid=? FOR UPDATE','s',$uid);
        if(count($users)!==1||$users[0]['step']==='banned')throw new DomainException('حساب معتبر نیست.');
        $userInfo=$users[0];
        $old=mwRows('SELECT p.hash_id FROM kzm_web_orders w JOIN pays p ON p.id=w.pay_id WHERE w.request_key=? AND w.userid=? AND p.user_id=?','sss',$request,$uid,$uid);
        if($old){$connection->commit();return (string)$old[0]['hash_id'];}
        $type='';$pid=$volume=$days=$gross=$rp=$rs=0;$description='';$agent=0;
        if($kind==='buy'&&ctype_digit($v)){
            $p=mwPlan((int)$v);if(!$p)throw new DomainException('پلن فعال نیست.');
            $type='BUY_SUB';$pid=$rp=(int)$p['id'];$rs=(int)$p['server_id'];$gross=(int)$p['price'];$title=$p['title'];
            $agent=(int)$userInfo['is_agent']===1?1:0;
            if($name===''){$description=kzmNameAllocate('',$uid,$rs,true);}else{
                $description=kzmNameNormalize($name);
                if($description===''||kzmNameExists($description,$rs))throw new DomainException('نام معتبر نیست یا قبلاً استفاده شده است؛ نام دیگری انتخاب کنید.');
            }
        }elseif($kind==='wallet'&&ctype_digit($v)){
            $type='INCREASE_WALLET';$gross=(int)$v;$title='شارژ کیف پول';
            if($gross<5000||$gross>100000000||($botState['cartToCartState']??'off')!=='on')throw new DomainException('مبلغ شارژ یا روش پرداخت معتبر نیست.');
        }elseif(in_array($kind,['renew','volume','day'],true)&&preg_match('/^([1-9][0-9]*)_([1-9][0-9]*)$/D',$v,$m)){
            $o=mwPaidOrder($uid,(int)$m[1]);$rs=(int)$o['server_id'];
            if($kind==='renew'){
                $p=kzmSvcPlan($o,(int)$m[2]);$type='RENEW_ACCOUNT';$pid=(int)$o['id'];$rp=(int)$p['id'];
                $volume=(int)$p['volume'];$days=(int)$p['days'];$gross=(int)$p['price'];$description='KZMRENEW:'.$rp;
                $title='تمدید '.$o['remark'].' | '.$p['title'];
                if($days<=0||$volume<0)throw new DomainException('پلن تمدید معتبر نیست.');
            }else{
                $table=$kind==='volume'?'increase_plan':'increase_day';
                $r=mwRows('SELECT id,volume,price FROM '.$table.' WHERE id=?','i',(int)$m[2]);
                if(count($r)!==1||(float)$r[0]['volume']<=0)throw new DomainException('پلن افزایشی یافت نشد.');
                $type='INCREASE_'.strtoupper($kind).'_'.$o['id'].'_'.$r[0]['id'];$gross=(int)$r[0]['price'];$rp=(int)$o['fileid'];
                $title=($kind==='volume'?'افزایش حجم ':'افزایش زمان ').$o['remark'].' | '.$r[0]['volume'].($kind==='volume'?' گیگ':' روز');
            }
        }else throw new DomainException('محصول معتبر نیست.');
        mwPolicy($type);
        if($gross<=0||$gross>2147483647)throw new DomainException('مبلغ نامعتبر.');
        $price=$type==='INCREASE_WALLET'?$gross:kzmRPrice($gross,$rp,$rs);
        $hash='mw'.bin2hex(random_bytes(12));$now=time();
        $s=kzmSql("INSERT INTO pays(hash_id,description,user_id,type,plan_id,volume,day,price,request_date,state,agent_bought,kzm_reward_gross) VALUES(?,?,?,?,?,?,?,?,?,'pending',?,?)",
          'ssssiiiiiii',$hash,$description,$uid,$type,$pid,$volume,$days,$price,$now,$agent,$gross);
        $id=(int)$s->insert_id;$s->close();
        $pay=kzmPaymentRow($hash,true);
        if(!$pay)throw new RuntimeException('invoice creation failed');
        $sig=mwSnapshot($pay);
        mwExec('INSERT INTO kzm_web_orders(pay_id,userid,request_key,quote_sig,title,expires_at) VALUES(?,?,?,?,?,?)','issssi',$id,$uid,$request,$sig,mb_substr($title,0,255),$now+900);
        $connection->commit();return $hash;
    }catch(Throwable $e){$connection->rollback();throw $e;}
}
function mwInvoiceRow(string $uid,string $hash,bool $lock=false): array {
    if(!mwOrigin($hash))throw new DomainException('فاکتور معتبر نیست.');
    $r=mwRows('SELECT p.*,w.title AS web_title,w.expires_at AS web_expires,w.card_issued_at AS web_card_issued,w.quote_sig,w.receipt_sha FROM pays p JOIN kzm_web_orders w ON w.pay_id=p.id WHERE p.hash_id=? AND p.user_id=? AND w.userid=?'.($lock?' FOR UPDATE':''),'sss',$hash,$uid,$uid);
    if(count($r)!==1)throw new DomainException('فاکتور یافت نشد.');
    return $r[0];
}
function mwValidateClaim(array $p,string $method): void {
    $w=mwInvoiceRow((string)$p['user_id'],(string)$p['hash_id'],true);
    if(!hash_equals($w['quote_sig'],mwSnapshot($p)))throw new DomainException('مشخصات پلن تغییر کرده؛ برای بررسی با مدیریت تماس بگیرید.');
    if($method==='wallet'){
        if(!defined('MIDGARD_WEB_CORE')||(int)$w['web_card_issued']!==0||(int)$w['web_expires']<=time()||$p['type']==='INCREASE_WALLET')throw new DomainException('فاکتور برای پرداخت کیف پول معتبر نیست.');
        mwPolicy($p['type']);
    }elseif($method==='card'&&((int)$w['web_card_issued']===0||empty($w['receipt_sha'])))throw new DomainException('رسید وب معتبر نیست.');
}
function mwWalletPay(string $uid,string $hash): void {
    global $from_id;
    $p=mwInvoiceRow($uid,$hash);
    if($p['state']!=='pending')throw new DomainException('این سفارش قبلاً پرداخت شده یا در حال بررسی است.');
    if((int)$p['web_card_issued']!==0)throw new DomainException('برای این سفارش شماره کارت دریافت کرده‌اید؛ دوباره پرداخت نکنید.');
    $fn=match(true){$p['type']==='BUY_SUB'=>'kzmApproveBuy',$p['type']==='RENEW_ACCOUNT'=>'kzmApproveRenew',str_starts_with($p['type'],'INCREASE_VOLUME_')=>'kzmApproveVolume',str_starts_with($p['type'],'INCREASE_DAY_')=>'kzmApproveDay',default=>null};
    if(!$fn)throw new DomainException('پرداخت کیف پول برای این سفارش مجاز نیست.');
    try{$fn([1=>$hash],'wallet');}
    catch(Throwable $e){if(!empty($GLOBALS['kzmActivePayment']))kzmPaymentShutdown();throw $e;}
    $after=mwInvoiceRow($uid,$hash);
    if($after['state']!=='paid_with_wallet')throw new DomainException('نتیجه پرداخت قطعی نیست؛ وضعیت فاکتور را بررسی کنید.');
}
function mwIssueCard(string $uid,string $hash): void {
    global $connection,$botState;
    $connection->begin_transaction();
    try {
        $p=mwInvoiceRow($uid,$hash,true);
        if($p['state']!=='pending')throw new DomainException('فاکتور در انتظار پرداخت نیست.');
        if((int)$p['web_card_issued']===0){
            mwPolicy($p['type']);
            if(($botState['cartToCartState']??'off')!=='on'||(int)$p['price']<=0||!kzmCardActive()||(int)$p['web_expires']<=time()||!hash_equals($p['quote_sig'],mwSnapshot($p)))throw new DomainException('فاکتور یا کارت معتبر نیست؛ دوباره فاکتور بگیرید.');
            mwExec('UPDATE kzm_web_orders SET card_issued_at=? WHERE pay_id=? AND card_issued_at=0','ii',time(),(int)$p['id']);
        }
        $connection->commit();
    }catch(Throwable $e){$connection->rollback();throw $e;}
}
function mwReceipt(string $uid,string $hash,array $upload): void {
    global $connection;
    if(($upload['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||!is_string($upload['tmp_name']??null)||!is_uploaded_file($upload['tmp_name']))throw new DomainException('تصویر رسید معتبر نیست.');
    $path=$upload['tmp_name'];$size=filesize($path);
    if($size===false||$size<1||$size>5*1024*1024)throw new DomainException('حداکثر حجم تصویر ۵ مگابایت است.');
    $mime=(new finfo(FILEINFO_MIME_TYPE))->file($path);
    $info=@getimagesize($path);
    if(!in_array($mime,['image/png','image/jpeg'],true)||!$info||($info['mime']??'')!==$mime||$info[0]*$info[1]>20000000)throw new DomainException('فقط تصویر JPEG یا PNG معتبر پذیرفته می‌شود.');
    $digest=hash_file('sha256',$path);
    if(!is_string($digest))throw new DomainException('خواندن تصویر ممکن نیست.');
    $connection->begin_transaction();
    try {
        $p=mwInvoiceRow($uid,$hash,true);
        if($p['state']!=='pending'||(int)$p['web_card_issued']===0)throw new DomainException('فاکتور قابل ارسال رسید نیست.');
        if($p['receipt_sha']!==null&&!hash_equals($p['receipt_sha'],$digest))throw new DomainException('رسید دیگری قبلاً ثبت شده است.');
        mwExec('UPDATE kzm_web_orders SET receipt_sha=? WHERE pay_id=?','si',$digest,(int)$p['id']);
        $connection->commit();
    }catch(Throwable $e){$connection->rollback();if((int)$e->getCode()===1062)throw new DomainException('این تصویر قبلاً ثبت شده است.');throw $e;}
    $approve=match(true){$p['type']==='BUY_SUB'=>'accept',$p['type']==='INCREASE_WALLET'=>'approvePayment',$p['type']==='RENEW_ACCOUNT'=>'approveRenewAcc',str_starts_with($p['type'],'INCREASE_VOLUME_')=>'approveIncreaseVolume',str_starts_with($p['type'],'INCREASE_DAY_')=>'approveIncreaseDay',default=>null};
    if(!$approve)throw new DomainException('نوع سفارش نامعتبر.');
    $keys=json_encode(['inline_keyboard'=>[[['text'=>'✅ تأیید پس از بررسی بانک','callback_data'=>$approve.$hash],['text'=>'❌ رد رسید','callback_data'=>'decline'.$uid]]]],JSON_UNESCAPED_UNICODE);
    $caption=kzmREscape("رسید فروشگاه وب MIDGARD\n".$p['web_title']."\nکاربر: ".$uid."\nمبلغ: ".number_format((int)$p['price'])." تومان\nشناسه: ".$hash."\nواریز بانکی را قبل از تأیید بررسی کنید.");
    kzmReceiptSend($hash,new CURLFile($path,$mime,$mime==='image/png'?'receipt.png':'receipt.jpg'),$caption,$keys,receiptSupportId());
}
function mwAutoToggle(string $uid,int $oid,bool $enabled): void {
    global $botState;
    kzmAsSchema();$o=kzmAsOrder($oid,$uid);
    if(!$o||!kzmAsPaid($o)||!kzmAsServer($o))throw new DomainException('اشتراک قابل مدیریت نیست.');
    $key=kzmAsLock($o);
    if(!kzmAsAcquire($key))throw new DomainException('عملیات دیگری در حال اجراست.');
    try{
        $o=kzmAsOrder($oid,$uid);
        if(!$o||!($server=kzmAsServer($o)))throw new DomainException('اشتراک یافت نشد.');
        $identity=kzmAsIdentity($o,$server);
        if(!$enabled){kzmAsWrite('UPDATE kzm_auto_service SET enabled=0,due_at=0,next_try=0 WHERE order_id=? AND identity_hash=?','is',$oid,$identity);return;}
        $p=kzmAsPlan($o);$v=kzmAsVolumePlan();
        if(!$p||((int)$p['volume']>0&&!$v)||($botState['walletState']??'')!=='on'||($botState['sellState']??'')!=='on'||($botState['renewAccountState']??'')!=='on'||((int)$p['volume']>0&&($botState['increaseVolumeState']??'')!=='on'))throw new DomainException('تمدید خودکار در دسترس نیست.');
        kzmAsWrite("INSERT INTO kzm_auto_service(order_id,identity_hash,enabled,due_at) VALUES(?,?,1,UNIX_TIMESTAMP()) ON DUPLICATE KEY UPDATE due_at=IF(enabled=1 AND identity_hash=VALUES(identity_hash) AND due_at>0,due_at,UNIX_TIMESTAMP()),next_try=0,last_notice=0,notice_reason='',identity_hash=VALUES(identity_hash),enabled=1",'is',$oid,$identity);
    }finally{kzmAsRelease($key);}
}

function mwServiceMutation(string $uid,int $id,string $action): void {
    global $botState,$connection;
    if(!in_array($action,['revoke','delete'],true))throw new DomainException('درخواست نامعتبر است.');
    if($action==='revoke'&&($botState['renewConfigLinkState']??'off')!=='on')throw new DomainException('دریافت لینک جدید غیرفعال است.');
    $o=kzmSvcOrder($id,$uid);$lock=kzmAsLock($o);
    if(!kzmAsAcquire($lock))throw new DomainException('عملیات دیگری روی سرویس در حال اجراست.');
    try {
        $fresh=kzmSvcOrder($id,$uid);
        if(kzmAsLock($fresh)!==$lock)throw new DomainException('مشخصات سرویس تغییر کرده است.');
        $o=$fresh;$sid=(int)$o['server_id'];$remark=(string)$o['remark'];
        if(kzmSvcServer($o)['type']!=='marzban')throw new DomainException('سرور مرزبان نیست.');
        kzmAsBlockManualMutation($sid,$remark);
        if(mwRows("SELECT id FROM pays WHERE user_id=? AND plan_id=? AND type IN ('RENEW_ACCOUNT','INCREASE_VOLUME','INCREASE_DAY') AND state IN ('pending','processing','review_required') LIMIT 1",'si',$uid,$id))throw new DomainException('ابتدا وضعیت فاکتور باز این سرویس را مشخص کنید.');
        if($action==='revoke'){
            $before=getMarzbanUser($sid,$remark);$old=kzmMarzbanSubscription($before->subscription_url??'');
            if(($before->username??null)!==$remark||$old===null)throw new DomainException('لینک فعلی قابل بررسی نیست.');
            $r=renewMarzbanUUID($sid,$remark);$path=kzmMarzbanSubscription($r->subscription_url??'');
            if(($r->username??null)!==$remark||$path===null||$path===$old||!is_array($r->links??null))throw new DomainException('تغییر لینک تأیید نشد؛ وضعیت سرویس را بررسی کنید.');
            mwExec('UPDATE orders_list SET link=?,token=? WHERE id=? AND userid=?','ssis',json_encode($r->links,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),substr($path,5),$id,$uid);
        }else{
            $r=deleteMarzban($sid,$remark);
            if(empty($r->success))throw new DomainException('حذف سرویس در مرزبان تأیید نشد.');
            $connection->begin_transaction();
            try {
                if(mwExec('DELETE FROM orders_list WHERE id=? AND userid=? AND server_id=? AND remark=?','isis',$id,$uid,$sid,$remark)!==1)throw new RuntimeException('Order deletion conflict');
                mwExec('UPDATE server_info SET ucount=ucount+1 WHERE id=?','i',$sid);
                mwExec('UPDATE kzm_auto_service SET enabled=0,due_at=0,next_try=0 WHERE order_id=?','i',$id);
                $connection->commit();
            }catch(Throwable $e){$connection->rollback();throw $e;}
        }
    }finally{kzmAsRelease($lock);}
}
function mwLastOnline($raw): string {
    if($raw===null||$raw==='')return 'هنوز ثبت نشده';
    try {$t=is_numeric($raw)?(int)$raw:(new DateTimeImmutable((string)$raw,new DateTimeZone('UTC')))->getTimestamp();
        if($t<=0)return 'نامشخص';
        return (new DateTimeImmutable('@'.$t))->setTimezone(new DateTimeZone('Asia/Tehran'))->format('Y/m/d H:i:s').' (به وقت ایران)';
    }catch(Throwable $e){return 'نامشخص';}
}
