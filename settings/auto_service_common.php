<?php
// Pure policy shared by warning scanner and payment worker. No standalone action.
if (!defined('KZM_WEBHOOK_ENTRY') && !defined('KZM_WARN_AUTO_INCLUDED') && !defined('KZM_AUTO_SERVICE_TEST')) exit;
function kzmAsIdentity(array $o,array $server): string {
    return hash('sha256',json_encode([(string)$o['id'],(string)$o['userid'],(string)$o['server_id'],
        (string)$o['remark'],(string)$o['date'],rtrim((string)$server['panel_url'],'/'),
        (string)$server['username']],JSON_THROW_ON_ERROR));
}
// Priority: renewal before quota, even if both thresholds are reached.
// Disabled/on-hold and unlimited fields never cause unintended purchases.
function kzmAsDue(array $p,int $now): ?string {
    if (($p['kind']??'')!=='found' || !in_array($p['status']??'',['active','expired','limited'],true)) return null;
    if ($p['expire']>0 && $p['expire']-$now<=86400) return 'renew';
    if ($p['status']!=='expired' && $p['limit']>0 && $p['limit']-$p['used']<=2*1073741824) return 'volume';
    return null;
}
function kzmAsSnapshot($live,array $o): ?array {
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
    if ($out['expire']>0 && (int)$o['expire_date']>time() && $out['expire']+60<(int)$o['expire_date']) return null;
    $out['created']=$created;
    return $out;
}
