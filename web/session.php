<?php
if(!defined('MIDGARD_WEB_ENTRY'))exit;
const MW_SESSION_COOKIE='__Host-midgard-remember';
const MW_SESSION_TTL=90*86400;
function mwRememberCookie(string $token,int $until): void {
    setcookie(MW_SESSION_COOKIE,$token,['expires'=>$until,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
}
function mwRememberIssue(string $uid): void {
    $token=bin2hex(random_bytes(32));$now=time();
    mwExec('DELETE FROM kzm_web_sessions WHERE expires_at<=? LIMIT 200','i',$now);
    mwExec('INSERT INTO kzm_web_sessions(token_hash,userid,created_at,expires_at,last_seen) VALUES(?,?,?,?,?)','ssiii',hash('sha256',$token),$uid,$now,$now+MW_SESSION_TTL,$now);
    mwRememberCookie($token,$now+MW_SESSION_TTL);
}
function mwRememberRevoke(): void {
    $token=$_COOKIE[MW_SESSION_COOKIE]??'';
    if(is_string($token)&&preg_match('/^[a-f0-9]{64}$/D',$token))mwExec('DELETE FROM kzm_web_sessions WHERE token_hash=?','s',hash('sha256',$token));
    mwRememberCookie('',1);
}
function mwRememberUser(): ?array {
    $token=$_COOKIE[MW_SESSION_COOKIE]??'';
    if(!is_string($token)||!preg_match('/^[a-f0-9]{64}$/D',$token))return null;
    $hash=hash('sha256',$token);$now=time();
    $r=mwRows('SELECT userid,last_seen FROM kzm_web_sessions WHERE token_hash=? AND expires_at>?','si',$hash,$now);
    if(count($r)!==1)return null;
    $u=mwUser((string)$r[0]['userid']);
    if(!$u){mwRememberRevoke();return null;}
    if($now-(int)$r[0]['last_seen']>=86400){
        // Extend at most once per day; no Telegram API needed after enrollment.
        $n=mwExec('UPDATE kzm_web_sessions SET expires_at=?,last_seen=? WHERE token_hash=? AND expires_at>?','iisi',$now+MW_SESSION_TTL,$now,$hash,$now);
        if($n!==1)return null;
        mwRememberCookie($token,$now+MW_SESSION_TTL);
    }
    return $u;
}
