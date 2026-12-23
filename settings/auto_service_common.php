<?php
// Pure policy shared by warning scanner and payment worker. No standalone action.
if (!defined('KZM_WEBHOOK_ENTRY') && !defined('KZM_WARN_AUTO_INCLUDED') && !defined('KZM_AUTO_SERVICE_TEST')) exit;
function kzmAsIdentity(array $o,array $server): string {
    return hash('sha256',json_encode([(string)$o['id'],(string)$o['userid'],(string)$o['server_id'],
        (string)$o['remark'],(string)$o['date'],rtrim((string)$server['panel_url'],'/'),
        (string)$server['username']],JSON_THROW_ON_ERROR));
}
// Stable identity of warning/delete history, including original order plan.
function kzmAsWarnIdentity(array $o,?array $server): string {
    return hash('sha256',json_encode([(string)$o['id'],(string)$o['userid'],(string)$o['server_id'],
        (string)$o['fileid'],(string)$o['remark'],(string)($o['uuid']??''),(string)($o['date']??''),
        (string)($server['type']??''),(string)($server['panel_url']??''),(string)($server['username']??'')],JSON_THROW_ON_ERROR));
}
// Identical final-inactivity policy in both cron workers.
function kzmAsInactiveReason(array $p,int $now,int $localExpiry=0): ?string {
    if (($p['kind']??'')!=='found'||!in_array($p['status']??'',['expired','limited'],true)) return null;
    if ($p['expire']>0 && $p['expire']<=$now && $localExpiry>$now) return null;
    if ($p['expire']>0 && $p['expire']<=$now) return 'time';
    if ($p['limit']>0 && $p['used']>=$p['limit'] && ($p['reset']??'')==='no_reset') return 'volume';
    return null;
}
function kzmAsWarningSnapshot(array $p): array {
    return ['kind'=>'found','status'=>$p['status'],'expire'=>$p['expire'],'limit'=>$p['limit'],'used'=>$p['used'],
        'created'=>$p['created_text']??$p['created'],'reset'=>$p['reset']??'unknown'];
}
function kzmAsWarningRecharged($old,array $new): bool {
    if (!is_array($old)||($old['kind']??'')!=='found') return false;
    return (($old['created']??'')!==''&&($new['created']??'')!==''&&$old['created']!==$new['created'])
        || ($old['expire']>0 && ($new['expire']===0||$new['expire']>$old['expire']))
        || ($old['limit']>0 && ($new['limit']===0||$new['limit']>$old['limit']))
        || $new['used']<$old['used']
        || ($old['status']!=='active' && $new['status']==='active');
}
// The money worker supplies this evidence under the shared service lock.
// A queued or undelivered wallet warning is never grounds to delete.
function kzmAsWalletFinalState(array $state,array $snap,string $reason,int $balance,int $required,bool $delivered,int $now): array {
    $panel=kzmAsWarningSnapshot($snap);
    $same=($state['inactive_reason']??null)===$reason && !empty($state['inactive_since']) &&
        !kzmAsWarningRecharged($state['snapshot']??null,$panel);
    if(!$same){
        unset($state['inactive_notice'],$state['inactive_notice_mode'],$state['auto_wallet'],$state['warn3'],$state['warn24'],$state['warnVolume']);
        $state['inactive_since']=$now;
    }
    $state['inactive_reason']=$reason;
    $state['snapshot']=$panel;
    // The automatic warning must be actually delivered before its 5-day
    // grace starts. Keep the FIRST successful automatic final notice.
    if($delivered && (empty($state['inactive_notice'])||($state['inactive_notice_mode']??'manual')!=='wallet')){
        $state['inactive_notice']=$now;
        $state['inactive_notice_mode']='wallet';
    }
    $state['auto_wallet']=['checked_at'=>$now,'balance'=>$balance,'required'=>$required,'reason'=>$reason,
        'expire'=>$snap['expire'],'limit'=>$snap['limit']];
    return $state;
}
function kzmAsWalletDeleteEligible(array $state,array $snap,int $wallet,int $now): bool {
    $check=$state['auto_wallet']??null;
    return ($state['inactive_notice_mode']??null)==='wallet' && !empty($state['inactive_notice']) && !empty($state['inactive_since']) &&
        $now-max((int)$state['inactive_notice'],(int)$state['inactive_since'])>=5*86400 &&
        is_array($check) && ($check['reason']??null)===($state['inactive_reason']??null) &&
        (int)($check['checked_at']??0)<=$now && $now-(int)($check['checked_at']??0)<=180 &&
        (int)($check['expire']??-1)===(int)$snap['expire'] && (int)($check['limit']??-1)===(int)$snap['limit'] &&
        (int)($check['required']??0)>0 && $wallet<=(int)($check['balance']??-1) && $wallet<(int)$check['required'];
}
// Priority: renewal before quota, even if both thresholds are reached.
// Disabled/on-hold and unlimited fields never cause unintended purchases.
function kzmAsDue(array $p,int $now): ?string {
    if (($p['kind']??'')!=='found' || !in_array($p['status']??'',['active','expired','limited'],true)) return null;
    if ($p['expire']>0 && $p['expire']-$now<=86400) return 'renew';
    if ($p['status']!=='expired' && $p['limit']>0 && $p['limit']-$p['used']<=2*1073741824) return 'volume';
    return null;
}
// Shorter expiry is normally rejected. Only the locked automatic worker may
// accept a deliberate panel-side reduction after independent confirmation.
function kzmAsExpiryBehindLocal(array $snap,array $o,int $now): bool {
    return $snap['expire']>0 && (int)$o['expire_date']>$now &&
        $snap['expire']+60<(int)$o['expire_date'];
}
function kzmAsSnapshot($live,array $o,bool $allowShortened=false): ?array {
    if (!is_object($live) || isset($live->detail) || ($live->username??null)!==(string)$o['remark'] ||
        !isset($live->status,$live->used_traffic) || !property_exists($live,'expire') || !property_exists($live,'data_limit')) return null;
    $out=['kind'=>'found','status'=>$live->status];
    foreach (['expire'=>'expire','limit'=>'data_limit','used'=>'used_traffic'] as $name=>$key) {
        $v=$live->$key;
        if ($v===null && $key!=='used_traffic') $v=0;
        if (!is_int($v) && !(is_string($v)&&preg_match('/^[0-9]+$/D',$v))) return null;
        $n=filter_var($v,FILTER_VALIDATE_INT);
        if ($n===false || $n<0) return null;
        $out[$name]=$n;
    }
    $created=is_string($live->created_at??null)?strtotime($live->created_at):false;
    if ($created===false || (int)$o['date']<=0 || abs($created-(int)$o['date'])>86400) return null;
    // Do not charge a possibly stale panel against a more recent local renewal.
    if (!$allowShortened && kzmAsExpiryBehindLocal($out,$o,time())) return null;
    $out['created']=$created;
    $out['created_text']=$live->created_at;
    $out['reset']=is_string($live->data_limit_reset_strategy??null)?$live->data_limit_reset_strategy:'unknown';
    return $out;
}
// Two fresh panel reads must agree on identity and mutable billing fields.
// Usage may advance naturally between the requests.
function kzmAsSameBillingSnapshot(array $first,array $second): bool {
    foreach(['created','status','expire','limit','reset'] as $field)
        if($first[$field]!==$second[$field])return false;
    return $second['used']>=$first['used'];
}
