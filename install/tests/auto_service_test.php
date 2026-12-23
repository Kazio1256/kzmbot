<?php
// Offline deterministic unit and transaction-control tests. No DB, API,
// credentials or production writes. Run: php install/tests/auto_service_test.php
if(PHP_SAPI!=='cli')exit;
define('KZM_WEBHOOK_ENTRY',true);
require __DIR__.'/../../settings/auto_service.php';
function check($ok,$msg){if(!$ok)throw new RuntimeException('FAIL: '.$msg);echo "PASS $msg\n";}
$now=time();$gb=1073741824;
$p=['kind'=>'found','status'=>'active','expire'=>$now+86401,'limit'=>20*$gb,'used'=>18*$gb];
check(kzmAsDue($p,$now)==='volume','2 GiB inclusive');
$p['used']--;check(kzmAsDue($p,$now)===null,'one byte above threshold');
$p['expire']=$now+86400;check(kzmAsDue($p,$now)==='renew','24h inclusive');
$p['used']=20*$gb;check(kzmAsDue($p,$now)==='renew','renewal wins when both due');
$p['status']='disabled';check(kzmAsDue($p,$now)===null,'disabled never charged');
$p['status']='on_hold';check(kzmAsDue($p,$now)===null,'on-hold never charged');
$p=['kind'=>'found','status'=>'active','expire'=>0,'limit'=>0,'used'=>100];check(kzmAsDue($p,$now)===null,'unlimited never charged');
$p=['kind'=>'found','status'=>'limited','expire'=>$now+90000,'limit'=>20*$gb,'used'=>20*$gb];check(kzmAsDue($p,$now)==='volume','limited service may recover');
$p['status']='expired';$p['expire']=$now-1;check(kzmAsDue($p,$now)==='renew','expired service may recover');
check(kzmAsDue(['kind'=>'unknown'],$now)===null,'unknown snapshot never charged');
$o=['id'=>4,'userid'=>'101','server_id'=>2,'fileid'=>3,'remark'=>'sample','date'=>(string)($now-10000),'uuid'=>'X','transid'=>'legacy','amount'=>1000,'status'=>1,'agent_bought'=>0,'inbound_id'=>0,'expire_date'=>$now+90000];
$server=['id'=>2,'type'=>'marzban','panel_url'=>'https://example.invalid','username'=>'stub'];
$originalIdentity=kzmAsIdentity($o,$server);
$o2=$o;$o2['fileid']=999;check(kzmAsIdentity($o2,$server)===$originalIdentity,'preference survives plan renewal');
$o2['userid']='102';check(kzmAsIdentity($o2,$server)!==$originalIdentity,'preference does not transfer to another user');
$live=(object)['username'=>$o['remark'],'status'=>'active','created_at'=>date(DATE_ATOM,(int)$o['date']),'data_limit'=>20*$gb,'used_traffic'=>18*$gb,'expire'=>$o['expire_date']];
check(kzmAsSnapshot($live,$o)!==null,'verified live snapshot');
$bad=clone $live;$bad->username='other';check(kzmAsSnapshot($bad,$o)===null,'foreign panel identity rejected');
$bad=clone $live;$bad->created_at=date(DATE_ATOM,$now+200000);check(kzmAsSnapshot($bad,$o)===null,'recreated remote account rejected');
$bad=clone $live;$bad->expire=$now-100;check(kzmAsSnapshot($bad,$o)===null,'conflicting expiry rejected by default');
check(kzmAsExpiryBehindLocal(kzmAsSnapshot($bad,$o,true),$o,$now),'worker can inspect a shortened expiry without weakening default');
$foreign=clone $bad;$foreign->username='other';check(kzmAsSnapshot($foreign,$o,true)===null,'shortened-expiry exception cannot bypass identity');

$keys=kzmAsKeys(4);
check(array_column(array_column($keys,0),'style')===['success','primary','success','danger'],'menu colors');
check(kzmAsAllowed(['botState'=>'on','sellState'=>'on','walletState'=>'off','renewAccountState'=>'on'],'renew')===false,'wallet switch respected');

// Minimal SQL adapter: validates bind arity, records any debits, mutations,
// committed sale/reward events and simulates rollback. Unexpected SQL fails.
class FakeDb {
    public $backup=null;
    function begin_transaction(){global $state;if($this->backup!==null)throw new RuntimeException('nested transaction');$this->backup=$state;}
    function commit(){$this->backup=null;}
    function rollback(){global $state;if($this->backup!==null){$state=$this->backup;$this->backup=null;}}
}
class FakeStmt {public $affected_rows=1;public $insert_id=0;function close(){}}
$connection=new FakeDb();$dbName='test';$botState=['botState'=>'on','sellState'=>'on','walletState'=>'on','renewAccountState'=>'on','increaseVolumeState'=>'on'];
function kzmRSettings(){return [];}
function kzmRStats($uid,$cfg,$agent){return [];}
function kzmRPlanCap($plan){return 40;}
function kzmRCalc($u,$stats,$cfg,$plan,$server,$cap){return ['rate_units'=>500000];}
function kzmRNetAtUnits($gross,$rate){return $gross-intdiv($gross*$rate,10000000);}
function kzmRMoney($v){return (string)$v.' toman';}
function kzmREscape($v){return htmlspecialchars((string)$v);}
function kzmReferralReserve($p,$u){global $state;if($p['type']==='RENEW_ACCOUNT')$state['ref_reserved']++;}
function kzmReferralSettle($id){global $state;$state['ref_credited']=$state['ref_reserved'];}
function kzmRRecord($id){global $state;$state['sales']++;}
function bot($method,$d,$ms){global $state;$state['messages']++;$state['last_message']=$d;return (object)['ok'=>empty($state['telegram_fail'])];}
function getMarzbanUser($server,$remark){
    global $state;
    $state['reads']=($state['reads']??0)+1;
    $live=clone $state['live'];
    if($state['reads']===2&&$state['fail']==='changed_second_read')$live->expire=$state['order']['expire_date'];
    return $live;
}
function editMarzbanConfig($server,$info,$token,$guard){
    global $state,$gb;
    $state['attempts']++;
    if($state['fail']==='timeout')return (object)['success'=>false];
    if($state['fail']==='changed')return (object)['success'=>false,'reason'=>'auto_snapshot_changed'];
    if(isset($info['days'])){$state['live']->expire=time()+$info['days']*86400;$state['live']->data_limit=$info['volume']*$gb;$state['live']->used_traffic=0;}
    else $state['live']->data_limit+=$gb;
    return (object)['success'=>true,'expire'=>$state['live']->expire,'data_limit'=>$state['live']->data_limit];
}
function kzmRRows($sql,$types='',...$a){
    global $state,$botState;
    if(substr_count($sql,'?')!==count($a)||strlen($types)!==count($a))throw new RuntimeException('read bind mismatch '.$sql);
    if(str_contains($sql,"TABLE_NAME='kzm_warn_state'"))return [['e'=>'InnoDB']];
    if(str_contains($sql,'SELECT identity_hash,state_json,deleted_at FROM kzm_warn_state'))return isset($state['warning_row'])?[$state['warning_row']]:[];
    if(str_contains($sql,'GET_LOCK'))return [['ok'=>$state['lock']?1:0]];
    if(str_contains($sql,'RELEASE_LOCK'))return [['ok'=>1]];
    if(str_contains($sql,'SELECT * FROM orders_list'))return [$state['order']];
    if(str_contains($sql,'SELECT * FROM server_config'))return [$state['server']];
    if(str_contains($sql,'SELECT COUNT(*) AS n FROM orders_list'))return [['n'=>1]];
    if(str_contains($sql,'SELECT * FROM kzm_auto_service'))return $state['pref']['enabled']&&(!str_contains($sql,'due_at>0')||$state['pref']['due_at']>0)?[$state['pref']]:[];
    if(str_contains($sql,'SELECT * FROM users'))return [['userid'=>'101','wallet'=>$state['wallet'],'is_agent'=>0,'step'=>'none']];
    if(str_contains($sql,'SELECT type,plan_id,description FROM pays'))return $state['pay']&&$state['pay']['state']==='review_required'?[['type'=>$state['pay']['type'],'plan_id'=>$state['pay']['plan_id'],'description'=>'']]:[];
    if(str_contains($sql,"SELECT value FROM setting"))return [['value'=>json_encode($botState)]];
    if(str_contains($sql,'SELECT * FROM server_plans'))return [['id'=>3,'price'=>10000,'volume'=>20,'days'=>30]];
    if(str_contains($sql,'SELECT p.id FROM pays p'))return !empty($state['recent_renewal'])?[['id'=>99]]:[];
    if(str_contains($sql,'SELECT id,description,volume,day,plan_id,type FROM pays'))return [];
    if(str_contains($sql,'SELECT id,price FROM increase_plan'))return [['id'=>7,'price'=>3000]];
    if(str_contains($sql,'SELECT p.user_id,p.price,p.state,l.stage'))return $state['event']==='processing'?[['user_id'=>'101','price'=>$state['pay']['price'],'state'=>$state['pay']['state'],'stage'=>$state['stage'],'order_id'=>4]]:[];
    throw new RuntimeException('Unexpected read '.$sql);
}
function kzmSql($sql,$types='',...$a){
    global $state;
    if(substr_count($sql,'?')!==count($a)||strlen($types)!==count($a))throw new RuntimeException('write bind mismatch '.$sql);
    $s=new FakeStmt();
    if(str_contains($sql,'wallet=wallet-'))$state['wallet']-=$a[0];
    elseif(str_starts_with($sql,'INSERT INTO kzm_warn_state'))$state['warning_row']=['identity_hash'=>$a[1],'state_json'=>$a[2],'deleted_at'=>0];
    elseif(str_contains($sql,'wallet=wallet+'))$state['wallet']+=$a[0];
    elseif(str_starts_with($sql,'INSERT INTO pays')){$s->insert_id=1;$state['pay']=['price'=>$a[7],'type'=>$a[3],'plan_id'=>$a[4],'state'=>'processing'];}
    elseif(str_starts_with($sql,'INSERT INTO kzm_payment_log'))$state['stage']='reserved';
    elseif(str_starts_with($sql,'INSERT INTO kzm_auto_service_events'))$state['event']='processing';
    elseif(str_contains($sql,"SET stage='remote_started'"))$state['stage']='remote_started';
    elseif(str_contains($sql,"SET stage='reserved'"))$state['stage']='reserved';
    elseif(str_contains($sql,"SET stage='completed'"))$state['stage']='completed';
    elseif(str_contains($sql,'SET stage=? WHERE pay_id'))$state['stage']=$a[0];
    elseif(str_contains($sql,"SET state='paid_with_wallet'"))$state['pay']['state']='paid_with_wallet';
    elseif(str_contains($sql,'UPDATE pays SET state=?'))$state['pay']['state']=$a[0];
    elseif(str_contains($sql,'UPDATE orders_list SET expire_date='))$state['order']['expire_date']=$a[0];
    elseif(str_contains($sql,'UPDATE orders_list SET notif=0')){}
    elseif(str_starts_with($sql,'INSERT INTO increase_order'))$state['legacy_sales']++;
    elseif(str_contains($sql,"SET target_expire=?,outcome='completed'"))$state['event']='completed';
    elseif(str_contains($sql,'SET outcome=?,next_notice=0'))$state['event']=$a[0];
    elseif(str_contains($sql,'SET next_try=?,due_at=0,enabled=')){$state['pref']['due_at']=0;if(!$a[1])$state['pref']['enabled']=0;}
    elseif(str_contains($sql,'SET due_at=0,next_try='))$state['pref']['due_at']=0;
    elseif(str_contains($sql,'SET due_at=0 WHERE'))$state['pref']['due_at']=0;
    elseif(str_contains($sql,'SET next_try=?'))$state['pref']['next_try']=$a[0];
    elseif(str_contains($sql,'SET last_notice=?')){$state['pref']['last_notice']=$a[0];$state['pref']['notice_reason']=$a[1];}
    elseif(str_contains($sql,"kzm_referral_rewards SET stage='skipped'"))$state['ref_reserved']=0;
    else throw new RuntimeException('Unexpected write '.$sql);
    return $s;
}
function scenario($type,$wallet=50000,$fail='',$lock=true){
    global $state,$o,$server,$live,$now,$originalIdentity;
    $s=clone $live;$order=$o;
    if($type==='renew'){$s->expire=$now+30;$order['expire_date']=$s->expire;}
    if($type==='renew_shortened'){$s->expire=$now+30;}
    if($type==='renew_expired'){$s->expire=$now-1;$s->status='expired';}
    $state=['order'=>$order,'server'=>$server,'live'=>$s,'wallet'=>$wallet,'pay'=>null,'stage'=>'','event'=>'','attempts'=>0,'fail'=>$fail,'lock'=>$lock,'sales'=>0,'legacy_sales'=>0,'ref_reserved'=>0,'ref_credited'=>0,'messages'=>0,
        'recent_renewal'=>$fail==='recent_renewal','pref'=>['order_id'=>4,'identity_hash'=>$originalIdentity,'enabled'=>1,'due_at'=>$now,'next_try'=>0,'last_notice'=>0,'notice_reason'=>'']];
    kzmAsProcess($state['pref']);
}
scenario('volume');
check($state['wallet']===47150&&$state['attempts']===1&&$state['sales']===1&&$state['event']==='completed'&&$state['live']->data_limit===21*$gb&&$state['ref_credited']===0,'volume debit, discount, +1GiB, sale; no referral');
kzmAsProcess($state['pref']);check($state['attempts']===1&&$state['wallet']===47150,'same consumed queue not charged twice');
scenario('renew');
check($state['wallet']===40500&&$state['attempts']===1&&$state['sales']===1&&$state['legacy_sales']===1&&$state['ref_credited']===1&&$state['live']->used_traffic===0&&$state['live']->data_limit===20*$gb,'renewal uses plan, no rollover, discount and referral');
scenario('renew_shortened');
check($state['wallet']===40500&&$state['attempts']===1&&$state['reads']===2&&$state['event']==='completed'&&$state['order']['expire_date']>$now+29*86400,'manually shortened expiry renews after two matching panel reads');
kzmAsProcess($state['pref']);check($state['attempts']===1&&$state['wallet']===40500,'manually shortened expiry not charged twice');
scenario('renew_expired');
check($state['wallet']===40500&&$state['attempts']===1&&$state['event']==='completed','manually expired service renews after confirmation');
scenario('renew_shortened',50000,'recent_renewal');
check($state['attempts']===0&&$state['wallet']===50000&&$state['pay']===null,'recent paid renewal blocks short stale panel expiry');
scenario('renew_shortened',50000,'changed_second_read');
check($state['attempts']===0&&$state['reads']===2&&$state['wallet']===50000&&$state['pay']===null,'disagreeing second panel snapshot does not debit');
scenario('renew_shortened',2000);
check($state['attempts']===0&&$state['wallet']===2000&&$state['pay']===null&&$state['messages']===1&&$state['order']['expire_date']===$o['expire_date'],'manual expiry reduction with low wallet warns only, retains local deletion protection');
scenario('volume',1000);
check($state['wallet']===1000&&$state['attempts']===0&&$state['pay']===null&&$state['messages']===1,'insufficient wallet never debits');
kzmAsProcess($state['pref']);check($state['messages']===1,'low wallet notification cooldown');
$state['wallet']=10000;kzmAsProcess($state['pref']);check($state['wallet']===7150&&$state['attempts']===1,'retries successfully after wallet funding');
scenario('volume',50000,'timeout');
check($state['wallet']===47150&&$state['event']==='review_required'&&$state['pay']['state']==='review_required'&&$state['pref']['enabled']===0,'ambiguous remote stops automatic and holds reserved funds for review');
kzmAsProcess($state['pref']);check($state['attempts']===1,'ambiguous result not replayed');
scenario('volume',50000,'changed');
check($state['wallet']===50000&&$state['event']==='released'&&$state['pay']['state']==='declined','proven read-only guard failure refunds');
scenario('volume',50000,'',false);
check($state['wallet']===50000&&$state['attempts']===0,'busy shared lock prevents financial mutation');
// Simulate hard kill immediately after the atomic wallet reservation, before
// any remote mutation. Recovery is idempotent and restores funds only once.
scenario('volume',50000,'',false);
$state['lock']=true;$snap=kzmAsSnapshot($state['live'],$state['order']);
$job=kzmAsReserve($state['pref'],$state['order'],$state['server'],$snap,'volume',['id'=>7,'price'=>3000]);
check($state['wallet']===47150&&$state['stage']==='reserved'&&$state['event']==='processing','durable pre-remote reservation');
kzmAsResolveInterrupted($job['id']);kzmAsResolveInterrupted($job['id']);
check($state['wallet']===50000&&$state['event']==='released','pre-remote crash refunded once');
scenario('volume',50000,'',false);
$state['lock']=true;$snap=kzmAsSnapshot($state['live'],$state['order']);
$job=kzmAsReserve($state['pref'],$state['order'],$state['server'],$snap,'volume',['id'=>7,'price'=>3000]);
$state['stage']='remote_started';
kzmAsResolveInterrupted($job['id']);kzmAsResolveInterrupted($job['id']);
check($state['wallet']===47150&&$state['event']==='review_required'&&$state['pref']['enabled']===0,'post-start crash never blindly refunds or repeats');
// Expired service: actual low balance message shows net cost, wallet and
// exact additional credit; only confirmed Telegram delivery begins grace.
scenario('renew',2000,'',false);
$state['lock']=true;$state['live']->expire=$now-1;$state['live']->status='expired';$state['order']['expire_date']=$now-1;
$state['live']->data_limit_reset_strategy='no_reset';
kzmAsProcess($state['pref']);
$warning=json_decode($state['warning_row']['state_json'],true);
check($state['attempts']===0&&$state['wallet']===2000&&str_contains($state['last_message']['text'],'2000 toman')&&
    str_contains($state['last_message']['text'],'9500 toman')&&str_contains($state['last_message']['text'],'7500 toman'),'low wallet message contains actual balance, discounted cost and shortfall');
check($warning['inactive_notice_mode']==='wallet'&&$warning['inactive_reason']==='time'&&$warning['auto_wallet']['required']===9500,'confirmed final wallet warning establishes grace');
$first=$warning['inactive_notice'];kzmAsProcess($state['pref']);
$warning=json_decode($state['warning_row']['state_json'],true);
check($state['messages']===1&&$warning['inactive_notice']===$first,'repeat low balance check does not reset first final warning');
scenario('renew',2000,'',false);
$state['lock']=true;$state['live']->expire=$now-1;$state['live']->status='expired';$state['order']['expire_date']=$now-1;
$state['live']->data_limit_reset_strategy='no_reset';$state['telegram_fail']=true;
kzmAsProcess($state['pref']);
$warning=json_decode($state['warning_row']['state_json'],true);
check(empty($warning['inactive_notice'])&&$state['pref']['notice_reason']==='try_wallet_final_time','failed Telegram delivery never establishes deletion grace');
kzmAsProcess($state['pref']);check($state['messages']===1,'failed send throttled independently of balance retry');
echo "All offline checks passed.\n";
