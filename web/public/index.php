<?php
declare(strict_types=1);
define('MIDGARD_WEB_ENTRY',true);
require_once dirname(__DIR__).'/shared.php';
$cfg=mwConfig();
if(!$cfg || ($_SERVER['HTTP_HOST']??'')!==$cfg['host'] || ($_SERVER['HTTPS']??'')!=='on') {
    http_response_code(404);exit('Not found');
}
ini_set('display_errors','0');
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store, private, max-age=0');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'; worker-src 'self'; manifest-src 'self'");
ini_set('session.use_strict_mode','1');
ini_set('session.use_only_cookies','1');
session_name('__Host-midgardweb');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
session_start();
if(empty($_SESSION['csrf'])) $_SESSION['csrf']=bin2hex(random_bytes(32));
function e($s): string {return htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function money($n): string {return number_format((int)$n).' تومان';}
function csrf(): string {return '<input type="hidden" name="csrf" value="'.e($_SESSION['csrf']).'">';}
function actionForm(string $action,string $value,string $label,string $class='button'): string {
    return '<form method="post" class="action-form">'.csrf().'<input type="hidden" name="request_key" value="'.bin2hex(random_bytes(16)).'"><input type="hidden" name="action" value="'.e($action).'"><input type="hidden" name="value" value="'.e($value).'"><button class="'.e($class).'" type="submit">'.e($label).'</button></form>';
}
function redirectTo(string $page=''): void {header('Location: /'.($page!==''?'?page='.$page:''),true,303);exit;}
function flash(string $message): void {$_SESSION['flash']=$message;}
function member(string $uid): bool {
    global $botState;
    $channel=trim((string)($botState['lockChannel']??''));
    if(in_array($channel,['','0','off'],true))return true;
    $res=bot('getChatMember',['chat_id'=>$channel,'user_id'=>$uid]);
    $status=$res->result->status??'';
    return in_array($status,['member','administrator','creator'],true)||($status==='restricted'&&!empty($res->result->is_member));
}
function admitted(array $u): bool {
    global $botState;
    return ($botState['botState']??'on')==='on' && (($botState['requirePhone']??'off')!=='on'||!empty($u['phone']));
}
try {
    mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
    // Load only the shared domain functions, not the Telegram webhook dispatcher.
    define('MIDGARD_WEB_CORE',true);
    $from_id=0;$chat_id=0;$chat_type='private';$data=$text='';$update=null;$callbackId=null;$message_id=0;$markup=[];$time=time();
    require_once dirname(__DIR__,2).'/bot.php';
    require_once dirname(__DIR__).'/checkout.php';
    require_once dirname(__DIR__).'/session.php';
    $u=mwRememberUser();
    if($u&&!admitted($u))$u=null;
    if($u){
        $from_id=(string)$u['userid'];$chat_id=$from_id;
        $userInfo=mwRows('SELECT * FROM users WHERE userid=?','s',$from_id)[0];
        $username=$userInfo['username'];$first_name=$userInfo['name'];
        if(($_SESSION['uid']??'')!==$from_id){session_regenerate_id(true);$_SESSION=['uid'=>$from_id,'csrf'=>bin2hex(random_bytes(32))];}
    }
    if($_SERVER['REQUEST_METHOD']==='POST'){
        if(!is_string($_POST['csrf']??null)||!hash_equals($_SESSION['csrf'],$_POST['csrf'])) {http_response_code(403);exit('Invalid request');}
        $action=is_string($_POST['action']??null)?$_POST['action']:'';
        $v=is_string($_POST['value']??null)?$_POST['value']:'';
        if(in_array($action,['logout','logout_all'],true)){
            if($action==='logout_all'&&$u)mwExec('DELETE FROM kzm_web_sessions WHERE userid=?','s',(string)$u['userid']);
            mwRememberRevoke();
            $_SESSION=[];session_destroy();
            setcookie(session_name(),'', ['expires'=>1,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);redirectTo();
        }
        try {
            if($action==='login'){
                if(time()-(int)($_SESSION['login_try']??0)<3)throw new DomainException('چند ثانیه صبر کنید.');
                $_SESSION['login_try']=time();
                $id=mwConsume(trim($v));
                $new=$id?mwUser($id):null;
                if(!$new||!admitted($new)||!member($id))throw new DomainException('کد نامعتبر، مصرف‌شده یا منقضی است؛ دوباره از ربات کد بگیرید.');
                session_regenerate_id(true);
                mwRememberRevoke();mwRememberIssue($id);
                $_SESSION=['csrf'=>bin2hex(random_bytes(32)),'uid'=>$id];
                redirectTo('account');
            }
            if(!$u)throw new DomainException('ابتدا وارد حساب شوید.');
            $uid=(string)$u['userid'];
            if(in_array($action,['buy','wallet','renew','volume','day'],true)){
                $key=is_string($_POST['request_key']??null)?$_POST['request_key']:'';
                $name=is_string($_POST['service_name']??null)?trim($_POST['service_name']):'';
                $hash=mwInvoice($uid,$action,$v,$key,$name);
                header('Location: /?page=checkout&hash='.rawurlencode($hash),true,303);exit;
            }
            if($action==='coupon'){
                try{
                    $p=mwInvoiceRow($uid,$v);
                    $code=is_string($_POST['coupon']??null)?trim($_POST['coupon']):'';
                    if(!in_array($p['type'],['BUY_SUB','RENEW_ACCOUNT'],true)||kzmRFixedAgent($userInfo)||$code===''||strlen($code)>100)throw new DomainException('کد تخفیف قابل استفاده نیست.');
                    $r=kzmRCoupon((int)$p['id'],$code,$p['type']);flash($r['message']);
                }catch(DomainException $ex){flash($ex->getMessage());}
                header('Location: /?page=checkout&hash='.rawurlencode($v),true,303);exit;
            }
            if(in_array($action,['walletpay','card','receipt'],true)){
                try{
                    if($action==='walletpay'){mwWalletPay($uid,$v);flash('پرداخت با کیف پول انجام شد.');}
                    elseif($action==='card')mwIssueCard($uid,$v);
                    else{mwReceipt($uid,$v,$_FILES['receipt']??[]);flash('رسید برای پشتیبان ارسال شد؛ وضعیت را در همین صفحه پیگیری کنید.');}
                }catch(DomainException $ex){flash($ex->getMessage());}
                catch(Throwable $ex){error_log('Web checkout action failed: '.get_class($ex));flash('نتیجه قطعی نیست؛ وضعیت فاکتور را بررسی کنید و دوباره پرداخت نکنید.');}
                header('Location: /?page=checkout&hash='.rawurlencode($v),true,303);exit;
            }
            if(in_array($action,['revoke','delete'],true)&&ctype_digit($v)){
                if(($_POST['confirm']??'')!=='yes')throw new DomainException('تأیید عملیات الزامی است.');
                try {mwServiceMutation($uid,(int)$v,$action);flash($action==='delete'?'اشتراک حذف شد.':'لینک جدید دریافت شد.');if($action==='delete')redirectTo('account');}
                catch(DomainException $ex){flash($ex->getMessage());}
                catch(Throwable $ex){error_log('Web service mutation failed: '.get_class($ex));flash('نتیجه قطعی نیست؛ وضعیت سرویس را بررسی کنید.');}
                unset($_SESSION['last_live']);header('Location: /?page=service&id='.(int)$v,true,303);exit;
            }
            if(in_array($action,['auto_on','auto_off'],true)&&ctype_digit($v)){
                mwAutoToggle($uid,(int)$v,$action==='auto_on');flash('تنظیم تمدید خودکار ذخیره شد.');redirectTo('account');
            }
            throw new DomainException('درخواست معتبر نیست.');
        }catch(DomainException $ex){flash($ex->getMessage());}
        redirectTo($action==='login'?'login':($action==='buy'?'vpn':'account'));
    }
    if($_SERVER['REQUEST_METHOD']!=='GET'){http_response_code(405);exit;}
    $page=is_string($_GET['page']??null)?$_GET['page']:'home';
    if(!in_array($page,['home','vpn','digital','account','login','service','checkout','club','install'],true))$page='home';
    if(in_array($page,['account','service','checkout','club'],true)&&!$u)$page='login';
    $sales=($botState['sellState']??'off')==='on'&&($botState['botState']??'on')==='on';
    $plans=$sales&&$page==='vpn'?mwRows(mwPlanSql().' ORDER BY p.days,p.volume,p.id LIMIT 200'):[];
    if($u)foreach($plans as &$plan){$plan['net_price']=kzmRPrice($plan['price'],$plan['id'],$plan['server_id']);}unset($plan);
    $digital=$sales&&$page==='digital'&&($botState['digitalStoreEnabled']??'off')==='on'?mwRows('SELECT id,category,title,usd_cents FROM kzm_digital_plans WHERE active=1 ORDER BY category,id LIMIT 200'):[];
    $orders=$u&&$page==='account'?mwRows('SELECT o.id,o.remark,o.expire_date,p.title,a.enabled FROM orders_list o LEFT JOIN server_plans p ON p.id=o.fileid LEFT JOIN kzm_auto_service a ON a.order_id=o.id WHERE o.userid=? AND o.status=1 ORDER BY o.id DESC LIMIT 100','s',(string)$u['userid']):[];
    // Only the customer's own payment summaries, no receipt files or hashes.
    $payments=$u&&$page==='account'?mwRows('SELECT type,price,state,request_date FROM pays WHERE user_id=? AND (type IS NULL OR type<>\'APPLE_ID\') ORDER BY id DESC LIMIT 20','s',(string)$u['userid']):[];
    $checkout=null;$cards=[];$webOrders=[];$renewPlans=[];$volumePlans=[];$dayPlans=[];$club=null;
    if($page==='checkout'&&$u){
        $hash=is_string($_GET['hash']??null)?$_GET['hash']:'';
        try{$checkout=mwInvoiceRow((string)$u['userid'],$hash);if((int)$checkout['web_card_issued']>0&&$checkout['state']==='pending')$cards=kzmCardActive();}catch(DomainException $e){http_response_code(404);$page='account';$orders=[];$payments=[];}
    }
    if($u&&$page==='account')$webOrders=mwRows('SELECT p.hash_id,p.state,p.price,w.title FROM kzm_web_orders w JOIN pays p ON p.id=w.pay_id WHERE w.userid=? AND p.user_id=? ORDER BY p.id DESC LIMIT 50','ss',(string)$u['userid'],(string)$u['userid']);
    if($u&&$page==='club'){
        $rc=kzmRSettings();$stats=kzmRStats($from_id,$rc,(int)$userInfo['is_agent']===1);$club=kzmRCalc($userInfo,$stats,$rc);
        $club['invites']=(int)(mwRows('SELECT COUNT(*) AS n FROM users WHERE refered_by=?','s',$from_id)[0]['n']??0);
        $club['ref_total']=(int)(mwRows('SELECT COALESCE(SUM(reward_amount),0) AS n FROM kzm_referral_rewards WHERE inviter_id=? AND credited_at IS NOT NULL','s',$from_id)[0]['n']??0);
    }
    $liveOrder=null;$live=null;
    if($page==='service'&&$u){
        $id=is_string($_GET['id']??null)&&ctype_digit($_GET['id'])?(int)$_GET['id']:0;
        $liveOrder=mwOrder((string)$u['userid'],$id);
        if(!$liveOrder){http_response_code(404);$page='account';$orders=[];$payments=[];}
        else{
            try{
                $o=mwPaidOrder((string)$u['userid'],$id);
                if(($botState['renewAccountState']??'off')==='on')$renewPlans=kzmSvcPlans($o);
                if(($botState['increaseVolumeState']??'off')==='on')$volumePlans=mwRows('SELECT id,volume,price FROM increase_plan WHERE price>0 AND volume>0 ORDER BY volume');
                if(($botState['increaseTimeState']??'off')==='on')$dayPlans=mwRows('SELECT id,volume,price FROM increase_day WHERE price>0 AND volume>0 ORDER BY volume');
            }catch(Throwable $ignored){}
        }
        if($liveOrder&&time()-(int)($_SESSION['last_live']??0)>=5){
            $_SESSION['last_live']=time();
            try {
                $res=getMarzbanUser((int)$liveOrder['server_id'],(string)$liveOrder['remark']);
                if(is_object($res)&&($res->username??null)===$liveOrder['remark']&&isset($res->status)&&is_numeric($res->used_traffic??null)&&property_exists($res,'data_limit')){
                    $live=['subscription'=>(string)($res->subscription_url??''),'links'=>is_array($res->links??null)?$res->links:[],'status'=>(string)$res->status,'used'=>max(0,(int)$res->used_traffic),'limit'=>max(0,(int)$res->data_limit),'expire'=>(int)($res->expire??0),'last_online'=>property_exists($res,'online_at')?mwLastOnline($res->online_at):'نامشخص'];
                }
                if($live!==null&&str_starts_with($live['subscription'],'/')){
                    $server=kzmSvcServer(kzmSvcOrder($id,(string)$u['userid']));
                    $live['subscription']=rtrim($server['panel_url'],'/').$live['subscription'];
                }
            }catch(Throwable $ignored){error_log('MIDGARD web live service lookup failed');}
        }
    }
    if($liveOrder){
        foreach($renewPlans as &$r)$r['net_price']=kzmRPrice($r['price'],$r['id'],$liveOrder['server_id']);unset($r);
        foreach($volumePlans as &$r)$r['net_price']=kzmRPrice($r['price'],$liveOrder['fileid'],$liveOrder['server_id']);unset($r);
        foreach($dayPlans as &$r)$r['net_price']=kzmRPrice($r['price'],$liveOrder['fileid'],$liveOrder['server_id']);unset($r);
    }
}catch(Throwable $ex){error_log('MIDGARD WEB request failed: '.get_class($ex));http_response_code(503);exit('فروشگاه موقتاً در دسترس نیست. لطفاً بعداً دوباره تلاش کنید.');}
$notice=$_SESSION['flash']??'';unset($_SESSION['flash']);
$botUrl='https://t.me/'.$cfg['bot'];
$nav=['home'=>'خانه','vpn'=>'خرید VPN','account'=>'حساب های من','install'=>'نصب وب برنامه','digital'=>'خدمات دیجیتال'];
require_once dirname(__DIR__).'/qr.php';
require dirname(__DIR__).'/view.php';
