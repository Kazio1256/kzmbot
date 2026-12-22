<?php
define('KZM_WEBHOOK_ENTRY',true);
include_once __DIR__.'/config.php';
// === KZM REWARDS MODULE BEGIN ===
// KZM Rewards — included by bot.php, not a standalone webhook.
if (!defined('KZM_WEBHOOK_ENTRY')) exit;

function kzmRRows($sql,$types='',...$args) {
    $s=kzmSql($sql,$types,...$args);
    try { return $s->get_result()->fetch_all(MYSQLI_ASSOC); }
    finally { $s->close(); }
}
function kzmRSettings($refresh=false) {
    static $settings=null;
    if ($settings===null || $refresh) {
        $rows=kzmRRows('SELECT * FROM kzm_reward_settings WHERE id=1');
        if (count($rows)!==1) throw new RuntimeException('KZM rewards settings missing; first-run migration required');
        $next=array_map('intval',$rows[0]);
        // The default also permits the menu to render during the one-time V2 migration.
        $next['customer_unit']=max(1,min(2147483647,(int)($next['customer_unit']??100000)));
        $next['customer_window_days']=max(1,min(365,(int)($next['customer_window_days']??30)));
        // Missing setting means fixed partner discounts; no schema migration.
        $flag=kzmRRows("SELECT value FROM setting WHERE type='KZM_REWARD_AGENT_CLUB' ORDER BY id DESC LIMIT 1");
        $next['agent_club']=(int)(($flag[0]['value']??'0')==='1');
        $settings=$next;
    }
    return $settings;
}
function kzmRAgentClubEnabled() {
    return !empty(kzmRSettings()['agent_club']);
}
function kzmRFixedAgent($u,$cfg=null) {
    return (int)($u['is_agent']??0)===1 && empty(($cfg??kzmRSettings())['agent_club']);
}
function kzmRBound($v,$max=50) { return max(0,min($max,(int)$v)); }
function kzmRMoney($v) { return number_format((int)$v).' تومان'; }
// Integer fixed-point: 100,000 units = one percentage point.
// Exact at the default ratio (5% per 100,000 toman), including fractional rates.
function kzmRScale() { return 100000; }
function kzmRPercent($units) {
    $units=max(0,(int)$units);
    $scale=kzmRScale();
    $whole=intdiv($units,$scale);
    $fraction=$units%$scale;
    return (string)$whole.($fraction ? '.'.rtrim(str_pad((string)$fraction,5,'0',STR_PAD_LEFT),'0') : '');
}
function kzmRCeilDiv($n,$d) {
    return intdiv($n,$d)+(($n%$d)!==0?1:0);
}
function kzmRCustomerUnits($spend,$cfg,$cap=50) {
    $step=kzmRBound($cfg['customer_step'])*kzmRScale();
    $unit=max(1,(int)($cfg['customer_unit']??100000));
    $limit=kzmRBound($cap)*kzmRScale();
    if (empty($cfg['customer_enabled']) || $step===0 || $limit===0 || $spend<=0) return 0;
    // Clamp before multiplication; stays within 64-bit integer bounds even for very large totals.
    $need=kzmRCeilDiv($limit*$unit,$step);
    if ($spend >= $need) return $limit;
    return min($limit,intdiv((int)$spend*$step,$unit));
}
function kzmRWindow($cfg,$agent=false) {
    return max(1,min(365,(int)($agent?$cfg['window_days']:($cfg['customer_window_days']??30))));
}
function kzmRMinAmount($cfg,$agent=false) {
    // All positive customer service purchases count. Preserve the existing partner minimum.
    return $agent ? max(0,(int)$cfg['min_amount']) : 0;
}
function kzmRNetAtUnits($gross,$units) {
    return $gross-intdiv($gross*$units,100*kzmRScale());
}
function kzmRCustomerProgress($r,$spend,$cfg) {
    if ($r['agent'] || !$cfg['customer_enabled'] || $cfg['customer_step']<=0 || $r['cap']<=0) return [];
    $capUnits=$r['cap']*kzmRScale();
    $rateUnits=$r['rate_units'];
    $filled=min(10,intdiv(10*$rateUnits,$capUnits));
    $lines=['📈 مسیر تا سقف تخفیف: '.str_repeat('🟩',$filled).str_repeat('⬜',10-$filled).' <b>'.$r['rate'].'٪ از '.$r['cap'].'٪</b>'];
    if ($rateUnits >= $capUnits) {
        $lines[]='🏆 تبریک! به سقف تخفیف باشگاه رسیده‌اید.';
        return $lines;
    }
    $step=$cfg['customer_step']*kzmRScale();
    $unit=$cfg['customer_unit'];
    $target=min($capUnits,(intdiv($rateUnits,5*kzmRScale())+1)*5*kzmRScale());
    $targetSpend=kzmRCeilDiv($target*$unit,$step);
    $capSpend=kzmRCeilDiv($capUnits*$unit,$step);
    $lines[]='🎯 تا تخفیف '.kzmRPercent($target).'٪: <b>'.kzmRMoney(max(0,$targetSpend-(int)$spend)).'</b> خرید مؤثر دیگر';
    if($target<$capUnits) $lines[]='👑 تا سقف '.$r['cap'].'٪: '.kzmRMoney(max(0,$capSpend-(int)$spend)).' خرید مؤثر دیگر';
    return $lines;
}
// The preview is informational only; payment always uses the persisted invoice.
function kzmRInvoiceEarnText($net) {
    global $userInfo,$from_id;
    $net=(int)$net;
    if($net<=0 || (int)($userInfo['is_agent']??0)===1 || kzmIsManager()) return '';
    try {
        $cfg=kzmRSettings();
        if(!$cfg['customer_enabled'] || $cfg['customer_step']<=0 || $cfg['customer_cap']<=0) return '';
        $stats=kzmRStats($from_id,$cfg,false);
        $current=kzmRCustomerUnits($stats['spend'],$cfg,$cfg['customer_cap']);
        $projected=kzmRCustomerUnits((int)$stats['spend']+$net,$cfg,$cfg['customer_cap']);
        if($current >= $cfg['customer_cap']*kzmRScale())
            return "\n\n🏆 در سقف تخفیف باشگاه هستید؛ این خرید هم در سوابق مؤثر ثبت می‌شود.";
        return "\n\n🎁 پس از تکمیل خرید، تخفیف عمومی شما می‌تواند از ".kzmRPercent($current)."٪ به ".kzmRPercent($projected)."٪ برسد (در صورت ثابت ماندن بازه خرید و تنظیمات).";
    } catch(Throwable $e) { error_log('KZM reward invoice preview: '.$e->getMessage()); return ''; }
}
function kzmRInvoiceText($gross,$net) {
    $gross=(int)$gross;$net=(int)$net;
    return "\n\n🏷 قیمت اصلی: ".kzmRMoney($gross)."\n🎁 تخفیف: ".kzmRMoney(max(0,$gross-$net))."\n💳 مبلغ نهایی: ".kzmRMoney($net).kzmRInvoiceEarnText($net);
}
function kzmREscape($v) { return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
function kzmRKind($type) {
    if ($type==='BUY_SUB') return 'buy';
    if (in_array($type,['RENEW_ACCOUNT','RENEW_SCONFIG'],true)) return 'renew';
    if (preg_match('/^INCREASE_(DAY|VOLUME)_\d+_\d+$/D',$type,$m)) return strtolower($m[1]);
    return null;
}
function kzmRStats($uid,$cfg,$agent=false) {
    $cutoff=time()-kzmRWindow($cfg,$agent)*86400;
    return kzmRRows("SELECT COUNT(*) AS n,
        COALESCE(SUM(amount),0) AS spend,
        COALESCE(SUM(kind IN ('buy','renew')),0) AS main_count,
        COALESCE(SUM(kind IN ('day','volume')),0) AS extra_count,
        MIN(UNIX_TIMESTAMP(completed_at)) AS oldest
        FROM kzm_reward_sales WHERE user_id=? AND completed_at>FROM_UNIXTIME(?)
        AND voided_at IS NULL AND amount>0 AND amount>=?",'sii',(string)$uid,$cutoff,kzmRMinAmount($cfg,$agent))[0];
}
function kzmRBase($u,$cfg,$plan=0,$server=0) {
    global $botState;
    if ((int)($u['is_agent']??0)!==1) return 0;
    $d=json_decode((string)($u['discount_percent']??''),true);
    if (!is_array($d)) $d=[];
    // In fixed mode, preserve each operator-assigned rate, including zero and
    // rates below the global default. Only unconfigured partners use the default.
    $base=kzmRFixedAgent($u,$cfg)
        ? kzmRBound($d['normal']??$cfg['agent_base'])
        : max(kzmRBound($cfg['agent_base']),kzmRBound($d['normal']??0));
    if (($botState['agencyPlanDiscount']??'')==='on' && $plan>0 && isset($d['plans'][$plan])) $base=$d['plans'][$plan];
    elseif (($botState['agencyPlanDiscount']??'')!=='on' && $server>0 && isset($d['servers'][$server])) $base=$d['servers'][$server];
    return kzmRBound($base);
}
function kzmRCalc($u,$stats,$cfg,$plan=0,$server=0,$planCap=50) {
    $agent=(int)($u['is_agent']??0)===1;
    $base=kzmRBase($u,$cfg,$plan,$server);
    // Club-only caps and earned bonuses must never alter a fixed partner rate.
    if (kzmRFixedAgent($u,$cfg)) {
        return ['agent'=>true,'base'=>$base,'bonus'=>'0','rate'=>(string)$base,'rate_units'=>$base*kzmRScale(),'tier'=>0,'next'=>null,'cap'=>$base,'spend'=>(int)$stats['spend']];
    }
    $bonus=0;$tier=0;$next=null;
    if ($agent) {
        for ($i=1;$i<=5;$i++) {
            if ((int)$stats['spend'] >= $cfg['tier'.$i]) $tier=$i;
            elseif ($next===null) $next=$cfg['tier'.$i]-(int)$stats['spend'];
        }
        if ($cfg['agent_enabled']) $bonus=$tier*$cfg['agent_step'];
        // Global cap limits bonus, not an already granted higher individual base.
        $cap=max($base,kzmRBound($cfg['agent_cap']));
        $bonusUnits=$bonus*kzmRScale();
    } else {
        $cap=kzmRBound($cfg['customer_cap']);
        $bonusUnits=kzmRCustomerUnits($stats['spend'],$cfg,$cap);
    }
    $cap=min(50,$cap,kzmRBound($planCap));
    $rateUnits=min($cap*kzmRScale(),$base*kzmRScale()+$bonusUnits);
    return ['agent'=>$agent,'base'=>$base,'bonus'=>kzmRPercent(max(0,$rateUnits-$base*kzmRScale())),
        'rate'=>kzmRPercent($rateUnits),'rate_units'=>$rateUnits,'tier'=>$tier,'next'=>$next,'cap'=>$cap,'spend'=>(int)$stats['spend']];
}
function kzmRPlanCap($plan) {
    static $caps=null;
    $plan=(int)$plan;
    if ($plan<=0) return 50;
    if ($caps===null) {
        $caps=[];
        foreach(kzmRRows('SELECT plan_id,cap FROM kzm_reward_plan_caps') as $row)
            $caps[(int)$row['plan_id']]=kzmRBound($row['cap']);
    }
    return $caps[$plan]??50;
}
function kzmRRateUnits($plan=0,$server=0) {
    global $userInfo,$from_id;
    static $cfg=null,$stats=null;
    try {
        if ($cfg===null) $cfg=kzmRSettings();
        if (kzmRFixedAgent($userInfo,$cfg)) return kzmRBase($userInfo,$cfg,(int)$plan,(int)$server)*kzmRScale();
        if ($stats===null) $stats=kzmRStats($from_id,$cfg,(int)($userInfo['is_agent']??0)===1);
        return kzmRCalc($userInfo,$stats,$cfg,(int)$plan,(int)$server,kzmRPlanCap($plan))['rate_units'];
    } catch (Throwable $e) { error_log('KZM rewards quote: '.$e->getMessage()); kzmStop('محاسبه قیمت موقتاً ممکن نیست؛ لطفاً دوباره تلاش کنید.'); }
}
function kzmRPrice($gross,$plan=0,$server=0) {
    $gross=(int)$gross;
    if ($gross<0 || $gross>2147483647) kzmStop('مبلغ سفارش خارج از محدوده مجاز است.');
    return kzmRNetAtUnits($gross,kzmRRateUnits($plan,$server));
}
// Called in the SAME transaction as completed payment. No reward for wallet credits,
// failed/review-required orders or zero-value services. Unique pay_id prevents duplicates.
function kzmRRequireSchema() {
    // All settlement tables must support transactions; fail BEFORE payment claim.
    $rows=kzmRRows("SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('kzm_reward_sales','kzm_reward_settings','kzm_reward_plan_caps','kzm_reward_audit','discounts')");
    $engines=[];foreach($rows as $r)$engines[strtolower($r['TABLE_NAME']??$r['table_name'])]=strtoupper($r['ENGINE']??$r['engine']);
    foreach(['kzm_reward_sales','kzm_reward_settings','kzm_reward_plan_caps','kzm_reward_audit','discounts'] as $name)
        if(($engines[$name]??'')!=='INNODB')throw new RuntimeException('KZM rewards schema not ready: '.$name);
    kzmRSettings();
    kzmRRows('SELECT customer_unit,customer_window_days FROM kzm_reward_settings LIMIT 0');
    kzmRRows('SELECT kzm_reward_gross FROM pays LIMIT 0');
    kzmRRows('SELECT pay_id,user_id,kind,is_agent,gross,amount,completed_at,actual_cost,voided_at FROM kzm_reward_sales LIMIT 0');
}
function kzmRRecord($id) {
    $rows=kzmRRows('SELECT id,user_id,type,price,state,kzm_reward_gross FROM pays WHERE id=?','i',(int)$id);
    if (count($rows)!==1) throw new RuntimeException('missing completed order');
    $p=$rows[0];$kind=kzmRKind((string)$p['type']);
    if (!$kind || (int)$p['price']<=0 || !in_array($p['state'],['approved','paid_with_wallet','paid'],true)) return;
    $agents=kzmRRows('SELECT MAX(is_agent=1) AS a FROM users WHERE userid=?','s',(string)$p['user_id']);
    $agent=(int)($agents[0]['a']??0);
    $gross=$p['kzm_reward_gross']===null?null:(int)$p['kzm_reward_gross'];
    if ($gross!==null && $gross<(int)$p['price']) $gross=null;
    $s=kzmSql("INSERT INTO kzm_reward_sales(pay_id,user_id,kind,is_agent,gross,amount,completed_at)
        VALUES(?,?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE pay_id=pay_id",'issiii',
        (int)$id,(string)$p['user_id'],$kind,$agent,$gross,(int)$p['price']);
    $s->close();
}
function kzmRAudit($action,$detail) {
    global $from_id;
    $s=kzmSql('INSERT INTO kzm_reward_audit(actor_id,action_name,detail) VALUES(?,?,?)','sss',(string)$from_id,$action,$detail);$s->close();
}
function kzmRAuditSafe($action,$detail) {
    try { kzmRAudit($action,$detail); } catch(Throwable $e) { error_log('KZM reward audit: '.$e->getMessage()); }
}
// Use the original invoice price and choose the better discount. Coupon update and
// usage counter happen together, while the invoice is still pending and owned.
function kzmRCoupon($rowId,$code,$expectedType) {
    global $connection,$from_id;
    $tx=false;
    try {
        $connection->begin_transaction();$tx=true;
        $rows=kzmRRows('SELECT * FROM pays WHERE id=? AND user_id=? FOR UPDATE','is',(int)$rowId,(string)$from_id);
        $p=count($rows)===1?$rows[0]:null;
        if (!$p || $p['type']!==$expectedType || $p['state']!=='pending' || !empty($p['payid'])) throw new DomainException('فاکتور قابل تغییر نیست.');
        if ($p['kzm_reward_gross']===null) throw new DomainException('فاکتور قدیمی است؛ لطفاً فاکتور جدید بسازید.');
        $gross=(int)$p['kzm_reward_gross'];
        $rows=kzmRRows("SELECT * FROM discounts WHERE hash_id=? AND (expire_date>? OR expire_date=0) AND (expire_count>0 OR expire_count=-1) FOR UPDATE",'si',(string)$code,time());
        if (count($rows)!==1) throw new DomainException('کد تخفیف معتبر نیست.');
        $d=$rows[0];
        $used=json_decode((string)$d['used_by'],true);if(!is_array($used))$used=[];
        $count=0;foreach($used as $u) if((string)$u===(string)$from_id)$count++;
        if ($count>=(int)$d['can_use'] && (int)$d['can_use']!==-1) throw new DomainException('سقف استفاده از کد تخفیف پر شده است.');
        // Respect the original service plan's cap for renewal invoices as well.
        $plan=(int)$p['plan_id'];
        if ($expectedType==='RENEW_ACCOUNT') {
            $o=kzmSvcOrder($plan,$from_id);
            $plan=kzmRenewPlanId($p,$o);
        }
        $cfg=kzmRSettings();
        $cap=min(50,kzmRPlanCap($plan),(int)($GLOBALS['userInfo']['is_agent']??0)===1?max($cfg['agent_cap'],kzmRBase($GLOBALS['userInfo'],$cfg,$plan)):$cfg['customer_cap']);
        $discount=$d['type']==='percent'?intdiv($gross*kzmRBound($d['amount'],50),100):max(0,(int)$d['amount']);
        $new=$gross-min($discount,intdiv($gross*kzmRBound($cap),100));
        if ($new>=(int)$p['price']) { $connection->rollback();return ['pay'=>$p,'message'=>'تخفیف فعلی شما بهتر یا برابر است؛ کد مصرف نشد.']; }
        $used[]=(string)$from_id;
        $s=kzmSql('UPDATE discounts SET expire_count=IF(expire_count=-1,-1,expire_count-1), used_by=? WHERE id=?','si',json_encode($used),(int)$d['id']);$s->close();
        $s=kzmSql("UPDATE pays SET price=? WHERE id=? AND state='pending' AND (payid IS NULL OR payid='')",'ii',$new,(int)$rowId);
        $ok=$s->affected_rows===1;$s->close();if(!$ok)throw new RuntimeException('coupon invoice changed');
        $connection->commit();$tx=false;
        $p['price']=$new;
        return ['pay'=>$p,'message'=>'✅ کد تخفیف اعمال شد. تخفیف نهایی: '.kzmRMoney($gross-$new)];
    } catch(DomainException $e) { if($tx)$connection->rollback();kzmStop($e->getMessage()); }
    catch(Throwable $e) { if($tx)$connection->rollback();error_log('KZM coupon: '.$e->getMessage());kzmStop('اعمال کد تخفیف ممکن نیست.'); }
}
function kzmRLevel($r,$cfg) {
    if ($r['agent']) {
        if (empty($cfg['agent_club'])) return '🤝 همکاری ثابت';
        $names=['🤝 پایه','🥉 برنزی','🥈 نقره‌ای','🥇 طلایی','💎 الماسی','👑 VIP'];
        return $names[$r['tier']];
    }
    $names=['👤 عادی','🥉 برنزی','🥈 نقره‌ای','🥇 طلایی','💎 الماسی','💠 پلاتینیوم','🔥 ویژه','⭐ VIP','🌟 VIP Plus','👑 Royal','🏆 Elite'];
    return $names[min(10,intdiv($r['rate_units'],5*kzmRScale()))];
}
// Public leaderboard: display name only; no numeric ID, username or telephone.
function kzmRDisplayName($value,$limit=40) {
    $name=html_entity_decode((string)$value,ENT_QUOTES|ENT_HTML5,'UTF-8');
    // Keep ZWNJ/emoji joiners; remove line breaks and bidi overrides that can fake a rank.
    $name=preg_replace('/[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u',' ',$name)??'';
    $name=trim(preg_replace('/\s+/u',' ',$name)??'');
    if($name==='')return 'نام ثبت نشده';
    $limit=max(1,min(100,(int)$limit));
    if(preg_match('/^(.{'.$limit.'})(.+)$/us',$name,$m))return $m[1].'…';
    return $name;
}
// Mask partner display names for all non-manager viewers, including partners.
// Unicode grapheme clusters keep Persian letters and combining marks intact.
// Never reveal a complete short name; the replacement suffix is always ****.
function kzmRMaskedPartnerName($value) {
    $name=kzmRDisplayName($value,100);
    if($name==='نام ثبت نشده')return '****';
    $n=preg_match_all('/\X/u',$name,$parts);
    if($n===false || $n<2)return '****';
    $prefix=rtrim(implode('',array_slice($parts[0],0,min(2,$n-1))));
    return $prefix.'****';
}
function kzmRPrivateManager() {
    global $from_id,$chat_id;
    return kzmIsManager() && (string)$from_id===(string)$chat_id && ($GLOBALS['chat_type']??'private')==='private';
}
function kzmRMemberButton($row,$rank,$source,$board) {
    // All member callbacks are constructed only for managers in private chat.
    if(!kzmRPrivateManager() || !preg_match('/^[1-9][0-9]{0,18}$/D',(string)$row['userid']))return null;
    $label=$rank.'. '.kzmRDisplayName($row['name']).' | '.$row['r']['rate'].'٪';
    return [$label,'kzmRDetail'.$source.($board?'1':'0').'_'.(string)$row['userid']];
}
function kzmRKeys($rows) {
    $keyboard=[];foreach($rows as $row){$buttons=[];foreach($row as $b)$buttons[]=['text'=>$b[0],'callback_data'=>$b[1]];$keyboard[]=$buttons;}
    return json_encode(['inline_keyboard'=>$keyboard],JSON_UNESCAPED_UNICODE);
}
function kzmRDisplay($message,$rows,$edit=true) {
    global $message_id,$removeKeyboard;
    $keys=kzmRKeys($rows);
    if ($edit) {
        $res=editText($message_id,$message,$keys,'HTML');
        if (!($res->ok??false) && strpos((string)($res->description??''),'message is not modified')===false) sendMessage($message,$keys,'HTML');
        alert('اطلاعات به‌روز است.');
    } else { sendMessage('✅ انجام شد.',$removeKeyboard);sendMessage($message,$keys,'HTML'); }
}
function kzmRLeaderboard($agent,$cfg) {
    global $admin;
    if ($agent && empty($cfg['agent_club'])) return [];
    // One windowed aggregate, not a query per member. Only current eligible,
    // non-banned users; duplicates in legacy users are collapsed by minimum id.
    $cutoff=time()-kzmRWindow($cfg,$agent)*86400;
    $rows=kzmRRows("SELECT u.userid,u.name,u.is_agent,u.discount_percent,a.n,a.spend,a.main_count,a.extra_count
        FROM (SELECT user_id,COUNT(*) n,SUM(amount) spend,SUM(kind IN ('buy','renew')) main_count,
        SUM(kind IN ('day','volume')) extra_count FROM kzm_reward_sales
        WHERE completed_at>FROM_UNIXTIME(?) AND voided_at IS NULL AND amount>0 AND amount>=? GROUP BY user_id) a
        JOIN users u ON u.id=(SELECT MIN(x.id) FROM users x WHERE x.userid=a.user_id)
        WHERE (u.is_agent=1)=? AND u.step<>'banned' AND u.isAdmin=0 AND u.userid<>?",'iiis',$cutoff,kzmRMinAmount($cfg,$agent),$agent?1:0,(string)$admin);
    foreach($rows as &$row)$row['r']=kzmRCalc($row,$row,$cfg);
    unset($row);
    usort($rows,static function($a,$b)use($agent){
        if(!$agent && $a['r']['rate_units']!==$b['r']['rate_units']) return $b['r']['rate_units']<=>$a['r']['rate_units'];
        return ((int)$b['spend']<=>(int)$a['spend']) ?: ((int)$b['n']<=>(int)$a['n']) ?: strcmp($a['userid'],$b['userid']);
    });
    return $rows;
}
function kzmRClub($agentBoard=null) {
    global $from_id,$userInfo;
    $cfg=kzmRSettings();
    $manager=kzmRPrivateManager();
    if (kzmRFixedAgent($userInfo,$cfg) && !$manager) kzmStop('باشگاه همکاران غیرفعال است؛ تخفیف اختصاصی شما ثابت است.');
    if ($agentBoard===true && empty($cfg['agent_club'])) kzmStop('رتبه‌بندی همکاران غیرفعال است.');
    $stats=kzmRStats($from_id,$cfg,(int)($userInfo['is_agent']??0)===1);
    $r=kzmRCalc($userInfo,$stats,$cfg);
    $window=kzmRWindow($cfg,$r['agent']);
    $board=$agentBoard===null?($r['agent'] && !empty($cfg['agent_club'])):$agentBoard;
    $ranked=kzmRLeaderboard($board,$cfg);
    $rank=null;foreach($ranked as $i=>$row)if((string)$row['userid']===(string)$from_id){$rank=$i+1;break;}
    $lines=['<b>🎁 باشگاه مشتریان | KZM REWARDS</b>','━━━━━━━━━━━━━━',
        'سطح شما: <b>'.kzmRLevel($r,$cfg).'</b>',
        '💚 تخفیف فعال خرید بعدی: <b>'.$r['rate'].'٪</b>',
        '🛒 سفارش واجد شرایط: '.number_format((int)$stats['n']),
        '💳 خرید مؤثر '.$window.' روز اخیر: <b>'.kzmRMoney($stats['spend']).'</b>'];
    if ($r['agent']) {
        $lines[]='▫️ پایه: '.$r['base'].'٪ | پاداش عملکرد: '.$r['bonus'].'٪';
        if ($cfg['agent_enabled'] && $r['next']!==null && $r['rate']<$r['cap']) $lines[]='🎯 تا سطح بعدی: '.kzmRMoney($r['next']);
    } elseif ($cfg['customer_enabled'] && $cfg['customer_step']>0) {
        $lines[]='💎 هر '.kzmRMoney($cfg['customer_unit']).' خرید موفق = '.$cfg['customer_step'].' واحد درصد تخفیف؛ به‌صورت تناسبی.';
        $lines=array_merge($lines,kzmRCustomerProgress($r,$stats['spend'],$cfg));
        $lines[]='✅ خرید، تمدید و افزایش حجم یا زمان با کیف پول یا کارت‌به‌کارت مشمول‌اند؛ شارژ کیف پول خیر.';
    } else {
        $lines[]='ℹ️ پاداش خرید در حال حاضر غیرفعال است.';
    }
    if ($stats['oldest']) {
        $expiry=(int)$stats['oldest']+$window*86400;
        $remaining=max(0,$expiry-time());
        $lines[]='⏳ نزدیک‌ترین خروج خرید از بازه: '.floor($remaining/86400).' روز و '.floor(($remaining%86400)/3600).' ساعت';
    }
    if(!$r['agent'] && $r['rate_units']>0) $lines[]='💰 صرفه‌جویی روی خرید ۱۰۰ هزار تومانی: '.kzmRMoney(100000-kzmRNetAtUnits(100000,$r['rate_units']));
    $lines[]='ℹ️ درصد عمومی؛ سقف یا تخفیف اختصاصی پلن ممکن است متفاوت باشد.';
    if ($agentBoard===null) {
        $lines[]='━━━━━━━━━━━━━━';
        $lines[]='🏅 رتبه شما در جدول '.($board?'همکاران':'مشتریان').': '.($rank===null?'—':$rank);
        $keys=[];
        if(!$r['agent']) $keys[]=[['🛒 خرید اکانت جدید','buySubscription']];
        $keys[]=[['📜 سوابق خرید مؤثر','kzmRHistory'],['🔄 بروزرسانی','kzmRClub']];
        $keys[]=[['🏆 ۲۰ مشتری برتر','kzmRBoard0']];
        if(!empty($cfg['agent_club'])) $keys[]=[['🤝 ۲۰ همکار برتر','kzmRBoard1']];
        $keys[]=[['🔙 بازگشت به منوی اصلی','mainMenu']];
        kzmRDisplay(implode("\n",$lines),$keys);return;
    }
    $lines[]='━━━━━━━━━━━━━━';
    $lines[]='<b>🏆 ۲۰ '.($board?'همکار':'مشتری').' برتر</b>';
    $lines[]='رتبه شما در این جدول: '.($rank===null?'—':$rank);
    if (!$ranked) $lines[]='هنوز خرید واجد شرایط ثبت نشده است.';
    $keys=[];
    foreach(array_slice($ranked,0,20) as $i=>$row) {
        $name=($board && !$manager)?kzmRMaskedPartnerName($row['name']):kzmRDisplayName($row['name']);
        if((string)$row['userid']===(string)$from_id)$name.=' (شما)';
        if($manager){
            $button=kzmRMemberButton($row,$i+1,'C',$board);
            if($button!==null){$keys[]=[$button];continue;}
        }
        // Public partner names are masked before HTML escaping; profile callbacks remain manager-only.
        $lines[]=($i+1).'. '.kzmREscape($name).' — '.kzmRLevel($row['r'],$cfg).' | <b>'.$row['r']['rate'].'٪</b>';
    }
    if($manager && $ranked)$lines[]='برای دیدن اطلاعات کامل هر عضو، روی نام او بزنید.';
    $lines[]='━━━━━━━━━━━━━━';
    $lines[]=$manager?'🔒 جزئیات اعضا فقط در دسترس مدیریت است.':($board?'🔒 نام همکاران برای حفظ حریم خصوصی مخفی شده است.':'🔒 فقط نام و سطح تخفیف اعضا نمایش داده می‌شود؛ اطلاعات تماس و مبالغ محرمانه‌اند.');
    $lines[]='🕒 محاسبه لحظه‌ای هنگام باز کردن / بروزرسانی.';
    $switchBoard=[['👥 ۲۰ مشتری برتر','kzmRBoard0']];
    if (!empty($cfg['agent_club'])) $switchBoard[]=['🤝 ۲۰ همکار برتر','kzmRBoard1'];
    $keys[]=$switchBoard;
    $keys[]=[['🔙 باشگاه من','kzmRClub'],['🔄 بروزرسانی','kzmRBoard'.($board?1:0)]];
    $keys[]=[['🔙 بازگشت به منوی اصلی','mainMenu']];
    kzmRDisplay(implode("\n",$lines),$keys);
}
function kzmRHistory() {
    global $from_id,$userInfo;
    $cfg=kzmRSettings();
    if (kzmRFixedAgent($userInfo,$cfg) && !kzmRPrivateManager()) kzmStop('باشگاه همکاران غیرفعال است؛ تخفیف اختصاصی شما ثابت است.');
    $window=kzmRWindow($cfg,(int)($userInfo['is_agent']??0)===1);
    $rows=kzmRRows('SELECT *,UNIX_TIMESTAMP(completed_at) AS completed_epoch FROM kzm_reward_sales WHERE user_id=? ORDER BY completed_at DESC,pay_id DESC LIMIT 10','s',(string)$from_id);
    $lines=['<b>📜 آخرین ۱۰ خرید ثبت‌شده</b>'];
    $labels=['buy'=>'خرید','renew'=>'تمدید','day'=>'افزایش زمان','volume'=>'افزایش حجم'];
    foreach($rows as $row) {
        $lines[]='━━━━━━━━━━━━━━';
        $lines[]='🧾 #'.$row['pay_id'].' | '.$labels[$row['kind']].' | '.kzmRMoney($row['amount']);
        if($row['gross']!==null)$lines[]='تخفیف: '.kzmRMoney(max(0,$row['gross']-$row['amount']));
        $active=empty($row['voided_at']) && (int)$row['completed_epoch']>time()-$window*86400
            && (int)$row['amount']>0 && (int)$row['amount']>=kzmRMinAmount($cfg,(int)($userInfo['is_agent']??0)===1);
        $lines[]=$row['completed_at'].' | '.($row['voided_at']?'⛔ لغو پاداش':($active?'🟢 داخل بازه خرید مؤثر':'⚪ خارج از شرایط فعلی'));
        if($active) $lines[]='⏳ اعتبار در محاسبه تا '.kzmREscape((new DateTimeImmutable('@'.((int)$row['completed_epoch']+$window*86400)))->setTimezone(new DateTimeZone('Asia/Tehran'))->format('Y-m-d H:i'));
    }
    if(!$rows)$lines[]='هنوز خرید موفق ثبت نشده است.';
    kzmRDisplay(implode("\n",$lines),[[['🔙 بازگشت به باشگاه','kzmRClub']]]);
}
function kzmRAdminFields() {
    return [
        'customer_enabled'=>['فعال بودن پاداش مشتری',0,1],
        'agent_enabled'=>['فعال بودن پاداش همکار',0,1],
        'customer_window_days'=>['بازه شناور مشتری (روز)',1,365],
        'window_days'=>['بازه شناور همکار (روز)',1,365],
        'customer_unit'=>['مبلغ مبنای پاداش مشتری (تومان)',1,2147483647],
        'customer_step'=>['درصد پاداش به‌ازای مبلغ مبنا',0,50],
        'customer_cap'=>['سقف مشتری (درصد)',0,50],
        'agent_base'=>['حداقل پایه عمومی همکاری (درصد)',0,50],
        'agent_step'=>['پاداش هر سطح همکاری (درصد)',0,50],
        'agent_cap'=>['سقف عمومی همکار (درصد)',0,50],
        'min_amount'=>['حداقل خرید واجد شرایط همکار (تومان)',0,2147483647],
        'tier1'=>['آستانه سطح برنزی',1,2147483647],
        'tier2'=>['آستانه سطح نقره‌ای',1,2147483647],
        'tier3'=>['آستانه سطح طلایی',1,2147483647],
        'tier4'=>['آستانه سطح الماسی',1,2147483647],
        'tier5'=>['آستانه سطح VIP',1,2147483647]
    ];
}
function kzmRAgentClubButton($c) {
    return [!empty($c['agent_club'])?'🟢 باشگاه همکاران: فعال (خاموش کردن)':'🔴 باشگاه همکاران: غیرفعال (فعال کردن)',
        !empty($c['agent_club'])?'kzmRAgentClub0':'kzmRAgentClub1'];
}
function kzmRSetAgentClub($enabled) {
    global $connection;
    if (!kzmRPrivateManager()) kzmStop('دسترسی ندارید.');
    if (!$connection->begin_transaction()) throw new RuntimeException('Cannot start partner setting update');
    try {
        // Serialize explicit on/off changes using the existing singleton row.
        if (count(kzmRRows('SELECT id FROM kzm_reward_settings WHERE id=1 FOR UPDATE'))!==1)
            throw new RuntimeException('Missing reward settings');
        $rows=kzmRRows("SELECT id,value FROM setting WHERE type='KZM_REWARD_AGENT_CLUB' ORDER BY id DESC FOR UPDATE");
        $old=(int)(($rows[0]['value']??'0')==='1');
        $value=$enabled?'1':'0';
        if ($rows) $s=kzmSql("UPDATE setting SET value=? WHERE type='KZM_REWARD_AGENT_CLUB'",'s',$value);
        else $s=kzmSql("INSERT INTO setting(type,value) VALUES('KZM_REWARD_AGENT_CLUB',?)",'s',$value);
        $s->close();
        if ($old!==(int)$enabled) kzmRAudit('agent_club',$old.' → '.(int)$enabled);
        if (!$connection->commit()) throw new RuntimeException('Cannot commit partner setting update');
    } catch (Throwable $e) { $connection->rollback(); throw $e; }
    kzmRSettings(true);
}
function kzmRAdmin($edit=true) {
    $c=kzmRSettings(true);
    kzmRDisplay("<b>⚙️ مدیریت باشگاه و همکاری</b>\n━━━━━━━━━━━━━━\n".
        'پاداش مشتری: '.($c['customer_enabled']?'فعال':'خاموش')."\n".
        'باشگاه همکاران: '.($c['agent_club']?'فعال':'غیرفعال؛ تخفیف اختصاصی ثابت')."\n".
        'بازه مشتری: '.$c['customer_window_days'].' روز | سقف مشتری: '.$c['customer_cap']."٪\n".
        ($c['agent_club']?'بازه همکار: '.$c['window_days'].' روز | حداقل پایه عمومی همکار: '.$c['agent_base'].'٪ | سقف عمومی: '.$c['agent_cap']:'پایه پیش‌فرض همکار بدون درصد اختصاصی: '.$c['agent_base'])."٪\n".
        'فرمول مشتری: هر '.kzmRMoney($c['customer_unit']).' = '.$c['customer_step']."٪ (تناسبی)\n".
        'حداقل خرید مشتری: ندارد | همکار: '.kzmRMoney($c['min_amount']),[
        [kzmRAgentClubButton($c)],
        array_merge([['📊 گزارش مالی','kzmRFinance30']],$c['agent_club']?[['🏆 رتبه‌بندی همکاران','kzmRAdminRank1']]:[]),
        [['👥 رتبه‌بندی مشتریان','kzmRAdminRank0'],['🔎 جستجوی کاربر','kzmRFind']],
        [['🤝 همکاران فعلی','agentsList'],['➕ افزودن همکار','kzmRAddAgent']],
        [['🎁 تنظیمات پاداش','kzmRSettings'],['📈 آستانه‌های همکاری','kzmRTiers']],
        [['🛡 سقف اختصاصی پلن','kzmRCap'],['📜 تاریخچه مدیریت','kzmRAudit']],
        [['💵 ثبت هزینه واقعی سفارش','kzmRCost'],['↩️ اصلاح فروش مستردشده','kzmRRefund']],
        [['🔙 بازگشت به مدیریت ربات','managePanel']]
    ],$edit);
}
function kzmRConfigMenu($tiers=false,$edit=true) {
    $c=kzmRSettings(true);$rows=[];
    if (!$tiers) $rows[]=[kzmRAgentClubButton($c)];
    foreach(kzmRAdminFields() as $key=>$f) {
        if ((strpos($key,'tier')===0)!==$tiers) continue;
        $rows[]=[[$f[0].' : '.number_format($c[$key]),'kzmRSet_'.$key]];
    }
    $rows[]=[['🔙 بازگشت','kzmRAdmin']];
    kzmRDisplay("<b>".($tiers?'📈 آستانه‌های عملکرد همکار':'🎁 تنظیمات باشگاه')."</b>\nبرای تغییر، مقدار مورد نظر را انتخاب کنید.\nحداکثر تخفیف مطلق: ۵۰٪.\nبا خاموش بودن باشگاه همکاران، درصد اختصاصی ثابت می‌ماند و رتبه و پاداش همکاری اعمال نمی‌شود. سقف‌های باشگاه در این حالت روی تخفیف اختصاصی همکار اثر ندارند.",$rows,$edit);
}
function kzmRFinance($days) {
    $period=$days===0?'تمام دوره ثبت‌شده':$days.' روز گذشته';
    $cutoff=$days===0?0:time()-$days*86400;
    $rows=kzmRRows("SELECT kind,COUNT(*) n,SUM(amount) net,
        SUM(CASE WHEN gross IS NOT NULL THEN gross ELSE 0 END) gross_known,
        SUM(CASE WHEN gross IS NOT NULL THEN gross-amount ELSE 0 END) discount_known,
        SUM(gross IS NULL) unknown_count,
        SUM(actual_cost IS NOT NULL) cost_count,
        SUM(CASE WHEN actual_cost IS NOT NULL THEN actual_cost ELSE 0 END) cost_known,
        SUM(CASE WHEN actual_cost IS NOT NULL THEN amount ELSE 0 END) net_cost_known
        FROM kzm_reward_sales WHERE voided_at IS NULL AND completed_at>FROM_UNIXTIME(?) GROUP BY kind",'i',$cutoff);
    $net=0;$gross=0;$discount=0;$unknown=0;$n=0;$costCount=0;$cost=0;$costNet=0;
    $labels=['buy'=>'خرید سرویس','renew'=>'تمدید','day'=>'افزایش زمان','volume'=>'افزایش حجم'];
    $detail=[];
    foreach($rows as $row){
        $n+=(int)$row['n'];$net+=(int)$row['net'];$gross+=(int)$row['gross_known'];$discount+=(int)$row['discount_known'];$unknown+=(int)$row['unknown_count'];
        $costCount+=(int)$row['cost_count'];$cost+=(int)$row['cost_known'];$costNet+=(int)$row['net_cost_known'];
        $detail[]=$labels[$row['kind']].': '.$row['n'].' سفارش | '.kzmRMoney($row['net']);
    }
    $groups=kzmRRows("SELECT is_agent,COUNT(*) n,SUM(amount) net FROM kzm_reward_sales WHERE voided_at IS NULL AND completed_at>FROM_UNIXTIME(?) GROUP BY is_agent",'i',$cutoff);
    $lines=['<b>📊 گزارش مالی باشگاه | KZM</b>',$period,'━━━━━━━━━━━━━━',
        '🧾 فروش موفق: '.number_format($n).' سفارش',
        '💰 فروش ناخالص (قیمت اصلی ثبت‌شده): <b>'.kzmRMoney($gross).'</b>',
        '🎁 تخفیف اعطاشده (مبلغ قطعی): <b>'.kzmRMoney($discount).'</b>',
        '💵 درآمد فروش پس از تخفیف: <b>'.kzmRMoney($net).'</b>',
        '📌 درآمد فروش، بدون احتساب هزینه‌های عملیاتی است.'];
    if($costCount) {
        $lines[]='هزینه مستقیم ثبت‌شده: '.kzmRMoney($cost);
        $lines[]='سود پس از هزینه مستقیم ('.$costCount.' از '.$n.' سفارش): <b>'.kzmRMoney($costNet-$cost).'</b>';
    }
    if($costCount<$n) $lines[]='⚠️ هزینه مستقیم '.($n-$costCount).' سفارش ثبت نشده؛ سود کل قابل محاسبه نیست.';
    if($unknown)$lines[]='فاکتور قدیمی بدون قیمت اصلی: '.$unknown.' سفارش؛ فقط درآمدشان در جمع لحاظ شده است.';
    $lines[]='━━━━━━━━━━━━━━';
    foreach($groups as $g)$lines[]=((int)$g['is_agent']===1?'🤝 همکاران':'👥 مشتریان').': '.kzmRMoney($g['net']).' | '.$g['n'].' سفارش';
    foreach($detail as $d)$lines[]=$d;
    $lines[]='شارژ کیف پول، خرید رایگان، سفارش ناموفق و فروش مستردِ ثبت‌شده در این گزارش نیست.';
    kzmRDisplay(implode("\n",$lines),[
        [['امروز (۲۴ ساعت)','kzmRFinance1'],['۷ روز','kzmRFinance7']],
        [['۳۰ روز','kzmRFinance30'],['همه سوابق','kzmRFinance0']],
        [['🔙 بازگشت','kzmRAdmin']]
    ]);
}
function kzmRAdminRank($agent) {
    if(!kzmRPrivateManager())kzmStop('دسترسی ندارید.');
    $cfg=kzmRSettings();
    if ($agent && empty($cfg['agent_club'])) kzmStop('رتبه‌بندی همکاران غیرفعال است.');
    $rows=kzmRLeaderboard($agent,$cfg);
    $lines=['<b>🏆 '.kzmRWindow($cfg,$agent).' روز اخیر | '.($agent?'۲۰ همکار برتر':'۲۰ مشتری برتر').'</b>'];
    $keys=[];
    foreach(array_slice($rows,0,20) as $i=>$row){
        $name=kzmREscape(kzmRDisplayName($row['name']));
        $lines[]=($i+1).'. '.$name.' — '.kzmRLevel($row['r'],$cfg);
        $lines[]='   '.kzmRMoney($row['spend']).' | '.$row['n'].' سفارش | '.$row['r']['rate'].'٪';
        $button=kzmRMemberButton($row,$i+1,'A',$agent);
        if($button!==null)$keys[]=[$button];
    }
    if(!$rows)$lines[]='خرید واجد شرایط ثبت نشده است.';
    else $lines[]='برای مشاهده پرونده کامل، روی نام عضو بزنید.';
    $keys[]=array_merge($cfg['agent_club']?[['همکاران','kzmRAdminRank1']]:[],[['مشتریان','kzmRAdminRank0']]);
    $keys[]=[['🔙 بازگشت','kzmRAdmin']];
    kzmRDisplay(implode("\n",$lines),$keys);
}
function kzmRFindUser($uid,$edit=true,$back='kzmRAdmin') {
    // Authorize in the callee as well as dispatch; never trust callback_data.
    if(!kzmRPrivateManager())kzmStop('دسترسی ندارید.');
    if(!preg_match('/^[1-9][0-9]{0,18}$/D',(string)$uid))throw new DomainException('شناسه کاربر معتبر نیست.');
    $users=kzmRRows('SELECT userid,name,username,phone,wallet,date,is_agent,discount_percent,agent_date,isAdmin,step FROM users WHERE userid=?','s',(string)$uid);
    if(count($users)!==1)throw new DomainException('کاربر یکتا یافت نشد؛ اطلاعات مالی قابل نمایش نیست.');
    $u=$users[0];$cfg=kzmRSettings();$st=kzmRStats($uid,$cfg,(int)$u['is_agent']===1);$r=kzmRCalc($u,$st,$cfg);
    $services=kzmRRows('SELECT COUNT(*) AS total,COALESCE(SUM(status=1 AND expire_date>?),0) AS valid_count FROM orders_list WHERE userid=?','is',time(),(string)$uid)[0];
    $sales=kzmRRows("SELECT COUNT(*) AS total,COALESCE(SUM(amount),0) AS paid,
        COALESCE(SUM(CASE WHEN gross IS NOT NULL AND gross>=amount THEN gross-amount ELSE 0 END),0) AS savings,
        COALESCE(SUM(gross IS NULL),0) AS unknown
        FROM kzm_reward_sales WHERE user_id=? AND voided_at IS NULL",'s',(string)$uid)[0];
    $recent=kzmRRows("SELECT pay_id,kind,amount,completed_at FROM kzm_reward_sales
        WHERE user_id=? AND voided_at IS NULL ORDER BY completed_at DESC,pay_id DESC LIMIT 5",'s',(string)$uid);
    $username=trim((string)($u['username']??''));
    if(preg_match('/^[A-Za-z0-9_]{5,32}$/D',$username))$username='@'.$username;
    if($username==='' || $username==='ندارد')$username='ثبت نشده';
    $phone=trim((string)($u['phone']??''));
    if($phone==='')$phone='ثبت نشده';
    $role=(int)($u['isAdmin']??0)===1?'مدیر':($r['agent']?'همکار':'مشتری عادی');
    if((string)$uid===(string)($GLOBALS['admin']??''))$role='مالک';
    $lines=['<b>👤 پرونده عضو باشگاه | KZM</b>','━━━━━━━━━━━━━━',
        'نام: <b>'.kzmREscape(kzmRDisplayName($u['name'],80)).'</b>',
        '🆔 آیدی عددی: <code>'.kzmREscape($uid).'</code>',
        '🔗 نام کاربری: '.kzmREscape($username),
        '📱 شماره تماس: <code>'.kzmREscape($phone).'</code>',
        '👥 نوع حساب: '.$role,
        'وضعیت: '.(($u['step']??'')==='banned'?'مسدود':'عادی'),
        '📅 عضویت: '.kzmProfileDate($u['date']??null,'Y/m/d'),
        '👛 موجودی کیف پول: <b>'.kzmRMoney($u['wallet']).'</b>',
        '━━━━━━━━━━━━━━','<b>🎁 وضعیت پاداش</b>',
        'سطح: '.kzmRLevel($r,$cfg),
        'پایه: '.$r['base'].'٪ | پاداش: '.$r['bonus'].'٪ | نهایی: <b>'.$r['rate'].'٪</b>',
        'خرید '.kzmRWindow($cfg,$r['agent']).' روز اخیر: '.kzmRMoney($st['spend']).' | '.$st['n'].' سفارش',
        '📦 سرویس‌های ثبت‌شده: '.$services['total'].' | دارای اعتبار زمانی: '.$services['valid_count'],
        '━━━━━━━━━━━━━━','<b>📊 فروش‌های قطعی ثبت‌شده در باشگاه</b>',
        'تعداد: '.$sales['total'].' | مبلغ پرداختی: '.kzmRMoney($sales['paid']),
        'تخفیف ثبت‌شده: '.kzmRMoney($sales['savings'])];
    if($sales['unknown'])$lines[]='قیمت اصلی '.$sales['unknown'].' سفارش قدیمی نامعلوم است.';
    if($recent){
        $labels=['buy'=>'خرید','renew'=>'تمدید','day'=>'افزایش زمان','volume'=>'افزایش حجم'];
        $lines[]='━━━━━━━━━━━━━━';$lines[]='<b>🧾 ۵ خرید موفق اخیر</b>';
        foreach($recent as $sale)$lines[]='#'.$sale['pay_id'].' | '.($labels[$sale['kind']]??'سفارش').' | '.kzmRMoney($sale['amount']).' | '.kzmREscape($sale['completed_at']);
    }
    $keys=[];
    if($r['agent'])$keys[]=[['⚙️ تخفیف اختصاصی همکار','agentPercentDetails'.$uid]];
    $keys[]=[['🔙 بازگشت',$back]];
    kzmRDisplay(implode("\n",$lines),$keys,$edit);
}
function kzmRCouponMenu($p,$notice) {
    global $botState,$botUrl,$buttonValues;
    $hash=$p['hash_id'];$price=kzmRMoney($p['price']);
    $custom=$p['type']==='BUY_SUB' && ((int)$p['volume']>0 || (int)$p['day']>0);
    $card=$p['type']==='RENEW_ACCOUNT'?'payRenewWithCartToCart':($custom?'payCustomWithCartToCart':'payWithCartToCart');
    $wallet=$p['type']==='RENEW_ACCOUNT'?'payRenewWithWallet':($custom?'payCustomWithWallet':'payWithWallet');
    $keys=[];
    if(($botState['cartToCartState']??'')==='on')$keys[]=[['text'=>$buttonValues['cart_to_cart'],'callback_data'=>$card.$hash]];
    if(($botState['walletState']??'')==='on')$keys[]=[['text'=>$buttonValues['pay_with_wallet'],'callback_data'=>$wallet.$hash]];
    foreach(['nowPaymentOther'=>['nowpayment','now_payment_gateway'],'zarinpal'=>['zarinpal','zarinpal_gateway'],'nextpay'=>['nextpay','nextpay_gateway']] as $state=>$v) {
        if(($botState[$state]??'')==='on')$keys[]=[['text'=>$buttonValues[$v[1]],'url'=>$botUrl.'pay/?'.$v[0].'&hash_id='.$hash]];
    }
    foreach(['weSwapState'=>['weswap_gateway','payWithWeSwap'],'tronWallet'=>['tron_gateway','payWithTronWallet']] as $state=>$v) {
        if(($botState[$state]??'')==='on')$keys[]=[['text'=>$buttonValues[$v[0]],'callback_data'=>$v[1].$hash]];
    }
    $keys[]=[['text'=>'🔙 بازگشت به منوی اصلی','callback_data'=>'mainMenu']];
    if($p['type']==='RENEW_ACCOUNT'){
        $o=kzmSvcOrder($p['plan_id'],$p['user_id']);
        $selected=kzmRenewSnapshotOrStop($p,$o);
        $notice.="\nسرویس: ".$o['remark']."\nپلن: ".$selected['title']." | ".$selected['volume']." گیگ / ".$selected['days']." روز";
    }
    sendMessage(kzmREscape($notice)."\n\n💰 مبلغ قابل پرداخت: <b>".$price.'</b>'.kzmRInvoiceEarnText($p['price']),json_encode(['inline_keyboard'=>$keys],JSON_UNESCAPED_UNICODE),'HTML');
}
function kzmRDispatch() {
    global $text,$from_id,$chat_id,$chat_type,$userInfo,$buttonValues,$cancelKey,$removeKeyboard,$connection;
    $data=(string)($GLOBALS['data']??'');$step=(string)($userInfo['step']??'');
    $callback=isset($GLOBALS['update']->callback_query);
    $couponAsk=preg_match('/^haveDiscount(?:Custom|SelectPlan|Renew)_(?:\d+_)*(\d+)$/D',$data,$couponMatch);
    $couponInput=!$callback && preg_match('/^(?:kzmRCoupon|discountCustomPlanDay|discountSelectPlan\d+_\d+_|discountRenew\d+_)(\d+)$/D',$step,$couponStep);
    $newAction=strpos($data,'kzmR')===0;
    $newInput=!$callback && strpos($step,'kzmR')===0 && !$couponInput;
    if(!$couponAsk&&!$couponInput&&!$newAction&&!$newInput)return;
    if ((string)$chat_id!==(string)$from_id || ($chat_type??'private')!=='private') kzmStop('لطفاً در گفتگوی خصوصی ربات اقدام کنید.');
    if ($text===($buttonValues['cancel']??'') || (!$callback && preg_match('/^\/start\b/',$text))) {setUser();$userInfo['step']='none';return;}
    try {
        if($couponAsk || $couponInput) {
            if(kzmRFixedAgent($userInfo)) {
                if ($couponInput) {setUser();$userInfo['step']='none';}
                throw new DomainException('تخفیف اختصاصی همکار ثابت است؛ کد تخفیف اضافه اعمال نمی‌شود.');
            }
            if(($GLOBALS['botState']['sellState']??'')!=='on' && !kzmIsManager()) throw new DomainException('فروش موقتاً غیرفعال است.');
            $id=(int)($couponAsk?$couponMatch[1]:$couponStep[1]);
            $rows=kzmRRows("SELECT * FROM pays WHERE id=? AND user_id=? AND state='pending' AND (payid IS NULL OR payid='')",'is',$id,(string)$from_id);
            if(count($rows)!==1 || !in_array($rows[0]['type'],['BUY_SUB','RENEW_ACCOUNT'],true)) throw new DomainException('فاکتور قابل تغییر نیست.');
            if($couponAsk){setUser('kzmRCoupon'.$id);alert('کد تخفیف را وارد کنید.');sendMessage('کد تخفیف را ارسال کنید. فقط تخفیف بهتر اعمال می‌شود.',$cancelKey);exit;}
            $result=kzmRCoupon($id,$text,$rows[0]['type']);setUser();sendMessage('فاکتور به‌روز شد.',$removeKeyboard);kzmRCouponMenu($result['pay'],$result['message']);exit;
        }
        if($newAction){setUser();$userInfo['step']='none';}
        if($data==='kzmRClub'){kzmRClub();exit;}
        if(preg_match('/^kzmRBoard([01])$/D',$data,$m)){kzmRClub($m[1]==='1');exit;}
        if($data==='kzmRHistory'){kzmRHistory();exit;}
        if(!kzmIsManager())kzmStop('دسترسی ندارید.');
        if(preg_match('/^kzmRDetail([CA])([01])_([1-9][0-9]{0,18})$/D',$data,$detailMatch)){
            if(!kzmRPrivateManager())kzmStop('دسترسی ندارید.');
            if ($detailMatch[2]==='1' && !kzmRAgentClubEnabled()) kzmStop('رتبه‌بندی همکاران غیرفعال است.');
            $back=($detailMatch[1]==='C'?'kzmRBoard':'kzmRAdminRank').$detailMatch[2];
            kzmRFindUser($detailMatch[3],true,$back);exit;
        }
        if($newInput) $text=trim(strtr((string)$text,['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']));
        if($data==='kzmRAdmin'){kzmRAdmin();exit;}
        if(preg_match('/^kzmRAgentClub([01])$/D',$data,$m)){kzmRSetAgentClub($m[1]==='1');kzmRAdmin();exit;}
        if($data==='kzmRSettings'||$data==='kzmRTiers'){kzmRConfigMenu($data==='kzmRTiers');exit;}
        if(preg_match('/^kzmRFinance(0|1|7|30)$/D',$data,$m)){kzmRFinance((int)$m[1]);exit;}
        if(preg_match('/^kzmRAdminRank([01])$/D',$data,$m)){kzmRAdminRank($m[1]==='1');exit;}
        if($data==='kzmRAudit'){
            $rows=kzmRRows('SELECT actor_id,action_name,detail,created_at FROM kzm_reward_audit ORDER BY id DESC LIMIT 10');
            $out=['<b>📜 آخرین تغییرات باشگاه</b>'];
            foreach($rows as $r)$out[]=kzmREscape($r['created_at'].' | '.$r['actor_id'].' | '.$r['action_name'].' | '.$r['detail']);
            kzmRDisplay(implode("\n",$out),[[['🔙 بازگشت','kzmRAdmin']]]);exit;
        }
        $fields=kzmRAdminFields();
        if(preg_match('/^kzmRSet_([a-z0-9_]+)$/D',$data,$m)&&isset($fields[$m[1]])){
            $f=$fields[$m[1]];setUser($data);sendMessage($f[0].': عدد بین '.$f[1].' تا '.$f[2].' را ارسال کنید.',$cancelKey);exit;
        }
        if($newInput && preg_match('/^kzmRSet_([a-z0-9_]+)$/D',$step,$m)&&isset($fields[$m[1]])){
            $key=$m[1];$f=$fields[$key];
            $v=filter_var($text,FILTER_VALIDATE_INT);
            if($v===false||$v<$f[1]||$v>$f[2])throw new DomainException('عدد خارج از محدوده است.');
            $connection->begin_transaction();try{
                $c=kzmRRows('SELECT * FROM kzm_reward_settings WHERE id=1 FOR UPDATE')[0];
                $old=$c[$key];$c[$key]=$v;
                for($i=2;$i<=5;$i++)if($c['tier'.$i]<=$c['tier'.($i-1)])throw new DomainException('آستانه‌ها باید صعودی باشند.');
                $s=kzmSql('UPDATE kzm_reward_settings SET '.$key.'=? WHERE id=1','i',$v);$s->close();
                kzmRAudit('setting',$key.': '.$old.' → '.$v);$connection->commit();
            }catch(Throwable $e){$connection->rollback();throw $e;}
            setUser();kzmRConfigMenu(strpos($key,'tier')===0,false);exit;
        }
        $prompts=['kzmRFind'=>'آیدی عددی کاربر را ارسال کنید.',
            'kzmRAddAgent'=>'آیدی عددی کاربر را ارسال کنید. همکار تازه از پایه پیش‌فرض شروع می‌کند.',
            'kzmRCap'=>'شناسه پلن و سقف درصد را با فاصله ارسال کنید. نمونه: 12 35 (برای حذف محدودیت اختصاصی: 12 50)',
            'kzmRCost'=>'شناسه عددی سفارش و هزینه مستقیم واقعی (تومان) را با فاصله ارسال کنید. نمونه: 123 80000. این مقدار فقط در گزارش سود اثر دارد.',
            'kzmRRefund'=>'فقط پس از استرداد واقعی وجه کامل، شناسه عددی سفارش و CONFIRM را ارسال کنید. نمونه: 123 CONFIRM. این اقدام فقط آمار/پاداش را اصلاح می‌کند و پول جابه‌جا نمی‌کند.'];
        if(isset($prompts[$data])){setUser($data);sendMessage($prompts[$data],$cancelKey);exit;}
        if($newInput && in_array($step,['kzmRFind','kzmRAddAgent'],true)){
            if(!preg_match('/^[1-9][0-9]{0,18}$/D',$text))throw new DomainException('آیدی عددی معتبر وارد کنید.');
            $uid=$text;
            if($step==='kzmRAddAgent'){
                $connection->begin_transaction();try{
                    $u=kzmRRows('SELECT is_agent FROM users WHERE userid=? FOR UPDATE','s',$uid);
                    if(count($u)!==1)throw new DomainException('کاربر یکتا یافت نشد.');
                    if((int)$u[0]['is_agent']===1)throw new DomainException('این کاربر همین حالا همکار است.');
                    // No per-user override: follows global default until explicitly edited.
                    $s=kzmSql("UPDATE users SET is_agent=1, discount_percent='{}', agent_date=? WHERE userid=?",'is',time(),$uid);$s->close();
                    kzmRAudit('add_agent',$uid);$connection->commit();
                }catch(Throwable $e){$connection->rollback();throw $e;}
            }
            setUser();kzmRFindUser($uid,false);exit;
        }
        if($newInput && $step==='kzmRCap'){
            if(!preg_match('/^([1-9][0-9]{0,9})\s+([0-9]{1,2})$/D',$text,$m)||(int)$m[2]>50)throw new DomainException('فرمت یا سقف نامعتبر است.');
            $pid=(int)$m[1];$cap=(int)$m[2];
            if(count(kzmRRows('SELECT id FROM server_plans WHERE id=?','i',$pid))!==1)throw new DomainException('پلن یافت نشد.');
            $connection->begin_transaction();try{
                $s=kzmSql('INSERT INTO kzm_reward_plan_caps(plan_id,cap) VALUES(?,?) ON DUPLICATE KEY UPDATE cap=VALUES(cap)','ii',$pid,$cap);$s->close();
                kzmRAudit('plan_cap',$pid.' → '.$cap);$connection->commit();
            }catch(Throwable $e){$connection->rollback();throw $e;}
            setUser();kzmRAdmin(false);exit;
        }
        if($newInput && $step==='kzmRCost'){
            if(!preg_match('/^([1-9][0-9]{0,9})\s+([0-9]{1,10})$/D',$text,$m)||(int)$m[2]>2147483647)throw new DomainException('شناسه و هزینه معتبر وارد کنید.');
            $id=(int)$m[1];$cost=(int)$m[2];
            $connection->begin_transaction();try {
                $rows=kzmRRows('SELECT actual_cost FROM kzm_reward_sales WHERE pay_id=? AND voided_at IS NULL FOR UPDATE','i',$id);
                if(count($rows)!==1)throw new DomainException('فروش فعال یافت نشد.');
                $s=kzmSql('UPDATE kzm_reward_sales SET actual_cost=? WHERE pay_id=?','ii',$cost,$id);$s->close();
                kzmRAudit('actual_cost',$id.': '.($rows[0]['actual_cost']??'NULL').' → '.$cost);$connection->commit();
            }catch(Throwable $e){$connection->rollback();throw $e;}
            setUser();kzmRAdmin(false);exit;
        }
        if($newInput && $step==='kzmRRefund'){
            if(!preg_match('/^([1-9][0-9]{0,9}) CONFIRM$/D',$text,$m))throw new DomainException('شناسه و CONFIRM لازم است.');
            $id=(int)$m[1];
            $connection->begin_transaction();try {
                $s=kzmSql('UPDATE kzm_reward_sales SET voided_at=NOW(),voided_by=? WHERE pay_id=? AND voided_at IS NULL','si',(string)$from_id,$id);
                $changed=$s->affected_rows;$s->close();
                if($changed!==1)throw new DomainException('فروش فعال یافت نشد یا قبلاً اصلاح شده است.');
                kzmRAudit('void_refunded_sale',(string)$id);$connection->commit();
            }catch(Throwable $e){$connection->rollback();throw $e;}
            setUser();kzmRAdmin(false);exit;
        }
        kzmStop('گزینه معتبر نیست؛ دوباره منو را باز کنید.');
    }catch(DomainException $e){kzmStop($e->getMessage());}
    catch(Throwable $e){error_log('KZM rewards dispatch: '.$e->getMessage());kzmStop('دریافت اطلاعات باشگاه ممکن نیست؛ دوباره تلاش کنید.');}
}
// First-run additive schema migration, triggered by a private manager request.
// The completion marker is written only after all tables, column and verified
// historical sales have been checked. Normal requests use the existing settings read.
function kzmRMigrationMarker() {
    return count(kzmRRows("SELECT id FROM setting WHERE type='KZM_REWARD_SCHEMA_V2' AND value='1' LIMIT 1"))===1;
}
function kzmRDDL($sql) {
    global $connection;
    $result=$connection->query($sql);
    if($result!==true) throw new RuntimeException('KZM schema DDL failed: '.$connection->error);
}
function kzmRAutoMigrate() {
    global $connection,$kzmRewardSchemaReady,$from_id,$chat_id;
    if(!empty($kzmRewardSchemaReady) && defined('KZM_REWARD_CONFIG_V2')) return;
    // An older config.php reads V1, so never mistake that flag for V2.
    if(!defined('KZM_REWARD_CONFIG_V2')) {
        try { if(kzmRMigrationMarker()) return; }
        catch(Throwable $e) { error_log('KZM marker: '.$e->getMessage()); }
    }
    // Never let an unprivileged user initiate database DDL. Owner/admin opens /start once.
    if(!kzmIsManager() || (string)$from_id!==(string)$chat_id || ($GLOBALS['chat_type']??'private')!=='private')
        kzmStop('باشگاه مشتریان در حال آماده‌سازی است؛ لطفاً کمی بعد دوباره تلاش کنید.');
    if(isset($GLOBALS['update']->callback_query) || !preg_match('/^\/start(?:@[A-Za-z0-9_]+)?(?:\s|$)/D',(string)($GLOBALS['text']??'')))
        kzmStop('برای فعال‌سازی اولیه باشگاه، یک بار /start را در گفتگوی خصوصی ارسال کنید.');
    $lock=null;$locked=false;$tx=false;$failure=null;$initialized=false;$oldTimeout=null;
    try {
        $db=kzmRRows('SELECT DATABASE() AS dbname')[0]['dbname']??null;
        if(!$db)throw new RuntimeException('No selected database');
        $lock='kzm_rewards_'.substr(hash('sha256',$db),0,44);
        $lr=kzmRRows('SELECT GET_LOCK(?,0) AS acquired','s',$lock);
        if((int)($lr[0]['acquired']??0)!==1)throw new DomainException('راه‌اندازی در حال انجام است؛ چند لحظه بعد /start بزنید.');
        $locked=true;
        if(kzmRMigrationMarker()){ $kzmRewardSchemaReady=true;return; }
        $wasV1=count(kzmRRows("SELECT id FROM setting WHERE type='KZM_REWARD_SCHEMA_V1' AND value='1' LIMIT 1"))===1;
        $engines=[];
        foreach(kzmRRows("SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN
            ('setting','users','pays','discounts','kzm_payment_log','kzm_wallet_events','kzm_reward_settings','kzm_reward_sales','kzm_reward_plan_caps','kzm_reward_audit')") as $row){
            $engines[strtolower((string)($row['TABLE_NAME']??$row['table_name']))]=strtoupper((string)($row['ENGINE']??$row['engine']));
        }
        foreach(['setting','users','pays','discounts','kzm_payment_log','kzm_wallet_events'] as $name){
            if(($engines[$name]??'')!=='INNODB')throw new RuntimeException('Required existing InnoDB table missing or invalid: '.$name);
        }
        $oldTimeout=(int)(kzmRRows('SELECT @@SESSION.lock_wait_timeout AS secs')[0]['secs']??0);
        // Bound time spent waiting on metadata locks; never wait indefinitely behind a sale.
        kzmRDDL('SET SESSION lock_wait_timeout=5');
        $create = [
            'kzm_reward_settings'=> <<<'SQL'
CREATE TABLE IF NOT EXISTS kzm_reward_settings (
  id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
  customer_enabled TINYINT UNSIGNED NOT NULL DEFAULT 1,
  agent_enabled TINYINT UNSIGNED NOT NULL DEFAULT 1,
  window_days SMALLINT UNSIGNED NOT NULL DEFAULT 30,
  customer_window_days SMALLINT UNSIGNED NOT NULL DEFAULT 30,
  customer_step TINYINT UNSIGNED NOT NULL DEFAULT 5,
  customer_unit BIGINT UNSIGNED NOT NULL DEFAULT 100000,
  extra_step TINYINT UNSIGNED NOT NULL DEFAULT 2,
  customer_cap TINYINT UNSIGNED NOT NULL DEFAULT 40,
  agent_base TINYINT UNSIGNED NOT NULL DEFAULT 25,
  agent_step TINYINT UNSIGNED NOT NULL DEFAULT 5,
  agent_cap TINYINT UNSIGNED NOT NULL DEFAULT 50,
  min_amount BIGINT UNSIGNED NOT NULL DEFAULT 0,
  tier1 BIGINT UNSIGNED NOT NULL DEFAULT 1000000,
  tier2 BIGINT UNSIGNED NOT NULL DEFAULT 3000000,
  tier3 BIGINT UNSIGNED NOT NULL DEFAULT 5000000,
  tier4 BIGINT UNSIGNED NOT NULL DEFAULT 10000000,
  tier5 BIGINT UNSIGNED NOT NULL DEFAULT 20000000
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_persian_ci
SQL,
            'kzm_reward_sales'=> <<<'SQL'
CREATE TABLE IF NOT EXISTS kzm_reward_sales (
  pay_id INT NOT NULL PRIMARY KEY,
  user_id VARCHAR(40) NOT NULL,
  kind VARCHAR(16) NOT NULL,
  is_agent TINYINT UNSIGNED NOT NULL DEFAULT 0,
  gross BIGINT UNSIGNED NULL,
  amount BIGINT UNSIGNED NOT NULL,
  actual_cost BIGINT UNSIGNED NULL,
  completed_at DATETIME NOT NULL,
  voided_at DATETIME NULL,
  voided_by VARCHAR(40) NULL,
  KEY kzm_reward_user_time (user_id,completed_at),
  KEY kzm_reward_time (completed_at,user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_persian_ci
SQL,
            'kzm_reward_plan_caps'=> <<<'SQL'
CREATE TABLE IF NOT EXISTS kzm_reward_plan_caps (
  plan_id INT NOT NULL PRIMARY KEY,
  cap TINYINT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_persian_ci
SQL,
            'kzm_reward_audit'=> <<<'SQL'
CREATE TABLE IF NOT EXISTS kzm_reward_audit (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  actor_id VARCHAR(40) NOT NULL,
  action_name VARCHAR(40) NOT NULL,
  detail VARCHAR(1000) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_persian_ci
SQL

        ];

        foreach($create as $name=>$ddl){
            if(isset($engines[$name]) && $engines[$name]!=='INNODB')throw new RuntimeException('Unexpected engine: '.$name);
            if(!isset($engines[$name]))kzmRDDL($ddl);
        }
        $cols=kzmRRows("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='pays' AND COLUMN_NAME='kzm_reward_gross'");
        if(!$cols)kzmRDDL('ALTER TABLE pays ADD COLUMN kzm_reward_gross BIGINT UNSIGNED NULL DEFAULT NULL');
        $cols=kzmRRows("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='kzm_reward_settings' AND COLUMN_NAME='customer_unit'");
        if(!$cols)kzmRDDL('ALTER TABLE kzm_reward_settings ADD COLUMN customer_unit BIGINT UNSIGNED NOT NULL DEFAULT 100000');
        $cols=kzmRRows("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='kzm_reward_settings' AND COLUMN_NAME='customer_window_days'");
        if(!$cols)kzmRDDL('ALTER TABLE kzm_reward_settings ADD COLUMN customer_window_days SMALLINT UNSIGNED NOT NULL DEFAULT 30');
        // One-time V2 default update is atomic with the marker. No historical entries or
        // fixed partner percentages/tier settings or partner window are overwritten.
        // DDL itself is intentionally additive and retry-safe.
        if(!$connection->begin_transaction())throw new RuntimeException('Cannot start migration transaction');$tx=true;
        $s=kzmSql('INSERT INTO kzm_reward_settings(id) VALUES(1) ON DUPLICATE KEY UPDATE id=id');$s->close();
        $s=kzmSql('UPDATE kzm_reward_settings SET customer_unit=100000,customer_step=5,customer_cap=40,customer_window_days=30 WHERE id=1');$s->close();
        kzmRSettings(true);
        kzmRRequireSchema();
        if(!$wasV1) {
        $s=kzmSql(<<<'SQL'
INSERT INTO kzm_reward_sales(pay_id,user_id,kind,is_agent,gross,amount,completed_at)
SELECT p.id,CAST(p.user_id AS CHAR),
  CASE WHEN p.type='BUY_SUB' THEN 'buy'
       WHEN p.type IN ('RENEW_ACCOUNT','RENEW_SCONFIG') THEN 'renew'
       WHEN p.type LIKE 'INCREASE_DAY_%' THEN 'day' ELSE 'volume' END,
  IF(COALESCE((SELECT MAX(u.is_agent=1) FROM users u WHERE u.userid=CAST(p.user_id AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_persian_ci),0)=1,1,0),
  CASE WHEN p.kzm_reward_gross>=p.price THEN p.kzm_reward_gross ELSE NULL END,p.price,l.updated_at
FROM pays p JOIN kzm_payment_log l ON l.pay_id=p.id
WHERE l.stage IN ('completed','manual_done')
 AND p.state IN ('approved','paid_with_wallet','paid')
 AND p.price>0 AND l.amount=p.price AND CAST(l.user_id AS UNSIGNED)=p.user_id
 AND (p.type IN ('BUY_SUB','RENEW_ACCOUNT','RENEW_SCONFIG')
      OR p.type REGEXP '^INCREASE_(DAY|VOLUME)_[0-9]+_[0-9]+$')
ON DUPLICATE KEY UPDATE kind=kzm_reward_sales.kind
SQL
        );$s->close();
        $s=kzmSql("INSERT INTO setting(type,value) VALUES('KZM_REWARD_SCHEMA_V1','1')");$s->close();
        }
        $s=kzmSql("INSERT INTO setting(type,value) VALUES('KZM_REWARD_SCHEMA_V2','1')");$s->close();
        if(!$connection->commit())throw new RuntimeException('Cannot commit migration transaction');$tx=false;
        kzmRSettings(true);
        $kzmRewardSchemaReady=true;$initialized=true;
    } catch(Throwable $e) {
        if($tx){try{$connection->rollback();}catch(Throwable $ignored){}}
        error_log('KZM Rewards first-run migration: '.$e->getMessage());
        $failure=$e instanceof DomainException?$e->getMessage():'راه‌اندازی خودکار باشگاه انجام نشد. دسترسی CREATE/ALTER دیتابیس و لاگ PHP را بررسی کنید؛ سپس /start بزنید.';
    } finally {
        if($oldTimeout!==null && $oldTimeout>0){try{kzmRDDL('SET SESSION lock_wait_timeout='.(int)$oldTimeout);}catch(Throwable $ignored){}}
        if($locked){try{kzmRRows('SELECT RELEASE_LOCK(?) AS released','s',$lock);}catch(Throwable $ignored){}}
    }
    if($failure!==null)kzmStop($failure);
    if($initialized){try{sendMessage('✅ باشگاه مشتریان مبلغ‌محور فعال شد: هر ۱۰۰ هزار تومان خرید = ۵٪ تخفیف، تا سقف ۴۰٪ در ۳۰ روز. سوابق قبلی محفوظ است.',null,null);}catch(Throwable $ignored){}}
}

// === KZM REWARDS MODULE END ===
if (!defined('KZM_AUTO_CRON')) { check(); kzmRAutoMigrate(); }
if (preg_match('/^kzmWarn(?:Renew|Volume|Day|Details)[1-9][0-9]{0,18}$/D',(string)$data)) $text='';

function receiptSupportId() {
    global $botState,$admin;
    return !empty($botState['receiptSupportId']) ? (int)$botState['receiptSupportId'] : (int)$admin;
}
function receiptOperator() {
    global $from_id,$admin,$userInfo,$chat_id;
    if((string)$chat_id!==(string)$from_id) return false;
    return kzmIsManager() || (string)$from_id === (string)receiptSupportId();
}
// KZM payment guard. Requires the additive payment migration and InnoDB users/pays.
function kzmSql($sql, $types = '', ...$args) {
    global $connection;
    $s = $connection->prepare($sql);
    if (!$s) throw new RuntimeException('database prepare failed');
    if ($types !== '' && !$s->bind_param($types, ...$args)) throw new RuntimeException('database bind failed');
    if (!$s->execute()) { $s->close(); throw new RuntimeException('database execute failed'); }
    return $s;
}
// === KZM REFERRAL MODULE ===
// Existing invitation links (?start=<userid>), existing users.refered_by and
// existing INVITE_BANNER_AMOUNT setting remain authoritative.

function kzmReferralAmount($value): ?int {
    if (!is_scalar($value)) return null;
    $value=trim((string)$value);
    // Permit old values saved as an integer decimal, e.g. 3000.00.
    if (!preg_match('/^[0-9]+(?:\.0+)?$/D',$value)) return null;
    if ((float)$value>2147483647) return null;
    return (int)$value;
}

// Serialize first registration, including the generic setUser fallback.
// A customer's original referrer is never replaced by a later link.
function kzmReferralRegisterStart(?string $inviter=null): void {
    global $connection,$dbName,$from_id,$first_name,$username,$uinfo,$userInfo,$mainValues;
    $uid=(string)$from_id;
    if (!preg_match('/^[1-9][0-9]{0,18}$/D',$uid)) throw new RuntimeException('Invalid new user ID');
    $lock='kzm_join_'.substr(hash('sha256',(string)$dbName.'|'.$uid),0,48);
    $locked=false; $joinedInviter=null;
    try {
        $locked=(int)(kzmRRows('SELECT GET_LOCK(?,3) AS ok','s',$lock)[0]['ok']??0)===1;
        if (!$locked) throw new RuntimeException('Registration is busy');
        $rows=kzmRRows('SELECT userid FROM users WHERE userid=?','s',$uid);
        if (!$rows) {
            $valid=null;
            if ($inviter!==null && $inviter!==$uid && preg_match('/^[1-9][0-9]{0,18}$/D',$inviter)) {
                $ref=kzmRRows('SELECT userid FROM users WHERE userid=?','s',$inviter);
                if (count($ref)===1) $valid=$inviter;
            }
            $s=kzmSql("INSERT INTO users(userid,name,username,refcode,wallet,date,refered_by)
                VALUES(?,?,?,0,0,?,?)",'sssis',$uid,(string)($first_name??' '),(string)($username??' '),time(),$valid);
            $changed=$s->affected_rows;$s->close();
            if ($changed!==1) throw new RuntimeException('Registration insert failed');
            $joinedInviter=$valid;
        }
        // Refresh request-level user details for channel join and phone verification.
        $s=kzmSql('SELECT * FROM users WHERE userid=?','s',$uid);
        $uinfo=$s->get_result();$userInfo=$uinfo->fetch_assoc();$s->close();
    } finally {
        if ($locked) {
            try { kzmRRows('SELECT RELEASE_LOCK(?) AS released','s',$lock); } catch(Throwable $ignored){}
        }
    }
    if ($joinedInviter!==null) {
        try {
            sendMessage($mainValues['invited_user_joined_message']??'🎉 یک زیرمجموعه جدید از طریق لینک دعوت شما وارد ربات شد.',null,null,$joinedInviter);
        } catch(Throwable $e) { error_log('KZM referral join notice failed: '.$e->getMessage()); }
    }
}

function kzmReferralEnsureSchema(): void {
    global $connection;
    static $ready=false;
    if ($ready) return;
    $meta=kzmRRows("SELECT ENGINE AS e FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='kzm_referral_rewards'");
    if (!$meta) {
        // Additive and retry-safe. Executed BEFORE starting a payment transaction.
        $connection->query("CREATE TABLE IF NOT EXISTS kzm_referral_rewards (
            pay_id INT NOT NULL PRIMARY KEY,
            buyer_id VARCHAR(40) NOT NULL,
            inviter_id VARCHAR(40) NOT NULL,
            payment_type VARCHAR(100) NOT NULL,
            purchase_amount BIGINT NOT NULL,
            reward_amount BIGINT NOT NULL,
            stage VARCHAR(24) NOT NULL DEFAULT 'pending',
            wallet_after BIGINT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            credited_at DATETIME NULL,
            inviter_notified TINYINT NOT NULL DEFAULT 0,
            owner_notified TINYINT NOT NULL DEFAULT 0,
            next_attempt BIGINT NOT NULL DEFAULT 0,
            attempts INT NOT NULL DEFAULT 0,
            KEY kzm_referral_inviter (inviter_id,credited_at),
            KEY kzm_referral_notice (stage,next_attempt)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $meta=kzmRRows("SELECT ENGINE AS e FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='kzm_referral_rewards'");
    }
    if (strtoupper((string)($meta[0]['e']??''))!=='INNODB')
        throw new RuntimeException('Referral reward ledger is not transactional');
    $ready=true;
}

// Referral eligibility is intentionally separate from customer-club sale kinds.
function kzmReferralEligibleType(string $type): bool {
    return in_array($type,['BUY_SUB','RENEW_ACCOUNT','RENEW_SCONFIG'],true);
}

// Called inside the existing payment-claim transaction. Snapshot the configured
// reward and the actual purchaser's referrer. Never credit on receipt submission.
function kzmReferralReserve(array $p,array $buyer): void {
    if (!kzmReferralEligibleType((string)$p['type']) || (int)$p['price']<=0) return;
    $uid=(string)$p['user_id'];
    $inviter=(string)($buyer['refered_by']??'');
    if ($inviter===$uid || !preg_match('/^[1-9][0-9]{0,18}$/D',$inviter)) return;
    $id=(int)$p['id'];
    if (kzmRRows('SELECT pay_id FROM kzm_referral_rewards WHERE pay_id=?','i',$id)) return;
    $ref=kzmRRows('SELECT userid FROM users WHERE userid=?','s',$inviter);
    if (count($ref)!==1) {
        error_log('KZM referral #'.$id.': referring user missing or ambiguous');
        return;
    }
    $setting=kzmRRows("SELECT value FROM setting WHERE type='INVITE_BANNER_AMOUNT' ORDER BY id DESC LIMIT 1");
    $reward=kzmReferralAmount($setting[0]['value']??'0');
    if ($reward===null) {
        error_log('KZM referral #'.$id.': invalid configured reward amount');
        return;
    }
    if ($reward===0) return;
    $s=kzmSql("INSERT INTO kzm_referral_rewards(pay_id,buyer_id,inviter_id,payment_type,purchase_amount,reward_amount)
        VALUES(?,?,?,?,?,?)",'isssii',$id,$uid,$inviter,(string)$p['type'],(int)$p['price'],$reward);
    $s->close();
}

// Called in the SAME transaction as successful payment finalization.
// A pay_id can reserve/credit at most one reward, including on reconciliation.
function kzmReferralSettle(int $id): bool {
    $rows=kzmRRows('SELECT * FROM kzm_referral_rewards WHERE pay_id=? FOR UPDATE','i',$id);
    if (!$rows || $rows[0]['stage']!=='pending') return false;
    $r=$rows[0];
    $p=kzmRRows('SELECT user_id,type,price,state FROM pays WHERE id=?','i',$id)[0]??null;
    if (!$p || !in_array($p['state'],['approved','paid_with_wallet','paid'],true) ||
        !kzmRKind((string)$p['type']) || (int)$p['price']<=0 ||
        (string)$p['user_id']!==(string)$r['buyer_id'] ||
        (string)$p['type']!==(string)$r['payment_type'] ||
        (int)$p['price']!==(int)$r['purchase_amount'])
        throw new RuntimeException('Referral payment snapshot mismatch');
    // Previously reserved add-on rewards must not be credited after this change.
    // Skip only the referral; allow the successful customer payment to finalize.
    if (!kzmReferralEligibleType((string)$p['type'])) {
        $s=kzmSql("UPDATE kzm_referral_rewards SET stage='skipped' WHERE pay_id=? AND stage='pending'",'i',$id);$s->close();
        return false;
    }
    $inviter=(string)$r['inviter_id'];$reward=(int)$r['reward_amount'];
    if ($inviter===(string)$r['buyer_id'] || $reward<=0) throw new RuntimeException('Invalid referral ledger entry');
    $ref=kzmRRows('SELECT wallet FROM users WHERE userid=? FOR UPDATE','s',$inviter);
    if (count($ref)!==1) {
        // Preserve the actual sale if the referrer was deleted or became ambiguous.
        $s=kzmSql("UPDATE kzm_referral_rewards SET stage='skipped' WHERE pay_id=? AND stage='pending'",'i',$id);$s->close();
        error_log('KZM referral #'.$id.': cannot credit missing/ambiguous recipient');
        return false;
    }
    $after=(int)$ref[0]['wallet']+$reward;
    if ($after>2147483647) throw new RuntimeException('Referral wallet balance exceeds supported integer range');
    $s=kzmSql('UPDATE users SET wallet=wallet+? WHERE userid=?','is',$reward,$inviter);
    $changed=$s->affected_rows;$s->close();
    if ($changed!==1) throw new RuntimeException('Referral wallet credit failed');
    $s=kzmSql("UPDATE kzm_referral_rewards SET stage='credited',wallet_after=?,credited_at=NOW(),next_attempt=0
        WHERE pay_id=? AND stage='pending'",'ii',$after,$id);
    $changed=$s->affected_rows;$s->close();
    if ($changed!==1) throw new RuntimeException('Referral ledger finalization failed');
    return true;
}

function kzmReferralKindLabel(string $type): string {
    $kind=kzmRKind($type);
    return ['buy'=>'خرید سرویس جدید','renew'=>'تمدید سرویس','volume'=>'افزایش حجم','day'=>'افزایش مدت'][$kind]??'خرید';
}
function kzmReferralNoticeUser(string $uid): string {
    $r=kzmRRows('SELECT name,username FROM users WHERE userid=?','s',$uid);
    $u=count($r)===1?$r[0]:[];
    $name=trim((string)($u['name']??''));$username=trim((string)($u['username']??''));
    $handle=preg_match('/^@?[A-Za-z0-9_]{5,32}$/D',$username)?' | @'.ltrim($username,'@'):'';
    return '<a href="tg://user?id='.kzmREscape($uid).'">'.kzmREscape($name!==''?$name:$uid).'</a>'.kzmREscape($handle).' | <code>'.kzmREscape($uid).'</code>';
}

// Telegram notifications are deliberately outside the money transaction.
// Persist the two delivery flags independently; retry failures on the existing cron.
function kzmReferralNotify(int $id,float $deadline): void {
    global $dbName,$admin;
    $lock='kzm_refnotice_'.substr(hash('sha256',(string)$dbName.'|'.$id),0,48);
    $locked=false;
    try {
        if (microtime(true)>=$deadline) return;
        $locked=(int)(kzmRRows('SELECT GET_LOCK(?,0) AS ok','s',$lock)[0]['ok']??0)===1;
        if (!$locked) return;
        $r=kzmRRows("SELECT * FROM kzm_referral_rewards WHERE pay_id=? AND stage='credited'",'i',$id)[0]??null;
        if (!$r || ((int)$r['inviter_notified']===1 && (int)$r['owner_notified']===1)) return;
        $reward=number_format((int)$r['reward_amount']).' تومان';
        $after=number_format((int)$r['wallet_after']).' تومان';
        $kind=kzmReferralKindLabel((string)$r['payment_type']);
        if (!(int)$r['inviter_notified'] && microtime(true)<$deadline) {
            $msg="🎉 <b>تبریک! یکی از زیرمجموعه‌های شما خرید کرد.</b>\n\n"
                ."💰 مبلغ <b>".$reward."</b> بابت پورسانت به کیف پول شما واریز شد.\n"
                ."👛 موجودی پس از واریز: <b>".$after."</b>\n"
                ."🛍 نوع خرید: ".$kind;
            $result=sendMessage($msg,null,'HTML',(string)$r['inviter_id']);
            if (!empty($result->ok)) {
                $s=kzmSql('UPDATE kzm_referral_rewards SET inviter_notified=1 WHERE pay_id=?','i',$id);$s->close();
            }
        }
        if (!(int)$r['owner_notified'] && microtime(true)<$deadline) {
            $buyer=kzmReferralNoticeUser((string)$r['buyer_id']);
            $inviter=kzmReferralNoticeUser((string)$r['inviter_id']);
            $pay=kzmRRows('SELECT hash_id FROM pays WHERE id=?','i',$id)[0]??[];
            $hash=kzmREscape($pay['hash_id']??$id);
            $msg="🤝 <b>گزارش واریز پورسانت رفرال | KZM</b>\n\n"
                ."🟢 وضعیت: واریز موفق\n"
                ."💰 مبلغ پورسانت: <b>".$reward."</b>\n"
                ."👤 دریافت‌کننده: ".$inviter."\n"
                ."🛒 خریدار (زیرمجموعه): ".$buyer."\n"
                ."📦 نوع خرید: ".$kind."\n"
                ."💳 مبلغ خرید: ".number_format((int)$r['purchase_amount'])." تومان\n"
                ."👛 موجودی معرف پس از واریز: ".$after."\n"
                ."🔖 شناسه پرداخت: <code>".$hash."</code>";
            $result=sendMessage($msg,null,'HTML',(string)$admin);
            if (!empty($result->ok)) {
                $s=kzmSql('UPDATE kzm_referral_rewards SET owner_notified=1 WHERE pay_id=?','i',$id);$s->close();
            }
        }
        $attempts=(int)$r['attempts']+1;
        $s=kzmSql('UPDATE kzm_referral_rewards SET attempts=?,next_attempt=CASE WHEN inviter_notified=1 AND owner_notified=1 THEN 9223372036854775807 ELSE ? END WHERE pay_id=?','iii',$attempts,time()+min(3600,60*$attempts),$id);$s->close();
    } catch(Throwable $e) {
        error_log('KZM referral notification #'.$id.': '.$e->getMessage());
    } finally {
        if ($locked) {
            try { kzmRRows('SELECT RELEASE_LOCK(?) AS released','s',$lock); } catch(Throwable $ignored){}
        }
    }
}
function kzmReferralDrain(float $deadline): void {
    try {
        $meta=kzmRRows("SELECT 1 AS present FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='kzm_referral_rewards'");
        if (!$meta) return;
        $rows=kzmRRows("SELECT pay_id FROM kzm_referral_rewards WHERE stage='credited' AND (inviter_notified=0 OR owner_notified=0)
            AND next_attempt<=? ORDER BY next_attempt,pay_id LIMIT 10",'i',time());
        foreach ($rows as $r) {
            if (microtime(true)>=$deadline) break;
            kzmReferralNotify((int)$r['pay_id'],$deadline);
        }
    } catch(Throwable $e) { error_log('KZM referral queue: '.$e->getMessage()); }
}
// === END KZM REFERRAL MODULE ===

function kzmPaymentRow($hash, $lock = false) {
    $s = kzmSql('SELECT * FROM pays WHERE hash_id=?'.($lock?' FOR UPDATE':''), 's', (string)$hash);
    $r = $s->get_result();
    $p = $r->num_rows === 1 ? $r->fetch_assoc() : null; $s->close();
    return $p;
}
function kzmStop($message) {
    if (!empty($GLOBALS['kzmAutoContext'])) throw new RuntimeException((string)$message);
    global $callbackId;
    if (!empty($callbackId)) alert($message,true); else sendMessage($message,null,null);
    exit;
}
function kzmRequirePaymentSchema() {
    global $connection;
    static $ready=false;
    if($ready) return;
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $r=$connection->query("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('users','pays','kzm_payment_log','kzm_wallet_events')");
    // MySQL exposes metadata column names in uppercase on some servers.
    // Read numeric positions so the check does not depend on field-name casing.
    $engines=[];
    while($row=$r->fetch_row()) {
        $engines[strtolower((string)$row[0])]=strtoupper((string)$row[1]);
    }
    $r->free();
    $missing=[];
    foreach(['users','pays','kzm_payment_log','kzm_wallet_events'] as $table){
        if(($engines[$table]??'')!=='INNODB') $missing[]=$table.'='.($engines[$table]??'MISSING');
    }
    if($missing) throw new RuntimeException('Payment schema check failed: '.implode(', ',$missing));
    $ready=true;
}
function kzmWalletEvent($target,$amount,$kind) {
    global $connection,$from_id,$update,$admin;
    $amount=filter_var($amount,FILTER_VALIDATE_INT);
    $eventId=$update->update_id??null;
    $target=(string)$target; $actor=(string)$from_id;
    if($amount===false || $amount<=0 || $amount>2147483647 || !is_numeric($eventId) || !preg_match('/^[1-9][0-9]{0,18}$/D',$target)) kzmStop('مبلغ یا کاربر معتبر نیست.');
    if($kind!=='transfer' && !kzmIsManager()) kzmStop('دسترسی ندارید.');
    if($kind==='transfer' && $actor===$target) kzmStop('انتقال به خودتان مجاز نیست.');
    $tx=false;
    try {
        kzmRequirePaymentSchema();
        $connection->begin_transaction();$tx=true;
        $eventId=(string)$eventId;
        $s=kzmSql('INSERT IGNORE INTO kzm_wallet_events(update_id,actor_id,user_id,amount,kind) VALUES (?,?,?,?,?)','sssis',$eventId,$actor,$target,$amount,$kind);
        $changed=$s->affected_rows;$s->close();
        if($changed!==1){$connection->rollback();kzmStop('این درخواست قبلاً ثبت شده است.');}
        // Lock wallets in stable order.
        $ids=$kind==='transfer'?[$actor,$target]:[$target];sort($ids,SORT_STRING);
        foreach($ids as $id){
            $s=kzmSql('SELECT wallet FROM users WHERE userid=? FOR UPDATE','s',$id);
            $r=$s->get_result();$row=$r->num_rows===1?$r->fetch_assoc():null;$s->close();
            if(!$row){$connection->rollback();kzmStop('کاربر معتبر نیست.');}
        }
        if($kind!=='credit'){
            $source=$kind==='transfer'?$actor:$target;
            $s=kzmSql('UPDATE users SET wallet=wallet-? WHERE userid=? AND wallet>=?','isi',$amount,$source,$amount);
            $changed=$s->affected_rows;$s->close();
            if($changed!==1){$connection->rollback();kzmStop('موجودی کافی نیست.');}
        }
        if($kind!=='debit'){
            $s=kzmSql('UPDATE users SET wallet=wallet+? WHERE userid=?','is',$amount,$target);
            $changed=$s->affected_rows;$s->close();
            if($changed!==1) throw new RuntimeException('wallet credit failed');
        }
        $connection->commit();$tx=false;
    } catch(Throwable $e){
        if($tx) {try{$connection->rollback();}catch(Throwable $ignored){}}
        error_log('KZM wallet event: '.$e->getMessage());kzmStop('تغییر موجودی انجام نشد؛ با مدیریت تماس بگیرید.');
    }
}
function kzmPaymentClaim($hash, $method, $typePattern) {
    global $connection,$from_id,$admin,$botState;
    $tx = false;
    try {
        kzmRequirePaymentSchema();
        kzmRRequireSchema();
        kzmReferralEnsureSchema();
        $connection->begin_transaction(); $tx = true;
        $p = kzmPaymentRow($hash, true);
        $expected = $method === 'card' ? 'have_sent' : 'pending';
        if (!$p || !preg_match($typePattern,(string)$p['type'])) {
            $connection->rollback(); kzmStop('سفارش معتبر نیست.');
        }
        if ($method === 'card' ? !receiptOperator() : (string)$p['user_id'] !== (string)$from_id) {
            $connection->rollback(); kzmStop('دسترسی ندارید.');
        }
        if ($method==='card' && !kzmIsManager() && !empty($p['chat_id']) && ((string)$p['chat_id']!==(string)$from_id || (string)($p['message_id']??'')!==(string)($GLOBALS['message_id']??''))) {
            $connection->rollback(); kzmStop('این رسید متعلق به این پیام نیست.');
        }
        if ($p['state'] !== $expected) {
            $connection->rollback();
            kzmStop(in_array($p['state'],['processing','review_required'],true) ? 'این سفارش در حال بررسی است؛ دوباره پرداخت نکنید.' : 'این سفارش قبلاً پردازش شده یا قابل پرداخت نیست.');
        }
        if ($method === 'wallet' && (($botState['walletState'] ?? '') !== 'on' || !empty($p['payid']))) {
            $connection->rollback(); kzmStop('این سفارش با کیف پول قابل پرداخت نیست.');
        }
        if ($method === 'gateway' && empty($p['payid'])) { $connection->rollback(); kzmStop('شناسه پرداخت نامعتبر است.'); }
        $amount = filter_var($p['price'], FILTER_VALIDATE_INT);
        if ($amount === false || $amount < 0 || ($p['type'] === 'INCREASE_WALLET' && $amount === 0)) {
            $connection->rollback(); kzmStop('مبلغ سفارش معتبر نیست.');
        }
        $uid = (string)$p['user_id'];
        $s = kzmSql('SELECT wallet,is_agent,refered_by FROM users WHERE userid=? FOR UPDATE','s',$uid);
        $r = $s->get_result(); $u = $r->num_rows === 1 ? $r->fetch_assoc() : null; $s->close();
        if (!$u) { $connection->rollback(); kzmStop('حساب کاربر معتبر نیست.'); }
        $automatic = !empty($GLOBALS['kzmAutoContext']);
        if ($automatic && ($method !== 'card' || !kzmAutoEligible($p, $u))) {
            $connection->rollback(); $tx=false;
            throw new RuntimeException('Auto receipt is no longer eligible');
        }
        if ($method === 'wallet') {
            if ((int)$u['wallet'] < $amount) { $connection->rollback(); kzmStop('موجودی کیف پول کافی نیست.'); }
            if ($amount > 0) {
                $s = kzmSql('UPDATE users SET wallet=wallet-? WHERE userid=? AND wallet>=?','isi',$amount,$uid,$amount);
                $changed=$s->affected_rows; $s->close();
                if ($changed !== 1) throw new RuntimeException('wallet reservation failed');
            }
        }
        $id=(int)$p['id']; $actor=$automatic?'0':(string)$from_id; $before=(int)$u['wallet'];
        kzmReferralReserve($p,$u);
        if ($automatic) kzmAutoCreateEvent($p);
        $s=kzmSql("INSERT INTO kzm_payment_log (pay_id,hash_id,user_id,actor_id,method,amount,wallet_before,stage,previous_state) VALUES (?,?,?,?,?,?,?,'reserved',?) ON DUPLICATE KEY UPDATE actor_id=VALUES(actor_id),method=VALUES(method),amount=VALUES(amount),wallet_before=VALUES(wallet_before),stage='reserved',previous_state=VALUES(previous_state),detail=NULL,updated_at=CURRENT_TIMESTAMP",'issssiis',$id,(string)$hash,$uid,$actor,$method,$amount,$before,$expected);
        $s->close();
        $s=kzmSql("UPDATE pays SET state='processing' WHERE id=? AND state=?",'is',$id,$expected);
        $changed=$s->affected_rows; $s->close();
        if ($changed !== 1) throw new RuntimeException('payment claim failed');
        $connection->commit(); $tx=false;
        $GLOBALS['kzmActivePayment']=['id'=>$id,'hash'=>(string)$hash,'uid'=>$uid,'actor'=>$actor,'method'=>$method,'amount'=>$amount,'before'=>$before,'previous'=>$expected,'remote'=>false,'automatic'=>$automatic];
        register_shutdown_function('kzmPaymentShutdown');
        // Enable strict SQL errors for all subsequent legacy local writes in this payment.
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        return $p;
    } catch (Throwable $e) {
        if ($tx) { try {$connection->rollback();} catch (Throwable $ignored) {} }
        error_log('KZM claim: '.$e->getMessage());
        kzmStop('ثبت پرداخت ممکن نیست؛ لطفاً با مدیریت تماس بگیرید.');
    }
}
function kzmPanelCall($server,$remark,$call) {
    $p =& $GLOBALS['kzmActivePayment'];
    if (!$p) throw new RuntimeException('missing payment claim');
    // Serialize mutations to one panel service, including different invoice hashes.
    $lock='kzm_'.substr(hash('sha256',(string)($GLOBALS['dbName']??'').'|'.$server.'|'.$remark),0,56);
    if(empty($GLOBALS['kzmHeldLocks'][$lock])){
        $s=kzmSql('SELECT GET_LOCK(?,0) AS acquired','s',$lock);
        $ok=(int)($s->get_result()->fetch_assoc()['acquired']??0);$s->close();
        if($ok!==1) kzmStop('عملیات دیگری روی این سرویس در حال اجراست. کمی صبر کنید.');
        $GLOBALS['kzmHeldLocks'][$lock]=true;
    }
    // Persist the target BEFORE calling a remote API. An uncertain result is never retried automatically.
    $detail='server='.(int)$server.'; remark='.(string)$remark;
    $s=kzmSql("UPDATE kzm_payment_log SET stage='remote_started',detail=CONCAT_WS(CHAR(10),detail,?) WHERE pay_id=?",'si',$detail,$p['id']); $s->close();
    $p['remote']=true;
    $response=$call();
    if (!is_object($response) || empty($response->success)) {
        kzmStop('نتیجه عملیات سرور قطعی نیست؛ سفارش برای بررسی مدیریت ثبت شد. دوباره پرداخت نکنید.');
    }
    return $response;
}
function kzmReleasePanelLocks() {
    foreach(array_keys($GLOBALS['kzmHeldLocks']??[]) as $lock){
        try{$s=kzmSql('SELECT RELEASE_LOCK(?)','s',$lock);$s->close();}catch(Throwable $ignored){}
    }
    unset($GLOBALS['kzmHeldLocks']);
}
function kzmPaymentFinish() {
    global $connection;
    $p=$GLOBALS['kzmActivePayment'] ?? null;
    if (!$p) return null;
    $connection->begin_transaction();
    try {
        $final = $p['method']==='wallet' ? 'paid_with_wallet' : 'approved';
        $s=kzmSql("UPDATE pays SET state=? WHERE id=? AND state='processing'",'si',$final,$p['id']);
        $changed=$s->affected_rows; $s->close();
        if ($changed!==1) throw new RuntimeException('payment finalization failed');
        $s=kzmSql("UPDATE kzm_payment_log SET stage='completed' WHERE pay_id=?",'i',$p['id']); $s->close();
        kzmRRecord($p['id']);
        $referralCredited=kzmReferralSettle((int)$p['id']);
        if (!empty($p['automatic'])) kzmAutoOutcome($p['id'],'approved');
        $connection->commit();
        unset($GLOBALS['kzmActivePayment']);kzmReleasePanelLocks();
    } catch(Throwable $e) { $connection->rollback(); throw $e; }
    if ($referralCredited) kzmReferralNotify((int)$p['id'],microtime(true)+12);
    return $p;
}
function kzmCreditPayment() {
    global $connection;
    $p=$GLOBALS['kzmActivePayment'];
    $connection->begin_transaction();
    try {
        $s=kzmSql('UPDATE users SET wallet=wallet+? WHERE userid=?','is',$p['amount'],$p['uid']);
        $changed=$s->affected_rows; $s->close();
        if($changed!==1) throw new RuntimeException('credit failed');
        $s=kzmSql("UPDATE pays SET state='approved' WHERE id=? AND state='processing'",'i',$p['id']);
        $changed=$s->affected_rows; $s->close();
        if($changed!==1) throw new RuntimeException('credit finalize failed');
        $s=kzmSql("UPDATE kzm_payment_log SET stage='completed' WHERE pay_id=?",'i',$p['id']); $s->close();
        if (!empty($p['automatic'])) kzmAutoOutcome($p['id'],'approved');
        $connection->commit(); unset($GLOBALS['kzmActivePayment']);
        $GLOBALS['kzmCompletedPayment']=$p;
    } catch(Throwable $e) { $connection->rollback(); throw $e; }
}
function kzmPaymentShutdown() {
    global $connection,$admin;
    $p=$GLOBALS['kzmActivePayment'] ?? null;
    if (!$p) return;
    try {
        $connection->rollback(); // discard any incomplete local transaction
        $connection->begin_transaction();
        // Remote attempts (including a timeout) require reconciliation, not automatic refunds.
        $review=!empty($p['automatic']) || $p['remote'] || $p['method']==='gateway';
        $state=$review?'review_required':$p['previous'];
        $stage=$review?'review_required':'released';
        $s=kzmSql("UPDATE pays SET state=? WHERE id=? AND state='processing'",'si',$state,$p['id']);
        $changed=$s->affected_rows; $s->close();
        if($changed!==1) throw new RuntimeException('payment shutdown state mismatch');
        if (!$review && $p['method']==='wallet' && $p['amount']>0) {
            $s=kzmSql('UPDATE users SET wallet=wallet+? WHERE userid=?','is',$p['amount'],$p['uid']);
            $changed=$s->affected_rows; $s->close();
            if($changed!==1) throw new RuntimeException('refund failed');
        }
        $s=kzmSql('UPDATE kzm_payment_log SET stage=? WHERE pay_id=?','si',$stage,$p['id']); $s->close();
        if (!empty($p['automatic'])) kzmAutoOutcome($p['id'],'review_required');
        $connection->commit(); unset($GLOBALS['kzmActivePayment']);kzmReleasePanelLocks();
        $label=$review?'نیازمند بررسی؛ پرداخت مجدد ممنوع':($p['method']==='wallet'?'قبل از عملیات پنل متوقف شد؛ رزرو کیف پول آزاد شد':'قبل از عملیات پنل متوقف شد؛ رسید در انتظار بررسی باقی ماند');
        if($review) sendMessage('سفارش شما نیازمند بررسی مدیریت است. دوباره پرداخت نکنید.',null,null,$p['uid']);
        if (empty($p['automatic'])) sendMessage("⚠️ گزارش خطای پرداخت\nشناسه: ".$p['hash']."\nکاربر: ".$p['uid']."\nمبلغ: ".number_format($p['amount'])." تومان\nروش: ".$p['method']."\nوضعیت: ".$label,null,null,$admin);
    } catch(Throwable $e) {
        try {$connection->rollback();} catch(Throwable $ignored){}
        error_log('KZM payment reconciliation required: '.$p['id'].' '.$e->getMessage());
    }
}
function kzmReceiptReject($hash) {
    if (!receiptOperator()) kzmStop('دسترسی ندارید.');
    $p=kzmPaymentRow($hash);
    if (!$p) kzmStop('رسید یافت نشد.');
    $s=kzmSql("UPDATE pays SET state='declined' WHERE id=? AND state='have_sent'",'i',(int)$p['id']);
    $changed=$s->affected_rows; $s->close();
    if ($changed!==1) kzmStop('رسید قبلاً پردازش شده یا در حال بررسی است.');
    try{$s=kzmSql("UPDATE kzm_payment_log SET stage='declined',actor_id=? WHERE pay_id=?",'si',(string)$GLOBALS['from_id'],(int)$p['id']);$s->close();}catch(Throwable $ignored){}
    return $p;
}
function kzmReceiptSend($hash,$file,$message,$keys,$destination) {
    global $connection,$from_id,$admin;
    $tx=false; $phase='schema_check';
    try {
        kzmRequirePaymentSchema();$phase='local_claim';$connection->begin_transaction();$tx=true;
        $p=kzmPaymentRow($hash,true);
        if (!$p || (string)$p['user_id']!==(string)$from_id || !empty($p['payid']) || $p['state']!=='pending') {
            $connection->rollback();kzmStop('سفارش معتبر نیست یا رسید قبلاً ارسال شده است.');
        }
        $id=(int)$p['id'];$uid=(string)$p['user_id'];$amount=(int)$p['price'];
        $s=kzmSql("INSERT INTO kzm_payment_log(pay_id,hash_id,user_id,actor_id,method,amount,wallet_before,stage,previous_state) VALUES (?,?,?,?,'receipt',?,0,'sending_receipt','pending') ON DUPLICATE KEY UPDATE stage='sending_receipt',method='receipt',previous_state='pending',detail=NULL",'isssi',$id,(string)$hash,$uid,$uid,$amount);$s->close();
        $s=kzmSql("UPDATE pays SET state='sending_receipt' WHERE id=? AND state='pending' AND (payid IS NULL OR payid='')",'i',$id);
        $changed=$s->affected_rows;$s->close();
        if($changed!==1) throw new RuntimeException('receipt claim conflict');
        $connection->commit();$tx=false;
        $phase='telegram_send';
        $response=sendPhoto($file,$message,$keys,'HTML',$destination);
        $next=($response->ok??false)?'have_sent':'review_required';
        $mid=(string)($response->result->message_id??'');$cid=(string)$destination;
        $phase='receipt_finalize';
        $connection->begin_transaction();$tx=true;
        if($next==='have_sent'){
            $s=kzmSql("UPDATE pays SET state=?,message_id=?,chat_id=? WHERE id=? AND state='sending_receipt'",'sssi',$next,$mid,$cid,$id);
        }else{
            $s=kzmSql("UPDATE pays SET state=? WHERE id=? AND state='sending_receipt'",'si',$next,$id);
        }
        $changed=$s->affected_rows;$s->close();
        if($changed!==1)throw new RuntimeException('receipt update failed');
        $receiptMeta=$next==='have_sent'?json_encode(['receipt_file_id'=>(string)$file],JSON_UNESCAPED_UNICODE):null;
        $s=kzmSql("UPDATE kzm_payment_log SET stage=?,detail=? WHERE pay_id=?",'ssi',$next,$receiptMeta,$id);$s->close();
        $connection->commit();$tx=false;
        if($next!=='have_sent'){
            sendMessage("⚠️ ارسال رسید نامطمئن\nشناسه: ".$hash."\nکاربر: ".$from_id,null,null,$admin);
            kzmStop('ارسال رسید نامطمئن است؛ لطفاً برای بررسی با مدیریت تماس بگیرید.');
        }
        return $response;
    } catch(Throwable $e){
        if($tx){try{$connection->rollback();}catch(Throwable $ignored){}}
        error_log('KZM receipt send ['.$phase.']: '.$e->getMessage());
        // Report only diagnostic phase and numeric DB error code to the owner;
        // raw SQL/exception details remain private in the server's PHP error log.
        $ownerDetail=$phase==='schema_check' && strpos($e->getMessage(),'Payment schema check failed: ')===0 ? "\n".$e->getMessage() : '';
        try { sendMessage("⚠️ خطای ثبت رسید\nمرحله: ".$phase."\nکد خطا: ".$e->getCode().$ownerDetail,null,null,$admin); } catch(Throwable $ignored) {}
        kzmStop('ثبت رسید ناموفق بود. لطفاً با مدیریت تماس بگیرید.');
    }
}

// Send once per newly completed positive service sale, only AFTER settlement.
// Failure to deliver this optional message must never change payment state.
function kzmRSendNextDiscount($uid,$payId,$cfg,$r,$amount) {
    static $attempted=[];
    $payId=(int)$payId;
    if(($r['agent'] && empty($cfg['agent_club'])) || $payId<=0 || (int)$amount<=0 || isset($attempted[$payId]))return;
    $attempted[$payId]=true;
    $rate=$r['rate'];
    $buttonLabel='🎁 مشاهده باشگاه و رتبه‌بندی';
    if (!$r['agent']) {
        $digits=['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹'];
        $displayRate=strtr((string)$rate,$digits);
        $displayDays=strtr((string)kzmRWindow($cfg,false),$digits);
        $buttonLabel='🎁 مشاهده باشگاه مشتریان';
        $msg="<b>🎁 از خرید شما متشکریم!</b>\n\n";
        $msg.="دوست عزیز، خرید بعدی شما با <b>".$displayRate."٪ تخفیف ویژه</b> همراهه! 🎉";
        $msg.="\n\n🏆 سطح فعلی: <b>".kzmRLevel($r,$cfg)."</b>";
        if (!$cfg['customer_enabled'] || $cfg['customer_step']<=0 || $r['cap']<=0) {
            $msg.="\n\nℹ️ پاداش خرید در حال حاضر غیرفعال است.";
            $msg.="\n\n📅 تخفیف شما بر اساس مجموع خریدهای ".$displayDays." روز اخیر محاسبه می‌شه.";
        } elseif ($r['rate_units'] >= $r['cap']*kzmRScale()) {
            $msg.="\n\n🚀 با خریدهای بعدی، تخفیف ویژه خودت رو حفظ کن و از خریدهای بعدیت بیشتر لذت ببر!";
            $msg.="\n\n📅 تخفیف شما بر اساس مجموع خریدهای ".$displayDays." روز اخیر محاسبه می‌شه.";
        } else {
            $msg.="\n\n🚀 با هر خرید، تخفیف بیشتری بگیر، سطح خودت رو ارتقا بده و از خریدهای بعدیت بیشتر لذت ببر!";
            $msg.="\n\n📅 تخفیف شما بر اساس مجموع خریدهای ".$displayDays." روز اخیر محاسبه می‌شه و قابل افزایشه.";
        }
    } else {
        $msg="<b>🎁 خرید موفق | KZM REWARDS</b>\n━━━━━━━━━━━━━━\n";
        $msg.="🧾 مبلغ این خرید: <b>".kzmRMoney($amount)."</b>\n";
        if($rate>0) $msg.="💚 تخفیف عمومی خرید بعدی: <b>".$rate."٪</b> 🎉";
        else $msg.="💚 تخفیف فعلی خرید بعدی: <b>۰٪</b>";
        $msg.="\n🏆 سطح فعلی: ".kzmRLevel($r,$cfg);
        if($r['agent'] && $cfg['agent_enabled'] && $r['next']!==null && $rate<$r['cap'])
            $msg.="\n🎯 تا سطح بعدی: ".kzmRMoney($r['next']);
        elseif(!$r['agent'] && $cfg['customer_enabled'] && $cfg['customer_step']>0) {
            $msg.="\n\n💳 مجموع خرید مؤثر: ".kzmRMoney($r['spend']);
            $progress=kzmRCustomerProgress($r,$r['spend'],$cfg);
            if($progress) $msg.="\n".implode("\n",$progress);
        }
        if((int)$amount<kzmRMinAmount($cfg,$r['agent']))
            $msg.="\nℹ️ مبلغ این سفارش کمتر از حداقل خرید مشمول پاداش بود.";
        elseif(!($r['agent']?$cfg['agent_enabled']:$cfg['customer_enabled']))
            $msg.="\nℹ️ پاداش عملکرد در حال حاضر غیرفعال است.";
        $msg.="\n\n📅 این درصد با توجه به خریدهای ".kzmRWindow($cfg,$r['agent'])." روز اخیر شما محاسبه شده است. با تغییر سطح یا سقف اختصاصی پلن، درصد واقعی ممکن است تغییر کند.";
    }
    try {
        $res=sendMessage($msg,kzmRKeys([[[$buttonLabel,'kzmRClub']]]),'HTML',(string)$uid);
        if(!($res->ok??false))error_log('KZM next discount notification failed for payment '.$payId);
    } catch(Throwable $e) { error_log('KZM next discount notification: '.$e->getMessage()); }
}
function kzmRNotifyResolvedSale($payId,$uid) {
    // This path is used only when a manager has conclusively verified delivery
    // and committed a review-required order as successful.
    try {
        $sale=kzmRRows('SELECT amount FROM kzm_reward_sales WHERE pay_id=? AND user_id=? AND voided_at IS NULL AND amount>0','is',(int)$payId,(string)$uid);
        if(count($sale)!==1)return;
        $users=kzmRRows('SELECT is_agent,discount_percent FROM users WHERE userid=?','s',(string)$uid);
        if(count($users)!==1)return;
        $cfg=kzmRSettings();
        $r=kzmRCalc($users[0],kzmRStats($uid,$cfg,(int)$users[0]['is_agent']===1),$cfg);
        kzmRSendNextDiscount($uid,$payId,$cfg,$r,$sale[0]['amount']);
    } catch(Throwable $e) { error_log('KZM resolved sale reward notification: '.$e->getMessage()); }
}
function ownerSaleReport($uid,$price,$kind,$method,$remark='', $volume=null,$days=null,$plan='', $server='') {
    global $connection,$admin,$from_id,$markup;
    $payment=kzmPaymentFinish() ?? ($GLOBALS['kzmCompletedPayment'] ?? null);
    unset($GLOBALS['kzmCompletedPayment']);
    $automatic=!empty($payment['automatic']);
    if ($payment && $payment['method']==='card' && !$automatic) {
        if (!empty($markup)) array_pop($markup);
        $markup[]=[['text'=>'✅ تکمیل شد','callback_data'=>'dontsendanymore']];
        editKeys(json_encode(['inline_keyboard'=>array_values($markup)],JSON_UNESCAPED_UNICODE));
    }
    $stmt=$connection->prepare('SELECT name,username,phone,wallet FROM users WHERE userid=?');
    $stmt->bind_param('s',$uid); $stmt->execute(); $u=$stmt->get_result()->fetch_assoc(); $stmt->close();
    if (!$u) return;
    if($payment) $price=$payment['amount'];
    $e=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $date=(new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran')))->format('Y-m-d H:i:s');
    // KZM owner report: one visual style for successful sales and wallet events.
    $reportTypes=[
        'خرید'=>'🛒',
        'خرید سفارشی'=>'🧩',
        'تمدید'=>'🔄',
        'افزایش مدت'=>'⏳',
        'افزایش حجم'=>'📈',
        'شارژ کیف پول'=>'💳',
        'شارژ دستی کیف پول'=>'➕',
        'کسر دستی کیف پول'=>'➖'
    ];
    $methodIcons=[
        'کارت‌به‌کارت'=>'💳',
        'کیف پول'=>'👛',
        'ارزی ریالی'=>'🌐',
        'مدیریت'=>'⚙️'
    ];
    $money=static fn($value)=>number_format((float)$value).' تومان';
    $hasValue=static fn($value)=>$value!==null && trim((string)$value)!=='';
    $username=trim((string)($u['username']??''));
    if (preg_match('/^[A-Za-z0-9_]{5,32}$/D',$username)) $username='@'.$username;
    if ($username==='') $username='ثبت نشده';

    $reportName=trim((string)($u['name']??''));
    if($reportName==='') {
        $reportName=preg_match('/^@[A-Za-z0-9_]{5,32}$/D',$username)?$username:(string)$uid;
    }
    // Escape the display name for Telegram HTML; preserve existing report fields.
    $lines=[
        '<b>'.($reportTypes[$kind]??'📊').' گزارش '.$e($kind).' | '.$e($reportName).'</b>',
        '🟢 <b>وضعیت: موفق</b>',
        '━━━━━━━━━━━━━━',
        '💰 <b>مبلغ عملیات: '.$money($price).'</b>',
        ($methodIcons[$method]??'💳').' روش پرداخت: <b>'.$e($method).'</b>',
        '',
        '👤 <b>اطلاعات کاربر</b>',
        '▫️ نام: '.$e($hasValue($u['name']??null)?$u['name']:'ثبت نشده'),
        '▫️ نام کاربری: '.$e($username),
        '🆔 آیدی عددی: <code>'.$e($uid).'</code>',
        '📱 شماره تماس: <code>'.$e($u['phone'] ?: 'ثبت نشده').'</code>'
    ];

    if ($hasValue($remark) || $hasValue($plan) || $hasValue($server) || $volume!==null || $days!==null) {
        $lines[]='';
        $lines[]='📦 <b>مشخصات سرویس</b>';
        if ($hasValue($remark)) $lines[]='🔗 نام سرویس: <code>'.$e($remark).'</code>';
        if ($hasValue($plan)) $lines[]='💎 پلن: '.$e($plan);
        if ($hasValue($server)) $lines[]='🌍 سرور: '.$e($server);
        if ($volume!==null) $lines[]='📶 حجم: <b>'.$e($volume).' GB</b>';
        if ($days!==null) $lines[]='⏱ مدت: <b>'.$e($days).' روز</b>';
    }

    $lines[]='';
    if ($payment) {
        try {
            $sale=kzmRRows('SELECT gross,amount,kind FROM kzm_reward_sales WHERE pay_id=? AND user_id=? AND voided_at IS NULL AND amount>0','is',$payment['id'],(string)$uid);
            if ($sale) {
                if ($sale[0]['gross']!==null) {
                    $lines[]='🏷 قیمت اصلی: '.$money($sale[0]['gross']);
                    $lines[]='🎁 تخفیف اعطاشده: '.$money(max(0,$sale[0]['gross']-$sale[0]['amount']));
                }
                $lines[]='💵 درآمد این فروش: '.$money($sale[0]['amount']);
                $cfg=kzmRSettings();
                $ru=kzmRRows('SELECT is_agent,discount_percent FROM users WHERE userid=?','s',(string)$uid);
                if(count($ru)===1) {
                    $rs=kzmRCalc($ru[0],kzmRStats($uid,$cfg,(int)$ru[0]['is_agent']===1),$cfg);
                    $lines[]=($rs['agent'] && empty($cfg['agent_club'])?'🤝 تخفیف عمومی ثابت همکار: ':'🎯 تخفیف عمومی خرید بعدی: ').$rs['rate'].'٪ | '.kzmRLevel($rs,$cfg);
                    kzmRSendNextDiscount($uid,$payment['id'],$cfg,$rs,$sale[0]['amount']);
                }
            }
        } catch(Throwable $e) { error_log('KZM rewards report: '.$e->getMessage()); }
    }
    $lines[]='👛 <b>وضعیت کیف پول</b>';
    if ($payment) $lines[]='▫️ قبل از عملیات: '.$money($payment['before']);
    $lines[]='💵 موجودی فعلی: <b>'.$money($u['wallet']).'</b>';

    $lines[]='';
    $lines[]='🧾 <b>اطلاعات پیگیری</b>';
    if ($payment) {
        $lines[]='🔖 شناسه پرداخت: <code>'.$e($payment['hash']).'</code>';
    }
    if ($method==='مدیریت') $lines[]='👮 انجام‌دهنده: <code>'.$e($from_id).'</code>';
    if ($method==='کارت‌به‌کارت') $lines[]=$automatic?'🤖 تأییدکننده: سیستم خودکار (بدون بررسی بانکی)':'✅ تأییدکننده: <code>'.$e($from_id).'</code>';
    if ($automatic) {
        $lines[]='👤 پروفایل کاربر: <a href="tg://user?id='.$e($uid).'">مشاهده کاربر</a>';
        $autoRow=kzmRRows('SELECT request_date,agent_count FROM pays WHERE id=?','i',(int)$payment['id'])[0]??[];
        if (!empty($autoRow['request_date'])) {
            $lines[]='🕒 زمان ثبت سفارش: '.(new DateTimeImmutable('@'.(int)$autoRow['request_date']))->setTimezone(new DateTimeZone('Asia/Tehran'))->format('Y-m-d H:i:s');
            $lines[]='⌛ مدت انتظار: '.max(0,(int)floor((time()-(int)$autoRow['request_date'])/60)).' دقیقه';
        }
        if ((int)($autoRow['agent_count']??0)>0) $lines[]='🔢 تعداد سرویس: '.(int)$autoRow['agent_count'];
    }
    $lines[]='🕒 زمان ایران: <code>'.$e($date).'</code>';
    $lines[]='━━━━━━━━━━━━━━';
    $msg=implode("\n",$lines);
    if ($automatic) {
        kzmAutoSetReport($payment['id'],"⚠️ <b>رسید به‌صورت خودکار تأیید شد</b>\n".$msg);
        return (object)['ok'=>true];
    }
    $report=sendMessage($msg,null,'HTML',$admin);
    if($payment){
        try{$s=kzmSql('UPDATE kzm_payment_log SET report_status=? WHERE pay_id=?','si',($report->ok??false)?'sent':'uncertain',$payment['id']);$s->close();}catch(Throwable $ignored){}
    }
    return $report;
}
// Shared receipt approval handlers (manual callbacks and trusted cron).
function kzmApproveWallet($match) {
    global $connection,$from_id,$admin,$botState,$userInfo,$time,$buttonValues,$mainValues,$botUrl,$markup,$message_id,$chat_id;
    $payInfo=kzmPaymentClaim($match[1], 'card', '/^INCREASE_WALLET$/D');
    $price=$payInfo['price']; $userId=$payInfo['user_id'];

    

    kzmCreditPayment();

    sendMessage("افزایش حساب شما با موفقیت تأیید شد\n✅ مبلغ " . number_format($price). " تومان به حساب شما اضافه شد",null,null,$userId);
    ownerSaleReport($userId,$price,"شارژ کیف پول","کارت‌به‌کارت");
    
    if ($markup) unset($markup[count($markup)-1]);
    $markup[] = [['text' => '✅', 'callback_data' => "dontsendanymore"]];
    $keys = json_encode(['inline_keyboard'=>array_values($markup)],488);

}

function kzmApproveCustom($match) {
    global $connection,$from_id,$admin,$botState,$userInfo,$time,$buttonValues,$mainValues,$botUrl,$markup,$message_id,$chat_id;
    $payInfo=kzmPaymentClaim($match[1], 'card', '/^BUY_SUB$/D');
    if (empty($GLOBALS['kzmAutoContext'])) { setUser(); $userInfo['step']='none'; }

    
    $fid = $payInfo['plan_id'];
    $volume = $payInfo['volume'];
    $days = $payInfo['day'];
    $uid = $payInfo['user_id'];

    $acctxt = '';
    
    
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?");
    $stmt->bind_param("i", $fid);
    $stmt->execute();
    $file_detail = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!is_array($file_detail)) kzmStop("اطلاعات سفارش یا سرور یافت نشد.");

    $date = time();
    $expire_microdate = floor(microtime(true) * 1000) + (864000 * $days * 100);
    $expire_date = $date + (86400 * $days);
    $type = $file_detail['type'];
    $protocol = $file_detail['protocol'];
    $price = $payInfo['price'];
    $server_id = $file_detail['server_id'];
    $netType = $file_detail['type'];
    $acount = $file_detail['acount'];
    $inbound_id = $file_detail['inbound_id'];
    $limitip = $file_detail['limitip'];
    $rahgozar = $file_detail['rahgozar'];

    if($acount == 0 and $inbound_id != 0){
        alert($mainValues['out_of_connection_capacity']);
        if (!empty($GLOBALS['kzmAutoContext'])) throw new RuntimeException('عملیات سفارش کامل نشد.'); else exit;
    }
    if($inbound_id == 0) {
        $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
        $stmt->bind_param("i", $server_id);
        $stmt->execute();
        $server_info = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    if(!is_array($server_info)) kzmStop("اطلاعات سفارش یا سرور یافت نشد.");

        if($server_info['ucount'] <= 0) {
            alert($mainValues['out_of_server_capacity']);
            if (!empty($GLOBALS['kzmAutoContext'])) throw new RuntimeException('عملیات سفارش کامل نشد.'); else exit;
        }
    }

    $uniqid = generateRandomString(42,$protocol); 

    $savedinfo = file_get_contents('settings/temp.txt');
    $savedinfo = explode('-',$savedinfo);
    $port = $savedinfo[0] + 1;
    $last_num = $savedinfo[1] + 1;

    $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $serverInfo = $stmt->get_result()->fetch_assoc();
    $srv_remark = $serverInfo['remark'];
    $stmt->close();

    $stmt = $connection->prepare("SELECT * FROM `server_config` WHERE `id`=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $serverConfig = $stmt->get_result()->fetch_assoc();
    $serverType = $serverConfig['type'];
    $portType = $serverConfig['port_type'];
    $panelUrl = $serverConfig['panel_url'];
    $stmt->close();

    // $rnd = rand(1111,99999);
    // $remark = "{$srv_remark}-{$uid}-{$rnd}";
    $remark = $payInfo['description'];
    
    if($portType == "auto"){
        file_put_contents('settings/temp.txt',$port.'-'.$last_num);
    }else{
        $port = rand(1111,65000);
    }
    
    if($inbound_id == 0){    
        if($serverType == "marzban"){
            $response = kzmPanelCall($server_id,$remark,fn()=>addMarzbanUser($server_id, $remark, $volume, $days, $fid));
            if(!$response->success){
                if($response->msg == "User already exists"){
                    $remark .= rand(1111,99999);
                    $response = kzmPanelCall($server_id,$remark,fn()=>addMarzbanUser($server_id, $remark, $volume, $days, $fid));
                }
            }
        }else{
            $response = kzmPanelCall($server_id,$remark,fn()=>addUser($server_id, $uniqid, $protocol, $port, $expire_microdate, $remark, $volume, $netType, 'none', $rahgozar, $fid)); 
            if(!$response->success){
                if(strstr($response->msg, "Duplicate email")) $remark .= RandomString();
                elseif(strstr($response->msg, "Port already exists")) $port = rand(1111,65000);

                $response = kzmPanelCall($server_id,$remark,fn()=>addUser($server_id, $uniqid, $protocol, $port, $expire_microdate, $remark, $volume, $netType, 'none', $rahgozar, $fid));
            }
        }
    }else {
        $response = kzmPanelCall($server_id,$remark,fn()=>addInboundAccount($server_id, $uniqid, $inbound_id, $expire_microdate, $remark, $volume, $limitip, null, $fid)); 
        if(!$response->success){
            if(strstr($response->msg, "Duplicate email")) $remark .= RandomString();

            $response = kzmPanelCall($server_id,$remark,fn()=>addInboundAccount($server_id, $uniqid, $inbound_id, $expire_microdate, $remark, $volume, $limitip, null, $fid));
        } 
    }
    
    if(is_null($response)){
        alert('❌ اتصال به سرور برقرار نیست لطفا به پشتیبان اطلاع دهید.');
        if (!empty($GLOBALS['kzmAutoContext'])) throw new RuntimeException('عملیات سفارش کامل نشد.'); else exit;
    }
	if($response == "inbound not Found"){
        alert("❌ | 🥺 سطر (inbound) با آیدی $inbound_id تو این سرور وجود نداره ، مدیر رو در جریان بزار ...");
		if (!empty($GLOBALS['kzmAutoContext'])) throw new RuntimeException('عملیات سفارش کامل نشد.'); else exit;
	}
	if(!$response->success){
        alert('❌با خطا مواجه شدید لطفا مجدد تلاش کنید اگر باز هم خطا گرفتید به پشتیبان پیام دهید .');
        sendMessage("خطای سرور {$serverInfo['title']}:\n\n" . ($response->msg), null, null, $admin);
        if (!empty($GLOBALS['kzmAutoContext'])) throw new RuntimeException('عملیات سفارش کامل نشد.'); else exit;
    }
    alert($mainValues['sending_config_to_user']);
    
    include_once __DIR__.'/phpqrcode/qrlib.php';
    
    if($serverType == "marzban"){
        $uniqid = $token = str_replace("/sub/", "", $response->sub_link);
        $subLink = $botState['subLinkState'] == "on"?$panelUrl . $response->sub_link:"";
        $vraylink = [$subLink];
        $vray_link= json_encode($response->vray_links);
    }
    else{
        $token = RandomString(30);
        $subLink = $botState['subLinkState']=="on"?$botUrl . "settings/subLink.php?token=" . $token:"";
    
        $vraylink = getConnectionLink($server_id, $uniqid, $protocol, $remark, $port, $netType, $inbound_id);
        $vray_link= json_encode($vraylink);
    }
    if (!defined('IMAGE_WIDTH')) define('IMAGE_WIDTH',540);
    if (!defined('IMAGE_HEIGHT')) define('IMAGE_HEIGHT',540);

    foreach($vraylink as $vray_link){
        $acc_text = "
😍 سفارش جدید شما
📡 پروتکل: $protocol
🔮 نام سرویس: $remark
🔋حجم سرویس: $volume گیگ
⏰ مدت سرویس: $days روز⁮⁮ ⁮⁮
" . ($botState['configLinkState'] != "off" && $serverType != "marzban"?"
💝 config : <code>$vray_link</code>":"");
if($botState['subLinkState'] == "on") $acc_text .= "
\n🌐 subscription : <code>$subLink</code>";
    
        $file = RandomString() .".png";
        $ecc = 'L';
        $pixel_Size = 11;
        $frame_Size = 0;
    
        QRcode::png($vray_link, $file, $ecc, $pixel_Size, $frame_Size);
    	addBorderImage($file);
    	
    	$backgroundImage = imagecreatefromjpeg("settings/QRCode.jpg");
        $qrImage = imagecreatefrompng($file);
        
        $qrSize = array('width' => imagesx($qrImage), 'height' => imagesy($qrImage));
        imagecopy($backgroundImage, $qrImage, 300, 300 , 0, 0, $qrSize['width'], $qrSize['height']);
        imagepng($backgroundImage, $file);
        imagedestroy($backgroundImage);
        imagedestroy($qrImage);

    	sendPhoto($botUrl . $file, $acc_text,json_encode(['inline_keyboard'=>[[['text'=>$buttonValues['back_to_main'],'callback_data'=>"mainMenu"]]]]),"HTML", $uid);
        unlink($file);
    }
    
    
    $agentBought = $payInfo['agent_bought'];
	$stmt = $connection->prepare("INSERT INTO `orders_list` 
	    (`userid`, `token`, `transid`, `fileid`, `server_id`, `inbound_id`, `remark`, `uuid`, `protocol`, `expire_date`, `link`, `amount`, `status`, `date`, `notif`, `rahgozar`, `agent_bought`)
	    VALUES (?, ?, '', ?, ?, ?, ?, ?, ?, ?, ?, ?,1, ?, 0, ?, ?);");
    $stmt->bind_param("ssiiisssisiiii", $uid, $token, $fid, $server_id, $inbound_id, $remark, $uniqid, $protocol, $expire_date, $vray_link, $price, $date, $rahgozar, $agentBought);
    $stmt->execute();
    $order = $stmt->get_result();
    $stmt->close();


    if ($markup) unset($markup[count($markup)-1]);
    $markup[] = [['text'=>"✅",'callback_data'=>"wizwizch"]];
    $keys = json_encode(['inline_keyboard'=>array_values($markup)],488);

    
    $filename = $file_detail['title'];
    $fileprice = number_format($file_detail['price']);
    $stmt = $connection->prepare("SELECT * FROM `users` WHERE `userid`=?");
    $stmt->bind_param("s", $uid);
    $stmt->execute();
    $user_detail= $stmt->get_result()->fetch_assoc();
    $stmt->close();



    if($inbound_id == 0) {
        $stmt = $connection->prepare("UPDATE `server_info` SET `ucount` = `ucount` - 1 WHERE `id`=?");
        $stmt->bind_param("i", $server_id);
        $stmt->execute();
        $stmt->close();
    }else{
        $stmt = $connection->prepare("UPDATE `server_plans` SET `acount` = `acount` - 1 WHERE id=?");
        $stmt->bind_param("i", $fid);
        $stmt->execute();
        $stmt->close();
    }

    $uname = $user_detail['name'];
    $user_name = $user_detail['username'];
    
    if(true){ 
        $keys = json_encode(['inline_keyboard'=>[
            [
                ['text'=>"به به 🛍",'callback_data'=>"wizwizch"]
            ],
            ]]);
        $msg = str_replace(['USER-ID', 'USERNAME', 'NAME', 'PRICE', 'REMARK', 'FILENAME'],
            [$uid, $user_name, $uname, $price, $remark,$filename], $mainValues['invite_buy_new_account']);
        ownerSaleReport($uid,$price,"خرید", "کارت‌به‌کارت",$remark,$volume??null,$days??null,$filename??"",$serverInfo['title']??"");
    }
    
}

function kzmApproveBuy($match) {
    global $connection,$from_id,$admin,$botState,$userInfo,$time,$buttonValues,$mainValues,$botUrl,$markup,$message_id,$chat_id;
    $payInfo=kzmPaymentClaim($match[1], 'card', '/^(?:BUY_SUB|RENEW_SCONFIG)$/D');
    if (empty($GLOBALS['kzmAutoContext'])) { setUser(); $userInfo['step']='none'; }


    $uid = $payInfo['user_id'];
    $fid = $payInfo['plan_id'];
    $acctxt = '';
    
    
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?");
    $stmt->bind_param("i", $fid);
    $stmt->execute();
    $file_detail = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!is_array($file_detail)) kzmStop("اطلاعات سفارش یا سرور یافت نشد.");

    $days = $file_detail['days'];
    $date = time();
    $expire_microdate = floor(microtime(true) * 1000) + (864000 * $days * 100);
    $expire_date = $date + (86400 * $days);
    $type = $file_detail['type'];
    $volume = $file_detail['volume'];
    $protocol = $file_detail['protocol'];
    $price = $payInfo['price'];
    $server_id = $file_detail['server_id'];
    $netType = $file_detail['type'];
    $acount = $file_detail['acount'];
    $inbound_id = $file_detail['inbound_id'];
    $limitip = $file_detail['limitip'];
    $rahgozar = $file_detail['rahgozar'];
    $customPath = $file_detail['custom_path'];
    $customPort = $file_detail['custom_port'];
    $customSni = $file_detail['custom_sni'];

    
    if($payInfo['type'] == "RENEW_SCONFIG"){
        $configInfo = json_decode($payInfo['description'],true);
        $uuid = $configInfo['uuid'];
        $remark = $configInfo['remark'];
        $isMarzban = $configInfo['marzban'];
        
        $inbound_id = $payInfo['volume']; 
        
        if($isMarzban){
            $response = kzmPanelCall($server_id,$remark,fn()=>editMarzbanConfig($server_id, ['remark'=>$remark, 'days'=>$days, 'volume' => $volume]));
        }else{
            if($inbound_id > 0)
                $response = kzmPanelCall($server_id,$remark,fn()=>editClientTraffic($server_id, $inbound_id, $uuid, $volume, $days, "renew"));
            else
                $response = kzmPanelCall($server_id,$remark,fn()=>editInboundTraffic($server_id, $uuid, $volume, $days, "renew"));
        }
        
    	if(is_null($response)){
    		alert('🔻مشکل فنی در اتصال به سرور. لطفا به مدیریت اطلاع بدید',true);
    		if (!empty($GLOBALS['kzmAutoContext'])) throw new RuntimeException('عملیات سفارش کامل نشد.'); else exit;
    	}
    	$stmt = $connection->prepare("INSERT INTO `increase_order` VALUES (NULL, ?, ?, ?, ?, ?, ?);");
    	$stmt->bind_param("iiisii", $uid, $server_id, $inbound_id, $remark, $price, $time);
    	$stmt->execute();
    	$stmt->close();
        if (empty($GLOBALS['kzmAutoContext'])) sendMessage(str_replace(["REMARK", "VOLUME", "DAYS"],[$remark, $volume, $days], $mainValues['renewed_config_to_user']), getMainKeys(),null,null);
        sendMessage("✅سرویس $remark با موفقیت تمدید شد",null,null,$uid);
    ownerSaleReport($uid,$price,"تمدید","کارت‌به‌کارت",$remark,$volume,$days);
    }else{
        $accountCount = $payInfo['agent_count'] != 0? $payInfo['agent_count']:1;
        $eachPrice = $price / $accountCount;
        
        if($acount == 0 and $inbound_id != 0){
            alert($mainValues['out_of_connection_capacity']);
            if (!empty($GLOBALS['kzmAutoContext'])) throw new RuntimeException('عملیات سفارش کامل نشد.'); else exit;
        }
        if($inbound_id == 0) {
            $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
            $stmt->bind_param("i", $server_id);
            $stmt->execute();
            $server_info = $stmt->get_result()->fetch_assoc();
            $stmt->close();
    if(!is_array($server_info)) kzmStop("اطلاعات سفارش یا سرور یافت نشد.");
    
            if($server_info['ucount'] <= 0){
                alert($mainValues['out_of_server_capacity']);
                if (!empty($GLOBALS['kzmAutoContext'])) throw new RuntimeException('عملیات سفارش کامل نشد.'); else exit;
            }
        }
        
        $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
        $stmt->bind_param("i", $server_id);
        $stmt->execute();
        $serverInfo = $stmt->get_result()->fetch_assoc();
        $srv_remark = $serverInfo['remark'];
        $stmt->close();
    
        $stmt = $connection->prepare("SELECT * FROM `server_config` WHERE `id`=?");
        $stmt->bind_param("i", $server_id);
        $stmt->execute();
        $serverConfig = $stmt->get_result()->fetch_assoc();
        $serverType = $serverConfig['type'];
        $portType = $serverConfig['port_type'];
        $panelUrl = $serverConfig['panel_url'];
        $stmt->close();
    
    
        alert($mainValues['sending_config_to_user']);
        include_once __DIR__.'/phpqrcode/qrlib.php';
        if (!defined('IMAGE_WIDTH')) define('IMAGE_WIDTH',540);
        if (!defined('IMAGE_HEIGHT')) define('IMAGE_HEIGHT',540);
        for($i = 1; $i <= $accountCount; $i++){
            $uniqid = generateRandomString(42,$protocol); 
        
            $savedinfo = file_get_contents('settings/temp.txt');
            $savedinfo = explode('-',$savedinfo);
            $port = $savedinfo[0] + 1;
            $last_num = $savedinfo[1] + 1;
    
    
            if($botState['remark'] == "digits"){
                $rnd = rand(10000,99999);
                $remark = "{$srv_remark}-{$rnd}";
            }
            elseif($botState['remark'] == "manual"){
                $remark = $payInfo['description'];
            }
            else{
                $rnd = rand(1111,99999);
                $remark = "{$srv_remark}-{$uid}-{$rnd}";
            }
        
            if($portType == "auto"){
                file_put_contents('settings/temp.txt',$port.'-'.$last_num);
            }else{
                $port = rand(1111,65000);
            }
        
            if($inbound_id == 0){   
                if($serverType == "marzban"){
                    $response = kzmPanelCall($server_id,$remark,fn()=>addMarzbanUser($server_id, $remark, $volume, $days, $fid));
                    if(!$response->success){
                        if($response->msg == "User already exists"){
                            $remark .= rand(1111,99999);
                            $response = kzmPanelCall($server_id,$remark,fn()=>addMarzbanUser($server_id, $remark, $volume, $days, $fid));
                        }
                    }
                }
                else{
                    $response = kzmPanelCall($server_id,$remark,fn()=>addUser($server_id, $uniqid, $protocol, $port, $expire_microdate, $remark, $volume, $netType, 'none', $rahgozar, $fid)); 
                    if(!$response->success){
                        if(strstr($response->msg, "Duplicate email")) $remark .= RandomString();
                        elseif(strstr($response->msg, "Port already exists")) $port = rand(1111,65000);

                        $response = kzmPanelCall($server_id,$remark,fn()=>addUser($server_id, $uniqid, $protocol, $port, $expire_microdate, $remark, $volume, $netType, 'none', $rahgozar, $fid));
                    }
                }
            }else {
                $response = kzmPanelCall($server_id,$remark,fn()=>addInboundAccount($server_id, $uniqid, $inbound_id, $expire_microdate, $remark, $volume, $limitip, null, $fid)); 
                if(!$response->success){
                    if(strstr($response->msg, "Duplicate email")) $remark .= RandomString();

                    $response = kzmPanelCall($server_id,$remark,fn()=>addInboundAccount($server_id, $uniqid, $inbound_id, $expire_microdate, $remark, $volume, $limitip, null, $fid));
                } 
            }
            if(is_null($response)){
                sendMessage('❌ اتصال به سرور برقرار نیست لطفا به پشتیبان اطلاع دهید.');
                if (!empty($GLOBALS['kzmAutoContext'])) throw new RuntimeException('عملیات سفارش کامل نشد.'); else exit;
            }
        	if($response == "inbound not Found"){
                sendMessage("❌ | 🥺 سطر (inbound) با آیدی $inbound_id تو این سرور وجود نداره ، مدیر رو در جریان بزار ...");
        		if (!empty($GLOBALS['kzmAutoContext'])) throw new RuntimeException('عملیات سفارش کامل نشد.'); else exit;
        	}
        	if(!$response->success){
                sendMessage('❌با خطا مواجه شدید لطفا مجدد تلاش کنید اگر باز هم خطا گرفتید به پشتیبان پیام دهید .');
                sendMessage("خطای سرور {$serverInfo['title']}:\n\n" . ($response->msg), null, null, $admin);
                if (!empty($GLOBALS['kzmAutoContext'])) throw new RuntimeException('عملیات سفارش کامل نشد.'); else exit;
            }
                
            if($serverType == "marzban"){
                $uniqid = $token = str_replace("/sub/", "", $response->sub_link);
                $subLink = $botState['subLinkState'] == "on"?$panelUrl .$response->sub_link:"";
                $vraylink = [$subLink];
                $vray_link = json_encode($response->vray_links);
            }
            else{
                $token = RandomString(30);
                $subLink = $botState['subLinkState']=="on"?$botUrl . "settings/subLink.php?token=" . $token:"";
        
                $vraylink = getConnectionLink($server_id, $uniqid, $protocol, $remark, $port, $netType, $inbound_id, $rahgozar, $customPath, $customPort, $customSni);
                $vray_link = json_encode($vraylink);
            }
            foreach($vraylink as $link){
                $acc_text = "
😍 سفارش جدید شما
📡 پروتکل: $protocol
🔮 نام سرویس: $remark
🔋حجم سرویس: $volume گیگ
⏰ مدت سرویس: $days روز
" . ($botState['configLinkState'] != "off" && $serverType != "marzban"?"
💝 config : <code>$link</code>":"");
if($botState['subLinkState'] == "on") $acc_text .= "
\n🌐 subscription : <code>$subLink</code>";
            
                $file = RandomString() .".png";
                $ecc = 'L';
                $pixel_Size = 11;
                $frame_Size = 0;
            
                QRcode::png($link, $file, $ecc, $pixel_Size, $frame_Size);
            	addBorderImage($file);
            	
            	
	        	$backgroundImage = imagecreatefromjpeg("settings/QRCode.jpg");
                $qrImage = imagecreatefrompng($file);
                
                $qrSize = array('width' => imagesx($qrImage), 'height' => imagesy($qrImage));
                imagecopy($backgroundImage, $qrImage, 300, 300 , 0, 0, $qrSize['width'], $qrSize['height']);
                imagepng($backgroundImage, $file);
                imagedestroy($backgroundImage);
                imagedestroy($qrImage);

            	sendPhoto($botUrl . $file, $acc_text,json_encode(['inline_keyboard'=>[[['text'=>$buttonValues['back_to_main'],'callback_data'=>"mainMenu"]]]]),"HTML", $uid);
                unlink($file);
            }
            $agent_bought = $payInfo['agent_bought'];
    
        	$stmt = $connection->prepare("INSERT INTO `orders_list` 
        	    (`userid`, `token`, `transid`, `fileid`, `server_id`, `inbound_id`, `remark`, `uuid`, `protocol`, `expire_date`, `link`, `amount`, `status`, `date`, `notif`, `rahgozar`, `agent_bought`)
        	    VALUES (?, ?, '', ?, ?, ?, ?, ?, ?, ?, ?, ?,1, ?, 0, ?, ?);");
            $stmt->bind_param("ssiiisssisiiii", $uid, $token, $fid, $server_id, $inbound_id, $remark, $uniqid, $protocol, $expire_date, $vray_link, $eachPrice, $date, $rahgozar, $agent_bought);
            $stmt->execute();
            $order = $stmt->get_result();
            $stmt->close();
        }
        if (empty($GLOBALS['kzmAutoContext'])) sendMessage(str_replace(["REMARK", "VOLUME", "DAYS"],[$remark, $volume, $days], $mainValues['sent_config_to_user']), getMainKeys());
        if($inbound_id == 0) {
            $stmt = $connection->prepare("UPDATE `server_info` SET `ucount` = `ucount` - ? WHERE `id`=?");
            $stmt->bind_param("ii", $accountCount, $server_id);
            $stmt->execute();
            $stmt->close();
        }else{
            $stmt = $connection->prepare("UPDATE `server_plans` SET `acount` = `acount` - ? WHERE id=?");
            $stmt->bind_param("ii", $accountCount, $fid);
            $stmt->execute();
            $stmt->close();
        }

    }

    if ($markup) unset($markup[count($markup)-1]);
    $markup[] = [['text'=>"✅",'callback_data'=>"wizwizch"]];
    $keys = json_encode(['inline_keyboard'=>array_values($markup)],488);

    if($payInfo['type'] != "RENEW_SCONFIG"){
        $filename = $file_detail['title'];
        $fileprice = number_format($file_detail['price']);
        $stmt = $connection->prepare("SELECT * FROM `users` WHERE `userid`=?");
        $stmt->bind_param("s", $uid);
        $stmt->execute();
        $user_detail= $stmt->get_result()->fetch_assoc();
        $stmt->close();
    
    
    
        $uname = $user_detail['name'];
        $user_name = $user_detail['username'];
        
        if(true){
            $keys = json_encode(['inline_keyboard'=>[
                [
                    ['text'=>"به به 🛍",'callback_data'=>"wizwizch"]
                ],
                ]]);
                
        $msg = str_replace(['USER-ID', 'USERNAME', 'NAME', 'PRICE', 'REMARK', 'FILENAME'],
                    [$uid, $user_name, $uname, $price, $remark,$filename], $mainValues['invite_buy_new_account']);
            
            ownerSaleReport($uid,$price,"خرید", "کارت‌به‌کارت",$remark,$volume??null,$days??null,$filename??"",$serverInfo['title']??"");
        }
    }
}

function kzmApproveRenew($match) {
    global $connection,$from_id,$admin,$botState,$userInfo,$time,$buttonValues,$mainValues,$botUrl,$markup,$message_id,$chat_id;
    $payInfo=kzmPaymentClaim($match[1], 'card', '/^RENEW_ACCOUNT$/D');
    $hash_id=$payInfo['hash_id'];


    
    $uid = $payInfo['user_id'];
    $oid = $payInfo['plan_id'];
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
    $stmt->bind_param("i", $oid);
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ((string)($order["userid"]??"") !== $GLOBALS["kzmActivePayment"]["uid"]) kzmStop("سفارش متعلق به این کاربر نیست.");
    $fid = $order['fileid'];
    $remark = $order['remark'];
    $uuid = $order['uuid']??"0";
    $server_id = $order['server_id'];
    $inbound_id = $order['inbound_id'];
    $expire_date = $order['expire_date'];
    $expire_date = ($expire_date > $time) ? $expire_date : $time;
    
    $respd = kzmRenewSnapshotOrStop($payInfo,$order);
    $fid = (int)$respd['id'];
    $name = $respd['title'];
    $days = $respd['days'];
    $volume = $respd['volume'];
    $price = $payInfo['price'];


    if ($markup) unset($markup[count($markup)-1]);
    $markup[] = [['text'=>"✅",'callback_data'=>"wizwizch"]];
    $keys = json_encode(['inline_keyboard'=>array_values($markup)],488);

    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!is_array($server_info)) kzmStop("اطلاعات سفارش یا سرور یافت نشد.");
    $serverType = $server_info['type'];


    if($serverType == "marzban"){
        $response = kzmPanelCall($server_id,$remark,fn()=>editMarzbanConfig($server_id, ['remark'=>$remark, 'days'=>$days, 'volume' => $volume]));
    }else{
        if($inbound_id > 0)
            $response = kzmPanelCall($server_id,$remark,fn()=>editClientTraffic($server_id, $inbound_id, $uuid, $volume, $days, "renew"));
        else
            $response = kzmPanelCall($server_id,$remark,fn()=>editInboundTraffic($server_id, $uuid, $volume, $days, "renew"));
    }
    
	if(is_null($response)){
		alert('🔻مشکل فنی در اتصال به سرور. لطفا به مدیریت اطلاع بدید',true);
		if (!empty($GLOBALS['kzmAutoContext'])) throw new RuntimeException('عملیات سفارش کامل نشد.'); else exit;
	}
	$stmt = $connection->prepare("UPDATE `orders_list` SET `expire_date` = ?, `fileid` = ?, `notif` = 0 WHERE `id` = ?");
	$newExpire = $time + $days * 86400;
	$stmt->bind_param("iii", $newExpire, $fid, $oid);
	$stmt->execute();
	$stmt->close();
	$stmt = $connection->prepare("INSERT INTO `increase_order` VALUES (NULL, ?, ?, ?, ?, ?, ?);");
	$stmt->bind_param("iiisii", $uid, $server_id, $inbound_id, $remark, $price, $time);
	$stmt->execute();
	$stmt->close();
    if (empty($GLOBALS['kzmAutoContext'])) sendMessage(str_replace(["REMARK", "VOLUME", "DAYS"],[$remark, $volume, $days], $mainValues['renewed_config_to_user']), getMainKeys(),null,null);
    sendMessage("✅سرویس $remark با موفقیت تمدید شد",null,null,$uid);
    ownerSaleReport($uid,$price,"تمدید","کارت‌به‌کارت",$remark,$volume,$days,$name);
    if (empty($GLOBALS['kzmAutoContext'])) exit;
    return;
}

function kzmApproveDay($match) {
    global $connection,$from_id,$admin,$botState,$userInfo,$time,$buttonValues,$mainValues,$botUrl,$markup,$message_id,$chat_id;
    $payParam=kzmPaymentClaim($match[1], 'card', '/^INCREASE_DAY_[0-9]+_[0-9]+$/D');
    $payType=$payParam['type'];

    


    preg_match('/^INCREASE_DAY_(\d+)_(\d+)/',$payType,$increaseInfo);
    $orderId = $increaseInfo[1];
    
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
    $stmt->bind_param("i", $orderId);
    $stmt->execute();
    $orderInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ((string)($orderInfo["userid"]??"") !== $GLOBALS["kzmActivePayment"]["uid"]) kzmStop("سفارش متعلق به این کاربر نیست.");
    if(!is_array($orderInfo)) kzmStop("اطلاعات سفارش یا سرور یافت نشد.");
    
    $server_id = $orderInfo['server_id'];
    $inbound_id = $orderInfo['inbound_id'];
    $remark = $orderInfo['remark'];
    $uuid = $orderInfo['uuid']??"0";
    
    $planid = $increaseInfo[2];

    
    $uid = $payParam['user_id'];
    
    $stmt = $connection->prepare("SELECT * FROM `increase_day` WHERE `id` = ?");
    $stmt->bind_param("i", $planid);
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!is_array($res)) kzmStop("اطلاعات سفارش یا سرور یافت نشد.");
    $price = $payParam['price'];
    $volume = $res['volume'];

    $acctxt = '';
    
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!is_array($server_info)) kzmStop("اطلاعات سفارش یا سرور یافت نشد.");
    $serverType = $server_info['type'];
    
    if ($markup) unset($markup[count($markup)-1]);

    if($serverType == "marzban"){
        $response = kzmPanelCall($server_id,$remark,fn()=>editMarzbanConfig($server_id, ['remark'=>$remark, 'plus_day'=>$volume]));
    }else{
        if($inbound_id > 0) $response = kzmPanelCall($server_id,$remark,fn()=>editClientTraffic($server_id, $inbound_id, $uuid, 0, $volume));
        else $response = kzmPanelCall($server_id,$remark,fn()=>editInboundTraffic($server_id, $uuid, 0, $volume));
    }
    
    if($response->success){
        $stmt = $connection->prepare("UPDATE `orders_list` SET `expire_date` = `expire_date` + ?, `notif` = 0 WHERE `uuid` = ?");
        $newVolume = $volume * 86400;
        $stmt->bind_param("is", $newVolume, $uuid);
        $stmt->execute();
        $stmt->close();
        
        $stmt = $connection->prepare("INSERT INTO `increase_order` VALUES (NULL, ?, ?, ?, ?, ?, ?);");
        $newVolume = $volume * 86400;
        $stmt->bind_param("iiisii", $uid, $server_id, $inbound_id, $remark, $price, $time);
        $stmt->execute();
        $stmt->close();
        $markup[] = [['text' => '✅', 'callback_data' => "dontsendanymore"]];
        $keys = json_encode(['inline_keyboard'=>array_values($markup)],488);

        sendMessage("✅$volume روز به مدت زمان سرویس شما اضافه شد",null,null,$uid);
    ownerSaleReport($uid,$price,"افزایش مدت","کارت‌به‌کارت",$remark,null,$volume);
    }else {
        alert("مشکل فنی در ارتباط با سرور. لطفا سلامت سرور را بررسی کنید",true);
        if (!empty($GLOBALS['kzmAutoContext'])) throw new RuntimeException('عملیات سفارش کامل نشد.'); else exit;
    }
}

function kzmApproveVolume($match) {
    global $connection,$from_id,$admin,$botState,$userInfo,$time,$buttonValues,$mainValues,$botUrl,$markup,$message_id,$chat_id;
    $payParam=kzmPaymentClaim($match[1], 'card', '/^INCREASE_VOLUME_[0-9]+_[0-9]+$/D');
    $payType=$payParam['type'];



    preg_match('/^INCREASE_VOLUME_(\d+)_(\d+)/',$payType, $increaseInfo);
    $orderId = $increaseInfo[1];
    
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
    $stmt->bind_param("i", $orderId);
    $stmt->execute();
    $orderInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ((string)($orderInfo["userid"]??"") !== $GLOBALS["kzmActivePayment"]["uid"]) kzmStop("سفارش متعلق به این کاربر نیست.");
    if(!is_array($orderInfo)) kzmStop("اطلاعات سفارش یا سرور یافت نشد.");
    
    $server_id = $orderInfo['server_id'];
    $inbound_id = $orderInfo['inbound_id'];
    $remark = $orderInfo['remark'];
    $uuid = $orderInfo['uuid']??"0";
    $planid = $increaseInfo[2];

    $uid = $payParam['user_id'];
    $stmt = $connection->prepare("SELECT * FROM `increase_plan` WHERE `id` = ?");
    $stmt->bind_param("i",$planid);
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!is_array($res)) kzmStop("اطلاعات سفارش یا سرور یافت نشد.");
    $price = $payParam['price'];
    $volume = $res['volume'];

    $acctxt = '';
    
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!is_array($server_info)) kzmStop("اطلاعات سفارش یا سرور یافت نشد.");
    $serverType = $server_info['type'];

    if($serverType == "marzban"){
        $response = kzmPanelCall($server_id,$remark,fn()=>editMarzbanConfig($server_id, ['remark'=>$remark, 'plus_volume'=>$volume]));
    }else{
        if($inbound_id > 0) $response = kzmPanelCall($server_id,$remark,fn()=>editClientTraffic($server_id, $inbound_id, $uuid, $volume, 0));
        else $response = kzmPanelCall($server_id,$remark,fn()=>editInboundTraffic($server_id, $uuid, $volume, 0));
    }
    
    if($response->success){
        $stmt = $connection->prepare("UPDATE `orders_list` SET `notif` = 0 WHERE `uuid` = ?");
        $stmt->bind_param("s", $uuid);
        $stmt->execute();
        $stmt->close();
        if ($markup) unset($markup[count($markup)-1]);
        $markup[] = [['text' => '✅', 'callback_data' => "dontsendanymore"]];
        $keys = json_encode(['inline_keyboard'=>array_values($markup)],488);

        sendMessage("✅$volume گیگ به حجم سرویس شما اضافه شد",null,null,$uid);
    $s=kzmSql("INSERT INTO increase_order VALUES (NULL,?,?,?,?,?,?)","iiisii",$uid,$server_id,$inbound_id,$remark,$price,$time);$s->close();
        ownerSaleReport($uid,$price,"افزایش حجم","کارت‌به‌کارت",$remark,$volume);
    }else {
        alert("مشکل فنی در ارتباط با سرور. لطفا سلامت سرور را بررسی کنید",true);
        if (!empty($GLOBALS['kzmAutoContext'])) throw new RuntimeException('عملیات سفارش کامل نشد.'); else exit;
    }
}

if (defined('KZM_AUTO_CRON')) { kzmAutoRun(); kzmReferralDrain(microtime(true)+8); return; }

if (kzmIsManager() && $data === 'receiptSupportSettings') {
    editText($message_id,'آیدی پشتیبان فعلی: '.receiptSupportId(),json_encode(['inline_keyboard'=>[[['text'=>'تغییر پشتیبان','callback_data'=>'receiptSupportEdit']],[['text'=>'بازگشت','callback_data'=>'managePanel']]]])); exit;
}
if (kzmIsManager() && $data === 'receiptSupportEdit') { setUser('receiptSupportEdit'); sendMessage('آیدی عددی پشتیبان را ارسال کنید. پشتیبان باید ربات را استارت کرده باشد.',$cancelKey); exit; }
if (kzmIsManager() && ($userInfo['step'] ?? '') === 'receiptSupportEdit' && $text !== $buttonValues['cancel']) {
    if (!preg_match('/^[1-9][0-9]{0,15}$/D',$text)) { sendMessage('آیدی معتبر وارد کنید'); exit; }
    $test=sendMessage('شما به عنوان پشتیبان دریافت رسید انتخاب شدید.',null,null,$text);
    if (!($test->ok ?? false)) { sendMessage('ارسال پیام به پشتیبان ناموفق بود. ابتدا ربات را استارت کند.'); exit; }
    setSettings('receiptSupportId',(int)$text); setUser(); sendMessage('پشتیبان ذخیره شد',$removeKeyboard); sendMessage('مدیریت ربات',getAdminKeys()); exit;
}


if(kzmIsManager() && (string)$chat_id===(string)$from_id && ($data==='kzmPaymentReviews' || $text==='/payreview')){
    try {
        $s=kzmSql("SELECT p.id,p.hash_id,p.user_id,p.price,p.state,l.method,l.detail,l.report_status FROM pays p LEFT JOIN kzm_payment_log l ON l.pay_id=p.id WHERE p.state IN ('processing','review_required','sending_receipt') OR (l.stage='completed' AND l.report_status<>'sent') ORDER BY p.id DESC LIMIT 10");
        $r=$s->get_result();$out="⚠️ سفارش‌های نیازمند بررسی (آخرین ۱۰ مورد)\n";
        while($row=$r->fetch_assoc()) $out.="\n#".$row['id']." | ".$row['hash_id']." | ".$row['state']."\nکاربر: ".$row['user_id']." | مبلغ: ".number_format($row['price'])."\n".($row['method']??'receipt')." | گزارش: ".($row['report_status']??'-')." | ".(function_exists('mb_substr')?mb_substr((string)($row['detail']??''),-120):substr((string)($row['detail']??''),-120));
        $s->close();sendMessage($out,null,null);exit;
    } catch(Throwable $e){ kzmStop('جدول ثبت پرداخت هنوز آماده نیست.'); }
}

// Manager-only manual reconciliation. Never use these commands before checking panel and local orders.
if(kzmIsManager() && (string)$chat_id===(string)$from_id && preg_match('/^\/payresolve ([0-9]+) (retry|refund|done) CONFIRM$/D',$text,$resolve)){
    $id=(int)$resolve[1];$action=$resolve[2];$tx=false;
    try{
        kzmRequirePaymentSchema();
        if($action==='done'){kzmRRequireSchema();kzmReferralEnsureSchema();}
        $connection->begin_transaction();$tx=true;
        $s=kzmSql("SELECT p.state,p.user_id,p.price,l.method,l.amount,l.previous_state FROM pays p JOIN kzm_payment_log l ON l.pay_id=p.id WHERE p.id=? FOR UPDATE",'i',$id);
        $row=$s->get_result()->fetch_assoc();$s->close();
        if(!$row || $row['state']!=='review_required'){ $connection->rollback();kzmStop('فقط سفارش review_required قابل تعیین تکلیف است.');}
        if($action==='done' && $row['method']==='receipt'){ $connection->rollback();kzmStop('رسید باید ابتدا از مسیر بررسی رسید پردازش شود؛ done مجاز نیست.'); }
        if($action==='refund' && $row['method']!=='wallet'){ $connection->rollback();kzmStop('برگشت پرداخت غیرکیف‌پول باید خارج از ربات انجام شود.');}
        if($action==='retry' && $row['method']==='wallet'){ $connection->rollback();kzmStop('برای کیف پول ابتدا پس از بررسی عدم تحویل، refund بزنید؛ سپس سفارش جدید.'); }
        $state=$action==='done'?($row['method']==='wallet'?'paid_with_wallet':'approved'):($action==='retry'?$row['previous_state']:'declined');
        if($action==='refund' && (int)$row['amount']>0){
            $s=kzmSql('UPDATE users SET wallet=wallet+? WHERE userid=?','is',(int)$row['amount'],(string)$row['user_id']);
            $changed=$s->affected_rows;$s->close();if($changed!==1) throw new RuntimeException('refund error');
        }
        $s=kzmSql("UPDATE pays SET state=? WHERE id=? AND state='review_required'",'si',$state,$id);
        $changed=$s->affected_rows;$s->close();if($changed!==1)throw new RuntimeException('state conflict');
        $s=kzmSql("UPDATE kzm_payment_log SET stage=?,detail=CONCAT_WS(CHAR(10),detail,?) WHERE pay_id=?",'ssi','manual_'.$action,'Manager verified: '.$from_id,$id);$s->close();
        $referralCredited=false;
        if($action==='done') {kzmRRecord($id);$referralCredited=kzmReferralSettle($id);}
        $connection->commit();$tx=false;
        if($referralCredited) kzmReferralNotify($id,microtime(true)+12);
        sendMessage("تعیین تکلیف دستی سفارش #".$id." : ".$state,null,null);
        sendMessage("وضعیت سفارش شما توسط مدیریت بررسی شد: ".($action==='refund'?'مبلغ به کیف پول برگشت':($action==='retry'?'آماده پردازش مجدد':'تکمیل شده')),null,null,$row['user_id']);
        if($action==='done')kzmRNotifyResolvedSale($id,$row['user_id']);
        exit;
    }catch(Throwable $e){if($tx){try{$connection->rollback();}catch(Throwable $ignored){}}error_log('KZM resolution: '.$e->getMessage());kzmStop('تعیین تکلیف انجام نشد.');}
}

$robotState = $botState['botState']??"on";

GOTOSTART:
if ($userInfo['step'] == "banned" && !kzmIsManager()) {
    sendMessage($mainValues['banned']);
    exit();
}
$checkSpam = checkSpam();
if(is_numeric($checkSpam)){
    $time = jdate("Y-m-d H:i:s", $checkSpam);
    sendMessage("اکانت شما به دلیل اسپم مسدود شده است\nزمان آزادسازی اکانت شما: \n$time");
    exit();
}
if(preg_match("/^haveJoined(.*)/",$data,$match)){
    if ($joniedState== "kicked" || $joniedState== "left"){
        alert($mainValues['not_joine_yet']);
        exit();
    }else{
        delMessage();
        $text = $match[1];
    }
}
// Register the first invitation BEFORE the mandatory-channel gate.
// Existing members cannot change their referrer by clicking a new invitation.
if (($robotState!=='off' || kzmIsManager()) &&
    (isset($update->message) || (isset($update->callback_query) && strpos((string)$data,'haveJoined')===0)) &&
    (string)($chat_id??'')===(string)$from_id && ($chat_type??'private')==='private' &&
    preg_match('/^\/start(?:@[A-Za-z0-9_]+)?(?:\s+([1-9][0-9]{0,18}))?\s*$/D',trim((string)$text),$startMatch)) {
    if ($uinfo->num_rows===0) {
        try { kzmReferralRegisterStart($startMatch[1]??null); }
        catch(Throwable $e) {
            error_log('KZM referral registration: '.$e->getMessage());
            kzmStop('ثبت ورود شما موقتاً ممکن نشد. لطفاً دوباره /start را بزنید.');
        }
    }
    $text='/start';
}
if (($joniedState== "kicked" || $joniedState== "left") && !kzmIsManager() && !receiptOperator()){
    sendMessage(str_replace("CHANNEL-ID", $channelLock, $mainValues['join_channel_message']), json_encode(['inline_keyboard'=>[
        [['text'=>$buttonValues['join_channel'],'url'=>"https://t.me/" . str_replace("@", "", $botState['lockChannel'])]],
        [['text'=>$buttonValues['have_joined'],'callback_data'=>'haveJoined' . $text]],
        ]]),"HTML");
    exit;
}
if($robotState == "off" && !kzmIsManager()){
    sendMessage($mainValues['bot_is_updating']);
    exit();
}
if($userInfo['phone'] == null && !receiptOperator() && !kzmIsManager() && $botState['requirePhone'] == "on"){
    if(isset($update->message->contact)){
        $contact = $update->message->contact;
        $phone_number = $contact->phone_number;
        $phone_id = $contact->user_id ?? null;
        if(!$phone_id || $phone_id != $from_id){
            sendMessage($mainValues['please_select_from_below_buttons']);
            exit();
        }else{
            if(!preg_match('/^\+98(\d+)/',$phone_number) && !preg_match('/^98(\d+)/',$phone_number) && !preg_match('/^0098(\d+)/',$phone_number) && $botState['requireIranPhone'] == 'on'){
                sendMessage($mainValues['use_iranian_number_only']);
                exit();
            }
            setUser($phone_number, 'phone');
            
            sendMessage($mainValues['phone_confirmed'],$removeKeyboard);
            $text = "/start";
            
            $stmt = $connection->prepare("SELECT * FROM `users` WHERE `userid`=?");
            $stmt->bind_param("s", $from_id);
            $stmt->execute();
            $uinfo = $stmt->get_result();
            $userInfo = $uinfo->fetch_assoc();
            $stmt->close();
        }
    }else{
        sendMessage($mainValues['send_your_phone_number'], json_encode([
			'keyboard' => [[[
					'text' => $buttonValues['send_phone_number'],
					'request_contact' => true,
				]]],
			'resize_keyboard' => true
		]));
		exit();
    }
}

// === KZM service search and flexible renewal ===
function kzmSvcOrder($id,$owner=null) {
    $rows=$owner===null
        ? kzmRRows('SELECT * FROM orders_list WHERE id=? AND status=1','i',(int)$id)
        : kzmRRows('SELECT * FROM orders_list WHERE id=? AND userid=? AND status=1','is',(int)$id,(string)$owner);
    if(count($rows)!==1) throw new DomainException('سرویس یافت نشد یا دیگر در دسترس نیست.');
    return $rows[0];
}
function kzmSvcServer($order) {
    $rows=kzmRRows('SELECT * FROM server_config WHERE id=?','i',(int)$order['server_id']);
    if(count($rows)!==1) throw new DomainException('سرور سرویس یافت نشد.');
    return $rows[0];
}
function kzmSvcPlans($order) {
    $server=kzmSvcServer($order);
    // Same Marzban panel: all paid active plans, across categories and periods.
    // Other panel types keep the old plan (no cross-inbound migration).
    $sql="SELECT p.*, c.title AS category_title FROM server_plans p LEFT JOIN server_categories c ON c.id=p.catid WHERE p.server_id=? AND p.active=1 AND p.price>0 AND p.days>0 AND p.volume>=0";
    if($server['type']!=='marzban') return kzmRRows($sql.' AND p.id=? ORDER BY p.id','ii',(int)$order['server_id'],(int)$order['fileid']);
    return kzmRRows($sql.' ORDER BY p.catid,p.days,p.volume,p.id','i',(int)$order['server_id']);
}
function kzmSvcPlan($order,$pid) {
    foreach(kzmSvcPlans($order) as $p) if((int)$p['id']===(int)$pid) return $p;
    throw new DomainException('پلن انتخابی فعال یا قابل تمدید برای این سرویس نیست.');
}
function kzmRenewSnapshot($pay,$order) {
    if((int)($order['status']??0)!==1 || $pay['type']!=='RENEW_ACCOUNT' || (string)$pay['user_id']!==(string)$order['userid'] || (int)$pay['plan_id']!==(int)$order['id'])
        throw new DomainException('فاکتور متعلق به این سرویس نیست.');
    $description=(string)($pay['description']??'');
    if(preg_match('/^KZMRENEW:([1-9][0-9]*)$/D',$description,$m)) {
        // Already-issued invoices retain the purchased volume/time, even if a plan is edited.
        $pid=(int)$m[1];
        $rows=kzmRRows('SELECT * FROM server_plans WHERE id=? AND server_id=?','ii',$pid,(int)$order['server_id']);
        if(count($rows)!==1) throw new DomainException('پلن فاکتور حذف شده یا سرور آن تغییر کرده است؛ نیاز به بررسی مدیریت دارد.');
        $p=$rows[0];
        $p['volume']=(int)$pay['volume'];$p['days']=(int)$pay['day'];
        if($p['volume']<0 || $p['days']<=0) throw new DomainException('مشخصات فاکتور تمدید نامعتبر است.');
        return $p;
    }
    // Old pending/received receipts from before this update still work.
    if(strpos($description,'KZMRENEW:')===0) throw new DomainException('شناسه پلن تمدید نامعتبر است.');
    $rows=kzmRRows('SELECT * FROM server_plans WHERE id=? AND server_id=? AND active=1','ii',(int)$order['fileid'],(int)$order['server_id']);
    if(count($rows)!==1) throw new DomainException('پلن فاکتور قدیمی یافت نشد.');
    return $rows[0];
}
function kzmRenewSnapshotOrStop($pay,$order) {
    try { return kzmRenewSnapshot($pay,$order); }
    catch(DomainException $e) { kzmStop($e->getMessage()); }
}
function kzmRenewPlanId($pay,$order) { return (int)kzmRenewSnapshot($pay,$order)['id']; }
function kzmSvcClientOrder($id) {
    global $from_id,$botState;
    if(($botState['sellState']??'')!=='on' && !kzmIsManager()) throw new DomainException('فروش و تمدید موقتاً غیرفعال است.');
    if(($botState['renewAccountState']??'')!=='on') throw new DomainException('تمدید موقتاً غیرفعال است.');
    $o=kzmSvcOrder($id,$from_id);
    if((float)$o['amount']<=0 && empty($o['agent_bought'])) throw new DomainException('این سرویس قابل تمدید نیست.');
    return $o;
}
function kzmSvcShow($msg,$rows,$edit=true,$parse=null) {
    global $message_id;
    $keys=json_encode(['inline_keyboard'=>$rows],JSON_UNESCAPED_UNICODE);
    if($edit) {
        $r=editText($message_id,$msg,$keys,$parse);
        if($r->ok??false) return;
        if(stripos((string)($r->description??''),'message is not modified')!==false) return;
    }
    sendMessage($msg,$keys,$parse);
}
function kzmSvcKey($text,$callback,$style=null) {
    $key=['text'=>(string)$text,'callback_data'=>$callback];
    if($style!==null)$key['style']=$style;
    return [$key];
}
function kzmSvcRenewMenu($order,$adminMode=false,$category=null,$page=0) {
    $prefix=$adminMode?'admSvc':'rnSvc';$oid=(int)$order['id'];
    $plans=kzmSvcPlans($order);
    $keys=[];$cats=[];
    foreach($plans as $p) $cats[(int)$p['catid']]=$p['category_title']??'سایر پلن‌ها';
    $back=$adminMode?'userOrderDetails'.$oid.'_0':'orderDetails'.$oid;
    if($category===null) {
        foreach($cats as $id=>$name)$keys[]=kzmSvcKey($name,$prefix.'Cat'.$oid.'_'.$id.'_0','success');
        $keys[]=kzmSvcKey('بازگشت',$back,'danger');
        kzmSvcShow($plans?'دسته‌بندی پلن تمدید را انتخاب کنید:':'هیچ پلن فعالی برای تمدید این سرویس موجود نیست.',$keys);
        return;
    }
    $plans=array_values(array_filter($plans,static fn($p)=>(int)$p['catid']===(int)$category));
    $page=max(0,(int)$page);$pageSize=20;
    if($page>0 && $page*$pageSize>=count($plans))$page=0;
    foreach(array_slice($plans,$page*$pageSize,$pageSize) as $p) {
        $title=$p['title'].' | '.$p['volume'].' گیگ / '.$p['days'].' روز';
        if(!$adminMode)$title.=' | '.kzmRMoney(kzmRPrice($p['price'],$p['id'],$order['server_id']));
        $keys[]=kzmSvcKey($title,$prefix.'Plan'.$oid.'_'.(int)$p['id'],'success');
    }
    $nav=[];
    if($page>0)$nav[]=['text'=>'◀','callback_data'=>$prefix.'Cat'.$oid.'_'.$category.'_'.($page-1)];
    if(($page+1)*$pageSize<count($plans))$nav[]=['text'=>'▶','callback_data'=>$prefix.'Cat'.$oid.'_'.$category.'_'.($page+1)];
    if($nav)$keys[]=$nav;
    $keys[]=kzmSvcKey('بازگشت به دسته‌بندی‌ها',$adminMode?'admSvcRenew'.$oid:'renewAccount'.$oid,'danger');
    kzmSvcShow(($cats[$category]??'پلن‌ها')."\nپلن جدید را انتخاب کنید. حجم و مدت از نو طبق پلن انتخابی تنظیم می‌شود؛ لینک قبلی حفظ خواهد شد.",$keys);
}
function kzmSvcInvoice($order,$p) {
    global $from_id,$botState,$botUrl,$buttonValues,$userInfo;
    $oid=(int)$order['id'];$pid=(int)$p['id'];$gross=(int)$p['price'];
    $days=(int)$p['days'];$volume=(int)$p['volume'];
    if($days<=0 || $volume<0 || $gross<=0) throw new DomainException('این پلن قابل تمدید نیست.');
    $price=kzmRPrice($gross,$pid,$order['server_id']);
    $outstanding=kzmRRows("SELECT id FROM pays WHERE user_id=? AND type='RENEW_ACCOUNT' AND plan_id=? AND (state IN ('have_sent','processing','review_required','sending_receipt') OR (state='pending' AND payid IS NOT NULL AND payid<>'')) LIMIT 1",'si',(string)$from_id,$oid);
    if($outstanding)throw new DomainException('برای این سرویس یک تمدید در انتظار پرداخت یا بررسی است. ابتدا همان سفارش را تعیین تکلیف کنید.');
    $hash=RandomString();
    // Keep an existing sent receipt, processing or gateway invoice untouched.
    $s=kzmSql("DELETE FROM pays WHERE user_id=? AND plan_id=? AND type='RENEW_ACCOUNT' AND state='pending' AND (payid IS NULL OR payid='')",'si',(string)$from_id,$oid);$s->close();
    $s=kzmSql("INSERT INTO pays (hash_id,description,user_id,type,plan_id,volume,day,price,request_date,state,kzm_reward_gross) VALUES (?,?,?,'RENEW_ACCOUNT',?,?,?,?,?,'pending',?)",
        'sssiiiiii',$hash,'KZMRENEW:'.$pid,(string)$from_id,$oid,$volume,$days,$price,time(),$gross);
    $rowId=$s->insert_id;$s->close();
    $keys=[];
    if(($botState['cartToCartState']??'')==='on')$keys[]=kzmSvcKey('💳 کارت به کارت '.kzmRMoney($price),'payRenewWithCartToCart'.$hash,'success');
    if(($botState['walletState']??'')==='on')$keys[]=kzmSvcKey('پرداخت با موجودی '.kzmRMoney($price),'payRenewWithWallet'.$hash,'success');
    foreach(['nowPaymentOther'=>['nowpayment','now_payment_gateway'],'zarinpal'=>['zarinpal','zarinpal_gateway'],'nextpay'=>['nextpay','nextpay_gateway']] as $state=>$v)
        if(($botState[$state]??'')==='on')$keys[]=[['text'=>$buttonValues[$v[1]],'url'=>$botUrl.'pay/?'.$v[0].'&hash_id='.$hash]];
    foreach(['weSwapState'=>['weswap_gateway','payWithWeSwap'],'tronWallet'=>['tron_gateway','payWithTronWallet']] as $state=>$v)
        if(($botState[$state]??'')==='on')$keys[]=kzmSvcKey($buttonValues[$v[0]],$v[1].$hash);
    if(!kzmRFixedAgent($userInfo))$keys[]=kzmSvcKey('💫 کد تخفیف دارم','haveDiscountRenew_'.$oid.'_'.$rowId);
    $keys[]=kzmSvcKey('بازگشت به انتخاب پلن','renewAccount'.$oid,'danger');
    $msg="تمدید سرویس ".$order['remark']."\nپلن: ".$p['title']."\nحجم: ".$volume." گیگ | مدت: ".$days." روز\n".kzmRInvoiceText($gross,$price);
    kzmSvcShow($msg,$keys);
}
function kzmSvcSearchTerms($input) {
    $input=trim($input);$terms=[$input];
    if(stripos($input,'vmess://')===0) {
        $raw=substr($input,8);
        $decoded=json_decode(base64_decode(strtr($raw,'-_','+/'),true)?:'',true);
        if(is_array($decoded)) foreach(['ps','id'] as $k) if(!empty($decoded[$k])&&is_string($decoded[$k]))$terms[]=$decoded[$k];
    } elseif(strpos($input,'://')!==false) {
        $parts=parse_url($input);
        if(is_array($parts)) {
            if(!empty($parts['fragment']))$terms[]=rawurldecode($parts['fragment']);
            if(!empty($parts['user']))$terms[]=rawurldecode($parts['user']);
            if(preg_match('~/sub/([^/?#]+)~',(string)($parts['path']??''),$m))$terms[]=rawurldecode($m[1]);
            parse_str($parts['query']??'',$q);if(isset($q['token'])&&is_string($q['token']))$terms[]=$q['token'];
        }
    }
    return array_values(array_unique(array_filter($terms,static fn($t)=>is_string($t)&&strlen($t)>=2&&strlen($t)<=8192&&$t!=='0')));
}
function kzmSvcSearch($input) {
    $terms=kzmSvcSearchTerms($input);
    if(!$terms)throw new DomainException('حداقل دو کاراکتر از نام یا شناسه سرویس را ارسال کنید.');
    $ors=[];$args=[];
    foreach($terms as $term) {
        $ors[]="(INSTR(LOWER(remark),LOWER(?))>0 OR uuid=? OR token=? OR INSTR(link,?)>0 OR INSTR(link,?)>0 OR userid=?)";
        $encoded=json_encode($term,JSON_UNESCAPED_UNICODE);
        array_push($args,$term,$term,$term,$term,substr($encoded,1,-1),$term);
    }
    $sql="SELECT id,remark,userid FROM orders_list WHERE status=1 AND (".implode(' OR ',$ors).") ORDER BY (LOWER(remark)=LOWER(?)) DESC,id DESC LIMIT 31";
    $args[]=trim($input);
    $rows=kzmRRows($sql,str_repeat('s',count($args)),...$args);
    // VMess hides the real proxy UUID inside base64 JSON. Search decoded stored links only for UUID-shaped queries.
    if(!$rows && preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD',trim($input))) {
        $stmt=kzmSql("SELECT id,remark,userid,link FROM orders_list WHERE status=1 AND INSTR(link,'vmess:')>0 ORDER BY id DESC");
        $result=$stmt->get_result();
        while($r=$result->fetch_assoc()){
            foreach((array)json_decode($r['link'],true) as $link) {
                if(!is_string($link)||stripos($link,'vmess://')!==0)continue;
                $j=json_decode(base64_decode(strtr(substr($link,8),'-_','+/'),true)?:'',true);
                if(is_array($j)&&strcasecmp((string)($j['id']??''),trim($input))===0){unset($r['link']);$rows[]=$r;break;}
            }
            if(count($rows)>=31)break;
        }
        $stmt->close();
    }
    return $rows;
}
function kzmSvcAdminDetails($id,$offset=0,$edit=true) {
    kzmSvcOrder($id);
    $d=getUserOrderDetailKeys($id,$offset);
    if(!$d)throw new DomainException('سرویس یافت نشد.');
    if($edit){
        $r=editText($GLOBALS['message_id'],$d['msg'],$d['keyboard'],'HTML');
        if(($r->ok??false)||stripos((string)($r->description??''),'message is not modified')!==false)return;
    }
    sendMessage($d['msg'],$d['keyboard'],'HTML');
}
function kzmSvcAdminConfirm($order,$action,$val=0) {
    $oid=(int)$order['id'];$val=(int)$val;
    $token=bin2hex(random_bytes(5));
    $callback='admSvcDo'.$oid.'_'.$action.'_'.$val.'_'.$token;
    setUser($callback);
    $desc=['D'=>'افزایش '.$val.' روز','V'=>'افزایش '.$val.' گیگ','R'=>'تمدید و بازنشانی حجم و زمان','X'=>'حذف دائمی سرویس','S'=>'تغییر وضعیت سرویس'][$action];
    if($action==='R'){
        $p=kzmSvcPlan($order,$val);$desc.=': '.$p['title'].' | '.$p['volume'].' گیگ / '.$p['days'].' روز';
    }
    kzmSvcShow("سرویس: ".$order['remark']."\nعملیات: ".$desc."\nآیا تأیید می‌کنید؟",
        [kzmSvcKey('تأیید عملیات',$callback,$action==='X'?'danger':'success'),kzmSvcKey('انصراف','userOrderDetails'.$oid.'_0','danger')],false);
}
function kzmSvcAdminDo($order,$action,$val,$callback) {
    global $from_id,$connection,$admin;
    $oid=(int)$order['id'];$sid=(int)$order['server_id'];$remark=$order['remark'];
    if(kzmSvcServer($order)['type']!=='marzban')throw new DomainException('این عملیات مستقیم فقط برای مرزبان در دسترس است.');
    $lock='kzm_'.substr(hash('sha256',(string)($GLOBALS['dbName']??'').'|'.$sid.'|'.$remark),0,56);
    $s=kzmSql('SELECT GET_LOCK(?,0) AS acquired','s',$lock);$ok=(int)($s->get_result()->fetch_assoc()['acquired']??0);$s->close();
    if($ok!==1)throw new DomainException('عملیات دیگری روی این سرویس در حال اجراست.');
    try{
        $s=kzmSql("UPDATE users SET step='none' WHERE userid=? AND step=?",'ss',(string)$from_id,$callback);
        $changed=$s->affected_rows;$s->close();
        if($changed!==1)throw new DomainException('این تأیید منقضی شده یا قبلاً انجام شده است.');
        $order=kzmSvcOrder($oid);
        if((int)$order['server_id']!==$sid || $order['remark']!==$remark)throw new DomainException('مشخصات سرویس تغییر کرده است.');
        $unresolved=kzmRRows("SELECT id FROM pays WHERE user_id=? AND (state IN ('have_sent','processing','review_required','sending_receipt') OR (state='pending' AND payid IS NOT NULL AND payid<>'')) AND ((type='RENEW_ACCOUNT' AND plan_id=?) OR type REGEXP ?) LIMIT 1",'sis',(string)$order['userid'],$oid,'^INCREASE_(DAY|VOLUME)_'.$oid.'_[0-9]+$');
        if($unresolved)throw new DomainException('این سرویس پرداخت در انتظار بررسی دارد؛ ابتدا آن را تعیین تکلیف کنید.');
        $info=getMarzbanUser($sid,$remark);
        if(!is_object($info)||($info->username??null)!==$remark)throw new DomainException('دسترسی قطعی به سرویس در مرزبان برقرار نشد؛ تغییری انجام نشد.');
        if($action==='R') {
            $p=kzmSvcPlan($order,$val);
            $resp=editMarzbanConfig($sid,['remark'=>$remark,'days'=>(int)$p['days'],'volume'=>(int)$p['volume']]);
        } elseif($action==='D') {
            $resp=editMarzbanConfig($sid,['remark'=>$remark,'plus_day'=>$val]);
        } elseif($action==='V') {
            if((int)$info->data_limit===0)throw new DomainException('حجم این سرویس نامحدود است؛ افزایش حجم لازم نیست.');
            $resp=editMarzbanConfig($sid,['remark'=>$remark,'plus_volume'=>$val]);
        } elseif($action==='S') {
            $resp=changeMarzbanState($sid,$remark);
        } elseif($action==='X') {
            $resp=deleteMarzban($sid,$remark);
        } else throw new DomainException('عملیات نامعتبر است.');
        if(!is_object($resp)||empty($resp->success))throw new DomainException('نتیجه عملیات مرزبان قطعی نیست؛ قبل از تلاش دوباره پنل را بررسی کنید.');
        $connection->begin_transaction();
        try{
            if($action==='X') {
                $s=kzmSql('DELETE FROM orders_list WHERE id=? AND server_id=? AND remark=?','iis',$oid,$sid,$remark);
                $n=$s->affected_rows;$s->close();
                if($n!==1)throw new RuntimeException('delete order mismatch');
                $s=kzmSql('UPDATE server_info SET ucount=ucount+1 WHERE id=?','i',$sid);$s->close();
            } elseif(in_array($action,['D','V','R'],true)) {
                $new=getMarzbanUser($sid,$remark);
                if(!is_object($new)||($new->username??null)!==$remark)throw new RuntimeException('panel confirmation unavailable');
                $expiry=(int)($new->expire??0);
                if($action==='R')$s=kzmSql('UPDATE orders_list SET fileid=?,expire_date=?,notif=0 WHERE id=?','iii',(int)$p['id'],$expiry,$oid);
                else $s=kzmSql('UPDATE orders_list SET expire_date=?,notif=0 WHERE id=?','ii',$expiry,$oid);
                $s->close();
            }
            $connection->commit();
        }catch(Throwable $e){$connection->rollback();throw $e;}
        error_log('KZM admin service action: actor='.$from_id.' order='.$oid.' action='.$action.' value='.$val);
        sendMessage('✅ عملیات مدیریت با موفقیت انجام شد.',null,null);
        if($action==='X') kzmSvcShow('سرویس حذف شد.',[kzmSvcKey('جستجوی سرویس دیگر','searchUsersConfig'),kzmSvcKey('بازگشت','managePanel','danger')],true);
        else kzmSvcAdminDetails($oid,0,true);
    }finally{
        $s=kzmSql('SELECT RELEASE_LOCK(?)','s',$lock);$s->close();
    }
}
function kzmSvcDispatch() {
    global $data,$text,$update,$userInfo,$from_id,$chat_id,$chat_type,$buttonValues,$cancelKey,$removeKeyboard;
    $cb=isset($update->callback_query);
    $step=(string)($userInfo['step']??'');
    $adminAction=$cb&&($data==='searchUsersConfig'||preg_match('/^(?:userOrderDetails|admSvc|delUserConfig|yesDeleteUserConfig|changeUserConfigState)/D',$data));
    $adminInput=!$cb&&($step==='searchUsersConfig'||strpos($step,'admSvcInput')===0);
    $renewAction=$cb&&preg_match('/^(?:renewAccount[0-9]+|rnSvc(?:Cat|Plan)[0-9_]+)$/D',$data);
    if(!$adminAction&&!$adminInput&&!$renewAction)return;
    if((string)$chat_id!==(string)$from_id||($chat_type??'private')!=='private')kzmStop('لطفاً در گفتگوی خصوصی ربات اقدام کنید.');
    if(($adminAction||$adminInput)&&!kzmIsManager())kzmStop('دسترسی ندارید.');
    if(!$cb&&($text===($buttonValues['cancel']??'')||$text===($buttonValues['back_to_main']??'')||preg_match('/^\/start\b/',$text)))return;
    try{
        if($renewAction) {
            setUser();
            if(preg_match('/^renewAccount(\d+)$/D',$data,$m))kzmSvcRenewMenu(kzmSvcClientOrder($m[1]));
            elseif(preg_match('/^rnSvcCat(\d+)_(\d+)_(\d+)$/D',$data,$m))kzmSvcRenewMenu(kzmSvcClientOrder($m[1]),false,$m[2],$m[3]);
            elseif(preg_match('/^rnSvcPlan(\d+)_(\d+)$/D',$data,$m)){$o=kzmSvcClientOrder($m[1]);kzmSvcInvoice($o,kzmSvcPlan($o,$m[2]));}
            exit;
        }
        if($cb&&$data==='searchUsersConfig') {
            setUser('searchUsersConfig');
            sendMessage('نام کامل یا بخشی از نام کانفیگ، UUID، لینک کانفیگ، لینک سابسکریپشن یا آیدی عددی صاحب سرویس را ارسال کنید.',$cancelKey,null);exit;
        }
        if($adminInput&&$step==='searchUsersConfig'){
            if(trim($text)==='')throw new DomainException('لطفاً عبارت متنی ارسال کنید.');
            $rows=kzmSvcSearch($text);
            if(!$rows){sendMessage('سرویسی با این مشخصات پیدا نشد. دوباره جستجو کنید.',$cancelKey,null);exit;}
            setUser();sendMessage('نتیجه جستجو:',$removeKeyboard,null);
            if(count($rows)===1){kzmSvcAdminDetails($rows[0]['id'],0,false);exit;}
            $keys=[];
            foreach(array_slice($rows,0,30) as $o)$keys[]=kzmSvcKey($o['remark'].' | '.$o['userid'],'userOrderDetails'.$o['id'].'_0');
            $keys[]=kzmSvcKey('جستجوی جدید','searchUsersConfig');$keys[]=kzmSvcKey('بازگشت','managePanel','danger');
            kzmSvcShow(count($rows)>30?'بیش از ۳۰ نتیجه؛ برای نتایج دقیق‌تر عبارت کامل‌تری وارد کنید.':'سرویس مورد نظر را انتخاب کنید:',$keys,false);exit;
        }
        if($cb&&preg_match('/^userOrderDetails(\d+)_(\d+)$/D',$data,$m)){
            setUser();kzmSvcAdminDetails($m[1],(int)$m[2]);exit;
        }
        if($cb&&preg_match('/^admSvcRenew(\d+)$/D',$data,$m)){setUser();kzmSvcRenewMenu(kzmSvcOrder($m[1]),true);exit;}
        if($cb&&preg_match('/^admSvcCat(\d+)_(\d+)_(\d+)$/D',$data,$m)){setUser();kzmSvcRenewMenu(kzmSvcOrder($m[1]),true,$m[2],$m[3]);exit;}
        if($cb&&preg_match('/^admSvcPlan(\d+)_(\d+)$/D',$data,$m)){kzmSvcAdminConfirm(kzmSvcOrder($m[1]),'R',$m[2]);exit;}
        if($cb&&preg_match('/^admSvc(Volume|Day)(\d+)$/D',$data,$m)){
            $o=kzmSvcOrder($m[2]);$action=$m[1]==='Volume'?'V':'D';
            setUser('admSvcInput'.$o['id'].'_'.$action);
            sendMessage($action==='V'?'حجم افزایشی را به گیگابایت (عدد صحیح مثبت) ارسال کنید.':'مدت افزایشی را به روز (عدد صحیح مثبت) ارسال کنید.',$cancelKey,null);exit;
        }
        if($adminInput&&preg_match('/^admSvcInput(\d+)_([VD])$/D',$step,$m)){
            $n=trim(strtr($text,['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']));
            if(!preg_match('/^[1-9][0-9]{0,5}$/D',$n)||(int)$n>($m[2]==='D'?3650:100000))throw new DomainException('عدد صحیح مثبت و معتبر ارسال کنید.');
            sendMessage('مقدار دریافت شد.',$removeKeyboard,null);
            kzmSvcAdminConfirm(kzmSvcOrder($m[1]),$m[2],(int)$n);exit;
        }
        if($cb&&preg_match('/^(?:admSvcDelete|delUserConfig|yesDeleteUserConfig)(\d+)$/D',$data,$m)){
            // Old buttons now require a fresh single-use confirmation too.
            $o=kzmSvcOrder($m[1]);if(kzmSvcServer($o)['type']==='marzban'){kzmSvcAdminConfirm($o,'X');exit;}return;
        }
        if($cb&&preg_match('/^(?:admSvcState|changeUserConfigState)(\d+)$/D',$data,$m)){
            $o=kzmSvcOrder($m[1]);if(kzmSvcServer($o)['type']==='marzban'){kzmSvcAdminConfirm($o,'S');exit;}return;
        }
        if($cb&&preg_match('/^admSvcDo(\d+)_([DVRXS])_(\d+)_([a-f0-9]{10})$/D',$data,$m)){
            kzmSvcAdminDo(kzmSvcOrder($m[1]),$m[2],(int)$m[3],$data);exit;
        }
        throw new DomainException('درخواست معتبر نیست.');
    }catch(DomainException $e){kzmStop($e->getMessage());}
    catch(Throwable $e){error_log('KZM service flow: '.$e->getMessage());kzmStop('عملیات کامل نشد. در صورت تغییر سرویس، قبل از تکرار، پنل مرزبان را بررسی کنید.');}
}
// === END KZM service search and flexible renewal ===

kzmRDispatch();
// KZM warning buttons: verify the current user owns the still-existing order
// before entering the existing renewal/increase flows. Old warning buttons
// are safe even after cleanup, and a forwarded callback cannot affect another user.
$warningAction=null;
if (preg_match('/^kzmWarn(Renew|Volume|Day|Details)([1-9][0-9]{0,18})$/D',(string)$data,$warnMatch)) {
    $warningAction=$warnMatch[1];
    $warnOrderId=$warnMatch[2];
    $warnPlanId=null;
} elseif (preg_match('/^(renewAccount|increaseAVolume|increaseADay)([1-9][0-9]{0,18})$/D',(string)$data,$warnMatch)) {
    $warningAction=['renewAccount'=>'Renew','increaseAVolume'=>'Volume','increaseADay'=>'Day'][$warnMatch[1]];
    $warnOrderId=$warnMatch[2];
    $warnPlanId=null;
} elseif (preg_match('/^(selectPlanDayIncrease|increaseVolumePlan)([1-9][0-9]{0,18})_([1-9][0-9]{0,18})$/D',(string)$data,$warnMatch)) {
    $warningAction=$warnMatch[1]==='selectPlanDayIncrease'?'Day':'Volume';
    $warnOrderId=$warnMatch[2];
    $warnPlanId=$warnMatch[3];
}
if ($warningAction!==null) {
    if (!isset($update->callback_query) || (string)$chat_id!==(string)$from_id || ($chat_type??'private')!=='private')
        kzmStop('لطفاً این گزینه را در گفتگوی خصوصی ربات باز کنید.');
    try {
        $s=kzmSql('SELECT id,userid,fileid,amount,agent_bought FROM orders_list WHERE id=? AND userid=? AND status=1','ss',$warnOrderId,(string)$from_id);
        $warnOrder=$s->get_result()->fetch_assoc();$s->close();
        if (!$warnOrder) kzmStop('این سرویس دیگر در لیست اکانت‌های شما موجود نیست.');
        if ($warningAction==='Details') {
            $details=getOrderDetailKeys($from_id,$warnOrderId);
            if (!$details) kzmStop('اطلاعات سرویس یافت نشد.');
            setUser();$userInfo['step']='none';
            $res=editText($message_id,$details['msg'],$details['keyboard'],'HTML');
            if (!($res->ok??false)) sendMessage($details['msg'],$details['keyboard'],'HTML');
            alert('اطلاعات سرویس');exit;
        }
        if (($botState['sellState']??'')!=='on' && !kzmIsManager()) kzmStop('فروش و تمدید موقتاً غیرفعال است.');
        $feature=['Renew'=>'renewAccountState','Volume'=>'increaseVolumeState','Day'=>'increaseTimeState'][$warningAction];
        if (($botState[$feature]??'')!=='on') kzmStop('این امکان در حال حاضر غیرفعال است.');
        if ((float)$warnOrder['amount']<=0 && empty($warnOrder['agent_bought'])) kzmStop('امکان خرید افزایشی برای این سرویس وجود ندارد.');
        if ($warnPlanId!==null) {
            $table=$warningAction==='Day'?'increase_day':'increase_plan';
            $s=kzmSql('SELECT id FROM '.$table.' WHERE id=?','s',$warnPlanId);
            $ok=$s->get_result()->num_rows===1;$s->close();
            if (!$ok) kzmStop('پلن انتخاب‌شده دیگر موجود نیست.');
        }
        // A service button is an explicit new action, never an old discount reply.
        setUser();$userInfo['step']='none';$text='';
        if (strpos($data,'kzmWarn')===0) {
            $data=['Renew'=>'renewAccount','Volume'=>'increaseAVolume','Day'=>'increaseADay'][$warningAction].$warnOrderId;
        }
    } catch (Throwable $e) { error_log('KZM warn callback: '.$e->getMessage()); kzmStop('اطلاعات این سرویس موقتاً در دسترس نیست.'); }
}


// === KZM simplified account naming (standard + custom single purchases) ===
function kzmNameStep($step) {
    $step=(string)$step;
    if(preg_match('/^enterAccountName([1-9][0-9]*)_([0-9]+)_(none|normal|one)(?::([a-f0-9]{12}))?$/D',$step,$m))
        return ['plan'=>(int)$m[1],'cat'=>(int)$m[2],'type'=>$m[3],'nonce'=>$m[4]??'','custom'=>false];
    if(preg_match('/^enterCustomPlanName([1-9][0-9]*)_([0-9]+)_([1-9][0-9]*)_([1-9][0-9]*)_(none|normal|one)(?::([a-f0-9]{12}))?$/D',$step,$m))
        return ['plan'=>(int)$m[1],'cat'=>(int)$m[2],'type'=>$m[5],'nonce'=>$m[6]??'','custom'=>true];
    return null;
}
function kzmNamePrompt($step,$error='') {
    // A nonce binds each Telegram button to the current purchase, not an old message.
    $base=explode(':',(string)$step,2)[0];
    $nonce=bin2hex(random_bytes(6));
    $state=$base.':'.$nonce;
    if(!kzmNameStep($state)) kzmStop('درخواست خرید معتبر نیست.');
    setUser($state);
    $msg=($error!==''?$error."\n\n":'')."✏️ یک نام برای اشتراک خود وارد کنید بین (۳ تا ۲۰ کاراکتر) و همه کاراکتر ها مجاز میباشد .\n\n"
        ."مثال: kazem0912\n\n"
        ."اگه حوصله نداری دکمه زیرو بزن 😅";
    sendMessage($msg,json_encode(['inline_keyboard'=>[
        [['text'=>'🎲 انتخاب نام تصادفی','callback_data'=>'buyRandomName:'.$nonce]],
        [['text'=>'انصراف از خرید','callback_data'=>'buyCancelName:'.$nonce]]
    ]],JSON_UNESCAPED_UNICODE),null);
}
function kzmNameNormalize($input) {
    $input=trim((string)$input);
    // Count Unicode characters before normalization; no silent truncation.
    if(!preg_match('/^.{3,20}$/usD',$input)) throw new DomainException('نام باید بین ۳ تا ۲۰ کاراکتر باشد.');
    // Preserve ASCII letter case, digits and underscore. Convert unsupported
    // punctuation/whitespace/non-Latin characters to compatible underscores.
    $name=preg_replace('/[^A-Za-z0-9_]/u','_',$input);
    if(!is_string($name)||!preg_match('/^[A-Za-z0-9_]{3,20}$/D',$name))
        throw new DomainException('نام قابل تبدیل نیست؛ لطفاً دوباره تلاش کنید.');
    // A name containing only symbols cannot identify a service meaningfully.
    return preg_match('/[A-Za-z0-9]/',$name)?$name:'';
}
function kzmNameRandom($uid) {
    // Exactly ten decimal digits, never starting with zero. No Telegram ID.
    return (string)random_int(1,9).str_pad((string)random_int(0,999999999),9,'0',STR_PAD_LEFT);
}
function kzmNameExists($name,$server) {
    $rows=kzmRRows('SELECT id FROM orders_list WHERE server_id=? AND remark=? LIMIT 1','is',(int)$server,$name);
    if($rows)return true;
    $rows=kzmRRows("SELECT p.id FROM pays p JOIN server_plans sp ON sp.id=p.plan_id WHERE p.type='BUY_SUB' AND sp.server_id=? AND p.description=? AND p.state IN ('pending','have_sent','sending_receipt','processing','review_required') LIMIT 1",'is',(int)$server,$name);
    return (bool)$rows;
}
function kzmNameAllocate($input,$uid,$server,$automatic=false) {
    $name=$automatic?'':kzmNameNormalize($input);
    if($name!==''&&!kzmNameExists($name,$server))return $name;
    // All automatically allocated names are ten digits, including duplicate
    // manual-name fallbacks. Check services and outstanding invoices.
    for($i=0;$i<8;$i++){
        $candidate=kzmNameRandom($uid);
        if(!kzmNameExists($candidate,$server))return $candidate;
    }
    throw new DomainException('انتخاب نام یکتا موقتاً ممکن نیست؛ دوباره تلاش کنید.');
}
function kzmNameClaim($step) {
    global $from_id;
    // Atomic single-use selection: parallel clicks cannot both consume a prompt.
    $s=kzmSql("UPDATE users SET step='none' WHERE userid=? AND step=?",'ss',(string)$from_id,(string)$step);
    $n=$s->affected_rows;$s->close();
    if($n!==1)kzmStop('این درخواست قبلاً پردازش شده یا منقضی شده است.');
}
function kzmNameDispatch() {
    global $update,$data,$text,$from_id,$chat_id,$chat_type,$userInfo,$botState,$buttonValues,$mainValues,$removeKeyboard;
    $callback=isset($update->callback_query);
    $step=(string)($userInfo['step']??'');
    $state=kzmNameStep($step);
    $isAction=$callback&&preg_match('/^buy(?:Random|Cancel)Name:/D',(string)$data);
    if(!$isAction&&($callback||!$state||!isset($update->message->text)))return false;
    if((string)$chat_id!==(string)$from_id||($chat_type??'private')!=='private')kzmStop('لطفاً در گفتگوی خصوصی ربات اقدام کنید.');
    if($isAction) {
        if(!preg_match('/^buy(Random|Cancel)Name:([a-f0-9]{12})$/D',$data,$m)||!$state||$state['nonce']===''||!hash_equals($state['nonce'],$m[2]))
            kzmStop('این گزینه منقضی شده است؛ لطفاً پلن را دوباره انتخاب کنید.');
        if($m[1]==='Cancel'){
            kzmNameClaim($step);delMessage();
            sendMessage($mainValues['waiting_message'],$removeKeyboard);
            sendMessage($mainValues['reached_main_menu'],getMainKeys());exit;
        }
    }elseif($text===($buttonValues['cancel']??'')||$text===($buttonValues['back_to_main']??'')||preg_match('/^\//D',trim($text))) {
        return false;
    }
    if(($botState['sellState']??'')!=='on'&&!kzmIsManager())kzmStop('فروش موقتاً غیرفعال است.');
    if($state['type']==='one'&&(int)($userInfo['is_agent']??0)!==1&&!kzmIsManager())kzmStop('این گزینه مخصوص همکاران است.');
    try{
        $p=kzmRRows('SELECT server_id FROM server_plans WHERE id=? AND catid=? AND active=1','ii',$state['plan'],$state['cat']);
        if(count($p)!==1)kzmStop('پلن فعال یافت نشد؛ لطفاً خرید را دوباره شروع کنید.');
        $given=$text;
        $name=kzmNameAllocate($given,$from_id,$p[0]['server_id'],$isAction);
    }catch(DomainException $e){
        // Reoffer the random button beside validation feedback.
        kzmNamePrompt($step,$e->getMessage());exit;
    }catch(Throwable $e){
        error_log('KZM name selection: '.$e->getMessage());kzmStop('انتخاب نام موقتاً ممکن نیست.');
    }
    kzmNameClaim($step);
    if($isAction){alert('نام تصادفی انتخاب شد.');delMessage();}
    // The existing purchase flow consumes the chosen name, same as a manual
    // reply. Do not treat the callback itself as a new plan-selection event.
    $text=$name;$data='';
    $GLOBALS['kzmNameChosen']=$name;
    sendMessage('✅ نام اشتراک: '.$name,$removeKeyboard,null);
    return true;
}
// === END KZM simplified account naming ===

kzmSvcDispatch();
$kzmNameAccepted=kzmNameDispatch();

if(preg_match('/^\/([Ss]tart)/', $text) or $text == $buttonValues['back_to_main'] or $data == 'mainMenu') {
    setUser();
    setUser("", "temp"); 
    if(isset($data) and $data == "mainMenu"){
        $res = editText($message_id, $mainValues['start_message'], getMainKeys());
        if(!$res->ok){
            sendMessage($mainValues['start_message'], getMainKeys());
        }
    }else{
        if($from_id != $admin && empty($userInfo['first_start'])){
            setUser('sent','first_start');
            $keys = json_encode(['inline_keyboard'=>[
                [['text'=>$buttonValues['send_message_to_user'],'callback_data'=>'sendMessageToUser' . $from_id]]
            ]]);
    
            sendMessage(str_replace(["FULLNAME", "USERNAME", "USERID"], ["<a href='tg://user?id=$from_id'>$first_name</a>", $username, $from_id], $mainValues['new_member_joined'])
                ,$keys, "html",$admin);
        }
        sendMessage($mainValues['start_message'],getMainKeys());
    }
}
if(preg_match('/^sendMessageToUser(\d+)/',$data,$match) && (kzmIsManager()) && $text != $buttonValues['cancel']){
    editText($message_id,'🔘|لطفا پیامت رو بفرست');
    setUser($data);
}
if(preg_match('/^sendMessageToUser(\d+)/',$userInfo['step'],$match) && (kzmIsManager()) && $text != $buttonValues['cancel']){
    sendMessage($text,null,null,$match[1]);
    sendMessage("پیامت به کاربر ارسال شد",$removeKeyboard);
    sendMessage($mainValues['reached_main_menu'],getAdminKeys());
    setUser();
}
if($data=='botReports' && (kzmIsManager())){
    editText($message_id, "آمار ربات در این لحظه",getBotReportKeys());
}
if($data=="adminsList" && kzmIsManager()){
    editText($message_id, "لیست ادمین ها",getAdminsKeys());
}
if(preg_match('/^delAdmin(\d+)/',$data,$match) && kzmIsManager()){
    $stmt = $connection->prepare("UPDATE `users` SET `isAdmin` = false WHERE `userid` = ?");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $stmt->close();
    
    editText($message_id, "لیست ادمین ها",getAdminsKeys());

}
if($data=="addNewAdmin" && kzmIsManager()){
    delMessage();
    sendMessage("🧑‍💻| کسی که میخوای ادمین کنی رو آیدی عددیشو بفرست ببینم:",$cancelKey);
    setUser($data);
}
if($userInfo['step'] == "addNewAdmin" && kzmIsManager() && $text != $buttonValues['cancel']){
    if(is_numeric($text)){
        $stmt = $connection->prepare("UPDATE `users` SET `isAdmin` = true WHERE `userid` = ?");
        $stmt->bind_param("i", $text);
        $stmt->execute();
        $stmt->close();
        
        sendMessage("✅ | 🥳 خب کاربر الان ادمین شد تبریک میگم",$removeKeyboard);
        setUser();
        
        sendMessage("لیست ادمین ها",getAdminsKeys());
    }else{
        sendMessage($mainValues['send_only_number']);
    }
}
if(($data=="botSettings" or preg_match("/^changeBot(\w+)/",$data,$match)) && (kzmIsManager())){
    if($data!="botSettings"){
        if($match[1] == "cartToCartAutoAcceptType") $newValue = ($botState[$match[1]]??"2") == "0"?"1":(($botState[$match[1]]??"2") == "1"?"2":0);
        else $newValue = ($botState[$match[1]]??"off")=="on"?"off":"on";
        setSettings($match[1], $newValue);
    }
    editText($message_id,$mainValues['change_bot_settings_message'],getBotSettingKeys());
}
if($data=="changeUpdateConfigLinkState" && (kzmIsManager())){
    $newValue = $botState['updateConnectionState']=="robot"?"site":"robot";
    setSettings('updateConnectionState', $newValue);
    editText($message_id,$mainValues['change_bot_settings_message'],getBotSettingKeys());
}
if(($data=="gateWays_Channels" or preg_match("/^changeGateWays(\w+)/",$data,$match)) && (kzmIsManager())){
    if($data!="gateWays_Channels"){
        $newValue = $botState[$match[1]]=="on"?"off":"on";
        setSettings($match[1], $newValue);
    }
    editText($message_id,$mainValues['change_bot_settings_message'],getGateWaysKeys());
}
if($data=="changeConfigRemarkType" && (kzmIsManager())){
    switch($botState['remark']){
        case "digits":
            $newValue = "manual";
            break;
        case "manual":
            $newValue = "idanddigits";
            break;
        default:
            $newValue = "digits";
            break;
    }
    setSettings('remark', $newValue);
    editText($message_id,$mainValues['change_bot_settings_message'],getBotSettingKeys());
}
if(preg_match('/^changePaymentKeys(\w+)/',$data,$match) && (kzmIsManager())){
    delMessage();
    switch($match[1]){
        case "nextpay":
            $gate = "کد جدید درگاه نکست پی";
            break;
        case "nowpayment":
            $gate = "کد جدید درگاه nowPayment";
            break;
        case "zarinpal":
            $gate = "کد جدید درگاه زرین پال";
            break;
        case "bankAccount":
            $gate = "شماره حساب جدید";
            break;
        case "holderName":
            $gate = "اسم دارنده حساب";
            break;
        case "tronwallet":
            $gate = "آدرس والت ترون";
            break;
    }
    sendMessage("🔘|لطفا $gate را وارد کنید", $cancelKey);
    setUser($data);
}
if(preg_match('/^changePaymentKeys(\w+)/',$userInfo['step'],$match) && $text != $buttonValues['cancel'] && (kzmIsManager())){

    $stmt = $connection->prepare("SELECT * FROM `setting` WHERE `type` = 'PAYMENT_KEYS'");
    $stmt->execute();
    $paymentInfo = $stmt->get_result();
    $stmt->close();
    $paymentKeys = json_decode($paymentInfo->fetch_assoc()['value'],true)??array();
    $paymentKeys[$match[1]] = $text;
    $paymentKeys = json_encode($paymentKeys);
    
    if($paymentInfo->num_rows > 0) $stmt = $connection->prepare("UPDATE `setting` SET `value` = ? WHERE `type` = 'PAYMENT_KEYS'");
    else $stmt = $connection->prepare("INSERT INTO `setting` (`type`, `value`) VALUES ('PAYMENT_KEYS', ?)");
    $stmt->bind_param("s", $paymentKeys);
    $stmt->execute(); 
    $stmt->close();
    

    sendMessage($mainValues['saved_successfuly'],$removeKeyboard);
    sendMessage($mainValues['change_bot_settings_message'],getGateWaysKeys());
    setUser();
}
if(($data == "agentsList" || preg_match('/^nextAgentList(\d+)/',$data,$match)) && (kzmIsManager())){
    $keys = getAgentsList($match[1]??0);
    if($keys != null) editText($message_id,$mainValues['agents_list'], $keys);
    else alert("نماینده ای یافت نشد");
}
if(preg_match('/^agentDetails(\d+)/',$data,$match) && (kzmIsManager())){
    $userDetail = bot('getChat',['chat_id'=>$match[1]])->result;
    $userUserName = $userDetail->username;
    $fullName = $userDetail->first_name . " " . $userDetail->last_name;

    editText($message_id,str_replace("AGENT-NAME", $fullName, $mainValues['agent_details']), getAgentDetails($match[1]));
}
if(preg_match('/^removeAgent(\d+)/',$data,$match) && (kzmIsManager())){
    $stmt = $connection->prepare("UPDATE `users` SET `is_agent` = 0 WHERE `userid` = ?");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $stmt->close();
    kzmRAuditSafe('remove_agent',(string)$match[1]);
    
    alert($mainValues['agent_deleted_successfuly']);
    $keys = getAgentsList();
    if($keys != null) editKeys($keys);
    else editKeys(json_encode(['inline_keyboard'=>[[['text'=>$buttonValues['back_button'],'callback_data'=>"managePanel"]]]]));
}
if(preg_match('/^agentPercentDetails(\d+)/',$data,$match) && (kzmIsManager())){
    $stmt = $connection->prepare("SELECT * FROM `users` WHERE `userid` = ?");
    $stmt->bind_param('i',$match[1]);
    $stmt->execute();
    $info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    $userName = $info['name'];
    editText($message_id, str_replace("AGENT-NAME", $userName, $mainValues['agent_discount_settings']), getAgentDiscounts($match[1]));
}
if(preg_match('/^addDiscount(Server|Plan)Agent(\d+)/',$data,$match) && (kzmIsManager())){
    $stmt = $connection->prepare("SELECT * FROM `users` WHERE `userid` = ?");
    $stmt->bind_param('i',$match[2]);
    $stmt->execute();
    $info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $userName = $info['name'];
    
    if($match[1] == "Plan"){
        $offset = 0;
        $limit = 20;
        
        $condition = array_values(array_keys(json_decode($info['discount_percent'],true)['plans']??array()));
        $condition = count($condition) > 0? "WHERE `id` NOT IN (" . implode(",", $condition) . ")":"";
        $stmt = $connection->prepare("SELECT * FROM `server_plans` $condition LIMIT ? OFFSET ?");
        $stmt->bind_param("ii", $limit, $offset);
        $stmt->execute();
        $list = $stmt->get_result();
        $stmt->close();
        
        if($list->num_rows > 0){
            $keys = array();
            while($row = $list->fetch_assoc()){
                $stmt = $connection->prepare("SELECT * FROM `server_categories` WHERE `id` = ?");
                $stmt->bind_param("i", $row['catid']);
                $stmt->execute();
                $catInfo = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                
                $keys[] = [['text'=>$row['title'] . " " . $catInfo['title'],'callback_data'=>"editAgentDiscountPlan" . $match[2] . "_" . $row['id']]];
            }
            
            if($list->num_rows >= $limit){
                $keys[] = [['text'=>"▶️",'callback_data'=>"nextAgentDiscountPlan" . $match[2] . "_" . ($offset + $limit)]];
            }
            $keys[] = [['text' => $buttonValues['back_button'], 'callback_data' => "agentPercentDetails" . $match[2]]];
            $keys = json_encode(['inline_keyboard'=>$keys]);
            
            editText($message_id,"لطفا سرور مورد نظر را برای افزودن تخفیف به نماینده $userName انتخاب کنید",$keys);
        }else alert("سروری باقی نمانده است");
    }else{
        $condition = array_values(array_keys(json_decode($info['discount_percent'],true)['servers']??array()));
        $condition = count($condition) > 0? "WHERE `id` NOT IN (" . implode(",", $condition) . ")":"";
        $stmt = $connection->prepare("SELECT * FROM `server_info` $condition");
        $stmt->execute();
        $list = $stmt->get_result();
        $stmt->close();
        
        if($list->num_rows > 0){
            $keys = array();
            while($row = $list->fetch_assoc()){
                $keys[] = [['text'=>$row['title'],'callback_data'=>"editAgentDiscountServer" . $match[2] . "_" . $row['id']]];
            }
            
            $keys[] = [['text' => $buttonValues['back_button'], 'callback_data' => "agentPercentDetails" . $match[2]]];
            $keys = json_encode(['inline_keyboard'=>$keys]);
            
            editText($message_id,"لطفا سرور مورد نظر را برای افزودن تخفیف به نماینده $userName انتخاب کنید",$keys);
        }else alert("سروری باقی نمانده است");
    }
}
if(preg_match('/^nextAgentDiscountPlan(?<agentId>\d+)_(?<offset>\d+)/',$data,$match) &&(kzmIsManager())){
    $stmt = $connection->prepare("SELECT * FROM `users` WHERE `userid` = ?");
    $stmt->bind_param('i',$match['agentId']);
    $stmt->execute();
    $info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $userName = $info['name'];
    
    $offset = $match['offset'];
    $limit = 20;
    
    $condition = array_values(array_keys(json_decode($info['discount_percent'],true)['plans']??array()));
    $condition = count($condition) > 0? "WHERE `id` NOT IN (" . implode(",", $condition) . ")":"";
    $stmt = $connection->prepare("SELECT * FROM `server_plans` $condition LIMIT ? OFFSET ?");
    $stmt->bind_param("ii", $limit, $offset);
    $stmt->execute();
    $list = $stmt->get_result();
    $stmt->close();
    
    if($list->num_rows > 0){
        $keys = array();
        while($row = $list->fetch_assoc()){
            $stmt = $connection->prepare("SELECT * FROM `server_categories` WHERE `id` = ?");
            $stmt->bind_param("i", $row['catid']);
            $stmt->execute();
            $catInfo = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            
            $keys[] = [['text'=>$row['title'] . " " . $catInfo['title'],'callback_data'=>"editAgentDiscountPlan" . $match['agentId'] . "_" . $row['id']]];
        }
        
        if($list->num_rows >= $limit && $offset == 0){
            $keys[] = [['text'=>"▶️",'callback_data'=>"nextAgentDiscountPlan" . $match['agentId'] . "_" . ($offset + $limit)]];
        }
        elseif($list->num_rows >= $limit && $offset != 0){
            $keys[] = [
                ['text'=>"◀️️",'callback_data'=>"nextAgentDiscountPlan" . $match['agentId'] . "_" . ($offset - $limit)],
                ['text'=>"▶️",'callback_data'=>"nextAgentDiscountPlan" . $match['agentId'] . "_" . ($offset + $limit)]
                ];
        }
        elseif($offset != 0){
            $keys[] = [
                ['text'=>"◀️️",'callback_data'=>"nextAgentDiscountPlan" . $match['agentId'] . "_" . ($offset - $limit)]
                ];
        }
        $keys[] = [['text' => $buttonValues['back_button'], 'callback_data' => "agentPercentDetails" . $match['agentId']]];
        $keys = json_encode(['inline_keyboard'=>$keys]);
        
        editText($message_id,"لطفا سرور مورد نظر را برای افزودن تخفیف به نماینده $userName انتخاب کنید",$keys);
    }else alert("سروری باقی نمانده است");
}
if(preg_match('/^removePercentOfAgent(?<type>Server|Plan)(?<agentId>\d+)_(?<serverId>\d+)/',$data,$match) && (kzmIsManager())){
    $stmt = $connection->prepare("SELECT * FROM `users` WHERE `userid` = ?");
    $stmt->bind_param('i',$match['agentId']);
    $stmt->execute();
    $info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    $discounts = json_decode($info['discount_percent'],true);
    if($match['type'] == "Server") unset($discounts['servers'][$match['serverId']]);
    elseif($match['type'] == "Plan") unset($discounts['plans'][$match['serverId']]);
    
    $discounts = json_encode($discounts,488);
    $stmt = $connection->prepare("UPDATE `users` SET `discount_percent` = ? WHERE `userid` = ?");
    $stmt->bind_param("si", $discounts, $match['agentId']);
    $stmt->execute();
    $stmt->close();
    
    alert('با موفقیت حذف شد');
    editText($message_id, str_replace("AGENT-NAME", $userName, $mainValues['agent_discount_settings']), getAgentDiscounts($match['agentId']));
}
if(preg_match('/^editAgentDiscount(Server|Plan|Normal)(\d+)_(.*)/',$data,$match) && (kzmIsManager())){
    delMessage();
    $rewardCfg=kzmRSettings();
    sendMessage('درصد تخفیف (۰ تا ۵۰). '.($rewardCfg['agent_club']?'حداقل پایه عمومی همکاری: '.$rewardCfg['agent_base'].'٪':'درصد اختصاصی شما بدون پاداش باشگاه اعمال می‌شود.'),$cancelKey);
    setUser($data);
}
if(preg_match('/^editAgentDiscount(Server|Plan|Normal)(\d+)_(.*)/',$userInfo['step'],$match) && (kzmIsManager()) && $text != $buttonValues['cancel']){
    if(preg_match('/^(?:[0-9]|[1-4][0-9]|50)$/D',(string)$text)){
        $stmt = $connection->prepare("SELECT * FROM `users` WHERE `userid` = ?");
        $stmt->bind_param('i',$match[2]);
        $stmt->execute();
        $info = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        
        $discountInfo = json_decode($info['discount_percent'],true);
        if($match[1] == "Server") $discountInfo['servers'][$match[3]] = $text;
        elseif($match[1] == "Plan") $discountInfo['plans'][$match[3]] = $text;
        elseif($match[1] == "Normal") $discountInfo['normal'] = $text;
        $text = json_encode($discountInfo);
        
        sendMessage($mainValues['saved_successfuly'],$removeKeyboard);
        
        $stmt = $connection->prepare("UPDATE `users` SET `discount_percent` = ? WHERE `userid` = ?");
        $stmt->bind_param("si", $text, $match[2]);
        $stmt->execute();
        $stmt->close();
        kzmRAuditSafe('agent_discount',(string)$match[2].' | '.$match[1].' | '.$match[3].' | '.(string)($match[1]==='Plan'?($discountInfo['plans'][$match[3]]??''):($match[1]==='Server'?($discountInfo['servers'][$match[3]]??''):($discountInfo['normal']??''))));
        sendMessage(str_replace("AGENT-NAME", $userName, $mainValues['agent_discount_settings']), getAgentDiscounts($match[2]));
        setUser();
    }else sendMessage($mainValues['send_only_number']);
}
if(preg_match('/^edit(RewaredTime|cartToCartAutoAcceptTime)/', $data, $match) && (kzmIsManager())){
    delMessage();
    if($match[1] == "RewaredTime") $txt = "🙃 | لطفا زمان تأخیر در ارسال گزارش رو به ساعت وارد کن\n\nنکته: هر n ساعت گزارش به ربات ارسال میشه! ";
    else $txt = "لطفا زمان مورد نظر را به دقیقه وارد کنید";
    
    sendMessage($txt,$cancelKey);
    setUser($data);
}
if($data=="userReports" && (kzmIsManager())){
    delMessage();
    sendMessage("🙃 | لطفا آیدی عددی کاربر رو وارد کن",$cancelKey);
    setUser($data);
}
if($userInfo['step'] == "userReports" && $text != $buttonValues['cancel'] && (kzmIsManager())){
    if(is_numeric($text)){
        sendMessage($mainValues['please_wait_message'],$removeKeyboard);
        $keys = getUserInfoKeys($text);
        if($keys != null){
            sendMessage("اطلاعات کاربر <a href='tg://user?id=$text'>$fullName</a>",$keys,"html");
            setUser();
        }else sendMessage("کاربری با این آیدی یافت نشد");
    }else{
        sendMessage("😡|لطفا فقط عدد ارسال کن");
    }
}
if($data=="inviteSetting" && (kzmIsManager())){
    $stmt = $connection->prepare("SELECT * FROM `setting` WHERE `type` = 'INVITE_BANNER_AMOUNT'");
    $stmt->execute();
    $inviteAmount = number_format($stmt->get_result()->fetch_assoc()['value']??0) . " تومان";
    $stmt->close();
    setUser();
    $keys = json_encode(['inline_keyboard'=>[
        [['text'=>"❗️بنر دعوت",'callback_data'=>"inviteBanner"]],
        [
            ['text'=>$inviteAmount,'callback_data'=>"editInviteAmount"],
            ['text'=>"مقدار پورسانت",'callback_data'=>"wizwizch"]
            ],
        [
            ['text'=>$buttonValues['back_button'],'callback_data'=>"botSettings"]
            ],
        ]]); 
    $res = editText($message_id,"✅ تنظیمات بازاریابی",$keys);
    if(!$res->ok){
        delMessage();
        sendMessage("✅ تنظیمات بازاریابی",$keys);
    }
} 
if($data=="inviteBanner" && (kzmIsManager())){
    $stmt = $connection->prepare("SELECT * FROM `setting` WHERE `type` = 'INVITE_BANNER_TEXT'");
    $stmt->execute();
    $inviteText = $stmt->get_result()->fetch_assoc()['value'];
    $inviteText = $inviteText != null?json_decode($inviteText,true):array('type'=>'text');
    $stmt->close();
    $keys = json_encode(['inline_keyboard'=>[
        [['text'=>"ویرایش",'callback_data'=>'editInviteBannerText']],
        [['text'=>$buttonValues['back_button'],'callback_data'=>'inviteSetting']]
        ]]);
    if($inviteText['type'] == "text"){
        editText($message_id,"بنر فعلی: \n" . $inviteText['text'],$keys);
    }else{
        delMessage();
        $res = sendPhoto($inviteText['file_id'], $inviteText['caption'], $keys,null);
        if(!$res->ok){
            sendMessage("تصویر فعلی یافت نشد، لطفا اقدام به ویرایش بنر کنید",$keys);
        }
    }
    setUser();
}
if($data=="editInviteBannerText" && (kzmIsManager())){
    delMessage();
    sendMessage("🤖 | لطفا بنر جدید را بفرستید از متن  LINK برای نمایش لینک دعوت استفاده کنید)",$cancelKey);
    setUser($data);
}
if($userInfo['step']=="editInviteBannerText" && (kzmIsManager()) && $text != $buttonValues['cancel']){
    $data = array();
    if(isset($update->message->photo)){
        $data['type'] = 'photo';
        $data['caption'] = $caption;
        $data['file_id'] = $fileid;
    }
    elseif(isset($update->message->text)){
        $data['type'] = 'text';
        $data['text'] = $text;
    }else{
        sendMessage("🥺 | بنر ارسال شده پشتیبانی نمی شود");
        exit();
    }
    
    $stmt = $connection->prepare("SELECT * FROM `setting` WHERE `type` = 'INVITE_BANNER_TEXT'");
    $stmt->execute();
    $checkExist = $stmt->get_result();
    $stmt->close();
    $data = json_encode($data);
    if($checkExist->num_rows > 0){
        $stmt = $connection->prepare("UPDATE `setting` SET `value` = ? WHERE `type` = 'INVITE_BANNER_TEXT'");
        $stmt->bind_param("s", $data);
        $stmt->execute();
        $checkExist = $stmt->get_result();
        $stmt->close();
    }else{
        $stmt = $connection->prepare("INSERT INTO `setting` (`value`, `type`) VALUES (?, 'INVITE_BANNER_TEXT')");
        $stmt->bind_param("s", $data);
        $stmt->execute();
        $checkExist = $stmt->get_result();
        $stmt->close();
    }
    
    sendMessage($mainValues['saved_successfuly'],$removeKeyboard);
    $keys = json_encode(['inline_keyboard'=>[
        [['text'=>"ویرایش",'callback_data'=>'editInviteBannerText']],
        [['text'=>$buttonValues['back_button'],'callback_data'=>'inviteSetting']]
        ]]);
    if(isset($update->message->text)){
        sendMessage("بنر فعلی: \n" . $text,$keys);
    }else{
        sendPhoto($fileid, $caption, $keys);
    }
    setUser();
}
if($data=="editInviteAmount" && (kzmIsManager())){
    delMessage();
    sendMessage("لطفا مبلغ پورسانت رو به تومان وارد کن",$cancelKey);
    setUser($data);
} 
if($userInfo['step'] == "editInviteAmount" && (kzmIsManager())){
    if(preg_match('/^[0-9]+$/D',trim((string)$text)) && kzmReferralAmount($text)!==null){
        $text=(string)kzmReferralAmount($text);
        $stmt = $connection->prepare("SELECT * FROM `setting` WHERE `type` = 'INVITE_BANNER_AMOUNT'");
        $stmt->execute();
        $checkExist = $stmt->get_result();
        $stmt->close();
        
        if($checkExist->num_rows > 0){
            $stmt = $connection->prepare("UPDATE `setting` SET `value` = ? WHERE `type` = 'INVITE_BANNER_AMOUNT'");
            $stmt->bind_param("s", $text);
            $stmt->execute();
            $checkExist = $stmt->get_result();
            $stmt->close();
        }else{
            $stmt = $connection->prepare("INSERT INTO `setting` (`value`, `type`) VALUES (?, 'INVITE_BANNER_AMOUNT')");
            $stmt->bind_param("s", $text);
            $stmt->execute();
            $checkExist = $stmt->get_result();
            $stmt->close();
        }
        sendMessage($mainValues['saved_successfuly'],$removeKeyboard);
        
        $keys = json_encode(['inline_keyboard'=>[
            [['text'=>"❗️بنر دعوت",'callback_data'=>"inviteBanner"]],
            [
                ['text'=>number_format($text) . " تومان",'callback_data'=>"editInviteAmount"],
                ['text'=>"مقدار پورسانت",'callback_data'=>"wizwizch"]
                ], 
            [
                ['text'=>$buttonValues['back_button'],'callback_data'=>"botSettings"]
                ],
            ]]); 
        sendMessage("✅ تنظیمات بازاریابی",$keys);
        setUser();
    }else sendMessage($mainValues['send_only_number']);
}
if(preg_match('/^edit(RewaredTime|cartToCartAutoAcceptTime)/', $userInfo['step'], $match) && (kzmIsManager()) && $text != $buttonValues['cancel']){
    if(!is_numeric($text)){
        sendMessage("لطفا عدد بفرستید");
        exit();
    }
    elseif($text <0 || ($match[1]==='cartToCartAutoAcceptTime' && (!preg_match('/^[0-9]+$/D',(string)$text) || (int)$text<1 || (int)$text>10080))){
        sendMessage("مقدار وارد شده معتبر نیست");
        exit();
    }
    
    setSettings(lcfirst($match[1]), $text);
    sendMessage($mainValues['change_bot_settings_message'],getBotSettingKeys());
    setUser();
    exit();
}
if($data=="inviteFriends"){
    $stmt = $connection->prepare("SELECT * FROM `setting` WHERE `type` = 'INVITE_BANNER_TEXT'");
    $stmt->execute();
    $inviteText = $stmt->get_result()->fetch_assoc()['value'];
    if($inviteText != null){
        delMessage();
        $inviteText = json_decode($inviteText,true);
    
        $stmt = $connection->prepare("SELECT * FROM `setting` WHERE `type` = 'INVITE_BANNER_AMOUNT'");
        $stmt->execute();
        $inviteAmount = number_format($stmt->get_result()->fetch_assoc()['value']??0) . " تومان";
        $stmt->close();
        
        $getBotInfo = json_decode(file_get_contents("https://api.telegram.org/bot" . $botToken . "/getMe"),true);
        $botId = $getBotInfo['result']['username'];
        
        $link = "t.me/$botId?start=" . $from_id;
        if($inviteText['type'] == "text"){
            $txt = str_replace('LINK',"<code>$link</code>",$inviteText['text']);
            $res = sendMessage($txt,null,"HTML");
        } 
        else{
            $txt = str_replace('LINK',"$link",$inviteText['caption']);
            $res = sendPhoto($inviteText['file_id'],$txt,null,"HTML");
        }
        $msgId = $res->result->message_id;
        sendMessage("با لینک بالا دوستاتو به ربات دعوت کن و با هر خرید $inviteAmount بدست بیار",json_encode(['inline_keyboard'=>[[['text'=>$buttonValues['back_to_main'],'callback_data'=>"mainMenu"]]]]),null,null,$msgId);
    }
    else alert("این قسمت غیر فعال است");
}
// KZM personal account: read-only, scoped to the current Telegram user.
function kzmProfileQuery($sql, $types, ...$args) {
    $stmt=null;
    try {
        $stmt=kzmSql($sql,$types,...$args);
        $result=$stmt->get_result();
        if (!$result) throw new RuntimeException('profile query returned no result');
        $rows=$result->fetch_all(MYSQLI_ASSOC);
        $result->free();
        return $rows;
    } catch (Throwable $e) {
        error_log('KZM profile query: '.$e->getMessage());
        return null;
    } finally {
        if ($stmt) $stmt->close();
    }
}
function kzmProfileEscape($value) {
    return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
}
function kzmProfileDate($timestamp, $format='Y/m/d H:i') {
    return is_numeric($timestamp) && (int)$timestamp>0
        ? kzmProfileEscape(jdate($format,(int)$timestamp))
        : 'ثبت نشده';
}
function kzmProfileMoney($amount) {
    return number_format((float)$amount).' تومان';
}
function kzmProfilePaymentType($type) {
    if ($type==='INCREASE_WALLET') return '💳 شارژ کیف پول';
    if ($type==='BUY_SUB') return '🛒 خرید سرویس';
    if ($type==='RENEW_ACCOUNT' || $type==='RENEW_SCONFIG') return '🔄 تمدید سرویس';
    if (strpos($type,'INCREASE_DAY_')===0) return '⏳ افزایش مدت';
    if (strpos($type,'INCREASE_VOLUME_')===0) return '📈 افزایش حجم';
    return '🧾 سفارش';
}
function kzmProfilePaymentState($state) {
    $states=[
        'approved'=>'🟢 تأیید شده',
        'paid'=>'🟢 پرداخت شده',
        'paid_with_wallet'=>'🟢 پرداخت با کیف پول',
        'pending'=>'🟡 در انتظار پرداخت',
        'have_sent'=>'🟠 رسید در انتظار بررسی',
        'sending_receipt'=>'🟠 در حال ارسال رسید',
        'processing'=>'🟠 در حال پردازش',
        'review_required'=>'⚠️ نیازمند بررسی؛ مجدد پرداخت نکنید',
        'declined'=>'🔴 رد یا لغو شده'
    ];
    return $states[$state]??'⚪ وضعیت نامشخص';
}
if ($data==='myInfo' || $data==='myProfileRefresh' || $data==='myProfilePayments') {
    // A profile contains a phone number and wallet data. Never print it in a group.
    if ((string)$chat_id!==(string)$from_id || ($chat_type??'private')!=='private') {
        alert('لطفاً حساب کاربری را در گفتگوی خصوصی ربات باز کنید.',true);
        exit;
    }
    if ($data==='myProfilePayments') {
        $rows=kzmProfileQuery("SELECT hash_id,type,price,state,request_date
            FROM pays WHERE user_id=? ORDER BY id DESC LIMIT 8",'s',(string)$from_id);
        $lines=['<b>🧾 سوابق پرداخت | KZM</b>','آخرین ۸ سفارش ثبت‌شده','━━━━━━━━━━━━━━'];
        if ($rows===null) {
            $lines[]='⚠️ دریافت سوابق پرداخت ممکن نشد. دوباره تلاش کنید.';
        } elseif (!$rows) {
            $lines[]='هنوز سفارشی در سوابق پرداخت شما ثبت نشده است.';
        } else {
            foreach ($rows as $row) {
                $lines[]='';
                $lines[]='<b>'.kzmProfilePaymentType((string)$row['type']).' | '.kzmProfileMoney($row['price']).'</b>';
                $lines[]=kzmProfilePaymentState((string)$row['state']);
                $lines[]='📅 زمان ثبت: '.kzmProfileDate($row['request_date']);
                if (!empty($row['hash_id'])) $lines[]='🔖 شناسه: <code>'.kzmProfileEscape($row['hash_id']).'</code>';
            }
        }
        $keys=json_encode(['inline_keyboard'=>[
            [['text'=>'🔄 بروزرسانی سوابق','callback_data'=>'myProfilePayments']],
            [['text'=>'🔙 بازگشت به حساب کاربری','callback_data'=>'myInfo']]
        ]],JSON_UNESCAPED_UNICODE);
    } else {
        $now=time();
        $soon=$now+3*86400;
        $uid=(string)$from_id;
        $serviceRows=kzmProfileQuery("SELECT COUNT(*) AS total,
            COALESCE(SUM(CASE WHEN status=1 AND expire_date>? THEN 1 ELSE 0 END),0) AS valid_count,
            COALESCE(SUM(CASE WHEN status=1 AND expire_date>0 AND expire_date<=? THEN 1 ELSE 0 END),0) AS expired_count,
            COALESCE(SUM(CASE WHEN status=1 AND expire_date>? AND expire_date<=? THEN 1 ELSE 0 END),0) AS soon_count,
            MIN(CASE WHEN status=1 AND expire_date>? THEN expire_date END) AS next_expiry
            FROM orders_list WHERE userid=?",'iiiiis',$now,$now,$now,$soon,$now,$uid);
        $services=$serviceRows[0]??null;
        $payRows=kzmProfileQuery("SELECT
            COALESCE(SUM(CASE WHEN state IN ('paid','approved','paid_with_wallet') AND type='BUY_SUB' THEN 1 ELSE 0 END),0) AS purchases,
            COALESCE(SUM(CASE WHEN state IN ('paid','approved','paid_with_wallet') AND type IN ('RENEW_ACCOUNT','RENEW_SCONFIG') THEN 1 ELSE 0 END),0) AS renewals,
            COALESCE(SUM(CASE WHEN state IN ('paid','approved','paid_with_wallet') AND type<>'INCREASE_WALLET' THEN price ELSE 0 END),0) AS service_spent,
            COALESCE(SUM(CASE WHEN state IN ('paid','approved') AND type='INCREASE_WALLET' THEN price ELSE 0 END),0) AS topups,
            COALESCE(SUM(CASE WHEN state IN ('have_sent','sending_receipt','processing','review_required') THEN 1 ELSE 0 END),0) AS processing_count
            FROM pays WHERE user_id=?",'s',$uid);
        $payments=$payRows[0]??null;
        $inviteRows=kzmProfileQuery('SELECT COUNT(*) AS total FROM users WHERE refered_by=? AND userid<>?','ss',$uid,$uid);
        $inviteCount=$inviteRows[0]['total']??null;

        $sender=$update->callback_query->from??null;
        $profileName=trim((string)($sender->first_name??'').' '.(string)($sender->last_name??''));
        if ($profileName==='') $profileName=(string)($userInfo['name']??'ثبت نشده');
        $profileUsername=trim((string)($sender->username??''));
        $profileUsername=$profileUsername!==''?'@'.$profileUsername:'تنظیم نشده';
        $phone=trim((string)($userInfo['phone']??''));
        $phone=$phone!==''?$phone:'ثبت نشده';
        $accountType=kzmIsManager()?'مدیریت':(!empty($userInfo['is_agent'])?'نماینده فروش':'کاربر عادی');
        $wallet=kzmProfileMoney($userInfo['wallet']??0);
        $lines=[
            '<b>👤 حساب کاربری | KZM</b>',
            '━━━━━━━━━━━━━━',
            '💰 <b>موجودی کیف پول: '.$wallet.'</b>',
            '',
            '<b>🪪 اطلاعات حساب</b>',
            '▫️ نام: '.kzmProfileEscape($profileName),
            '▫️ نام کاربری: '.kzmProfileEscape($profileUsername),
            '🆔 آیدی عددی: <code>'.kzmProfileEscape($uid).'</code>',
            '📱 شماره تماس: <code>'.kzmProfileEscape($phone).'</code>',
            '📅 تاریخ عضویت: '.kzmProfileDate($userInfo['date']??null,'Y/m/d'),
            '🏷 نوع حساب: '.$accountType,
            '',
            '<b>📦 وضعیت سرویس‌ها</b>'
        ];
        if ($services===null) {
            $lines[]='⚠️ آمار سرویس‌ها موقتاً در دسترس نیست.';
        } else {
            $lines[]='📋 سرویس‌های ثبت‌شده: <b>'.number_format((int)$services['total']).'</b>';
            $lines[]='🟢 دارای اعتبار زمانی: '.number_format((int)$services['valid_count']);
            $lines[]='🔴 منقضی (از نظر زمان): '.number_format((int)$services['expired_count']);
            $lines[]='🟠 انقضا در ۳ روز آینده: '.number_format((int)$services['soon_count']);
            $other=max(0,(int)$services['total']-(int)$services['valid_count']-(int)$services['expired_count']);
            if ($other>0) $lines[]='⚪ غیرفعال یا بدون تاریخ مشخص: '.number_format($other);
            if (!empty($services['next_expiry'])) $lines[]='⏰ نزدیک‌ترین انقضا: '.kzmProfileDate($services['next_expiry']);
        }
        $lines[]='';
        $lines[]='<b>📊 آمار مالی ثبت‌شده</b>';
        if ($payments===null) {
            $lines[]='⚠️ آمار مالی موقتاً در دسترس نیست.';
        } else {
            $lines[]='🛒 سفارش خرید موفق: '.number_format((int)$payments['purchases']);
            $lines[]='🔄 سفارش تمدید موفق: '.number_format((int)$payments['renewals']);
            $lines[]='💸 هزینه سرویس‌ها: <b>'.kzmProfileMoney($payments['service_spent']).'</b>';
            $lines[]='💳 شارژهای پرداختی کیف پول: '.kzmProfileMoney($payments['topups']);
            if ((int)$payments['processing_count']>0) $lines[]='⏳ سفارش در حال بررسی یا پردازش: '.number_format((int)$payments['processing_count']);
        }
        if ($inviteCount!==null || ($botState['testAccount']??'')==='on') {
            $lines[]='';
            $lines[]='<b>🎁 امکانات حساب</b>';
            if ($inviteCount!==null) $lines[]='👥 کاربران دعوت‌شده: '.number_format((int)$inviteCount);
            if (($botState['testAccount']??'')==='on') {
                $lines[]='🎟 سابقه دریافت اکانت رایگان: '.(empty($userInfo['freetrial'])?'ندارد':'دارد');
            }
        }
        $lines[]='━━━━━━━━━━━━━━';
        $lines[]='🕒 بروزرسانی: '.kzmProfileDate($now,'H:i:s');
        $rows=[
            [['text'=>'💰 شارژ کیف پول','callback_data'=>'increaseMyWallet'],['text'=>'💸 انتقال موجودی','callback_data'=>'transferMyWallet']],
            [['text'=>'🧾 سوابق پرداخت','callback_data'=>'myProfilePayments']]
        ];
        if (($botState['sellState']??'')==='on' || kzmIsManager()) {
            $rows[]=[
                ['text'=>'📦 سرویس‌های من','callback_data'=>!empty($userInfo['is_agent'])?'agentConfigsList':'mySubscriptions'],
                ['text'=>'🛒 خرید جدید','callback_data'=>'buySubscription']
            ];
        }
        $rows[]=[['text'=>'🎁 دعوت دوستان','callback_data'=>'inviteFriends'],['text'=>'💬 پشتیبانی','callback_data'=>'supportSection']];
        $rows[]=[['text'=>'🔄 بروزرسانی اطلاعات','callback_data'=>'myProfileRefresh']];
        $rows[]=[['text'=>'🔙 بازگشت به منوی اصلی','callback_data'=>'mainMenu']];
        $keys=json_encode(['inline_keyboard'=>$rows],JSON_UNESCAPED_UNICODE);
    }
    $profileMessage=implode("\n",$lines);
    $res=editText($message_id,$profileMessage,$keys,'HTML');
    if (!($res->ok??false) && strpos((string)($res->description??''),'message is not modified')===false) {
        $res=sendMessage($profileMessage,$keys,'HTML');
    }
    alert(($res->ok??false) || strpos((string)($res->description??''),'message is not modified')!==false
        ? 'اطلاعات به‌روز است.' : 'نمایش اطلاعات ناموفق بود، دوباره تلاش کنید.');
    exit;
}
if($data=="transferMyWallet"){
    if($userInfo['wallet'] > 0 ){
        delMessage();
        sendMessage("لطفا آیدی عددی کاربر مورد نظر رو وارد کن",$cancelKey);
        setUser($data);
    }else alert("موجودی حساب شما کم است");
}
if($userInfo['step'] =="transferMyWallet" && $text != $buttonValues['cancel']){
    if(is_numeric($text)){
        if($text != $from_id){
            $stmt= $connection->prepare("SELECT * FROM `users` WHERE `userid` = ?");
            $stmt->bind_param("i", $text);
            $stmt->execute();
            $checkExist = $stmt->get_result();
            $stmt->close();
            
            if($checkExist->num_rows > 0){
                setUser("tranfserUserAmount" . $text);
                sendMessage("لطفا مبلغ مورد نظر رو وارد کن");
            }else sendMessage("کاربری با این آیدی یافت نشد");
        }else sendMessage("میخای به خودت انتقال بدی ؟؟");
    }else sendMessage($mainValues['send_only_number']);
}
if(preg_match('/^tranfserUserAmount(\d+)/',$userInfo['step'],$match) && $text != $buttonValues['cancel']){
    if(is_numeric($text)){
        if($text > 0){
            if($userInfo['wallet'] >= $text){
                kzmWalletEvent($match[1],$text,'transfer');
                
                sendMessage("✅|مبلغ " . number_format($text) . " تومان به کیف پول شما توسط کاربر $from_id انتقال یافت",null,null,$match[1]);
                setUser();
                sendMessage("✅|مبلغ " . number_format($text) . " تومان به کیف پول کاربر مورد نظر شما انتقال یافت",$removeKeyboard);
                sendMessage("لطفا یکی از کلید های زیر را انتخاب کنید",getMainKeys());
            }else sendMessage("موجودی حساب شما کم است");
        }else sendMessage("لطفا عددی بزرگتر از صفر وارد کنید");
    }else sendMessage($mainValues['send_only_number']);
}
if($data=="increaseMyWallet"){
    delMessage();
    sendMessage("🙂 مقدار شارژ مورد نظر خود را به تومان وارد کن (بیشتر از 5000 تومان)",$cancelKey);
    setUser($data);
}
if($userInfo['step'] == "increaseMyWallet" && $text != $buttonValues['cancel']){
    if(!is_numeric($text)){
        sendMessage($mainValues['send_only_number']);
        exit();
    }
    elseif($text < 5000){
        sendMessage("لطفا مقداری بیشتر از 5000 وارد کن");
        exit();
    }
    sendMessage("🪄 لطفا صبور باشید ...",$removeKeyboard);
    $hash_id = RandomString();
    $stmt = $connection->prepare("DELETE FROM `pays` WHERE `user_id` = ? AND `type` = 'INCREASE_WALLET' AND `state` = 'pending' AND (`payid` IS NULL OR `payid` = '')");
    $stmt->bind_param("i", $from_id);
    $stmt->execute();
    $stmt->close();
    
    $time = time();
    $stmt = $connection->prepare("INSERT INTO `pays` (`hash_id`, `user_id`, `type`, `plan_id`, `volume`, `day`, `price`, `request_date`, `state`)
                                VALUES (?, ?, 'INCREASE_WALLET', '0', '0', '0', ?, ?, 'pending')");
    $stmt->bind_param("siii", $hash_id, $from_id, $text, $time);
    $stmt->execute();
    $stmt->close();
    
    
    $keyboard = array();
    if($botState['cartToCartState'] == "on") $keyboard[] = [['text' => $buttonValues['cart_to_cart'],  'callback_data' => "increaseWalletWithCartToCart" . $hash_id]];
    if($botState['nowPaymentWallet'] == "on") $keyboard[] = [['text' => $buttonValues['now_payment_gateway'],  'url' => $botUrl . "pay/?nowpayment&hash_id=" . $hash_id]];
    if($botState['zarinpal'] == "on") $keyboard[] = [['text' => $buttonValues['zarinpal_gateway'],  'url' => $botUrl . "pay/?zarinpal&hash_id=" . $hash_id]];
    if($botState['nextpay'] == "on") $keyboard[] = [['text' => $buttonValues['nextpay_gateway'],  'url' => $botUrl . "pay/?nextpay&hash_id=" . $hash_id]];
    if($botState['weSwapState'] == "on") $keyboard[] = [['text' => $buttonValues['weswap_gateway'],  'callback_data' => "payWithWeSwap" . $hash_id]];
    if($botState['tronWallet'] == "on") $keyboard[] = [['text' => $buttonValues['tron_gateway'],  'callback_data' => "payWithTronWallet" . $hash_id]];

    $keyboard[] = [['text'=>$buttonValues['cancel'], 'callback_data'=> "mainMenu"]];

    
	$keys = json_encode(['inline_keyboard'=>$keyboard]);
    sendMessage("اطلاعات شارژ:\nمبلغ ". number_format($text) . " تومان\n\nلطفا روش پرداخت را انتخاب کنید",$keys);
    setUser();
}
if(preg_match('/increaseWalletWithCartToCart(?<hashId>.*)/',$data, $match)) {
    $candidate=kzmPaymentRow($match[1]);
    if(!$candidate || (string)$candidate['user_id']!==(string)$from_id || $candidate['state']!=='pending') kzmStop('سفارش قابل پرداخت نیست.');
    if(!empty($candidate['payid'])) kzmStop('برای این سفارش قبلاً درگاه پرداخت ایجاد شده است.');

    $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
    $stmt->bind_param('s', $match['hashId']);
    $stmt->execute();
    $payInfo = $stmt->get_result();
    $stmt->close();
    if($payInfo->num_rows == 0){
        $text = "/start";
        $data = "";
        delMessage();
        goto GOTOSTART;
    }
    
    delMessage();  
    setUser($data);

    sendMessage(str_replace(["ACCOUNT-NUMBER", "HOLDER-NAME"],[$paymentKeys['bankAccount'],$paymentKeys['holderName']], $mainValues['increase_wallet_cart_to_cart']),$cancelKey, "HTML");
    exit;
}
if(preg_match('/increaseWalletWithCartToCart(.*)/',$userInfo['step'], $match) and $text != $buttonValues['cancel']){
    if(isset($update->message->photo)){
        setUser();
        $uid = $userInfo['userid'];
        $name = $userInfo['name'];
        $username = $userInfo['username'];
    
        $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
        $stmt->bind_param("s", $match[1]);
        $stmt->execute();
        $payInfo = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $price = number_format($payInfo['price']);

    



        $msg = str_replace(['PRICE', 'USERNAME', 'NAME', 'USER-ID'],[$price, $username, $name, $from_id], $mainValues['increase_wallet_request_message']);
        
        $keyboard = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $buttonValues['approve'], 'callback_data' => "approvePayment{$match[1]}"],
                    ['text' => $buttonValues['decline'], 'callback_data' => "decPayment{$match[1]}"]
                ]
            ]
        ]);
		$chatidd = receiptSupportId();
        $res = kzmReceiptSend($match[1],$fileid,$msg,$keyboard,$chatidd);
        setUser();
        sendMessage($mainValues['order_increase_sent'],$removeKeyboard);
        sendMessage($mainValues['reached_main_menu'],getMainKeys());
    }else{
        sendMessage($mainValues['please_send_only_image']);
    }
}
if(preg_match('/^approvePayment(.*)/',$data,$match) && receiptOperator()){
    kzmApproveWallet($match);
}
if(preg_match('/^decPayment(.*)/',$data,$match) && receiptOperator()){
    unset($markup[count($markup)-1]);
    $markup[] = [['text' => '❌', 'callback_data' => "dontsendanymore"]];
    $keys = json_encode(['inline_keyboard'=>array_values($markup)],488);
    file_put_contents("temp" . $from_id . ".txt", $keys);
    sendMessage("لطفا دلیل عدم تأیید افزایش موجودی را وارد کنید",$cancelKey);
    setUser("decPayment" . $message_id . "_" . $match[1]);
}
if(preg_match('/^decPayment(\d+)_(.*)/',$userInfo['step'],$match) && receiptOperator() && isset($update->message) && $text != $buttonValues['cancel'] && $text !== ''){
    $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
    $stmt->bind_param("s", $match[2]);
    $stmt->execute();
    $payInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    $price = $payInfo['price'];
    $userId = $payInfo['user_id'];
    
    kzmReceiptReject($match[2]);
    
    sendMessage("💔 افزایش موجودی شما به مبلغ "  . number_format($price) . " به دلیل زیر رد شد\n\n$text",null,null,$userId);


    editKeys(file_get_contents("temp" . $from_id . ".txt"), $match[1]);
    setUser();
    sendMessage('پیامت رو براش ارسال کردم ... 🤝',$removeKeyboard);
    unlink("temp" . $from_id . ".txt");
}
if($data=="increaseUserWallet" && (kzmIsManager())){
    delMessage();
    sendMessage($mainValues['send_user_id'],$cancelKey);
    setUser($data);
}
if($userInfo['step'] == "increaseUserWallet" && (kzmIsManager()) && $text != $buttonValues['cancel']){
    if(is_numeric($text)){
        $stmt = $connection->prepare("SELECT COUNT(*) AS total FROM `users` WHERE `userid` = ?");
        $stmt->bind_param("i", $text);
        $stmt->execute();
        $userCount = (int)$stmt->get_result()->fetch_assoc()['total'];
        $stmt->close();
        if($userCount > 0){
            setUser("increaseWalletUser" . $text);
            sendMessage($mainValues['enter_increase_amount']);
        }
        else{
            setUser();
            sendMessage($mainValues['user_not_found'], $removeKeyboard);
            sendMessage($mainValues['reached_main_menu'],getMainKeys());
        }
    }else{
        sendMessage($mainValues['send_only_number']);
    }
}
if(preg_match('/^increaseWalletUser(\d+)/',$userInfo['step'], $match) && $text != $buttonValues['cancel'] && (kzmIsManager())){
    if(is_numeric($text)){
        kzmWalletEvent($match[1],$text,'credit');
        ownerSaleReport($match[1],$text,'شارژ دستی کیف پول','مدیریت');
    
        sendMessage("✅ مبلغ " . number_format($text). " تومان به حساب شما اضافه شد",null,null,$match[1]);
        sendMessage("✅ مبلغ " . number_format($text) . " تومان به کیف پول کاربر مورد نظر اضافه شد",$removeKeyboard);
        sendMessage($mainValues['reached_main_menu'],getMainKeys());
        setUser();
    }else{
        sendMessage($mainValues['send_only_number']);
    }
}
if($data=="decreaseUserWallet" && (kzmIsManager())){
    delMessage();
    sendMessage($mainValues['send_user_id'],$cancelKey);
    setUser($data);
}
if($userInfo['step'] == "decreaseUserWallet" && (kzmIsManager()) && $text != $buttonValues['cancel']){
    if(is_numeric($text)){
        $stmt = $connection->prepare("SELECT COUNT(*) AS total FROM `users` WHERE `userid` = ?");
        $stmt->bind_param("i", $text);
        $stmt->execute();
        $userCount = (int)$stmt->get_result()->fetch_assoc()['total'];
        $stmt->close();
        if($userCount > 0){
            setUser("decreaseWalletUser" . $text);
            sendMessage($mainValues['enter_decrease_amount']);
        }
        else{
            setUser();
            sendMessage($mainValues['user_not_found'], $removeKeyboard);
            sendMessage($mainValues['reached_main_menu'],getMainKeys());
        }
    }else{
        sendMessage($mainValues['send_only_number']);
    }
}
if(preg_match('/^decreaseWalletUser(\d+)/',$userInfo['step'], $match) && $text != $buttonValues['cancel'] && (kzmIsManager())){
    if(is_numeric($text)){
        kzmWalletEvent($match[1],$text,'debit');
        ownerSaleReport($match[1],$text,'کسر دستی کیف پول','مدیریت');
    
        sendMessage(str_replace("AMOUNT", number_format($text), $mainValues['amount_decreased_from_your_wallet']),null,null,$match[1]);
        sendMessage(str_replace("AMOUNT", number_format($text), $mainValues['amount_decreased_from_user_wallet']),$removeKeyboard);
        sendMessage($mainValues['reached_main_menu'],getMainKeys());
        setUser();
    }else{
        sendMessage($mainValues['send_only_number']);
    }
}
if($data=="editRewardChannel" && (kzmIsManager())){
    delMessage();
    sendMessage("🤗|لطفا ربات رو در کانال ادمین کن و آیدی کانال رو بفرست",$cancelKey);
    setUser($data);
}
if($userInfo['step'] == "editRewardChannel" && (kzmIsManager()) && $text != $buttonValues['cancel']){
    $botId = json_decode(file_get_contents("https://api.telegram.org/bot$botToken/getme"))->result->id;
    $result = json_decode(file_get_contents("https://api.telegram.org/bot$botToken/getChatMember?chat_id=$text&user_id=$botId"));
    if($result->ok){
        if($result->result->status == "administrator"){
            setSettings('rewardChannel', $text);
            sendMessage($mainValues['change_bot_settings_message'],getGateWaysKeys());
            setUser();
            exit();
        }
    }
    sendMessage("😡|ای بابا ،ربات هنوز تو کانال عضو نشده، اول ربات رو تو کانال ادمین کن و آیدیش رو بفرست");
}
if($data=="editLockChannel" && (kzmIsManager())){
    delMessage();
    sendMessage("🤗|لطفا ربات رو در کانال ادمین کن و آیدی کانال رو بفرست",$cancelKey);
    setUser($data);
}
if($userInfo['step'] == "editLockChannel" && (kzmIsManager()) && $text != $buttonValues['cancel']){
    $botId = json_decode(file_get_contents("https://api.telegram.org/bot$botToken/getme"))->result->id;
    $result = json_decode(file_get_contents("https://api.telegram.org/bot$botToken/getChatMember?chat_id=$text&user_id=$botId"));
    if($result->ok){
        if($result->result->status == "administrator"){
            setSettings("lockChannel", $text);
            sendMessage($mainValues['change_bot_settings_message'],getGateWaysKeys());
            setUser();
            exit();
        }
    }
    sendMessage($mainValues['the_bot_in_not_admin']);
}
if(($data == "agentOneBuy" || $data=='buySubscription' || $data == "agentMuchBuy") && ($botState['sellState']=="on" || (kzmIsManager()))){
    if($botState['cartToCartState'] == "off" && $botState['walletState'] == "off"){
        alert($mainValues['selling_is_off']);
        exit();
    }
    if($data=="buySubscription") $buyType = "none";
    elseif($data=="agentOneBuy") $buyType = "one";
    elseif($data== "agentMuchBuy") $buyType = "much";
    
    $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `active`=1 and `state` = 1 and `ucount` > 0 ORDER BY `id` ASC");
    $stmt->execute();
    $respd = $stmt->get_result();
    $stmt->close();
    if($respd->num_rows==0){
        alert($mainValues['no_server_available']);
        exit;
    }
    $keyboard = [];
    while($cat = $respd->fetch_assoc()){
        $id = $cat['id'];
        $name = $cat['title'];
        $flag = $cat['flag'];
        $keyboard[] = ['text' => "$flag $name", 'callback_data' => "selectServer{$id}_{$buyType}"];
    }
    $keyboard = array_chunk($keyboard,1);
    $keyboard[] = [['text'=>$buttonValues['back_to_main'],'callback_data'=>"mainMenu"]];
    editText($message_id, $mainValues['buy_sub_select_location'], json_encode(['inline_keyboard'=>$keyboard]));
}
if($data=='createMultipleAccounts' && (kzmIsManager())){
    $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `active`=1 and `ucount` > 0 ORDER BY `id` ASC");
    $stmt->execute();
    $respd = $stmt->get_result();
    $stmt->close();
    if($respd->num_rows==0){
        sendMessage($mainValues['no_server_available']);
        exit;
    }
    $keyboard = [];
    while($cat = $respd->fetch_assoc()){
        $id = $cat['id'];
        $name = $cat['title'];
        $flag = $cat['flag'];
        $keyboard[] = ['text' => "$flag $name", 'callback_data' => "createAccServer$id"];
    }
    $keyboard[] = ['text'=>$buttonValues['back_to_main'],'callback_data'=>"managePanel"];
    $keyboard = array_chunk($keyboard,1);
    editText($message_id, $mainValues['buy_sub_select_location'], json_encode(['inline_keyboard'=>$keyboard]));
    

}
if(preg_match('/createAccServer(\d+)/',$data, $match) && (kzmIsManager()) ) {
    $sid = $match[1];
        
    $stmt = $connection->prepare("SELECT * FROM `server_categories` WHERE `parent`=0 order by `id` asc");
    $stmt->execute();
    $respd = $stmt->get_result();
    $stmt->close();
    if($respd->num_rows == 0){
        alert("هیچ دسته بندی برای این سرور وجود ندارد");
    }else{
        
        $keyboard = [];
        while ($file = $respd->fetch_assoc()){
            $id = $file['id'];
            $name = $file['title'];
            $stmt = $connection->prepare("SELECT COUNT(*) AS total FROM `server_plans` WHERE `server_id`=? and `catid`=? and `active`=1");
            $stmt->bind_param("ii", $sid, $id);
            $stmt->execute();
            $rowcount = (int)$stmt->get_result()->fetch_assoc()['total']; 
            $stmt->close();
            if($rowcount>0) $keyboard[] = ['text' => "$name", 'callback_data' => "createAccCategory{$id}_{$sid}"];
        }
        if(empty($keyboard)){
            alert("هیچ دسته بندی برای این سرور وجود ندارد");exit;
        }
        alert("♻️ | دریافت دسته بندی ...");
        $keyboard[] = ['text' => $buttonValues['back_to_main'], 'callback_data' => "createMultipleAccounts"];
        $keyboard = array_chunk($keyboard,1);
        editText($message_id, "2️⃣ مرحله دو:

دسته بندی مورد نظرت رو انتخاب کن 🤭", json_encode(['inline_keyboard'=>$keyboard]));
    }

}
if(preg_match('/createAccCategory(\d+)_(\d+)/',$data,$match) && (kzmIsManager())) {
    $call_id = $match[1];
    $sid = $match[2];
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `server_id`=? and `catid`=? and `active`=1 order by `id` asc");
    $stmt->bind_param("ii", $sid, $call_id);
    $stmt->execute();
    $respd = $stmt->get_result();
    $stmt->close();
    if($respd->num_rows==0){
        alert("💡پلنی در این دسته بندی وجود ندارد ");
    }else{
        alert("📍در حال دریافت لیست پلن ها");
        $keyboard = [];
        while($file = $respd->fetch_assoc()){
            $id = $file['id'];
            $name = $file['title'];
            $keyboard[] = ['text' => "$name", 'callback_data' => "createAccPlan{$id}"];
        }
        $keyboard[] = ['text' => $buttonValues['back_to_main'], 'callback_data' => "createAccServer$sid"];
        $keyboard = array_chunk($keyboard,1);
        editText($message_id, "3️⃣ مرحله سه:

یکی از پلن هارو انتخاب کن و برو برای پرداختش 🤲 🕋", json_encode(['inline_keyboard'=>$keyboard]));
    }

}
if(preg_match('/^createAccPlan(\d+)/',$data,$match) && $text != $buttonValues['cancel'] && (kzmIsManager())){
    delMessage();
    sendMessage("❗️لطفا مدت زمان اکانت را به ( روز ) وارد کن:",$cancelKey);
    setUser('createAccDate' . $match[1]);
}
if(preg_match('/^createAccDate(\d+)/',$userInfo['step'],$match) && $text != $buttonValues['cancel'] && (kzmIsManager())){
    if(is_numeric($text)){
        if($text >0){
            sendMessage("❕حجم اکانت ها رو به گیگابایت ( GB ) وارد کن:");
            setUser('createAccVolume' . $match[1] . "_" . $text);
        }else{
            sendMessage("عدد باید بیشتر از 0 باشه");
        }
    }else{
        sendMessage('😡 | مگه نمیگم فقط عدد بفرس نمیفهمی؟ یا خودتو زدی به نفهمی؟');
    }
}
if(preg_match('/^createAccVolume(\d+)_(\d+)/',$userInfo['step'],$match) && $text != $buttonValues['cancel'] && (kzmIsManager())){
    if(!is_numeric($text)){
        sendMessage($mainValues['send_only_number']);
        exit();
    }elseif($text <=0){
        sendMessage("مقداری بزرگتر از 0 وارد کن");
        exit();
    }
    sendMessage($mainValues['enter_account_amount']);
    setUser("createAccAmount" . $match[1] . "_" . $match[2] . "_" . $text);
}
if(preg_match('/^createAccAmount(\d+)_(\d+)_(\d+)/',$userInfo['step'], $match) && $text != $buttonValues['cancel'] && (kzmIsManager())){
    if(!is_numeric($text)){
        sendMessage($mainValues['send_only_number']);
        exit();
    }elseif($text <=0){
        sendMessage("مقداری بزرگتر از 0 وارد کن");
        exit();
    }
    $uid = $from_id;
    $fid = $match[1];
    $acctxt = '';
    
    
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?");
    $stmt->bind_param("i", $fid);
    $stmt->execute();
    $file_detail = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $days = $match[2];
    $date = time();
    $expire_microdate = floor(microtime(true) * 1000) + (864000 * $days * 100);
    $expire_date = $date + (86400 * $days);
    $type = $file_detail['type'];
    $volume = $match[3];
    $protocol = $file_detail['protocol'];
    $price = $file_detail['price'];
    $rahgozar = $file_detail['rahgozar'];
    $customPath = $file_detail['custom_path'];
    $customPort = $file_detail['custom_port'];
    $customSni = $file_detail['custom_sni'];
    
    
    
    $server_id = $file_detail['server_id'];
    $netType = $file_detail['type'];
    $acount = $file_detail['acount'];
    $inbound_id = $file_detail['inbound_id'];
    $limitip = $file_detail['limitip'];


    if($acount == 0 and $inbound_id != 0){
        alert($mainValues['out_of_connection_capacity']);
        exit;
    }
    if($inbound_id == 0) {
        $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
        $stmt->bind_param("i", $server_id);
        $stmt->execute();
        $server_info = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if($server_info['ucount'] <= 0) {
            alert($mainValues['out_of_server_capacity']);
            exit;
        }
    }else{
        if($acount < $text) {
            sendMessage(str_replace("AMOUNT", $acount, $mainValues['can_create_specific_account']));
            exit();
        }
    }

    $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $serverInfo = $stmt->get_result()->fetch_assoc();
    $srv_remark = $serverInfo['remark'];
    $stmt->close();
    $savedinfo = file_get_contents('settings/temp.txt');
    $savedinfo = explode('-',$savedinfo);
    $port = $savedinfo[0];
    $last_num = $savedinfo[1];
    include 'phpqrcode/qrlib.php';
    $ecc = 'L';
    $pixel_Size = 11;
    $frame_Size = 0;
    
    $stmt = $connection->prepare("SELECT * FROM `server_config` WHERE `id`=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $serverConfig = $stmt->get_result()->fetch_assoc();
    $serverType = $serverConfig['type'];
    $portType = $serverConfig['port_type'];
    $panelUrl = $serverConfig['panel_url'];
    $stmt->close();


	$stmt = $connection->prepare("INSERT INTO `orders_list` 
	    (`userid`, `token`, `transid`, `fileid`, `server_id`, `inbound_id`, `remark`, `uuid`, `protocol`, `expire_date`, `link`, `amount`, `status`, `date`, `notif`, `rahgozar`)
	    VALUES (?, ?, '', ?, ?, ?, ?, ?, ?, ?, ?, ?,1, ?, 0, ?);");
    define('IMAGE_WIDTH',540);
    define('IMAGE_HEIGHT',540);
    for($i = 1; $i<= $text; $i++){
        $uniqid = generateRandomString(42,$protocol); 
        if($portType == "auto"){
            $port++;
        }else{
            $port = rand(1111,65000);
        }
        $last_num++;
        
        if($botState['remark'] == "digits"){
            $rnd = rand(10000,99999);
            $remark = "{$srv_remark}-{$rnd}";
        }else{
            $rnd = rand(1111,99999);
            $remark = "{$srv_remark}-{$from_id}-{$rnd}";
        }
    
        if($inbound_id == 0){                    
            if($serverType == "marzban"){
                $response = addMarzbanUser($server_id, $remark, $volume, $days, $fid);
                if(!$response->success){
                    if($response->msg == "User already exists"){
                        $remark .= rand(1111,99999);
                        $response = addMarzbanUser($server_id, $remark, $volume, $days, $fid);
                    }
                }
            }
            else{
                $response = addUser($server_id, $uniqid, $protocol, $port, $expire_microdate, $remark, $volume, $netType, 'none', $rahgozar, $fid); 
                
                if(!$response->success){
                    if(strstr($response->msg, "Duplicate email")) $remark .= RandomString();
                    elseif(strstr($response->msg, "Port already exists")) $port = rand(1111,65000);
    
                    $response = addUser($server_id, $uniqid, $protocol, $port, $expire_microdate, $remark, $volume, $netType, 'none', $rahgozar, $fid); 
                }
            }
        }else {
            $response = addInboundAccount($server_id, $uniqid, $inbound_id, $expire_microdate, $remark, $volume, $limitip, null, $fid); 
            if(!$response->success){
                if(strstr($response->msg, "Duplicate email")) $remark .= RandomString();
                
                $response = addInboundAccount($server_id, $uniqid, $inbound_id, $expire_microdate, $remark, $volume, $limitip, null, $fid); 
            }
        }
        
        if(is_null($response)){
            sendMessage('❌ اتصال به سرور برقرار نیست لطفا به پشتیبان اطلاع دهید.');
            break;
        }
    	if($response == "inbound not Found"){
            sendMessage("❌ | 🥺 سطر (inbound) با آیدی $inbound_id تو این سرور وجود نداره ، مدیر رو در جریان بزار ...");
            break;
    	}
    	if(!$response->success){
            sendMessage('');
            sendMessage("خطای سرور {$serverInfo['title']}:\n\n" . ($response->msg), null, null, $admin);
            break;
        }
    
        if($serverType == "marzban"){
            $uniqid = $token = str_replace("/sub/", "", $response->sub_link);
            $subLink = $botState['subLinkState'] == "on"?$panelUrl . $response->sub_link:"";
            $vraylink = [$subLink];
            $vray_link = json_encode($response->vray_links);
        }
        else{
            $token = RandomString(30);
            $vraylink = getConnectionLink($server_id, $uniqid, $protocol, $remark, $port, $netType, $inbound_id, $rahgozar, $customPath, $customPort, $customSni);
            $subLink = $botState['subLinkState']=="on"?$botUrl . "settings/subLink.php?token=" . $token:"";
            $vray_link = json_encode($vraylink);
        }
        foreach($vraylink as $link){
            $acc_text = "
    
        🔮 $remark \n " . ($botState['configLinkState'] != "off" && $serverType != "marzban"?"<code>$link</code>":"");
            if($botState['subLinkState'] == "on") $acc_text .= 
            " \n🌐 subscription : <code>$subLink</code>";
        
            $file = RandomString() .".png";
            
            QRcode::png($link, $file, $ecc, $pixel_Size, $frame_Size);
        	addBorderImage($file);
        	
        	
        	$backgroundImage = imagecreatefromjpeg("settings/QRCode.jpg");
            $qrImage = imagecreatefrompng($file);
            
            $qrSize = array('width' => imagesx($qrImage), 'height' => imagesy($qrImage));
            imagecopy($backgroundImage, $qrImage, 300, 300 , 0, 0, $qrSize['width'], $qrSize['height']);
            imagepng($backgroundImage, $file);
            imagedestroy($backgroundImage);
            imagedestroy($qrImage);


        	sendPhoto($botUrl . $file, $acc_text,json_encode(['inline_keyboard'=>[[['text'=>$buttonValues['back_to_main'],'callback_data'=>"mainMenu"]]]]),"HTML", $uid);
            unlink($file);
        }
        $stmt->bind_param("ssiiisssisiii", $uid, $token, $fid, $server_id, $inbound_id, $remark, $uniqid, $protocol, $expire_date, $vray_link, $price, $date, $rahgozar);
        $stmt->execute();
    }
    $stmt->close();
    if($portType == "auto"){
        file_put_contents('settings/temp.txt',$port.'-'.$last_num);
    }
    if($inbound_id == 0) {
        $stmt = $connection->prepare("UPDATE `server_info` SET `ucount` = `ucount` - 1 WHERE `id`=?");
        $stmt->bind_param("i", $server_id);
        $stmt->execute();
        $stmt->close();
    }else{
        $stmt = $connection->prepare("UPDATE `server_plans` SET `acount` = `acount` - ? WHERE id=?");
        $stmt->bind_param("ii", $text, $fid);
        $stmt->execute();
        $stmt->close();
    }
    sendMessage("☑️|❤️ اکانت های جدید با موفقیت ساخته شد",getMainKeys());
    setUser();
}
if(preg_match('/payWithTronWallet(.*)/',$data,$match)) {
    $candidate=kzmPaymentRow($match[1]);
    if(!$candidate || (string)$candidate['user_id']!==(string)$from_id || $candidate['state']!=='pending') kzmStop('سفارش قابل پرداخت نیست.');
    if(!empty($candidate['payid'])) kzmStop('برای این سفارش قبلاً درگاه پرداخت ایجاد شده است.');

    $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
    $stmt->bind_param("s", $match[1]);
    $stmt->execute();
    $payInfo = $stmt->get_result();
    $stmt->close();

    if($payInfo->num_rows == 0){
        $text = "/start";
        $data = "";
        delMessage();
        goto GOTOSTART;
    }
    $payInfo = $payInfo->fetch_assoc();

    $fid = $payInfo['plan_id'];
    $type = $payInfo['type'];
    
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?");
    $stmt->bind_param("i", $fid);
    $stmt->execute();
    $file_detail = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    $server_id = $file_detail['server_id'];
    $acount = $file_detail['acount'];
    $inbound_id = $file_detail['inbound_id'];

    if($type != "INCREASE_WALLET" && $type != "RENEW_ACCOUNT"){
        if($acount <= 0 and $inbound_id != 0){
            alert($mainValues['out_of_connection_capacity']);
            exit;
        }
        if($inbound_id == 0) {
            $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
            $stmt->bind_param("i", $server_id);
            $stmt->execute();
            $server_info = $stmt->get_result()->fetch_assoc();
            $stmt->close();
    
            if($server_info['ucount'] <= 0) {
                alert($mainValues['out_of_server_capacity']);
                exit; 
            }
        }else{
            if($acount <= 0){
                alert($mainValues['out_of_server_capacity']);
                exit();
            }
        }
    }
    
    if($type == "RENEW_ACCOUNT"){
        $oid = $payInfo['plan_id'];
        
        $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
        $stmt->bind_param("i", $oid);
        $stmt->execute();
        $order = $stmt->get_result();
        $stmt->close();
        if($order->num_rows == 0){
            delMessage();
            sendMessage($mainValues['config_not_found'], getMainKeys());
            exit();
        }

    }
    
    delMessage();
    
    $price = $payInfo['price'];
    $priceInTrx = round($price / $botState['TRXRate'],2);
    
    $stmt = $connection->prepare("UPDATE `pays` SET `tron_price` = ? WHERE `hash_id` = ?");
    $stmt->bind_param("ds", $priceInTrx, $match[1]);
    $stmt->execute();
    $stmt->close();
    
    sendMessage(str_replace(["AMOUNT", "TRON-WALLET"], [$priceInTrx, $paymentKeys['tronwallet']], $mainValues['pay_with_tron_wallet']), $cancelKey, "html");
    setUser($data);
}
if(preg_match('/^payWithTronWallet(.*)/',$userInfo['step'], $match) && $text != $buttonValues['cancel']){
    $p=kzmPaymentRow($match[1]);
    if(!$p || (string)$p['user_id']!==(string)$from_id || $p['state']!=='pending' || !empty($p['payid'])) kzmStop('سفارش قابل پرداخت نیست.');
    if(!preg_match('/^[0-9a-f]{64}$/i',$text)){
        sendMessage($mainValues['incorrect_tax_id']);
        exit(); 
    }else{
        $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `payid` = ?");
        $stmt->bind_param("s", $text);
        $stmt->execute();
        $checkExist = $stmt->get_result();
        $stmt->close();
        
        if($checkExist->num_rows == 0){
            $stmt = $connection->prepare("UPDATE `pays` SET `payid` = ?, `state` = '0' WHERE `hash_id` = ? AND `state`='pending' AND (`payid` IS NULL OR `payid`='')");
            $stmt->bind_param("ss", $text, $match[1]);
            $stmt->execute();$changed=$stmt->affected_rows;
            $stmt->close();
            if($changed!==1) kzmStop("سفارش قبلاً پردازش شده است.");
            
            sendMessage($mainValues['in_review_tax_id'], $removeKeyboard);
            setUser();
            sendMessage($mainValues['reached_main_menu'],getMainKeys());
        }else sendMessage($mainValues['used_tax_id']);
    }

}
if(preg_match('/payWithWeSwap(.*)/',$data,$match)) {
    $candidate=kzmPaymentRow($match[1]);
    if(!$candidate || (string)$candidate['user_id']!==(string)$from_id || $candidate['state']!=='pending' || !empty($candidate['payid'])) kzmStop('سفارش قابل پرداخت نیست.');

    $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
    $stmt->bind_param("s", $match[1]);
    $stmt->execute();
    $payInfo = $stmt->get_result();
    $stmt->close();

    if($payInfo->num_rows == 0){
        $text = "/start";
        $data = "";
        delMessage();
        goto GOTOSTART;
    }
    $payInfo = $payInfo->fetch_assoc();

    $fid = $payInfo['plan_id'];
    $type = $payInfo['type'];
    
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?");
    $stmt->bind_param("i", $fid);
    $stmt->execute();
    $file_detail = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    $server_id = $file_detail['server_id'];
    $acount = $file_detail['acount'];
    $inbound_id = $file_detail['inbound_id'];

    if($type != "INCREASE_WALLET" && $type != "RENEW_ACCOUNT"){
        if($acount <= 0 and $inbound_id != 0){
            alert($mainValues['out_of_connection_capacity']);
            exit;
        }
        if($inbound_id == 0) {
            $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
            $stmt->bind_param("i", $server_id);
            $stmt->execute();
            $server_info = $stmt->get_result()->fetch_assoc();
            $stmt->close();
    
            if($server_info['ucount'] <= 0) {
                alert($mainValues['out_of_server_capacity']);
                exit; 
            }
        }else{
            if($acount <= 0){
                alert($mainValues['out_of_server_capacity']);
                exit();
            }
        }
    }
    
    if($type == "RENEW_ACCOUNT"){
        $oid = $payInfo['plan_id'];
        
        $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
        $stmt->bind_param("i", $oid);
        $stmt->execute();
        $order = $stmt->get_result();
        $stmt->close();
        if($order->num_rows == 0){
            delMessage();
            sendMessage($mainValues['config_not_found'], getMainKeys());
            exit();
        }

    }
    
    delMessage();
    sendMessage($mainValues['please_wait_message'],$removeKeyboard);
    
    
    $price = $payInfo['price'];
    $priceInUSD = round($price / $botState['USDRate'],2);
    $priceInTrx = round($price / $botState['TRXRate'],2);
    $pay = NOWPayments('POST', 'payment', [
        'price_amount' => $priceInUSD,
        'price_currency' => 'usd',
        'pay_currency' => 'trx'
    ]);
    if(isset($pay->pay_address)){
        $payAddress = $pay->pay_address;
        
        $payId = $pay->payment_id;
        
        $stmt = $connection->prepare("UPDATE `pays` SET `payid` = ? WHERE `hash_id` = ? AND `state`='pending' AND (`payid` IS NULL OR `payid`='')");
        $stmt->bind_param("ss", $payId, $match[1]);
        $stmt->execute();$changed=$stmt->affected_rows;
        $stmt->close();
        if($changed!==1) kzmStop("این سفارش هم‌زمان در حال پردازش است.");
        
        $keys = json_encode(['inline_keyboard'=>[
            [['text'=>"پرداخت با درگاه ارزی ریالی",'url'=>"https://changeto.technology/quick?amount=$priceInTrx&currency=TRX&address=$payAddress"]],
            [['text'=>"پرداخت کردم ✅",'callback_data'=>"havePaiedWeSwap" . $match[1]]]
            ]]);
sendMessage("
✅ لینک پرداخت با موفقیت ایجاد شد

💰مبلغ : " . $priceInTrx . " ترون

✔️ بعد از پرداخت حدود 1 الی 15 دقیقه صبر کنید تا پرداخت به صورت کامل انجام شود سپس روی پرداخت کردم کلیک کنید
⁮⁮ ⁮⁮
",$keys);
    }else{
        if($pay->statusCode == 400){
            sendMessage("مقدار انتخاب شده کمتر از حد مجاز است");
        }else{
            sendMessage("مشکلی رخ داده است، لطفا به پشتیبانی اطلاع بدهید");
        }
        sendMessage("لطفا یکی از کلید های زیر را انتخاب کنید",getMainKeys());
    }
}
if(preg_match('/^havePaiedWeSwap(.+)$/D',$data,$match)) {
    $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
    $stmt->bind_param("s", $match[1]);
    $stmt->execute();
    $payInfo = $stmt->get_result();
    $stmt->close();

    if($payInfo->num_rows == 0){
        $text = "/start";
        $data = "";
        delMessage();
        goto GOTOSTART;
    }
    $payInfo = $payInfo->fetch_assoc();
    if ((string)$payInfo['user_id'] !== (string)$from_id) kzmStop('دسترسی ندارید.');

    if($payInfo['state'] == "pending"){
    $payid = $payInfo['payid'];
    $payType = $payInfo['type'];
    $price = $payInfo['price'];

    $request_json = NOWPayments('GET', 'payment', $payid);
    if($request_json->payment_status == 'finished' or $request_json->payment_status == 'confirmed' or $request_json->payment_status == 'sending'){
    $payInfo = kzmPaymentClaim($match[1], 'gateway', '/^(?:INCREASE_WALLET|BUY_SUB|RENEW_ACCOUNT|RENEW_SCONFIG|INCREASE_(?:DAY|VOLUME)_[0-9]+_[0-9]+)$/D');
        
    if($payType == "INCREASE_WALLET"){
        kzmCreditPayment();
        
        sendMessage("افزایش حساب شما با موفقیت تأیید شد\n✅ مبلغ " . number_format($price). " تومان به حساب شما اضافه شد");
        ownerSaleReport($from_id,$price,"شارژ کیف پول","ارزی ریالی");                
    }
    elseif($payType == "BUY_SUB"){
    $uid = $from_id;
    $fid = $payInfo['plan_id']; 
    $volume = $payInfo['volume'];
    $days = $payInfo['day'];
    $description = $payInfo['description'];
    
    
    $acctxt = '';
    
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?");
    $stmt->bind_param("i", $fid);
    $stmt->execute();
    $file_detail = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!is_array($file_detail)) kzmStop("اطلاعات سفارش یا سرور یافت نشد.");
    
    if($volume == 0 && $days == 0){
        $volume = $file_detail['volume'];
        $days = $file_detail['days'];
    }
    
    $date = time();
    $expire_microdate = floor(microtime(true) * 1000) + (864000 * $days * 100);
    $expire_date = $date + (86400 * $days);
    $type = $file_detail['type'];
    $protocol = $file_detail['protocol'];
    $price = $payInfo['price'];   
    
    $server_id = $file_detail['server_id'];
    $netType = $file_detail['type'];
    $acount = $file_detail['acount'];
    $inbound_id = $file_detail['inbound_id'];
    $limitip = $file_detail['limitip'];
    $rahgozar = $file_detail['rahgozar'];
    $customPath = $file_detail['custom_path'];
    $customPort = $file_detail['custom_port'];
    $customSni = $file_detail['custom_sni'];
    
    $accountCount = $payInfo['agent_count']!=0?$payInfo['agent_count']:1;
    $eachPrice = $price / $accountCount;
    if($acount == 0 and $inbound_id != 0){
        alert($mainValues['out_of_connection_capacity']);
        exit;
    }
    if($inbound_id == 0) {
        $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
        $stmt->bind_param("i", $server_id);
        $stmt->execute();
        $server_info = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    if(!is_array($server_info)) kzmStop("اطلاعات سفارش یا سرور یافت نشد.");
    
        if($server_info['ucount'] <= 0) {
            alert($mainValues['out_of_server_capacity']);
            exit;
        }
    }

    $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $serverInfo = $stmt->get_result()->fetch_assoc();
    $serverTitle = $serverInfo['title'];
    $srv_remark = $serverInfo['remark'];
    $stmt->close();

    $stmt = $connection->prepare("SELECT * FROM `server_config` WHERE `id`=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $serverConfig = $stmt->get_result()->fetch_assoc();
    $serverType = $serverConfig['type'];
    $portType = $serverConfig['port_type'];
    $panelUrl = $serverConfig['panel_url'];
    $stmt->close();
    include 'phpqrcode/qrlib.php';

    alert($mainValues['sending_config_to_user']);
    define('IMAGE_WIDTH',540);
    define('IMAGE_HEIGHT',540);
    for($i = 1; $i <= $accountCount; $i++){
        $uniqid = generateRandomString(42,$protocol);
        
        $savedinfo = file_get_contents('settings/temp.txt');
        $savedinfo = explode('-',$savedinfo);
        $port = $savedinfo[0] + 1;
        $last_num = $savedinfo[1] + 1;
        
        if($botState['remark'] == "digits"){
            $rnd = rand(10000,99999);
            $remark = "{$srv_remark}-{$rnd}";
        }
        elseif($botState['remark'] == "manual"){
            $remark = $payInfo['description'];
        }
        else{
            $rnd = rand(1111,99999);
            $remark = "{$srv_remark}-{$from_id}-{$rnd}";
        }
        if(!empty($description)) $remark = $description;
        if($portType == "auto"){
            file_put_contents('settings/temp.txt',$port.'-'.$last_num);
        }else{
            $port = rand(1111,65000);
        }
        
        if($inbound_id == 0){    
            if($serverType == "marzban"){
                $response = kzmPanelCall($server_id,$remark,fn()=>addMarzbanUser($server_id, $remark, $volume, $days, $fid));
                if(!$response->success){
                    if($response->msg == "User already exists"){
                        $remark .= rand(1111,99999);
                        $response = kzmPanelCall($server_id,$remark,fn()=>addMarzbanUser($server_id, $remark, $volume, $days, $fid));
                    }
                }
            }else{
                $response = kzmPanelCall($server_id,$remark,fn()=>addUser($server_id, $uniqid, $protocol, $port, $expire_microdate, $remark, $volume, $netType, 'none', $rahgozar, $fid)); 
                if(!$response->success){
                    if(strstr($response->msg, "Duplicate email")) $remark .= RandomString();
                    elseif(strstr($response->msg, "Port already exists")) $port = rand(1111,65000);
                    
                    $response = kzmPanelCall($server_id,$remark,fn()=>addUser($server_id, $uniqid, $protocol, $port, $expire_microdate, $remark, $volume, $netType, 'none', $rahgozar, $fid));
                } 
            }
        }else {
            $response = kzmPanelCall($server_id,$remark,fn()=>addInboundAccount($server_id, $uniqid, $inbound_id, $expire_microdate, $remark, $volume, $limitip, null, $fid)); 
            if(!$response->success){
                if(strstr($response->msg, "Duplicate email")) $remark .= RandomString();

                $response = kzmPanelCall($server_id,$remark,fn()=>addInboundAccount($server_id, $uniqid, $inbound_id, $expire_microdate, $remark, $volume, $limitip, null, $fid));
            } 
        }
        
        if(is_null($response)){
            sendMessage('❌ اتصال به سرور برقرار نیست لطفا به پشتیبان اطلاع دهید.');
            exit;
        }
        if($response == "inbound not Found"){
            sendMessage("❌ | 🥺 سطر (inbound) با آیدی $inbound_id تو این سرور وجود نداره ، مدیر رو در جریان بزار ...");
        	exit;
        }
        if(!$response->success){
            sendMessage('❌با خطا مواجه شدید لطفا مجدد تلاش کنید اگر باز هم خطا گرفتید به پشتیبان پیام دهید .');
            sendMessage("خطای سرور {$serverInfo['title']}:\n\n" . ($response->msg), null, null, $admin);
            exit;
        }
        
        if($serverType == "marzban"){
            $uniqid = $token = str_replace("/sub/", "", $response->sub_link);
            $subLink = $botState['subLinkState'] == "on"?$panelUrl . $response->sub_link:"";
            $vraylink = [$subLink];
            $vray_link = json_encode($response->vray_links);
        }else{
            $token = RandomString(30);
            $subLink = $botState['subLinkState']=="on"?$botUrl . "settings/subLink.php?token=" . $token:"";
    
            $vraylink = getConnectionLink($server_id, $uniqid, $protocol, $remark, $port, $netType, $inbound_id, $rahgozar, $customPath, $customPort, $customSni);
            $vray_link = json_encode($vraylink);
        }
        foreach($vraylink as $link){
        $acc_text = "
        
😍 سفارش جدید شما
📡 پروتکل: $protocol
🔮 نام سرویس: $remark
🔋حجم سرویس: $volume گیگ
⏰ مدت سرویس: $days روز⁮⁮ ⁮⁮
" . ($botState['configLinkState'] != "off" && $serverType != "marzban"?"
💝 config : <code>$link</code>":"");

if($botState['subLinkState'] == "on") $acc_text .= "
🌐 subscription : <code>$subLink</code>
        
        ";
              
            $file = RandomString() .".png";
            $ecc = 'L';
            $pixel_Size = 11;
            $frame_Size = 0;
            
            QRcode::png($link, $file, $ecc, $pixel_Size, $frame_Size);
        	addBorderImage($file);
        	
        	$backgroundImage = imagecreatefromjpeg("settings/QRCode.jpg");
            $qrImage = imagecreatefrompng($file);
            
            $qrSize = array('width' => imagesx($qrImage), 'height' => imagesy($qrImage));
            imagecopy($backgroundImage, $qrImage, 300, 300 , 0, 0, $qrSize['width'], $qrSize['height']);
            imagepng($backgroundImage, $file);
            imagedestroy($backgroundImage);
            imagedestroy($qrImage);

        	sendPhoto($botUrl . $file, $acc_text,json_encode(['inline_keyboard'=>[[['text'=>$buttonValues['back_to_main'],'callback_data'=>"mainMenu"]]]]),"HTML", $uid);
            unlink($file);
        }
        
        $agentBought = $payInfo['agent_bought'];
        
        $stmt = $connection->prepare("INSERT INTO `orders_list` 
            (`userid`, `token`, `transid`, `fileid`, `server_id`, `inbound_id`, `remark`, `uuid`, `protocol`, `expire_date`, `link`, `amount`, `status`, `date`, `notif`, `rahgozar`, `agent_bought`)
            VALUES (?, ?, '', ?, ?, ?, ?, ?, ?, ?, ?, ?,1, ?, 0, ?, ?);");
        $stmt->bind_param("ssiiisssisiiii", $uid, $token, $fid, $server_id, $inbound_id, $remark, $uniqid, $protocol, $expire_date, $vray_link, $eachPrice, $date, $rahgozar, $agentBought);
        $stmt->execute();
        $order = $stmt->get_result(); 
        $stmt->close();
    }
    
    $keys = json_encode(['inline_keyboard'=>[
        [
            ['text'=>"بنازم خرید جدید ❤️",'callback_data'=>"wizwizch"]
        ],
        ]]);
        
    if($inbound_id == 0) {
        $stmt = $connection->prepare("UPDATE `server_info` SET `ucount` = `ucount` - ? WHERE `id`=?");
        $stmt->bind_param("ii", $accountCount, $server_id);
        $stmt->execute();
        $stmt->close();
    }else{
        $stmt = $connection->prepare("UPDATE `server_plans` SET `acount` = `acount` - ? WHERE id=?");
        $stmt->bind_param("ii", $accountCount, $fid);
        $stmt->execute();
        $stmt->close();
    }
    $msg = str_replace(['SERVERNAME', 'TYPE', 'USER-ID', 'USERNAME', 'NAME', 'PRICE', 'REMARK', 'VOLUME', 'DAYS'],
                [$serverTitle, 'ارزی ریالی', $from_id, $username, $first_name, $price, $remark,$volume, $days], $mainValues['buy_new_account_request']);
    
    ownerSaleReport($from_id,$price,"خرید", "ارزی ریالی",$remark,$volume,$days,$file_detail["title"]??"",$serverTitle??"");
}
    elseif($payType == "RENEW_ACCOUNT"){
        $oid = $payInfo['plan_id'];
        $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
        $stmt->bind_param("i", $oid);
        $stmt->execute();
        $order = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    if ((string)($order["userid"]??"") !== $GLOBALS["kzmActivePayment"]["uid"]) kzmStop("سفارش متعلق به این کاربر نیست.");
        $fid = $order['fileid'];
        $remark = $order['remark'];
        $uuid = $order['uuid']??"0";
        $server_id = $order['server_id'];
        $inbound_id = $order['inbound_id'];
        $expire_date = $order['expire_date'];
        $expire_date = ($expire_date > $time) ? $expire_date : $time;
        
        $respd = kzmRenewSnapshotOrStop($payInfo,$order);
    $fid = (int)$respd['id'];
        $name = $respd['title'];
        $days = $respd['days'];
        $volume = $respd['volume'];
        $price = $payInfo['price'];
        
        $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
        $stmt->bind_param("i", $server_id);
        $stmt->execute();
        $server_info = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    if(!is_array($server_info)) kzmStop("اطلاعات سفارش یا سرور یافت نشد.");
        $serverType = $server_info['type'];
    
        if($serverType == "marzban"){
            $response = kzmPanelCall($server_id,$remark,fn()=>editMarzbanConfig($server_id, ['remark'=>$remark, 'days'=>$days, 'volume' => $volume]));
        }else{
            if($inbound_id > 0)
                $response = kzmPanelCall($server_id,$remark,fn()=>editClientTraffic($server_id, $inbound_id, $uuid, $volume, $days, "renew"));
            else
                $response = kzmPanelCall($server_id,$remark,fn()=>editInboundTraffic($server_id, $uuid, $volume, $days, "renew"));
        }
        
        if(is_null($response)){
        	alert('🔻مشکل فنی در اتصال به سرور. لطفا به مدیریت اطلاع بدید',true);
        	exit;
        }
        $stmt = $connection->prepare("UPDATE `orders_list` SET `expire_date` = ?, `fileid` = ?, `notif` = 0 WHERE `id` = ?");
        $newExpire = $time + $days * 86400;
        $stmt->bind_param("iii", $newExpire, $fid, $oid);
        $stmt->execute();
        $stmt->close();
        $stmt = $connection->prepare("INSERT INTO `increase_order` VALUES (NULL, ?, ?, ?, ?, ?, ?);");
        $stmt->bind_param("iiisii", $uid, $server_id, $inbound_id, $remark, $price, $time);
        $stmt->execute();
        $stmt->close();
    
    sendMessage("✅سرویس $remark با موفقیت تمدید شد",getMainKeys());
    $keys = json_encode(['inline_keyboard'=>[
        [
            ['text'=>"به به تمدید 😍",'callback_data'=>"wizwizch"]
            ],
        ]]);
    
        $msg = str_replace(['TYPE', "USER-ID", "USERNAME", "NAME", "PRICE", "REMARK", "VOLUME", "DAYS"],['کیف پول', $from_id, $username, $first_name, $price, $remark, $volume, $days], $mainValues['renew_account_request_message']);
    
    ownerSaleReport($from_id,$price,"تمدید", "ارزی ریالی",$remark,$volume,$days,$name);
    }
    elseif(preg_match('/^INCREASE_DAY_(\d+)_(\d+)/',$payType, $increaseInfo)){
        $orderId = $increaseInfo[1];
        
        $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
        $stmt->bind_param("i", $orderId);
        $stmt->execute();
        $orderInfo = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    if ((string)($orderInfo["userid"]??"") !== $GLOBALS["kzmActivePayment"]["uid"]) kzmStop("سفارش متعلق به این کاربر نیست.");
    if(!is_array($orderInfo)) kzmStop("اطلاعات سفارش یا سرور یافت نشد.");
        
        $server_id = $orderInfo['server_id'];
        $inbound_id = $orderInfo['inbound_id'];
        $remark = $orderInfo['remark'];
        $uuid = $orderInfo['uuid']??"0";
        
        $planid = $increaseInfo[2];
    
        
        
        $stmt = $connection->prepare("SELECT * FROM `increase_day` WHERE `id` = ?");
        $stmt->bind_param("i", $planid);
        $stmt->execute();
        $res = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    if(!is_array($res)) kzmStop("اطلاعات سفارش یا سرور یافت نشد.");
        $price = $payInfo['price'];
        $volume = $res['volume'];
    
        $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
        $stmt->bind_param("i", $server_id);
        $stmt->execute();
        $server_info = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    if(!is_array($server_info)) kzmStop("اطلاعات سفارش یا سرور یافت نشد.");
        $serverType = $server_info['type'];
    
        if($serverType == "marzban"){
            $response = kzmPanelCall($server_id,$remark,fn()=>editMarzbanConfig($server_id, ['remark'=>$remark, 'plus_day'=>$volume]));
        }else{
            if($inbound_id > 0)
                $response = kzmPanelCall($server_id,$remark,fn()=>editClientTraffic($server_id, $inbound_id, $uuid, 0, $volume));
            else
                $response = kzmPanelCall($server_id,$remark,fn()=>editInboundTraffic($server_id, $uuid, 0, $volume));
        }
        
    if($response->success){
        $stmt = $connection->prepare("UPDATE `orders_list` SET `expire_date` = `expire_date` + ?, `notif` = 0 WHERE `uuid` = ?");
        $newVolume = $volume * 86400;
        $stmt->bind_param("is", $newVolume, $uuid);
        $stmt->execute();
        $stmt->close();
        
        $stmt = $connection->prepare("INSERT INTO `increase_order` VALUES (NULL, ?, ?, ?, ?, ?, ?);");
        $newVolume = $volume * 86400;
        $stmt->bind_param("iiisii", $from_id, $server_id, $inbound_id, $remark, $price, $time);
        $stmt->execute();
        $stmt->close();
        
        ownerSaleReport($from_id,$price,"افزایش مدت","ارزی ریالی",$remark,null,$volume);
        sendMessage("✅$volume روز به مدت زمان سرویس شما اضافه شد",getMainKeys());
        
        $keys = json_encode(['inline_keyboard'=>[
            [
                ['text'=>"اخیش یکی زمان زد 😁",'callback_data'=>"wizwizch"]
                ],
            ]]);

    
        exit;
    }else {
        alert("به دلیل مشکل فنی امکان افزایش حجم نیست. لطفا به مدیریت اطلاع بدید یا 5دقیقه دیگر دوباره تست کنید", true);
        exit;
    }
    }
    elseif(preg_match('/^INCREASE_VOLUME_(\d+)_(\d+)/',$payType, $increaseInfo)){
    $orderId = $increaseInfo[1];
    
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
    $stmt->bind_param("i", $orderId);
    $stmt->execute();
    $orderInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ((string)($orderInfo["userid"]??"") !== $GLOBALS["kzmActivePayment"]["uid"]) kzmStop("سفارش متعلق به این کاربر نیست.");
    if(!is_array($orderInfo)) kzmStop("اطلاعات سفارش یا سرور یافت نشد.");
    
    $server_id = $orderInfo['server_id'];
    $inbound_id = $orderInfo['inbound_id'];
    $remark = $orderInfo['remark'];
    $uuid = $orderInfo['uuid']??"0";
    
    $planid = $increaseInfo[2];
    
    $stmt = $connection->prepare("SELECT * FROM `increase_plan` WHERE `id` = ?");
    $stmt->bind_param("i", $planid);
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!is_array($res)) kzmStop("اطلاعات سفارش یا سرور یافت نشد.");
    $price = $payInfo['price'];
    $volume = $res['volume'];
    
        $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
        $stmt->bind_param("i", $server_id);
        $stmt->execute();
        $server_info = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    if(!is_array($server_info)) kzmStop("اطلاعات سفارش یا سرور یافت نشد.");
        $serverType = $server_info['type'];
    
        if($serverType == "marzban"){
            $response = kzmPanelCall($server_id,$remark,fn()=>editMarzbanConfig($server_id, ['remark'=>$remark, 'plus_volume'=>$volume]));
        }else{
            if($inbound_id > 0)
                $response = kzmPanelCall($server_id,$remark,fn()=>editClientTraffic($server_id, $inbound_id, $uuid, $volume, 0));
            else
                $response = kzmPanelCall($server_id,$remark,fn()=>editInboundTraffic($server_id, $uuid, $volume, 0));
        }
        
    if($response->success){
        $stmt = $connection->prepare("UPDATE `orders_list` SET `notif` = 0 WHERE `uuid` = ?");
        $stmt->bind_param("s", $uuid);
        $stmt->execute();
        $stmt->close();
        $keys = json_encode(['inline_keyboard'=>[
            [
                ['text'=>"اخیش یکی حجم زد 😁",'callback_data'=>"wizwizch"]
                ],
            ]]);

        ownerSaleReport($from_id,$price,"افزایش حجم","ارزی ریالی",$remark,$volume);
        sendMessage( "✅$volume گیگ به حجم سرویس شما اضافه شد",getMainKeys());exit;
        
    
    }else {
        alert("به دلیل مشکل فنی امکان افزایش حجم نیست. لطفا به مدیریت اطلاع بدید یا 5دقیقه دیگر دوباره تست کنید",true);
        exit;
    }
    }
    elseif($payType == "RENEW_SCONFIG"){
        $uid = $from_id;
        $fid = $payInfo['plan_id']; 
    
        $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?");
        $stmt->bind_param("i", $fid);
        $stmt->execute();
        $file_detail = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    if(!is_array($file_detail)) kzmStop("اطلاعات سفارش یا سرور یافت نشد.");
        
        $volume = $file_detail['volume'];
        $days = $file_detail['days'];
        
        $price = $payInfo['price'];   
        $server_id = $file_detail['server_id'];
        $configInfo = json_decode($payInfo['description'],true);
        $remark = $configInfo['remark'];
        $uuid = $configInfo['uuid'];
        $isMarzban = $configInfo['marzban'];
        
        $inbound_id = $payInfo['volume']; 
        
        if($isMarzban){
            $response = kzmPanelCall($server_id,$remark,fn()=>editMarzbanConfig($server_id, ['remark'=>$remark, 'days'=>$days, 'volume' => $volume]));
        }else{
            if($inbound_id > 0)
                $response = kzmPanelCall($server_id,$remark,fn()=>editClientTraffic($server_id, $inbound_id, $uuid, $volume, $days, "renew"));
            else
                $response = kzmPanelCall($server_id,$remark,fn()=>editInboundTraffic($server_id, $uuid, $volume, $days, "renew"));
        }
        
    	if(is_null($response)){
    		alert('🔻مشکل فنی در اتصال به سرور. لطفا به مدیریت اطلاع بدید',true);
    		exit;
    	}
    	$stmt = $connection->prepare("INSERT INTO `increase_order` VALUES (NULL, ?, ?, ?, ?, ?, ?);");
    	$stmt->bind_param("iiisii", $uid, $server_id, $inbound_id, $remark, $price, $time);
    	$stmt->execute();
    	$stmt->close();
    
        ownerSaleReport($uid,$price,"تمدید","ارزی ریالی",$remark,$volume,$days);
    
    }
        
    editKeys(json_encode(['inline_keyboard'=>[
		    [['text'=>"پرداخت انجام شد",'callback_data'=>"wizwizch"]]
		    ]]));
}else{
    if($request_json->payment_status == 'partially_paid'){
        $stmt = $connection->prepare("UPDATE `pays` SET `state` = 'partiallyPaied' WHERE `hash_id` = ? AND `state` = 'pending'");
        $stmt->bind_param("s", $match[1]);
        $stmt->execute();
        $stmt->close();
        alert("شما هزینه کمتری پرداخت کردید، لطفا به پشتیبانی پیام بدهید");
    }else{
        alert("پرداخت مورد نظر هنوز تکمیل نشده!");
    }
}
}else alert("این لینک پرداخت منقضی شده است");
}
if($data=="messageToSpeceficUser" && (kzmIsManager())){
    delMessage();
    sendMessage($mainValues['send_user_id'], $cancelKey);
    setUser($data);
}
if($userInfo['step'] == "messageToSpeceficUser" && $text != $buttonValues['cancel'] && (kzmIsManager())){
    if(!is_numeric($text)){
        sendMessage($mainValues['send_only_number']);
        exit();
    }
    $stmt = $connection->prepare("SELECT COUNT(*) AS total FROM `users` WHERE `userid` = ?");
    $stmt->bind_param("i", $text);
    $stmt->execute();
    $usersCount = (int)$stmt->get_result()->fetch_assoc()['total'];
    $stmt->close();

    if($usersCount > 0 ){
        sendMessage("👀| خصوصی میخوای بهش پیام بدی شیطون، پیامت رو بفرس تا در گوشش بگم:");
        setUser("sendMessageToUser" . $text);
    }else{
        sendMessage($mainValues['user_not_found']);
    }
}
if($data == 'message2All' and (kzmIsManager())){
    $stmt = $connection->prepare("SELECT * FROM `send_list` WHERE `state` = 1");
    $stmt->execute();
    $info = $stmt->get_result();
    $stmt->close();
    
    if($info->num_rows > 0){
        $sendInfo = $info->fetch_assoc();
        
        $offset = $sendInfo['offset']??0;
        $type = $sendInfo['type'];
        
        $stmt = $connection->prepare("SELECT COUNT(*) AS total FROM `users`");
        $stmt->execute();
        $usersCount = (int)$stmt->get_result()->fetch_assoc()['total'];
        $stmt->close();

        $leftMessages = $usersCount - $offset;
        
        if($type == "forwardall"){
            sendMessage("
            ❗️ یک فروارد همگانی در صف انتشار می باشد لطفا صبور باشید ...
            
            🔰 تعداد کاربران : $usersCount
            ☑️ فروارد شده : $offset
            📣 باقیمانده : $leftMessages
            ⁮⁮ ⁮⁮ ⁮⁮ ⁮⁮
            ");
        }else{
            sendMessage("
            ❗️ یک پیام همگانی در صف انتشار می باشد لطفا صبور باشید ...
            
            🔰 تعداد کاربران : $usersCount
            ☑️ ارسال شده : $offset
            📣 باقیمانده : $leftMessages
            ⁮⁮ ⁮⁮ ⁮⁮ ⁮⁮
            ");
        }
    }else{
        setUser('s2a');
        sendMessage("لطفا پیامت رو بنویس ، میخوام برا همه بفرستمش: 🙂",$cancelKey);
    }
}
if($userInfo['step'] == 's2a' and $text != $buttonValues['cancel'] && (kzmIsManager())){
    setUser();

    if($fileid !== null) {
        $stmt = $connection->prepare("INSERT INTO `send_list` (`type`, `text`, `file_id`) VALUES (?, ?, ?)");
        $stmt->bind_param('sss', $filetype, $caption, $fileid);
    }
    else{
        $stmt = $connection->prepare("INSERT INTO `send_list` (`type`, `text`) VALUES ('text', ?)");
        $stmt->bind_param("s", $text);
    }
    $stmt->execute();
    $id = $stmt->insert_id;
    $stmt->close();
    
    sendMessage('⏳ مرسی از پیامت  ...  ',$removeKeyboard);
    sendMessage("برای همه بفرستم؟",json_encode(['inline_keyboard'=>[
    [['text'=>"بفرست",'callback_data'=>"yesSend2All" . $id],['text'=>"نه نفرست",'callback_data'=>"noDontSend2all" . $id]]
    ]]));
}
if(preg_match('/^noDontSend2all(\d+)/',$data,$match) && (kzmIsManager())){
    $stmt = $connection->prepare("DELETE FROM `send_list` WHERE `id` = ?");
    $stmt->bind_param('i', $match[1]);
    $stmt->exeucte();
    $stmt->close();
    
    editText($message_id,'ارسال پیام همگانی لغو شد',getMainKeys());
}
if(preg_match('/^yesSend2All(\d+)/', $data,$match) && (kzmIsManager())){
    $stmt = $connection->prepare("UPDATE `send_list` SET `state` = 1 WHERE `id` = ?") ;
    $stmt->bind_param('i', $match[1]);
    $stmt->execute();
    $stmt->close();
    
    editText($message_id,'⏳ کم کم برا همه ارسال میشه ...  ',getMainKeys());
}
if($data=="forwardToAll" && (kzmIsManager())){
    $stmt = $connection->prepare("SELECT * FROM `send_list` WHERE `state` = 1");
    $stmt->execute();
    $info = $stmt->get_result();
    $stmt->close();
    
    if($info->num_rows > 0){
        $sendInfo = $info->fetch_assoc();
        $offset = $sendInfo['offset']??0;
        $type = $sendInfo['type'];
        
        $stmt = $connection->prepare("SELECT COUNT(*) AS total FROM `users`");
        $stmt->execute();
        $usersCount = (int)$stmt->get_result()->fetch_assoc()['total'];
        $stmt->close();
        
        $leftMessages = $usersCount - $offset;
        
        if($type == "forwardall"){
            sendMessage("
            ❗️ یک فروارد همگانی در صف انتشار می باشد لطفا صبور باشید ...
            
            🔰 تعداد کاربران : $usersCount
            ☑️ فروارد شده : $offset
            📣 باقیمانده : $leftMessages
            ⁮⁮ ⁮⁮ ⁮⁮ ⁮⁮
            ");
        }else{
            sendMessage("
            ❗️ یک پیام همگانی در صف انتشار می باشد لطفا صبور باشید ...
            
            🔰 تعداد کاربران : $usersCount
            ☑️ ارسال شده : $offset
            📣 باقیمانده : $leftMessages
            ⁮⁮ ⁮⁮ ⁮⁮ ⁮⁮
            ");
        }
    }else{
        delMessage();
        sendMessage($mainValues['forward_your_message'], $cancelKey);
        setUser($data);
    }
}
if($userInfo['step'] == "forwardToAll" && (kzmIsManager()) && $text != $buttonValues['cancel']){
    $stmt = $connection->prepare("INSERT INTO `send_list` (`type`, `message_id`, `chat_id`) VALUES ('forwardall', ?, ?)");
    $stmt->bind_param('ss', $message_id, $chat_id);
    $stmt->execute();
    $id = $stmt->insert_id;
    $stmt->close();

    setUser();
    sendMessage('⏳ مرسی از پیامت  ...  ',$removeKeyboard);
    sendMessage("برای همه فروارد کنم؟",json_encode(['inline_keyboard'=>[
    [['text'=>"بفرست",'callback_data'=>"yesSend2All" . $id],['text'=>"نه نفرست",'callback_data'=>"noDontSend2all" . $id]]
    ]]));
}
if(preg_match('/selectServer(?<serverId>\d+)_(?<buyType>\w+)/',$data, $match) && ($botState['sellState']=="on" || (kzmIsManager())) ) {
    $sid = $match['serverId'];
        
    $stmt = $connection->prepare("SELECT * FROM `server_categories` WHERE `parent`=0 order by `id` asc");
    $stmt->execute();
    $respd = $stmt->get_result();
    $stmt->close();
    if($respd->num_rows == 0){
        alert($mainValues['category_not_avilable']);
    }else{
        
        $keyboard = [];
        while ($file = $respd->fetch_assoc()){
            $id = $file['id'];
            $name = $file['title'];
            $stmt = $connection->prepare("SELECT COUNT(*) AS total FROM `server_plans` WHERE `server_id`=? and `catid`=? and `active`=1");
            $stmt->bind_param("ii", $sid, $id);
            $stmt->execute();
            $rowcount = (int)$stmt->get_result()->fetch_assoc()['total']; 
            $stmt->close();
            if($rowcount>0) $keyboard[] = ['text' => "$name", 'callback_data' => "selectCategory{$id}_{$sid}_{$match['buyType']}"];
        }
        if(empty($keyboard)){
            alert($mainValues['category_not_avilable']);exit;
        }
        alert($mainValues['receive_categories']);

        $keyboard[] = ['text' => $buttonValues['back_to_main'], 'callback_data' => 
        ($match['buyType'] == "one"?"agentOneBuy":($match['buyType'] == "much"?"agentMuchBuy":"buySubscription"))];
        $keyboard = array_chunk($keyboard,1);
        editText($message_id,$mainValues['buy_sub_select_category'], json_encode(['inline_keyboard'=>$keyboard]));
    }

}
if(preg_match('/selectCategory(?<categoryId>\d+)_(?<serverId>\d+)_(?<buyType>\w+)/',$data,$match) && ($botState['sellState']=="on" || kzmIsManager())) {
    $call_id = $match['categoryId'];
    $sid = $match['serverId'];
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `server_id`=? and `price` != 0 and `catid`=? and `active`=1 order by `id` asc");
    $stmt->bind_param("ii", $sid, $call_id);
    $stmt->execute();
    $respd = $stmt->get_result();
    $stmt->close();
    if($respd->num_rows==0){
        alert($mainValues['no_plan_available']); 
    }else{
        alert($mainValues['receive_plans']);
        $keyboard = [];
        while($file = $respd->fetch_assoc()){
            $id = $file['id'];
            $name = $file['title'];
            $price = $file['price'];
            $price = kzmRPrice($price,$id,$sid);
            $price = ($price == 0) ? 'رایگان' : number_format($price).' تومان ';
            $keyboard[] = ['text' => "$name - $price", 'callback_data' => "selectPlan{$id}_{$call_id}_{$match['buyType']}"];
        }
        if($botState['plandelkhahState'] == "on" && $match['buyType'] != "much"){
	        $keyboard[] = ['text' => $mainValues['buy_custom_plan'], 'callback_data' => "selectCustomPlan{$call_id}_{$sid}_{$match['buyType']}"];
        }
        $keyboard[] = ['text' => $buttonValues['back_to_main'], 'callback_data' => "selectServer{$sid}_{$match['buyType']}"];
        $keyboard = array_chunk($keyboard,1);
        editText($message_id,$mainValues['buy_sub_select_plan'], json_encode(['inline_keyboard'=>$keyboard]));
    }

}
if(preg_match('/selectCustomPlan(?<categoryId>\d+)_(?<serverId>\d+)_(?<buyType>\w+)/',$data,$match) && ($botState['sellState']=="on" || kzmIsManager())) {
    $call_id = $match['categoryId'];
    $sid = $match['serverId'];
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `server_id`=? and `catid`=? and `active`=1 order by `id` asc");
    $stmt->bind_param("ii", $sid, $call_id);
    $stmt->execute();
    $respd = $stmt->get_result();
    $stmt->close();
    alert($mainValues['receive_plans']);
    $keyboard = [];
    while($file = $respd->fetch_assoc()){
        $id = $file['id'];
        $name = preg_replace("/پلن\s(\d+)\sگیگ\s/","",$file['title']);
        $keyboard[] = ['text' => "$name", 'callback_data' => "selectCustomePlan{$id}_{$call_id}_{$match['buyType']}"];
    }
    $keyboard[] = ['text' => $buttonValues['back_to_main'], 'callback_data' => "selectServer{$sid}_{$match['buyType']}"];
    $keyboard = array_chunk($keyboard,1);
    editText($message_id, $mainValues['select_one_plan_to_edit'], json_encode(['inline_keyboard'=>$keyboard]));

}
if(preg_match('/selectCustomePlan(?<planId>\d+)_(?<categoryId>\d+)_(?<buyType>\w+)/',$data, $match) && ($botState['sellState']=="on" ||kzmIsManager())){
	delMessage();
	$price = $botState['gbPrice'];
	 
        $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id` = ?");
        $stmt->bind_param("i", $match[1]);
        $stmt->execute();
        $serverId = $stmt->get_result()->fetch_assoc()['server_id'];
        $stmt->close();

        $price = kzmRPrice($price,$match[1],$serverId);

	sendMessage(str_replace("VOLUME-PRICE", $price, $mainValues['customer_custome_plan_volume']),$cancelKey);
	setUser("selectCustomPlanGB" . $match[1] . "_" . $match[2] . "_" . $match['buyType']);
}
if(preg_match('/selectCustomPlanGB(?<planId>\d+)_(?<categoryId>\d+)_(?<buyType>\w+)/',$userInfo['step'], $match) && ($botState['sellState']=="on" ||kzmIsManager()) && $text != $buttonValues['cancel']){
    if(!is_numeric($text)){
        sendMessage("😡|لطفا فقط عدد ارسال کن");
        exit();
    }
    elseif($text <1){
        sendMessage("لطفا عددی بزرگتر از 0 وارد کن");
        exit();
    }
    elseif(strstr($text,".")){
        sendMessage(" عدد اعشاری مجاز نیست");
        exit();
    }
    elseif(substr($text, 0, 1) == '0'){
        sendMessage("❌عدد وارد شده نمیتواند با 0 شروع شود!");
        exit();
    }
    
    $id = $match['planId'];
    $price = $botState['dayPrice'];
	
        $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id` = ?");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $serverId = $stmt->get_result()->fetch_assoc()['server_id'];
        $stmt->close();

        $price = kzmRPrice($price,$id,$serverId);

    
	sendMessage(str_replace("DAY-PRICE", $price, $mainValues['customer_custome_plan_day']));
	setUser("selectCustomPlanDay" . $id . "_" . $match['categoryId'] . "_" . $text . "_" . $match['buyType']);
}
if(!isset($update->callback_query) && (preg_match('/selectCustomPlanDay(?<planId>\d+)_(?<categoryId>\d+)_(?<accountCount>\d+)_(?<buyType>\w+)/',$userInfo['step'], $match)) && ($botState['sellState']=="on" ||kzmIsManager()) && $text != $buttonValues['cancel']){
    if(!is_numeric($text)){
        sendMessage("😡|لطفا فقط عدد ارسال کن");
        exit();
    }
    elseif($text <1){
        sendMessage("لطفا عددی بزرگتر از 0 وارد کن");
        exit();
    }
    elseif(strstr($text,".")){
        sendMessage("عدد اعشاری مجاز نیست");
        exit();
    }
    elseif(substr($text, 0, 1) == '0'){
        sendMessage("❌عدد وارد شده نمیتواند با 0 شروع شود!");
        exit();
    }

    kzmNamePrompt("enterCustomPlanName" . $match['planId'] . "_" . $match['categoryId'] . "_" . $match['accountCount'] . "_" . $text . "_" . $match['buyType']);
    exit;
}
if($kzmNameAccepted && preg_match('/^enterCustomPlanName(\d+)_(\d+)_(\d+)_(\d+)_(?<buyType>none|normal|one)(?::[a-f0-9]{12})?$/D',$userInfo['step'],$match) && ($botState['sellState']=="on" || kzmIsManager())){
    $id = $match[1];
    $call_id = $match[2];
    $volume = $match[3];
    $days = $match[4];
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=? and `active`=1");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $respd = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!$respd)kzmStop('پلن فعال یافت نشد.');
    
    $stmt = $connection->prepare("SELECT * FROM `server_categories` WHERE `id`=?");
    $stmt->bind_param("i", $respd['catid']);
    $stmt->execute();
    $catname = $stmt->get_result()->fetch_assoc()['title'];
    $stmt->close();
    
    $name = $catname." ".$respd['title'];
    $desc = $respd['descr'];
	$sid = $respd['server_id'];
	$keyboard = array();
    $token = base64_encode("{$from_id}.{$id}");

    {
        $gross = (int)$volume * (int)$botState['gbPrice'] + (int)$days * (int)$botState['dayPrice'];
        if($gross<0 || $gross>2147483647) kzmStop('مبلغ سفارش خارج از محدوده است.');
        
        $agentBought = false;
        if($userInfo['is_agent'] == 1 && ($match['buyType'] == "one" || $match['buyType'] == "much")) {
            $agentBought = true;
        }
        
        $price = kzmRPrice($gross,$id,$sid);
        $hash_id = RandomString();
        $stmt = $connection->prepare("DELETE FROM `pays` WHERE `user_id` = ? AND `type` = 'BUY_SUB' AND `state` = 'pending' AND (`payid` IS NULL OR `payid` = '')");
        $stmt->bind_param("i", $from_id);
        $stmt->execute();
        $stmt->close();
        
        $time = time();
        $stmt = $connection->prepare("INSERT INTO `pays` (`hash_id`, `description`, `user_id`, `type`, `plan_id`, `volume`, `day`, `price`, `request_date`, `state`, `agent_bought`, `kzm_reward_gross`)
                                    VALUES (?, ?, ?, 'BUY_SUB', ?, ?, ?, ?, ?, 'pending', ?, ?)");
        $stmt->bind_param("ssiiiiiiii", $hash_id, $text, $from_id, $id, $volume, $days, $price, $time, $agentBought, $gross);
        $stmt->execute();
        $rowId = $stmt->insert_id;
        $stmt->close();
    }
    
    
    if($botState['cartToCartState'] == "on") $keyboard[] = [['text' => $buttonValues['cart_to_cart'],  'callback_data' => "payCustomWithCartToCart$hash_id"]];
    if($botState['nowPaymentOther'] == "on") $keyboard[] = [['text' => $buttonValues['now_payment_gateway'],  'url' => $botUrl . "pay/?nowpayment&hash_id=" . $hash_id]];
    if($botState['zarinpal'] == "on") $keyboard[] = [['text' => $buttonValues['zarinpal_gateway'],  'url' => $botUrl . "pay/?zarinpal&hash_id=" . $hash_id]];
    if($botState['nextpay'] == "on") $keyboard[] = [['text' => $buttonValues['nextpay_gateway'],  'url' => $botUrl . "pay/?nextpay&hash_id=" . $hash_id]];
    if($botState['weSwapState'] == "on") $keyboard[] = [['text' => $buttonValues['weswap_gateway'],  'callback_data' => "payWithWeSwap" . $hash_id]];
    if($botState['walletState'] == "on") $keyboard[] = [['text' => $buttonValues['pay_with_wallet'],  'callback_data' => "payCustomWithWallet$hash_id"]];
    if($botState['tronWallet'] == "on") $keyboard[] = [['text' => $buttonValues['tron_gateway'],  'callback_data' => "payWithTronWallet" . $hash_id]];

    if (!kzmRFixedAgent($userInfo)) $keyboard[] = [['text' => "💫کد تخفیف دارم",  'callback_data' => "haveDiscountCustom_" . $rowId]];
	$keyboard[] = [['text' => $buttonValues['cancel'], 'callback_data' => "mainMenu"]];
    $invoiceSummary=kzmRInvoiceText($gross,$price);
    $price = ($price == 0) ? 'رایگان' : number_format($price).' تومان ';
    sendMessage(str_replace(['VOLUME', 'DAYS', 'PLAN-NAME', 'PRICE', 'DESCRIPTION'], [$volume, $days, $name, $price, $desc], $mainValues['buy_subscription_detail']).$invoiceSummary,json_encode(['inline_keyboard'=>$keyboard]), "HTML");
    setUser();
    exit;
}
if($data=="getTestAccount"){
    if($userInfo['freetrial'] != null && !kzmIsManager()){
        alert("شما اکانت تست را قبلا استفاده کرده اید");
        exit();
    }
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `price`=0");
    $stmt->execute();
    $respd = $stmt->get_result();
    $stmt->close();
    
    if($respd->num_rows > 0){
        alert($mainValues['receving_information']);
    	$keyboard = array();
        while ($row = $respd->fetch_assoc()){
            $id = $row['id'];
            $catInfo = $connection->prepare("SELECT * FROM `server_categories` WHERE `id`=?");
            $catInfo->bind_param("i", $row['catid']);
            $catInfo->execute();
            $catname = $catInfo->get_result()->fetch_assoc()['title'];
            $catInfo->close();
            
            $name = $catname." ".$row['title'];
            $price =  $row['price'];
            $desc = $row['descr'];
        	$sid = $row['server_id'];

            $keyboard[] = [['text' => $name, 'callback_data' => "freeTrial{$id}_normal"]];

        }
    	$keyboard[] = [['text' => $buttonValues['back_to_main'], 'callback_data' => "mainMenu"]];
        editText($message_id,"لطفا یکی از کلید های زیر را انتخاب کنید", json_encode(['inline_keyboard'=>$keyboard]), "HTML");
    }else alert("این بخش موقتا غیر فعال است");
}
$kzmPlanSelected=isset($update->callback_query) && preg_match('/^selectPlan(\d+)_(\d+)_(?<buyType>none|normal|one|much)$/D',$data,$match);
$kzmPlanBulkInput=!isset($update->callback_query) && !$kzmNameAccepted && preg_match('/^selectPlan(\d+)_(\d+)_(?<buyType>much)$/D',$userInfo['step'],$bulkMatch);
$kzmPlanNameInput=$kzmNameAccepted && preg_match('/^enterAccountName(\d+)_(\d+)_(?<buyType>none|normal|one)(?::[a-f0-9]{12})?$/D',$userInfo['step'],$nameMatch);
if(($kzmPlanSelected || $kzmPlanBulkInput || $kzmPlanNameInput) &&
    ($botState['sellState']=="on" || kzmIsManager()) && $text != $buttonValues['cancel']){
    if($kzmPlanBulkInput)$match=$bulkMatch;
    elseif($kzmPlanNameInput)$match=$nameMatch;
    if($kzmPlanSelected)delMessage();
    if($botState['remark']=="manual" && $kzmPlanSelected && $match['buyType']!="much"){
        kzmNamePrompt('enterAccountName'.$match[1]."_".$match[2]."_".$match['buyType']);
        exit;
    }
    $remark="";
    if($kzmPlanBulkInput){
        if(!preg_match('/^[1-9][0-9]{0,5}$/D',(string)$text)){
            sendMessage($mainValues['send_positive_number']);exit;
        }
        $accountCount=$text;setUser();
    }elseif($kzmPlanNameInput){
        $remark=$text; // validated and atomically consumed by kzmNameDispatch
    }elseif($kzmPlanSelected){
        if($match['buyType']=="much"){
            setUser($data);sendMessage($mainValues['enter_account_amount'],$cancelKey);exit;
        }
        setUser();
    }
    
    $id = $match[1];
	$call_id = $match[2];
    alert($mainValues['receving_information']);
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=? and `active`=1");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $respd = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!$respd)kzmStop('پلن فعال یافت نشد.');
    
    $stmt = $connection->prepare("SELECT * FROM `server_categories` WHERE `id`=?");
    $stmt->bind_param("i", $respd['catid']);
    $stmt->execute();
    $catname = $stmt->get_result()->fetch_assoc()['title'];
    $stmt->close();
    
    $name = $catname." ".$respd['title'];
    $desc = $respd['descr'];
	$sid = $respd['server_id'];
	$keyboard = array();
    if(in_array($match['buyType']??'',['one','much'],true) && (int)$userInfo['is_agent']!==1 && !kzmIsManager()) kzmStop('این گزینه مخصوص همکاران است.');
    $gross = (int)$respd['price'];
    if(isset($accountCount)) {
        if(!preg_match('/^[1-9][0-9]{0,5}$/D',(string)$accountCount)) kzmStop('تعداد اکانت معتبر نیست.');
        $gross *= (int)$accountCount;
    }
    $price = kzmRPrice($gross,$id,$sid);
    $agentBought = (int)$userInfo['is_agent']===1 && in_array($match['buyType'],['one','much'],true);
    if($price == 0 or (kzmIsManager())){
        $keyboard[] = [['text' => '📥 دریافت رایگان', 'callback_data' => "freeTrial{$id}_{$match['buyType']}"]];
        setUser($remark, 'temp');
    }else{
        $token = base64_encode("{$from_id}.{$id}");
        
        {
            $hash_id = RandomString();
            $stmt = $connection->prepare("DELETE FROM `pays` WHERE `user_id` = ? AND `type` = 'BUY_SUB' AND `state` = 'pending' AND (`payid` IS NULL OR `payid` = '')");
            $stmt->bind_param("i", $from_id);
            $stmt->execute();
            $stmt->close();
            
            $time = time();
            if(isset($accountCount)){
                $stmt = $connection->prepare("INSERT INTO `pays` (`hash_id`, `user_id`, `type`, `plan_id`, `volume`, `day`, `price`, `request_date`, `state`, `agent_bought`, `agent_count`, `kzm_reward_gross`)
                                    VALUES (?, ?, 'BUY_SUB', ?, '0', '0', ?, ?, 'pending', ?, ?, ?)");
                $stmt->bind_param("siiiiiii", $hash_id, $from_id, $id, $price, $time, $agentBought, $accountCount, $gross);
            }else{
                $stmt = $connection->prepare("INSERT INTO `pays` (`hash_id`, `description`, `user_id`, `type`, `plan_id`, `volume`, `day`, `price`, `request_date`, `state`, `agent_bought`, `kzm_reward_gross`)
                                    VALUES (?, ?, ?, 'BUY_SUB', ?, '0', '0', ?, ?, 'pending', ?, ?)");
                $stmt->bind_param("ssiiiiii", $hash_id, $remark, $from_id, $id, $price, $time, $agentBought, $gross);
            }
            $stmt->execute();
            $rowId = $stmt->insert_id;
            $stmt->close();
        }
        
        if($botState['cartToCartState'] == "on") $keyboard[] = [['text' => $buttonValues['cart_to_cart'],  'callback_data' => "payWithCartToCart$hash_id"]];
        if($botState['nowPaymentOther'] == "on") $keyboard[] = [['text' => $buttonValues['now_payment_gateway'],  'url' => $botUrl . "pay/?nowpayment&hash_id=" . $hash_id]];
        if($botState['zarinpal'] == "on") $keyboard[] = [['text' => $buttonValues['zarinpal_gateway'],  'url' => $botUrl . "pay/?zarinpal&hash_id=" . $hash_id]];
        if($botState['nextpay'] == "on") $keyboard[] = [['text' => $buttonValues['nextpay_gateway'],  'url' => $botUrl . "pay/?nextpay&hash_id=" . $hash_id]];
        if($botState['weSwapState'] == "on") $keyboard[] = [['text' => $buttonValues['weswap_gateway'],  'callback_data' => "payWithWeSwap" . $hash_id]];
        if($botState['walletState'] == "on") $keyboard[] = [['text' => $buttonValues['pay_with_wallet'],  'callback_data' => "payWithWallet$hash_id"]];
        if($botState['tronWallet'] == "on") $keyboard[] = [['text' => $buttonValues['tron_gateway'],  'callback_data' => "payWithTronWallet" . $hash_id]];
        
        if (!kzmRFixedAgent($userInfo)) $keyboard[] = [['text' => "💫کد تخفیف دارم",  'callback_data' => "haveDiscountSelectPlan_" . $match[1] . "_" . $match[2] . "_" . $rowId]];

    }
	$keyboard[] = [['text' => $buttonValues['back_to_main'], 'callback_data' => "selectCategory{$call_id}_{$sid}_{$match['buyType']}"]];
    $priceC = ($price == 0) ? 'رایگان' : number_format($price).' تومان ';
    if(isset($accountCount)){
        $eachPrice = number_format($price / $accountCount) . " تومان";
        $msg = str_replace(['ACCOUNT-COUNT', 'TOTAL-PRICE', 'PLAN-NAME', 'PRICE', 'DESCRIPTION'], [$accountCount, $priceC, $name, $eachPrice, $desc], $mainValues['buy_much_subscription_detail']);
    }
    else $msg = str_replace(['PLAN-NAME', 'PRICE', 'DESCRIPTION'], [$name, $priceC, $desc], $mainValues['buy_subscription_detail']);
    sendMessage($msg.kzmRInvoiceText($gross,$price), json_encode(['inline_keyboard'=>$keyboard]), "HTML");
    exit;
}
if(preg_match('/^payCustomWithWallet(.+)$/D',$data, $match)){
    $payInfo=kzmPaymentClaim($match[1], 'wallet', '/^BUY_SUB$/D');
    setUser(); $userInfo['step']='none';

    
    $uid = $from_id;
    $fid = $payInfo['plan_id']; 
    $volume = $payInfo['volume'];
    $days = $payInfo['day'];
    
    $acctxt = '';
    
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?");
    $stmt->bind_param("i", $fid);
    $stmt->execute();
    $file_detail = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!is_array($file_detail)) kzmStop("اطلاعات سفارش یا سرور یافت نشد.");

    $date = time();
    $expire_microdate = floor(microtime(true) * 1000) + (864000 * $days * 100);
    $expire_date = $date + (86400 * $days);
    $type = $file_detail['type'];
    $protocol = $file_detail['protocol'];
    $price = $payInfo['price'];

    
    
    
    $server_id = $file_detail['server_id'];
    $netType = $file_detail['type'];
    $acount = $file_detail['acount'];
    $inbound_id = $file_detail['inbound_id'];
    $limitip = $file_detail['limitip'];
    $rahgozar = $file_detail['rahgozar'];
    $customPath = $file_detail['custom_path'];
    $customPort = $file_detail['custom_port'];
    $customSni = $file_detail['custom_sni'];


    if($acount == 0 and $inbound_id != 0){
        alert($mainValues['out_of_connection_capacity']);
        exit;
    }
    if($inbound_id == 0) {
        $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
        $stmt->bind_param("i", $server_id);
        $stmt->execute();
        $server_info = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    if(!is_array($server_info)) kzmStop("اطلاعات سفارش یا سرور یافت نشد.");

        if($server_info['ucount'] <= 0) {
            alert($mainValues['out_of_server_capacity']);
            exit;
        }
    }

    $uniqid = generateRandomString(42,$protocol); 

    $savedinfo = file_get_contents('settings/temp.txt');
    $savedinfo = explode('-',$savedinfo);
    $port = $savedinfo[0] + 1;
    $last_num = $savedinfo[1] + 1;

    $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $serverInfo = $stmt->get_result()->fetch_assoc();
    $srv_remark = $serverInfo['remark'];
    $stmt->close();
    
    $stmt = $connection->prepare("SELECT * FROM `server_config` WHERE `id`=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $serverConfig = $stmt->get_result()->fetch_assoc();
    $serverType = $serverConfig['type'];
    $portType = $serverConfig['port_type'];
    $panelUrl = $serverConfig['panel_url'];
    $stmt->close();

    // $rnd = rand(1111,99999);
    // $remark = "{$srv_remark}-{$from_id}-{$rnd}";
    $remark = $payInfo['description']; 
    
    if($portType == "auto"){
        file_put_contents('settings/temp.txt',$port.'-'.$last_num);
    }else{
        $port = rand(1111,65000);
    }
    
    if($inbound_id == 0){    
        if($serverType == "marzban"){
            $response = kzmPanelCall($server_id,$remark,fn()=>addMarzbanUser($server_id, $remark, $volume, $days, $fid));
            if(!$response->success){
                if($response->msg == "User already exists"){
                    $remark .= rand(1111,99999);
                    $response = kzmPanelCall($server_id,$remark,fn()=>addMarzbanUser($server_id, $remark, $volume, $days, $fid));
                }
            }
        }else{
            $response = kzmPanelCall($server_id,$remark,fn()=>addUser($server_id, $uniqid, $protocol, $port, $expire_microdate, $remark, $volume, $netType, 'none', $rahgozar, $fid)); 
            if(!$response->success){
                if(strstr($response->msg, "Duplicate email")) $remark .= RandomString();
                elseif(strstr($response->msg, "Port already exists")) $port = rand(1111,65000);
                
                $response = kzmPanelCall($server_id,$remark,fn()=>addUser($server_id, $uniqid, $protocol, $port, $expire_microdate, $remark, $volume, $netType, 'none', $rahgozar, $fid));
            }
        }
    }else {
        $response = kzmPanelCall($server_id,$remark,fn()=>addInboundAccount($server_id, $uniqid, $inbound_id, $expire_microdate, $remark, $volume, $limitip, null, $fid)); 
        if(!$response->success){
            if(strstr($response->msg, "Duplicate email")) $remark .= RandomString();

            $response = kzmPanelCall($server_id,$remark,fn()=>addInboundAccount($server_id, $uniqid, $inbound_id, $expire_microdate, $remark, $volume, $limitip, null, $fid));
        } 
    }
    
    if(is_null($response)){
        alert('');
        exit;
    }
	if($response == "inbound not Found"){
        alert("❌ | 🥺 سطر (inbound) با آیدی $inbound_id تو این سرور وجود نداره ، مدیر رو در جریان بزار ...");
		exit;
	}
	if(!$response->success){
        alert('❌با خطا مواجه شدید لطفا مجدد تلاش کنید اگر باز هم خطا گرفتید به پشتیبان پیام دهید .');
        sendMessage("خطای سرور {$serverInfo['title']}:\n\n" . ($response->msg), null, null, $admin);
        exit;
    }
    alert($mainValues['sending_config_to_user']);
    
    
    include 'phpqrcode/qrlib.php';
    
    if($serverType == "marzban"){
        $uniqid = $token = str_replace("/sub/", "", $response->sub_link);
        $subLink = $botState['subLinkState'] == "on"?$panelUrl . $response->sub_link:"";
        $vraylink = [$subLink];
        $vray_link = json_encode($response->vray_links);
    }
    else{
        $token = RandomString(30);
        $subLink = $botState['subLinkState']=="on"?$botUrl . "settings/subLink.php?token=" . $token:"";
    
        $vraylink = getConnectionLink($server_id, $uniqid, $protocol, $remark, $port, $netType, $inbound_id, $rahgozar, $customPath, $customPort, $customSni);
        $vray_link = json_encode($vraylink);
    }
    delMessage();
    define('IMAGE_WIDTH',540);
    define('IMAGE_HEIGHT',540);
    foreach($vraylink as $link){
        $acc_text = "
😍 سفارش جدید شما
📡 پروتکل: $protocol
🔮 نام سرویس: $remark
🔋حجم سرویس: $volume گیگ
⏰ مدت سرویس: $days روز⁮⁮ ⁮⁮
" . ($botState['configLinkState'] != "off" && $serverType != "marzban"?"
💝 config : <code>$link</code>":"");
if($botState['subLinkState'] == "on") $acc_text .= "
🌐 subscription : <code>$subLink</code>"; 
    
        $file = RandomString() .".png";
        $ecc = 'L';
        $pixel_Size = 11;
        $frame_Size = 0;
        
        QRcode::png($link, $file, $ecc, $pixel_Size, $frame_Size);
    	addBorderImage($file);
    	
        $backgroundImage = imagecreatefromjpeg("settings/QRCode.jpg");
        $qrImage = imagecreatefrompng($file);
        
        $qrSize = array('width' => imagesx($qrImage), 'height' => imagesy($qrImage));
        imagecopy($backgroundImage, $qrImage, 300, 300 , 0, 0, $qrSize['width'], $qrSize['height']);
        imagepng($backgroundImage, $file);
        imagedestroy($backgroundImage);
        imagedestroy($qrImage);

    	sendPhoto($botUrl . $file, $acc_text,json_encode(['inline_keyboard'=>[[['text'=>$buttonValues['back_to_main'],'callback_data'=>"mainMenu"]]]]),"HTML", $uid);
        unlink($file);
    }

    
    
    $agentBought = $payInfo['agent_bought'];
	$stmt = $connection->prepare("INSERT INTO `orders_list` 
	    (`userid`, `token`, `transid`, `fileid`, `server_id`, `inbound_id`, `remark`, `uuid`, `protocol`, `expire_date`, `link`, `amount`, `status`, `date`, `notif`, `rahgozar`, `agent_bought`)
	    VALUES (?, ?, '', ?, ?, ?, ?, ?, ?, ?, ?, ?,1, ?, 0, ?, ?);");
    $stmt->bind_param("ssiiisssisiiii", $uid, $token, $fid, $server_id, $inbound_id, $remark, $uniqid, $protocol, $expire_date, $vray_link, $price, $date, $rahgozar, $agentBought);
    $stmt->execute();
    $order = $stmt->get_result(); 
    $stmt->close();
    
    if($inbound_id == 0) {
        $stmt = $connection->prepare("UPDATE `server_info` SET `ucount` = `ucount` - 1 WHERE `id`=?");
        $stmt->bind_param("i", $server_id);
        $stmt->execute();
        $stmt->close();
    }else{
        $stmt = $connection->prepare("UPDATE `server_plans` SET `acount` = `acount` - 1 WHERE id=?");
        $stmt->bind_param("i", $fid);
        $stmt->execute();
        $stmt->close();
    }

    $keys = json_encode(['inline_keyboard'=>[
        [
            ['text'=>"بنازم خرید جدید ❤️",'callback_data'=>"wizwizch"]
        ],
        ]]);
    $msg = str_replace(['TYPE', 'USER-ID', 'USERNAME', 'NAME', 'PRICE', 'REMARK', 'VOLUME', 'DAYS'],
                ['کیف پول', $from_id, $username, $first_name, $price, $remark,$volume, $days], $mainValues['buy_custom_account_request']);
    ownerSaleReport($from_id,$price,"خرید سفارشی", "کیف پول",$remark,$volume,$days,$file_detail["title"]??"",$serverTitle??"");
}
if(preg_match('/^showQr(Sub|Config)(\d+)/',$data,$match)){
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `userid`=? AND `id`=?");
    $stmt->bind_param("si", $from_id, $match[2]);
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    include 'phpqrcode/qrlib.php';
    define('IMAGE_WIDTH',540);
    define('IMAGE_HEIGHT',540);
    if($match[1] == "Sub"){
        $subLink = $botUrl . "settings/subLink.php?token=" . $order['token'];
        $file = RandomString() .".png";
        $ecc = 'L';
        $pixel_Size = 11;
        $frame_Size = 0;
        
        QRcode::png($subLink, $file, $ecc, $pixel_Size, $frame_Size);
    	addBorderImage($file);
    	
    	$backgroundImage = imagecreatefromjpeg("settings/QRCode.jpg");
        $qrImage = imagecreatefrompng($file);
        
        $qrSize = array('width' => imagesx($qrImage), 'height' => imagesy($qrImage));
        imagecopy($backgroundImage, $qrImage, 300, 300 , 0, 0, $qrSize['width'], $qrSize['height']);
        imagepng($backgroundImage, $file);
        imagedestroy($backgroundImage);
        imagedestroy($qrImage);

    	sendPhoto($botUrl . $file, $acc_text,json_encode(['inline_keyboard'=>[[['text'=>$buttonValues['back_to_main'],'callback_data'=>"mainMenu"]]]]),"HTML", $uid);
        unlink($file);
    }
    elseif($match[1] == "Config"){

        
        
        $vraylink = json_decode($order['link'],true);
        define('IMAGE_WIDTH',540);
        define('IMAGE_HEIGHT',540);
        foreach($vraylink as $vray_link){
            $file = RandomString() .".png";
            $ecc = 'L';
            $pixel_Size = 11;
            $frame_Size = 0;
            
            QRcode::png($vray_link, $file, $ecc, $pixel_Size, $frame_Size);
        	addBorderImage($file);
            	
        	$backgroundImage = imagecreatefromjpeg("settings/QRCode.jpg");
            $qrImage = imagecreatefrompng($file);
            
            $qrSize = array('width' => imagesx($qrImage), 'height' => imagesy($qrImage));
            imagecopy($backgroundImage, $qrImage, 300, 300 , 0, 0, $qrSize['width'], $qrSize['height']);
            imagepng($backgroundImage, $file);
            imagedestroy($backgroundImage);
            imagedestroy($qrImage);
            
        	sendPhoto($botUrl . $file, $acc_text,json_encode(['inline_keyboard'=>[[['text'=>$buttonValues['back_to_main'],'callback_data'=>"mainMenu"]]]]),"HTML", $uid);
            unlink($file);
        }
    }
}
if(preg_match('/payCustomWithCartToCart(.*)/',$data, $match)) {
    $candidate=kzmPaymentRow($match[1]);
    if(!$candidate || (string)$candidate['user_id']!==(string)$from_id || $candidate['state']!=='pending') kzmStop('سفارش قابل پرداخت نیست.');
    if(!empty($candidate['payid'])) kzmStop('برای این سفارش قبلاً درگاه پرداخت ایجاد شده است.');

    $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
    $stmt->bind_param("s", $match[1]);
    $stmt->execute();
    $payInfo = $stmt->get_result();
    $stmt->close();

    if($payInfo->num_rows == 0){
        $text = "/start";
        $data = "";
        delMessage();
        goto GOTOSTART;
    }
    $payInfo = $payInfo->fetch_assoc();
    
    $fid = $payInfo['plan_id'];
    
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?");
    $stmt->bind_param("i", $fid);
    $stmt->execute();
    $file_detail = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    $server_id = $file_detail['server_id'];
    $acount = $file_detail['acount'];
    $inbound_id = $file_detail['inbound_id'];


    if($acount == 0 and $inbound_id != 0){
        alert($mainValues['out_of_connection_capacity']);
        exit;
    }
    if($inbound_id == 0) {
        $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
        $stmt->bind_param("i", $server_id);
        $stmt->execute();
        $server_info = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if($server_info['ucount'] <= 0) {
            alert($mainValues['out_of_server_capacity']);
            exit;
        }
    }else{
        if($acount != 0 && $acount <= 0){
            sendMessage(str_replace("AMOUNT", $acount, $mainValues['can_create_specific_account']));
            exit();
        }
    }
    
    setUser($data);
    delMessage();
    sendMessage(str_replace(["ACCOUNT-NUMBER", "HOLDER-NAME"],[$paymentKeys['bankAccount'],$paymentKeys['holderName']], $mainValues['buy_account_cart_to_cart']),$cancelKey, "HTML");
    exit;
}
if(preg_match('/payCustomWithCartToCart(.*)/',$userInfo['step'], $match) and $text != $buttonValues['cancel']){
    if(isset($update->message->photo)){
        $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
        $stmt->bind_param("s", $match[1]);
        $stmt->execute();
        $payInfo = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        
        $fid = $payInfo['plan_id'];
        $volume = $payInfo['volume'];
        $days = $payInfo['day'];
        
        setUser();
        $uid = $userInfo['userid'];
        $name = $userInfo['name'];
        $username = $userInfo['username'];
    
        $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?");
        $stmt->bind_param("i", $fid);
        $stmt->execute();
        $res = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    
        $stmt = $connection->prepare("SELECT * FROM `server_categories` WHERE `id`=?");
        $stmt->bind_param("i", $res['catid']);
        $stmt->execute();
        $catname = $stmt->get_result()->fetch_assoc()['title'];
        $stmt->close();
        $filename = $catname." ".$res['title']; 
        $fileprice = $payInfo['price'];
        $remark = $payInfo['description'];
        


        $msg = str_replace(['TYPE', 'USER-ID', 'USERNAME', 'NAME', 'PRICE', 'REMARK', 'VOLUME', 'DAYS'],
                            ["کارت به کارت", $from_id, $username, $first_name, $fileprice, $remark,$volume, $days], $mainValues['buy_custom_account_request']);
        $keyboard = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $buttonValues['approve'], 'callback_data' => "accCustom" . $match[1]],
                    ['text' => $buttonValues['decline'], 'callback_data' => "decline$uid"]
                ]
            ]
        ]);
		$chatidd = receiptSupportId();
        $res = kzmReceiptSend($match[1],$fileid,$msg,$keyboard,$chatidd);
        setUser();
        sendMessage($mainValues['order_buy_sent'],$removeKeyboard);
        sendMessage($mainValues['reached_main_menu'],getMainKeys());
    }else{
        sendMessage($mainValues['please_send_only_image']);
    }
}
if(preg_match('/^accCustom(.+)$/D',$data, $match) && receiptOperator() and $text != $buttonValues['cancel']){
    kzmApproveCustom($match);
}
if(preg_match('/^payWithWallet(.+)$/D',$data, $match)){
    $payInfo=kzmPaymentClaim($match[1], 'wallet', '/^(?:BUY_SUB|RENEW_SCONFIG)$/D');
    setUser(); $userInfo['step']='none';
$uid = $from_id;
    $fid = $payInfo['plan_id'];
    $acctxt = '';
    
    
    
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?");
    $stmt->bind_param("i", $fid);
    $stmt->execute();
    $file_detail = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!is_array($file_detail)) kzmStop("اطلاعات سفارش یا سرور یافت نشد.");

    $days = $file_detail['days'];
    $date = time();
    $expire_microdate = floor(microtime(true) * 1000) + (864000 * $days * 100);
    $expire_date = $date + (86400 * $days);
    $type = $file_detail['type'];
    $volume = $file_detail['volume'];
    $protocol = $file_detail['protocol'];
    $rahgozar = $file_detail['rahgozar'];
    $customPath = $file_detail['custom_path'];
    $price = $payInfo['price'];
    $customPort = $file_detail['custom_port'];
    $customSni = $file_detail['custom_sni'];
    
    

    

    
    
    $server_id = $file_detail['server_id'];
    $netType = $file_detail['type'];
    $acount = $file_detail['acount'];
    $inbound_id = $file_detail['inbound_id'];
    $limitip = $file_detail['limitip'];


    if($payInfo['type'] == "RENEW_SCONFIG"){
        $configInfo = json_decode($payInfo['description'],true);
        $uuid = $configInfo['uuid'];
        $remark = $configInfo['remark'];
        $isMarzban = $configInfo['marzban'];
        
        $inbound_id = $payInfo['volume']; 
        
        if($isMarzban){
            $response = kzmPanelCall($server_id,$remark,fn()=>editMarzbanConfig($server_id, ['remark'=>$remark, 'days'=>$days, 'volume' => $volume]));
        }else{
            if($inbound_id > 0)
                $response = kzmPanelCall($server_id,$remark,fn()=>editClientTraffic($server_id, $inbound_id, $uuid, $volume, $days, "renew"));
            else
                $response = kzmPanelCall($server_id,$remark,fn()=>editInboundTraffic($server_id, $uuid, $volume, $days, "renew"));
        }
        
    	if(is_null($response)){
    		alert('🔻مشکل فنی در اتصال به سرور. لطفا به مدیریت اطلاع بدید',true);
    		exit;
    	}
    	$stmt = $connection->prepare("INSERT INTO `increase_order` VALUES (NULL, ?, ?, ?, ?, ?, ?);");
    	$stmt->bind_param("iiisii", $uid, $server_id, $inbound_id, $remark, $price, $time);
    	$stmt->execute();
    	$stmt->close();
        $keys = json_encode(['inline_keyboard'=>[
            [
                ['text'=>$buttonValues['back_to_main'],'callback_data'=>"mainMenu"]
            ],
            ]]);
        editText($message_id,"✅سرویس $remark با موفقیت تمدید شد",$keys);
    }else{
        $accountCount = $payInfo['agent_count']!=0?$payInfo['agent_count']:1;
        
        if($acount == 0 and $inbound_id != 0){
            alert($mainValues['out_of_connection_capacity']);
            exit;
        }
        if($inbound_id == 0) {
            $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
            $stmt->bind_param("i", $server_id);
            $stmt->execute();
            $server_info = $stmt->get_result()->fetch_assoc();
            $stmt->close();
    if(!is_array($server_info)) kzmStop("اطلاعات سفارش یا سرور یافت نشد.");
    
            if($server_info['ucount'] <= 0) {
                alert($mainValues['out_of_server_capacity']);
                exit;
            }
        }        
    
        $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
        $stmt->bind_param("i", $server_id);
        $stmt->execute();
        $serverInfo = $stmt->get_result()->fetch_assoc();
        $srv_remark = $serverInfo['remark'];
        $serverTitle = $serverInfo['title'];
        $stmt->close();
    
        $stmt = $connection->prepare("SELECT * FROM `server_config` WHERE `id`=?");
        $stmt->bind_param("i", $server_id);
        $stmt->execute();
        $serverConfig = $stmt->get_result()->fetch_assoc();
        $portType = $serverConfig['port_type'];
        $serverType = $serverConfig['type'];
        $panelUrl = $serverConfig['panel_url'];
        $stmt->close();

        include 'phpqrcode/qrlib.php';
        $msg = $message_id;

        $agent_bought = $payInfo['agent_bought'];
	    $eachPrice = $price / $accountCount;

        alert($mainValues['sending_config_to_user']);
        define('IMAGE_WIDTH',540);
        define('IMAGE_HEIGHT',540);
        for($i = 1; $i <= $accountCount; $i++){
            $uniqid = generateRandomString(42,$protocol); 
        
            $savedinfo = file_get_contents('settings/temp.txt');
            $savedinfo = explode('-',$savedinfo);
            $port = $savedinfo[0] + 1;
            $last_num = $savedinfo[1] + 1;
        
        
            if($botState['remark'] == "digits"){
                $rnd = rand(10000,99999);
                $remark = "{$srv_remark}-{$rnd}";
            }
            elseif($botState['remark'] == "manual"){
                $remark = $payInfo['description'];
            }
            else{
                $rnd = rand(1111,99999);
                $remark = "{$srv_remark}-{$from_id}-{$rnd}";
            }
        
            if($portType == "auto"){
                file_put_contents('settings/temp.txt',$port.'-'.$last_num);
            }else{
                $port = rand(1111,65000);
            }
        
            if($inbound_id == 0){    
                if($serverType == "marzban"){
                    $response = kzmPanelCall($server_id,$remark,fn()=>addMarzbanUser($server_id, $remark, $volume, $days, $fid));
                    if(!$response->success){
                        if($response->msg == "User already exists"){
                            $remark .= rand(1111,99999);
                            $response = kzmPanelCall($server_id,$remark,fn()=>addMarzbanUser($server_id, $remark, $volume, $days, $fid));
                        }
                    }
                }
                else{
                    $response = kzmPanelCall($server_id,$remark,fn()=>addUser($server_id, $uniqid, $protocol, $port, $expire_microdate, $remark, $volume, $netType, 'none', $rahgozar, $fid)); 
                    if(!$response->success){
                        if(strstr($response->msg, "Duplicate email")) $remark .= RandomString();
                        elseif(strstr($response->msg, "Port already exists")) $port = rand(1111,65000);

                        $response = kzmPanelCall($server_id,$remark,fn()=>addUser($server_id, $uniqid, $protocol, $port, $expire_microdate, $remark, $volume, $netType, 'none', $rahgozar, $fid));
                    }
                }
            }else {
                $response = kzmPanelCall($server_id,$remark,fn()=>addInboundAccount($server_id, $uniqid, $inbound_id, $expire_microdate, $remark, $volume, $limitip, null, $fid)); 
                if(!$response->success){
                    if(strstr($response->msg, "Duplicate email")) $remark .= RandomString();

                    $response = kzmPanelCall($server_id,$remark,fn()=>addInboundAccount($server_id, $uniqid, $inbound_id, $expire_microdate, $remark, $volume, $limitip, null, $fid));
                } 
            }
            if(is_null($response)){
                sendMessage('❌ اتصال به سرور برقرار نیست لطفا به پشتیبان اطلاع دهید.');
                exit;
            }
        	if($response == "inbound not Found"){
                sendMessage("❌ | 🥺 سطر (inbound) با آیدی $inbound_id تو این سرور وجود نداره ، مدیر رو در جریان بزار ...");
        		exit;
        	}
        	if(!$response->success){
                sendMessage('❌با خطا مواجه شدید لطفا مجدد تلاش کنید اگر باز هم خطا گرفتید به پشتیبان پیام دهید .');
                sendMessage("خطای سرور {$serverInfo['title']}:\n\n" . ($response->msg), null, null, $admin);
                exit;
            }
        
        
            if($serverType == "marzban"){
                $uniqid = $token = str_replace("/sub/", "", $response->sub_link);
                $subLink = $botState['subLinkState'] == "on"?$panelUrl . $response->sub_link:"";
                $vraylink = [$subLink];
                $vray_link= json_encode($response->vray_links);
            }
            else{
                $token = RandomString(30);
                $vraylink = getConnectionLink($server_id, $uniqid, $protocol, $remark, $port, $netType, $inbound_id, $rahgozar, $customPath, $customPort, $customSni);
                $vray_link= json_encode($vraylink);
                $subLink = $botState['subLinkState']=="on"?$botUrl . "settings/subLink.php?token=" . $token:"";
            }

            foreach($vraylink as $link){
                $acc_text = "
😍 سفارش جدید شما
📡 پروتکل: $protocol
🔮 نام سرویس: $remark
🔋حجم سرویس: $volume گیگ
⏰ مدت سرویس: $days روز⁮⁮ ⁮⁮
" . ($botState['configLinkState'] != "off" && $serverType != "marzban"?"
💝 config : <code>$link</code>":"");
if($botState['subLinkState'] == "on") $acc_text .= "
\n🌐 subscription : <code>$subLink</code>";
            
                $file = RandomString() .".png";
                $ecc = 'L';
                $pixel_Size = 11;
                $frame_Size = 0;
                
                QRcode::png($link, $file, $ecc, $pixel_Size, $frame_Size);
            	addBorderImage($file);
            	
	        	$backgroundImage = imagecreatefromjpeg("settings/QRCode.jpg");
                $qrImage = imagecreatefrompng($file);
                
                $qrSize = array('width' => imagesx($qrImage), 'height' => imagesy($qrImage));
                imagecopy($backgroundImage, $qrImage, 300, 300 , 0, 0, $qrSize['width'], $qrSize['height']);
                imagepng($backgroundImage, $file);
                imagedestroy($backgroundImage);
                imagedestroy($qrImage);

            	sendPhoto($botUrl . $file, $acc_text,json_encode(['inline_keyboard'=>[[['text'=>$buttonValues['back_to_main'],'callback_data'=>"mainMenu"]]]]),"HTML", $uid);
                unlink($file);
            }
            
        	$stmt = $connection->prepare("INSERT INTO `orders_list` 
        	    (`userid`, `token`, `transid`, `fileid`, `server_id`, `inbound_id`, `remark`, `uuid`, `protocol`, `expire_date`, `link`, `amount`, `status`, `date`, `notif`, `rahgozar`, `agent_bought`)
        	    VALUES (?, ?, '', ?, ?, ?, ?, ?, ?, ?, ?, ?,1, ?, 0, ?, ?);");
            $stmt->bind_param("ssiiisssisiiii", $uid, $token, $fid, $server_id, $inbound_id, $remark, $uniqid, $protocol, $expire_date, $vray_link, $eachPrice, $date, $rahgozar, $agent_bought);
            $stmt->execute();
            $order = $stmt->get_result(); 
            $stmt->close();
        }
    
        delMessage($msg);
        if($inbound_id == 0) {
            $stmt = $connection->prepare("UPDATE `server_info` SET `ucount` = `ucount` - ? WHERE `id`=?");
            $stmt->bind_param("ii", $accountCount, $server_id);
            $stmt->execute();
            $stmt->close();
        }else{
            $stmt = $connection->prepare("UPDATE `server_plans` SET `acount` = `acount` - ? WHERE id=?");
            $stmt->bind_param("ii", $accountCount, $fid);
            $stmt->execute();
            $stmt->close();
        }
    }
    
    
    $keys = json_encode(['inline_keyboard'=>[
        [
            ['text'=>"بنازم خرید جدید ❤️",'callback_data'=>"wizwizch"]
        ],
        ]]);
    if($payInfo['type'] == "RENEW_SCONFIG"){$msg = str_replace(['TYPE', 'USER-ID', 'USERNAME', 'NAME', 'PRICE', 'REMARK', 'VOLUME', 'DAYS'],
                ['کیف پول', $from_id, $username, $first_name, $price, $remark,$volume, $days], $mainValues['renew_account_request_message']);}
    else{$msg = str_replace(['SERVERNAME', 'TYPE', 'USER-ID', 'USERNAME', 'NAME', 'PRICE', 'REMARK', 'VOLUME', 'DAYS'],
                [$serverTitle, 'کیف پول', $from_id, $username, $first_name, $price, $remark,$volume, $days], $mainValues['buy_new_account_request']);}

    ownerSaleReport($uid,$price,($payInfo['type']==="RENEW_SCONFIG"?"تمدید":"خرید"), "کیف پول",$remark,$volume,$days,$file_detail["title"]??"",$serverTitle??"");
}
if(preg_match('/payWithCartToCart(.*)/',$data,$match)) {
    $candidate=kzmPaymentRow($match[1]);
    if(!$candidate || (string)$candidate['user_id']!==(string)$from_id || $candidate['state']!=='pending') kzmStop('سفارش قابل پرداخت نیست.');
    if(!empty($candidate['payid'])) kzmStop('برای این سفارش قبلاً درگاه پرداخت ایجاد شده است.');

    $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
    $stmt->bind_param("s", $match[1]);
    $stmt->execute();
    $payInfo = $stmt->get_result();
    $stmt->close();

    if($payInfo->num_rows == 0){
        $text = "/start";
        $data = "";
        delMessage();
        goto GOTOSTART;
    }
    $payInfo = $payInfo->fetch_assoc();
    
    $fid = $payInfo['plan_id'];
    
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?");
    $stmt->bind_param("i", $fid);
    $stmt->execute();
    $file_detail = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    $server_id = $file_detail['server_id'];
    $acount = $file_detail['acount'];
    $inbound_id = $file_detail['inbound_id'];

    if($payInfo['type'] != "RENEW_SCONFIG"){
        if($acount == 0 and $inbound_id != 0){
            alert($mainValues['out_of_connection_capacity']);
            exit;
        }
        if($inbound_id == 0) {
            $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
            $stmt->bind_param("i", $server_id);
            $stmt->execute();
            $server_info = $stmt->get_result()->fetch_assoc();
            $stmt->close();
    
            if($server_info['ucount'] <= 0) {
                alert($mainValues['out_of_server_capacity']);
                exit;
            }
        }else{
            if($acount <= 0){
                alert(str_replace("AMOUNT", $acount, $mainValues['can_create_specific_account']));
                exit();
            }
        }
    }
    
    setUser($data);
    delMessage();
    sendMessage(str_replace(["ACCOUNT-NUMBER", "HOLDER-NAME"],[$paymentKeys['bankAccount'],$paymentKeys['holderName']], $mainValues['buy_account_cart_to_cart']),$cancelKey, "HTML");
    exit;
}
if(preg_match('/payWithCartToCart(.*)/',$userInfo['step'], $match) and $text != $buttonValues['cancel']){
    if(isset($update->message->photo)){
        $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
        $stmt->bind_param("s", $match[1]);
        $stmt->execute();
        $payInfo = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        
        
        $fid = $payInfo['plan_id'];
        setUser();
        $uid = $userInfo['userid'];
        $name = $userInfo['name'];
        $username = $userInfo['username'];
    
        $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?");
        $stmt->bind_param("i", $fid);
        $stmt->execute();
        $res = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $days = $res['days'];
        $volume = $res['volume'];
        
        $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
        $stmt->bind_param("i", $res['server_id']);
        $stmt->execute();
        $serverInfo = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $serverTitle = $serverInfo['title'];
    
        if($payInfo['type'] == "RENEW_SCONFIG"){
            $configInfo = json_decode($payInfo['description'],true);
            $filename = $configInfo['remark'];
        }else{
            $stmt = $connection->prepare("SELECT * FROM `server_categories` WHERE `id`=?");
            $stmt->bind_param("i", $res['catid']);
            $stmt->execute();
            $catname = $stmt->get_result()->fetch_assoc()['title'];
            $stmt->close();
            $filename = $catname." ".$res['title']; 
        }
        $fileprice = $payInfo['price'];
    


        if($payInfo['agent_count'] != 0) $msg = str_replace(['ACCOUNT-COUNT', 'TYPE', 'USER-ID', "USERNAME", "NAME", "PRICE", "REMARK"],[$payInfo['agent_count'], 'کارت به کارت', $from_id, $username, $name, $fileprice, $filename], $mainValues['buy_new_much_account_request']);
        else $msg = str_replace(['SERVERNAME', 'TYPE', 'USER-ID', "USERNAME", "NAME", "PRICE", "REMARK", "VOLUME", "DAYS"],[$serverTitle, 'کارت به کارت', $from_id, $username, $name, $fileprice, $filename, $volume, $days], $mainValues['buy_new_account_request']);

        $keyboard = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $buttonValues['approve'], 'callback_data' => "accept" . $match[1] ],
                    ['text' => $buttonValues['decline'], 'callback_data' => "decline$uid"]
                ]
            ]
        ]);
        setUser('', 'temp');
		$chatidd = receiptSupportId();
        $res = kzmReceiptSend($match[1],$fileid,$msg,$keyboard,$chatidd);
        setUser();
        sendMessage($mainValues['order_buy_sent'],$removeKeyboard);
        sendMessage($mainValues['reached_main_menu'],getMainKeys());
    }else{
        sendMessage($mainValues['please_send_only_image']);
    }
}
if($data=="availableServers"){
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `acount` != 0 AND `inbound_id` != 0");
    $stmt->execute();
    $serversList = $stmt->get_result();
    $stmt->close();

    $keys = array();
    $keys[] = [
        ['text'=>"تعداد باقیمانده",'callback_data'=>"wizwizch"],
        ['text'=>"پلن",'callback_data'=>"wizwizch"],
        ['text'=>'سرور','callback_data'=>"wizwizch"]
        ];
    while($file_detail = $serversList->fetch_assoc()){
        $days = $file_detail['days'];
        $title = $file_detail['title'];
        $server_id = $file_detail['server_id'];
        $acount = $file_detail['acount'];
        $inbound_id = $file_detail['inbound_id'];
        $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id` = ?");
        $stmt->bind_param("i", $server_id);
        $stmt->execute();
        $name = $stmt->get_result();
        $stmt->close();

        if($name->num_rows>0){
            $name = $name->fetch_assoc()['title'];
            
            $keys[] = [
                ['text'=>$acount . " اکانت",'callback_data'=>"wizwizch"],
                ['text'=>$title??" ",'callback_data'=>"wizwizch"],
                ['text'=>$name??" ",'callback_data'=>"wizwizch"]
                ];
        }
    }
    $keys[] = [['text'=>$buttonValues['back_button'],'callback_data'=>"mainMenu"]];
    $keys = json_encode(['inline_keyboard'=>$keys]);
    editText($message_id, "🟢 | موجودی پلن اشتراکی:", $keys);
}
if($data=="availableServers2"){
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `inbound_id` = 0");
    $stmt->execute();
    $serversList = $stmt->get_result();
    $stmt->close();

    $keys = array();
    $keys[] = [
        ['text'=>"تعداد باقیمانده",'callback_data'=>"wizwizch"],
        ['text'=>'سرور','callback_data'=>"wizwizch"]
        ];
    while($file_detail2 = $serversList->fetch_assoc()){
        $days2 = $file_detail2['days'];
        $title2 = $file_detail2['title'];
        $server_id2 = $file_detail2['server_id'];
        $inbound_id2 = $file_detail2['inbound_id'];
        
        $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id` = ?");
        $stmt->bind_param("i", $server_id2);
        $stmt->execute();
        $name = $stmt->get_result();
        $stmt->close();

        if($name->num_rows>0){
            $sInfo = $name->fetch_assoc();
            $name = $sInfo['title'];
            $acount2 = $sInfo['ucount'];
            
            $keys[] = [
                ['text'=>$acount2 . " اکانت",'callback_data'=>"wizwizch"],
                ['text'=>$title2??" ",'callback_data'=>"wizwizch"],
                ];
        }
    }
    $keys[] = [['text'=>$buttonValues['back_button'],'callback_data'=>"mainMenu"]];
    $keys = json_encode(['inline_keyboard'=>$keys]);
    editText($message_id, "🟢 | موجودی پلن اختصاصی:", $keys);
}
if($data=="agencySettings" && $userInfo['is_agent'] == 1){
    editText($message_id, $mainValues['agent_setting_message'] ,getAgentKeys());
}
if($data=="requestAgency"){
    if($userInfo['is_agent'] == 2){
        alert($mainValues['agency_request_already_sent']);
    }elseif($userInfo['is_agent'] == 0){
        $msg = str_replace(["USERNAME", "NAME", "USERID"], [$username, $first_name, $from_id], $mainValues['request_agency_message']);
        sendMessage($msg, json_encode(['inline_keyboard'=>[
            [
                ['text' => $buttonValues['approve'], 'callback_data' => "agencyApprove" . $from_id ],
                ['text' => $buttonValues['decline'], 'callback_data' => "agencyDecline" . $from_id]
            ]
            ]]), null, $admin);
        setUser(2, 'is_agent');
        alert($mainValues['agency_request_sent']);
    }elseif($userInfo['is_agent'] == -1) alert($mainValues['agency_request_declined']);
    elseif($userInfo['is_agent'] == 1) editText($message_id,"لطفا یکی از کلید های زیر را انتخاب کنید",getMainKeys());
}
if(preg_match('/^agencyDecline(\d+)/',$data,$match) && (kzmIsManager())){
    editKeys(json_encode(['inline_keyboard'=>[
        [['text'=>$buttonValues['declined'],'callback_data'=>"wizwizch"]]
        ]]));
    sendMessage($mainValues['agency_request_declined'], null,null,$match[1]);
    setUser(-1, 'is_agent', $match[1]);
}
if(preg_match('/^agencyApprove(\d+)/',$data,$match) && (kzmIsManager())){
    setUser($data . "_" . $message_id);
    $rewardCfg=kzmRSettings();
    sendMessage('درصد تخفیف (۰ تا ۵۰). '.($rewardCfg['agent_club']?'حداقل پایه عمومی همکاری: '.$rewardCfg['agent_base'].'٪':'درصد اختصاصی شما بدون پاداش باشگاه اعمال می‌شود.'),$cancelKey);
}
if(preg_match('/^agencyApprove(\d+)_(\d+)/',$userInfo['step'],$match) && $text != $buttonValues['cancel'] && (kzmIsManager())){
    if(preg_match('/^(?:[0-9]|[1-4][0-9]|50)$/D',(string)$text)){
        editKeys(json_encode(['inline_keyboard'=>[
            [['text'=>$buttonValues['approved'],'callback_data'=>"wizwizch"]]
            ]]), $match[2]);
        sendMessage($mainValues['saved_successfuly']);
        setUser();
        $discount = json_encode(['normal'=>$text]);
        $stmt = $connection->prepare("UPDATE `users` SET `is_agent` = 1, `discount_percent` = ?, `agent_date` = ? WHERE `userid` = ?");
        $stmt->bind_param("sii", $discount, $time, $match[1]);
        $stmt->execute();
        $stmt->close();
        kzmRAuditSafe('approve_agent',(string)$match[1].' | '.$text);
        sendMessage($mainValues['agency_request_approved'], null,null,$match[1]);
    }else sendMessage($mainValues['send_only_number']);
}
if(preg_match('/^accept(.+)$/D',$data, $match) and $text != $buttonValues['cancel'] && receiptOperator()){
    kzmApproveBuy($match);
}
if(preg_match('/^decline(.+)$/D',$data,$match) && receiptOperator()){
    $s=kzmSql("SELECT hash_id FROM pays WHERE message_id=? AND chat_id=? AND state='have_sent'",'ss',(string)$message_id,(string)$from_id);
    $r=$s->get_result(); $row=$r->num_rows===1?$r->fetch_assoc():null; $s->close();
    if(!$row) kzmStop('رسید معتبر یا در انتظار نیست.');
    setUser("declineHash".$row['hash_id']."_".$message_id);
    sendMessage('دلیل رد رسید را وارد کنید.',$cancelKey); exit;
}
if(preg_match('/^declineHash(.+)_(\d+)$/D',$userInfo['step']??'', $match) && receiptOperator() && isset($update->message) && $text != $buttonValues['cancel'] && $text!==''){
    $p=kzmReceiptReject($match[1]); setUser();
    editKeys(json_encode(['inline_keyboard'=>[[['text'=>'❌ رد شد','callback_data'=>'dontsendanymore']]]]),$match[2]);
    sendMessage("رسید شما رد شد: ".$text,null,null,$p['user_id']);
    sendMessage('دلیل رد ثبت شد.',$removeKeyboard);exit;
}
if($data=="supportSection"){
    editText($message_id," جهت تسریع در فرایند رفع مشکل، لینک و یا اسم اشتراک خود را برای پشتیبان ارسال کنید.

👇🏻👇🏻👇🏻👇🏻

https://t.me/configsupporter

ارسال پیام 
👇🏻👇🏻👇🏻👇🏻",
        json_encode(['inline_keyboard'=>[
        [['text'=>$buttonValues['back_button'],'callback_data'=>"mainMenu"]]
        ]]));
}
if($data== "usersNewTicket"){
    $stmt = $connection->prepare("SELECT * FROM `setting` WHERE `type` = 'TICKETS_CATEGORY'");
    $stmt->execute();
    $ticketCategory = $stmt->get_result();
    $stmt->close();
    $keys = array();
    $temp = array();
    if($ticketCategory->num_rows >0){
        while($row = $ticketCategory->fetch_assoc()){
            $ticketName = $row['value'];
            $temp[] = ['text'=>$ticketName,'callback_data'=>"supportCat$ticketName"];
            
            if(count($temp) == 2){
                array_push($keys,$temp);
                $temp = null;
            }
        }
        
        if($temp != null){
            if(count($temp)>0){
                array_push($keys,$temp);
                $temp = null;
            }
        }
        $temp[] = ['text'=>$buttonValues['back_button'],'callback_data'=>"mainMenu"];
        array_push($keys,$temp);
        editText($message_id,"💠لطفا واحد مورد نظر خود را انتخاب نمایید!",json_encode(['inline_keyboard'=>$keys]));
    }else{
        alert("ای وای، ببخشید الان نیستم");
    }
}
if($data == 'dayPlanSettings' and (kzmIsManager())){
    $stmt = $connection->prepare("SELECT * FROM `increase_day`");
    $stmt->execute();
    $res = $stmt->get_result();
    $stmt->close();

    if($res->num_rows == 0){
       editText($message_id, 'لیست پلن های زمانی خالی است ',json_encode([
                'inline_keyboard' => [
                    [['text' => "افزودن پلن زمانی جدید", 'callback_data' =>"addNewDayPlan"]],
                    [['text'=>$buttonValues['back_button'],'callback_data'=>"backplan"]]
                ]
            ]));
        exit;
    }
    $keyboard = [];
    $keyboard[] = [['text'=>"حذف",'callback_data'=>"wizwizch"],['text'=>"قیمت",'callback_data'=>"wizwizch"],['text'=>"تعداد روز",'callback_data'=>"wizwizch"]];
    while($cat = $res->fetch_assoc()){
        $id = $cat['id'];
        $title = $cat['volume'];
        $price=number_format($cat['price']) . " تومان";
        $acount =$cat['acount'];

        $keyboard[] = [['text'=>"❌",'callback_data'=>"deleteDayPlan" . $id],['text'=>$price,'callback_data'=>"changeDayPlanPrice" . $id],['text'=>$title,'callback_data'=>"changeDayPlanDay" . $id]];
    }
    $keyboard[] = [['text' => "افزودن پلن زمانی جدید", 'callback_data' =>"addNewDayPlan"]];
    $keyboard[] = [['text' => $buttonValues['back_button'], 'callback_data' => "backplan"]];
    $msg = ' 📍 برای دیدن جزییات پلن زمانی روی آن بزنید👇';
    
    editText($message_id,$msg,json_encode([
            'inline_keyboard' => $keyboard
        ]));

    exit;
}
if($data=='addNewDayPlan' and (kzmIsManager())){
    setUser($data);
    delMessage();
    sendMessage("تعداد روز و قیمت آن را بصورت زیر وارد کنید :
10-30000

مقدار اول مدت زمان (10) روز
مقدار دوم قیمت (30000) تومان
 ",$cancelKey);exit;
}
if($userInfo['step'] == "addNewDayPlan" and $text != $buttonValues['cancel'] && (kzmIsManager())) {
    $input = explode('-',$text); 
    $volume = $input[0];
    $price = $input[1];
    $stmt = $connection->prepare("INSERT INTO `increase_day` VALUES (NULL, ?, ?)");
    $stmt->bind_param("ii", $volume, $price);
    $stmt->execute();
    $stmt->close();
    
    sendMessage("پلن زمانی جدید با موفقیت اضافه شد",$removeKeyboard);
    sendMessage($mainValues['reached_main_menu'],getAdminKeys());
    setUser();
}
if(preg_match('/^deleteDayPlan(\d+)/',$data,$match) and (kzmIsManager())){
    $stmt = $connection->prepare("DELETE FROM `increase_day` WHERE `id` = ?");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $stmt->close();
    alert("پلن موردنظر با موفقیت حذف شد");
    
    
    $stmt = $connection->prepare("SELECT * FROM `increase_day`");
    $stmt->execute();
    $res = $stmt->get_result();
    $stmt->close();

    if($res->num_rows == 0){
       editText($message_id, 'لیست پلن های زمانی خالی است ',json_encode([
                'inline_keyboard' => [
                    [['text' => "افزودن پلن زمانی جدید", 'callback_data' =>"addNewDayPlan"]],
                    [['text'=>$buttonValues['back_button'],'callback_data'=>"managePanel"]]
                ]
            ]));
        exit;
    }
    $keyboard = [];
    $keyboard[] = [['text'=>"حذف",'callback_data'=>"wizwizch"],['text'=>"قیمت",'callback_data'=>"wizwizch"],['text'=>"تعداد روز",'callback_data'=>"wizwizch"]];
    while($cat = $res->fetch_assoc()){
        $id = $cat['id'];
        $title = $cat['volume'];
        $price=number_format($cat['price']) . " تومان";
        $acount =$cat['acount'];

        $keyboard[] = [['text'=>"❌",'callback_data'=>"deleteDayPlan" . $id],['text'=>$price,'callback_data'=>"changeDayPlanPrice" . $id],['text'=>$title,'callback_data'=>"changeDayPlanDay" . $id]];
    }
    $keyboard[] = [['text' => "افزودن پلن زمانی جدید", 'callback_data' =>"addNewDayPlan"]];
    $keyboard[] = [['text' => $buttonValues['back_button'], 'callback_data' => "managePanel"]];
    $msg = ' 📍 برای دیدن جزییات پلن زمانی روی آن بزنید👇';
    
    editText($message_id,$msg,json_encode([
            'inline_keyboard' => $keyboard
        ]));

    exit;
}
if(preg_match('/^changeDayPlanPrice(\d+)/',$data,$match) and (kzmIsManager())){
    setUser($data);
    delMessage();
    sendMessage("قیمت جدید را وارد کنید:", $cancelKey);
    exit;
}
if(preg_match('/^changeDayPlanPrice(\d+)/',$userInfo['step'],$match) and $text != $buttonValues['cancel']){
    if(is_numeric($text)){
        setUser();
        $stmt = $connection->prepare("UPDATE `increase_day` SET `price` = ? WHERE `id` = ?");
        $stmt->bind_param("ii", $text, $match[1]);
        $stmt->execute();
        $stmt->close();
        
        sendMessage("✅عملیات با موفقیت انجام شد",$removeKeyboard);
        
        $stmt = $connection->prepare("SELECT * FROM `increase_day`");
        $stmt->execute();
        $res = $stmt->get_result();
        $stmt->close();
    
        if($res->num_rows == 0){
           sendMessage( 'لیست پلن های زمانی خالی است ',json_encode([
                    'inline_keyboard' => [
                        [['text' => "افزودن پلن زمانی جدید", 'callback_data' =>"addNewDayPlan"]],
                        [['text'=>$buttonValues['back_button'],'callback_data'=>"managePanel"]]
                    ]
                ]));
            exit;
        }
        $keyboard = [];
        $keyboard[] = [['text'=>"حذف",'callback_data'=>"wizwizch"],['text'=>"قیمت",'callback_data'=>"wizwizch"],['text'=>"تعداد روز",'callback_data'=>"wizwizch"]];
        while($cat = $res->fetch_assoc()){
            $id = $cat['id'];
            $title = $cat['volume'];
            $price=number_format($cat['price']) . " تومان";
            $acount =$cat['acount'];
    
            $keyboard[] = [['text'=>"❌",'callback_data'=>"deleteDayPlan" . $id],['text'=>$price,'callback_data'=>"changeDayPlanPrice" . $id],['text'=>$title,'callback_data'=>"changeDayPlanDay" . $id]];
        }
        $keyboard[] = [['text' => "افزودن پلن زمانی جدید", 'callback_data' =>"addNewDayPlan"]];
        $keyboard[] = [['text' => $buttonValues['back_button'], 'callback_data' => "managePanel"]];
        $msg = ' 📍 برای دیدن جزییات پلن زمانی روی آن بزنید👇';
        
        sendMessage($msg,json_encode([
                'inline_keyboard' => $keyboard
            ]));
    
        
    }else{
        sendMessage("یک مقدار عددی و صحیح وارد کنید");
    }
}
if(preg_match('/^changeDayPlanDay(\d+)/',$data,$match) and (kzmIsManager())){
    setUser($data);
    delMessage();
    sendMessage("روز جدید را وارد کنید:", $cancelKey);
    exit;
}
if(preg_match('/^changeDayPlanDay(\d+)/',$userInfo['step'],$match) && (kzmIsManager()) and $text != $buttonValues['cancel']) {
    setUser();
    $stmt = $connection->prepare("UPDATE `increase_day` SET `volume` = ? WHERE `id` = ?");
    $stmt->bind_param("ii", $text, $match[1]);
    $stmt->execute();
    $stmt->close();

    sendMessage("✅عملیات با موفقیت انجام شد",$removeKeyboard);
    
    $stmt = $connection->prepare("SELECT * FROM `increase_day`");
    $stmt->execute();
    $res = $stmt->get_result();
    $stmt->close();

    if($res->num_rows == 0){
       sendMessage( 'لیست پلن های زمانی خالی است ',json_encode([
                'inline_keyboard' => [
                    [['text' => "افزودن پلن زمانی جدید", 'callback_data' =>"addNewDayPlan"]],
                    [['text'=>$buttonValues['back_button'],'callback_data'=>"managePanel"]]
                ]
            ]));
        exit;
    }
    $keyboard = [];
    $keyboard[] = [['text'=>"حذف",'callback_data'=>"wizwizch"],['text'=>"قیمت",'callback_data'=>"wizwizch"],['text'=>"تعداد روز",'callback_data'=>"wizwizch"]];
    while($cat = $res->fetch_assoc()){
        $id = $cat['id'];
        $title = $cat['volume'];
        $price=number_format($cat['price']) . " تومان";
        $acount =$cat['acount'];

        $keyboard[] = [['text'=>"❌",'callback_data'=>"deleteDayPlan" . $id],['text'=>$price,'callback_data'=>"changeDayPlanPrice" . $id],['text'=>$title,'callback_data'=>"changeDayPlanDay" . $id]];
    }
    $keyboard[] = [['text' => "افزودن پلن زمانی جدید", 'callback_data' =>"addNewDayPlan"]];
    $keyboard[] = [['text' => $buttonValues['back_button'], 'callback_data' => "managePanel"]];
    $msg = ' 📍 برای دیدن جزییات پلن زمانی روی آن بزنید👇';
    
    sendMessage($msg,json_encode([
            'inline_keyboard' => $keyboard
        ]));

    
}
if($data == 'volumePlanSettings' and (kzmIsManager())){
    $stmt = $connection->prepare("SELECT * FROM `increase_plan`");
    $stmt->execute();
    $plans = $stmt->get_result();
    $stmt->close();
    
    if($plans->num_rows == 0){
       editText($message_id, 'لیست پلن های حجمی خالی است ',json_encode([
                'inline_keyboard' => [
                    [['text' => "افزودن پلن حجمی جدید", 'callback_data' =>"addNewVolumePlan"]],
                    [['text' => $buttonValues['back_button'],'callback_data'=>"backplan"]]
                    ]]));
        exit;
    }
    $keyboard = [];
    $keyboard[] = [['text'=>"حذف",'callback_data'=>"wizwizch"],['text'=>"قیمت",'callback_data'=>"wizwizch"],['text'=>"مقدار حجم",'callback_data'=>"wizwizch"]];
    while ($cat = $plans->fetch_assoc()){
        $id = $cat['id'];
        $title = $cat['volume'];
        $price=number_format($cat['price']) . " تومان";
        
        $keyboard[] = [['text'=>"❌",'callback_data'=>"deleteVolumePlan" . $id],['text'=>$price,'callback_data'=>"changeVolumePlanPrice" . $id],['text'=>$title,'callback_data'=>"changeVolumePlanVolume" . $id]];
    }
    $keyboard[] = [['text' => "افزودن پلن حجمی جدید", 'callback_data' =>"addNewVolumePlan"]];
    $keyboard[] = [['text' =>$buttonValues['back_button'], 'callback_data' => "backplan"]];
    $msg = ' 📍 برای دیدن جزییات پلن حجمی روی آن بزنید👇';
    
    $res = editText($message_id, $msg,json_encode([
            'inline_keyboard' => $keyboard
        ]));
    exit;
}
if($data=='addNewVolumePlan' and (kzmIsManager())){
    setUser($data);
    delMessage();
    sendMessage("حجم و قیمت آن را بصورت زیر وارد کنید :
10-30000

مقدار اول حجم (10) گیگابایت
مقدار دوم قیمت (30000) تومان
 ",$cancelKey);
 exit;
}
if($userInfo['step'] == "addNewVolumePlan" and $text != $buttonValues['cancel'] && (kzmIsManager())) {
    $input = explode('-',$text); 
    $volume = $input[0];
    $price = $input[1];
    $stmt = $connection->prepare("INSERT INTO `increase_plan` VALUES (NULL, ? ,?)");
    $stmt->bind_param("ii",$volume,$price);
    $stmt->execute();
    $stmt->close();
    
    sendMessage("پلن حجمی جدید با موفقیت اضافه شد",$removeKeyboard);
    sendMessage($mainValues['reached_main_menu'],getAdminKeys());
    setUser();
}
if(preg_match('/^deleteVolumePlan(\d+)/',$data,$match) and (kzmIsManager())){
    $stmt = $connection->prepare("DELETE FROM `increase_plan` WHERE `id` = ?");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $stmt->close();
    alert("پلن موردنظر با موفقیت حذف شد");
    
    
    $stmt = $connection->prepare("SELECT * FROM `increase_plan`");
    $stmt->execute();
    $plans = $stmt->get_result();
    $stmt->close();
    
    if($plans->num_rows == 0){
       editText($message_id, 'لیست پلن های حجمی خالی است ',json_encode([
                'inline_keyboard' => [
                    [['text' => "افزودن پلن حجمی جدید", 'callback_data' =>"addNewVolumePlan"]],
                    [['text' => $buttonValues['back_button'],'callback_data'=>"managePanel"]]
                    ]]));
        exit;
    }
    $keyboard = [];
    $keyboard[] = [['text'=>"حذف",'callback_data'=>"wizwizch"],['text'=>"قیمت",'callback_data'=>"wizwizch"],['text'=>"مقدار حجم",'callback_data'=>"wizwizch"]];
    while ($cat = $plans->fetch_assoc()){
        $id = $cat['id'];
        $title = $cat['volume'];
        $price=number_format($cat['price']) . " تومان";
        
        $keyboard[] = [['text'=>"❌",'callback_data'=>"deleteVolumePlan" . $id],['text'=>$price,'callback_data'=>"changeVolumePlanPrice" . $id],['text'=>$title,'callback_data'=>"changeVolumePlanVolume" . $id]];
    }
    $keyboard[] = [['text' => "افزودن پلن حجمی جدید", 'callback_data' =>"addNewVolumePlan"]];
    $keyboard[] = [['text' =>$buttonValues['back_button'], 'callback_data' => "managePanel"]];
    $msg = ' 📍 برای دیدن جزییات پلن حجمی روی آن بزنید👇';
    
    $res = editText($message_id, $msg,json_encode([
            'inline_keyboard' => $keyboard
        ]));
}
if(preg_match('/^changeVolumePlanPrice(\d+)/',$data,$match) and (kzmIsManager())){
    setUser($data);
    delMessage();
    sendMessage("قیمت جدید را وارد کنید:", $cancelKey);
    exit;
}
if(preg_match('/^changeVolumePlanPrice(\d+)/',$userInfo['step'],$match) and $text != $buttonValues['cancel'] and (kzmIsManager())) {
    $pid=$match[1];
    if(is_numeric($text)){
        $stmt = $connection->prepare("UPDATE `increase_plan` SET `price` = ? WHERE `id` = ?");
        $stmt->bind_param("ii", $text, $pid);
        $stmt->execute();
        $stmt->close();
        sendMessage("عملیات با موفقیت انجام شد",$removeKeyboard);
        
        setUser();
        $stmt = $connection->prepare("SELECT * FROM `increase_plan`");
        $stmt->execute();
        $plans = $stmt->get_result();
        $stmt->close();
        
        if($plans->num_rows == 0){
           sendMessage( 'لیست پلن های حجمی خالی است ',json_encode([
                    'inline_keyboard' => [
                        [['text' => "افزودن پلن حجمی جدید", 'callback_data' =>"addNewVolumePlan"]],
                        [['text' => $buttonValues['back_button'],'callback_data'=>"managePanel"]]
                        ]]));
            exit;
        }
        $keyboard = [];
        $keyboard[] = [['text'=>"حذف",'callback_data'=>"wizwizch"],['text'=>"قیمت",'callback_data'=>"wizwizch"],['text'=>"مقدار حجم",'callback_data'=>"wizwizch"]];
        while ($cat = $plans->fetch_assoc()){
            $id = $cat['id'];
            $title = $cat['volume'];
            $price=number_format($cat['price']) . " تومان";
            
            $keyboard[] = [['text'=>"❌",'callback_data'=>"deleteVolumePlan" . $id],['text'=>$price,'callback_data'=>"changeVolumePlanPrice" . $id],['text'=>$title,'callback_data'=>"changeVolumePlanVolume" . $id]];
        }
        $keyboard[] = [['text' => "افزودن پلن حجمی جدید", 'callback_data' =>"addNewVolumePlan"]];
        $keyboard[] = [['text' =>$buttonValues['back_button'], 'callback_data' => "managePanel"]];
        $msg = ' 📍 برای دیدن جزییات پلن حجمی روی آن بزنید👇';
        
        $res = sendMessage($msg,json_encode([
                'inline_keyboard' => $keyboard
            ]));
    }else{
        sendMessage("یک مقدار عددی و صحیح وارد کنید");
    }
}
if(preg_match('/^changeVolumePlanVolume(\d+)/',$data) and (kzmIsManager())){
    setUser($data);
    delMessage();
    sendMessage("حجم جدید را وارد کنید:", $cancelKey);
    exit;
}
if(preg_match('/^changeVolumePlanVolume(\d+)/',$userInfo['step'], $match) and $text != $buttonValues['cancel'] && (kzmIsManager())) {
    $pid=$match[1];
    $stmt = $connection->prepare("UPDATE `increase_plan` SET `volume` = ? WHERE `id` = ?");
    $stmt->bind_param("ii", $text, $pid);
    $stmt->execute();
    $stmt->close();
    sendMessage("✅عملیات با موفقیت انجام شد",$removeKeyboard);
    setUser();

    $stmt = $connection->prepare("SELECT * FROM `increase_plan`");
    $stmt->execute();
    $plans = $stmt->get_result();
    $stmt->close();
    
    if($plans->num_rows == 0){
       sendMessage( 'لیست پلن های حجمی خالی است ',json_encode([
                'inline_keyboard' => [
                    [['text' => "افزودن پلن حجمی جدید", 'callback_data' =>"addNewVolumePlan"]],
                    [['text' => $buttonValues['back_button'],'callback_data'=>"managePanel"]]
                    ]]));
        exit;
    }
    $keyboard = [];
    $keyboard[] = [['text'=>"حذف",'callback_data'=>"wizwizch"],['text'=>"قیمت",'callback_data'=>"wizwizch"],['text'=>"مقدار حجم",'callback_data'=>"wizwizch"]];
    while ($cat = $plans->fetch_assoc()){
        $id = $cat['id'];
        $title = $cat['volume'];
        $price=number_format($cat['price']) . " تومان";
        
        $keyboard[] = [['text'=>"❌",'callback_data'=>"deleteVolumePlan" . $id],['text'=>$price,'callback_data'=>"changeVolumePlanPrice" . $id],['text'=>$title,'callback_data'=>"changeVolumePlanVolume" . $id]];
    }
    $keyboard[] = [['text' => "افزودن پلن حجمی جدید", 'callback_data' =>"addNewVolumePlan"]];
    $keyboard[] = [['text' =>$buttonValues['back_button'], 'callback_data' => "managePanel"]];
    $msg = ' 📍 برای دیدن جزییات پلن حجمی روی آن بزنید👇';
    
    $res = sendMessage( $msg,json_encode([
            'inline_keyboard' => $keyboard
        ]));
    
}
if(preg_match('/^supportCat(.*)/',$data,$match)){
    delMessage();
    sendMessage($mainValues['enter_ticket_title'], $cancelKey);
    setUser("newTicket_" . $match[1]);
}
if(preg_match('/^newTicket_(.*)/',$userInfo['step'],$match)  and $text!=$buttonValues['cancel']){
    setUser($text, 'temp');
	setUser("sendTicket_" . $match[1]);
    sendMessage($mainValues['enter_ticket_description']);
}
if(preg_match('/^sendTicket_(.*)/',$userInfo['step'],$match)  and $text!=$buttonValues['cancel']){
    if(isset($text) || isset($update->message->photo)){
        $ticketCat = $match[1];
        
        $ticketTitle = $userInfo['temp'];
        $time = time();
    
        $ticketTitle = str_replace(["/","'","#"],['\/',"\'","\#"],$ticketTitle);
        $stmt = $connection->prepare("INSERT INTO `chats` (`user_id`,`create_date`, `title`,`category`,`state`,`rate`) VALUES 
                            (?,?,?,?,'0','0')");
        $stmt->bind_param("iiss", $from_id, $time, $ticketTitle, $ticketCat);
        $stmt->execute();
        $inserId = $stmt->get_result();
        $chatRowId = $stmt->insert_id;
        $stmt->close();
        
        $keys = json_encode(['inline_keyboard'=>[
            [['text'=>"پاسخ",'callback_data'=>"reply_{$chatRowId}"]]
            ]]);
        if(isset($text)){
            $txt = "تیکت جدید:\n\nکاربر: <a href='tg://user?id=$from_id'>$first_name</a>\nنام کاربری: @$username\nآیدی عددی: $from_id\n\nموضوع تیکت: $ticketCat\n\nعنوان تیکت: " .$ticketTitle . "\nمتن تیکت: $text";
            $text = str_replace(["/","'","#"],['\/',"\'","\#"],$text);
            $stmt = $connection->prepare("INSERT INTO `chats_info` (`chat_id`,`sent_date`,`msg_type`,`text`) VALUES
                        (?,?,'USER',?)");
            $stmt->bind_param("iis", $chatRowId, $time, $text);
            sendMessage($txt,$keys,"html", $admin);
        }else{
            $txt = "تیکت جدید:\n\nکاربر: <a href='tg://user?id=$from_id'>$first_name</a>\nنام کاربری: @$username\nآیدی عددی: $from_id\n\nموضوع تیکت: $ticketCat\n\nعنوان تیکت: " .$ticketTitle . "\nمتن تیکت: $caption";
            $stmt = $connection->prepare("INSERT INTO `chats_info` (`chat_id`,`sent_date`,`msg_type`,`text`) VALUES
                        (?,?,'USER',?)");
            $text = json_encode(['file_id'=>$fileid, 'caption'=>$caption]);
            $stmt->bind_param("iis", $chatRowId, $time, $text);
            sendPhoto($fileid, $txt,$keys, "HTML", $admin);
        }
        $stmt->execute();
        $stmt->close();
        
        sendMessage("پیام شما با موفقیت ثبت شد",$removeKeyboard,"HTML");
        sendMessage("لطفا یکی از کلید های زیر را انتخاب کنید",getMainKeys());
            
        setUser(NULL,'temp');
    	setUser("none");
    }else{
        sendMessage("پیام مورد نظر پشتیبانی نمی شود");
    }
    
}
if($data== "usersOpenTickets" || $data == "userAllTickets"){
    if($data== "usersOpenTickets"){
        $stmt = $connection->prepare("SELECT * FROM `chats` WHERE `state` != 2 AND `user_id` = ? ORDER BY `state` ASC, `create_date` DESC");
        $stmt->bind_param("i", $from_id);
        $stmt->execute();
        $ticketList = $stmt->get_result();
        $stmt->close();
        $type = 2;
    }elseif($data == "userAllTickets"){
        $stmt = $connection->prepare("SELECT * FROM `chats` WHERE `user_id` = ? ORDER BY `state` ASC, `create_date` DESC");
        $stmt->bind_param("i", $from_id);
        $stmt->execute();
        $ticketList = $stmt->get_result();
        $stmt->close();
        $type = "all";
    }
	$allList = $ticketList->num_rows;
	$cont = 5;
	$current = 0;
	$keys = array();
	setUser("none");


	if($allList>0){
        while($row = $ticketList->fetch_assoc()){
		    $current++;
		    
            $rowId = $row['id'];
            $title = $row['title'];
            $category = $row['category'];
	        $state = $row['state'];

            $stmt = $connection->prepare("SELECT * FROM `chats_info` WHERE `chat_id` = ? ORDER BY `sent_date` DESC");
            $stmt->bind_param("i", $rowId);
            $stmt->execute();
            $ticketInfo = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            
            $lastmsg = $ticketInfo['text'];
            $sentType = $ticketInfo['msg_type']=="ADMIN"?"ادمین":"کاربر";
            if($state !=2){
                $keys = [
                        [['text'=>"بستن تیکت 🗳",'callback_data'=>"closeTicket_$rowId"],['text'=>"پاسخ به تیکت 📝",'callback_data'=>"replySupport_{$rowId}"]],
                        [['text'=>"آخرین پیام ها 📩",'callback_data'=>"latestMsg_$rowId"]]
                        ];
            }
            else{
                $keys = [
                    [['text'=>"آخرین پیام ها 📩",'callback_data'=>"latestMsg_$rowId"]]
                    ];
            }
                
            if(isset(json_decode($lastmsg,true)['file_id'])){
                $info = json_decode($lastmsg,true);
                $fileid = $info['file_id'];
                $caption = $info['caption'];
                $txt ="🔘 موضوع: $title
            		💭 دسته بندی:  {$category}
            		\n
            		$sentType : $caption";
                sendPhoto($fileid, $txt,json_encode(['inline_keyboard'=>$keys]), "HTML");
            }else{
                sendMessage(" 🔘 موضوع: $title
            		💭 دسته بندی:  {$category}
            		\n
            		$sentType : $lastmsg",json_encode(['inline_keyboard'=>$keys]),"HTML");
            }

			if($current>=$cont){
			    break;
			}
        }
        
		if($allList > $cont){
		    sendmessage("موارد بیشتر",json_encode(['inline_keyboard'=>[
                		        [['text'=>"دریافت",'callback_data'=>"moreTicket_{$type}_{$cont}"]]
                		        ]]),"HTML");
		}
	}else{
	    alert("تیکتی یافت نشد");
        exit();
	}
}
if(preg_match('/^closeTicket_(\d+)/',$data,$match) and  !kzmIsManager()){
    $chatRowId = $match[1];
    $stmt = $connection->prepare("SELECT * FROM `chats` WHERE `id` = ?");
    $stmt->bind_param("i", $chatRowId);
    $stmt->execute();
    $ticketInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    if (!$ticketInfo || (string)$ticketInfo['user_id'] !== (string)$from_id) {
        kzmStop('دسترسی ندارید.');
    }
    $ticketUserId = $ticketInfo['user_id'];
    $title = $ticketInfo['title'];
    $category = $ticketInfo['category'];
        

    $stmt = $connection->prepare("UPDATE `chats` SET `state` = 2 WHERE `id` = ?");
    $stmt->bind_param("i", $chatRowId);
    $stmt->execute();
    $stmt->close();
    
    editKeys();

    $ticketClosed = " $title : $category \n\n" . "این تیکت بسته شد\n به این تیکت رأی بدهید";;
    
    $keys = json_encode(['inline_keyboard'=>[
        [['text'=>"بسیار بد 😠",'callback_data'=>"rate_{$chatRowId}_1"]],
        [['text'=>"بد 🙁",'callback_data'=>"rate_{$chatRowId}_2"]],
        [['text'=>"خوب 😐",'callback_data'=>"rate_{$chatRowId}_3"]],
        [['text'=>"بسیار خوب 😃",'callback_data'=>"rate_{$chatRowId}_4"]],
        [['text'=>"عالی 🤩",'callback_data'=>"rate_{$chatRowId}_5"]]
        ]]);
    sendMessage($ticketClosed,$keys,'html');
    
    $keys = json_encode(['inline_keyboard'=>[
        [
            ['text'=>"$from_id",'callback_data'=>"wizwizch"],
            ['text'=>"آیدی کاربر",'callback_data'=>'wizwizch']
        ],
        [
            ['text'=>$first_name??" ",'callback_data'=>"wizwizch"],
            ['text'=>"اسم کاربر",'callback_data'=>'wizwizch']
        ],
        [
            ['text'=>"$title",'callback_data'=>'wizwizch'],
            ['text'=>"عنوان",'callback_data'=>'wizwizch']
        ],
        [
            ['text'=>"$category",'callback_data'=>'wizwizch'],
            ['text'=>"دسته بندی",'callback_data'=>'wizwizch']
        ],
        ]]);
    sendMessage("☑️| تیکت توسط کاربر بسته شد",$keys,"HTML",$admin);
    exit;
}
if(preg_match('/^replySupport_(.*)/',$data,$match)){
    delMessage();
    sendMessage("💠لطفا متن پیام خود را بصورت ساده و مختصر ارسال کنید!",$cancelKey);
	setUser("sendMsg_" . $match[1]);
}
if(preg_match('/^sendMsg_(.*)/',$userInfo['step'],$match)  and $text!=$buttonValues['cancel']){
    $ticketRowId = $match[1];

    $stmt = $connection->prepare("SELECT * FROM `chats` WHERE `id` = ?");
    $stmt->bind_param("i", $ticketRowId);
    $stmt->execute();
    $ticketInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $ticketTitle = $ticketInfo['title'];
    $ticketCat = $ticketInfo['category'];



    $time = time();
    if(isset($text)){
        $txt = "پیام جدید:\n[$ticketTitle] <i>{$ticketCat}</i>\n\nکاربر: <a href='tg://user?id=$from_id'>$first_name</a>\nنام کاربری: $username\nآیدی عددی: $from_id\n" . "\nمتن پیام: $text";
    
        $text = str_replace(["/","'","#"],['\/',"\'","\#"],$text);
        $stmt = $connection->prepare("INSERT INTO `chats_info` (`chat_id`,`sent_date`,`msg_type`,`text`) VALUES
                    (?,?,'USER',?)");
        $stmt->bind_param("iis",$ticketRowId, $time, $text);
        sendMessage($txt,json_encode(['inline_keyboard'=>[
            [['text'=>"پاسخ",'callback_data'=>"reply_{$ticketRowId}"]]
            ]]),"HTML",$admin);
    }else{
        $txt = "پیام جدید:\n[$ticketTitle] <i>{$ticketCat}</i>\n\nکاربر: <a href='tg://user?id=$from_id'>$first_name</a>\nنام کاربری: $username\nآیدی عددی: $from_id\n" . "\nمتن پیام: $caption";
        
        $stmt = $connection->prepare("INSERT INTO `chats_info` (`chat_id`,`sent_date`,`msg_type`,`text`) VALUES
                    (?,?,'USER',?)");
        $text = json_encode(['file_id'=>$fileid, 'caption'=>$caption]);
        $stmt->bind_param("iis", $ticketRowId, $time, $text);
        $keys = json_encode(['inline_keyboard'=>[
            [['text'=>"پاسخ",'callback_data'=>"reply_{$ticketRowId}"]]
            ]]);
        sendPhoto($fileid, $txt,$keys, "HTML", $admin);
    }
    $stmt->execute();
    $stmt->close();
                
    sendMessage("پیام شما با موفقیت ثبت شد",getMainKeys(),"HTML");
	setUser("none");
}
if(preg_match("/^rate_+([0-9])+_+([0-9])/",$data,$match)){
    $rowChatId = $match[1];
    $rate = $match[2];
    
    $stmt = $connection->prepare("SELECT * FROM `chats` WHERE `id` = ?");
    $stmt->bind_param("i",$rowChatId);
    $stmt->execute();
    $ticketInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $title = $ticketInfo['title'];
    $category = $ticketInfo['category'];
    
    
    $stmt = $connection->prepare("UPDATE `chats` SET `rate` = $rate WHERE `id` = ?");
    $stmt->bind_param("i", $rowChatId);
    $stmt->execute();
    $stmt->close();
    editText($message_id,"✅");
    
    $keys = json_encode(['inline_keyboard'=>[
        [
            ['text'=>"رای تیکت",'callback_data'=>"wizwizch"]
            ],
        ]]);

    sendMessage("
📨|رأی به تیکت 

👤 آیدی عددی: $from_id
❕نام کاربر: $first_name
❗️نام کاربری: $username
〽️ عنوان: $title
⚜️ دسته بندی: $category
❤️ رای: $rate
 ⁮⁮
    ",$keys,"HTML",$admin);
}
if($data=="ticketsList" and (kzmIsManager())){
    $ticketSection = json_encode(['inline_keyboard'=>[
        [
            ['text'=>"تیکت های باز",'callback_data'=>"openTickets"],
            ['text'=>"تیکت های جدید",'callback_data'=>"newTickets"]
            ],
        [
            ['text'=>"همه ی تیکت ها",'callback_data'=>"allTickets"],
            ['text'=>"دسته بندی تیکت ها",'callback_data'=>"ticketsCategory"]
            ],
        [['text' => $buttonValues['back_button'], 'callback_data' => "managePanel"]]
        ]]);
    editText($message_id, "به بخش تیکت ها خوش اومدید، 
    
🚪 /start
    ",$ticketSection);
}
if($data=='ticketsCategory' and (kzmIsManager())){
    $stmt = $connection->prepare("SELECT * FROM `setting` WHERE `type` = 'TICKETS_CATEGORY'");
    $stmt->execute();
    $ticketCategory = $stmt->get_result();
    $stmt->close();
    $keys = array();
    $keys[] = [['text'=>"حذف",'callback_data'=>"wizwizch"],['text'=>"دسته بندی",'callback_data'=>"wizwizch"]];
    
    if($ticketCategory->num_rows>0){
        while($row = $ticketCategory->fetch_assoc()){
            $rowId = $row['id'];
            $ticketName = $row['value'];
            $keys[] = [['text'=>"❌",'callback_data'=>"delTicketCat_$rowId"],['text'=>$ticketName,'callback_data'=>"wizwizch"]];
        }
    }else{
        $keys[] = [['text'=>"دسته بندی یافت نشد",'callback_data'=>"wizwizch"]];
    }
    $keys[] = [['text'=>"افزودن دسته بندی",'callback_data'=>"addTicketCategory"]];
    $keys[] = [['text'=>$buttonValues['back_button'],'callback_data'=>"ticketsList"]];
    
    $keys =  json_encode(['inline_keyboard'=>$keys]);
    editText($message_id,"دسته بندی تیکت ها",$keys);
}
if($data=="addTicketCategory" and (kzmIsManager())){
    setUser('addTicketCategory');
    editText($message_id,"لطفا اسم دسته بندی را وارد کنید");
}
if ($userInfo['step']=="addTicketCategory" and (kzmIsManager())){
	$stmt = $connection->prepare("INSERT INTO `setting` (`type`, `value`) VALUES ('TICKETS_CATEGORY', ?)");	
	$stmt->bind_param("s", $text);
	$stmt->execute();
	$stmt->close();
    setUser();
    sendMessage($mainValues['saved_successfuly']);
    $stmt = $connection->prepare("SELECT * FROM `setting` WHERE `type` = 'TICKETS_CATEGORY'");
    $stmt->execute();
    $ticketCategory = $stmt->get_result();
    $stmt->close();
    
    $keys = array();
    $keys[] = [['text'=>"حذف",'callback_data'=>"wizwizch"],['text'=>"دسته بندی",'callback_data'=>"wizwizch"]];
    
    if($ticketCategory->num_rows>0){
        while ($row = $ticketCategory->fetch_assoc()){
            
            $rowId = $row['id'];
            $ticketName = $row['value'];
            $keys[] = [['text'=>"❌",'callback_data'=>"delTicketCat_$rowId"],['text'=>$ticketName,'callback_data'=>"wizwizch"]];
        }
    }else{
        $keys[] = [['text'=>"دسته بندی یافت نشد",'callback_data'=>"wizwizch"]];
    }
    $keys[] = [['text'=>"افزودن دسته بندی",'callback_data'=>"addTicketCategory"]];
    $keys[] = [['text'=>$buttonValues['back_button'],'callback_data'=>"ticketsList"]];
    
    $keys =  json_encode(['inline_keyboard'=>$keys]);
    sendMessage("دسته بندی تیکت ها",$keys);
}
if(preg_match("/^delTicketCat_(\d+)/",$data,$match) and (kzmIsManager())){
    $stmt = $connection->prepare("DELETE FROM `setting` WHERE `id` = ?");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $stmt->close();
    
    alert("با موفقیت حذف شد");
        

    $stmt = $connection->prepare("SELECT * FROM `setting` WHERE `type` = 'TICKETS_CATEGORY'");
    $stmt->execute();
    $ticketCategory = $stmt->get_result();
    $stmt->close();
    
    $keys = array();
    $keys[] = [['text'=>"حذف",'callback_data'=>"wizwizch"],['text'=>"دسته بندی",'callback_data'=>"wizwizch"]];
    
    if($ticketCategory->num_rows>0){
        while ($row = $ticketCategory->fetch_assoc()){
            
            $rowId = $row['id'];
            $ticketName = $row['value'];
            $keys[] = [['text'=>"❌",'callback_data'=>"delTicketCat_$rowId"],['text'=>$ticketName,'callback_data'=>"wizwizch"]];
        }
    }else{
        $keys[] = [['text'=>"دسته بندی یافت نشد",'callback_data'=>"wizwizch"]];
    }
    $keys[] = [['text'=>"افزودن دسته بندی",'callback_data'=>"addTicketCategory"]];
    $keys[] = [['text'=>$buttonValues['back_button'],'callback_data'=>"ticketsList"]];
    
    $keys =  json_encode(['inline_keyboard'=>$keys]);
    editText($message_id, "دسته بندی تیکت ها",$keys);
}
if(($data=="openTickets" or $data=="newTickets" or $data == "allTickets")  and  kzmIsManager()){
    if($data=="openTickets"){
        $stmt = $connection->prepare("SELECT * FROM `chats` WHERE `state` != 2 ORDER BY `state` ASC, `create_date` DESC");
        $type = 2;
    }elseif($data=="newTickets"){
        $stmt = $connection->prepare("SELECT * FROM `chats` WHERE `state` = 0 ORDER BY `create_date` DESC");
        $type = 0;
    }elseif($data=="allTickets"){
        $stmt = $connection->prepare("SELECT * FROM `chats` ORDER BY `state` ASC, `create_date` DESC");
        $type = "all";
    }
    $stmt->execute();
    $ticketList = $stmt->get_result();
    $stmt->close();
	$allList =$ticketList->num_rows;
	$cont = 5;
	$current = 0;
	$keys = array();
	if($allList>0){
        while ($row = $ticketList->fetch_assoc()){
		    $current++;
		    
            $rowId = $row['id'];
            $ticketUserId = $row['user_id'];
            $title = $row['title'];
            $category = $row['category'];
	        $state = $row['state'];
	        $username = bot('getChat',['chat_id'=>$ticketUserId])->result->first_name ?? " ";

            $stmt = $connection->prepare("SELECT * FROM `chats_info` WHERE `chat_id` = ? ORDER BY `sent_date` DESC");
            $stmt->bind_param("i",$rowId);
            $stmt->execute();
            $ticketInfo = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            $lastmsg = $ticketInfo['text'];
            $sentType = $ticketInfo['msg_type']=="USER"?"کاربر":"ادمین";
            
            if($state !=2){
                $keys = [
                        [['text'=>"بستن تیکت",'callback_data'=>"closeTicket_$rowId"],['text'=>"پاسخ",'callback_data'=>"reply_{$rowId}"]],
                        [['text'=>"آخرین پیام ها",'callback_data'=>"latestMsg_$rowId"]]
                        ];
            }
            else{
                $keys = [[['text'=>"آخرین پیام ها",'callback_data'=>"latestMsg_$rowId"]]];
                $rate = "\nرأی: ". $row['rate'];
            }
            
            sendMessage("آیدی کاربر: $ticketUserId\nنام کاربر: $username\nدسته بندی: $category $rate\n\nموضوع: $title\nآخرین پیام:\n[$sentType] $lastmsg",
                json_encode(['inline_keyboard'=>$keys]),"html");

			if($current>=$cont){
			    break;
			}
        }
        
		if($allList > $cont){
		    $keys = json_encode(['inline_keyboard'=>[
		        [['text'=>"دریافت",'callback_data'=>"moreTicket_{$type}_{$cont}"]]
		        ]]);
            sendMessage("موارد بیشتر",$keys,"html");
		}
	}else{
        alert("تیکتی یافت نشد");
	}
}
if(preg_match('/^moreTicket_(.+)_(.+)/',$data, $match) and  (kzmIsManager())){
    editText($message_id,$mainValues['please_wait_message']);
    $type = $match[1];
    $offset = $match[2];
    if($type=="2") $stmt = $connection->prepare("SELECT * FROM `chats` WHERE `state` != 2 ORDER BY `state` ASC, `create_date` DESC");
    elseif($type=="0") $stmt = $connection->prepare("SELECT * FROM `chats` WHERE `state` = 0 ORDER BY `create_date` DESC");
    elseif($type=="all") $stmt = $connection->prepare("SELECT * FROM `chats` ORDER BY `state` ASC, `create_date` DESC");
    
    $stmt->execute();
    $ticketList = $stmt->get_result();
    $stmt->close();

	$allList =$ticketList->num_rows;
	$cont = 5 + $offset;
	$current = 0;
	$keys = array();
	$rowCont = 0;
	if($allList>0){
        while ($row = $ticketList->fetch_assoc()){
            $rowCont++;
            if($rowCont>$offset){
    		    $current++;
    		    
                $rowId = $row['id'];
                $ticketUserId = $row['user_id'];
                $title = $row['title'];
                $category = $row['category'];
    	        $state = $row['state'];
    	        $username = bot('getChat',['chat_id'=>$ticketUserId])->result->first_name ?? " ";
    
                $stmt = $connection->prepare("SELECT * FROM `chats_info` WHERE `chat_id` = ? ORDER BY `sent_date` DESC");
                $stmt->bind_param("i",$rowId);
                $stmt->execute();
                $ticketInfo = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                $lastmsg = $ticketInfo['text'];
                $sentType = $ticketInfo['msg_type']=="USER"?"کاربر":"ادمین";
                
                if($state !=2){
                    $keys = [
                            [['text'=>"بستن تیکت",'callback_data'=>"closeTicket_$rowId"],['text'=>"پاسخ",'callback_data'=>"reply_{$rowId}"]],
                            [['text'=>"آخرین پیام ها",'callback_data'=>"latestMsg_$rowId"]]
                            ];
                }
                else{
                    $keys = [[['text'=>"آخرین پیام ها",'callback_data'=>"latestMsg_$rowId"]]];
                    $rate = "\nرأی: ". $row['rate'];
                }
                
                sendMessage("آیدی کاربر: $ticketUserId\nنام کاربر: $username\nدسته بندی: $category $rate\n\nموضوع: $title\nآخرین پیام:\n[$sentType] $lastmsg",
                    json_encode(['inline_keyboard'=>$keys]),"html");


    			if($current>=$cont){
    			    break;
    			}
            }
        }
        
		if($allList > $cont){
		    $keys = json_encode(['inline_keyboard'=>[
		        [['text'=>"دریافت",'callback_data'=>"moreTicket_{$type}_{$cont}"]]
		        ]]);
            sendMessage("موارد بیشتر",$keys);
		}
	}else{
        alert("تیکتی یافت نشد");
	}
}
if(preg_match('/^closeTicket_(\d+)/',$data,$match) and  (kzmIsManager())){
    $chatRowId = $match[1];
    $stmt = $connection->prepare("SELECT * FROM `chats` WHERE `id` = ?");
    $stmt->bind_param("i", $chatRowId);
    $stmt->execute();
    $ticketInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    $userId = $ticketInfo['user_id'];
    $title = $ticketInfo['title'];
    $category = $ticketInfo['category'];
        

    $stmt = $connection->prepare("UPDATE `chats` SET `state` = 2 WHERE `id` = ?");
    $stmt->bind_param("i", $chatRowId);
    $stmt->execute();
    $stmt->close();
    
    $ticketClosed = "[$title] <i>$category</i> \n\n" . "این تیکت بسته شد\n به این تیکت رأی بدهید";;
    
    $keys = json_encode(['inline_keyboard'=>[
        [['text'=>"بسیار بد 😠",'callback_data'=>"rate_{$chatRowId}_1"]],
        [['text'=>"بد 🙁",'callback_data'=>"rate_{$chatRowId}_2"]],
        [['text'=>"خوب 😐",'callback_data'=>"rate_{$chatRowId}_3"]],
        [['text'=>"بسیار خوب 😃",'callback_data'=>"rate_{$chatRowId}_4"]],
        [['text'=>"عالی 🤩",'callback_data'=>"rate_{$chatRowId}_5"]]
        ]]);
    sendMessage($ticketClosed,$keys,'html', $userId);
    editKeys(json_encode(['inline_keyboard'=>[
        [['text'=>"تیکت بسته شد",'callback_data'=>"wizwizch"]]
        ]]));

}
if(preg_match('/^latestMsg_(.*)/',$data,$match)){
    $stmt = $connection->prepare("SELECT * FROM `chats_info` WHERE `chat_id` = ? ORDER BY `sent_date` DESC LIMIT 10");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $chatList = $stmt->get_result();
    $stmt->close();
    $output = "";
    while($row = $chatList->fetch_assoc()){
        $rowId = $row['id'];
        $type = $row['msg_type'] == "USER" ?"کاربر":"ادمین";
        $text = $row['text'];
        if(isset(json_decode($text,true)['file_id'])) $text = "تصویر /dlPic" . $rowId; 

        $output .= "<i>[$type]</i>\n$text\n\n";
    }
    sendMessage($output, null, "html");
}
if(preg_match('/^\/dlPic(\d+)/',$text,$match)){
     $stmt = $connection->prepare("SELECT * FROM `chats_info` WHERE `id` = ?");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $chatList = $stmt->get_result();
    $stmt->close();
    $output = "";
    while($row = $chatList->fetch_assoc()){
        $text = json_decode($row['text'],true);
        $fileid = $text['file_id'];
        $caption = $text['caption'];
        $chatInfoId = $row['chat_id'];
        $stmt = $connection->prepare("SELECT * FROM `chats` WHERE `id` = ?");
        $stmt->bind_param("i", $chatInfoId);
        $stmt->execute();
        $info = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        
        $userid = $info['user_id'];
        
        if($userid == $from_id || kzmIsManager()) sendPhoto($fileid, $caption);
    }
}
if($data == "banUser" && (kzmIsManager())){
    delMessage();
    sendMessage("😡 | کی باز شلوغی کرده آیدی عددی شو بفرس تا برم ...... آرهههه:", $cancelKey);
    setUser($data);
}
if($data=="unbanUser" && (kzmIsManager())){
    delMessage();
    sendMessage("آیدی عددیشو بفرست تا آزادش کنم", $cancelKey);
    setUser($data);
}
if($userInfo['step'] == "banUser" && (kzmIsManager()) && $text != $buttonValues['cancel']){
    if(is_numeric($text)){
        
        $stmt = $connection->prepare("SELECT * FROM `users` WHERE `userid` = ?");
        $stmt->bind_param("i", $text);
        $stmt->execute();
        $usersList = $stmt->get_result();
        $stmt->close();
        
        if($usersList->num_rows >0){
            $userState = $usersList->fetch_assoc();
            if($userState['step'] != "banned"){
                $stmt = $connection->prepare("UPDATE `users` SET `step` = 'banned' WHERE `userid` = ?");
                $stmt->bind_param("i", $text);
                $stmt->execute();
                $stmt->close();
                
                sendMessage("❌ | خب خب برید کنار که مسدودش کردم 😎😂",$removeKeyboard);
            }else{
                sendMessage("☑️ | این کاربر که از قبل مسدود بود چیکارش داری بدبخت و 😂🤣",$removeKeyboard);
            }
        }else sendMessage("کاربری با این آیدی یافت نشد");
        setUser();
        sendMessage($mainValues['reached_main_menu'],getAdminKeys());
    }else{
        sendMessage($mainValues['send_only_number']);
    }
}
if($data=="mainMenuButtons" && (kzmIsManager())){
    editText($message_id,"مدیریت دکمه های صفحه اصلی",getMainMenuButtonsKeys());
}
if(preg_match('/^delMainButton(\d+)/',$data,$match) && (kzmIsManager())){
    $stmt = $connection->prepare("DELETE FROM `setting` WHERE `id` = ?");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $stmt->close();
    
    alert("با موفقیت حذف شد");
    editText($message_id,"مدیریت دکمه های صفحه اصلی",getMainMenuButtonsKeys());
}
if($data == "addNewMainButton" && (kzmIsManager())){
    delMessage();
    sendMessage("لطفا اسم دکمه را وارد کنید",$cancelKey);
    setUser($data);
}
if($userInfo['step'] == "addNewMainButton" && $text != $buttonValues['cancel'] && (kzmIsManager())){
    if(!isset($update->message->text)){
        sendMessage("لطفا فقط متن بفرستید");
        exit();
    }
    sendMessage("لطفا پاسخ دکمه را وارد کنید");
    setUser("setMainButtonAnswer" . $text);
}
if(preg_match('/^setMainButtonAnswer(.*)/',$userInfo['step'],$match) && (kzmIsManager())){
    if(!isset($update->message->text)){
        sendMessage("لطفا فقط متن بفرستید");
        exit();
    }
    setUser();
    
    $stmt = $connection->prepare("INSERT INTO `setting` (`type`, `value`) VALUES (?, ?)");
    $btn = "MAIN_BUTTONS" . $match[1];
    $stmt->bind_param("ss", $btn, $text); 
    $stmt->execute();
    $stmt->close();
    
    sendMessage("مدیریت دکمه های صفحه اصلی",getMainMenuButtonsKeys());
}
if($userInfo['step'] == "unbanUser" && (kzmIsManager()) && $text != $buttonValues['cancel']){
    if(is_numeric($text)){
        $stmt = $connection->prepare("SELECT * FROM `users` WHERE `userid` = ?");
        $stmt->bind_param("i", $text);
        $stmt->execute();
        $usersList = $stmt->get_result();
        $stmt->close();

        if($usersList->num_rows >0){
            $userState = $usersList->fetch_assoc();
            if($userState['step'] == "banned"){
                $stmt = $connection->prepare("UPDATE `users` SET `step` = 'none' WHERE `userid` = ?");
                $stmt->bind_param("i", $text);
                $stmt->execute();
                $stmt->close();

                sendMessage("✅ | آزاد شدم خوشحالم ننه ، ایشالا آزادی همه 😂",$removeKeyboard);
            }else{
                sendMessage("☑️ | این کاربری که فرستادی از قبل آزاد بود 🙁",$removeKeyboard);
            }
        }else sendMessage("کاربری با این آیدی یافت نشد");
        setUser();
        sendMessage($mainValues['reached_main_menu'],getAdminKeys());
    }else{
        sendMessage($mainValues['send_only_number']);
    }
}
if(preg_match("/^reply_(.*)/",$data,$match) and  (kzmIsManager())){
    setUser("answer_" . $match[1]);
    sendMessage("لطفا پیام خود را ارسال کنید",$cancelKey);
}
if(preg_match('/^answer_(.*)/',$userInfo['step'],$match) and  kzmIsManager()  and $text!=$buttonValues['cancel']){
    $chatRowId = $match[1];
    $stmt = $connection->prepare("SELECT * FROM `chats` WHERE `id` = ?");
    $stmt->bind_param("i", $chatRowId);
    $stmt->execute();
    $ticketInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    $userId = $ticketInfo['user_id'];
    $ticketTitle = $ticketInfo['title'];
    $ticketCat = $ticketInfo['category'];
    
    $time = time();

    
    if(isset($text)){
        $ticketTitle = str_replace(["/","'","#"],['\/',"\'","\#"],$ticketTitle);
        $text = str_replace(["/","'","#"],['\/',"\'","\#"],$text);
        $stmt = $connection->prepare("INSERT INTO `chats_info` (`chat_id`,`sent_date`,`msg_type`,`text`) VALUES
                    (?,?,'ADMIN',?)");
        $stmt->bind_param("iis", $chatRowId, $time, $text);
        
        sendMessage("\[$ticketTitle] _{$ticketCat}_\n\n" . $text,json_encode(['inline_keyboard'=>[
            [
                ['text'=>'پاسخ به تیکت 📝','callback_data'=>"replySupport_$chatRowId"],
                ['text'=>"بستن تیکت 🗳",'callback_data'=>"closeTicket_$chatRowId"]
                ]
            ]]),"MarkDown", $userId);        
    }else{
        $text = json_encode(['file_id'=>$fileid, 'caption'=>$caption]);
        $stmt = $connection->prepare("INSERT INTO `chats_info` (`chat_id`,`sent_date`,`msg_type`,`text`) VALUES
                    (?,?,'ADMIN',?)");
        $stmt->bind_param("iis", $chatRowId, $time, $text);
        
        $keyboard = json_encode(['inline_keyboard'=>[
            [
                ['text'=>'پاسخ به تیکت 📝','callback_data'=>"replySupport_$chatRowId"],
                ['text'=>"بستن تیکت 🗳",'callback_data'=>"closeTicket_$chatRowId"]
                ]
            ]]);
            
        sendPhoto($fileid, "\[$ticketTitle] _{$ticketCat}_\n\n" . $caption,$keyboard, "MarkDown", $userId);
    }
    $stmt->execute();
    $stmt->close();
    
    $stmt = $connection->prepare("UPDATE `chats` SET `state` = 1 WHERE `id` = ?");
    $stmt->bind_param("i", $chatRowId);
    $stmt->execute();
    $stmt->close();
    
    setUser();
    sendMessage("پیام شما با موفقیت ارسال شد ✅",$removeKeyboard);
}
if(preg_match('/freeTrial(\d+)_(?<buyType>\w+)/',$data,$match)) {
    $id = $match[1];
 
    if($userInfo['freetrial'] == 'used' and !(kzmIsManager())){
        alert('⚠️شما قبلا هدیه رایگان خود را دریافت کردید');
        exit;
    }
    delMessage();
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $file_detail = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!$file_detail || (!kzmIsManager() && ((int)$file_detail['price']!==0 || (int)$file_detail['active']!==1))) kzmStop('این سرویس رایگان نیست.');

    $days = $file_detail['days'];
    $date = time();
    $expire_microdate = floor(microtime(true) * 1000) + (864000 * $days * 100);
    $expire_date = $date + (86400 * $days);
    $type = $file_detail['type'];
    $volume = $file_detail['volume'];
    $protocol = $file_detail['protocol'];
    $price = $file_detail['price'];
    $server_id = $file_detail['server_id'];
    $acount = $file_detail['acount'];
    $inbound_id = $file_detail['inbound_id'];
    $limitip = $file_detail['limitip'];
    $netType = $file_detail['type'];
    $rahgozar = $file_detail['rahgozar'];
    $customPath = $file_detail['custom_path'];
    $customPort = $file_detail['custom_port'];
    $customSni = $file_detail['custom_sni'];
    
    $agentBought = (int)$userInfo['is_agent']===1 && in_array($match['buyType'],['one','much'],true);
    
    if($acount == 0 and $inbound_id != 0){
        alert($mainValues['out_of_connection_capacity']);
        exit;
    }
    if($inbound_id == 0) {
        $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
        $stmt->bind_param("i", $server_id);
        $stmt->execute();
        $server_info = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if($server_info['ucount'] <= 0){
            alert($mainValues['out_of_server_capacity']);
            exit;
        }
    }
    
    $uniqid = generateRandomString(42,$protocol); 

    $savedinfo = file_get_contents('settings/temp.txt');
    $savedinfo = explode('-',$savedinfo);
    $port = $savedinfo[0] + 1;
    $last_num = $savedinfo[1] + 1;

    $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $serverInfo = $stmt->get_result()->fetch_assoc();
    $srv_remark = $serverInfo['remark'];
    $stmt->close();

    $stmt = $connection->prepare("SELECT * FROM `server_config` WHERE `id`=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $serverConfig = $stmt->get_result()->fetch_assoc();
    $serverType = $serverConfig['type'];
    $portType = $serverConfig['port_type'];
    $panelUrl = $serverConfig['panel_url'];
    $stmt->close();

    if(kzmIsManager() && !empty($userInfo['temp'])){
        $remark = $userInfo['temp'];
        setUser('','temp');
    }else{
        if($botState['remark'] == "digits"){
            $rnd = rand(10000,99999);
            $remark = "{$srv_remark}-{$rnd}";
        }else{
            $rnd = rand(1111,99999);
            $remark = "{$srv_remark}-{$from_id}-{$rnd}";
        }
    }
    
    if($portType == "auto"){
        file_put_contents('settings/temp.txt',$port.'-'.$last_num);
    }else{
        $port = rand(1111,65000);
    }
    if($inbound_id == 0){    
        if($serverType == "marzban"){
            $response = addMarzbanUser($server_id, $remark, $volume, $days, $id);
            if(!$response->success){
                if($response->msg == "User already exists"){
                    $remark .= rand(1111,99999);
                    $response = addMarzbanUser($server_id, $remark, $volume, $days, $id);
                }
            }
        }else{
            $response = addUser($server_id, $uniqid, $protocol, $port, $expire_microdate, $remark, $volume, $netType, 'none', $rahgozar, $id); 
            if(!$response->success){
                if(strstr($response->msg, "Duplicate email")) $remark .= RandomString();
                elseif(strstr($response->msg, "Port already exists")) $port = rand(1111,65000);

                $response = addUser($server_id, $uniqid, $protocol, $port, $expire_microdate, $remark, $volume, $netType, 'none', $rahgozar, $id);
            }
        }
    }else {
        $response = addInboundAccount($server_id, $uniqid, $inbound_id, $expire_microdate, $remark, $volume, $limitip, null, $id); 
        if(!$response->success){
            if(strstr($response->msg, "Duplicate email")) $remark .= RandomString();

            $response = addInboundAccount($server_id, $uniqid, $inbound_id, $expire_microdate, $remark, $volume, $limitip, null, $id);
        }
    }
    if(is_null($response)){
        alert('❌ اتصال به سرور برقرار نیست لطفا به پشتیبان اطلاع دهید.');
        exit;
    }
	if($response == "inbound not Found"){
        alert("❌ | 🥺 سطر (inbound) با آیدی $inbound_id تو این سرور وجود نداره ، مدیر رو در جریان بزار ...");
		exit;
	}
	if(!$response->success){
        alert('❌با خطا مواجه شدید لطفا مجدد تلاش کنید اگر باز هم خطا گرفتید به پشتیبان پیام دهید .');
        sendMessage("خطای سرور {$serverInfo['title']}:\n\n" . ($response->msg), null, null, $admin);
        exit;
    }
    alert($mainValues['sending_config_to_user']);
	include 'phpqrcode/qrlib.php';
	
    if($serverType == "marzban"){
        $uniqid = $token = str_replace("/sub/", "", $response->sub_link);
        $subLink = $botState['subLinkState'] == "on"?$panelUrl . $response->sub_link:"";
        $vraylink = [$subLink];
        $vray_link = json_encode($response->vray_links);
    }else{
        $token = RandomString(30);
        $subLink = $botState['subLinkState']=="on"?$botUrl . "settings/subLink.php?token=" . $token:"";
        $vraylink = getConnectionLink($server_id, $uniqid, $protocol, $remark, $port, $netType, $inbound_id, $rahgozar, $customPath, $customPort, $customSni);
        $vray_link = json_encode($vraylink);
    }
    define('IMAGE_WIDTH',540);
    define('IMAGE_HEIGHT',540);
    foreach($vraylink as $link){
        $acc_text = "
😍 سفارش جدید شما
📡 پروتکل: $protocol
🔮 نام سرویس: $remark
🔋حجم سرویس: $volume گیگ
⏰ مدت سرویس: $days روز
" . ($botState['configLinkState'] != "off" && $serverType != "marzban"?"
💝 config : <code>$link</code>":"");
if($botState['subLinkState'] == "on") $acc_text .= "
\n🌐 subscription : <code>$subLink</code>";
    
        $file = RandomString().".png";
        $ecc = 'L'; 
        $pixel_Size = 11;
        $frame_Size = 0;
        QRcode::png($link, $file, $ecc, $pixel_Size, $frame_size);
    	addBorderImage($file);
    	
    	
        $backgroundImage = imagecreatefromjpeg("settings/QRCode.jpg");
        $qrImage = imagecreatefrompng($file);
        
        $qrSize = array('width' => imagesx($qrImage), 'height' => imagesy($qrImage));
        imagecopy($backgroundImage, $qrImage, 300, 300 , 0, 0, $qrSize['width'], $qrSize['height']);
        imagepng($backgroundImage, $file);
        imagedestroy($backgroundImage);
        imagedestroy($qrImage);

        sendPhoto($botUrl . $file, $acc_text,json_encode(['inline_keyboard'=>[[['text'=>$buttonValues['back_to_main'],'callback_data'=>"mainMenu"]]]]),"HTML");
        unlink($file);
    }
	$stmt = $connection->prepare("INSERT INTO `orders_list` 
	    (`userid`, `token`, `transid`, `fileid`, `server_id`, `inbound_id`, `remark`, `uuid`, `protocol`, `expire_date`, `link`, `amount`, `status`, `date`, `notif`, `rahgozar`, `agent_bought`)
	    VALUES (?, ?, '', ?, ?, ?, ?, ?, ?, ?, ?, ?,1, ?, 0, ?, ?)");
	$stmt->bind_param("isiiisssisiiii", $from_id, $token, $id, $server_id, $inbound_id, $remark, $uniqid, $protocol, $expire_date, $vray_link, $price, $date, $rahgozar, $agentBought);
    $stmt->execute();
    $order = $stmt->get_result();
    $stmt->close();
    
    if($inbound_id == 0) {
        $stmt = $connection->prepare("UPDATE `server_info` SET `ucount` = `ucount` - 1 WHERE `id`=?");
        $stmt->bind_param("i", $server_id);
        $stmt->execute();
        $stmt->close();
    }else{
        $stmt = $connection->prepare("UPDATE `server_plans` SET `acount` = `acount` - 1 WHERE `id`=?");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $stmt->close();
    }

    setUser('used','freetrial');    
}
if(preg_match('/^showMainButtonAns(\d+)/',$data,$match)){
    $stmt = $connection->prepare("SELECT * FROM `setting` WHERE `id` = ?");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    editText($message_id,$info['value'],json_encode(['inline_keyboard'=>[
        [['text'=>$buttonValues['back_button'],'callback_data'=>"mainMenu"]]
        ]]));
}
if(preg_match('/^marzbanHostSettings(\d+)/',$data,$match) && (kzmIsManager())){
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id` = ?");
    $stmt->bind_param('i', $match[1]);
    $stmt->execute();
    $serverId = $stmt->get_result()->fetch_assoc()['server_id'];
    $stmt->close();
    
    $hosts = getMarzbanHosts($serverId)->inbounds;
    $networkType = array();
    foreach($hosts as $key => $inbound){
        $networkType[] = [['text'=>$inbound->tag, 'callback_data'=>"selectHost{$match[1]}*_*{$inbound->protocol}*_*{$inbound->tag}"]];
    }
    $networkType[] = [['text'=>$buttonValues['cancel'], 'callback_data'=>"planDetails" . $match[1]]];
    $networkType = json_encode(['inline_keyboard'=>$networkType]);
    editText($message_id, "لطفا نوع شبکه های این پلن را انتخاب کنید",$networkType);
}
if(preg_match('/^selectHost(?<planId>\d+)\*_\*(?<protocol>.+)\*_\*(?<tag>.*)/',$data,$match) && (kzmIsManager())){
    $saveBtn = "ذخیره ✅";
    unset($markup[count($markup)-1]);
    if($markup[count($markup)-1][0]['text'] == $saveBtn) unset($markup[count($markup)-1]);
    foreach($markup as $key => $keyboard){
        if($keyboard[0]['callback_data'] == $data) $markup[$key][0]['text'] = $keyboard['0']['text'] == $match['tag'] . " ✅" ? $match['tag']:$match['tag'] . " ✅";
    }
        
    if(strstr(json_encode($markup,JSON_UNESCAPED_UNICODE), "✅") && !strstr(json_encode($markup,JSON_UNESCAPED_UNICODE), $saveBtn)){
        $markup[] = [['text'=>$saveBtn,'callback_data'=>"saveServerHost" . $match['planId']]];
    }
    $markup[] = [['text'=>$buttonValues['cancel'], 'callback_data'=>"planDetails" . $match['planId']]];
    $markup = json_encode(['inline_keyboard'=>array_values($markup)]);
    editKeys($markup);
}
if(preg_match('/^saveServerHost(\d+)/',$data,$match) && (kzmIsManager())){
    $inbounds = array();
    $proxies = array();
    unset($markup[count($markup)-1]);
    unset($markup[count($markup)-1]);
    
    foreach($markup as $key=>$value){
        $tag = trim(str_replace("✅", "", $value[0]['text'], $state));
        if($state > 0){
            preg_match('/^selectHost(?<serverId>\d+)\*_\*(?<protocol>.+)\*_\*(?<tag>.*)/',$value[0]['callback_data'],$info);
            $inbounds[$info['protocol']][] = $tag;
            $proxies[$info['protocol']] = array();

            if($info['protocol'] == "vless"){
                $proxies["vless"] = ["flow" => ""];
            }
            elseif($info['protocol'] == "shadowsocks"){
                $proxies["shadowsocks"] = ['method' => "chacha20-ietf-poly1305"];
            }
        }
    }
    $info = json_encode(['inbounds'=>$inbounds, 'proxies'=>$proxies]);
    $stmt = $connection->prepare("UPDATE `server_plans` SET `custom_sni`=? WHERE `id`=?");
    $stmt->bind_param("si", $info, $match[1]);
    $stmt->execute();
    $stmt->close();
    
    editText($message_id, "با موفقیت ذخیره شد",getPlanDetailsKeys($match[1]));
    setUser();
}
if($data=="rejectedAgentList" && (kzmIsManager())){
    $keys = getRejectedAgentList();
    if($keys != null){
        editText($message_id,"لیست کاربران رد شده از نمایندگی",$keys);
    }else alert("کاربری یافت نشد");
}
if(preg_match('/^releaseRejectedAgent(\d+)/',$data,$match) && (kzmIsManager())){
    $stmt = $connection->prepare("UPDATE `users` SET `is_agent` = 0 WHERE `userid` = ?");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $stmt->close();
    
    alert($mainValues['saved_successfuly']);
    $keys = getRejectedAgentList();
    if($keys != null){
        editText($message_id,"لیست کاربران رد شده از نمایندگی",$keys);
    }else editText($message_id,"کاربری یافت نشد",json_encode(['inline_keyboard'=>[[['text'=>$buttonValues['back_to_main'],'callback_data'=>"managePanel"]]]]));
}
if($data=="showUUIDLeft" && ($botState['searchState']=="on" || kzmIsManager())){
    delMessage();
    sendMessage($mainValues['send_config_uuid'],$cancelKey);
    setUser('showAccount');
}
if($userInfo['step'] == "showAccount" and $text != $buttonValues['cancel']){
    if(preg_match('/^vmess:\/\/(.*)/',$text,$match)){
        $jsonDecode = json_decode(base64_decode($match[1]),true);
        $text = $jsonDecode['id'];
        $marzbanText = $match[1];
    }elseif(preg_match('/^vless:\/\/(.*?)\@/',$text,$match)){
        $marzbanText = $text = $match[1];
    }elseif(preg_match('/^trojan:\/\/(.*?)\@/',$text,$match)){
        $marzbanText = $text = $match[1];
    }elseif(!preg_match('/[a-f0-9]{8}\-[a-f0-9]{4}\-4[a-f0-9]{3}\-(8|9|a|b)[a-f0-9]{3}\-[a-f0-9]{12}/', $text)){
        sendMessage($mainValues['not_correct_text']);
        exit();
    }
    $text = htmlspecialchars(stripslashes(trim($text)));
    sendMessage($mainValues['please_wait_message'], $removeKeyboard);
    
    $stmt = $connection->prepare("SELECT * FROM `server_config`");
    $stmt->execute();
    $serversList = $stmt->get_result();
    $stmt->close();
    $found = false; 
    $isMarzban = false;
    while($row = $serversList->fetch_assoc()){
        $serverId = $row['id'];
        $serverType = $row['type'];
        
        if($serverType == "marzban"){
            $usersList = getMarzbanJson($serverId)->users;
            if(strstr(json_encode($usersList, JSON_UNESCAPED_UNICODE), $marzbanText) && !empty($marzbanText)){
                $found = true;
                $isMarzban = true;
                foreach($usersList as $key => $config){
                    if(strstr(json_encode($config->links, JSON_UNESCAPED_UNICODE), $marzbanText)){
                	    $remark = $config->username;
                        $total = $config->data_limit!=0?sumerize($config->data_limit):"نامحدود";
                        $totalUsed = sumerize($config->used_traffic);
                        $state = $config->status == "active"?$buttonValues['active']:$buttonValues['deactive'];
                        $expiryTime = $config->expire != 0?jdate("Y-m-d H:i:s",$config->expire):"نامحدود";
                        $leftMb = $config->data_limit!=0?$config->data_limit - $config->used_traffic:"نامحدود";
                        
                        if(is_numeric($leftMb)){
                            if($leftMb<0) $leftMb = 0;
                            else $leftMb = sumerize($leftMb);
                        }
                        
                        $expiryDay = $config->expire != 0?
                            floor(
                                ($config->expire - time())/(60 * 60 * 24)
                                ):
                                "نامحدود";    
                        if(is_numeric($expiryDay)){
                            if($expiryDay<0) $expiryDay = 0;
                        }
                	    $configLocation = ["remark" => $remark ,"uuid" =>$text, "marzban"=>true];
                        break;
                    }
                }
                break;
            }
        }else{
            $response = getJson($serverId);
            if($response->success){
                if(strstr(json_encode($response->obj), $text)){
                    $found = true;
                    $list = $response->obj;
                    if(!isset($list[0]->clientStats)){
                        foreach($list as $keys=>$packageInfo){
                        	if(strstr($packageInfo->settings, $text)){
                        	    $configLocation = ["remark"=> $packageInfo->remark, "uuid" =>$text];
                        	    $remark = $packageInfo->remark;
                                $upload = sumerize($packageInfo->up);
                                $download = sumerize($packageInfo->down);
                                $state = $packageInfo->enable == true?$buttonValues['active']:$buttonValues['deactive'];
                                $totalUsed = sumerize($packageInfo->up + $packageInfo->down);
                                $total = $packageInfo->total!=0?sumerize($packageInfo->total):"نامحدود";
                                $expiryTime = $packageInfo->expiryTime != 0?jdate("Y-m-d H:i:s",substr($packageInfo->expiryTime,0,-3)):"نامحدود";
                                $leftMb = $packageInfo->total!=0?sumerize($packageInfo->total - $packageInfo->up - $packageInfo->down):"نامحدود";
                                $expiryDay = $packageInfo->expiryTime != 0?
                                    floor(
                                        (substr($packageInfo->expiryTime,0,-3)-time())/(60 * 60 * 24))
                                        :
                                        "نامحدود";
                                if(is_numeric($expiryDay)){
                                    if($expiryDay<0) $expiryDay = 0;
                                }
                                break;
                        	}
                        }
                    }
                    else{
                        $keys = -1;
                        $settings = array_column($list,'settings');
                        foreach($settings as $key => $value){
                        	if(strstr($value, $text)){
                        		$keys = $key;
                        		break;
                        	}
                        }
                        if($keys == -1){
                            $found = false;
                            break;
                        }
                        $clientsSettings = json_decode($list[$keys]->settings,true)['clients'];
                        if(!is_array($clientsSettings)){
                            sendMessage("با عرض پوزش، متأسفانه مشکلی رخ داده است، لطفا مجدد اقدام کنید");
                            exit();
                        }
                        $settingsId = array_column($clientsSettings,'id');
                        $settingKey = array_search($text,$settingsId);
                        
                        if(!isset($clientsSettings[$settingKey]['email'])){
                            $packageInfo = $list[$keys];
                    	    $configLocation = ["remark" => $packageInfo->remark ,"uuid" =>$text];
                    	    $remark = $packageInfo->remark;
                            $upload = sumerize($packageInfo->up);
                            $download = sumerize($packageInfo->down);
                            $state = $packageInfo->enable == true?$buttonValues['active']:$buttonValues['deactive'];
                            $totalUsed = sumerize($packageInfo->up + $packageInfo->down);
                            $total = $packageInfo->total!=0?sumerize($packageInfo->total):"نامحدود";
                            $expiryTime = $packageInfo->expiryTime != 0?jdate("Y-m-d H:i:s",substr($packageInfo->expiryTime,0,-3)):"نامحدود";
                            $leftMb = $packageInfo->total!=0?sumerize($packageInfo->total - $packageInfo->up - $packageInfo->down):"نامحدود";
                            if(is_numeric($leftMb)){
                                if($leftMb<0){
                                    $leftMb = 0;
                                }else{
                                    $leftMb = sumerize($packageInfo->total - $packageInfo->up - $packageInfo->down);
                                }
                            }
    
                            
                            $expiryDay = $packageInfo->expiryTime != 0?
                                floor(
                                    (substr($packageInfo->expiryTime,0,-3)-time())/(60 * 60 * 24)
                                    ):
                                    "نامحدود";    
                            if(is_numeric($expiryDay)){
                                if($expiryDay<0) $expiryDay = 0;
                            }
                        }else{
                            $email = $clientsSettings[$settingKey]['email'];
                            $clientState = $list[$keys]->clientStats;
                            $emails = array_column($clientState,'email');
                            $emailKey = array_search($email,$emails);                    
                 
                            // if($clientState[$emailKey]->total != 0 || $clientState[$emailKey]->up != 0  ||  $clientState[$emailKey]->down != 0 || $clientState[$emailKey]->expiryTime != 0){
                            if(count($clientState) > 1){
                        	    $configLocation = ["id" => $list[$keys]->id, "remark"=>$email, "uuid"=>$text];
                                $upload = sumerize($clientState[$emailKey]->up);
                                $download = sumerize($clientState[$emailKey]->down);
                                $total = $clientState[$emailKey]->total==0 && $list[$keys]->total !=0?$list[$keys]->total:$clientState[$emailKey]->total;
                                $leftMb = $total!=0?($total - $clientState[$emailKey]->up - $clientState[$emailKey]->down):"نامحدود";
                                if(is_numeric($leftMb)){
                                    if($leftMb<0){
                                        $leftMb = 0;
                                    }else{
                                        $leftMb = sumerize($total - $clientState[$emailKey]->up - $clientState[$emailKey]->down);
                                    }
                                }
                                $totalUsed = sumerize($clientState[$emailKey]->up + $clientState[$emailKey]->down);
                                $total = $total!=0?sumerize($total):"نامحدود";
                                $expTime = $clientState[$emailKey]->expiryTime == 0 && $list[$keys]->expiryTime?$list[$keys]->expiryTime:$clientState[$emailKey]->expiryTime;
                                $expiryTime = $expTime != 0?jdate("Y-m-d H:i:s",substr($expTime,0,-3)):"نامحدود";
                                $expiryDay = $expTime != 0?
                                    floor(
                                        ((substr($expTime,0,-3)-time())/(60 * 60 * 24))
                                        ):
                                        "نامحدود";
                                if(is_numeric($expiryDay)){
                                    if($expiryDay<0) $expiryDay = 0;
                                }
                                $state = $clientState[$emailKey]->enable == true?$buttonValues['active']:$buttonValues['deactive'];
                                $remark = $email;
                            }
                            else{
                                $clientUpload = $clientState[$emailKey]->up;
                                $clientDownload = $clientState[$emailKey]->down;
                                $clientTotal = $clientState[$emailKey]->total;
                                $clientExpTime = $clientState[$emailKey]->expiryTime;
                                
                                $up = $list[$keys]->up;
                                $down = $list[$keys]->down;
                                $total = $list[$keys]->total;
                                $expiry = $list[$keys]->expiryTime;
                                
                                if(($clientTotal != 0 || $clientTotal != null) && ($clientExpTime != 0 || $clientExpTime != null)){
                                    $up = $clientUpload;
                                    $down = $clientDownload;
                                    $total = $clientTotal;
                                    $expiry = $clientExpTime;
                                }
    
                                $upload = sumerize($up);
                                $download = sumerize($down);
                                $configLocation = ["uuid" => $text, "remark"=>$list[$keys]->remark];
                                $leftMb = $total!=0?($total - $up - $down):"نامحدود";
                                if(is_numeric($leftMb)){
                                    if($leftMb<0){
                                        $leftMb = 0;
                                    }else{
                                        $leftMb = sumerize($total - $up - $down);
                                    }
                                }
                                $totalUsed = sumerize($up + $down);
                                $total = $total!=0?sumerize($total):"نامحدود";
                                
                                
                                $expiryTime = $expiry != 0?jdate("Y-m-d H:i:s",substr($expiry,0,-3)):"نامحدود";
                                $expiryDay = $expiry != 0?
                                    floor(
                                        ((substr($expiry,0,-3)-time())/(60 * 60 * 24))
                                        ):
                                        "نامحدود";
                                if(is_numeric($expiryDay)){
                                    if($expiryDay<0) $expiryDay = 0;
                                }
                                $state = $list[$keys]->enable == true?$buttonValues['active']:$buttonValues['deactive'];
                                $remark = $list[$keys]->remark;
                            }
                        }
                    }
                    break;
                }
            }
        }
    }
    if(!$found){
         sendMessage("ای وای ، اطلاعاتت اشتباهه 😔",$cancelKey);
    }else{
        setUser();
        $keys = json_encode(['inline_keyboard'=>array_merge([
        [
            ['text'=>$state??" ",'callback_data'=>"wizwizch"],
            ['text'=>"🔘 وضعیت اکانت 🔘",'callback_data'=>"wizwizch"],
            ],
        [
    		['text'=>$remark??" ",'callback_data'=>"wizwizch"],
            ['text'=>"« نام اکانت »",'callback_data'=>"wizwizch"],
            ]],(!$isMarzban?[
        [
            ['text'=>$upload?? " ",'callback_data'=>"wizwizch"],
            ['text'=>"√ آپلود √",'callback_data'=>"wizwizch"],
            ],
        [
            ['text'=>$download??" ",'callback_data'=>"wizwizch"],
            ['text'=>"√ دانلود √",'callback_data'=>"wizwizch"],
            ]]:[
        [
            ['text'=>$totalUsed?? " ",'callback_data'=>"wizwizch"],
            ['text'=>"√ آپلود + دانلود √",'callback_data'=>"wizwizch"],
            ]]),[
        [
            ['text'=>$total??" ",'callback_data'=>"wizwizch"],
            ['text'=>"† حجم کلی †",'callback_data'=>"wizwizch"],
            ],
        [
            ['text'=>$leftMb??" ",'callback_data'=>"wizwizch"],
            ['text'=>"~ حجم باقیمانده ~",'callback_data'=>"wizwizch"],
            ],
        [
            ['text'=>$expiryTime??" ",'callback_data'=>"wizwizch"],
            ['text'=>"تاریخ اتمام",'callback_data'=>"wizwizch"],
            ],
        [
            ['text'=>$expiryDay??" ",'callback_data'=>"wizwizch"],
            ['text'=>"تعداد روز باقیمانده",'callback_data'=>"wizwizch"],
            ],
        (($botState['renewAccountState'] == "on" && $botState['updateConfigLinkState'] == "on")?
            [
                ['text'=>$buttonValues['renew_config'],'callback_data'=>"sConfigRenew" . $serverId],
                ['text'=>$buttonValues['update_config_connection'],'callback_data'=>"sConfigUpdate" . $serverId],
                ]:[]
                ),
        (($botState['renewAccountState'] != "on" && $botState['updateConfigLinkState'] == "on")?
            [
                ['text'=>$buttonValues['update_config_connection'],'callback_data'=>"sConfigUpdate" . $serverId]
                ]:[]
                ),
        (($botState['renewAccountState'] == "on" && $botState['updateConfigLinkState'] != "on")?
            [
                ['text'=>$buttonValues['renew_config'],'callback_data'=>"sConfigRenew" . $serverId]
                ]:[]
                ),
        [['text'=>"صفحه اصلی",'callback_data'=>"mainMenu"]]
        ])]);
        setUser(json_encode($configLocation,488), "temp");
        sendMessage("🔰مشخصات حسابت:",$keys,"MarkDown");
    }
}

if(preg_match('/sConfigRenew(\d+)/', $data,$match)){
    if($botState['sellState']=="off" && !kzmIsManager()){ alert($mainValues['bot_is_updating']); exit(); }
    
    alert($mainValues['please_wait_message']);
    $server_id = $match[1];
    if(empty($userInfo['temp'])){delMessage(); exit();}
    
    $configInfo = json_decode($userInfo['temp'],true);
    $inboundId = $configInfo['id']??0;
    $uuid = $configInfo['uuid'];
    $remark = $configInfo['remark'];

    if(isset($configInfo['marzban'])){
        $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `server_id` = ? AND `custom_sni` LIKE '%inbounds%' AND `active` = 1 AND `price` != 0");
        $stmt->bind_param("i", $server_id);
    }else{
        $response = getJson($server_id)->obj;
        if($response == null){delMessage(); exit();}
        if($inboundId == 0){
            foreach($response as $row){
                $clients = json_decode($row->settings)->clients;
                if($clients[0]->id == $uuid || $clients[0]->password == $uuid) {
                    $port = $row->port;
                    $protocol = $row->protocol;
                    $configReality = json_decode($row->streamSettings)->security == "reality"?"true":"false";
                    break;
                }
            }
            $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `server_id` = ? AND `inbound_id` = 0 AND `protocol` = ? AND `active` = 1 AND `price` != 0 AND `rahgozar` = 0");
        }else{
            foreach($response as $row){
                if($row->id == $inboundId) {
                    $port = $row->port;
                    $protocol = $row->protocol;
                    $configReality = json_decode($row->streamSettings)->security == "reality"?"true":"false";
                    break;
                }
            }
            $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `server_id` = ? AND `inbound_id` != 0 AND `protocol` = ? AND `active` = 1 AND `price` != 0 AND `rahgozar` = 0");
        }
        $stmt->bind_param("is", $server_id, $protocol);
    }
    
    $stmt->execute();
    $plans = $stmt->get_result();
    $stmt->close();
    if($plans->num_rows > 0){
        $keyboard = [];
        while($file = $plans->fetch_assoc()){ 
            $add = false;
            
            if(isset($configInfo['marzban'])) $add = true;
            else{
                $stmt = $connection->prepare("SELECT * FROM `server_config` WHERE `id` = ?");
                $stmt->bind_param("i", $server_id);
                $stmt->execute();
                $isReality = $stmt->get_result()->fetch_assoc()['reality'];
                $stmt->close();
                
                if($isReality == $configReality) $add = true;
            }
            
            if($add){
                $id = $file['id'];
                $name = $file['title'];
                $price = kzmRPrice($file['price'],$file['id'],$file['server_id']);
                $price = ($price == 0) ? 'رایگان' : number_format($price).' تومان ';
                $keyboard[] = ['text' => "$name - $price", 'callback_data' => "sConfigRenewPlan{$id}_{$inboundId}"];
            }
        }
        $keyboard[] = ['text' => $buttonValues['back_to_main'], 'callback_data' => "mainMenu"];
        $keyboard = array_chunk($keyboard,1);
        editText($message_id, "3️⃣ مرحله سه:

یکی از پلن هارو انتخاب کن و برو برای پرداختش 🤲 🕋", json_encode(['inline_keyboard'=>$keyboard]));
    }else sendMessage("💡پلنی در این دسته بندی وجود ندارد ");
}
if(preg_match('/sConfigRenewPlan(\d+)_(\d+)/',$data, $match) && ($botState['sellState']=="on" ||kzmIsManager()) && $text != $buttonValues['cancel']){
    $id = $match[1];
	$inbound_id = $match[2];


    if(empty($userInfo['temp'])){delMessage(); exit();}
    
    $configInfo = json_decode($userInfo['temp'],true);
    $uuid = $configInfo['uuid'];
    $remark = $configInfo['remark'];

    alert($mainValues['receving_information']);
    delMessage();
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=? and `active`=1");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $respd = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!$respd)kzmStop('پلن فعال یافت نشد.');
    
    $stmt = $connection->prepare("SELECT * FROM `server_categories` WHERE `id`=?");
    $stmt->bind_param("i", $respd['catid']);
    $stmt->execute();
    $catname = $stmt->get_result()->fetch_assoc()['title'];
    $stmt->close();
    
    $name = $catname." ".$respd['title'];
    $desc = $respd['descr'];
	$sid = $respd['server_id'];
	$keyboard = array();
    $gross = (int)$respd['price'];
    $price = kzmRPrice($gross,$id,$sid);
    $token = base64_encode("{$from_id}.{$id}");
    
    $hash_id = RandomString();
    $stmt = $connection->prepare("DELETE FROM `pays` WHERE `user_id` = ? AND `type` = 'RENEW_SCONFIG' AND `state` = 'pending' AND (`payid` IS NULL OR `payid` = '')");
    $stmt->bind_param("i", $from_id);
    $stmt->execute();
    $stmt->close();

    setUser('', 'temp');
    $description = json_encode(["uuid"=>$uuid, "remark"=>$remark, 'marzban' => isset($configInfo['marzban'])],488);
    $time = time();
    $stmt = $connection->prepare("INSERT INTO `pays` (`hash_id`, `description`, `user_id`, `type`, `plan_id`, `volume`, `day`, `price`, `request_date`, `state`, `kzm_reward_gross`)
                                    VALUES (?, ?, ?, 'RENEW_SCONFIG', ?, ?, '0', ?, ?, 'pending', ?)");
    $stmt->bind_param("ssiiiiii", $hash_id, $description, $from_id, $id, $inbound_id, $price, $time, $gross);
    $stmt->execute();
    $rowId = $stmt->insert_id;
    $stmt->close();

    
    if($botState['cartToCartState'] == "on") $keyboard[] = [['text' => $buttonValues['cart_to_cart'],  'callback_data' => "payWithCartToCart$hash_id"]];
    if($botState['nowPaymentOther'] == "on") $keyboard[] = [['text' => $buttonValues['now_payment_gateway'],  'url' => $botUrl . "pay/?nowpayment&hash_id=" . $hash_id]];
    if($botState['zarinpal'] == "on") $keyboard[] = [['text' => $buttonValues['zarinpal_gateway'],  'url' => $botUrl . "pay/?zarinpal&hash_id=" . $hash_id]];
    if($botState['nextpay'] == "on") $keyboard[] = [['text' => $buttonValues['nextpay_gateway'],  'url' => $botUrl . "pay/?nextpay&hash_id=" . $hash_id]];
    if($botState['weSwapState'] == "on") $keyboard[] = [['text' => $buttonValues['weswap_gateway'],  'callback_data' => "payWithWeSwap" . $hash_id]];
    if($botState['walletState'] == "on") $keyboard[] = [['text' => $buttonValues['pay_with_wallet'],  'callback_data' => "payWithWallet$hash_id"]];
    if($botState['tronWallet'] == "on") $keyboard[] = [['text' => $buttonValues['tron_gateway'],  'callback_data' => "payWithTronWallet" . $hash_id]];

	$keyboard[] = [['text' => $buttonValues['back_to_main'], 'callback_data' => "mainMenu"]];
    sendMessage(str_replace(['PLAN-NAME', 'PRICE', 'DESCRIPTION'], [$name, $price, $desc], $mainValues['buy_subscription_detail']).kzmRInvoiceText($gross,$price), json_encode(['inline_keyboard'=>$keyboard]), "HTML");
}
if(preg_match('/sConfigUpdate(\d+)/', $data,$match)){
    alert($mainValues['please_wait_message']);
    $server_id = $match[1];
    if(empty($userInfo['temp'])){delMessage(); exit();}
    
    $configInfo = json_decode($userInfo['temp'],true);
    $inboundId = $configInfo['id']??0;
    $uuid = $configInfo['uuid'];
    $remark = $configInfo['remark'];


    if(isset($configInfo['marzban'])){
        $info = getMarzbanUserInfo($server_id, $remark);
        $vraylink = $info->links;
    }else{
        $response = getJson($server_id)->obj;
        if($response == null){delMessage(); exit();}
        
        if($inboundId == 0){
            foreach($response as $row){
                $clients = json_decode($row->settings)->clients;
                if($clients[0]->id == $uuid || $clients[0]->password == $uuid) {
                    $port = $row->port;
                    $protocol = $row->protocol;
                    $netType = json_decode($row->streamSettings)->network;
                    break;
                }
            }
        }else{
            foreach($response as $row){
                if($row->id == $inboundId) {
                    $port = $row->port;
                    $protocol = $row->protocol;
                    $netType = json_decode($row->streamSettings)->network;
                    break;
                }
            }
        }
        
        if($uuid == null){delMessage(); exit();}
        $vraylink = getConnectionLink($server_id, $uuid, $protocol, $remark, $port, $netType, $inboundId);
    }
    
    if($vraylink == null){delMessage(); exit();}
    include 'phpqrcode/qrlib.php';  
    define('IMAGE_WIDTH',540);
    define('IMAGE_HEIGHT',540);
    foreach($vraylink as $vray_link){
        $acc_text = $botState['configLinkState'] != "off"?"<code>$vray_link</code>":".";
    
        $ecc = 'L';
        $pixel_Size = 11;
        $frame_Size = 0;
        
        $file = RandomString() .".png";
        QRcode::png($vray_link, $file, $ecc, $pixel_Size, $frame_Size);
    	addBorderImage($file);
    	
        $backgroundImage = imagecreatefromjpeg("settings/QRCode.jpg");
        $qrImage = imagecreatefrompng($file);
        
        $qrSize = array('width' => imagesx($qrImage), 'height' => imagesy($qrImage));
        imagecopy($backgroundImage, $qrImage, 300, 300 , 0, 0, $qrSize['width'], $qrSize['height']);
        imagepng($backgroundImage, $file);
        imagedestroy($backgroundImage);
        imagedestroy($qrImage);

        sendPhoto($botUrl . $file, $acc_text,null,"HTML");
        unlink($file);
    }
}

if (($data == 'addNewPlan' || $data=="addNewRahgozarPlan" || $data == "addNewMarzbanPlan") and ((kzmIsManager()))){
    setUser($data);
    $stmt = $connection->prepare("DELETE FROM `server_plans` WHERE `active`=0");
    $stmt->execute();
    $stmt->close();
    if($data=="addNewPlan" || $data == "addNewMarzbanPlan"){
        $sql = "INSERT INTO `server_plans` (`fileid`, `catid`, `server_id`, `inbound_id`, `acount`, `limitip`, `title`, `protocol`, `days`, `volume`, `type`, `price`, `descr`, `pic`, `active`, `step`, `date`)
                                            VALUES ('', 0,0,0,0, 1, '', '', 0, 0, '', 0, '', '',0,1, ?);";
    }elseif($data=="addNewRahgozarPlan"){
        $sql = "INSERT INTO `server_plans` (`fileid`, `catid`, `server_id`, `inbound_id`, `acount`, `limitip`, `title`, `protocol`, `days`, `volume`, `type`, `price`, `descr`, `pic`, `active`, `step`, `date`, `rahgozar`)
                    VALUES ('', 0,0,0,0, 1, '', '', 0, 0, '', 0, '', '',0,1, ?, 1);";
    }
    $stmt = $connection->prepare($sql);
    $stmt->bind_param("i", $time);
    $stmt->execute();
    $stmt->close();
    delMessage();
    $msg = '❗️یه عنوان برا پلن انتخاب کن:';
    sendMessage($msg,$cancelKey);
    exit;
}
if(preg_match('/(addNewRahgozarPlan|addNewPlan|addNewMarzbanPlan)/',$userInfo['step']) and $text!=$buttonValues['cancel'] && (kzmIsManager())){
    $catkey = [];
    $stmt = $connection->prepare("SELECT * FROM `server_categories` WHERE `parent` =0 and `active`=1");
    $stmt->execute();
    $cats = $stmt->get_result();
    $stmt->close();

    while ($cat = $cats->fetch_assoc()){
        $id = $cat['id'];
        $name = $cat['title'];
        $catkey[] = ["$id - $name"];
    }
    $catkey[] = [$buttonValues['cancel']];

    $step = checkStep('server_plans');

    if($step==1 and $text!=$buttonValues['cancel']){
        $msg = '🔰 لطفا قیمت پلن رو به تومان وارد کنید!';
        if(strlen($text)>1){
            $stmt = $connection->prepare("UPDATE `server_plans` SET `title`=?,`step`=2 WHERE `active`=0 and `step`=1");
            $stmt->bind_param("s", $text);
            $stmt->execute();
            $stmt->close();
            sendMessage($msg,$cancelKey);
        }
    } 
    if($step==2 and $text!=$buttonValues['cancel']){
        $msg = '🔰لطفا یه دسته از لیست زیر برا پلن انتخاب کن ';
        if(is_numeric($text)){
            $stmt = $connection->prepare("UPDATE `server_plans` SET `price`=?,`step`=3 WHERE `active`=0");
            $stmt->bind_param("s", $text);
            $stmt->execute();
            $stmt->close();
            sendMessage($msg,json_encode(['keyboard'=>$catkey,'resize_keyboard'=>true]));
        }else{
            $msg = '‼️ لطفا یک مقدار عددی وارد کنید';
            sendMessage($msg,$cancelKey);
        }
    } 
    if($step==3 and $text!=$buttonValues['cancel']){
        $srvkey = [];

        $stmt = $connection->prepare("SELECT `id` FROM `server_config` WHERE `type` = 'marzban'");
        $stmt->execute();
        $info = $stmt->get_result()->fetch_all();
        $stmt->close();
        
        
        
        $marzbanList = array_column($info, 0); 
        if(count($marzbanList) > 0) $condition  = " AND `id` " .($userInfo['step'] == "addNewMarzbanPlan"?"IN":"NOT IN") . " (" . implode(", ", $marzbanList) . ")";
        else $condition = "";


        $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `active`=1 $condition");
        $stmt->execute();
        
        $srvs = $stmt->get_result();
        $stmt->close();
        sendMessage($mainValues['please_wait_message'],$cancelKey);
        while($srv = $srvs->fetch_assoc()){
            $id = $srv['id'];
            $title = $srv['title'];
            $srvkey[] = ['text' => "$title", 'callback_data' => "selectNewPlanServer$id"];
        }
        $srvkey = array_chunk($srvkey,2);
        sendMessage("لطفا یکی از سرورها رو انتخاب کن 👇 ", json_encode([
                'inline_keyboard' => $srvkey]), "HTML");
        $inarr = 0;
        foreach ($catkey as $op) {
            if (in_array($text, $op) and $text != $buttonValues['cancel']) {
                $inarr = 1;
            }
        }
        if( $inarr==1 ){
            $input = explode(' - ',$text);
            $catid = $input[0];
            $stmt = $connection->prepare("UPDATE `server_plans` SET `catid`=?,`step`=50 WHERE `active`=0");
            $stmt->bind_param("i", $catid);
            $stmt->execute();
            $stmt->close();

            sendMessage($msg,$cancelKey);
        }else{
            $msg = '‼️ لطفا فقط یکی از گزینه های پیشنهادی زیر را انتخاب کنید';
            sendMessage($msg,$catkey);
        }
    } 
    if($step==50 and $text!=$buttonValues['cancel'] and preg_match('/selectNewPlanServer(\d+)/', $data,$match)){
        $newStep = $userInfo['step'] == "addNewMarzbanPlan"?53:51;
        
        $stmt = $connection->prepare("UPDATE `server_plans` SET `server_id`=?,`step`=? WHERE `active`=0");
        $stmt->bind_param("ii", $match[1], $newStep);
        $stmt->execute();
        $stmt->close();

        $keys = json_encode(['inline_keyboard'=>[
            [['text'=>"🎖پورت اختصاصی",'callback_data'=>"withSpecificPort"]],
            [['text'=>"🎗پورت اشتراکی",'callback_data'=>"withSharedPort"]]
            ]]);
        if($userInfo['step'] != "addNewMarzbanPlan") editText($message_id, "لطفا نوعیت پورت پنل رو انتخاب کنید", $keys);
        else editText($message_id, "📅 | لطفا تعداد روز های اعتبار این پلن را وارد کنید:");
    }
    if($step==51 and $text!=$buttonValues['cancel'] and preg_match('/^with(Specific|Shared)Port/',$data,$match)){
        if($userInfo['step'] == "addNewRahgozarPlan") $msg =  "📡 | لطفا پروتکل پلن مورد نظر را وارد کنید (vless | vmess)";
        else $msg =  "📡 | لطفا پروتکل پلن مورد نظر را وارد کنید (vless | vmess | trojan)";
        editText($message_id,$msg);
        if($match[1] == "Shared"){
            $stmt = $connection->prepare("UPDATE `server_plans` SET `step`=60 WHERE `active`=0");
            $stmt->execute();
            $stmt->close();
        }
        elseif($match[1] == "Specific"){
            $stmt = $connection->prepare("UPDATE server_plans SET step=52 WHERE active=0");
            $stmt->execute();
            $stmt->close();
        }
    }
    if($step==60 and $text!=$buttonValues['cancel']){
        if($text != "vless" && $text != "vmess" && $text != "trojan" && $userInfo['step'] == "addNewPlan"){
            sendMessage("لطفا فقط پروتکل های vless و vmess را وارد کنید",$cancelKey);
            exit();
        }
        elseif($text != "vless" && $text != "vmess" && $userInfo['step'] == "addNewRahgozarPlan"){
            sendMessage("لطفا فقط پروتکل های vless و vmess را وارد کنید",$cancelKey);
            exit();
        }
        
        $stmt = $connection->prepare("UPDATE `server_plans` SET `protocol`=?,`step`=61 WHERE `active`=0");
        $stmt->bind_param("s", $text);
        $stmt->execute();
        $stmt->close();
        sendMessage("📅 | لطفا تعداد روز های اعتبار این پلن را وارد کنید:");
    }
    if($step==61 and $text!=$buttonValues['cancel']){
        if(!is_numeric($text)){
            sendMessage($mainValues['send_only_number']);
            exit();
        }
        
        $stmt = $connection->prepare("UPDATE `server_plans` SET `days`=?,`step`=62 WHERE `active`=0");
        $stmt->bind_param("i", $text);
        $stmt->execute();
        $stmt->close();

        sendMessage("🔋 | لطفا مقدار حجم به GB این پلن را وارد کنید:");
    }
    if($step==62 and $text!=$buttonValues['cancel']){
        if(!is_numeric($text)){
            sendMessage($mainValues['send_only_number']);
            exit();
        }
        
        $stmt = $connection->prepare("UPDATE `server_plans` SET `volume`=?,`step`=63 WHERE `active`=0");
        $stmt->bind_param("d", $text);
        $stmt->execute();
        $stmt->close();
        sendMessage("🛡 | لطفا آیدی سطر کانکشن در پنل را وارد کنید:");
    }
    if($step==63 and $text!=$buttonValues['cancel']){
        if(!is_numeric($text)){
            sendMessage($mainValues['send_only_number']);
            exit();
        }
        
        $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `active` = 0");
        $stmt->execute();
        $res = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        
        $response = getJson($res['server_id'])->obj;
        foreach($response as $row){
            if($row->id == $text) {
                $netType = json_decode($row->streamSettings)->network;
            }
        }        
        if(is_null($netType)){
            sendMessage("کانفیگی با این سطر آیدی یافت نشد");
            exit();
        }
        
        $stmt = $connection->prepare("UPDATE `server_plans` SET `type` = ?, `inbound_id`=?,`step`=64 WHERE `active`=0");
        $stmt->bind_param("si", $netType, $text);
        $stmt->execute();
        $stmt->close();

        sendMessage("لطفا ظرفیت تعداد اکانت رو پورت مورد نظر را وارد کنید");
    }
    if($step==64 and $text!=$buttonValues['cancel']){
        if(!is_numeric($text)){
            sendMessage($mainValues['send_only_number']);
            exit();
        }
        
        $stmt = $connection->prepare("UPDATE `server_plans` SET `acount`=?,`step`=65 WHERE `active`=0");
        $stmt->bind_param("i", $text);
        $stmt->execute();
        $stmt->close();

        sendMessage("🧲 | لطفا تعداد چند کاربره این پلن را وارد کنید ( 0 نامحدود است )");
    }
    if($step==65 and $text!=$buttonValues['cancel']){
        if(!is_numeric($text)){
            sendMessage($mainValues['send_only_number']);
            exit();
        }
        $stmt = $connection->prepare("UPDATE `server_plans` SET `limitip`=?,`step`=4 WHERE `active`=0");
        $stmt->bind_param("s", $text);
        $stmt->execute();
        $stmt->close();

        $msg = '🔻یه توضیح برای پلن مورد نظرت بنویس:';
        sendMessage($msg,$cancelKey); 
    }
    if($step==52 and $text!=$buttonValues['cancel']){
        if($userInfo['step'] == "addNewPlan" && $text != "vless" && $text != "vmess" && $text != "trojan"){
            sendMessage("لطفا فقط پروتکل های vless و vmess را وارد کنید",$cancelKey);
            exit();
        }elseif($userInfo['step'] == "addNewRahgozarPlan" && $text != "vless" && $text != "vmess"){
            sendMessage("لطفا فقط پروتکل های vless و vmess را وارد کنید",$cancelKey);
            exit();
        }
        
        $stmt = $connection->prepare("UPDATE `server_plans` SET `protocol`=?,`step`=53 WHERE `active`=0");
        $stmt->bind_param("s", $text);
        $stmt->execute();
        $stmt->close();

        sendMessage("📅 | لطفا تعداد روز های اعتبار این پلن را وارد کنید:");
    }
    if($step==53 and $text!=$buttonValues['cancel']){
        if(!is_numeric($text)){
            sendMessage($mainValues['send_only_number']);
            exit();
        }
        
        $stmt = $connection->prepare("UPDATE `server_plans` SET `days`=?,`step`=54 WHERE `active`=0");
        $stmt->bind_param("i", $text);
        $stmt->execute();
        $stmt->close();

        sendMessage("🔋 | لطفا مقدار حجم به GB این پلن را وارد کنید:");
    }
    if($step==54 and $text!=$buttonValues['cancel']){
        if(!is_numeric($text)){
            sendMessage($mainValues['send_only_number']);
            exit();
        }
        
        if($userInfo['step'] == "addNewPlan"){
            $sql = ("UPDATE `server_plans` SET `volume`=?,`step`=55 WHERE `active`=0");
            $msg = "🔉 | لطفا نوع شبکه این پلن را در انتخاب کنید  (ws | tcp | grpc) :";
        }elseif($userInfo['step'] == "addNewRahgozarPlan" || $userInfo['step'] == "addNewMarzbanPlan"){
            $sql = ("UPDATE `server_plans` SET `volume`=?, `type`='ws', `step`=4 WHERE `active`=0");
            $msg = '🔻یه توضیح برای پلن مورد نظرت بنویس:';
        }
        $stmt = $connection->prepare($sql);
        $stmt->bind_param("d", $text);
        $stmt->execute();
        $stmt->close();

        sendMessage($msg);
    }
    if($step==55 and $text!=$buttonValues['cancel']){
        if($text != "tcp" && $text != "ws" && $text != "grpc"){
            sendMessage("لطفا فقط نوع (ws | tcp | grpc) را وارد کنید");
            exit();
        }
        $stmt = $connection->prepare("UPDATE `server_plans` SET `type`=?,`step`=4 WHERE `active`=0");
        $stmt->bind_param("s", $text);
        $stmt->execute();
        $stmt->close();


        $msg = '🔻یه توضیح برای پلن مورد نظرت بنویس:';
        sendMessage($msg,$cancelKey); 
    }
    
    if($step==4 and $text!=$buttonValues['cancel']){
        
        if($userInfo['step'] == "addNewMarzbanPlan"){
            $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `active` = 0 AND `step` = 4");
            $stmt->execute();
            $serverId = $stmt->get_result()->fetch_assoc()['server_id'];
            $stmt->close();
        
            $hosts = getMarzbanHosts($serverId)->inbounds;
            $networkType = array();
            foreach($hosts as $key => $inbound){
                $networkType[] = [['text'=>$inbound->tag, 'callback_data'=>"planNetworkType{$inbound->protocol}*_*{$inbound->tag}"]];
            }
            $networkType = json_encode(['inline_keyboard'=>$networkType]);

            $stmt = $connection->prepare("UPDATE `server_plans` SET `descr`=?, `step` = 5 WHERE `step` = 4");
            sendMessage("لطفا نوع شبکه های این پلن را انتخاب کنید",$networkType);
        }
        else{
            $stmt = $connection->prepare("UPDATE `server_plans` SET `descr`=?, `active`=1,`step`=10 WHERE `step`=4");
            $imgtxt = '☑️ | پنل با موفقیت ثبت و ایجاد شد ( لذت ببرید ) ';
            
            sendMessage($imgtxt,$removeKeyboard);
            sendMessage($mainValues['reached_main_menu'],getAdminKeys());
            setUser();
        }
        $stmt->bind_param("s", $text);
        $stmt->execute();
        $stmt->close();

    } 
    elseif($step == 5 and $text != $buttonValues['cancel'] && preg_match('/^planNetworkType(?<protocol>.+)\*_\*(?<tag>.*)/',$data,$match)){
        $saveBtn = "ذخیره ✅";
        if($markup[count($markup)-1][0]['text'] == $saveBtn) unset($markup[count($markup)-1]);

        foreach($markup as $key => $keyboard){
            if($keyboard[0]['callback_data'] == $data) $markup[$key][0]['text'] = $keyboard['0']['text'] == $match['tag'] . " ✅" ? $match['tag']:$match['tag'] . " ✅";
        }

        if(strstr(json_encode($markup,JSON_UNESCAPED_UNICODE), "✅") && !strstr(json_encode($markup,JSON_UNESCAPED_UNICODE), $saveBtn)){
            $markup[] = [['text'=>$saveBtn,'callback_data'=>"savePlanNetworkType"]];
        }
        $markup = json_encode(['inline_keyboard'=>array_values($markup)]);
        
        editKeys($markup);
    }
    elseif($step == 5 && $text != $buttonValues['cancel'] && $data == "savePlanNetworkType"){
        delMessage();
        $inbounds = array();
        $proxies = array();
        unset($markup[count($markup)-1]);

        foreach($markup as $key=>$value){
            $tag = trim(str_replace("✅", "", $value[0]['text'], $state));
            if($state > 0){
                preg_match('/^planNetworkType(?<protocol>.+)\*_\*(?<tag>.*)/',$value[0]['callback_data'],$info);
                $inbounds[$info['protocol']][] = $tag;
                $proxies[$info['protocol']] = array();
    
                if($info['protocol'] == "vless"){
                    $proxies["vless"] = ["flow" => ""];
                }
                elseif($info['protocol'] == "shadowsocks"){
                    $proxies["shadowsocks"] = ['method' => "chacha20-ietf-poly1305"];
                }
            }
        }
        
        $info = json_encode(['inbounds'=>$inbounds, 'proxies'=>$proxies]);
        $stmt = $connection->prepare("UPDATE `server_plans` SET `custom_sni`=?, `active`=1,`step`=10 WHERE `step`=5");
        $stmt->bind_param("s", $info);
        $stmt->execute();
        $stmt->close();
        
        $imgtxt = '☑️ | پنل با موفقیت ثبت و ایجاد شد ( لذت ببرید ) ';
        sendMessage($imgtxt,$removeKeyboard);
        sendMessage($mainValues['reached_main_menu'],getAdminKeys());
        setUser();
    }
}
if($data == 'backplan' and (kzmIsManager())){
    $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `active`=1");
    $stmt->execute();
    $res = $stmt->get_result();
    $stmt->close();

    $keyboard = [];
    while($cat = $res->fetch_assoc()){
        $id = $cat['id'];
        $title = $cat['title'];
        $keyboard[] = ['text' => "$title", 'callback_data' => "plansList$id"];
    }
    $keyboard = array_chunk($keyboard,2);
    $keyboard[] = [['text'=>"➖➖➖",'callback_data'=>"wizwizch"]];
    $keyboard[] = [['text'=>'➕ افزودن پلن اختصاصی و اشتراکی','callback_data'=>"addNewPlan"]];
    $keyboard[] = [
        ['text'=>'➕ افزودن پلن رهگذر','callback_data'=>"addNewRahgozarPlan"],
        ['text'=>"افزودن پلن مرزبان",'callback_data'=>"addNewMarzbanPlan"]
                    ];
    $keyboard[] = [['text'=>'➕ افزودن پلن حجمی','callback_data'=>"volumePlanSettings"],['text'=>'➕ افزودن پلن زمانی','callback_data'=>"dayPlanSettings"]];
    $keyboard[] = [['text' => "➕ افزودن پلن دلخواه", 'callback_data' => "editCustomPlan"]];
    $keyboard[] = [['text' => $buttonValues['back_button'], 'callback_data' => "managePanel"]];

    $msg = ' ☑️ مدیریت پلن ها:';
    
    if(isset($data) and $data=='backplan') {
        editText($message_id, $msg, json_encode(['inline_keyboard'=>$keyboard]));
    }else { sendAction('typing');
        sendmessage($msg, json_encode(['inline_keyboard'=>$keyboard]));
    }
    
    
    exit;
}
if(($data=="editCustomPlan" || preg_match('/^editCustom(gbPrice|dayPrice)/',$userInfo['step'],$match)) && (kzmIsManager()) && $text != $buttonValues['cancel']){
    if(!isset($data)){
        if(is_numeric($text)){
            setSettings($match[1], $text);
            sendMessage($mainValues['saved_successfuly'],$removeKeyboard); 
        }else{
            sendMessage("فقط عدد ارسال کن");
            exit();
        }
    }
    $gbPrice=number_format($botState['gbPrice']??0) . " تومان";
    $dayPrice=number_format($botState['dayPrice']??0) . " تومان";
    
    $keys = json_encode(['inline_keyboard'=>[
        [
            ['text'=>$gbPrice,'callback_data'=>"editCustomgbPrice"],
            ['text'=>"هزینه هر گیگ",'callback_data'=>"wizwizch"]
            ],
        [
            ['text'=>$dayPrice,'callback_data'=>"editCustomdayPrice"],
            ['text'=>"هزینه هر روز",'callback_data'=>"wizwizch"]
            ],
        [
            ['text'=>$buttonValues['back_button'],'callback_data'=>"backplan"]
            ]
            
        ]]);
    if(!isset($data)){
        sendMessage("تنظیمات پلن دلخواه",$keys);
        setUser();
    }else{
        editText($message_id,"تنظیمات پلن دلخواه",$keys);
    }
}
if(preg_match('/^editCustom(gbPrice|dayPrice)/',$data,$match) && (kzmIsManager())){
    delMessage();
    $title = $match[1] == "dayPrice"?"هر روز":"هر گیگ";
    sendMessage("لطفا هزینه " . $title . " را به تومان وارد کنید",$cancelKey);
    setUser($data);
}
if(preg_match('/plansList(\d+)/', $data,$match) && (kzmIsManager())){
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `server_id`=? ORDER BY`id` ASC");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $res = $stmt->get_result();
    $stmt->close();

    if($res->num_rows==0){
        alert("متاسفانه، هیچ پلنی براش انتخاب نکردی 😑");
        exit;
    }else {
        $keyboard = [];
        while($cat = $res->fetch_assoc()){
            $id = $cat['id'];
            $title = $cat['title'];
            $keyboard[] = ['text' => "#$id $title", 'callback_data' => "planDetails$id"];
        }
        $keyboard = array_chunk($keyboard,2);
        $keyboard[] = [['text' => $buttonValues['back_button'], 'callback_data' => "backplan"],];
        $msg = ' ▫️ یه پلن رو انتخاب کن بریم برای ادیت:';
        editText($message_id, $msg, json_encode(['inline_keyboard'=>$keyboard]), "HTML");
    }
    exit();
}
if(preg_match('/planDetails(\d+)/', $data,$match) && (kzmIsManager())){
    $keys = getPlanDetailsKeys($match[1]);
    if($keys == null){
        alert("موردی یافت نشد");
        exit;
    }else editText($message_id, "ویرایش تنظیمات پلن", $keys, "HTML");
}
if(preg_match('/^wizwizplanacclist(\d+)/',$data,$match) and (kzmIsManager())){
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `status`=1 AND `fileid`=?");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $res = $stmt->get_result();
    $stmt->close();

    if($res->num_rows == 0){
        alert('لیست خالی است');
        exit;
    }
    $txt = '';
    while($order = $res->fetch_assoc()){
		$suid = $order['userid'];
		$stmt = $connection->prepare("SELECT * FROM `users` WHERE `userid`=?");
        $stmt->bind_param("s", $suid);
        $stmt->execute();
        $ures = $stmt->get_result()->fetch_assoc();
        $stmt->close();


        $date = $order['date'];
        $remark = $order['remark'];
        $date = jdate('Y-m-d H:i', $date);
        $uname = $ures['name'];
        $sold = " 🚀 ".$uname. " ($date)";
        $accid = $order['id'];
        $orderLink = json_decode($order['link'],true);
        $txt = "$sold \n  ☑️ $remark ";
        foreach($orderLink as $link){
            $txt .= $botState['configLinkState'] != "off"?"<code>".$link."</code> \n":"";
        }
        $txt .= "\n ❗ $channelLock \n";
        sendMessage($txt, null, "HTML");
    }
}
if(preg_match('/^wizwizplandelete(\d+)/',$data,$match) and (kzmIsManager())){
    $stmt = $connection->prepare("DELETE FROM `server_plans` WHERE `id`=?");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $stmt->close();
    alert("پلن رو برات حذفش کردم ☹️☑️");
    
    editText($message_id,"لطفا یکی از کلید های زیر را انتخاب کنید",getMainKeys());
}
if(preg_match('/^wizwizplanname(\d+)/',$data) and (kzmIsManager()) && $text != $buttonValues['cancel']){
    setUser($data);
    delMessage();
    sendMessage("🔅 یه اسم برا پلن جدید انتخاب کن:",$cancelKey);exit;
}
if(preg_match('/^wizwizplanname(\d+)/',$userInfo['step'], $match) && $text != $buttonValues['cancel'] && (kzmIsManager())){
    $stmt = $connection->prepare("UPDATE `server_plans` SET `title`=? WHERE `id`=?");
    $stmt->bind_param("si", $text, $match[1]);
    $stmt->execute();
    $stmt->close();

    sendMessage("با موفقیت برات تغییر دادم ☺️☑️");
    setUser();
    
    $keys = getPlanDetailsKeys($match[1]);
    if($keys == null){
        alert("موردی یافت نشد");
        exit;
    }else sendMessage("ویرایش تنظیمات پلن", $keys);
}
if(preg_match('/^wizwizplanslimit(\d+)/',$data) and (kzmIsManager()) && $text != $buttonValues['cancel']){
    setUser($data);
    delMessage();
    sendMessage("🔅 ظرفیت جدید برای پلن انتخاب کن:",$cancelKey);exit;
}
if(preg_match('/^wizwizplanslimit(\d+)/',$userInfo['step'], $match) && $text != $buttonValues['cancel'] && (kzmIsManager())){
    $stmt = $connection->prepare("UPDATE `server_plans` SET `acount`=? WHERE `id`=?");
    $stmt->bind_param("ii", $text, $match[1]);
    $stmt->execute();
    $stmt->close();

    sendMessage("با موفقیت برات تغییر دادم ☺️☑️");
    setUser();
    
    $keys = getPlanDetailsKeys($match[1]);
    if($keys == null){
        alert("موردی یافت نشد");
        exit;
    }else sendMessage("ویرایش تنظیمات پلن", $keys, "HTML");
}
if(preg_match('/^wizwizplansinobundid(\d+)/',$data) and (kzmIsManager()) && $text != $buttonValues['cancel']){
    setUser($data);
    delMessage();
    sendMessage("🔅 سطر جدید برای پلن انتخاب کن:",$cancelKey);exit;
}
if(preg_match('/^wizwizplansinobundid(\d+)/',$userInfo['step'], $match) && (kzmIsManager()) && $text != $buttonValues['cancel']){
    $stmt = $connection->prepare("UPDATE `server_plans` SET `inbound_id`=? WHERE `id`=?");
    $stmt->bind_param("ii", $text, $match[1]);
    $stmt->execute();
    $stmt->close();

    sendMessage("با موفقیت برات تغییر دادم ☺️☑️");
    setUser();
    
    $keys = getPlanDetailsKeys($match[1]);
    if($keys == null){
        alert("موردی یافت نشد");
        exit;
    }else sendMessage("ویرایش تنظیمات پلن", $keys, "HTML");
}
if(preg_match('/^wizwizplaneditdes(\d+)/',$data) and (kzmIsManager()) && $text != $buttonValues['cancel']){
    setUser($data);
    delMessage();
    sendMessage("🎯 توضیحاتت رو برام وارد کن:",$cancelKey);exit;
}
if(preg_match('/^wizwizplaneditdes(\d+)/',$userInfo['step'], $match) && (kzmIsManager()) && $text != $buttonValues['cancel']){
    $stmt = $connection->prepare("UPDATE `server_plans` SET `descr`=? WHERE `id`=?");
    $stmt->bind_param("si", $text, $match[1]);
    $stmt->execute();
    $stmt->close();


    sendMessage("با موفقیت برات تغییر دادم ☺️☑️");
    setUser();
    
    $keys = getPlanDetailsKeys($match[1]);
    if($keys == null){
        alert("موردی یافت نشد");
        exit;
    }else sendMessage("ویرایش تنظیمات پلن", $keys, "HTML");
}
if(preg_match('/^editDestName(\d+)/',$data) and (kzmIsManager()) && $text != $buttonValues['cancel']){
    setUser($data);
    delMessage();
    sendMessage("🎯 dest رو برام وارد کن:\nبرای حذف کردن متن /empty رو وارد کن",$cancelKey);exit;
}
if(preg_match('/^editDestName(\d+)/',$userInfo['step'], $match) && (kzmIsManager()) &&  $text != $buttonValues['cancel']){
    if($text == "/empty"){
        $stmt = $connection->prepare("UPDATE `server_plans` SET `dest` = NULL WHERE `id`=?");
        $stmt->bind_param("i", $match[1]);
    }else{
        $stmt = $connection->prepare("UPDATE `server_plans` SET `dest`=? WHERE `id`=?");
        $stmt->bind_param("si", $text, $match[1]);
    }
    $stmt->execute();
    $stmt->close();


    sendMessage("با موفقیت برات تغییر دادم ☺️☑️");
    setUser();
    
    $keys = getPlanDetailsKeys($match[1]);
    if($keys == null){
        alert("موردی یافت نشد");
        exit;
    }else sendMessage("ویرایش تنظیمات پلن", $keys, "HTML");
}
if(preg_match('/^editSpiderX(\d+)/',$data) and (kzmIsManager()) && $text != $buttonValues['cancel']){
    setUser($data);
    delMessage();
    sendMessage("🎯 spiderX رو برام وارد کن\nبرای حذف کردن متن /empty رو وارد کن",$cancelKey);exit;
}
if(preg_match('/^editSpiderX(\d+)/',$userInfo['step'], $match) && (kzmIsManager()) && $text != $buttonValues['cancel']){
    if($text == "/empty"){
        $stmt = $connection->prepare("UPDATE `server_plans` SET `spiderX`=NULL WHERE `id`=?");
        $stmt->bind_param("s", $match[1]);
    }else{
        $stmt = $connection->prepare("UPDATE `server_plans` SET `spiderX`=? WHERE `id`=?");
        $stmt->bind_param("si", $text, $match[1]);
    }
    $stmt->execute();
    $stmt->close();


    sendMessage("با موفقیت برات تغییر دادم ☺️☑️");
    setUser();
    
    $keys = getPlanDetailsKeys($match[1]);
    if($keys == null){
        alert("موردی یافت نشد");
        exit;
    }else sendMessage("ویرایش تنظیمات پلن", $keys, "HTML");
}
if(preg_match('/^editServerNames(\d+)/',$data) and (kzmIsManager()) && $text != $buttonValues['cancel']){
    setUser($data);
    delMessage();
    sendMessage("🎯 serverNames رو به صورت زیر برام وارد کن:\n
`[
  \"yahoo.com\",
  \"www.yahoo.com\"
]`
    \n\nبرای حذف کردن متن /empty رو وارد کن",$cancelKey);exit;
}
if(preg_match('/^editServerNames(\d+)/',$userInfo['step'], $match) && (kzmIsManager()) && $text != $buttonValues['cancel']){
    if($text == "/empty"){
        $stmt = $connection->prepare("UPDATE `server_plans` SET `serverNames`=NULL WHERE `id`=?");
        $stmt->bind_param("s", $match[1]);
    }else{
        $stmt = $connection->prepare("UPDATE `server_plans` SET `serverNames`=? WHERE `id`=?");
        $stmt->bind_param("si", $text, $match[1]);
    }
    $stmt->execute();
    $stmt->close();


    sendMessage("با موفقیت برات تغییر دادم ☺️☑️");
    setUser();
    
    $keys = getPlanDetailsKeys($match[1]);
    if($keys == null){
        alert("موردی یافت نشد");
        exit;
    }else sendMessage("ویرایش تنظیمات پلن", $keys, "HTML");
}
if(preg_match('/^editFlow(\d+)/',$data, $match) and (kzmIsManager()) && $text != $buttonValues['cancel']){
    setUser($data);
    delMessage();
    $keys = json_encode(['inline_keyboard'=>[
        [['text'=>"None", 'callback_data'=>"editPFlow" . $match[1] . "_None"]],
        [['text'=>"xtls-rprx-vision", 'callback_data'=>"editPFlow" . $match[1] . "_xtls-rprx-vision"]],
        ]]);
    sendMessage("🎯 لطفا یکی از موارد زیر رو انتخاب کن",$keys);exit;
}
if(preg_match('/^editPFlow(\d+)_(.*)/',$data, $match) && (kzmIsManager()) && $text != $buttonValues['cancel']){
    $stmt = $connection->prepare("UPDATE `server_plans` SET `flow`=? WHERE `id`=?");
    $stmt->bind_param("si", $match[2], $match[1]);
    $stmt->execute();
    $stmt->close();

    alert("با موفقیت برات تغییر دادم ☺️☑️");
    setUser();
    
    $keys = getPlanDetailsKeys($match[1]);
    editText($message_id, "ویرایش تنظیمات پلن", $keys, "HTML");
}
if(preg_match('/^wizwizplanrial(\d+)/',$data) and (kzmIsManager()) && $text != $buttonValues['cancel']){
    setUser($data);
    delMessage();
    sendMessage("🎯 شیطون قیمت و گرون کردی 😂 ، خب قیمت جدید و بزن ببینم :",$cancelKey);exit;
}
if(preg_match('/^wizwizplanrial(\d+)/',$userInfo['step'], $match) && (kzmIsManager())&& $text != $buttonValues['cancel']){
    if(is_numeric($text)){
        $stmt = $connection->prepare("UPDATE `server_plans` SET `price`=? WHERE `id`=?");
        $stmt->bind_param("ii", $text, $match[1]);
        $stmt->execute();
        $stmt->close();

        sendMessage("با موفقیت برات تغییر دادم ☺️☑️");
        setUser();
        
        $keys = getPlanDetailsKeys($match[1]);
        if($keys == null){
            alert("موردی یافت نشد");
            exit;
        }else sendMessage("ویرایش تنظیمات پلن", $keys, "HTML");
    }else{
        sendMessage("بهت میگم قیمت وارد کن برداشتی یه چیز دیگه نوشتی 🫤 ( عدد وارد کن ) عجبا");
    }
}
if(($data == 'mySubscriptions' || $data == "agentConfigsList" or preg_match('/(changeAgentOrder|changeOrdersPage)(\d+)/',$data, $match) )&& ($botState['sellState']=="on" || kzmIsManager())){
    $results_per_page = 50;
    if($data == "agentConfigsList" || $match[1] == "changeAgentOrder") $stmt = $connection->prepare("SELECT COUNT(*) AS total FROM `orders_list` WHERE `userid`=? AND `status`=1");  
    else $stmt = $connection->prepare("SELECT COUNT(*) AS total FROM `orders_list` WHERE `userid`=? AND `status`=1 AND `agent_bought` = 0");  
    $stmt->bind_param("s", $from_id);
    $stmt->execute();
    $number_of_result= (int)$stmt->get_result()->fetch_assoc()['total'];
    $stmt->close();

    $number_of_page = ceil ($number_of_result / $results_per_page);
    $page = $match[2] ??1;
    $page_first_result = ($page-1) * $results_per_page;  
    
    if($data == "agentConfigsList" || $match[1] == "changeAgentOrder") $stmt = $connection->prepare("SELECT id,remark FROM `orders_list` WHERE `userid`=? AND `status`=1 ORDER BY `id` DESC LIMIT ?, ?");
    else $stmt = $connection->prepare("SELECT id,remark FROM `orders_list` WHERE `userid`=? AND `status`=1 AND `agent_bought` = 0 ORDER BY `id` DESC LIMIT ?, ?");
    $stmt->bind_param("sii", $from_id, $page_first_result, $results_per_page);
    $stmt->execute();
    $orders = $stmt->get_result();
    $stmt->close();


    if($orders->num_rows==0){
        alert($mainValues['you_dont_have_config']);
        exit;
    }
    $keyboard = [];
    while($cat = $orders->fetch_assoc()){
        $id = $cat['id'];
        $remark = $cat['remark'];
        $keyboard[] = ['text' => "$remark", 'callback_data' => "orderDetails$id"];
    }
    $keyboard = array_chunk($keyboard,1);
    
    $prev = $page - 1;
    $next = $page + 1;
    $lastpage = ceil($number_of_page/$results_per_page);
    $lpm1 = $lastpage - 1;
    
    $buttons = [];
    if ($prev > 0) $buttons[] = ['text' => "◀", 'callback_data' => (($data=="agentConfigsList" || $match[1] == "changeAgentOrder") ? "changeAgentOrder$prev":"changeOrdersPage$prev")];

    if ($next > 0 and $page != $number_of_page) $buttons[] = ['text' => "➡", 'callback_data' => (($data=="agentConfigsList" || $match[1] == "changeAgentOrder")?"changeAgentOrder$next":"changeOrdersPage$next")];   
    $keyboard[] = $buttons;
    if($data == "agentConfigsList" || $match[1] == "changeAgentOrder") $keyboard[] = [['text'=>$buttonValues['search_agent_config'],'callback_data'=>"searchAgentConfig"]];
    else $keyboard[] = [['text'=>$buttonValues['search_agent_config'],'callback_data'=>"searchMyConfig"]];
    $keyboard[] = [['text'=>$buttonValues['back_to_main'],'callback_data'=>"mainMenu"]];
    
    if(isset($data)) {
        editText($message_id, $mainValues['select_one_to_show_detail'], json_encode(['inline_keyboard'=>$keyboard]));
    }else { sendAction('typing');
        sendMessage($mainValues['select_one_to_show_detail'], json_encode(['inline_keyboard'=>$keyboard]));
    }
    exit;
}
if($data=="searchAgentConfig" || $data == "searchMyConfig"){
    delMessage();
    sendMessage($mainValues['send_config_remark'],$cancelKey);
    setUser($data);
}
if(($userInfo['step'] == "searchAgentConfig" || $userInfo['step'] == "searchMyConfig") && $text != $buttonValues['cancel']){
    sendMessage($mainValues['please_wait_message'], $removeKeyboard);
    if($userInfo['step'] == "searchMyConfig") $condition = "AND `agent_bought` = 0";
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `userid` = ? AND `remark` LIKE CONCAT('%', ?, '%') $condition");
    $stmt->bind_param("ss", $from_id, $text);
    $stmt->execute();
    $orderId = $stmt->get_result()->fetch_assoc()['id'];
    $stmt->close();
    
    $keys = getOrderDetailKeys($from_id, $orderId);
    if($keys == null) sendMessage($mainValues['no_order_found']); 
    else {
        sendMessage($keys['msg'], $keys['keyboard'], "HTML");
        setUser();
    }
}
if(preg_match('/^orderDetails(\d+)(_|)(?<offset>\d+|)/', $data, $match) && ($botState['sellState']=="on" || (kzmIsManager()))){
    $keys = getOrderDetailKeys($from_id, $match[1], !empty($match['offset'])?$match['offset']:0);
    if($keys == null){
        alert($mainValues['no_order_found']);exit;
    }else editText($message_id, $keys['msg'], $keys['keyboard'], "HTML");
}
if($data=="cantEditGrpc"){
    alert("نوعیت این کانفیگ رو تغییر داده نمیتونید!");
    exit();
}
if(preg_match('/^changeCustomPort(\d+)/',$data,$match) && (kzmIsManager())){
    delMessage();
    sendMessage("لطفا پورت مورد نظر خود را وارد کنید\nبرای حذف پورت دلخواه عدد 0 را وارد کنید", $cancelKey);
    setUser($data);
}
if(preg_match('/^changeCustomPort(\d+)/',$userInfo['step'],$match) && (kzmIsManager()) && $text != $buttonValues['cancel']){
    if(is_numeric($text)){
        $stmt = $connection->prepare("UPDATE `server_plans` SET `custom_port`= ? WHERE `id` = ?");
        $stmt->bind_param("ii", $text, $match[1]);
        $stmt->execute();
        $stmt->close();  
        sendMessage($mainValues['saved_successfuly'],$removeKeyboard);
         
        sendMessage("ویرایش تنظیمات پلن", getPlanDetailsKeys($match[1]));
        setUser();
    }else sendMessage($mainValues['send_only_number']);
}
if(preg_match('/^changeCustomSni(\d+)/',$data,$match) && (kzmIsManager())){
    delMessage();
    sendMessage("لطفا sni مورد نظر خود را وارد کنید\nبرای حذف متن /empty را وارد کنید", $cancelKey);
    setUser($data);
}
if(preg_match('/^changeCustomSni(\d+)/',$userInfo['step'],$match) && (kzmIsManager()) && $text != $buttonValues['cancel']){
    if($text == "/empty"){
        $stmt = $connection->prepare("UPDATE `server_plans` SET `custom_sni`= NULL WHERE `id` = ?");
        $stmt->bind_param("i", $match[1]);
    }
    else {
        $stmt = $connection->prepare("UPDATE `server_plans` SET `custom_sni`= ? WHERE `id` = ?");
        $stmt->bind_param("si", $text, $match[1]);
    }
    $stmt->execute();
    $stmt->close();  
    sendMessage($mainValues['saved_successfuly'],$removeKeyboard);
     
    sendMessage("ویرایش تنظیمات پلن", getPlanDetailsKeys($match[1]));
    setUser();
}
if(preg_match('/^changeCustomPath(\d+)/',$data,$match) && (kzmIsManager())){
    $stmt = $connection->prepare("UPDATE `server_plans` SET `custom_path` = IF(`custom_path` = 1, 0, 1) WHERE `id` = ?");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $stmt->close();
    
    editKeys(getPlanDetailsKeys($match[1]));
}
if(preg_match('/changeNetworkType(\d+)_(\d+)/', $data, $match)){
    $fid = $match[1];
    $oid = $match[2];
    
	$stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=? AND `active`=1"); 
    $stmt->bind_param("i", $fid);
    $stmt->execute();
    $respd = $stmt->get_result();
    $stmt->close();


	if($respd){
		$respd = $respd->fetch_assoc(); 
		$stmt = $connection->prepare("SELECT * FROM `server_categories` WHERE `id`=?");
        $stmt->bind_param("i", $respd['catid']);
        $stmt->execute();
        $cadquery = $stmt->get_result();
        $stmt->close();


		if($cadquery) {
			$catname = $cadquery->fetch_assoc()['title'];
			$name = $catname." ".$respd['title'];
		}else $name = "$oid";
		
	}else $name = "$oid";

    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id`=?");
    $stmt->bind_param("i", $oid);
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc();
    $stmt->close();


    $date = jdate("Y-m-d H:i",$order['date']);
    $expire_date = jdate("Y-m-d H:i",$order['expire_date']);
    $remark = $order['remark'];
    $uuid = $order['uuid']??"0";
    $acc_link = $order['link'];
    $protocol = $order['protocol'];
    $server_id = $order['server_id'];
    $price = $order['amount'];
    
    $response = getJson($server_id)->obj;
    foreach($response as $row){
        $clients = json_decode($row->settings)->clients;
        if($clients[0]->id == $uuid || $clients[0]->password == $uuid) {
            $total = $row->total;
            $up = $row->up;
            $down = $row->down;
            $port = $row->port;
            $netType = json_decode($row->streamSettings)->network; 
            $security = json_decode($row->streamSettings)->security;
            $netType = ($netType == 'tcp') ? 'ws' : 'tcp';
        break;
        }
    }

    if($protocol == 'trojan') $netType = 'tcp';

    $update_response = editInbound($server_id, $uuid, $uuid, $protocol, $netType);
    $vraylink = getConnectionLink($server_id, $uuid, $protocol, $remark, $port, $netType);

    $vray_link = json_encode($vraylink);
    $stmt = $connection->prepare("UPDATE `orders_list` SET `protocol`=?,`link`=? WHERE `id`=?");
    $stmt->bind_param("ssi", $protocol, $vray_link, $oid);
    $stmt->execute();
    $stmt->close();
    
    $keys = getOrderDetailKeys($from_id, $oid);
    editText($message_id, $keys['msg'], $keys['keyboard'], "HTML");
}
if($data=="changeProtocolIsDisable"){
    alert("تغییر پروتکل غیر فعال است");
}
if(preg_match('/updateConfigConnectionLink(\d+)/', $data,$match)){
    alert($mainValues['please_wait_message']);
    $oid = $match[1];

    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id`=?");
    $stmt->bind_param("i", $oid);
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc();
    $stmt->close();


    $remark = $order['remark'];
    $uuid = $order['uuid']??"0";
    $inboundId = $order['inbound_id'];
    $server_id = $order['server_id'];
    $file_id = $order['fileid'];
    
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?");
    $stmt->bind_param("i", $file_id);
    $stmt->execute();
    $file_detail = $stmt->get_result()->fetch_assoc();

    $rahgozar = $order['rahgozar'];
    $customPath = $file_detail['custom_path'];
    $customPort = $file_detail['custom_port'];
    $customSni = $file_detail['custom_sni'];
    
    $stmt = $connection->prepare("SELECT * FROM `server_config` WHERE `id`=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_config = $stmt->get_result()->fetch_assoc();
    $serverType = $server_config['type'];
    $netType = $file_detail['type'];
    $protocol = $file_detail['protocol'];
    $security = $server_config['security'];
    
    if($serverType == "marzban"){
        $info = getMarzbanUser($server_id, $remark);
        $vraylink = $info->links;
    }else{
        $response = getJson($server_id)->obj;
        if($inboundId == 0){
            foreach($response as $row){
                $clients = json_decode($row->settings)->clients;
                if($clients[0]->id == $uuid || $clients[0]->password == $uuid) {
                    $inboundRemark = $row->remark;
                    $iId = $row->id;
                    $port = $row->port;
                    $protocol = $row->protocol;
                    $netType = json_decode($row->streamSettings)->network;
                    break;
                }
            }
        }else{
            foreach($response as $row){
                if($row->id == $inboundId) {
                    $iId = $row->id;
                    $inboundRemark = $row->remark;
                    $port = $row->port;
                    $protocol = $row->protocol;
                    $netType = json_decode($row->streamSettings)->network;
                    break;
                }
            }
        }
    
        if($botState['updateConnectionState'] == "robot"){
            updateConfig($server_id, $iId, $protocol, $netType, $security, $rahgozar);
        }
        $vraylink = getConnectionLink($server_id, $uuid, $protocol, $remark, $port, $netType, $inboundId, $rahgozar, $customPath, $customPort, $customSni);
        
    }
    $vray_link = json_encode($vraylink);
    $stmt = $connection->prepare("UPDATE `orders_list` SET `link`=? WHERE `id`=?");
    $stmt->bind_param("si", $vray_link, $oid);
    $stmt->execute();
    $stmt->close();
    $keys = getOrderDetailKeys($from_id, $oid);
    editText($message_id, $keys['msg'], $keys['keyboard'],"HTML");
}


if(preg_match('/changAccountConnectionLink(\d+)/', $data,$match)){
    alert($mainValues['please_wait_message']);
    $oid = (int)$match[1];

    // گرفتن اطلاعات سفارش
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id`=?");
    $stmt->bind_param("i", $oid);
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if(!$order){
        sendMessage("❌ سفارش پیدا نشد");
        return;
    }

    $remark    = $order['remark'];
    $uuid      = $order['uuid'] ?? "0";
    $inboundId = $order['inbound_id'];
    $server_id = $order['server_id'];
    $rahgozar  = $order['rahgozar'];
    $file_id   = $order['fileid'];

    // 👇 این همون chat_id تلگرام کاربره
    $targetChatId = (int)$order['userid'];

    // گرفتن اطلاعات سرور
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if(!$server_info){
        sendMessage("❌ سرور پیدا نشد");
        return;
    }

    $serverType = $server_info['type'];
    $panel_url  = rtrim($server_info['panel_url'], '/');

    $subLinkToSend = null;

    // ============================
    // اگر مرزبان بود
    // ============================
    if($serverType == "marzban"){

        $res = renewMarzbanUUID($server_id, $remark);

        if(isset($res->detail)){
            sendMessage("❌ خطا از مرزبان:\n" . $res->detail);
            return;
        }

        $vraylink = $res->links;

        // توکن جدید
        $newToken = str_replace("/sub/", "", $res->subscription_url);

        // uuid دست نزن
        $newUuid  = $uuid;

        // لینک سابسکریپشن جدید
        $subLinkToSend = $panel_url . "/sub/" . $newToken;

    }else{

        // ============================
        // اگر XUI یا غیر مرزبان بود
        // ============================

        $response = getJson($server_id)->obj;

        if($inboundId == 0){
            foreach($response as $row){
                $clients = json_decode($row->settings)->clients;
                if($clients[0]->id == $uuid || $clients[0]->password == $uuid){
                    $port = $row->port;
                    $protocol = $row->protocol;
                    $netType = json_decode($row->streamSettings)->network;
                    break;
                }
            }
            $update_response = renewInboundUuid($server_id, $uuid);
        }else{
            foreach($response as $row){
                if($row->id == $inboundId){
                    $port = $row->port;
                    $protocol = $row->protocol;
                    $netType = json_decode($row->streamSettings)->network;
                    break;
                }
            }
            $update_response = renewClientUuid($server_id, $inboundId, $uuid);
        }

        $newUuid  = $update_response->newUuid;
        $vraylink = getConnectionLink(
            $server_id,
            $newUuid,
            $protocol,
            $remark,
            $port,
            $netType,
            $inboundId,
            $rahgozar,
            "",
            "",
            ""
        );

        $newToken = RandomString(30);

        // لینک ساب برای غیر مرزبان
        $subLinkToSend = $botUrl . "settings/subLink.php?token=" . $newToken;
    }

    // ============================
    // آپدیت دیتابیس
    // ============================
    $vray_link = json_encode($vraylink, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $stmt = $connection->prepare("UPDATE `orders_list` SET `link`=?, `uuid`=?, `token`=? WHERE `id`=?");
    $stmt->bind_param("sssi", $vray_link, $newUuid, $newToken, $oid);
    $stmt->execute();
    $stmt->close();

    // آپدیت پیام
    $keys = getOrderDetailKeys($from_id, $oid);
    editText($message_id, $keys['msg'], $keys['keyboard'], "HTML");

    // ============================
    // ارسال لینک سابسکریپشن جدید به کاربر
    // ============================
    if(!empty($subLinkToSend) && $targetChatId > 0){
        sendMessage(
            "✅ ❤️لینک سابسکریپشن جدید خدمت شما:\n<code>{$subLinkToSend}</code>",
            null,
            "HTML",
            $targetChatId
        );
    }
}


if(preg_match('/^changeUserConfigState(\d+)$/D', $data,$match) && kzmIsManager()){
    alert($mainValues['please_wait_message']);
    $oid = $match[1];

    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id`=?");
    $stmt->bind_param("i", $oid);
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    $userId = $order['userid'];
    $uuid = $order['uuid']??"0";
    $inboundId = $order['inbound_id'];
    $server_id = $order['server_id'];
    $remark = $order['remark'];
    
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $serverType = $server_info['type'];

    
    if($inboundId == 0){
        if($serverType == "marzban") $update_response = changeMarzbanState($server_id, $remark);
        else $update_response = changeInboundState($server_id, $uuid);
    }else{
        $update_response = changeClientState($server_id, $inboundId, $uuid);
    }
    
    if($update_response->success){
        alert($mainValues['please_wait_message']);
    
        $keys = getUserOrderDetailKeys($oid);
        editText($message_id, $keys['msg'], $keys['keyboard'], "HTML");
    }else sendMessage("عملیه مورد نظر با مشکل روبرو شد\n" . $update_response->msg);
}

if(preg_match('/changeAccProtocol(\d+)_(\d+)_(.*)/', $data,$match)){
    $fid = $match[1];
    $oid = $match[2];
    $protocol = $match[3];

	$stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=? AND `active`=1"); 
    $stmt->bind_param("i", $fid);
    $stmt->execute();
    $respd = $stmt->get_result();
    $stmt->close();


	if($respd){
		$respd = $respd->fetch_assoc(); 
		$stmt= $connection->prepare("SELECT * FROM `server_categories` WHERE `id`=?");
        $stmt->bind_param("i", $respd['catid']);
        $stmt->execute();
        $cadquery = $stmt->get_result();
        $stmt->close();


		if($cadquery) {
			$catname = $cadquery->fetch_assoc()['title'];
			$name = $catname." ".$respd['title'];
		}else $name = "$id";
		
	}else $name = "$id";

    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id`=?");
    $stmt->bind_param("i", $oid);
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc();
    $stmt->close();


    $date = jdate("Y-m-d H:i",$order['date']);
    $expire_date = jdate("Y-m-d H:i",$order['expire_date']);
    $remark = $order['remark'];
    $uuid = $order['uuid']??"0";
    $acc_link = $order['link'];
    $server_id = $order['server_id'];
    $price = $order['amount'];
    $rahgozar = $order['rahgozar'];
    $file_id = $order['fileid'];
    
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?");
    $stmt->bind_param("i", $file_id);
    $stmt->execute();
    $file_detail = $stmt->get_result()->fetch_assoc();
    $customPath = $file_detail['custom_path'];
    $customPort = $file_detail['custom_port'];
    $customSni = $file_detail['custom_sni'];
    
    $response = getJson($server_id)->obj;
    foreach($response as $row){
        $clients = json_decode($row->settings)->clients;
        if($clients[0]->id == $uuid || $clients[0]->password == $uuid) {
            $total = $row->total;
            $up = $row->up;
            $down = $row->down;
            $port = $row->port;
            $netType = json_decode($row->streamSettings)->network;
            $security = json_decode($row->streamSettings)->security;
            break;
        }
    }
    if($protocol == 'trojan') $netType = 'tcp';
    $uniqid = generateRandomString(42,$protocol); 
    $leftgb = round( ($total - $up - $down) / 1073741824, 2) . " GB"; 
    $update_response = editInbound($server_id, $uniqid, $uuid, $protocol, $netType, $security, $rahgozar);
    $vraylink = getConnectionLink($server_id, $uniqid, $protocol, $remark, $port, $netType, 0, $rahgozar, $customPath, $customPort, $customSni);
    
    $vray_link = json_encode($vraylink);
    $stmt = $connection->prepare("UPDATE `orders_list` SET `protocol`=?,`link`=?, `uuid` = ? WHERE `id`=?");
    $stmt->bind_param("sssi", $protocol, $vray_link, $uniqid, $oid);
    $stmt->execute();
    $stmt->close();
    $keys = getOrderDetailKeys($from_id, $oid);
    editText($message_id, $keys['msg'], $keys['keyboard'],"HTML");
}
if(preg_match('/payRenewWithCartToCart(.*)/',$data,$match)) {
    $candidate=kzmPaymentRow($match[1]);
    if(!$candidate || $candidate['type']!=='RENEW_ACCOUNT' || (string)$candidate['user_id']!==(string)$from_id || $candidate['state']!=='pending') kzmStop('سفارش قابل پرداخت نیست.');
    if(!empty($candidate['payid'])) kzmStop('برای این سفارش قبلاً درگاه پرداخت ایجاد شده است.');

    $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
    $stmt->bind_param("s", $match[1]);
    $stmt->execute();
    $payInfo = $stmt->get_result();
    $stmt->close();

    if($payInfo->num_rows == 0){
        $text = "/start";
        $data = "";
        delMessage();
        goto GOTOSTART;
    }
    $payInfo = $payInfo->fetch_assoc();

    $oid = $payInfo['plan_id'];
    
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
    $stmt->bind_param("i", $oid);
    $stmt->execute();
    $order = $stmt->get_result();
    $stmt->close();
    if($order->num_rows == 0){
        delMessage();
        sendMessage($mainValues['config_not_found'], getMainKeys());
        exit();
    }
    
    setUser($data);
    delMessage();

    sendMessage(str_replace(['ACCOUNT-NUMBER', 'HOLDER-NAME'],[$paymentKeys['bankAccount'], $paymentKeys['holderName']], $mainValues['renew_ccount_cart_to_cart']),$cancelKey,"html");
    exit;
}
if(preg_match('/payRenewWithCartToCart(.*)/',$userInfo['step'],$match) and $text != $buttonValues['cancel']){
    if(isset($update->message->photo)){
        $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
        $stmt->bind_param("s", $match[1]);
        $stmt->execute();
        $payInfo = $stmt->get_result()->fetch_assoc();
        $hash_id = $payInfo['hash_id']??'';
        $stmt->close();
        
        if(!$payInfo || $payInfo['type']!=='RENEW_ACCOUNT' || (string)$payInfo['user_id']!==(string)$from_id || $payInfo['state']!=='pending') kzmStop('فاکتور معتبر نیست.');
        $oid = $payInfo['plan_id'];
        
        $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
        $stmt->bind_param("i", $oid);
        $stmt->execute();
        $order = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if(!$order || (string)$order['userid']!==(string)$from_id) kzmStop('سرویس متعلق به شما نیست.');
        $fid = $order['fileid'];
        $remark = $order['remark'];
        $uid = $order['userid'];
        $userName = $userInfo['username'];
        $uname = $userInfo['name'];
        
        $respd = kzmRenewSnapshotOrStop($payInfo,$order);
    $fid = (int)$respd['id'];
        $price = $payInfo['price'];
        $volume = $respd['volume'];
        $days = $respd['days'];
        


        // notify admin
        
        $msg = str_replace(['TYPE', "USER-ID", "USERNAME", "NAME", "PRICE", "REMARK", "VOLUME", "DAYS"],['کارت به کارت', $from_id, $username, $first_name, $price, $remark, $volume, $days], $mainValues['renew_account_request_message']);
    
        $msg .= "\n📦 پلن انتخابی: ".kzmREscape($respd['title']);
        $keyboard = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $buttonValues['approve'], 'callback_data' => "approveRenewAcc$hash_id"],
                    ['text' => $buttonValues['decline'], 'callback_data' => "decRenewAcc$hash_id"]
                ]
            ]
        ]);
        $chatidd = receiptSupportId();
        $res = kzmReceiptSend($match[1],$fileid,$msg,$keyboard,$chatidd);
        sendMessage($mainValues['renew_order_sent'],$removeKeyboard);
        setUser();
        sendMessage($mainValues['reached_main_menu'],getMainKeys());
    }else{
        sendMessage($mainValues['please_send_only_image']);
    }
}
if(preg_match('/^approveRenewAcc(.+)$/D',$data,$match) && receiptOperator()){
    kzmApproveRenew($match);
}
if(preg_match('/decRenewAcc(.*)/',$data,$match) && receiptOperator()){
    kzmReceiptReject($match[1]);
    $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
    $stmt->bind_param("s", $match[1]);
    $stmt->execute();
    $payInfo = $stmt->get_result()->fetch_assoc();
    $hash_id = $payInfo['hash_id'];
    $stmt->close();
    
    $uid = $payInfo['user_id'];
    $oid = $payInfo['plan_id'];
    
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
    $stmt->bind_param("i", $oid);
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $fid = $order['fileid'];
    $remark = $order['remark'];
    $server_id = $order['server_id'];
    $inbound_id = $order['inbound_id'];
    $expire_date = $order['expire_date'];
    $expire_date = ($expire_date > $time) ? $expire_date : $time;
    
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id` = ? AND `active` = 1");
    $stmt->bind_param("i", $fid);
    $stmt->execute();
    $respd = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $name = $respd['title'];
    $days = $respd['days'];
    $volume = $respd['volume'];
    $price = $respd['price'];


    unset($markup[count($markup)-1]);
    $markup[] = [['text' => '❌', 'callback_data' => "dontsendanymore"]];
    $keys = json_encode(['inline_keyboard'=>array_values($markup)],488);

    editKeys($keys);
    sendMessage("😖|تمدید سرویس $remark لغو شد",null,null,$uid);
    exit;
}
if(preg_match('/^payRenewWithWallet(.+)$/D', $data,$match)){
    $payInfo=kzmPaymentClaim($match[1], 'wallet', '/^RENEW_ACCOUNT$/D');
    $hash_id=$payInfo['hash_id'];


    $oid = $payInfo['plan_id'];
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
    $stmt->bind_param("i", $oid);
    $stmt->execute();
    $order = $stmt->get_result();
    $stmt->close();

    if($order->num_rows == 0){
        delMessage();
        sendMessage($mainValues['config_not_found'], getMainKeys());
        exit();
    }
    $order = $order->fetch_assoc();
    if ((string)($order["userid"]??"") !== $GLOBALS["kzmActivePayment"]["uid"]) kzmStop("سفارش متعلق به این کاربر نیست.");
    
    $fid = $order['fileid'];
    $remark = $order['remark'];
    $uuid = $order['uuid']??"0";
    $server_id = $order['server_id'];
    $inbound_id = $order['inbound_id'];
    $expire_date = $order['expire_date'];
    $expire_date = ($expire_date > $time) ? $expire_date : $time;
    
    $respd = kzmRenewSnapshotOrStop($payInfo,$order);
    $fid = (int)$respd['id'];
    $name = $respd['title'];
    $days = $respd['days'];
    $volume = $respd['volume'];
    $price = $payInfo['price'];

    


    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!is_array($server_info)) kzmStop("اطلاعات سفارش یا سرور یافت نشد.");
    $serverType = $server_info['type'];

    if($serverType == "marzban"){
        $response = kzmPanelCall($server_id,$remark,fn()=>editMarzbanConfig($server_id, ['remark'=>$remark, 'days'=>$days, 'volume' => $volume]));
    }else{
        if($inbound_id > 0)
            $response = kzmPanelCall($server_id,$remark,fn()=>editClientTraffic($server_id, $inbound_id, $uuid, $volume, $days, "renew"));
        else
            $response = kzmPanelCall($server_id,$remark,fn()=>editInboundTraffic($server_id, $uuid, $volume, $days, "renew"));
    }

	if(is_null($response)){
		alert('🔻مشکل فنی در اتصال به سرور. لطفا به مدیریت اطلاع بدید',true);
		exit;
	}
	$stmt = $connection->prepare("UPDATE `orders_list` SET `expire_date` = ?, `fileid` = ?, `notif` = 0 WHERE `id` = ?");
	$newExpire = $time + $days * 86400;
	$stmt->bind_param("iii", $newExpire, $fid, $oid);
	$stmt->execute();
	$stmt->close();
	$stmt = $connection->prepare("INSERT INTO `increase_order` VALUES (NULL, ?, ?, ?, ?, ?, ?);");
	$stmt->bind_param("iiisii", $from_id, $server_id, $inbound_id, $remark, $price, $time);
	$stmt->execute();
	$stmt->close();
	
	
    editText($message_id, "✅سرویس $remark با موفقیت تمدید شد",getMainKeys());
    $keys = json_encode(['inline_keyboard'=>[
        [
            ['text'=>"به به تمدید 😍",'callback_data'=>"wizwizch"]
            ],
        ]]);
    $msg = str_replace(['TYPE', "USER-ID", "USERNAME", "NAME", "PRICE", "REMARK", "VOLUME", "DAYS"],['کیف پول', $from_id, $username, $first_name, $price, $remark, $volume, $days], $mainValues['renew_account_request_message']);

    ownerSaleReport($from_id,$price,"تمدید", "کیف پول",$remark,$volume,$days,$name);
    exit;
}
if(preg_match('/switchLocation(.+)_(.+)_(.+)_(.+)/', $data,$match)){
    $order_id = $match[1];
    $server_id = $match[2];
    $leftgp = $match[3];
    $expire = $match[4]; 
    if($expire < time() or $leftgp <= 0) {
        alert("سرویس شما غیرفعال است.لطفا ابتدا آن را تمدید کنید",true);exit;
    }
    $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `active` = 1 and `state` = 1 and ucount > 0 AND `id` != ?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $respd = $stmt->get_result();
    $stmt->close();
    if($respd->num_rows == 0){
        alert('در حال حاضر هیچ سرور فعالی برای تغییر لوکیشن وجود ندارد',true);
        exit;
    }
    $keyboard = [];
    while($cat = $respd->fetch_assoc()){
        $sid = $cat['id'];
        $name = $cat['title'];
        $keyboard[] = ['text' => "$name", 'callback_data' => "switchServer{$sid}_{$order_id}"];
    }
    $keyboard = array_chunk($keyboard,2);
    $keyboard[] = [['text' => $buttonValues['back_button'], 'callback_data' => "mainMenu"]];
    editText($message_id, ' 📍 لطفا برای تغییر لوکیشن سرویس فعلی, یکی از سرورها را انتخاب کنید👇',json_encode([
            'inline_keyboard' => $keyboard
        ]));
}
if($data=="giftVolumeAndDay" && (kzmIsManager())){
    $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `active` = 1 and `state` = 1");
    $stmt->execute();
    $respd = $stmt->get_result();
    $stmt->close();
    if($respd->num_rows == 0){
        alert('در حال حاضر هیچ سرور فعالی برای هدیه دادن وجود ندارد',true);
        exit;
    }
    $keyboard = [];
    while($cat = $respd->fetch_assoc()){
        $sid = $cat['id'];
        $name = $cat['title'];
        $keyboard[] = ['text' => "$name", 'callback_data' => "giftToServer{$sid}"];
    }
    $keyboard = array_chunk($keyboard,2);
    $keyboard[] = [['text' => $buttonValues['back_button'], 'callback_data' => "managePanel"]];
    editText($message_id, ' 📍 لطفا برای هدیه دادن, یکی از سرورها را انتخاب کنید👇',json_encode([
            'inline_keyboard' => $keyboard
        ]));
}
if(preg_match('/^giftToServer(\d+)/',$data,$match) && (kzmIsManager())){
    delMessage();
    sendMessage("لطفا مدت زمان هدیه را به روز وارد کنید\nبرای اضافه نشدن زمان 0 را وارد کنید", $cancelKey);
    setUser('giftServerDay' . $match[1]);
}
if(preg_match('/^giftServerDay(\d+)/',$userInfo['step'], $match) && (kzmIsManager()) && $text != $buttonValues['cancel']){
    if(is_numeric($text)){
        if($text >= 0){
            sendMessage("لطفا حجم هدیه را به مگابایت وارد کنید\nبرای اضافه نشدن حجم 0 را وارد کنید");
            setUser('giftServerVolume' . $match[1] . "_" . $text);
        }else sendMessage("عددی بزرگتر و یا مساوی به 0 واردکنید");
    }else sendMessage($mainValues['send_only_number']);
}
if(preg_match('/^giftServerVolume(\d+)_(\d+)/',$userInfo['step'],$match) && (kzmIsManager()) && $text != $buttonValues['cancel']){
    if(is_numeric($text)){
        if($text >= 0){
            $stmt = $connection->prepare("INSERT INTO `gift_list` (`server_id`, `volume`, `day`) VALUES (?, ?, ?)");
            $stmt->bind_param("iii", $match[1], $text, $match[2]);
            $stmt->execute();
            $stmt->close();
            
            sendMessage($mainValues['saved_successfuly'],$removeKeyboard);
            sendMessage($mainValues['reached_main_menu'],getMainKeys());

            setUser();
        }else sendMessage("عددی بزرگتر و یا مساوی به 0 واردکنید");
    }else sendMessage($mainValues['send_only_number']);
}
if(preg_match('/switchLocation(.+)_(.+)_(.+)_(.+)/', $data,$match)){
    $order_id = $match[1];
    $server_id = $match[2];
    $leftgp = $match[3];
    $expire = $match[4]; 
    if($expire < time() or $leftgp <= 0) {
        alert("سرویس شما غیرفعال است.لطفا ابتدا آن را تمدید کنید",true);exit;
    }
    $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `active` = 1 and `state` = 1 and ucount > 0 AND `id` != ?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $respd = $stmt->get_result();
    $stmt->close();
    if($respd->num_rows == 0){
        alert('در حال حاضر هیچ سرور فعالی برای تغییر لوکیشن وجود ندارد',true);
        exit;
    }
    $keyboard = [];
    while($cat = $respd->fetch_assoc()){
        $sid = $cat['id'];
        $name = $cat['title'];
        $keyboard[] = ['text' => "$name", 'callback_data' => "switchServer{$sid}_{$order_id}"];
    }
    $keyboard = array_chunk($keyboard,2);
    $keyboard[] = [['text' => $buttonValues['back_button'], 'callback_data' => "mainMenu"]];
    editText($message_id, ' 📍 لطفا برای تغییر لوکیشن سرویس فعلی, یکی از سرورها را انتخاب کنید👇',json_encode([
            'inline_keyboard' => $keyboard
        ]));
}
if(preg_match('/switchServer(.+)_(.+)/',$data,$match)){
    $sid = $match[1];
    $oid = $match[2];
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
    $stmt->bind_param("i", $oid);
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $inbound_id = $order['inbound_id'];
    $server_id = $order['server_id'];
    $remark = $order['remark'];
    $uuid = $order['uuid']??"0";
    $fid = $order['fileid'];
    $protocol = $order['protocol'];
	$link = json_decode($order['link'])[0];
	
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?");
    $stmt->bind_param("i", $fid); 
    $stmt->execute();
    $file_detail = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    $flow = $file_detail['flow'] == "None"?"":$file_detail['flow'];
	
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $reality = $server_info['reality'];
    $serverType = $server_info['type'];
    $panelUrl = $server_info['panel_url'];

    $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
    $stmt->bind_param("i", $sid);
    $stmt->execute();
    $srv_remark = $stmt->get_result()->fetch_assoc()['remark'];


    if($botState['remark'] == "digits"){
        $rnd = rand(10000,99999);
        $newRemark = "{$srv_remark}-{$rnd}";
    }else{
        $rnd = rand(1111,99999);
        $newRemark = "{$srv_remark}-{$from_id}-{$rnd}";
    }
	
    if(preg_match('/vmess/',$link)){
        $link_info = json_decode(base64_decode(str_replace('vmess://','',$link)));
        $uniqid = $link_info->id;
        $port = $link_info->port;
        $netType = $link_info->net;
    }else{
        $link_info = parse_url($link);
        $panel_ip = $link_info['host'];
        $uniqid = $link_info['user'];
        $protocol = $link_info['scheme'];
        $port = $link_info['port'];
        $netType = explode('type=',$link_info['query'])[1]; 
        $netType = explode('&',$netType)[0];
    }

    if($inbound_id > 0) {
        $remove_response = deleteClient($server_id, $inbound_id, $uuid);
		if(is_null($remove_response)){
			alert('🔻اتصال به سرور برقرار نیست. لطفا به مدیریت اطلاع بدید',true);
			exit;
		}
        if($remove_response){
            $total = $remove_response['total'];
            $up = $remove_response['up'];
            $down = $remove_response['down'];
			$id_label = $protocol == 'trojan' ? 'password' : 'id';
			if($serverType == "sanaei" || $serverType == "alireza"){
			    if($reality == "true"){
                    $newArr = [
                      "$id_label" => $uniqid,
                      "email" => $newRemark,
                      "enable" => true,
                      "flow" => $flow,
                      "limitIp" => $remove_response['limitIp'],
                      "totalGB" => $total - $up - $down,
                      "expiryTime" => $remove_response['expiryTime'],
                      "subId" => RandomString(16)
                    ];			        
			    }else{
                    $newArr = [
                      "$id_label" => $uniqid,
                      "email" => $newRemark,
                      "enable" => true,
                      "limitIp" => $remove_response['limitIp'],
                      "totalGB" => $total - $up - $down,
                      "expiryTime" => $remove_response['expiryTime'],
                      "subId" => RandomString(16)
                    ];
			    }
			}else{
                $newArr = [
                  "$id_label" => $uniqid,
                  "flow" => $remove_response['flow'],
                  "email" => $newRremark,
                  "limitIp" => $remove_response['limitIp'],
                  "totalGB" => $total - $up - $down,
                  "expiryTime" => $remove_response['expiryTime']
                ];
			}
            
            $response = addInboundAccount($sid, '', $inbound_id, 1, $newRemark, 0, 1, $newArr); 
            if(is_null($response)){
                alert('🔻اتصال به سرور برقرار نیست. لطفا به مدیریت اطلاع بدید',true);
                exit;
            }
			if($response == "inbound not Found"){
                alert("🔻سطر (inbound) با آیدی $inbound_id در این سرور یافت نشد. لطفا به مدیریت اطلاع بدید",true);
                exit;
            }
			if(!$response->success){
				alert('🔻خطا در ساخت کانفیگ. لطفا به مدیریت اطلاع بدید',true);
				exit;
			}
			$vray_link = getConnectionLink($sid, $uniqid, $protocol, $newRemark, $port, $netType, $inbound_id);
			deleteClient($server_id, $inbound_id, $uuid, 1);
        }
    }else{
        $response = deleteInbound($server_id, $uuid);
		if(is_null($response)){
			alert('🔻اتصال به سرور برقرار نیست. لطفا به مدیریت اطلاع بدید',true);
			exit;
		}
        if($response){
            if($serverType == "marzban"){
                $response = addMarzbanUser($server_id, $newRemark, $volume, $days, $fid);
                if(!$response->success){
                    if($response->msg == "User already exists"){
                        $newRemark .= rand(1111,99999);
                        $response = addMarzbanUser($server_id, $newRemark, $volume, $days, $fid);
                    }
                }
                $uniqid = $token = str_replace("/sub/", "", $response->sub_link);
                $subLink = $botState['subLinkState'] == "on"?$panelUrl . $response->sub_link:"";
                $vraylink = $response->vray_links;

                $stmt = $connection->prepare("UPDATE `orders_list` SET `token` = ?, `uuid` =? WHERE `id` = ?");
                $stmt->bind_param("ssi", $token, $uniqid, $oid);
                $stmt->execute();
                $stmt->close();

            }else{
                $res = addUser($sid, $response['uniqid'], $response['protocol'], $response['port'], $response['expiryTime'], $newRemark, $response['volume'] / 1073741824, $response['netType'], $response['security']);
                $vray_link = getConnectionLink($sid, $response['uniqid'], $response['protocol'], $newRemark, $response['port'], $response['netType'], $inbound_id);
            }
            deleteInbound($server_id, $uuid, 1);
        }
    }
    $stmt = $connection->prepare("UPDATE `server_info` SET `ucount` = `ucount` + 1 WHERE `id` = ?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $stmt->close();

    $stmt = $connection->prepare("UPDATE `server_info` SET `ucount` = `ucount` - 1 WHERE `id` = ?");
    $stmt->bind_param("i", $sid);
    $stmt->execute();
    $stmt->close();

    $vray_link = json_encode($vray_link);
    $stmt = $connection->prepare("UPDATE `orders_list` SET `server_id` = ?, `link`=?, `remark` = ? WHERE `id` = ?");
    $stmt->bind_param("issi", $sid, $vray_link, $newRemark, $oid);
    $stmt->execute();
    $stmt->close();

    $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id` = ?");
    $stmt->bind_param("i", $sid);
    $stmt->execute();
    $server_title = $stmt->get_result()->fetch_assoc()['title'];
    $stmt->close();
    
    $stmt = $connection->prepare("SELECT id,remark FROM `orders_list` WHERE `userid` = ? AND `status` = 1 ORDER BY `id` DESC");
    $stmt->bind_param("s", $from_id);
    $stmt->execute();
    $orders = $stmt->get_result();
    $stmt->close();
    
    $keyboard = [];
    while($cat = $orders->fetch_assoc()){
        $id = $cat['id'];
        $cremark = $cat['remark'];
        $keyboard[] = ['text' => "$cremark", 'callback_data' => "orderDetails$id"];
    }
    $keyboard = array_chunk($keyboard,2);
    $keyboard[] = [['text'=>$buttonValues['back_to_main'],'callback_data'=>"mainMenu"]];
    $msg = " 📍لوکیشن سرویس $remark به $server_title با ریمارک $newRemark تغییر یافت.\n لطفا برای مشاهده مشخصات, روی آن بزنید👇";
    
    editText($message_id, $msg,json_encode([
            'inline_keyboard' => $keyboard
        ]));
    exit();
}
elseif(preg_match('/^deleteMyConfig(\d+)/',$data,$match)){
    $oid = $match[1];
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
    $stmt->bind_param("i", $oid);
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $remark = $order['remark'];

    editText($message_id, "آیا از حذف کانفیگ $remark مطمئن هستید؟",json_encode([
        'inline_keyboard' => [
            [['text'=>"بلی",'callback_data'=>"yesDeleteConfig" . $match[1]],['text'=>"نخیر",'callback_data'=>"noDontDelete"]]
            ]
    ]));
}
elseif($data=="noDontDelete"){
    editText($message_id, "عملیه مورد نظر لغو شد",json_encode([
        'inline_keyboard' => [
            [['text'=>$buttonValues['back_to_main'],'callback_data'=>"mainMenu"]]
            ]
    ]));
}
elseif(preg_match('/^yesDeleteConfig(\d+)/',$data,$match)){
    $oid = $match[1];
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
    $stmt->bind_param("i", $oid);
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $inbound_id = $order['inbound_id'];
    $server_id = $order['server_id'];
    $remark = $order['remark'];
    $uuid = $order['uuid']??"0";
    $fileid = $order['fileid'];
    
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id` = ?");
    $stmt->bind_param("i", $fileid);
    $stmt->execute();
    $planDetail = $stmt->get_result()->fetch_assoc();
    $stmt->close();
	$volume = $planDetail['volume'];
	$days = $planDetail['days'];
	
    $stmt = $connection->prepare("SELECT * FROM `server_config` WHERE `id` = ?");
    $stmt->bind_param('i', $server_id);
    $stmt->execute();
    $serverConfig = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $serverType = $serverConfig['type'];

	
	if($serverType != "marzban"){
        if($inbound_id > 0) $res = deleteClient($server_id, $inbound_id, $uuid, 1);
        else $res = deleteInbound($server_id, $uuid, 1);
        
        $leftMb = sumerize($res['total'] - $res['up'] - $res['down']);
        $expiryDay = $res['expiryTime'] != 0?
            floor(
                (substr($res['expiryTime'],0,-3)-time())/(60 * 60 * 24))
                :
                "نامحدود";
	}else{
	    $configInfo = getMarzbanUser($server_id, $remark);
	    deleteMarzban($server_id, $remark);
	    $leftMb = sumerize($configInfo->data_limit - $configInfo->used_traffic);
	    $expiryDay = $configInfo->expire != 0?
	        floor(($configInfo->expire - time())/ 86400):"نامحدود";
	}

    
    if(is_numeric($expiryDay)){
        if($expiryDay<0) $expiryDay = 0;
    }

    $stmt = $connection->prepare("UPDATE `server_info` SET `ucount` = `ucount` + 1 WHERE `id` = ?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $stmt->close();

    $vray_link = json_encode($vray_link);
    $stmt = $connection->prepare("DELETE FROM `orders_list` WHERE `id` = ?");
    $stmt->bind_param("i", $oid);
    $stmt->execute();
    $stmt->close();

    editText($message_id, "کانفیگ $remark با موفقیت حذف شد",json_encode([
            'inline_keyboard' => [
                [['text'=>$buttonValues['back_to_main'],'callback_data'=>"mainMenu"]]
                ]
        ]));
        
sendMessage("
🔋|💰 حذف کانفیگ

▫️آیدی کاربر: $from_id
👨‍💼اسم کاربر: $first_name
⚡️ نام کاربری: $username
🎈 نام سرویس: $remark
🔋حجم سرویس: $volume گیگ
⏰ مدت زمان سرویس: $days روز
❌ حجم باقی مانده: $leftMb
📆 روز باقیمانده: $expiryDay روز
",null,"html", $admin);
    exit();
}
elseif(preg_match('/^delUserConfig(\d+)/',$data,$match) && (kzmIsManager())){
    $oid = $match[1];
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
    $stmt->bind_param("i", $oid);
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $remark = $order['remark'];

    editText($message_id, "آیا از حذف کانفیگ $remark مطمئن هستید؟",json_encode([
        'inline_keyboard' => [
            [['text'=>"بلی",'callback_data'=>"yesDeleteUserConfig" . $match[1]],['text'=>"نخیر",'callback_data'=>"noDontDelete"]]
            ]
    ]));
}
elseif(preg_match('/^yesDeleteUserConfig(\d+)/',$data,$match) && (kzmIsManager())){
    $oid = $match[1];
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
    $stmt->bind_param("i", $oid);
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $userId = $order['userid'];
    $inbound_id = $order['inbound_id'];
    $server_id = $order['server_id'];
    $remark = $order['remark'];
    $uuid = $order['uuid']??"0";
    
    $stmt = $connection->prepare("SELECT * FROM `server_config` WHERE `id` = ?");
    $stmt->bind_param('i', $server_id);
    $stmt->execute();
    $serverConfig = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $serverType = $serverConfig['type'];
    
	
	if($serverType != "marzban"){
        if($inbound_id > 0) $res = deleteClient($server_id, $inbound_id, $uuid, 1);
        else $res = deleteInbound($server_id, $uuid, 1);
	}else{
	    $res = deleteMarzban($server_id, $remark);
	}
    

    $stmt = $connection->prepare("UPDATE `server_info` SET `ucount` = `ucount` + 1 WHERE `id` = ?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $stmt->close();

    $vray_link = json_encode($vray_link);
    $stmt = $connection->prepare("DELETE FROM `orders_list` WHERE `id` = ?");
    $stmt->bind_param("i", $oid);
    $stmt->execute();
    $stmt->close();

    editText($message_id, "کانفیگ $remark با موفقیت حذف شد",json_encode([
            'inline_keyboard' => [
                [['text'=>$buttonValues['back_to_main'],'callback_data'=>"mainMenu"]]
                ]
        ]));
        
    exit();
}
if(preg_match('/increaseADay(.*)/', $data, $match)){
    $stmt = $connection->prepare("SELECT * FROM `increase_day`");
    $stmt->execute();
    $res = $stmt->get_result();
    $stmt->close();
    
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $orderInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $agentBought = $orderInfo['agent_bought'];

    if($res->num_rows == 0){
        alert("در حال حاضر هیچ پلنی برای افزایش مدت زمان سرویس وجود ندارد");
        exit;
    }
    $keyboard = [];
    while ($cat = $res->fetch_assoc()){
        $id = $cat['id'];
        $title = $cat['volume'];
        $price = $cat['price'];
        $price = kzmRPrice($price,$orderInfo['fileid'],$orderInfo['server_id']);
        if($price == 0) $price = "رایگان";
        else $price = number_format($price) . " تومان";
        $keyboard[] = ['text' => "$title روز $price", 'callback_data' => "selectPlanDayIncrease{$match[1]}_$id"];
    }
    $keyboard = array_chunk($keyboard,2);
    $keyboard[] = [['text' => $buttonValues['back_to_main'], 'callback_data' => "mainMenu"]];
    editText($message_id, "لطفا یکی از پلن های افزایشی را انتخاب کنید :", json_encode([
            'inline_keyboard' => $keyboard
        ]));
}
if(preg_match('/selectPlanDayIncrease(?<orderId>.+)_(?<dayId>.+)/',$data,$match)){
    $data = str_replace('selectPlanDayIncrease','',$data);
    $pid = $match['dayId'];
    $stmt = $connection->prepare("SELECT * FROM `increase_day` WHERE `id` = ?");
    $stmt->bind_param("i", $pid);
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $planprice = $res['price'];
    
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
    $stmt->bind_param("i", $match['orderId']);
    $stmt->execute();
    $orderInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $agentBought = $orderInfo['agent_bought'];
    
    $gross = (int)$planprice;
    $planprice = kzmRPrice($planprice,$orderInfo['fileid'],$orderInfo['server_id']);
    
    
    $hash_id = RandomString();
    $stmt = $connection->prepare("DELETE FROM `pays` WHERE `user_id` = ? AND `type` LIKE '%INCREASE_DAY%' AND `state` = 'pending' AND (`payid` IS NULL OR `payid` = '')");
    $stmt->bind_param("i", $from_id);
    $stmt->execute();
    $stmt->close();
    
    $time = time();
    $stmt = $connection->prepare("INSERT INTO `pays` (`hash_id`, `user_id`, `type`, `plan_id`, `volume`, `day`, `price`, `request_date`, `state`, `kzm_reward_gross`)
                                    VALUES (?, ?, ?, '0', '0', '0', ?, ?, 'pending', ?)");
    $type = "INCREASE_DAY_$data";
    $stmt->bind_param("sisiii", $hash_id, $from_id,$type, $planprice, $time, $gross);
    $stmt->execute();
    $stmt->close();

    
    $keyboard = array();
    if($botState['cartToCartState'] == "on") $keyboard[] = [['text' => $buttonValues['cart_to_cart'],  'callback_data' => "payIncreaseDayWithCartToCart$hash_id"]];
    if($botState['nowPaymentOther'] == "on") $keyboard[] = [['text' => $buttonValues['now_payment_gateway'],  'url' => $botUrl . "pay/?nowpayment&hash_id=" . $hash_id]];
    if($botState['zarinpal'] == "on") $keyboard[] = [['text' => $buttonValues['zarinpal_gateway'],  'url' => $botUrl . "pay/?zarinpal&hash_id=" . $hash_id]];
    if($botState['nextpay'] == "on") $keyboard[] = [['text' => $buttonValues['nextpay_gateway'],  'url' => $botUrl . "pay/?nextpay&hash_id=" . $hash_id]];
    if($botState['weSwapState'] == "on") $keyboard[] = [['text' => $buttonValues['weswap_gateway'],  'callback_data' => "payWithWeSwap" . $hash_id]];
    if($botState['walletState'] == "on") $keyboard[] = [['text' => $buttonValues['pay_with_wallet'],  'callback_data' => "payIncraseDayWithWallet$hash_id"]];
    if($botState['tronWallet'] == "on") $keyboard[] = [['text' => $buttonValues['tron_gateway'],  'callback_data' => "payWithTronWallet" . $hash_id]];

    $keyboard[] = [['text'=>$buttonValues['cancel'], 'callback_data'=> "mainMenu"]];
    editText($message_id, "لطفا با یکی از روش های زیر پرداخت خود را تکمیل کنید :".kzmRInvoiceText($gross,$planprice),json_encode(['inline_keyboard' => $keyboard]));
}
if(preg_match('/payIncreaseDayWithCartToCart(.*)/',$data,$match)) {
    $candidate=kzmPaymentRow($match[1]);
    if(!$candidate || (string)$candidate['user_id']!==(string)$from_id || $candidate['state']!=='pending') kzmStop('سفارش قابل پرداخت نیست.');
    if(!empty($candidate['payid'])) kzmStop('برای این سفارش قبلاً درگاه پرداخت ایجاد شده است.');

    $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
    $stmt->bind_param("s", $match[1]);
    $stmt->execute();
    $payInfo = $stmt->get_result();
    $stmt->close();
    if($payInfo->num_rows == 0){
        $text = "/start";
        $data = "";
        delMessage();
        goto GOTOSTART;
    }

    delMessage();
    setUser($data);
    sendMessage(str_replace(['ACCOUNT-NUMBER', 'HOLDER-NAME'],[$paymentKeys['bankAccount'], $paymentKeys['holderName']], $mainValues['renew_ccount_cart_to_cart']),$cancelKey,"html");

    exit;
}
if(preg_match('/payIncreaseDayWithCartToCart(.*)/',$userInfo['step'], $match) and $text != $buttonValues['cancel']){
    if(isset($update->message->photo)){
        $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
        $stmt->bind_param("s", $match[1]);
        $stmt->execute();
        $payInfo = $stmt->get_result();
        $stmt->close();
        
        $payParam = $payInfo->fetch_assoc();
        $payType = $payParam['type'];
    
    
        preg_match('/^INCREASE_DAY_(\d+)_(\d+)/',$payType,$increaseInfo);
        $orderId = $increaseInfo[1];
        
        $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
        $stmt->bind_param("i", $orderId);
        $stmt->execute();
        $orderInfo = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        
        $server_id = $orderInfo['server_id'];
        $inbound_id = $orderInfo['inbound_id'];
        $remark = $orderInfo['remark'];
        
        $planid = $increaseInfo[2];

        $stmt = $connection->prepare("SELECT * FROM `increase_day` WHERE `id` = ?");
        $stmt->bind_param("i", $planid);
        $stmt->execute();
        $res = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $price = $payParam['price'];
        $volume = $res['volume'];
    


        // notify admin   
        $msg = str_replace(['INCREASE', 'TYPE', "USER-ID", "USERNAME", "NAME", "PRICE", "REMARK"],[$volume, 'زمان', $from_id, $username, $first_name, $price, $remark], $mainValues['increase_account_request_message']);
    
        $keyboard = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $buttonValues['approve'], 'callback_data' => "approveIncreaseDay{$match[1]}"],
                    ['text' => $buttonValues['decline'], 'callback_data' => "decIncreaseDay{$match[1]}"]
                ]
            ]
        ]);

        $chatidd = receiptSupportId();
        $res = kzmReceiptSend($match[1],$fileid,$msg,$keyboard,$chatidd);
        sendMessage($mainValues['renew_order_sent'],$removeKeyboard);
        setUser();
        sendMessage($mainValues['reached_main_menu'],getMainKeys());
    }else{ 
        sendMessage($mainValues['please_send_only_image']);
    }

}
if(preg_match('/^approveIncreaseDay(.+)$/D',$data,$match) && receiptOperator()){
    kzmApproveDay($match);
}
if(preg_match('/^payIncraseDayWithWallet(.+)$/D', $data,$match)){
    $payParam=kzmPaymentClaim($match[1], 'wallet', '/^INCREASE_DAY_[0-9]+_[0-9]+$/D');
    $payType=$payParam['type'];


    preg_match('/^INCREASE_DAY_(\d+)_(\d+)/',$payType, $increaseInfo);
    $orderId = $increaseInfo[1];
    
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
    $stmt->bind_param("i", $orderId);
    $stmt->execute();
    $orderInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ((string)($orderInfo["userid"]??"") !== $GLOBALS["kzmActivePayment"]["uid"]) kzmStop("سفارش متعلق به این کاربر نیست.");
    if(!is_array($orderInfo)) kzmStop("اطلاعات سفارش یا سرور یافت نشد.");
    
    $server_id = $orderInfo['server_id'];
    $inbound_id = $orderInfo['inbound_id'];
    $remark = $orderInfo['remark'];
    $uuid = $orderInfo['uuid']??"0";
    
    $planid = $increaseInfo[2];

    $stmt = $connection->prepare("SELECT * FROM `server_config` WHERE `id` = ?");
    $stmt->bind_param('i', $server_id);
    $stmt->execute();
    $serverConfig = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!is_array($serverConfig)) kzmStop("اطلاعات سفارش یا سرور یافت نشد.");
    $serverType = $serverConfig['type'];

    
    $stmt = $connection->prepare("SELECT * FROM `increase_day` WHERE `id` = ?");
    $stmt->bind_param("i", $planid);
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!is_array($res)) kzmStop("اطلاعات سفارش یا سرور یافت نشد.");
    $price = $payParam['price'];
    $volume = $res['volume'];
    
    

    
    
    if($serverType == "marzban"){
        $response = kzmPanelCall($server_id,$remark,fn()=>editMarzbanConfig($server_id, ['remark'=>$remark, 'plus_day'=>$volume]));
    }else{
        if($inbound_id > 0)
            $response = kzmPanelCall($server_id,$remark,fn()=>editClientTraffic($server_id, $inbound_id, $uuid, 0, $volume));
        else
            $response = kzmPanelCall($server_id,$remark,fn()=>editInboundTraffic($server_id, $uuid, 0, $volume));
    }
        
    if($response->success){
        $stmt = $connection->prepare("UPDATE `orders_list` SET `expire_date` = `expire_date` + ?, `notif` = 0 WHERE `uuid` = ?");
        $newVolume = $volume * 86400;
        $stmt->bind_param("is", $newVolume, $uuid);
        $stmt->execute();
        $stmt->close();
        
        $stmt = $connection->prepare("INSERT INTO `increase_order` VALUES (NULL, ?, ?, ?, ?, ?, ?);");
        $newVolume = $volume * 86400;
        $stmt->bind_param("iiisii", $from_id, $server_id, $inbound_id, $remark, $price, $time);
        $stmt->execute();
        $stmt->close();
        
        
        editText($message_id, "✅$volume روز به مدت زمان سرویس شما اضافه شد",getMainKeys());
        
        $keys = json_encode(['inline_keyboard'=>[
            [
                ['text'=>"اخیش یکی زمان زد 😁",'callback_data'=>"wizwizch"]
                ],
            ]]);
        ownerSaleReport($from_id,$price,"افزایش مدت","کیف پول",$remark,null,$volume);

        exit;
    }else {
        alert("به دلیل مشکل فنی امکان افزایش حجم نیست. لطفا به مدیریت اطلاع بدید یا 5دقیقه دیگر دوباره تست کنید", true);
        exit;
    }
}
if(preg_match('/^increaseAVolume(.*)/', $data, $match)){
    $stmt = $connection->prepare("SELECT * FROM `increase_plan`");
    $stmt->execute();
    $res = $stmt->get_result();
    $stmt->close();
    
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $orderInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $agentBought = $orderInfo['agent_bought'];
    
    if($res->num_rows==0){
        alert("در حال حاضر هیچ پلن حجمی وجود ندارد");
        exit;
    }
    $keyboard = [];
    while($cat = $res->fetch_assoc()){
        $id = $cat['id'];
        $title = $cat['volume'];
        $price = $cat['price'];
        $price = kzmRPrice($price,$orderInfo['fileid'],$orderInfo['server_id']);
        if($price == 0) $price = "رایگان";
        else $price = number_format($price) .  ' تومان';
        
        $keyboard[] = ['text' => "$title گیگ $price", 'callback_data' => "increaseVolumePlan{$match[1]}_{$id}"];
    }
    $keyboard = array_chunk($keyboard,2);
    $keyboard[] = [['text'=>"صفحه ی اصلی 🏘",'callback_data'=>"mainMenu"]];
    $res = editText($message_id, "لطفا یکی از پلن های حجمی را انتخاب کنید :",json_encode([
            'inline_keyboard' => $keyboard
        ]));
}
if(preg_match('/increaseVolumePlan(?<orderId>.+)_(?<volumeId>.+)/',$data,$match)){
    $data = str_replace('increaseVolumePlan','',$data);
    $stmt = $connection->prepare("SELECT * FROM `increase_plan` WHERE `id` = ?");
    $stmt->bind_param("i", $match['volumeId']);
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $planprice = $res['price'];
    $plangb = $res['volume'];
    
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
    $stmt->bind_param("i", $match['orderId']);
    $stmt->execute();
    $orderInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $agentBought = $orderInfo['agent_bought'];
 
    $gross = (int)$planprice;
    $planprice = kzmRPrice($planprice,$orderInfo['fileid'],$orderInfo['server_id']);

    $hash_id = RandomString();
    $stmt = $connection->prepare("DELETE FROM `pays` WHERE `user_id` = ? AND `type` LIKE '%INCREASE_VOLUME%' AND `state` = 'pending' AND (`payid` IS NULL OR `payid` = '')");
    $stmt->bind_param("i", $from_id);
    $stmt->execute();
    $stmt->close();
    
    $time = time();
    $stmt = $connection->prepare("INSERT INTO `pays` (`hash_id`, `user_id`, `type`, `plan_id`, `volume`, `day`, `price`, `request_date`, `state`, `kzm_reward_gross`)
                                    VALUES (?, ?, ?, '0', '0', '0', ?, ?, 'pending', ?)");
    $type = "INCREASE_VOLUME_$data";
    $stmt->bind_param("sisiii", $hash_id, $from_id,$type, $planprice, $time, $gross);
    $stmt->execute();
    $stmt->close();
    
    $keyboard = array();
    
    $invoiceSummary=kzmRInvoiceText($gross,$planprice);
    if($planprice == 0) $planprice = ' رایگان';
    else $planprice = " " . number_format($planprice) . " تومان";
    
    
    if($botState['cartToCartState'] == "on") $keyboard[] = [['text' => $buttonValues['cart_to_cart'] . $planprice,  'callback_data' => "payIncreaseWithCartToCart$hash_id"]];
    if($botState['nowPaymentOther'] == "on") $keyboard[] = [['text' => $buttonValues['now_payment_gateway'],  'url' => $botUrl . "pay/?nowpayment&hash_id=" . $hash_id]];
    if($botState['zarinpal'] == "on") $keyboard[] = [['text' => $buttonValues['zarinpal_gateway'],  'url' => $botUrl . "pay/?zarinpal&hash_id=" . $hash_id]];
    if($botState['nextpay'] == "on") $keyboard[] = [['text' => $buttonValues['nextpay_gateway'],  'url' => $botUrl . "pay/?nextpay&hash_id=" . $hash_id]];
    if($botState['weSwapState'] == "on") $keyboard[] = [['text' => $buttonValues['weswap_gateway'],  'callback_data' => "payWithWeSwap" . $hash_id]];
    if($botState['walletState'] == "on") $keyboard[] = [['text' => "💰پرداخت با موجودی  " . $planprice,  'callback_data' => "payIncraseWithWallet$hash_id"]];
    if($botState['tronWallet'] == "on") $keyboard[] = [['text' => $buttonValues['tron_gateway'],  'callback_data' => "payWithTronWallet" . $hash_id]];

    $keyboard[] = [['text'=>$buttonValues['cancel'], 'callback_data'=> "mainMenu"]];
    editText($message_id, "لطفا با یکی از روش های زیر پرداخت خود را تکمیل کنید :".$invoiceSummary,json_encode(['inline_keyboard' => $keyboard]));
} 
if(preg_match('/payIncreaseWithCartToCart(.*)/',$data, $match)) {
    $candidate=kzmPaymentRow($match[1]);
    if(!$candidate || (string)$candidate['user_id']!==(string)$from_id || $candidate['state']!=='pending') kzmStop('سفارش قابل پرداخت نیست.');
    if(!empty($candidate['payid'])) kzmStop('برای این سفارش قبلاً درگاه پرداخت ایجاد شده است.');

    $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
    $stmt->bind_param("s", $match[1]);
    $stmt->execute();
    $payInfo = $stmt->get_result();
    $stmt->close();
    if($payInfo->num_rows == 0){
        $text = "/start";
        $data = "";
        delMessage();
        goto GOTOSTART;
    }

    setUser($data);
    delMessage();
    
    sendMessage(str_replace(['ACCOUNT-NUMBER', 'HOLDER-NAME'],[$paymentKeys['bankAccount'], $paymentKeys['holderName']], $mainValues['renew_ccount_cart_to_cart']),$cancelKey,"html");
    exit;
}
if(preg_match('/payIncreaseWithCartToCart(.*)/',$userInfo['step'],$match) and $text != $buttonValues['cancel']){
    if(isset($update->message->photo)){
        $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
        $stmt->bind_param("s", $match[1]);
        $stmt->execute();
        $payInfo = $stmt->get_result();
        $stmt->close();
        
        $payParam = $payInfo->fetch_assoc();
        $payType = $payParam['type'];
    
    
        preg_match('/^INCREASE_VOLUME_(\d+)_(\d+)/',$payType, $increaseInfo);
        $orderId = $increaseInfo[1];
        
        $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
        $stmt->bind_param("i", $orderId);
        $stmt->execute();
        $orderInfo = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        
        $server_id = $orderInfo['server_id'];
        $inbound_id = $orderInfo['inbound_id'];
        $remark = $orderInfo['remark'];
        
        $planid = $increaseInfo[2];
    
        $stmt = $connection->prepare("SELECT * FROM `increase_plan` WHERE `id` = ?");
        $stmt->bind_param("i", $planid);
        $stmt->execute();
        $res = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $price = $payParam['price'];
        $volume = $res['volume'];
        $state = str_replace('payIncreaseWithCartToCart','',$userInfo['step']);


        // notify admin

        $msg = str_replace(['INCREASE', 'TYPE', "USER-ID", "USERNAME", "NAME", "PRICE", "REMARK"],[$volume, 'حجم', $from_id, $username, $first_name, $price, $remark], $mainValues['increase_account_request_message']);

         $keyboard = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $buttonValues['approve'], 'callback_data' => "approveIncreaseVolume{$match[1]}"],
                    ['text' => $buttonValues['decline'], 'callback_data' => "decIncreaseVolume{$match[1]}"]
                ]
            ]
        ]);
        $chatidd = receiptSupportId();
        $res = kzmReceiptSend($match[1],$fileid,$msg,$keyboard,$chatidd);
        sendMessage($mainValues['renew_order_sent'],$removeKeyboard);
        setUser();
        sendMessage($mainValues['reached_main_menu'],getMainKeys());
    }else{
        sendMessage($mainValues['please_send_only_image']);
    }
}
if(preg_match('/^approveIncreaseVolume(.+)$/D',$data,$match) && receiptOperator()){
    kzmApproveVolume($match);
}
if(preg_match('/decIncreaseVolume(.*)/',$data,$match) && receiptOperator()){
    kzmReceiptReject($match[1]);
    $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
    $stmt->bind_param("s", $match[1]);
    $stmt->execute();
    $payInfo = $stmt->get_result();
    $stmt->close();
    
    $payParam = $payInfo->fetch_assoc();
    $payType = $payParam['type'];


    preg_match('/^INCREASE_VOLUME_(\d+)_(\d+)/',$payType, $increaseInfo);
    $orderId = $increaseInfo[1];
    
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
    $stmt->bind_param("i", $orderId);
    $stmt->execute();
    $orderInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    $server_id = $orderInfo['server_id'];
    $inbound_id = $orderInfo['inbound_id'];
    $remark = $orderInfo['remark'];
    
    $planid = $increaseInfo[2];


    $uid = $payParam['user_id'];
    $stmt = $connection->prepare("SELECT * FROM `increase_plan` WHERE `id` = ?");
    $stmt->bind_param("i",$planid);
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $price = $res['price'];
    $volume = $res['volume'];

    $acctxt = '';
    editKeys(json_encode(['inline_keyboard'=>[
		    [['text'=>"لغو شد ❌",'callback_data'=>"wizwizch"]]
		    ]]));
    
    sendMessage("افزایش حجم $volume گیگ اشتراک $remark لغو شد",null,null,$uid);
}
if(preg_match('/decIncreaseDay(.*)/',$data,$match) && receiptOperator()){
    kzmReceiptReject($match[1]);
    $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
    $stmt->bind_param("s", $match[1]);
    $stmt->execute();
    $payInfo = $stmt->get_result();
    $stmt->close();
    
    $payParam = $payInfo->fetch_assoc();
    $payType = $payParam['type'];


    preg_match('/^INCREASE_DAY_(\d+)_(\d+)/',$payType, $increaseInfo);
    $orderId = $increaseInfo[1];
    
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
    $stmt->bind_param("i", $orderId);
    $stmt->execute();
    $orderInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    $server_id = $orderInfo['server_id'];
    $inbound_id = $orderInfo['inbound_id'];
    $remark = $orderInfo['remark'];
    
    $planid = $increaseInfo[2];


    $uid = $payParam['user_id'];
    $stmt = $connection->prepare("SELECT * FROM `increase_day` WHERE `id` = ?");
    $stmt->bind_param("i",$planid);
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $price = $res['price'];
    $volume = $res['volume'];

    $acctxt = '';
    editKeys(json_encode(['inline_keyboard'=>[
		    [['text'=>"لغو شد ❌",'callback_data'=>"wizwizch"]]
		    ]]));
    
    sendMessage("افزایش زمان $volume روز اشتراک $remark لغو شد",null,null,$uid);
}
if(preg_match('/^payIncraseWithWallet(.+)$/D', $data,$match)){
    $payParam=kzmPaymentClaim($match[1], 'wallet', '/^INCREASE_VOLUME_[0-9]+_[0-9]+$/D');
    $payType=$payParam['type'];



    preg_match('/^INCREASE_VOLUME_(\d+)_(\d+)/',$payType, $increaseInfo);
    $orderId = $increaseInfo[1];
    
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
    $stmt->bind_param("i", $orderId);
    $stmt->execute();
    $orderInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ((string)($orderInfo["userid"]??"") !== $GLOBALS["kzmActivePayment"]["uid"]) kzmStop("سفارش متعلق به این کاربر نیست.");
    if(!is_array($orderInfo)) kzmStop("اطلاعات سفارش یا سرور یافت نشد.");
    
    $server_id = $orderInfo['server_id'];
    $inbound_id = $orderInfo['inbound_id'];
    $remark = $orderInfo['remark'];
    $uuid = $orderInfo['uuid']??"0";
    
    $planid = $increaseInfo[2];


    $stmt = $connection->prepare("SELECT * FROM `increase_plan` WHERE `id` = ?");
    $stmt->bind_param("i", $planid);
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!is_array($res)) kzmStop("اطلاعات سفارش یا سرور یافت نشد.");
    $price = $payParam['price'];
    $volume = $res['volume'];
    
    
    
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!is_array($server_info)) kzmStop("اطلاعات سفارش یا سرور یافت نشد.");
    $serverType = $server_info['type'];

    if($serverType == "marzban"){
        $response = kzmPanelCall($server_id,$remark,fn()=>editMarzbanConfig($server_id, ['remark'=>$remark, 'plus_volume'=>$volume]));
    }else{
        if($inbound_id > 0)
            $response = kzmPanelCall($server_id,$remark,fn()=>editClientTraffic($server_id, $inbound_id, $uuid, $volume, 0));
        else
            $response = kzmPanelCall($server_id,$remark,fn()=>editInboundTraffic($server_id, $uuid, $volume, 0));
    }
        
    if($response->success){
        
        $stmt = $connection->prepare("UPDATE `orders_list` SET `notif` = 0 WHERE `uuid` = ?");
        $stmt->bind_param("s", $uuid);
        $stmt->execute();
        $stmt->close();
        $keys = json_encode(['inline_keyboard'=>[
            [
                ['text'=>"اخیش یکی حجم زد 😁",'callback_data'=>"wizwizch"]
                ],
            ]]);
        $s=kzmSql("INSERT INTO increase_order VALUES (NULL,?,?,?,?,?,?)","iiisii",$from_id,$server_id,$inbound_id,$remark,$price,$time);$s->close();
        ownerSaleReport($from_id,$price,"افزایش حجم","کیف پول",$remark,$volume);
        editText($message_id, "✅$volume گیگ به حجم سرویس شما اضافه شد",getMainKeys());exit;
        

    }else {
        alert("به دلیل مشکل فنی امکان افزایش حجم نیست. لطفا به مدیریت اطلاع بدید یا 5دقیقه دیگر دوباره تست کنید",true);
        exit;
    }
}
if($data == 'cantEditTrojan'){
    alert("پروتکل تروجان فقط نوع شبکه TCP را دارد");
    exit;
}
if(($data=='categoriesSetting' || preg_match('/^nextCategoryPage(\d+)/',$data,$match)) and (kzmIsManager())){
    if(isset($match[1])) $keys = getCategoriesKeys($match[1]);
    else $keys = getCategoriesKeys();
    
    editText($message_id,"☑️ مدیریت دسته ها:", $keys);
}
if($data=='addNewCategory' and ((kzmIsManager()))){
    setUser($data);
    delMessage();
    $stmt = $connection->prepare("DELETE FROM `server_categories` WHERE `active`=0");
    $stmt->execute();
    $stmt->close();


    $sql = "INSERT INTO `server_categories` VALUES (NULL, 0, '', 0,2,0);";
    $stmt = $connection->prepare($sql);
    $stmt->execute();
    $stmt->close();


    $msg = '▪️یه اسم برای دسته بندی وارد کن:';
    sendMessage($msg,$cancelKey);
    exit;
}
if(preg_match('/^addNewCategory/',$userInfo['step']) and $text!=$buttonValues['cancel'] && (kzmIsManager())){
    $step = checkStep('server_categories');
    if($step==2 and $text!=$buttonValues['cancel'] ){
        
        $stmt = $connection->prepare("UPDATE `server_categories` SET `title`=?,`step`=4,`active`=1 WHERE `active`=0");
        $stmt->bind_param("s", $text);
        $stmt->execute();
        $stmt->close();


        $msg = 'یه دسته بندی جدید برات ثبت کردم 🙂☑️';
        sendMessage($msg,$removeKeyboard);
        sendMessage($mainValues['reached_main_menu'],getCategoriesKeys());
    }
}
if(preg_match('/^wizwizcategorydelete(\d+)_(\d+)/',$data, $match) and (kzmIsManager())){
    $stmt = $connection->prepare("DELETE FROM `server_categories` WHERE `id`=?");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $stmt->close();

    alert("دسته بندی رو برات حذفش کردم ☹️☑️");
    
    $stmt = $connection->prepare("SELECT * FROM `server_categories` WHERE `active`=1 AND `parent`=0");
    $stmt->execute();
    $cats = $stmt->get_result();
    $stmt->close();

    $keys = getCategoriesKeys($match[2]);
    editText($message_id,"☑️ مدیریت دسته ها:", $keys);
}
if(preg_match('/^wizwizcategoryedit/',$data) and (kzmIsManager()) && $text != $buttonValues['cancel']){
    setUser($data);
    delMessage();
    sendMessage("〽️ یه اسم جدید برا دسته بندی انتخاب کن:",$cancelKey);exit;
}
if(preg_match('/wizwizcategoryedit(\d+)_(\d+)/',$userInfo['step'], $match) && (kzmIsManager()) && $text != $buttonValues['cancel']){
    $stmt = $connection->prepare("UPDATE `server_categories` SET `title`=? WHERE `id`=?");
    $stmt->bind_param("si", $text, $match[1]);
    $stmt->execute();
    $stmt->close();

    sendMessage("با موفقیت برات تغییر دادم ☺️☑️");
    setUser();
    
    sendMessage("☑️ مدیریت دسته ها:", getCategoriesKeys($match[2]));
}
if(($data=='serversSetting' || preg_match('/^nextServerPage(\d+)/',$data,$match)) and (kzmIsManager())){
    if(isset($match[1])) $keys = getServerListKeys($match[1]);
    else $keys = getServerListKeys();
    
    editText($message_id,"☑️ مدیریت سرور ها:",$keys);
}
if(preg_match('/^toggleServerState(\d+)_(\d+)/',$data,$match) && (kzmIsManager())){
    $stmt = $connection->prepare("UPDATE `server_info` SET `state` = IF(`state` = 0,1,0) WHERE `id`=?");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $cats= $stmt->get_result();
    $stmt->close();
    
    alert("وضعیت سرور با موفقیت تغییر کرد");
    
    $keys = getServerListKeys($match[2]);
    editText($message_id,"☑️ مدیریت سرور ها:",$keys);
}
if(preg_match('/^showServerSettings(\d+)_(\d+)/',$data,$match) and (kzmIsManager())){
    $keys = getServerConfigKeys($match[1], $match[2]);
    editText($message_id,"☑️ مدیریت سرور ها: $cname",$keys);
}
if(preg_match('/^changesServerIp(\d+)/',$data,$match) && (kzmIsManager())){
    $stmt = $connection->prepare("SELECT * FROM `server_config` WHERE `id`=?");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $serverIp= $stmt->get_result()->fetch_assoc()['ip']??"اطلاعاتی یافت نشد";
    $stmt->close();
    
    delMessage();
    sendMessage("لیست آیپی های فعلی: \n$serverIp\nلطفا آیپی های جدید را در خط های جدا بفرستید\n\nبرای خالی کردن متن /empty را وارد کنید",$cancelKey,null,null,null);
    setUser($data);
    exit();
}
if(preg_match('/^changesServerIp(\d+)/',$userInfo['step'],$match) && (kzmIsManager()) && $text != $buttonValues['cancel']){
    $stmt = $connection->prepare("UPDATE `server_config` SET `ip` = ? WHERE `id`=?");
    if($text == "/empty") $text = "";
    $stmt->bind_param("si", $text, $match[1]);
    $stmt->execute();
    $stmt->close();
    sendMessage($mainValues['saved_successfuly'],$removeKeyboard);
    setUser();
    
    $keys = getServerConfigKeys($match[1]);
    sendMessage("☑️ مدیریت سرور ها: $cname",$keys);
    exit();
}
if(preg_match('/^changePortType(\d+)/',$data,$match) && (kzmIsManager())){
    $stmt = $connection->prepare("UPDATE `server_config` SET `port_type` = IF(`port_type` = 'auto', 'random', 'auto') WHERE `id`=?");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $stmt->close();
    alert("نوعیت پورت سرور مورد نظر با موفقیت تغییر کرد");
    
    $keys = getServerConfigKeys($match[1]);
    editText($message_id,"☑️ مدیریت سرور ها: $cname",$keys);
    
    exit();
}
if(preg_match('/^changeRealityState(\d+)/',$data,$match) && (kzmIsManager())){
    $stmt = $connection->prepare("UPDATE `server_config` SET `reality` = IF(`reality` = 'true', 'false', 'true') WHERE `id` = ?");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $stmt->close();
    
    $keys = getServerConfigKeys($match[1]);
    editText($message_id,"☑️ مدیریت سرور ها: $cname",$keys);
    
    exit();
}
if(preg_match('/^changeServerType(\d+)/',$data,$match) && (kzmIsManager())){
    editText($message_id,"
    
🔰 نکته مهم: ( پنل x-ui خود را به آخرین نسخه آپدیت کنید ) 

❤️ اگر از پنل سنایی استفاده میکنید لطفا نوع پنل را ( سنایی ) انتخاب کنید
🧡 اگر از پنل علیرضا استفاده میکنید لطفا نوع پنل را ( علیرضا ) انتخاب کنید
💚 اگر از پنل نیدوکا استفاده میکنید لطفا نوع پنل را ( ساده ) انتخاب کنید 
💙 اگر از پنل چینی استفاده میکنید لطفا نوع پنل را ( ساده ) انتخاب کنید 
⁮⁮ ⁮⁮ ⁮⁮ ⁮⁮
📣 حتما نوع پنل را انتخاب کنید وگرنه براتون مشکل ساز میشه !
⁮⁮ ⁮⁮ ⁮⁮ ⁮⁮
",json_encode(['inline_keyboard'=>[
        [['text'=>"ساده",'callback_data'=>"chhangeServerTypenormal_" . $match[1]],['text'=>"سنایی",'callback_data'=>"chhangeServerTypesanaei_" . $match[1]]],
        [['text'=>"علیرضا",'callback_data'=>"chhangeServerTypealireza_" . $match[1]]]
        ]]));
    exit();
}
if(preg_match('/^chhangeServerType(\w+)_(\d+)/',$data,$match) && (kzmIsManager())){
    alert($mainValues['saved_successfuly']);
    $stmt = $connection->prepare("UPDATE `server_config` SET `type` = ? WHERE `id`=?");
    $stmt->bind_param("si",$match[1], $match[2]);
    $stmt->execute();
    $stmt->close();
    
    $keys = getServerConfigKeys($match[2]);
    editText($message_id, "☑️ مدیریت سرور ها: $cname",$keys);
}
if(($data == "addNewMarzbanPanel" || $data=='addNewServer') and (kzmIsManager())){
    delMessage();
    setUser($data, 'temp');
    setUser('addserverName');
    sendMessage("مرحله اول: 
▪️یه اسم برا سرورت انتخاب کن:",$cancelKey);
    exit();
}
if($userInfo['step'] == 'addserverName' and $text != $buttonValues['cancel'] && (kzmIsManager())) {
	sendMessage('مرحله دوم: 
▪️ظرفیت تعداد ساخت کانفیگ رو برای سرورت مشخص کن ( عدد باشه )');
    $data = array();
    $data['title'] = $text;

    setUser('addServerUCount' . json_encode($data,JSON_UNESCAPED_UNICODE));
    exit();
}
if(preg_match('/^addServerUCount(.*)/',$userInfo['step'],$match) and $text != $buttonValues['cancel'] && (kzmIsManager())) {
    $data = json_decode($match[1],true);
    $data['ucount'] = $text;

    sendMessage("مرحله سوم: 
▪️یه اسم ( ریمارک ) برا کانفیگ انتخاب کن:
 ( به صورت انگیلیسی و بدون فاصله )
");
    setUser('addServerRemark' . json_encode($data,JSON_UNESCAPED_UNICODE));
    exit();
}
if(preg_match('/^addServerRemark(.*)/',$userInfo['step'], $match) and $text != $buttonValues['cancel'] && (kzmIsManager())) {
    $data = json_decode($match[1], true);
    $data['remark'] = $text;

    sendMessage("مرحله چهارم:
▪️لطفا یه ( ایموجی پرچم 🇮🇷 ) برا سرورت انتخاب کن:");
    setUser('addServerFlag' . json_encode($data,JSON_UNESCAPED_UNICODE));
    exit();
}
if(preg_match('/^addServerFlag(.*)/',$userInfo['step'], $match) and $text != $buttonValues['cancel'] && (kzmIsManager())) {
    $data = json_decode($match[1],true);
    $data['flag'] = $text;
    sendMessage("مرحله پنجم:

▪️لطفا آدرس پنل x-ui رو به صورت مثال زیر وارد کن:

❕https://yourdomain.com:54321
❕https://yourdomain.com:54321/path
❗️http://125.12.12.36:54321
❗️http://125.12.12.36:54321/path

اگر سرور مورد نظر با دامنه و ssl هست از مثال ( ❕) استفاده کنید
اگر سرور مورد نظر با ip و بدون ssl هست از مثال ( ❗️) استفاده کنید
⁮⁮ ⁮⁮ ⁮⁮ ⁮⁮
");
    setUser('addServerPanelUrl' . json_encode($data,JSON_UNESCAPED_UNICODE));
    exit();
}
if(preg_match('/^addServerPanelUrl(.*)/',$userInfo['step'],$match) and $text != $buttonValues['cancel'] && (kzmIsManager())) {
    $data = json_decode($match[1],true);
    $data['panel_url'] = $text;
    if($userInfo['temp'] == "addNewMarzbanPanel"){
        $data['panel_ip'] = "/empty";
        $data['sni'] = "/empty";
        $data['header_type'] = "/empty";
        $data['response_header'] = "/empty";
        $data['request_header'] = "/empty";
        $data['security'] = "/empty";
        $data['tls_setting'] = "/empty";
        
        setUser('addServerPanelUser' . json_encode($data, JSON_UNESCAPED_UNICODE));
        sendMessage( "مرحله ششم: 
    ▪️لطفا یوزر پنل را وارد کنید:");
    
        exit();
    }else{
        setUser('addServerIp' . json_encode($data,JSON_UNESCAPED_UNICODE));
        sendMessage( "🔅 لطفا ip یا دامنه تانل شده پنل را وارد کنید:
    
    نمونه: 
    91.257.142.14
    sub.domain.com
    ❗️در صورتی که میخواید چند دامنه یا ip کانفیگ بگیرید باید زیر هم بنویسید و برای ربات بفرستین:
        \n\n🔻برای خالی گذاشتن متن /empty را وارد کنید");
        exit();
    }
}
if(preg_match('/^addServerIp(.*)/',$userInfo['step'],$match) and $text != $buttonValues['cancel'] && (kzmIsManager())) {
    $data = json_decode($match[1],true);
    $data['panel_ip'] = $text;
    setUser('addServerSni' . json_encode($data, JSON_UNESCAPED_UNICODE));
    sendMessage( "🔅 لطفا sni پنل را وارد کنید\n\n🔻برای خالی گذاشتن متن /empty را وارد کنید");
    exit();
}
if(preg_match('/^addServerSni(.*)/',$userInfo['step'],$match) and $text != $buttonValues['cancel'] && (kzmIsManager())) {
    $data = json_decode($match[1],true);
    $data['sni'] = $text;
    setUser('addServerHeaderType' . json_encode($data, JSON_UNESCAPED_UNICODE));
    sendMessage( "🔅 اگر  از header type استفاده میکنید لطفا http را تایپ کنید:\n\n🔻برای خالی گذاشتن متن /empty را وارد کنید");
    exit();
}
if(preg_match('/^addServerHeaderType(.*)/',$userInfo['step'],$match) and $text != $buttonValues['cancel'] && (kzmIsManager())) {
    $data = json_decode($match[1],true);
    $data['header_type'] = $text;
    setUser('addServerRequestHeader' . json_encode($data, JSON_UNESCAPED_UNICODE));
    sendMessage( "🔅اگر از هدر استفاده میکنید لطفا آدرس رو به این صورت Host:test.com وارد کنید و به جای test.com آدرس دلخواه بزنید:\n\n🔻برای خالی گذاشتن متن /empty را وارد کنید");
    exit();
}
if(preg_match('/^addServerRequestHeader(.*)/',$userInfo['step'],$match) and $text != $buttonValues['cancel'] && (kzmIsManager())) {
    $data = json_decode($match[1],true);
    $data['request_header'] = $text;
    setUser('addServerResponseHeader' . json_encode($data, JSON_UNESCAPED_UNICODE));
    sendMessage( "🔅 لطفا response header پنل را وارد کنید\n\n🔻برای خالی گذاشتن متن /empty را وارد کنید");
    exit();
}
if(preg_match('/^addServerResponseHeader(.*)/',$userInfo['step'],$match) and $text != $buttonValues['cancel'] && (kzmIsManager())) {
    $data = json_decode($match[1],true);
    $data['response_header'] = $text;
    setUser('addServerSecurity' . json_encode($data, JSON_UNESCAPED_UNICODE));
    sendMessage( "🔅 لطفا security پنل را وارد کنید

⚠️ توجه: برای استفاده از tls یا xtls لطفا کلمه tls یا xtls رو تایپ کنید در غیر این صورت 👇
\n🔻برای خالی گذاشتن متن /empty را وارد کنید");
exit();
}
if(preg_match('/^addServerSecurity(.*)/',$userInfo['step'],$match) and $text != $buttonValues['cancel'] && (kzmIsManager())) {
    $data = json_decode($match[1],true);
    $data['security'] = $text;
    setUser('addServerTlsSetting' . json_encode($data, JSON_UNESCAPED_UNICODE));
    sendMessage("
    🔅 لطفا tls|xtls setting پنل را وارد کنید🔻برای خالی گذاشتن متن /empty را وارد کنید 

⚠️ لطفا تنظیمات سرتیفیکیت رو با دقت انجام بدید مثال:
▫️serverName: yourdomain
▫️certificateFile: /root/cert.crt
▫️keyFile: /root/private.key
\n
"
        .'<b>tls setting:</b> <code>{"serverName": "","certificates": [{"certificateFile": "","keyFile": ""}]}</code>' . "\n"
        .'<b>xtls setting:</b> <code>{"serverName": "","certificates": [{"certificateFile": "","keyFile": ""}],"alpn": []}</code>', null, "HTML");

    exit();
}
if(preg_match('/^addServerTlsSetting(.*)/',$userInfo['step'],$match) and $text != $buttonValues['cancel'] && (kzmIsManager())) {
    $data = json_decode($match[1],true);
    $data['tls_setting'] = $text;
    setUser('addServerPanelUser' . json_encode($data, JSON_UNESCAPED_UNICODE));
    sendMessage( "مرحله ششم: 
▪️لطفا یوزر پنل را وارد کنید:");

    exit();
}
if(preg_match('/^addServerPanelUser(.*)/',$userInfo['step'],$match) and $text != $buttonValues['cancel'] && (kzmIsManager())) {
    $data = json_decode($match[1],true);
    $data['panel_user'] = $text;
    setUser('addServerPanePassword' . json_encode($data, JSON_UNESCAPED_UNICODE));
    sendMessage( "مرحله هفتم: 
▪️لطفا پسورد پنل را وارد کنید:");
exit();
}
if(preg_match('/^addServerPanePassword(.*)/',$userInfo['step'],$match) and $text != $buttonValues['cancel'] && (kzmIsManager())){
    sendMessage("⏳ در حال ورود به اکانت ...");
    $data = json_decode($match[1],true);
    $title = $data['title'];
    $ucount = $data['ucount'];
    $remark = $data['remark'];
    $flag = $data['flag'];

    $panel_url = $data['panel_url'];
    $ip = $data['panel_ip']!="/empty"?$data['panel_ip']:"";
    $sni = $data['sni']!="/empty"?$data['sni']:"";
    $header_type = $data['header_type']!="/empty"?$data['header_type']:"none";
    $request_header = $data['request_header']!="/empty"?$data['request_header']:"";
    $response_header = $data['response_header']!="/empty"?$data['response_header']:"";
    $security = $data['security']!="/empty"?$data['security']:"none";
    $tlsSettings = $data['tls_setting']!="/empty"?$data['tls_setting']:"";
    $serverName = $data['panel_user'];
    $serverPass = $text;
    
    
    $loginResponse['success'] = false;
    if($userInfo['temp'] == "addNewMarzbanPanel"){
        $loginUrl = $panel_url .'/api/admin/token';
        $postFields = array(
            'username' => $serverName,
            'password' => $serverPass
        );
        
        $curl = curl_init();
        curl_setopt($curl, CURLOPT_URL, $loginUrl);
        curl_setopt($curl, CURLOPT_FOLLOWLOCATION, 1);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($curl, CURLOPT_POST, 1);
        curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($curl, CURLOPT_TIMEOUT, 10); 
        curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($postFields));
        curl_setopt($curl, CURLOPT_HTTPHEADER, array(
                'Content-Type: application/x-www-form-urlencoded',
                'accept: application/json'
            ));
        $response = json_decode(curl_exec($curl),true);
        
        if(curl_error($curl)){
            $loginResponse = ['success' => false, 'error'=>curl_error($curl)];
        }
        curl_close($curl);
    
        if(isset($response['access_token'])){
            $loginResponse['success'] = true;
        }
    }else{
        $loginUrl = $panel_url . '/login';
        $postFields = array(
            "username" => $serverName,
            "password" => $serverPass
            );
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $loginUrl);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, 1);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10); 
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postFields));
        $loginResponse = json_decode(curl_exec($ch),true);
        curl_close($ch);
        
    }
    if(!$loginResponse['success']){
        setUser('addServerPanelUser' . json_encode($data, JSON_UNESCAPED_UNICODE));
        sendMessage( "
⚠️ با خطا مواجه شدی ! 

برای رفع این مشکل روی لینک زیر بزن و ویس رو با دقت گوش کن 👇

⛔️🔗 https://t.me/wizwizch/186

مجدد نام کاربری پنل را وارد کنید:
⁮⁮ ⁮⁮
        ");
        exit();
    }
    $stmt = $connection->prepare("INSERT INTO `server_info` (`title`, `ucount`, `remark`, `flag`, `active`)
                                                    VALUES (?,?,?,?,1)");
    $stmt->bind_param("siss", $title, $ucount, $remark, $flag);
    $stmt->execute();
    $rowId = $stmt->insert_id;
    $stmt->close();

    $stmt = $connection->prepare("INSERT INTO `server_config` (`id`, `panel_url`, `ip`, `sni`, `header_type`, `request_header`, `response_header`, `security`, `tlsSettings`, `username`, `password`)
                                           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->bind_param("issssssssss", $rowId, $panel_url, $ip, $sni, $header_type, $request_header, $response_header, $security, $tlsSettings, $serverName, $serverPass);
    $stmt->execute();
    $rowId = $stmt->insert_id;
    $stmt->close();

    sendMessage(" تبریک ; سرورت رو ثبت کردی 🥹",$removeKeyboard);
    if($userInfo['temp'] == "addNewMarzbanPanel"){
        $stmt = $connection->prepare("UPDATE `server_config` SET `type` = 'marzban' WHERE `id`=?");
        $stmt->bind_param("i",$rowId);
        $stmt->execute();
        $stmt->close();
        
        $keys = getServerListKeys();
        sendMessage("☑️ مدیریت سرور ها",$keys);
    }else{
        sendMessage("
    
🔰 نکته مهم: ( پنل x-ui خود را به آخرین نسخه آپدیت کنید ) 

❤️ اگر از پنل سنایی استفاده میکنید لطفا نوع پنل را ( سنایی ) انتخاب کنید
🧡 اگر از پنل علیرضا استفاده میکنید لطفا نوع پنل را ( علیرضا ) انتخاب کنید
💚 اگر از پنل نیدوکا استفاده میکنید لطفا نوع پنل را ( ساده ) انتخاب کنید 
💙 اگر از پنل چینی استفاده میکنید لطفا نوع پنل را ( ساده ) انتخاب کنید 
⁮⁮ ⁮⁮ ⁮⁮ ⁮⁮
📣 حتما نوع پنل را انتخاب کنید وگرنه براتون مشکل ساز میشه !
⁮⁮ ⁮⁮ ⁮⁮ ⁮⁮
    ",json_encode(['inline_keyboard'=>[
            [['text'=>"ساده",'callback_data'=>"chhangeServerTypenormal_" . $rowId],['text'=>"سنایی",'callback_data'=>"chhangeServerTypesanaei_" . $rowId]],
            [['text'=>"علیرضا",'callback_data'=>"chhangeServerTypealireza_" . $rowId]]
            ]]));
    }
    setUser();
    exit();
}
if(preg_match('/^changesServerLoginInfo(\d+)/',$data,$match) && (kzmIsManager())) {
    delMessage();
    setUser($data);
    sendMessage( "▪️لطفا آدرس پنل را وارد کنید:",$cancelKey);
}
if(preg_match('/^changesServerLoginInfo(\d+)/',$userInfo['step'],$match) && $text != $buttonValues['cancel'] && (kzmIsManager())) {
    $data = array();
    $data['rowId'] = $match[1];
    $data['panel_url'] = $text;
    setUser('editServerPaneUser' . json_encode($data, JSON_UNESCAPED_UNICODE));
    sendMessage( "▪️لطفا یوزر پنل را وارد کنید:",$cancelKey);
    exit();
}
if(preg_match('/^editServerPaneUser(.*)/',$userInfo['step'],$match) && $text != $buttonValues['cancel'] && (kzmIsManager())) {
    $data = json_decode($match[1],true);
    $data['panel_user'] = $text;
    setUser('editServerPanePassword' . json_encode($data, JSON_UNESCAPED_UNICODE));
    sendMessage( "▪️لطفا پسورد پنل را وارد کنید:");
    exit();
}
if(preg_match('/^editServerPanePassword(.*)/',$userInfo['step'],$match) and $text != $buttonValues['cancel'] && (kzmIsManager())){
    sendMessage("⏳ در حال ورود به اکانت ...");
    $data = json_decode($match[1],true);

    $rowId = $data['rowId'];
    $panel_url = $data['panel_url'];
    $serverName = $data['panel_user'];
    $serverPass = $text;
    
    
    $stmt = $connection->prepare("SELECT * FROM `server_config` WHERE `id` = ?");
    $stmt->bind_param('i', $rowId);
    $stmt->execute();
    $serverInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $serverType = $serverInfo['type'];
    $loginResponse['success'] = false;
    
    if($serverType == "marzban"){
        $loginUrl = $panel_url .'/api/admin/token';
        $postFields = array(
            'username' => $serverName,
            'password' => $serverPass
        );
        
        $curl = curl_init();
        curl_setopt($curl, CURLOPT_URL, $loginUrl);
        curl_setopt($curl, CURLOPT_FOLLOWLOCATION, 1);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($curl, CURLOPT_POST, 1);
        curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($curl, CURLOPT_TIMEOUT, 10); 
        curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($postFields));
        curl_setopt($curl, CURLOPT_HTTPHEADER, array(
                'Content-Type: application/x-www-form-urlencoded',
                'accept: application/json'
            ));
        $response = json_decode(curl_exec($curl),true);
        
        if(curl_error($curl)){
            $loginResponse = ['success' => false, 'error'=>curl_error($curl)];
        }
        curl_close($curl);
    
        if(isset($response['access_token'])){
            $loginResponse['success'] = true;
        }
    }else{
        $loginUrl = $panel_url . '/login';
        $postFields = array(
            "username" => $serverName,
            "password" => $serverPass
            );
    
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $loginUrl);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, 1);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10); 
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postFields));
        $loginResponse = json_decode(curl_exec($ch),true);
        curl_close($ch);
    }
    
    if(!$loginResponse['success']) sendMessage( "اطلاعاتی که وارد کردی اشتباهه 😂");
    else{
        $stmt = $connection->prepare("UPDATE `server_config` SET `panel_url` = ?, `username` = ?, `password` = ? WHERE `id` = ?");
        $stmt->bind_param("sssi", $panel_url, $serverName, $serverPass, $rowId);
        $stmt->execute();
        $stmt->close();
        
        sendMessage("اطلاعات ورود سرور با موفقیت عوض شد",$removeKeyboard);
    }
    $keys = getServerConfigKeys($rowId);
    sendMessage('☑️ مدیریت سرور ها:',$keys);
    setUser();
}
if(preg_match('/^wizwizdeleteserver(\d+)/',$data,$match) and (kzmIsManager())){
    editText($message_id,"از حذف سرور مطمئنی؟",json_encode(['inline_keyboard'=>[
        [['text'=>"بله",'callback_data'=>"yesDeleteServer" . $match[1]],['text'=>"نخير",'callback_data'=>"showServerSettings" . $match[1] . "_0"]]
        ]]));
}
if(preg_match('/^yesDeleteServer(\d+)/',$data,$match) && (kzmIsManager())){
    $stmt = $connection->prepare("DELETE FROM `server_info` WHERE `id`=?");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $stmt->close();
    
    $stmt = $connection->prepare("DELETE FROM `server_config` WHERE `id`=?");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $stmt->close();

    alert("🙂 سرور رو چرا حذف کردی اخه ...");
    

    $keys = getServerListKeys();
    if($keys == null) editText($message_id,"موردی یافت نشد");
    else editText($message_id,"☑️ مدیریت سرور ها:",$keys);
}
if(preg_match('/^editServer(\D+)(\d+)/',$data,$match) && $text != $buttonValues['cancel'] && (kzmIsManager())){
    switch($match[1]){
        case "Name":
            $txt ="اسم";
            break;
        case "Max":
            $txt = "ظرفیت";
            break; 
        case "Remark":
            $txt ="ریمارک";
            break;
        case "Flag":
            $txt = "پرچم"; 
            break;
        default:
            $txt = str_replace("_", " ", $match[1]);
            $end = "برای خالی کردن متن /empty را وارد کنید";
            break;
    }
    delMessage();
    sendMessage("🔘|لطفا " . $txt . " جدید را وارد کنید" . $end,$cancelKey);
    setUser($data);
    exit();
}
if(preg_match('/^editServer(\D+)(\d+)/',$userInfo['step'],$match) && $text != $buttonValues['cancel'] && (kzmIsManager())){
    switch($match[1]){
        case "Name":
            $sql = "UPDATE `server_info` SET `title`";
            break;
        case "Flag":
            $sql = "UPDATE `server_info` SET `flag`";
            break;
        case "Remark":
            $sql = "UPDATE `server_info` SET `remark`";
            break;
        case "Max":
            $sql = "UPDATE `server_info` SET `ucount`";
            break;
    }
    
    if($text == "/empty"){
        $stmt = $connection->prepare("$sql IS NULL WHERE `id`=?");
        $stmt->bind_param("i", $match[2]);
        $stmt->execute();
        $stmt->close();
    }else{
        $stmt = $connection->prepare("$sql=? WHERE `id`=?");
        $stmt->bind_param("si",$text, $match[2]);
        $stmt->execute();
        $stmt->close();
    }
    
    sendMessage($mainValues['saved_successfuly'],$removeKeyboard);
    setUser();
    
    $keys = getServerConfigKeys($match[2]);
    sendMessage("مدیریت سرور $cname",$keys);
    exit();
}
if(preg_match('/^editsServer(\D+)(\d+)/',$data,$match) && $text != $buttonValues['cancel'] && (kzmIsManager())){
    $txt = str_replace("_", " ", $match[1]);
    delMessage();
    sendMessage("🔘|لطفا " . $txt . " جدید را وارد کنید\nبرای خالی کردن متن /empty را وارد کنید",$cancelKey);
    setUser($data);
    exit();
}
if(preg_match('/^editsServer(\D+)(\d+)/',$userInfo['step'],$match) && $text != $buttonValues['cancel'] && (kzmIsManager())){
    if($text == "/empty"){
        if($match[1] == "sni") $stmt = $connection->prepare("UPDATE `server_config` SET `sni` = '' WHERE `id`=?");
        elseif($match[1] == "header_type") $stmt = $connection->prepare("UPDATE `server_config` SET `header_type` = 'none' WHERE `id`=?");
        elseif($match[1] == "request_header") $stmt = $connection->prepare("UPDATE `server_config` SET `request_header` = '' WHERE `id`=?");
        elseif($match[1] == "response_header") $stmt = $connection->prepare("UPDATE `server_config` SET `response_header` = '' WHERE `id`=?");
        elseif($match[1] == "security") $stmt = $connection->prepare("UPDATE `server_config` SET `security` = 'none' WHERE `id`=?");
        elseif($match[1] == "tlsSettings") $stmt = $connection->prepare("UPDATE `server_config` SET `tlsSettings` = '' WHERE `id`=?");

        $stmt->bind_param("i", $match[2]);
    }else{
        if($match[1] == "sni") $stmt = $connection->prepare("UPDATE `server_config` SET `sni`=? WHERE `id`=?");
        elseif($match[1] == "header_type"){
            if($text != "http" && $text != "none"){
                sendMessage("برای نوع header type فقط none و یا http مجاز است");
                exit();
            }else $stmt = $connection->prepare("UPDATE `server_config` SET `header_type`=? WHERE `id`=?");
        }
        elseif($match[1] == "request_header") $stmt = $connection->prepare("UPDATE `server_config` SET `request_header`=? WHERE `id`=?");
        elseif($match[1] == "response_header") $stmt = $connection->prepare("UPDATE `server_config` SET `response_header`=? WHERE `id`=?");
        elseif($match[1] == "security"){
            if($text != "tls" && $text != "none" && $text != "xtls"){
                sendMessage("برای نوع security فقط tls یا xtls و یا هم none مجاز است");
                exit();
            }else $stmt = $connection->prepare("UPDATE `server_config` SET `security`=? WHERE `id`=?");
        }
        elseif($match[1] == "tlsSettings") $stmt = $connection->prepare("UPDATE `server_config` SET `tlsSettings`=? WHERE `id`=?");
        $stmt->bind_param("si",$text, $match[2]);
    }
    $stmt->execute();
    $stmt->close();
    
    sendMessage($mainValues['saved_successfuly'],$removeKeyboard);
    setUser();
    
    $keys = getServerConfigKeys($match[2]);
    sendMessage("مدیریت سرور $cname",$keys);
    exit();
}
if(preg_match('/^editServer(\D+)(\d+)/',$data,$match) && $text != $buttonValues['cancel'] && (kzmIsManager())){
    switch($match[1]){
        case "Name":
            $txt ="اسم";
            break;
        case "Max":
            $txt = "ظرفیت";
            break;
        case "Remark":
            $txt ="ریمارک";
            break;
        case "Flag":
            $txt = "پرچم";
            break;
    }
    delMessage();
    sendMessage("🔘|لطفا " . $txt . " جدید را وارد کنید",$cancelKey);
    setUser($data);
}
if(preg_match('/^editServer(\D+)(\d+)/',$userInfo['step'],$match) && $text != $buttonValues['cancel'] && (kzmIsManager())){
    switch($match[1]){
        case "Name":
            $stmt = $connection->prepare("UPDATE `server_info` SET `title`=? WHERE `id`=?");
            break;
        case "Max":
            $stmt = $connection->prepare("UPDATE `server_info` SET `ucount`=? WHERE `id`=?");
            break;
        case "Remark":
            $stmt = $connection->prepare("UPDATE `server_info` SET `remark`=? WHERE `id`=?");
            break;
        case "Flag":
            $stmt = $connection->prepare("UPDATE `server_info` SET `flag`=? WHERE `id`=?");
            break;
    }
    
    $stmt->bind_param("si",$text, $match[2]);
    $stmt->execute();
    $stmt->close();
    
    sendMessage($mainValues['saved_successfuly'],$removeKeyboard);
    setUser();
    
    $keys = getServerConfigKeys($match[2]);
    sendMessage("مدیریت سرور $cname",$keys);
}
if($data=="discount_codes" && (kzmIsManager())){
    editText($message_id,"مدیریت کد های تخفیف",getDiscountCodeKeys());
}
if($data=="addDiscountCode" && (kzmIsManager())){
    delMessage();
    sendMessage("🔘|لطفا مقدار تخفیف را وارد کنید\nبرای درصد علامت % را در کنار عدد وارد کنید در غیر آن مقدار تخفیف به تومان محاسبه میشود",$cancelKey);
    setUser($data);
}
if($userInfo['step'] == "addDiscountCode" && $text != $buttonValues['cancel'] && (kzmIsManager())){
    $dInfo = array();
    $dInfo['type'] = 'amount';
    if(strstr($text, "%")) $dInfo['type'] = 'percent';
    $text = trim(str_replace("%", "", $text));
    if(is_numeric($text)){
        $dInfo['amount'] = $text;
        setUser("addDiscountDate" . json_encode($dInfo,JSON_UNESCAPED_UNICODE));
        sendMessage("🔘|لطفا مدت زمان این تخفیف را به روز وارد کنید\nبرای نامحدود بودن 0 وارد کنید");
    }else sendMessage("🔘|لطفا فقط عدد و یا درصد بفرستید");
}
if(preg_match('/^addDiscountDate(.*)/',$userInfo['step'],$match) && $text != $buttonValues['cancel'] && (kzmIsManager())){
    if(is_numeric($text)){
        $dInfo = json_decode($match[1],true);
        $dInfo['date'] = $text != 0?time() + ($text * 24 * 60 * 60):0;
        
        setUser("addDiscountCount" . json_encode($dInfo,JSON_UNESCAPED_UNICODE));
        sendMessage("🔘|لطفا تعداد استفاده این تخفیف را وارد کنید\nبرای نامحدود بودن 0 وارد کنید");
    }else sendMessage("🔘|لطفا فقط عدد بفرستید");
}
if(preg_match('/^addDiscountCount(.*)/',$userInfo['step'],$match) && $text != $buttonValues['cancel'] && (kzmIsManager())){
    if(is_numeric($text)){ 
        $dInfo = json_decode($match[1],true);
        $dInfo['count'] = $text>0?$text:-1;
        
        setUser('addDiscountCanUse' . json_encode($dInfo,JSON_UNESCAPED_UNICODE));
        sendMessage("لطفا تعداد استفاده هر یوزر را وارد کنید");
    }else sendMessage("🔘|لطفا فقط عدد بفرستید");
}
if(preg_match('/^addDiscountCanUse(.*)/',$userInfo['step'],$match) && $text != $buttonValues['cancel'] && (kzmIsManager())){
    if(is_numeric($text)){ 
        $dInfo = json_decode($match[1],true);
        $dInfo['can_use'] = $text>0?$text:-1;
         
        $hashId = RandomString();
        
        $stmt = $connection->prepare("INSERT INTO `discounts` (`hash_id`, `type`, `amount`, `expire_date`, `expire_count`, `can_use`)
                                        VALUES (?,?,?,?,?,?)");
        $stmt->bind_param("ssiiii", $hashId, $dInfo['type'], $dInfo['amount'], $dInfo['date'], $dInfo['count'], $dInfo['can_use']);
        $stmt->execute();
        $stmt->close();
        sendMessage("کد تخفیف جدید (<code>$hashId</code>) با موفقیت ساخته شد",$removeKeyboard,"HTML");
        setUser();
        sendMessage("مدیریت کد های تخفیف",getDiscountCodeKeys());
    }else sendMessage("🔘|لطفا فقط عدد بفرستید");
}
if(preg_match('/^delDiscount(\d+)/',$data,$match) && (kzmIsManager())){
    $stmt = $connection->prepare("DELETE FROM `discounts` WHERE `id` = ?");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $stmt->close();
    
    alert("کد تخفیف مورد نظر با موفقیت حذف شد");
    editText($message_id,"مدیریت کد های تخفیف",getDiscountCodeKeys());
}
if(preg_match('/^copyHash(.*)/',$data,$match) && (kzmIsManager())){
    sendMessage("<code>" . $match[1] . "</code>",null,"HTML");
}
if($data == "managePanel" and ((kzmIsManager()))){
    
    setUser();
    $msg = "ادمین عزیز لطفا مراقب تنظیمات حساس و سرور ها باش !
———————————————————————————————
🚪 /start";
    editText($message_id, $msg, getAdminKeys());
}
if($data == 'reciveApplications') {
    $stmt = $connection->prepare("SELECT * FROM `needed_sofwares` WHERE `status`=1");
    $stmt->execute();
    $respd= $stmt->get_result();
    $stmt->close();

    $keyboard = []; 
    while($file =  $respd->fetch_assoc()){ 
        $link = $file['link'];
        $title = $file['title'];
        $keyboard[] = ['text' => "$title", 'url' => $link];
    }
    $keyboard[] = ['text'=>$buttonValues['back_to_main'],'callback_data'=>"mainMenu"];
    $keyboard = array_chunk($keyboard,1); 
    editText($message_id, "1. سیستم عامل خود را از بین برنامه های پایین انتخاب کنید .
2. بعد از دانلود و نصب برنامه لینک 🌐 subscription خود را کپی کنید (یک بار روی لینک کلیک کنید کپی میشه ) .
3. وارد برنامه Happ Proxy شوید روی به علامت اضافه ➕ بالای تصویر و سپس گزینه دوم کلیک کنید .
4. چندین سرور وارد برنامه میشن طلایی، ترکیه، انگستان و... یک بار روی سرور مورد نظر کلیک کنید و سپس دکمه روشن شدن وی پی ان رو بزنید.

نکته : اگر اشتراک ها وارد نشدن تمام وی پی ان های روی دستگاهتون رو خاموش و مجدد تلاش کنید ، اگر باز هم نشد اینترنتتون رو تغییر بدید و درنهایت اگر موفق نشدید به آیدی پشتیبان پیام بدید .

کانال آموزش تصویری و فایل نصبی برنامه ها : 👇🏻

➡️ @v2rayngtelteach ⬅️", json_encode(['inline_keyboard'=>$keyboard]));
}
if ($text == $buttonValues['cancel']) {
    setUser();
    $stmt = $connection->prepare("DELETE FROM `server_plans` WHERE `active`=0");
    $stmt->execute();
    $stmt->close();

    sendMessage($mainValues['waiting_message'], $removeKeyboard);
    sendMessage($mainValues['reached_main_menu'],getMainKeys());
}
?>
