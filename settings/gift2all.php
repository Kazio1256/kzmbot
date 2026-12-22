<?php
// New jobs only. Old queue rows are never eligible.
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
if(PHP_SAPI!=='cli'&&!kwHttpSelfOrigin($_SERVER)){http_response_code(403);exit;}
require_once __DIR__.'/../config.php';
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
function kgQuery($sql,$types='',...$args){
    global $connection;
    $s=$connection->prepare($sql);
    if($types!=='')$s->bind_param($types,...$args);
    $s->execute();return $s;
}
function kgRow($sql,$types='',...$args){
    $s=kgQuery($sql,$types,...$args);
    try{return $s->get_result()->fetch_assoc();}finally{$s->close();}
}
function kgLock($lock){return (int)(kgRow('SELECT GET_LOCK(?,0) AS ok','s',$lock)['ok']??0)===1;}
function kgUnlock($lock){kgQuery('SELECT RELEASE_LOCK(?)','s',$lock)->close();}
function kgStatus($job,$order,$status){kgQuery('UPDATE kzm_gift_attempt SET status=? WHERE job_id=? AND order_id=?','sii',$status,$job,$order)->close();}
$lock='kzm_gift_'.substr(hash('sha256',(string)$dbName),0,48);
if(!kgLock($lock))exit;
$deadline=microtime(true)+35;
try{
    // Do nothing until a new gift has initialized the opt-in queue. Never run old jobs.
    if(!kzmSchemaColumnExists('gift_list','kzm_ready') || !kzmSchemaColumnExists('gift_list','kzm_max_order_id') || !kzmSchemaTableExists('kzm_gift_attempt'))return;
    // A previous interrupted remote operation must never be attempted again.
    kgQuery("UPDATE kzm_gift_attempt SET status='review_required' WHERE status='started'")->close();
    $job=kgRow("SELECT * FROM gift_list WHERE kzm_ready=1 ORDER BY id LIMIT 1");
    if(!$job)exit;
    $jid=(int)$job['id'];$sid=(int)$job['server_id'];
    $server=kgRow('SELECT type FROM server_config WHERE id=?','i',$sid);
    if(($server['type']??'')!=='marzban'){
        kgQuery('UPDATE gift_list SET kzm_ready=2 WHERE id=?','i',$jid)->close();
        sendMessage('هدیه همگانی #'.$jid.' متوقف شد: فقط مرزبان پشتیبانی می‌شود.',null,null,$admin);exit;
    }
    for($i=0;$i<15&&microtime(true)<$deadline;$i++){
        $o=kgRow('SELECT * FROM orders_list WHERE server_id=? AND id>? AND id<=? AND status=1 ORDER BY id LIMIT 1','iii',$sid,(int)$job['offset'],(int)$job['kzm_max_order_id']);
        if(!$o){
            kgQuery('UPDATE gift_list SET kzm_ready=2 WHERE id=?','i',$jid)->close();
            $stats=kgRow("SELECT SUM(status='done') AS done,SUM(status='review_required') AS review,SUM(status='skipped') AS skipped FROM kzm_gift_attempt WHERE job_id=?",'i',$jid);
            sendMessage('هدیه همگانی #'.$jid.' به پایان رسید. موفق: '.(int)$stats['done'].' | نیازمند بررسی: '.(int)$stats['review'].' | رد شده: '.(int)$stats['skipped'],null,null,$admin);break;
        }
        $oid=(int)$o['id'];$remark=(string)$o['remark'];
        $serviceLock='kzm_'.substr(hash('sha256',(string)$dbName.'|'.$sid.'|'.$remark),0,56);
        if(!kgLock($serviceLock))break;
        try{
            $s=kgQuery("INSERT IGNORE INTO kzm_gift_attempt(job_id,order_id,status) VALUES (?,?,'started')",'ii',$jid,$oid);
            $fresh=$s->affected_rows===1;$s->close();
            // The attempt is durable before cursor advancement and the remote call.
            kgQuery('UPDATE gift_list SET offset=? WHERE id=? AND kzm_ready=1','ii',$oid,$jid)->close();$job['offset']=$oid;
            if(!$fresh)continue;
            $live=getMarzbanUser($sid,$remark);
            if(!is_object($live)||($live->username??null)!==$remark){kgStatus($jid,$oid,'review_required');continue;}
            if(($live->status??'')!=='active'||(int)($live->expire??0)<=time()||(int)($live->data_limit??0)<=0){
                kgStatus($jid,$oid,'skipped');continue;
            }
            $params=['remark'=>$remark];
            if((int)$job['day']>0)$params['plus_day']=(int)$job['day'];
            if((int)$job['volume']>0)$params['plus_volume']=(int)$job['volume']/1024;
            if(count($params)<2){kgStatus($jid,$oid,'skipped');continue;}
            $result=editMarzbanConfig($sid,$params);
            if(empty($result->success)||!isset($result->expire)){kgStatus($jid,$oid,'review_required');continue;}
            $expiry=(int)$result->expire;
            kgQuery('UPDATE orders_list SET expire_date=?,notif=0 WHERE id=? AND server_id=? AND remark=?','iiis',$expiry,$oid,$sid,$remark)->close();
            kgStatus($jid,$oid,'done');
            sendMessage('🎁 هدیه به سرویس '.$remark.' اضافه شد. حجم: '.(int)$job['volume'].' مگابایت | زمان: '.(int)$job['day'].' روز',null,null,$o['userid']);
        }catch(Throwable $e){
            try{kgStatus($jid,$oid,'review_required');}catch(Throwable $ignored){}
            error_log('KZM gift review: job='.$jid.' order='.$oid);
        }finally{kgUnlock($serviceLock);}
    }
}catch(Throwable $e){error_log('KZM gift worker: '.$e->getMessage());}
finally{kgUnlock($lock);}
