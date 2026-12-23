<?php
/**
 * KZM / Marzban notification and reconciliation worker.
 * PHP CLI is preferred. Legacy HTTPS curl cron is accepted only from a directly
 * connected self-address on a dedicated, public-IP host; proxy/NAT/uncertain
 * origins are rejected. Do not use this mode behind a local reverse proxy.
 * --dry-run reads live status and reports decisions, without sending messages,
 * modifying orders, advancing the cursor, or changing the confirmation history.
 * This scanner writes the existing warning state and opt-in automatic-service queue; payments run in rewardReport.php.
 */
// Compatibility with the existing installer: a direct server-to-itself HTTPS
// curl request may run the worker without changing the existing crontab.
// A User-Agent or a forwarded header is NOT authentication.
function kwHttpSelfOrigin(array $request): bool {
    if (($request['REQUEST_METHOD']??'')!=='GET' || ($request['QUERY_STRING']??'')!=='') return false;
    $https=strtolower((string)($request['HTTPS']??''));
    if (!in_array($https,['on','1'],true)) return false;
    if (!preg_match('~^curl/[0-9]+(?:\.[0-9]+)+$~D',(string)($request['HTTP_USER_AGENT']??''))) return false;
    foreach (['HTTP_FORWARDED','HTTP_X_FORWARDED_FOR','HTTP_X_FORWARDED_HOST','HTTP_X_FORWARDED_PROTO',
              'HTTP_X_REAL_IP','HTTP_CF_CONNECTING_IP','HTTP_TRUE_CLIENT_IP','HTTP_VIA','HTTP_X_PROXYUSER_IP',
              'HTTP_X_CLIENT_IP','HTTP_X_CLUSTER_CLIENT_IP'] as $header) {
        if (isset($request[$header])) return false;
    }
    $remote=$request['REMOTE_ADDR']??'';
    $local=$request['SERVER_ADDR']??'';
    if (!is_string($remote)||!is_string($local)) return false;
    // Do not trust loopback/private backends: a reverse proxy could present
    // many public clients as one of those addresses. Require a global IP.
    $flags=defined('FILTER_FLAG_GLOBAL_RANGE')?FILTER_FLAG_GLOBAL_RANGE:(FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE);
    if (!filter_var($remote,FILTER_VALIDATE_IP,$flags)||!filter_var($local,FILTER_VALIDATE_IP,$flags)) return false;
    // Older versions' filter flags may accept IPv4-mapped IPv6 or CGNAT.
    // Refuse ambiguous IPv4-mapped addresses and shared-address space.
    $r=inet_pton($remote); $l=inet_pton($local);
    if ($r===false||$l===false||$r!==$l) return false;
    if (strlen($r)===16 && substr($r,0,12)===str_repeat("\0",10)."\xff\xff") return false;
    if (strlen($r)===4 && ord($r[0])===100 && (ord($r[1])&192)===64) return false;
    return true;
}
$kwWeb=(PHP_SAPI!=='cli');
if ($kwWeb) {
    // Refuse before loading credentials, opening a database connection, or
    // sending messages. Clients outside the direct host receive only a 403.
    header('Cache-Control: no-store, private');
    if (!kwHttpSelfOrigin($_SERVER)) { http_response_code(403); exit('Forbidden: local cron only'); }
    ini_set('display_errors','0');
    // PHP's web execution limit may be less than the worker's own budget.
    // Gracefully allow its current request to end and save the cursor.
    if (function_exists('set_time_limit')) @set_time_limit(90);
    if (function_exists('ignore_user_abort')) ignore_user_abort(true);
}
if (!$kwWeb && in_array('--help', $argv??[], true)) {
    echo "Usage: php warnusers.php [--dry-run] [--audit-legacy] [--single]\n";
    exit(0);
}
define('KW_GRACE', 5*86400);            // 5 days after confirmed final warning
define('KW_MISSING_SPAN', 3600);        // at least 1 hour between first/last 404
define('KW_MISSING_INTERVAL', 600);     // separate observations, at least 10 minutes
define('KW_MISSING_COUNT', 3);
define('KW_LEGACY_AGE', 7*86400);       // old local-only orphan, never a new order
define('KW_LEGACY_SPAN', 1800);
define('KW_BATCH', 100);                // old single-read fallback budget
define('KW_BULK_PAGE', 100);
define('KW_BULK_ORDER_LIMIT', 1000);    // upper bound per scan, still time-limited
define('KW_BULK_QUERY_BYTES', 3500);    // bound URL length incl. encoded usernames
define('KW_BULK_MAX_AGE', 20);         // never use a long-lived panel snapshot
define('KW_BULK_MAX_REQUESTS', 30);
define('KW_TIME_BUDGET', 50);
define('KW_GIB', 1073741824);
define('KZM_WARN_AUTO_INCLUDED',true);
require_once __DIR__.'/auto_service_common.php';

function kwLog($message) {
    $line='['.date('Y-m-d H:i:s').'] KZM warn: '.$message;
    if (PHP_SAPI==='cli') fwrite(STDOUT,$line.PHP_EOL);
    else error_log($line); // do not disclose service details in HTTP responses
}
function kwSql($sql, $types='', ...$args) {
    global $kwDb;
    $stmt=$kwDb->prepare($sql);
    try {
        if ($types!=='') $stmt->bind_param($types,...$args);
        $stmt->execute();
        return $stmt;
    } catch (Throwable $e) { $stmt->close(); throw $e; }
}
function kwRows($sql, $types='', ...$args) {
    $s=kwSql($sql,$types,...$args);
    try { $r=$s->get_result(); $rows=$r->fetch_all(MYSQLI_ASSOC); $r->free(); return $rows; }
    finally { $s->close(); }
}
function kwRow($sql, $types='', ...$args) {
    return kwRows($sql,$types,...$args)[0]??null;
}
function kwWrite($sql, $types='', ...$args) {
    $s=kwSql($sql,$types,...$args);
    try { return $s->affected_rows; } finally { $s->close(); }
}
function kwAcquire($key) {
    return (int)(kwRow('SELECT GET_LOCK(?,0) AS ok','s',$key)['ok']??0)===1;
}
function kwRelease($key) {
    try { kwRow('SELECT RELEASE_LOCK(?) AS ok','s',$key); } catch (Throwable $e) { kwLog('Lock release failed'); }
}
function kwReadState($id,$identity) {
    if (isset($GLOBALS['kwStateAvailable']) && !$GLOBALS['kwStateAvailable']) return [];
    $row=kwRow('SELECT identity_hash,state_json,deleted_at FROM kzm_warn_state WHERE order_id=?','s',(string)$id);
    if (!$row || $row['identity_hash']!==$identity || (int)$row['deleted_at']>0) return [];
    $decoded=json_decode($row['state_json'],true);
    return is_array($decoded)?$decoded:[];
}
function kwSaveState($id,$identity,$state,$deletedAt=0,$pending=0) {
    if (!empty($GLOBALS['kwDry'])) return;
    $json=json_encode($state,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    kwWrite("INSERT INTO kzm_warn_state(order_id,identity_hash,state_json,deleted_at,notify_pending)
        VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE identity_hash=VALUES(identity_hash),state_json=VALUES(state_json),deleted_at=VALUES(deleted_at),notify_pending=VALUES(notify_pending)",
        'sssii',(string)$id,$identity,$json,$deletedAt,$pending);
}
function kwHttp($url,$method,$headers=[],$body=null,$timeout=12) {
    $curl=curl_init($url);
    if ($curl===false) return ['status'=>0,'error'=>1,'json'=>null];
    $opts=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>$method,
        CURLOPT_HTTPHEADER=>$headers,CURLOPT_CONNECTTIMEOUT=>min(5,$timeout),CURLOPT_TIMEOUT=>$timeout,
        CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_FOLLOWLOCATION=>false];
    if ($body!==null) $opts[CURLOPT_POSTFIELDS]=$body;
    curl_setopt_array($curl,$opts);
    $raw=curl_exec($curl); $err=curl_errno($curl);
    $status=(int)curl_getinfo($curl,CURLINFO_HTTP_CODE); curl_close($curl);
    return ['status'=>$status,'error'=>$err||$raw===false,'json'=>is_string($raw)?json_decode($raw,true):null];
}
function kwPanelUrl($value) {
    $url=rtrim(trim((string)$value),'/'); $parts=parse_url($url);
    if (!is_array($parts)||strtolower($parts['scheme']??'')!=='https'||empty($parts['host'])||
        isset($parts['user'])||isset($parts['pass'])||isset($parts['query'])||isset($parts['fragment'])) return null;
    return $url;
}
// KZM shared Marzban token cache v2. Keep this block identical in both entrypoints.
// The HTTP cron and Telegram webhook must run under the same PHP user and mount.
function kzmSharedTokenExpiry($token, $response, $now) {
    $end=$now+86400;
    $known=false;
    $parts=explode('.', $token);
    if(count($parts)===3 && strlen($parts[1])<=16384) {
        $p=strtr($parts[1], '-_', '+/');
        $raw=base64_decode($p.str_repeat('=',(4-strlen($p)%4)%4),true);
        $claims=$raw===false?null:json_decode($raw,true);
        // JWT claims are only a cache lifetime hint, never proof of authentication.
        if(is_array($claims) && isset($claims['exp']) && is_int($claims['exp'])) {
            $end=min($end,$claims['exp']); $known=true;
        }
    }
    $ttl=$response['expires_in']??null;
    if(is_int($ttl) || (is_string($ttl) && ctype_digit($ttl))) {
        $end=min($end,$now+min(86400,(int)$ttl)); $known=true;
    }
    if(!$known) $end=$now+300;
    if($end<=$now+1) return 0;
    return $end-min(60,max(1,(int)(($end-$now)/10)));
}
function kzmSharedTokenFile($path,$uid) {
    clearstatcache(true,$path);
    $s=@lstat($path);
    if($s===false) return null;
    if(($s['mode']&0177777)!==0100600 || $s['uid']!==$uid || $s['nlink']!==1)
        throw new RuntimeException('Unsafe Marzban cache file');
    return $s;
}
function kzmSharedTokenRead($path,$uid) {
    if(kzmSharedTokenFile($path,$uid)===null) return [];
    $raw=@file_get_contents($path,false,null,0,65536);
    $state=is_string($raw)?json_decode($raw,true):null;
    if(!is_array($state)) throw new RuntimeException('Invalid Marzban cache state');
    return $state;
}
function kzmSharedTokenWrite($dir,$path,$uid,$state) {
    $tmp=@tempnam($dir,'token_');
    if($tmp===false) throw new RuntimeException('Cannot create Marzban cache');
    try {
        if(dirname($tmp)!==realpath($dir) || !@chmod($tmp,0600) || kzmSharedTokenFile($tmp,$uid)===null)
            throw new RuntimeException('Unsafe Marzban cache temp file');
        $raw=json_encode($state,JSON_THROW_ON_ERROR);
        if(@file_put_contents($tmp,$raw)!==strlen($raw) || !@rename($tmp,$path))
            throw new RuntimeException('Cannot save Marzban cache');
    } finally { if(is_file($tmp)) @unlink($tmp); }
}
function kzmSharedTokenValid($state,$rejected=null) {
    return isset($state['access_token'],$state['expires_at']) &&
        is_string($state['access_token']) && preg_match('/^[!-~]{1,16384}$/D',$state['access_token']) &&
        is_int($state['expires_at']) && $state['expires_at']>time() &&
        ($rejected===null || !hash_equals($state['access_token'],$rejected));
}
function kzmSharedTokenLogin($panel,$username,$password) {
    $curl=curl_init($panel.'/api/admin/token');
    if($curl===false) return null;
    curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,
        CURLOPT_POSTFIELDS=>http_build_query(['username'=>$username,'password'=>$password]),
        CURLOPT_HTTPHEADER=>['Content-Type: application/x-www-form-urlencoded','Accept: application/json'],
        CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>12,CURLOPT_SSL_VERIFYPEER=>true,
        CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_FOLLOWLOCATION=>false]);
    $raw=curl_exec($curl); $err=curl_errno($curl);
    $status=(int)curl_getinfo($curl,CURLINFO_HTTP_CODE); curl_close($curl);
    if($err || $status!==200 || !is_string($raw)) return null;
    $data=json_decode($raw,true);
    $token=$data['access_token']??null;
    if(!is_string($token) || !preg_match('/^[!-~]{1,16384}$/D',$token)) return null;
    $end=kzmSharedTokenExpiry($token,$data,time());
    if(!$end) return null;
    return ['access_token'=>$token,'token_type'=>'bearer','expires_at'=>$end];
}
// rejected: exact bearer that received HTTP 401. A different cached token wins.
// block: second 401; suppress further logins for 30 seconds, without replaying writes.
function kzmSharedToken($server,$rejected=null,$block=false) {
    global $botToken;
    $lock=null;
    try {
        $panel=rtrim(trim((string)($server['panel_url']??'')),'/');
        $parts=parse_url($panel);
        if(!is_array($parts)||strtolower($parts['scheme']??'')!=='https'||empty($parts['host'])||
            isset($parts['user'])||isset($parts['pass'])||isset($parts['query'])||isset($parts['fragment'])||
            empty($botToken)) return null;
        $username=(string)($server['username']??''); $password=(string)($server['password']??'');
        $key=hash_hmac('sha256',json_encode([$panel,$username,$password],JSON_THROW_ON_ERROR),(string)$botToken);
        // Fixed non-web directory avoids differing PHP sys_temp_dir settings.
        $dir='/var/tmp/kzm_marzban_v2_'.hash('sha256',(string)$botToken);
        if(!is_dir($dir)) @mkdir($dir,0700);
        clearstatcache(true,$dir); $st=@lstat($dir);
        if($st===false || ($st['mode']&0177777)!==0040700 || !is_readable($dir) || !is_writable($dir) ||
           (function_exists('posix_geteuid') && $st['uid']!==posix_geteuid()))
            throw new RuntimeException('Marzban cache directory must be shared, private and owned by PHP user');
        $uid=$st['uid']; $path=$dir.'/'.$key.'.json'; $lockPath=$dir.'/'.$key.'.lock';
        $state=kzmSharedTokenRead($path,$uid);
        if(kzmSharedTokenValid($state,$rejected)) return $block?null:$state;
        if(($state['retry_after']??0)>time() && empty($state['pending'])) return null;

        // Never remove lock files: their inode is the mutex for all PHP workers.
        if(kzmSharedTokenFile($lockPath,$uid)===null) {
            $mask=umask(0077);
            try { $new=@fopen($lockPath,'x+b'); }
            finally { umask($mask); }
            if(is_resource($new)) fclose($new);
        }
        $ls=kzmSharedTokenFile($lockPath,$uid);
        if($ls===null) throw new RuntimeException('Cannot create Marzban cache lock');
        $lock=@fopen($lockPath,'r+b');
        if(!is_resource($lock)) throw new RuntimeException('Cannot open Marzban cache lock');
        $fs=fstat($lock);
        if($fs===false || $fs['ino']!==$ls['ino'] || $fs['dev']!==$ls['dev'])
            throw new RuntimeException('Marzban cache lock changed');
        $deadline=microtime(true)+13;
        while(!flock($lock,LOCK_EX|LOCK_NB)) {
            if(microtime(true)>=$deadline) throw new RuntimeException('Marzban token lock timeout');
            usleep(50000);
        }
        // Double-check after locking: another worker may already have renewed it.
        $state=kzmSharedTokenRead($path,$uid);
        if(kzmSharedTokenValid($state,$rejected)) return $block?null:$state;
        if(($state['retry_after']??0)>time()) return null;
        // Put a short failure marker on disk before login, also covering a killed worker.
        kzmSharedTokenWrite($dir,$path,$uid,['retry_after'=>time()+30,'pending'=>!$block]);
        if($block) return null;
        $state=kzmSharedTokenLogin($panel,$username,$password);
        if($state===null) {
            kzmSharedTokenWrite($dir,$path,$uid,['retry_after'=>time()+30]);
            error_log('Marzban login failed; shared retry cooldown');
            return null;
        }
        kzmSharedTokenWrite($dir,$path,$uid,$state);
        return $state;
    } catch(Throwable $e) {
        // Fail closed; do not generate uncontrolled logins if cache permissions fail.
        error_log('Marzban shared cache: '.$e->getMessage());
        return null;
    } finally {
        if(is_resource($lock)) { flock($lock,LOCK_UN); fclose($lock); }
    }
}
function kwToken($server,$rejected=null,$block=false) {
    $state=kzmSharedToken($server,$rejected,$block);
    return $state['access_token']??null;
}
function kwPanelRequest($server,$remark,$method='GET') {
    $panel=kwPanelUrl($server['panel_url']??'');
    if ($panel===null || $remark==='') return ['status'=>0,'error'=>true,'json'=>null];
    $token=kwToken($server);
    if ($token===null) return ['status'=>0,'error'=>true,'json'=>null];
    $url=$panel.'/api/user/'.rawurlencode($remark);
    $res=kwHttp($url,$method,['Accept: application/json','Authorization: Bearer '.$token]);
    // Retry an authenticated read once after an explicit expired-token response.
    // Never automatically replay a DELETE after a timeout or ambiguous result.
    if (!$res['error'] && $res['status']===401) {
        $token=kwToken($server,$token);
        if ($method==='GET' && $token!==null) {
            $res=kwHttp($url,'GET',['Accept: application/json','Authorization: Bearer '.$token]);
            if (!$res['error'] && $res['status']===401) kwToken($server,$token,true);
        }
    }
    return $res;
}
function kwIsMissing($res) {
    $detail=$res['json']['detail']??null;
    return empty($res['error']) && $res['status']===404 && is_string($detail)
        && strcasecmp(trim($detail),'User not found')===0;
}
function kwUInt($v,$nullable=false) {
    if ($v===null && $nullable) return 0;
    if (!is_int($v) && !(is_string($v)&&preg_match('/^[0-9]+$/D',$v))) return null;
    $n=filter_var($v,FILTER_VALIDATE_INT);
    return $n!==false && $n>=0 ? $n : null;
}
function kwSnapshot($res,$remark) {
    if (kwIsMissing($res)) return ['kind'=>'missing'];
    $d=$res['json']??null;
    if (!empty($res['error']) || $res['status']!==200 || !is_array($d) ||
        !isset($d['username'],$d['status']) || $d['username']!==$remark ||
        !in_array($d['status'],['active','expired','limited','disabled','on_hold'],true) ||
        !array_key_exists('expire',$d)||!array_key_exists('data_limit',$d)||!array_key_exists('used_traffic',$d)) return ['kind'=>'unknown'];
    $expire=kwUInt($d['expire'],true); $limit=kwUInt($d['data_limit'],true); $used=kwUInt($d['used_traffic']);
    if ($expire===null||$limit===null||$used===null) return ['kind'=>'unknown'];
    return ['kind'=>'found','status'=>$d['status'],'expire'=>$expire,'limit'=>$limit,'used'=>$used,
        'created'=>is_string($d['created_at']??null)?$d['created_at']:'',
        'reset'=>is_string($d['data_limit_reset_strategy']??null)?$d['data_limit_reset_strategy']:'unknown'];
}
// Bulk GET is a read optimization only. Never infer a missing user from
// absence in a list; each absent/invalid record falls back to the existing
// individual GET/404 confirmation path. No persistent cache of panel data.
function kwBulkKey(string $name): string {return 'u:'.$name;}
function kwBulkQueries(array $names): array {
    $out=[];$group=[];$bytes=0;$seen=[];
    foreach($names as $name){
        $name=(string)$name;$key=kwBulkKey($name);
        if($name==='' || isset($seen[$key]))continue;
        $seen[$key]=true;$part='&username='.rawurlencode($name);$n=strlen($part);
        if($n>KW_BULK_QUERY_BYTES)continue; // unusual username: single read
        if($group&&(count($group)>=KW_BULK_PAGE||$bytes+$n>KW_BULK_QUERY_BYTES)){
            $out[]=$group;$group=[];$bytes=0;
        }
        $group[]=$name;$bytes+=$n;
    }
    if($group)$out[]=$group;
    return $out;
}
function kwBulkUrl(string $panel,array $names): string {
    $url=$panel.'/api/users?offset=0&limit='.count($names);
    // FastAPI List[str] uses repeated unindexed query keys, NOT username[0].
    foreach($names as $name)$url.='&username='.rawurlencode((string)$name);
    return $url;
}
function kwBulkParse(array $res,array $names): ?array {
    if(!empty($res['error'])||($res['status']??0)!==200)return null;
    $d=$res['json']??null;
    if(!is_array($d)||!isset($d['users'],$d['total'])||!is_array($d['users'])||
        !array_is_list($d['users']))return null;
    $total=kwUInt($d['total']);
    if($total===null||$total!==count($d['users'])||$total>count($names))return null;
    $wanted=[];foreach($names as $name)$wanted[kwBulkKey((string)$name)]=true;
    $snapshots=[];
    foreach($d['users'] as $user){
        if(!is_array($user)||!is_string($user['username']??null))return null;
        $name=$user['username'];$key=kwBulkKey($name);
        // Reject unfiltered, truncated, duplicate, malformed or foreign rows.
        if(!isset($wanted[$key])||isset($snapshots[$key]))return null;
        $snap=kwSnapshot(['status'=>200,'error'=>false,'json'=>$user],$name);
        if($snap['kind']!=='found')return null;
        $snapshots[$key]=$snap;
    }
    return $snapshots;
}
function kwBulkServerKey(array $server): string {
    return hash('sha256',json_encode([(string)$server['id'],(string)$server['type'],
        (string)$server['panel_url'],(string)$server['username'],(string)$server['password']],JSON_THROW_ON_ERROR));
}
function kwBulkRequest(array $server,array $names,float $deadline): ?array {
    $panel=kwPanelUrl($server['panel_url']??'');
    if($panel===null||!$names)return null;
    $token=kwToken($server);if($token===null)return null;
    $url=kwBulkUrl($panel,$names);
    $left=(int)floor($deadline-microtime(true));
    if($left<1)return null;
    $res=kwHttp($url,'GET',['Accept: application/json','Authorization: Bearer '.$token],null,min(6,$left));
    if(empty($res['error'])&&$res['status']===401){
        $token=kwToken($server,$token);
        if($token===null)return null;
        $left=(int)floor($deadline-microtime(true));
        if($left<1)return null;
        $res=kwHttp($url,'GET',['Accept: application/json','Authorization: Bearer '.$token],null,min(6,$left));
        if(empty($res['error'])&&$res['status']===401)kwToken($server,$token,true);
    }
    return kwBulkParse($res,$names);
}
// Prefetch only usernames already owned by active bot orders; bind each result
// to the exact order, panel credentials and fetch time. Limit requests per run.
function kwBulkPrepare(array $rows,float $deadline): array {
    if(!empty($GLOBALS['kwSingleOnly']))return [];
    $groups=[];$out=[];
    foreach($rows as $row){
        if((string)($row['remark']??'')==='')continue;
        $groups[(string)$row['server_id']][]=$row;
    }
    foreach($groups as $sid=>$orders){
        if(microtime(true)+1>=$deadline || (int)($GLOBALS['kwBulkUnsupported'][$sid]??0)>time())continue;
        try {
            $server=kwServer($sid);
            if(!$server||strtolower((string)$server['type'])!=='marzban')continue;
            $serverKey=kwBulkServerKey($server);
        } catch(Throwable $e){
            $GLOBALS['kwBulkUnsupported'][$sid]=time()+300;
            kwLog('Bulk server lookup deferred; using individual fallback for server '.$sid);
            continue;
        }
        $byName=[];
        foreach($orders as $o)$byName[kwBulkKey((string)$o['remark'])][]=$o;
        foreach(kwBulkQueries(array_column($orders,'remark')) as $names){
            if(microtime(true)+1>=$deadline || $GLOBALS['kwBulkRequests']>=KW_BULK_MAX_REQUESTS)break;
            $GLOBALS['kwBulkRequests']++;
            $fetched=microtime(true);
            try {$result=kwBulkRequest($server,$names,$deadline);}
            catch(Throwable $e){$result=null;}
            if($result===null||$result===[]){
                // Back off for five minutes instead of probing a broken endpoint on every order or cron.
                $GLOBALS['kwBulkUnsupported'][$sid]=time()+300;
                kwLog('Bulk panel read unavailable; using bounded individual fallback for server '.$sid);
                break;
            }
            foreach($result as $nameKey=>$snap)
                foreach($byName[$nameKey]??[] as $o)
                    $out[(string)$o['id']]=['order'=>$o,'server_key'=>$serverKey,'fetched'=>$fetched,'snapshot'=>$snap];
        }
    }
    return $out;
}
// A bulk snapshot can only fast-path a normal, healthy service. Fresh single
// GET happens under the service mutex before any due warnings, recharging
// history, expiry synchronization, destructive path or uncertain identity.
function kwBulkUsable(?array $entry,array $o,array $server,array $state,int $now,float $clock): bool {
    if(!$entry||$clock-$entry['fetched']>KW_BULK_MAX_AGE || $clock<$entry['fetched'] ||
        !kwSameOrder($entry['order'],$o) || $entry['server_key']!==kwBulkServerKey($server))return false;
    $p=$entry['snapshot'];
    if(($p['kind']??'')!=='found'||$p['status']!=='active')return false;
    if($p['expire']>0&&($p['expire']<=$now||$p['expire']!==(int)$o['expire_date']))return false;
    if($p['limit']>0&&$p['used']>=$p['limit'])return false;
    // A warning already delivered for this cycle does not require polling
    // the same user individually every minute. Any NEW routine warning does.
    if(kwRoutineNotices($p,$state,$now,false))return false;
    // Creation timestamp must be verified by the ordinary policy below.
    $created=$p['created']!==''?strtotime($p['created']):false;
    if($created===false||(int)($o['date']??0)<=0||abs($created-(int)$o['date'])>86400)return false;
    if(!empty($state['missing_count'])||!empty($state['inactive_since'])||kwRecharged($state['snapshot']??null,$p))return false;
    return true;
}
function kwRecharged($old,$new) {
    return kzmAsWarningRecharged($old,$new);
}
function kwClearInactive(&$state) {
    unset($state['inactive_since'],$state['inactive_notice'],$state['inactive_reason'],$state['inactive_notice_mode'],$state['auto_wallet']);
}
function kwClearMissing(&$state) {
    unset($state['missing_since'],$state['last_missing'],$state['missing_count']);
}
function kwResetWarnings(&$state) {
    unset($state['warn3'],$state['warn24'],$state['warnVolume']);
    kwClearInactive($state);
}
function kwObserveMissing(&$state,$now) {
    if (empty($state['missing_since'])) {
        $state['missing_since']=$state['last_missing']=$now;
        $state['missing_count']=1;
    } elseif ($now-(int)$state['last_missing']>=KW_MISSING_INTERVAL) {
        $state['last_missing']=$now; $state['missing_count']=(int)$state['missing_count']+1;
    }
    return (int)$state['missing_count']>=KW_MISSING_COUNT && $now-(int)$state['missing_since']>=KW_MISSING_SPAN;
}
function kwInactiveReason($p,$now,$localExpiry=0) {
    return kzmAsInactiveReason($p,(int)$now,(int)$localExpiry);
}
function kwLocalOrder($id,$forUpdate=false) {
    return kwRow("SELECT id,userid,server_id,fileid,remark,uuid,status,date,expire_date,amount,agent_bought
        FROM orders_list WHERE id=? AND status=1".($forUpdate?' FOR UPDATE':''),'s',(string)$id);
}
function kwServer($id) {
    return kwRow('SELECT id,type,panel_url,username,password FROM server_config WHERE id=?','s',(string)$id);
}
function kwIdentity($o,$server) {
    return kzmAsWarnIdentity($o,$server);
}
function kwPlanExists($id,$active=false) {
    return kwRow('SELECT id FROM server_plans WHERE id=?'.($active?' AND active=1':''),'s',(string)$id)!==null;
}
function kwSameOrder($o,$fresh) {
    if (!$fresh) return false;
    foreach (['id','userid','server_id','fileid','remark','uuid','date','expire_date','status'] as $k)
        if ((string)($o[$k]??'')!==(string)($fresh[$k]??'')) return false;
    return true;
}
function kwPendingPayment($o) {
    $orderId=(string)$o['id'];
    $pattern='^INCREASE_(DAY|VOLUME)_'.$orderId.'_[0-9]+$';
    $rows=kwRows("SELECT type,plan_id,description FROM pays WHERE user_id=? AND
        (state IN ('have_sent','sending_receipt','processing','review_required') OR
        (state='pending' AND request_date>=?))
        AND (type IN ('RENEW_ACCOUNT','RENEW_SCONFIG') OR type REGEXP ?)",
        'sis',(string)$o['userid'],time()-86400,$pattern);
    foreach ($rows as $p) {
        if ($p['type']==='RENEW_ACCOUNT' && (string)$p['plan_id']===$orderId) return true;
        if (preg_match('/'.$pattern.'/D',(string)$p['type'])) return true;
        if ($p['type']==='RENEW_SCONFIG') {
            $d=json_decode((string)($p['description']??''),true);
            if (!is_array($d) || (string)($d['remark']??'')===(string)$o['remark']) return true;
        }
    }
    return false;
}
function kwDuplicateTarget($o,$server) {
    $panel=kwPanelUrl($server['panel_url']??'');
    $r=kwRow("SELECT COUNT(*) AS n FROM orders_list o LEFT JOIN server_config s ON s.id=o.server_id
        WHERE o.status=1 AND o.remark=? AND BINARY o.remark=BINARY ? AND (o.server_id=? OR TRIM(TRAILING '/' FROM s.panel_url)=?)",
        'ssss',(string)$o['remark'],(string)$o['remark'],(string)$o['server_id'],$panel??'');
    return (int)($r['n']??0)!==1;
}
function kwLegacyEligible($o,$server,$now) {
    return (!$server || strtolower((string)$server['type'])!=='marzban')
        && !kwPlanExists($o['fileid'])
        && kwUInt($o['date']??null)!==null && (int)$o['date']>0 && (int)$o['date']<=$now-KW_LEGACY_AGE
        && ((int)($o['expire_date']??0)<=0 || (int)$o['expire_date']<=$now-KW_LEGACY_AGE);
}
function kwTelegram($uid,$message,$keys=[],$parse=null) {
    global $botToken,$kwDry;
    if ($kwDry) { kwLog('DRY-RUN: would send notification'); return true; }
    if (!preg_match('/^[1-9][0-9]{0,18}$/D',(string)$uid)) return false;
    $body=['chat_id'=>(string)$uid,'text'=>$message,'disable_web_page_preview'=>'true'];
    if($parse!==null) $body['parse_mode']=$parse;
    if ($keys) $body['reply_markup']=json_encode(['inline_keyboard'=>$keys],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    $res=kwHttp('https://api.telegram.org/bot'.$botToken.'/sendMessage','POST',
        ['Content-Type: application/x-www-form-urlencoded'],http_build_query($body));
    if (empty($res['error'])&&$res['status']===200&&!empty($res['json']['ok'])) return true;
    // Some older Bot API gateways reject colored buttons. Retry only after an
    // explicit rejection (HTTP 400), not after uncertain delivery.
    if (!$res['error']&&$res['status']===400&&$keys) {
        foreach ($keys as &$row) foreach ($row as &$b) unset($b['style']);
        unset($row,$b);
        $body['reply_markup']=json_encode(['inline_keyboard'=>$keys],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        $res=kwHttp('https://api.telegram.org/bot'.$botToken.'/sendMessage','POST',
            ['Content-Type: application/x-www-form-urlencoded'],http_build_query($body));
        if (empty($res['error'])&&$res['status']===200&&!empty($res['json']['ok'])) return true;
    }
    kwLog('Telegram delivery not confirmed (HTTP '.$res['status'].')');
    return false;
}
function kwWarnKeys($o) {
    global $kwBotState;
    $id=(string)$o['id']; $row=[]; $rows=[];
    if (($kwBotState['sellState']??'')==='on' && ((float)$o['amount']>0 || !empty($o['agent_bought']))) {
        $rows[]=[['text'=>'🤖 فعال‌سازی تمدید و افزایش حجم خودکار ⚡️','callback_data'=>'as:menu:'.$id,'style'=>'success']];
        // Telegram's row array is left-to-right: quota left, renewal right.
        if (($kwBotState['increaseVolumeState']??'')==='on')
            $row[]=['text'=>'📶 افزایش حجم','callback_data'=>'kzmWarnVolume'.$id,'style'=>'success'];
        if (($kwBotState['renewAccountState']??'')==='on' && kwPlanExists($o['fileid'],true))
            $row[]=['text'=>'🔄 تمدید و شارژ مجدد','callback_data'=>'kzmWarnRenew'.$id,'style'=>'success'];
        if ($row) $rows[]=$row;
    }
    $rows[]=[['text'=>'📦 مشاهده سرویس','callback_data'=>'kzmWarnDetails'.$id,'style'=>'primary']];
    $rows[]=[['text'=>'🔙 بازگشت به منوی اصلی','callback_data'=>'mainMenu','style'=>'danger']];
    return $rows;
}
function kwEscape($value): string {
    return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
}
function kwRoutineNotices(array $p,array $state,int $now,bool $autoEnabled): array {
    if($autoEnabled || ($p['kind']??'')!=='found' || ($p['status']??'')!=='active')return [];
    $seconds=$p['expire']>0?$p['expire']-$now:null;
    $left=$p['limit']>0?max(0,$p['limit']-$p['used']):null;
    $notices=[];
    if($seconds!==null && $seconds>86400 && $seconds<=3*86400 && empty($state['warn3']))
        $notices['warn3']=$seconds;
    $reasons=[];
    if($seconds!==null && $seconds>0 && $seconds<=86400 && empty($state['warn24']))
        $reasons['warn24']=max(1,(int)ceil($seconds/3600)).' ساعت';
    if($left!==null && $left>0 && $left<=2*KW_GIB && empty($state['warnVolume']))
        $reasons['warnVolume']=number_format($left/KW_GIB,2,'.','').' گیگ';
    if($reasons)$notices['combined']=$reasons;
    return $notices;
}
function kwNotice3($o,$seconds) {
    $days=max(1,(int)ceil($seconds/86400));
    return "⏳ <b>یادآوری تمدید اشتراک</b>\n\n👤 نام اشتراک: <code>".kwEscape($o['remark'])."</code>\n".
        "📅 زمان باقی‌مانده: <b>حدود ".$days." روز</b>\n\n".
        "برای ادامه اتصال، پیش از اتمام اعتبار اشتراک خود را تمدید کنید.\n🤖 برای تمدید بدون نیاز به اقدام دستی، قابلیت خودکار را فعال کنید.";
}
function kwNoticeFull($remark,array $remaining) {
    $time=isset($remaining['warn24']);$volume=isset($remaining['warnVolume']);
    $title=$time&&$volume?'⚠️ اشتراک در آستانه اتمام':($time?'⏰ ۲۴ ساعت یا کمتر تا پایان اشتراک':'📉 هشدار کاهش حجم اشتراک');
    $msg="<b>".$title."</b>\n\n👤 نام اشتراک: <code>".kwEscape($remark)."</code>";
    if($time)$msg.="\n📅 زمان باقی‌مانده: <b>".kwEscape($remaining['warn24'])."</b>";
    if($volume)$msg.="\n📦 حجم باقی‌مانده: <b>".kwEscape($remaining['warnVolume'])."</b>";
    $msg.="\n\n".($time?'برای جلوگیری از قطع اتصال، اشتراک خود را تمدید کنید.':'برای ادامه اتصال، حجم اشتراک خود را افزایش دهید.');
    return $msg."\n🤖 می‌توانید تمدید و افزایش حجم خودکار را فعال کنید.";
}
function kwNoticeFinal($remark,string $reason) {
    $why=$reason==='time'?'زمان اشتراک به پایان رسیده است.':'حجم اشتراک به پایان رسیده است.';
    return "🔴 <b>اتصال اشتراک متوقف شده است</b>\n\n👤 نام اشتراک: <code>".kwEscape($remark)."</code>\n".$why.
        "\n\n⚠️ <b>۵ روز (۱۲۰ ساعت) فرصت دارید</b> تا اشتراک را تمدید یا در صورت باقی‌ماندن زمان، حجم آن را افزایش دهید.".
        "\nدر صورت باقی‌ماندن اشتراک بدون اعتبار، پس از این مهلت و تأیید مجدد شرایط، اشتراک از سرور حذف خواهد شد.";
}
function kwDeletedText($remark,$reason) {
    $missing=in_array($reason,['missing','legacy'],true);
    return "🗑 <b>اشتراک حذف شد</b>\n\n👤 نام اشتراک: <code>".kwEscape($remark)."</code>\n".
        ($missing?'اشتراک دیگر در سرور موجود نیست و از فهرست اکانت‌های شما حذف شد.':
            'مهلت تمدید به پایان رسید و اشتراک منقضی‌شده از سرور و فهرست اکانت‌های شما حذف شد.').
        "\n\nبرای اتصال مجدد می‌توانید اشتراک جدید خریداری کنید.";
}
function kwDeletionKeys() {
    global $kwBotState;
    $keys=[];
    if (($kwBotState['sellState']??'')==='on') $keys[]=[['text'=>'🛒 خرید اکانت جدید','callback_data'=>'buySubscription','style'=>'success']];
    $keys[]=[['text'=>'🔙 بازگشت به منوی اصلی','callback_data'=>'mainMenu','style'=>'danger']];
    return $keys;
}
function kwDeliverDeletion($id,$identity,$state,$deletedAt) {
    global $admin,$kwDry;
    if ($kwDry) return;
    $d=$state['deleted']??null;
    if (!is_array($d)) return;
    $reason=$d['reason'];
    if (empty($d['user_sent']) && (int)($d['user_attempts']??0)<5) {
        $d['user_attempts']=(int)($d['user_attempts']??0)+1;
        $d['user_sent']=kwTelegram($d['uid'],kwDeletedText($d['remark'],$reason),kwDeletionKeys(),'HTML');
        $state['deleted']=$d; kwSaveState($id,$identity,$state,$deletedAt,1);
    }
    if (empty($d['admin_sent']) && (int)($d['admin_attempts']??0)<5) {
        $d['admin_attempts']=(int)($d['admin_attempts']??0)+1;
        $labels=['time'=>'انقضای زمان؛ حذف از مرزبان تأیید شد','volume'=>'اتمام حجم؛ حذف از مرزبان تأیید شد',
            'missing'=>'عدم وجود در مرزبان پس از تأییدهای جداگانه','legacy'=>'رکورد قدیمی سنایی/سرور حذف‌شده بدون پلن'];
        $name=(string)$d['uid'];
        try {
            $customer=kwRow('SELECT name FROM users WHERE userid=? LIMIT 1','s',$name);
            if(trim((string)($customer['name']??''))!=='') $name=html_entity_decode((string)$customer['name'],ENT_QUOTES|ENT_HTML5,'UTF-8');
        } catch(Throwable $ignored) {}
        $name=trim(preg_replace('/[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u',' ',$name)??(string)$d['uid']);
        if(preg_match('/^(.{80}).+$/us',$name,$m)) $name=$m[1].'…';
        $esc=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        static $cleanupTemplate=null;
        if($cleanupTemplate===null){include __DIR__.'/values.php';$cleanupTemplate=$reportValues['cleanup'];}
        $msg=strtr($cleanupTemplate,['{name}'=>$esc($name)])."\n\n👤 کاربر: ".$esc($d['uid'])."\n📦 سرویس: ".$esc($d['remark']).
            "\n🆔 سفارش: ".$esc($id)."\n🌍 شناسه سرور: ".$esc($d['server'])."\n📌 دلیل: ".($labels[$reason]??'پاکسازی تأییدشده').
            "\n✅ رکورد ربات حذف شد\n🕒 زمان ایران: ".date('Y-m-d H:i:s',$deletedAt);
        $d['admin_sent']=!empty($admin) && kwTelegram($admin,$msg,[],'HTML');
    }
    $state['deleted']=$d;
    $pending=(!empty($d['user_sent']) || (int)($d['user_attempts']??0)>=5)
        && (!empty($d['admin_sent']) || (int)($d['admin_attempts']??0)>=5) ? 0 : 1;
    kwSaveState($id,$identity,$state,$deletedAt,$pending);
}
function kwCleanupLocal($o,$server,$identity,$reason) {
    global $kwDb,$kwDry;
    $id=(string)$o['id'];
    if (isset($GLOBALS['kwCanMutateOrders']) && !$GLOBALS['kwCanMutateOrders']) { kwLog('Local cleanup disabled: orders_list is not InnoDB'); return false; }
    if ($kwDry) { kwLog('DRY-RUN: would remove bot order '.$id.' reason='.$reason); return false; }
    // NEVER delete by UUID alone. Re-read the exact order under a DB row lock.
    $kwDb->begin_transaction();
    try {
        $current=kwLocalOrder($id,true);
        if (!kwSameOrder($o,$current) || kwIdentity($current,kwServer($current['server_id']))!==$identity || kwPendingPayment($current)) {
            $kwDb->rollback(); kwLog('Local cleanup postponed: changed order or pending payment '.$id); return false;
        }
        // Legacy local-only cleanup is permitted only with the explicit
        // old/missing-plan conditions, checked again inside the transaction.
        if ($reason==='legacy' && !kwLegacyEligible($current,kwServer($current['server_id']),time())) {
            $kwDb->rollback(); return false;
        }
        $n=kwWrite('DELETE FROM orders_list WHERE id=? AND userid=? AND server_id=? AND BINARY remark=BINARY ? AND status=1',
            'ssss',$id,(string)$o['userid'],(string)$o['server_id'],(string)$o['remark']);
        if ($n!==1) throw new RuntimeException('Unexpected local deletion count');
        $deletedAt=time();
        $state=['deleted'=>['uid'=>(string)$o['userid'],'remark'=>(string)$o['remark'],'server'=>(string)$o['server_id'],
            'reason'=>$reason,'user_attempts'=>0,'admin_attempts'=>0,'user_sent'=>false,'admin_sent'=>false]];
        kwSaveState($id,$identity,$state,$deletedAt,1);
        $kwDb->commit();
    } catch (Throwable $e) { $kwDb->rollback(); throw $e; }
    kwLog('Confirmed local cleanup: order '.$id.' reason='.$reason);
    try { kwDeliverDeletion($id,$identity,$state,$deletedAt); } catch (Throwable $e) { kwLog('Deletion notification queued for '.$id); }
    return true;
}
function kwCanDeleteNow($o,$server,$identity) {
    if (isset($GLOBALS['kwCanMutateOrders']) && !$GLOBALS['kwCanMutateOrders']) return false;
    $fresh=kwLocalOrder($o['id']);
    return kwSameOrder($o,$fresh) && kwIdentity($fresh,kwServer($fresh['server_id']))===$identity &&
        !kwPendingPayment($fresh) && !kwDuplicateTarget($fresh,$server);
}
function kwProcess($id,?array $bulk=null) {
    global $kwDry,$dbName,$kwDb;
    $o=kwLocalOrder($id);
    if (!$o) return;
    // This is the same named, per-service mutex used by bot.php payment mutations.
    $lock='kzm_'.substr(hash('sha256',(string)$dbName.'|'.$o['server_id'].'|'.$o['remark']),0,56);
    if (!kwAcquire($lock)) { kwLog('Service busy; skipped order '.$id); return; }
    try {
        $fresh=kwLocalOrder($id);
        if (!$fresh || (string)$fresh['server_id']!==(string)$o['server_id'] || $fresh['remark']!==$o['remark']) return;
        $o=$fresh; $server=kwServer($o['server_id']); $identity=kwIdentity($o,$server); $now=time();
        $state=kwReadState($id,$identity);
        if (!$server || strtolower((string)$server['type'])!=='marzban') {
            // KZM owner confirmed the old Sanaei configs are retired. Only
            // old, expired/no-date rows whose plan is also missing qualify.
            // No remote call or remote deletion is ever made for these rows.
            if (!kwLegacyEligible($o,$server,$now)) {
                unset($state['legacy_since']); kwSaveState($id,$identity,$state);
                if ($kwDry) kwLog('Legacy row '.$id.' not eligible; retained');
                return;
            }
            if (empty($state['legacy_since'])) $state['legacy_since']=$now;
            kwSaveState($id,$identity,$state);
            if ($now-(int)$state['legacy_since']>=KW_LEGACY_SPAN && !kwPendingPayment($o))
                kwCleanupLocal($o,$server,$identity,'legacy');
            else kwLog('Old orphan '.$id.' awaiting second local confirmation');
            return;
        }
        unset($state['legacy_since']);
        if (kwDuplicateTarget($o,$server)) { kwLog('Ambiguous shared panel username; retained order '.$id); return; }
        if(kwBulkUsable($bulk,$o,$server,$state,$now,microtime(true))){
            $p=$bulk['snapshot'];
            $GLOBALS['kwBulkHits']=($GLOBALS['kwBulkHits']??0)+1;
        }else{
            $GLOBALS['kwSingleReads']=($GLOBALS['kwSingleReads']??0)+1;
            $p=kwSnapshot(kwPanelRequest($server,(string)$o['remark']),(string)$o['remark']);
        }
        if ($p['kind']==='unknown') {
            kwClearMissing($state); kwClearInactive($state);
            kwSaveState($id,$identity,$state);
            kwLog('Panel status uncertain; retained order '.$id); return;
        }
        if ($p['kind']==='missing') {
            kwClearInactive($state);
            $ready=kwObserveMissing($state,$now);
            kwSaveState($id,$identity,$state);
            if (!$ready) { kwLog('Order '.$id.' confirmed missing '.$state['missing_count'].' time(s); retained for recheck'); return; }
            if (!kwCanDeleteNow($o,$server,$identity)) return;
            // Last fresh GET, never a DELETE, for an already missing remote user.
            $verify=kwSnapshot(kwPanelRequest($server,(string)$o['remark']),(string)$o['remark']);
            if ($verify['kind']!=='missing') {
                kwClearMissing($state);
                if ($verify['kind']==='found') { kwResetWarnings($state); $state['snapshot']=$verify; }
                kwSaveState($id,$identity,$state); return;
            }
            kwCleanupLocal($o,$server,$identity,'missing');
            return;
        }
        // A reappearing, recharged or recreated user gets a new warning cycle.
        if (!empty($state['missing_count'])||kwRecharged($state['snapshot']??null,$p)) kwResetWarnings($state);
        kwClearMissing($state);
        $state['snapshot']=$p;
        // A record with no plan but an existing remote user may be a manual
        // or reassigned account: only missing-record cleanup is allowed here.
        if (!kwPlanExists($o['fileid'])) {
            kwClearInactive($state); kwSaveState($id,$identity,$state);
            kwLog('Existing panel user without a bot plan; retained order '.$id); return;
        }
        // A new remote account that reused an old service name is not proven
        // to be the original bot-created account. Preserve it.
        $created=$p['created']!==''?strtotime($p['created']):false;
        if ($created===false || (int)($o['date']??0)<=0 || abs($created-(int)$o['date'])>86400) {
            kwClearInactive($state); kwSaveState($id,$identity,$state);
            kwLog('Panel user creation does not match bot order; retained order '.$id); return;
        }
        // Never shorten local expiry from an uncertain or older panel value.
        // Manual renewals with a later panel expiry are synced back to the bot.
        if ($p['expire']>0 && $p['expire']>(int)($o['expire_date']??0) && !$kwDry) {
            kwWrite('UPDATE orders_list SET expire_date=?,notif=0 WHERE id=? AND userid=? AND server_id=? AND BINARY remark=BINARY ? AND status=1 AND expire_date <=> ?',
                'isssss',$p['expire'],(string)$o['id'],(string)$o['userid'],(string)$o['server_id'],(string)$o['remark'],
                $o['expire_date']===null?null:(string)$o['expire_date']);
            $o=kwLocalOrder($id);
            if (!$o || kwIdentity($o,$server)!==$identity) return;
        }
        // Read consent under the per-service lock (including dry-run).
        // If the preference table is temporarily unreadable, safely defer this
        // service instead of issuing an ordinary warning or deleting it.
        $autoPref=null;
        if (!empty($GLOBALS['kwAutoServiceTable'])) {
            try {
                $aid=kzmAsIdentity($o,$server);
                $autoPref=kwRow('SELECT enabled,identity_hash FROM kzm_auto_service WHERE order_id=? AND identity_hash=? AND enabled=1',
                    'is',(int)$id,$aid);
                if ($autoPref && !$kwDry) {
                    $due=kzmAsDue($p,$now);
                    if ($due!==null && ((int)$o['amount']>0 || !empty($o['agent_bought']))) {
                        kwWrite('UPDATE kzm_auto_service SET due_at=IF(due_at=0,?,due_at) WHERE order_id=? AND identity_hash=? AND enabled=1',
                            'iis',$now,(int)$id,$aid);
                    } else {
                        kwWrite('UPDATE kzm_auto_service SET due_at=0 WHERE order_id=? AND identity_hash=? AND enabled=1 AND due_at<>0',
                            'is',(int)$id,$aid);
                    }
                }
            } catch (Throwable $e) { kwLog('Auto service preference/queue deferred for order '.$id); return; }
        }
        $autoEnabled=(bool)$autoPref;
        $reason=kwInactiveReason($p,$now,(int)($o['expire_date']??0));
        if ($reason===null) {
            kwClearInactive($state);
            $notices=kwRoutineNotices($p,$state,$now,$autoEnabled);
            if(isset($notices['warn3']) &&
                kwTelegram($o['userid'],kwNotice3($o,$notices['warn3']),kwWarnKeys($o),'HTML')) $state['warn3']=$now;
            if(isset($notices['combined']) &&
                kwTelegram($o['userid'],kwNoticeFull($o['remark'],$notices['combined']),kwWarnKeys($o),'HTML'))
                foreach($notices['combined'] as $flag=>$ignored)$state[$flag]=$now;
            kwSaveState($id,$identity,$state);
            return;
        }
        if (($state['inactive_reason']??null)!==$reason || empty($state['inactive_since'])) {
            kwClearInactive($state); $state['inactive_since']=$now; $state['inactive_reason']=$reason;
        }
        if ($autoEnabled) {
            // The payment worker sends the wallet-only final warning and stores
            // confirmed delivery in this same state under the service mutex.
            // A previous ordinary final notice is not an auto-wallet notice.
            if (($state['inactive_notice_mode']??'manual')!=='wallet') unset($state['inactive_notice']);
        } else {
            // Switching back to manual mode requires a manual final notice.
            if (($state['inactive_notice_mode']??'manual')==='wallet') {
                unset($state['inactive_notice'],$state['inactive_notice_mode'],$state['auto_wallet']);
            }
            if (empty($state['inactive_notice']) &&
                kwTelegram($o['userid'],kwNoticeFinal($o['remark'],$reason),kwWarnKeys($o),'HTML')) {
                $state['inactive_notice']=$now;
                $state['inactive_notice_mode']='manual';
            }
        }
        kwSaveState($id,$identity,$state);
        // Full grace from a successfully delivered final warning. A blocked bot
        // or an ambiguous delivery cannot advance a destructive timer.
        if (empty($state['inactive_notice'])||$now-max((int)$state['inactive_since'],(int)$state['inactive_notice'])<KW_GRACE) return;
        if ($autoEnabled) {
            $wallets=kwRows('SELECT wallet FROM users WHERE userid=?','s',(string)$o['userid']);
            if(count($wallets)!==1 || !kzmAsWalletDeleteEligible($state,$p,(int)$wallets[0]['wallet'],time())) return;
        }
        if (!kwCanDeleteNow($o,$server,$identity)) return;
        // Immediately re-read the actual panel before destructive operations.
        $verify=kwSnapshot(kwPanelRequest($server,(string)$o['remark']),(string)$o['remark']);
        if ($verify['kind']!=='found'||kwRecharged($p,$verify)||kwInactiveReason($verify,time(),(int)$o['expire_date'])!==$reason ||
            $verify['expire']!==$p['expire']||$verify['limit']!==$p['limit']||$verify['created']!==$p['created']||
            !kwPlanExists($o['fileid'])||!kwCanDeleteNow($o,$server,$identity)) {
            kwClearInactive($state);
            if ($verify['kind']==='found') { if (kwRecharged($p,$verify)) kwResetWarnings($state); $state['snapshot']=$verify; }
            kwSaveState($id,$identity,$state); kwLog('Changed/uncertain service; deletion cancelled '.$id); return;
        }
        if ($kwDry) { kwLog('DRY-RUN: would DELETE verified inactive panel user for order '.$id); return; }
        $walletTx=false;
        try {
            if ($autoEnabled) {
                // Rare deletion only: serialize the final wallet check with
                // top-ups or debits until the remote deletion is confirmed.
                $kwDb->begin_transaction();$walletTx=true;
                $wallets=kwRows('SELECT wallet FROM users WHERE userid=? FOR UPDATE','s',(string)$o['userid']);
                if(count($wallets)!==1 || !kzmAsWalletDeleteEligible($state,$verify,(int)$wallets[0]['wallet'],time()) ||
                    !kwCanDeleteNow($o,$server,$identity)) {
                    kwLog('Auto service wallet changed/verification stale; deletion deferred '.$id);return;
                }
            }
            $result=kwPanelRequest($server,(string)$o['remark'],'DELETE');
            if (!empty($result['error']) || !(($result['status']>=200&&$result['status']<300)||kwIsMissing($result))) {
                kwLog('Panel DELETE unsuccessful/uncertain; local order kept '.$id);
                return;
            }
            // Separately authenticated GET must return the exact 404 detail.
            $after=kwPanelRequest($server,(string)$o['remark']);
            if (!kwIsMissing($after)) {
                kwLog('Panel deletion not independently confirmed; local order kept '.$id); return;
            }
        } finally {
            // Read-only transaction: release the wallet lock before the
            // existing local cleanup transaction. No balance was changed.
            if($walletTx)$kwDb->rollback();
        }
        kwCleanupLocal($o,$server,$identity,$reason);
    } finally { kwRelease($lock); }
}
function kwScanMayContinue(int $processed,float $deadline): bool {
    if(microtime(true)>=$deadline || $processed>=KW_BULK_ORDER_LIMIT ||
        ($GLOBALS['kwSingleReads']??0)>=KW_BATCH)return false;
    // Explicit single-read mode and a run with no usable bulk results retain
    // the original cap on attempted orders (including legacy rows).
    return $processed<KW_BATCH || (empty($GLOBALS['kwSingleOnly']) && ($GLOBALS['kwBulkHits']??0)>0);
}
function kwMain() {
    global $kwDb,$kwDry,$kwBotState,$dbName,$dbUserName,$dbPassword,$botToken,$admin;
    $args=PHP_SAPI==='cli'?($GLOBALS['argv']??[]):[];
    $kwDry=in_array('--dry-run',$args,true);
    $audit=in_array('--audit-legacy',$args,true);
    // Standalone bootstrap: config.php in the current bot deliberately exits
    // on requests without a Telegram update, which previously stopped cron.
    chdir(dirname(__DIR__));
    require_once dirname(__DIR__).'/baseInfo.php';
    if (empty($dbName)||empty($dbUserName)||empty($botToken)) throw new RuntimeException('Incomplete baseInfo.php configuration');
    mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
    $kwDb=new mysqli('localhost',$dbUserName,$dbPassword,$dbName);
    $kwDb->set_charset('utf8mb4');
    $engine=kwRow("SELECT ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='orders_list'");
    if (!$engine) throw new RuntimeException('orders_list not found');
    $GLOBALS['kwCanMutateOrders']=strtoupper((string)($engine['engine']??''))==='INNODB';
    if (!$GLOBALS['kwCanMutateOrders']) kwLog('WARNING: orders_list is not InnoDB; destructive cleanup disabled, warnings only.');
    $globalLock='kzm_warn_'.substr(hash('sha256',(string)$dbName),0,48);
    if (!kwAcquire($globalLock)) { kwLog('Another worker is running; exiting'); return; }
    try {
        if ($audit) {
            $rows=kwRows("SELECT o.server_id,COALESCE(s.type,'missing') AS panel_type,COUNT(*) AS total,
                SUM(CASE WHEN p.id IS NULL AND o.date>0 AND o.date<=? AND (o.expire_date<=0 OR o.expire_date IS NULL OR o.expire_date<=?) THEN 1 ELSE 0 END) AS candidate_count
                FROM orders_list o LEFT JOIN server_config s ON s.id=o.server_id LEFT JOIN server_plans p ON p.id=o.fileid
                WHERE o.status=1 AND (s.id IS NULL OR s.type<>'marzban') GROUP BY o.server_id,s.type ORDER BY o.server_id",
                'ii',time()-KW_LEGACY_AGE,time()-KW_LEGACY_AGE);
            foreach ($rows as $r) kwLog('Legacy server '.$r['server_id'].' type='.$r['panel_type'].' rows='.$r['total'].' old/no-plan candidates='.$r['candidate_count']);
            kwLog('Audit only; no accounts or orders modified.'); return;
        }
        $exists=kwRow("SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='kzm_warn_state'");
        if ((int)($exists['n']??0)===0) {
            if ($kwDry) { kwLog('No confirmation history yet; dry-run uses an empty state without creating a table.'); }
            else $kwDb->query("CREATE TABLE IF NOT EXISTS kzm_warn_state (
                order_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,identity_hash CHAR(64) NOT NULL,
                state_json LONGTEXT NOT NULL,deleted_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
                notify_pending TINYINT UNSIGNED NOT NULL DEFAULT 0,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                KEY pending_updated (notify_pending,updated_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
        $GLOBALS['kwStateAvailable']=((int)($exists['n']??0)>0 || !$kwDry);
        $stateEngine=kwRow("SELECT ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='kzm_warn_state'");
        if ($GLOBALS['kwStateAvailable'] && strtoupper((string)($stateEngine['engine']??''))!=='INNODB') throw new RuntimeException('Invalid warning state engine');
        // The global DB lock already prevents simultaneous CLI/web workers.
        // Also throttle sequential legacy HTTP requests to normal cron cadence.
        $cursorIdentity=hash('sha256','KZM warn cursor v1');
        $cursor=kwReadState(0,$cursorIdentity);
        if (PHP_SAPI!=='cli') {
            $lastWeb=(int)($cursor['last_web_start']??0);
            if ($lastWeb>0 && time()-$lastWeb<55) { kwLog('Web cron throttled'); return; }
            $cursor['last_web_start']=time();
            kwSaveState(0,$cursorIdentity,$cursor);
        }
        $setting=kwRow("SELECT value FROM setting WHERE type='BOT_STATES' LIMIT 1");
        $kwBotState=json_decode((string)($setting['value']??''),true);
        if (!is_array($kwBotState)) $kwBotState=[];
        $GLOBALS['kwAutoServiceOrders']=[];
        $GLOBALS['kwAutoServiceTable']=(bool)kwRow("SELECT 1 AS present FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='kzm_auto_service'");
        if (!$kwDry && $GLOBALS['kwAutoServiceTable']) {
            foreach(kwRows('SELECT order_id FROM kzm_auto_service WHERE enabled=1') as $a)
                $GLOBALS['kwAutoServiceOrders'][(int)$a['order_id']]=true;
        }
        $start=microtime(true);
        if (!$kwDry) {
            foreach (kwRows('SELECT order_id,identity_hash,state_json,deleted_at FROM kzm_warn_state WHERE notify_pending=1 AND deleted_at>0 ORDER BY updated_at ASC LIMIT 5') as $pending) {
                if (microtime(true)-$start>15) break;
                try {
                    $s=json_decode($pending['state_json'],true);
                    if (is_array($s)) kwDeliverDeletion($pending['order_id'],$pending['identity_hash'],$s,(int)$pending['deleted_at']);
                } catch (Throwable $e) { kwLog('Notification retry deferred for '.$pending['order_id']); }
            }
        }
        // Round-robin priority and ordinary scans share the old 50-second
        // budget. Normal healthy services can now advance in 100-row pages;
        // at most 100 initial individual reads even on an unsupported panel.
        $GLOBALS['kwSingleOnly']=in_array('--single',$args,true);
        $GLOBALS['kwBulkUnsupported']=is_array($cursor['bulk_unsupported_until']??null)?
            array_filter($cursor['bulk_unsupported_until'],static fn($t)=>(int)$t>time()):[];
        $GLOBALS['kwBulkRequests']=0;
        $GLOBALS['kwBulkHits']=0;
        $GLOBALS['kwSingleReads']=0;
        $columns='o.id,o.userid,o.server_id,o.fileid,o.remark,o.uuid,o.status,o.date,o.expire_date,o.amount,o.agent_bought';
        $deadline=$start+KW_TIME_BUDGET;
        $priorityDone=[];
        if (!$kwDry && $GLOBALS['kwAutoServiceOrders'] && microtime(true)-$start<15) {
            $autoLast=max(0,(int)($cursor['auto_last']??0));
            $priority=kwRows('SELECT '.$columns.' FROM kzm_auto_service a JOIN orders_list o ON o.id=a.order_id
                WHERE a.enabled=1 AND o.status=1 AND a.order_id>? ORDER BY a.order_id LIMIT 25','i',$autoLast);
            if(!$priority && $autoLast>0){
                $cursor['auto_last']=0;
                $priority=kwRows('SELECT '.$columns.' FROM kzm_auto_service a JOIN orders_list o ON o.id=a.order_id
                    WHERE a.enabled=1 AND o.status=1 ORDER BY a.order_id LIMIT 25');
            }
            $bulk=kwBulkPrepare($priority,min($deadline,$start+15));
            foreach($priority as $row){
                if(microtime(true)-$start>=15||$GLOBALS['kwSingleReads']>=KW_BATCH)break;
                $id=(string)$row['id'];
                try { kwProcess($id,$bulk[$id]??null); }
                catch(Throwable $e){kwLog('Priority order '.$id.' safely deferred');}
                $priorityDone[$id]=true;
                $cursor['auto_last']=(int)$id;
            }
            $cursor['bulk_unsupported_until']=$GLOBALS['kwBulkUnsupported'];
            kwSaveState(0,$cursorIdentity,$cursor);
            unset($bulk);
        }
        $last=(string)($cursor['last']??'0');
        if (!preg_match('/^[0-9]+$/D',$last)) $last='0';
        $initialLast=$last;$wrapped=false;
        $processed=count($priorityDone);
        // A read-only --dry-run follows the same bulk path, but never saves
        // cursor/state, mutates services, queues purchases or sends messages.
        while(kwScanMayContinue($processed,$deadline)){
            $batch=$wrapped?
                kwRows('SELECT '.$columns.' FROM orders_list o WHERE o.status=1 AND o.id>? AND o.id<=? ORDER BY o.id LIMIT ?',
                    'ssi',$last,$initialLast,KW_BULK_PAGE):
                kwRows('SELECT '.$columns.' FROM orders_list o WHERE o.status=1 AND o.id>? ORDER BY o.id LIMIT ?',
                    'si',$last,KW_BULK_PAGE);
            if(!$batch){
                if($wrapped||$initialLast==='0')break;
                $wrapped=true;$last='0';$cursor['last']='0';
                if(!$kwDry)kwSaveState(0,$cursorIdentity,$cursor);
                continue;
            }
            $candidates=array_values(array_filter($batch,static fn($r)=>!isset($priorityDone[(string)$r['id']])));
            $bulk=kwBulkPrepare($candidates,$deadline);
            $stopped=false;
            foreach($batch as $row){
                if(!kwScanMayContinue($processed,$deadline)){
                    $stopped=true;break;
                }
                $id=(string)$row['id'];
                if(!isset($priorityDone[$id])){
                    try { kwProcess($id,$bulk[$id]??null); }
                    catch (Throwable $e) { kwLog('Order '.$id.' safely deferred: '.get_class($e).' / '.$e->getCode()); }
                    $processed++;
                }
                // Cursor moves only past rows actually attempted (or completed
                // in the priority pass). Stop/wrap cannot silently skip a row.
                $last=$id;$cursor['last']=$id;
            }
            $cursor['bulk_unsupported_until']=$GLOBALS['kwBulkUnsupported'];
            if(!$kwDry)kwSaveState(0,$cursorIdentity,$cursor);
            unset($bulk);
            if($stopped)break;
        }
        kwLog(($kwDry?'DRY-RUN ':'').'checked '.$processed.' order(s). Bulk requests: '.$GLOBALS['kwBulkRequests'].
            ', bulk snapshots used: '.$GLOBALS['kwBulkHits'].', individual service reads: '.$GLOBALS['kwSingleReads'].
            ', elapsed: '.round(microtime(true)-$start,2).'s.');
    } finally { kwRelease($globalLock); $kwDb->close(); }
}
if (!defined('KZM_WARN_TEST')) {
    error_reporting(E_ALL); ini_set('display_errors',PHP_SAPI==='cli'?'stderr':'0'); date_default_timezone_set('Asia/Tehran');
    try {
        kwMain();
        if (PHP_SAPI!=='cli') http_response_code(204);
    } catch (Throwable $e) {
        kwLog('Worker stopped safely: '.$e->getMessage());
        if (PHP_SAPI!=='cli') { http_response_code(500); exit('Worker stopped safely'); }
        exit(1);
    }
}
