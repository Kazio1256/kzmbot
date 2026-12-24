<?php
// Shared only by the authenticated Telegram webhook and the web entry point.
if (!defined('KZM_WEBHOOK_ENTRY') && !defined('MIDGARD_WEB_ENTRY')) { http_response_code(404); exit; }
function mwConfig(): ?array {
    static $loaded=false,$cfg=null;
    if(!$loaded) {
        $loaded=true;
        $path='/etc/midgard-web/config.php';
        if(is_readable($path)) {
            $v=require $path;
            if(is_array($v) && ($v['host']??'')==='midgard.mristore.ir' &&
                preg_match('/^[A-Za-z0-9_]{5,32}$/D',(string)($v['bot']??''))) $cfg=$v;
        }
    }
    return $cfg;
}
function mwRows(string $sql,string $types='',...$args): array {
    global $connection;
    $s=$connection->prepare($sql);
    try {
        if($types!=='') $s->bind_param($types,...$args);
        $s->execute();
        return $s->get_result()->fetch_all(MYSQLI_ASSOC);
    } finally { $s->close(); }
}
function mwExec(string $sql,string $types='',...$args): int {
    global $connection;
    $s=$connection->prepare($sql);
    try {
        if($types!=='') $s->bind_param($types,...$args);
        $s->execute(); return $s->affected_rows;
    } finally { $s->close(); }
}
function mwCode(): string {return bin2hex(random_bytes(16));}
function mwCodeHash(string $code): string {return hash('sha256',$code);}
function mwValidCode(string $code): bool {return preg_match('/^[a-f0-9]{32}$/D',$code)===1;}
function mwUser(string $uid): ?array {
    $rows=mwRows('SELECT userid,name,wallet,phone,step,is_agent FROM users WHERE userid=? LIMIT 2','s',$uid);
    if(count($rows)!==1 || $rows[0]['step']==='banned') return null;
    return $rows[0];
}
// No account is created through a web request. Registration, phone and channel
// checks remain in the existing authenticated Telegram workflow.
function mwBotLoginDispatch(): void {
    global $text,$update,$chat_id,$chat_type,$from_id,$botState,$connection;
    if(!preg_match('/^\/(?:web(?:@[A-Za-z0-9_]+)?|start(?:@[A-Za-z0-9_]+)?\s+web_login)\s*$/D',trim((string)$text))) return;
    if(!isset($update->message) || (string)$chat_id!==(string)$from_id || $chat_type!=='private') return;
    if(!mwConfig()) {sendMessage('فروشگاه وب هنوز فعال نشده است.',null,null);exit;}
    try {
        $uid=(string)$from_id;
        if(!mwUser($uid)) {sendMessage('ابتدا /start را بزنید و ثبت‌نام را کامل کنید.',null,null);exit;}
        if(($botState['botState']??'on')!=='on') {sendMessage('فروشگاه موقتاً غیرفعال است.',null,null);exit;}
        $now=time(); $code=mwCode();
        // One active code per account. New codes replace previous ones, with a cooldown.
        $connection->begin_transaction();
        try {
            $r=mwRows('SELECT issued_at FROM kzm_web_login WHERE userid=? FOR UPDATE','s',$uid);
            if($r && $now-(int)$r[0]['issued_at']<20) {
                $connection->rollback();sendMessage('برای دریافت کد جدید کمی صبر کنید.',null,null);exit;
            }
            mwExec('INSERT INTO kzm_web_login(userid,code_hash,issued_at,expires_at) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE code_hash=VALUES(code_hash),issued_at=VALUES(issued_at),expires_at=VALUES(expires_at)','ssii',$uid,mwCodeHash($code),$now,$now+300);
            $connection->commit();
        } catch(Throwable $e) {$connection->rollback();throw $e;}
        sendMessage("🔐 کد ورود فروشگاه MIDGARD\n\n<code>".$code."</code>\n\nاین کد فقط ۵ دقیقه اعتبار دارد و یک‌بار قابل استفاده است. آن را فقط در https://midgard.mristore.ir وارد کنید؛ برای هیچ شخصی ارسال نکنید.",null,'HTML');
    }catch(Throwable $e){error_log('MIDGARD web login issuance failed');sendMessage('دریافت کد موقتاً ممکن نیست.',null,null);}
    exit;
}
function mwConsume(string $code): ?string {
    global $connection;
    if(!mwValidCode($code)) return null;
    $hash=mwCodeHash($code);$now=time();
    $connection->begin_transaction();
    try {
        $rows=mwRows('SELECT userid FROM kzm_web_login WHERE code_hash=? AND expires_at>? FOR UPDATE','si',$hash,$now);
        if(count($rows)!==1) {$connection->rollback();return null;}
        $uid=(string)$rows[0]['userid'];
        if(!mwUser($uid)) {$connection->rollback();return null;}
        if(mwExec('DELETE FROM kzm_web_login WHERE userid=? AND code_hash=?','ss',$uid,$hash)!==1) throw new RuntimeException('code consumption conflict');
        $connection->commit();return $uid;
    }catch(Throwable $e){$connection->rollback();throw $e;}
}
function mwPlanSql(): string {
    return "SELECT p.id,p.catid,p.server_id,p.title,p.days,p.volume,p.price,c.title AS category,s.title AS server FROM server_plans p JOIN server_categories c ON c.id=p.catid JOIN server_info s ON s.id=p.server_id JOIN server_config sc ON sc.id=s.id WHERE p.active=1 AND p.price>0 AND p.inbound_id=0 AND c.parent=0 AND s.active=1 AND s.state=1 AND s.ucount>0 AND sc.type='marzban'";
}
function mwPlan(int $id): ?array {
    $r=mwRows(mwPlanSql().' AND p.id=? LIMIT 2','i',$id);
    return count($r)===1?$r[0]:null;
}
function mwOrder(string $uid,int $id): ?array {
    $r=mwRows('SELECT id,remark,server_id,fileid,expire_date FROM orders_list WHERE userid=? AND id=? AND status=1 LIMIT 2','si',$uid,$id);
    return count($r)===1?$r[0]:null;
}
function mwDigitalNames(): array {return [
 'chatgpt'=>'ChatGPT','gemini'=>'Gemini','cursor'=>'Cursor','claude'=>'Claude','grok'=>'Grok','perplexity'=>'Perplexity','kiro'=>'Kiro','opencode'=>'OpenCode','muse'=>'Muse','premium'=>'Telegram Premium','stars'=>'Telegram Stars','spotify'=>'Spotify','applemusic'=>'Apple Music','youtubemusic'=>'YouTube Music','soundcloud'=>'SoundCloud','tidal'=>'TIDAL','googlevoice'=>'Google Voice'
];}
