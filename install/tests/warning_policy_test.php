<?php
// Pure warning/presentation policy, no live database or network.
if(PHP_SAPI!=='cli')exit;
define('KZM_WARN_TEST',true);
require __DIR__.'/../../settings/warnusers.php';
function check($ok,$msg){if(!$ok)throw new RuntimeException('FAIL: '.$msg);echo "PASS $msg\n";}
$now=time();$gb=KW_GIB;
$p=['kind'=>'found','status'=>'active','expire'=>$now+2*86400,'limit'=>20*$gb,'used'=>18*$gb,'created'=>'2026-01-01T00:00:00Z','reset'=>'no_reset'];
$normal=kwRoutineNotices($p,[],$now,false);
check(isset($normal['warn3'],$normal['combined']['warnVolume']),'manual warnings at 3d and low quota');
check(kwRoutineNotices($p,[],$now,true)===[],'automatic service receives no early warnings');
$p['expire']=$now+86400;
$normal=kwRoutineNotices($p,[],$now,false);
check(count($normal)===1&&isset($normal['combined']['warn24'],$normal['combined']['warnVolume']),'24h and 2GiB combined');
check(kwRoutineNotices($p,['warn24'=>1,'warnVolume'=>1],$now,false)===[],'warning flags prevent duplicates');
check(kwRoutineNotices($p,[],$now,true)===[],'automatic service receives no due warnings');
$p['limit']=0;check(!isset(kwRoutineNotices($p,[],$now,false)['combined']['warnVolume']),'unlimited quota never warns');
$p['status']='disabled';check(kwRoutineNotices($p,[],$now,false)===[],'disabled services do not receive routine warnings');
$txt=kwNoticeFull('test<&',['warn24'=>'۱۲ ساعت','warnVolume'=>'۱ گیگ']);
check(str_contains($txt,'test&lt;&amp;')&&!str_contains($txt,'/start')&&str_contains($txt,'۱۲ ساعت'),'short HTML-safe combined warning');
check(str_contains(kwNoticeFinal('test<&','time'),'۱۲۰ ساعت'),'manual final message specifies full grace');
check(!str_contains(kwDeletedText('test<&','time'),'/start'),'deletion message concise');
// Simulate kwPlanExists SELECT for keyboard layout; no production DB.
if(!defined('MYSQLI_ASSOC'))define('MYSQLI_ASSOC',1);
class TestResult {function fetch_all($mode){return [['id'=>1]];}function free(){}}
class TestStmt {function bind_param($t,...$a){}function execute(){}function get_result(){return new TestResult();}function close(){}}
class TestDb {function prepare($sql){if(!str_contains($sql,'server_plans'))throw new RuntimeException('Unexpected SQL');return new TestStmt();}}
$kwDb=new TestDb();
$kwBotState=['sellState'=>'on','renewAccountState'=>'on','increaseVolumeState'=>'on','increaseTimeState'=>'on'];
$keys=kwWarnKeys(['id'=>4,'fileid'=>1,'amount'=>1000]);
check(count($keys)===4&&count($keys[0])===1&&count($keys[1])===2,'four-row warning keyboard');
check($keys[0][0]['style']==='success'&&$keys[0][0]['callback_data']==='as:menu:4','green full-width automatic menu button');
check($keys[1][0]['callback_data']==='kzmWarnVolume4'&&$keys[1][1]['callback_data']==='kzmWarnRenew4','volume left, renewal right');
check($keys[2][0]['style']==='primary'&&$keys[3][0]['style']==='danger','blue details and red main menu');
$p=['kind'=>'found','status'=>'limited','expire'=>$now+90000,'limit'=>20*$gb,'used'=>20*$gb,'created'=>'2026-01-01T00:00:00Z','reset'=>'no_reset'];
check(kwInactiveReason($p,$now,0)==='volume','confirmed exhaustion is final');
$state=kzmAsWalletFinalState([],$p,'volume',1000,3000,false,$now);
check(empty($state['inactive_notice'])&&!kzmAsWalletDeleteEligible($state,$p,1000,$now),'unconfirmed delivery cannot start grace');
$state=kzmAsWalletFinalState($state,$p,'volume',1000,3000,true,$now);
check(!kzmAsWalletDeleteEligible($state,$p,1000,$now),'no deletion before grace');
$future=$now+KW_GRACE;
$state=kzmAsWalletFinalState($state,$p,'volume',1000,3000,false,$future);
check($state['inactive_notice']===$now&&kzmAsWalletDeleteEligible($state,$p,1000,$future),'first notice kept; low wallet rechecked after 120h');
check(!kzmAsWalletDeleteEligible($state,$p,3000,$future),'sufficient wallet blocks deletion');
check(!kzmAsWalletDeleteEligible($state,$p,1100,$future),'wallet changed upward blocks deletion until recheck');
check(!kzmAsWalletDeleteEligible($state,$p,1000,$future+181),'stale balance evidence blocks deletion');
$p['limit']+=2*$gb;check(!kzmAsWalletDeleteEligible($state,$p,1000,$future),'changed quota blocks deletion');
$state=kzmAsWalletFinalState($state,$p,'volume',1000,3000,false,$future);
check(empty($state['inactive_notice']),'recharge invalidates previous final grace');
echo "All warning policy checks passed.\n";
