<?php
// Pure protocol and safety tests; one mock SQL execution of the actual healthy
// kwProcess path. No network, real database, wallet operations or API secrets.
if(PHP_SAPI!=='cli')exit;
define('KZM_WARN_TEST',true);
require __DIR__.'/../../settings/warnusers.php';
function check($ok,$msg){if(!$ok)throw new RuntimeException('FAIL: '.$msg);echo "PASS $msg\n";}
$now=time();$gb=KW_GIB;$clock=microtime(true);
$names=array_map(static fn($i)=>(string)(1000000000+$i),range(1,700));
$chunks=kwBulkQueries($names);
check(count($chunks)===7&&count($chunks[0])===100&&array_merge(...$chunks)===$names,'700 numeric usernames in seven batches; no omissions');
$long=array_fill(0,100,str_repeat('آ',25));foreach($long as $i=>&$n)$n.=$i;unset($n);
$groups=kwBulkQueries($long);
check(count($groups)>1&&array_merge(...$groups)===$long,'encoded lengthy names split without data loss');
foreach($groups as $g)check(count($g)<=100&&strlen(kwBulkUrl('https://example.invalid',$g))<=3600,'bounded query URL');
check(kwBulkQueries(['001','1','001','2'])===[['001','1','2']],'numeric usernames kept exact and duplicates removed');
$url=kwBulkUrl('https://example.invalid',['hello & ?','001']);
check(str_contains($url,'username=hello%20%26%20%3F&username=001')&&!str_contains($url,'username%5B'),'unindexed repeated query parameter, safe encoding');
$row=['username'=>'001','status'=>'active','expire'=>$now+10*86400,'data_limit'=>20*$gb,'used_traffic'=>4*$gb,'created_at'=>date(DATE_ATOM,$now-10000),'data_limit_reset_strategy'=>'no_reset'];
$row2=$row;$row2['username']='1';
$res=['status'=>200,'error'=>false,'json'=>['users'=>[$row,$row2],'total'=>2]];
$parsed=kwBulkParse($res,['001','1']);
check(count($parsed)===2&&isset($parsed['u:001'],$parsed['u:1']),'strict exact-name parsing');
$r=$res;$r['json']['total']=3;check(kwBulkParse($r,['001','1'])===null,'incomplete result rejected');
$r=$res;$r['status']=401;check(kwBulkParse($r,['001','1'])===null,'auth failure rejected');
$r=$res;$r['status']=500;check(kwBulkParse($r,['001','1'])===null,'server error rejected');
$r=$res;$r['error']=true;check(kwBulkParse($r,['001','1'])===null,'transport failure rejected');
$r=$res;$r['json']['users']=[$row,$row];check(kwBulkParse($r,['001','1'])===null,'duplicate records rejected');
$r=$res;$r['json']['users'][1]['username']='unknown';check(kwBulkParse($r,['001','1'])===null,'foreign/unfiltered records rejected');
$r=$res;$r['json']['users'][0]['used_traffic']=-1;check(kwBulkParse($r,['001','1'])===null,'invalid traffic rejected');
$r=$res;$r['json']['users']=[$row];$r['json']['total']=1;
$partial=kwBulkParse($r,['001','1']);
check(isset($partial['u:001'])&&!isset($partial['u:1']),'absence is not converted into missing or expired evidence');
$r=$res;$r['json']=['users'=>[],'total'=>0];check(kwBulkParse($r,['001'])===[],'empty list has no missing evidence');
$o=['id'=>4,'userid'=>'101','server_id'=>2,'fileid'=>3,'remark'=>'001','date'=>(string)($now-10000),'uuid'=>'X','status'=>1,'expire_date'=>$row['expire'],'amount'=>1000,'agent_bought'=>0];
$server=['id'=>2,'type'=>'marzban','panel_url'=>'https://example.invalid','username'=>'stub','password'=>'fake-only'];
$snap=$parsed['u:001'];$entry=['order'=>$o,'server_key'=>kwBulkServerKey($server),'fetched'=>$clock,'snapshot'=>$snap];
check(kwBulkUsable($entry,$o,$server,[],$now,$clock),'healthy service can fast-path');
check(!kwBulkUsable(null,$o,$server,[],$now,$clock),'absent record requires real single GET');
check(!kwBulkUsable($entry,$o,$server,[],$now,$clock+KW_BULK_MAX_AGE+1),'stale snapshot requires real single GET');
$changed=$o;$changed['expire_date']+=3600;check(!kwBulkUsable($entry,$changed,$server,[],$now,$clock),'concurrent renewal invalidates captured local order');
$changed=$o;$changed['userid']='102';check(!kwBulkUsable($entry,$changed,$server,[],$now,$clock),'ownership changed invalidates bulk result');
$server2=$server;$server2['password']='different';check(!kwBulkUsable($entry,$o,$server2,[],$now,$clock),'changed server credentials invalidate bulk result');
$x=$entry;$x['snapshot']['expire']=$now+86400;check(!kwBulkUsable($x,$o,$server,[],$now,$clock),'manual expiry reduction requires fresh GET');
$oDue=$o;$oDue['expire_date']=$now+86400;$x['order']=$oDue;
check(!kwBulkUsable($x,$oDue,$server,[],$now,$clock),'new 24h warning requires fresh GET');
check(kwBulkUsable($x,$oDue,$server,['warn24'=>$now-1],$now,$clock),'already warned within 24h can reuse fresh bulk');
$x=$entry;$x['snapshot']['used']=18*$gb;check(!kwBulkUsable($x,$o,$server,[],$now,$clock),'new low-volume warning requires fresh GET');
check(kwBulkUsable($x,$o,$server,['warnVolume'=>$now-1],$now,$clock),'already warned volume can reuse fresh bulk');
$x['snapshot']['used']=20*$gb;check(!kwBulkUsable($x,$o,$server,['warnVolume'=>$now-1],$now,$clock),'exhausted quota always requires fresh GET');
foreach(['expired','limited','disabled','on_hold'] as $status){
    $x=$entry;$x['snapshot']['status']=$status;
    check(!kwBulkUsable($x,$o,$server,[],$now,$clock),'non-active '.$status.' requires fresh GET');
}
$old=$snap;$old['limit']=19*$gb;
check(!kwBulkUsable($entry,$o,$server,['snapshot'=>$old],$now,$clock),'recharge history requires fresh GET');
check(!kwBulkUsable($entry,$o,$server,['inactive_since'=>$now-60],$now,$clock),'final warning history requires fresh GET');
check(!kwBulkUsable($entry,$o,$server,['missing_count'=>1],$now,$clock),'previous missing requires fresh GET');
// Exercise actual kwProcess: run dry with the normal DB calls mocked. Because
// no curl token or credentials are present, an unexpected network call fails.
if(!defined('MYSQLI_ASSOC'))define('MYSQLI_ASSOC',1);
class BulkTestResult {
    public function __construct(private array $rows){}
    function fetch_all($mode){return $this->rows;}
    function free(){}
}
class BulkTestStmt {
    function __construct(private string $sql){}
    function bind_param($types,...$args){if(substr_count($this->sql,'?')!==count($args))throw new RuntimeException('SQL bind mismatch');}
    function execute(){}
    function get_result(){
        global $o,$server;
        $sql=$this->sql;
        if(str_contains($sql,'GET_LOCK')||str_contains($sql,'RELEASE_LOCK'))return new BulkTestResult([['ok'=>1]]);
        if(str_contains($sql,'FROM orders_list WHERE id='))return new BulkTestResult([$o]);
        if(str_contains($sql,'FROM server_config WHERE id='))return new BulkTestResult([$server]);
        if(str_contains($sql,'SELECT COUNT(*) AS n FROM orders_list'))return new BulkTestResult([['n'=>1]]);
        if(str_contains($sql,'FROM server_plans WHERE id='))return new BulkTestResult([['id'=>3]]);
        throw new RuntimeException('Unexpected SQL '.$sql);
    }
    function close(){}
}
class BulkTestDb {function prepare($sql){return new BulkTestStmt($sql);}}
$kwDb=new BulkTestDb();$kwDry=true;$dbName='offline-only';
$GLOBALS['kwStateAvailable']=false;$GLOBALS['kwAutoServiceTable']=false;
$GLOBALS['kwBulkHits']=0;$GLOBALS['kwSingleReads']=0;
kwProcess('4',$entry);
check($GLOBALS['kwBulkHits']===1&&$GLOBALS['kwSingleReads']===0,'actual healthy scanner path uses bulk without a single panel call');
$deadline=microtime(true)+30;
$GLOBALS['kwSingleOnly']=false;$GLOBALS['kwBulkHits']=100;$GLOBALS['kwSingleReads']=0;
check(kwScanMayContinue(700,$deadline),'successful bulk scan extends beyond original 100-order cap');
check(!kwScanMayContinue(1000,$deadline),'bulk scan retains bounded 1000-order cap');
check(!kwScanMayContinue(1,microtime(true)-1),'time budget stops scan');
$GLOBALS['kwSingleReads']=100;
check(!kwScanMayContinue(100,$deadline),'individual read cap enforced even in bulk mode');
$GLOBALS['kwSingleReads']=0;$GLOBALS['kwBulkHits']=0;
check(!kwScanMayContinue(100,$deadline),'no usable bulk snapshots retains previous order cap');
$GLOBALS['kwBulkHits']=100;$GLOBALS['kwSingleOnly']=true;
check(!kwScanMayContinue(100,$deadline),'explicit single mode retains previous order cap');
echo "All bulk warning checks passed.\n";
