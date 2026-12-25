<?php
/** MIDGARD — USD-priced digital products. No account credentials collected. */
if (!defined('KZM_WEBHOOK_ENTRY')) exit;

function kzmDigitalCategories(): array {
    return [
        'chatgpt'=>'🤖 ChatGPT | چت جی‌پی‌تی',
        'gemini'=>'✨ Gemini | جمینای',
        'cursor'=>'💻 Cursor | کرسر',
        'claude'=>'🟠 Claude | کلاد',
        'grok'=>'⚡ Grok | گراک',
        'perplexity'=>'🔎 Perplexity | پرپلکسیتی',
        'kiro'=>'🌀 Kiro | کایرو',
        'opencode'=>'⌨️ OpenCode | اوپن کد',
        'muse'=>'🎨 Muse | میوز',
        'premium'=>'💎 Telegram Premium',
        'stars'=>'⭐ Telegram Stars',
        'spotify'=>'🎵 Spotify | اسپاتیفای',
        'applemusic'=>'🍎 Apple Music | اپل موزیک',
        'youtubemusic'=>'▶️ YouTube Music | یوتیوب موزیک',
        'soundcloud'=>'☁️ SoundCloud | ساوندکلاد',
        'tidal'=>'🎧 TIDAL | تایدال',
        'googlevoice'=>'🇺🇸 Google Voice | شماره آمریکا',
    ];
}
function kzmDigitalExec(string $sql,string $types='',...$args): int {
    $s=kzmSql($sql,$types,...$args);
    try{return $s->affected_rows;}finally{$s->close();}
}
function kzmDigitalSchemaReady(): bool {
    $rows=kzmRRows("SELECT ENGINE AS e, TABLE_NAME AS n FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('kzm_digital_config','kzm_digital_plans','kzm_digital_orders')");
    if(count($rows)!==3)return false;
    foreach($rows as $r)if(strtoupper((string)$r['e'])!=='INNODB')return false;
    return (bool)kzmRRows('SELECT id FROM kzm_digital_config WHERE id=1');
}
function kzmDigitalEnsureSchema(): void {
    global $connection;
    if(!kzmIsManager())throw new DomainException('فقط مدیر می‌تواند فروشگاه را راه‌اندازی کند.');
    kzmRequirePaymentSchema(); kzmRRequireSchema(); kzmReferralEnsureSchema(); kzmEnsureReceiptTime();
    if(kzmDigitalSchemaReady())return;
    kzmSchemaWithLock('digital_store_v1',function()use($connection){
        $ddls=[
            "CREATE TABLE IF NOT EXISTS kzm_digital_config (
                id TINYINT PRIMARY KEY, source VARCHAR(16) NOT NULL DEFAULT 'manual',
                api_key VARCHAR(255) NOT NULL DEFAULT '',
                rate INT UNSIGNED NOT NULL DEFAULT 0, rate_source VARCHAR(16) NOT NULL DEFAULT '',
                checked_at BIGINT UNSIGNED NOT NULL DEFAULT 0, source_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
                last_attempt BIGINT UNSIGNED NOT NULL DEFAULT 0, last_status VARCHAR(24) NOT NULL DEFAULT 'not_configured'
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS kzm_digital_plans (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, category VARCHAR(20) NOT NULL,
                title VARCHAR(100) NOT NULL, usd_cents INT UNSIGNED NOT NULL,
                active TINYINT NOT NULL DEFAULT 1, revision INT UNSIGNED NOT NULL DEFAULT 1,
                KEY category_active (category,active,id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS kzm_digital_orders (
                pay_id INT PRIMARY KEY, update_id BIGINT UNSIGNED NOT NULL UNIQUE,
                catalog_id INT UNSIGNED NOT NULL, category VARCHAR(20) NOT NULL,
                title VARCHAR(100) NOT NULL, usd_cents INT UNSIGNED NOT NULL,
                usd_rate INT UNSIGNED NOT NULL, rate_source VARCHAR(16) NOT NULL,
                initial_net INT UNSIGNED NOT NULL, expires_at BIGINT UNSIGNED NOT NULL,
                card_issued_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
                status VARCHAR(24) NOT NULL DEFAULT 'awaiting_payment',
                receipt_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL UNIQUE,
                paid_at DATETIME NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY order_status (status,pay_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        ];
        foreach($ddls as $ddl)if(!$connection->query($ddl))throw new RuntimeException('Digital schema initialization failed');
        $connection->query("INSERT IGNORE INTO kzm_digital_config(id) VALUES(1)");
        if(!kzmDigitalSchemaReady())throw new RuntimeException('Digital schema is not transactional');
    });
}
function kzmDigitalConfig(bool $lock=false): array {
    $r=kzmRRows('SELECT * FROM kzm_digital_config WHERE id=1'.($lock?' FOR UPDATE':''));
    if(count($r)!==1)throw new RuntimeException('Digital rate configuration missing');
    return $r[0];
}
function kzmDigitalMode(): string {return (string)($GLOBALS['botState']['digitalStoreEnabled']??'off');}
function kzmDigitalEnabled(): bool {
    $mode=kzmDigitalMode();
    return ($mode==='on'||($mode==='test'&&kzmIsManager()))&&($GLOBALS['botState']['sellState']??'')==='on';
}
function kzmDigitalVisible(): bool {return kzmIsManager()||kzmDigitalMode()==='on';}
function kzmDigitalRequireSale(): void {
    if(!kzmDigitalEnabled())throw new DomainException('فروش خدمات دلاری فعلاً غیرفعال است.');
    $b=$GLOBALS['botState'];
    if(($b['walletState']??'')!=='on'&&($b['cartToCartState']??'')!=='on')throw new DomainException('روش پرداخت فعالی وجود ندارد.');
}
function kzmDigitalDigits(string $s): string {
    return strtr(trim($s),['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9','٫'=>'.']);
}
function kzmDigitalCents(string $s): ?int {
    $s=kzmDigitalDigits($s);
    if(!preg_match('/^([0-9]{1,5})(?:\.([0-9]{1,2}))?$/D',$s,$m))return null;
    $c=(int)$m[1]*100+(int)str_pad($m[2]??'',2,'0');
    return $c>=1&&$c<=1000000?$c:null;
}
function kzmDigitalUSD(int $c): string {return '$'.intdiv($c,100).'.'.str_pad((string)($c%100),2,'0',STR_PAD_LEFT);}
function kzmDigitalGross(int $c,int $rate): int {
    if($c<1||$c>1000000||$rate<1000||$rate>100000000)throw new DomainException('قیمت یا نرخ دلار معتبر نیست.');
    // Integer cents -> toman, rounded up by less than 1 toman; no float currency math.
    $gross=intdiv($c*$rate+99,100);
    if($gross>1000000000)throw new DomainException('مبلغ این پلن از سقف فاکتور بیشتر است.');
    return $gross;
}
function kzmDigitalRateValid(array $cfg,?int $now=null): bool {
    $now=$now??time();$rate=(int)$cfg['rate'];$at=(int)$cfg['checked_at'];$origin=(int)$cfg['source_at'];
    if($rate<1000||$rate>100000000||$at<=0||$at>$now+60||$cfg['source']!==$cfg['rate_source'])return false;
    if($cfg['source']==='manual')return $now-$at<=86400;
    if(!in_array($cfg['source'],['navasan','nobitex'],true)||$now-$at>1800)return false;
    return $origin>0&&$origin<=$now+60&&$now-$origin<=7200;
}
function kzmDigitalSourceLabel(string $source): string {
    return ['manual'=>'دستی (تومان)','navasan'=>'نوسان — دلار تهران فروش','nobitex'=>'نوبیتکس — معادل تتر (تقریبی)'][$source]??'نامشخص';
}
function kzmDigitalRateText(array $cfg): string {
    $at=(int)$cfg['checked_at'];
    $when=$at>0?(new DateTimeImmutable('@'.$at))->setTimezone(new DateTimeZone('Asia/Tehran'))->format('Y/m/d H:i'):'—';
    return 'منبع: '.kzmDigitalSourceLabel($cfg['source'])."\n".
        'آخرین نرخ ذخیره‌شده: '.((int)$cfg['rate']>0?kzmRMoney($cfg['rate']):'—')."\n".
        'آخرین دریافت: '.$when."\n".
        'وضعیت: '.(kzmDigitalRateValid($cfg)?'🟢 معتبر':'🔴 نامعتبر یا منقضی').
        ' | '.(['ok'=>'دریافت موفق','failed'=>'خطای دریافت','not_configured'=>'تنظیم نشده','waiting'=>'منتظر دریافت'][$cfg['last_status']]??'—');
}
function kzmDigitalFetchJson(string $url): array {
    // All endpoints are fixed HTTPS URLs. Never follow redirects or output an API key.
    $ch=curl_init($url);
    if(!$ch)throw new RuntimeException('Rate transport initialization failed');
    try{
        curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>6,CURLOPT_SSL_VERIFYPEER=>true,
            CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER=>['Accept: application/json'],CURLOPT_USERAGENT=>'MIDGARD/1.0']);
        $body=curl_exec($ch);
        if(!is_string($body)||strlen($body)>1000000||curl_getinfo($ch,CURLINFO_RESPONSE_CODE)!==200)
            throw new RuntimeException('Rate provider unavailable');
        $json=json_decode($body,true,512,JSON_THROW_ON_ERROR);
        if(!is_array($json))throw new RuntimeException('Invalid rate response');
        return $json;
    }finally{curl_close($ch);}
}
function kzmDigitalParseRate(string $source,array $json,int $now): array {
    if($source==='navasan'){
        $item=$json['usd_sell']??null;
        $value=(string)($item['value']??'');
        $at=filter_var($item['timestamp']??null,FILTER_VALIDATE_INT);
        // Navasan USD sell is quoted in toman, NOT rial.
        if(!preg_match('/^[0-9]{4,9}$/D',$value)||$at===false||$at<=$now-7200||$at>$now+60)
            throw new RuntimeException('Navasan quote invalid or stale');
        $rate=(int)$value;
    }elseif($source==='nobitex'){
        $item=$json['stats']['usdt-rls']??[];
        $value=(string)($item['bestSell']??'');
        if(($json['status']??'')!=='ok'||($item['isClosed']??true)!==false||!preg_match('/^[0-9]{5,10}(?:\.[0-9]{1,16})?$/D',$value))
            throw new RuntimeException('Nobitex quote unavailable');
        // USDT ask in rial, convert to toman (round up).
        $parts=explode('.',$value,2);
        $whole=(int)$parts[0];$rate=intdiv($whole+9,10);
        if($whole%10===0&&isset($parts[1])&&trim($parts[1],'0')!=='')$rate++;
        $at=$now;
    }else throw new RuntimeException('Unknown provider');
    if($rate<1000||$rate>100000000)throw new RuntimeException('Rate outside safe limits');
    return [$rate,$at];
}
function kzmDigitalRateLock(): string {return 'kzm_fx_'.substr(hash('sha256',(string)($GLOBALS['dbName']??'')),0,48);}
function kzmDigitalRefresh(bool $force=false): bool {
    if(!kzmDigitalSchemaReady())return false;
    $lock=kzmDigitalRateLock();
    if((int)(kzmRRows('SELECT GET_LOCK(?,0) AS ok','s',$lock)[0]['ok']??0)!==1)return false;
    try{
        $cfg=kzmDigitalConfig();$source=$cfg['source'];$now=time();
        if(!in_array($source,['navasan','nobitex'],true)||(!$force&&$now-(int)$cfg['last_attempt']<600))return false;
        // Reserve the attempt inside the named lock, even on provider failure.
        kzmDigitalExec("UPDATE kzm_digital_config SET last_attempt=?,last_status='waiting' WHERE id=1",'i',$now);
        try{
            if($source==='navasan'){
                if($cfg['api_key']==='')throw new RuntimeException('Missing rate API key');
                $url='https://api.navasan.tech/latest/?item=usd_sell&api_key='.rawurlencode($cfg['api_key']);
            }else $url='https://apiv2.nobitex.ir/market/stats?srcCurrency=usdt&dstCurrency=rls';
            $json=kzmDigitalFetchJson($url);
            [$rate,$at]=kzmDigitalParseRate($source,$json,time());
            // A manager may change the source or API key during network I/O.
            $n=kzmDigitalExec("UPDATE kzm_digital_config SET rate=?,rate_source=?,checked_at=?,source_at=?,last_status='ok'
                WHERE id=1 AND source=? AND last_attempt=? AND api_key=?",'isiisis',$rate,$source,time(),$at,$source,$now,$cfg['api_key']);
            return $n===1;
        }catch(Throwable $e){
            kzmDigitalExec("UPDATE kzm_digital_config SET last_status='failed' WHERE id=1 AND source=? AND last_attempt=? AND api_key=?",'sis',$source,$now,$cfg['api_key']);
            error_log('KZM digital rate refresh failed: '.$source);return false;
        }
    }finally{kzmRRows('SELECT RELEASE_LOCK(?) AS released','s',$lock);}
}
function kzmDigitalCron(): void {
    // Existing authenticated minute worker calls this; at most one poll per ten minutes.
    if(kzmDigitalMode()==='off')return;
    try{kzmDigitalRefresh();}catch(Throwable $e){error_log('KZM digital rate worker failed: '.get_class($e));}
}
function kzmDigitalKey(string $label,string $data,string $style='primary'): array {
    return [['text'=>$label,'callback_data'=>'kd:'.$data,'style'=>$style]];
}
function kzmDigitalKeys(array $rows): string {return kzmStyleReplyMarkup(['inline_keyboard'=>$rows]);}
function kzmDigitalMainBack(): array {return [['text'=>'🔙 بازگشت','callback_data'=>'mainMenu','style'=>'danger']];}
function kzmDigitalShow(string $message,array $rows,bool $edit=true): void {
    // Same customer balance presentation as the existing Apple store.
    kzmAppleShow($message,$rows,$edit);
}
function kzmDigitalSupportKey(): array {
    return [['text'=>'💬 ورود به پیوی ادمین','url'=>'https://t.me/Configsupporter','style'=>'success']];
}
function kzmDigitalCategory(string $cat): string {
    $map=kzmDigitalCategories();
    if(!isset($map[$cat]))throw new DomainException('دسته‌بندی معتبر نیست.');
    return $map[$cat];
}
function kzmDigitalGroups(): array {
    return [
        'ai'=>['chatgpt','gemini','cursor','claude','grok','perplexity','kiro','opencode','muse'],
        'music'=>['spotify','applemusic','youtubemusic','soundcloud','tidal'],
        'virtual'=>['googlevoice'],
    ];
}
function kzmDigitalGroupMenu(string $group): void {
    $groups=kzmDigitalGroups();
    $titles=['ai'=>'🤖 خرید اکانت هوش مصنوعی','music'=>'🎵 خرید اکانت موزیک','virtual'=>'📱 شماره مجازی'];
    if(!isset($groups[$group]))throw new DomainException('دسته‌بندی معتبر نیست.');
    $rows=[];
    foreach($groups[$group] as $cat)$rows[]=kzmDigitalKey(kzmDigitalCategory($cat),'cat:'.$cat);
    $rows[]=kzmDigitalKey('🧾 سوابق خرید خدمات دلاری','orders');
    $rows[]=kzmDigitalMainBack();
    kzmDigitalShow($titles[$group],$rows);
}
function kzmDigitalCategoryBack(string $cat): array {
    foreach(kzmDigitalGroups() as $group=>$cats)
        if(in_array($cat,$cats,true))return kzmDigitalKey('🔙 بازگشت',$group,'danger');
    return kzmDigitalMainBack();
}
function kzmDigitalNav(string $prefix,int $page,bool $more): array {
    $nav=[];if($page>0)$nav[]=['text'=>'◀','callback_data'=>'kd:'.$prefix.':'.($page-1)];
    if($more)$nav[]=['text'=>'▶','callback_data'=>'kd:'.$prefix.':'.($page+1)];
    return $nav;
}
function kzmDigitalList(string $cat,int $page=0,bool $admin=false): void {
    $title=kzmDigitalCategory($cat);$cfg=kzmDigitalConfig();$rows=[];
    $page=max(0,min(1000,$page));$offset=$page*12;
    $plans=kzmRRows('SELECT * FROM kzm_digital_plans WHERE category=? '.($admin?'':'AND active=1 ').'ORDER BY id LIMIT 13 OFFSET ?','si',$cat,$offset);
    $valid=kzmDigitalRateValid($cfg);
    foreach(array_slice($plans,0,12) as $p){
        $label=$p['title'];$price='نامشخص';
        if($valid){try{$price=number_format(kzmDigitalGross((int)$p['usd_cents'],(int)$cfg['rate'])).'T';}catch(DomainException $e){}}
        if($admin){
            $rows[]=kzmDigitalKey(((int)$p['active']===1?'🟢 ':'🔴 ').$label.' — '.kzmDigitalUSD((int)$p['usd_cents']),'plan:'.$p['id']);
        }elseif($valid&&$price!=='نامشخص'&&kzmDigitalEnabled()){
            $rows[]=kzmDigitalKey(explode(' ',$title,2)[0].' '.$label.' — '.$price,'buy:'.$p['id'].':'.$p['revision']);
        }
    }
    $nav=kzmDigitalNav(($admin?'acat:':'cat:').$cat,$page,count($plans)>12);
    if($nav)$rows[]=$nav;
    if($admin){
        $rows[]=kzmDigitalKey('➕ افزودن پلن دلاری','add:'.$cat,'success');
        $rows[]=kzmDigitalKey('🔙 مدیریت خدمات دلاری','admin','danger');
        $message=$title."\nپلن‌ها (قیمت دلاری فروش)";
    }else{
        $rows[]=kzmDigitalKey('🧾 سوابق خرید','orders');
        $rows[]=kzmDigitalCategoryBack($cat);
        $message=$title;
        if(!kzmDigitalEnabled())$message.="\n\nفروش فعلاً غیرفعال است.";
        elseif(!$valid)$message.="\n\nنرخ معتبر در دسترس نیست؛ لطفاً بعداً دوباره تلاش کنید.";
        elseif(!$plans)$message.="\n\nفعلاً پلن فعالی وجود ندارد.";
        else $message.="\n\nقیمت‌ها به تومان است.";
    }
    kzmDigitalShow($message,$rows);
}
function kzmDigitalPlan(int $id,bool $lock=false): array {
    $r=kzmRRows('SELECT * FROM kzm_digital_plans WHERE id=?'.($lock?' FOR UPDATE':''),'i',$id);
    if(count($r)!==1)throw new DomainException('پلن موجود نیست.');
    return $r[0];
}
function kzmDigitalPlanAdmin(int $id): void {
    $p=kzmDigitalPlan($id);
    kzmDigitalShow(kzmDigitalCategory($p['category'])."\n".$p['title']."\nقیمت فروش: ".kzmDigitalUSD((int)$p['usd_cents'])."\nوضعیت: ".((int)$p['active']===1?'فعال':'غیرفعال'),[
        kzmDigitalKey('✏️ تغییر نام و قیمت','edit:'.$id),
        kzmDigitalKey((int)$p['active']===1?'🔴 غیرفعال کردن':'🟢 فعال کردن','toggle:'.$id),
        kzmDigitalKey('🗑 حذف پلن','delask:'.$id,'danger'),
        kzmDigitalKey('🔙 بازگشت','acat:'.$p['category'],'danger')
    ]);
}
function kzmDigitalAdmin(): void {
    $mode=['off'=>'خاموش','test'=>'آزمایشی (فقط مدیران)','on'=>'روشن'][kzmDigitalMode()]??'خاموش';
    $rows=[kzmDigitalKey('وضعیت فروش | '.$mode,'mode'),kzmDigitalKey('💵 مدیریت نرخ دلار','rate'),kzmDigitalKey('📦 سوابق فروش و رسیدها','queue'),kzmDigitalKey('🗑 پاکسازی کامل سفارش‌ها و پرداخت‌ها','cleanAsk','danger')];
    foreach(kzmDigitalCategories() as $cat=>$title)$rows[]=kzmDigitalKey($title,'acat:'.$cat);
    $rows[]=[['text'=>'🔙 بازگشت','callback_data'=>'managePanel','style'=>'danger']];
    kzmDigitalShow("⚙️ مدیریت خدمات دلاری\n".kzmDigitalRateText(kzmDigitalConfig()),$rows);
}
function kzmDigitalRateAdmin(string $notice=''): void {
    $c=kzmDigitalConfig();
    kzmDigitalShow("💵 تنظیم نرخ دلار فروشگاه\n".kzmDigitalRateText($c).($notice!==''?"\n\n".$notice:'')."\n\nاستعلام خودکار هر ۱۰ دقیقه از کرون موجود. نرخ خودکار پس از ۳۰ دقیقه بدون دریافت موفق، و نرخ دستی پس از ۲۴ ساعت نامعتبر می‌شود.",[
        kzmDigitalKey('✏️ نرخ دستی به تومان','manual'),
        kzmDigitalKey('🔑 اتصال نوسان (دلار آزاد، کلید API)','api'),
        kzmDigitalKey('🔄 نوبیتکس (معادل تتر، تقریبی)','nobask'),
        kzmDigitalKey('🔄 استعلام همین حالا','refresh'),
        kzmDigitalKey('🔙 بازگشت','admin','danger')
    ]);
}
function kzmDigitalOrder(string $hash,?string $uid=null,bool $lock=false): array {
    if(!preg_match('/^[a-f0-9]{24}$/D',$hash))throw new DomainException('شناسه سفارش معتبر نیست.');
    $sql="SELECT p.*,d.category AS digital_category,d.title AS digital_title,d.usd_cents,d.usd_rate,d.rate_source,
        d.initial_net,d.expires_at,d.card_issued_at,d.status AS digital_status,d.paid_at
        FROM pays p JOIN kzm_digital_orders d ON p.id=d.pay_id WHERE p.type='DIGITAL_STORE' AND p.hash_id=?";
    $rows=$uid===null?kzmRRows($sql.($lock?' FOR UPDATE':''),'s',$hash)
        :kzmRRows($sql.' AND p.user_id=?'.($lock?' FOR UPDATE':''),'ss',$hash,$uid);
    if(count($rows)!==1)throw new DomainException('سفارش موجود نیست یا متعلق به شما نیست.');
    return $rows[0];
}
function kzmDigitalPaid(array $p): bool {return in_array($p['state'],['approved','paid_with_wallet','paid'],true)&&$p['digital_status']==='handed_off';}
function kzmDigitalStatus(array $p): string {
    if(kzmDigitalPaid($p))return '✅ پرداخت شده؛ دریافت از ادمین';
    if($p['state']==='pending'&&(int)$p['card_issued_at']===0&&(int)$p['expires_at']<=time())return '⌛ فاکتور منقضی';
    if($p['state']==='pending'&&(int)$p['card_issued_at']===0&&!kzmDigitalFullPrice($p))return '⌛ فاکتور قدیمی؛ نیاز به فاکتور جدید';
    return ['pending'=>(int)$p['card_issued_at']>0?'🟡 منتظر تصویر رسید':'🟡 در انتظار پرداخت','have_sent'=>'🟠 در انتظار تأیید رسید',
        'sending_receipt'=>'🟠 در حال ارسال رسید','processing'=>'🟠 در حال پردازش','review_required'=>'⚠️ نیازمند بررسی',
        'cancelled'=>'🔴 لغو شده','declined'=>'🔴 رد شده'][$p['state']]??'⚪ نامشخص';
}
function kzmDigitalOrderText(array $p,bool $internal=false): string {
    return kzmDigitalCategory($p['digital_category'])."\n".$p['digital_title'].($internal?"\n🧾 سفارش #".$p['id']:'')."\n".kzmDigitalStatus($p).
        "\n💳 مبلغ نهایی: ".kzmRMoney((int)$p['price']).
        ($internal?"\n💵 قیمت دلاری: ".kzmDigitalUSD((int)$p['usd_cents'])." | نرخ: ".kzmRMoney((int)$p['usd_rate'])."\nمنبع: ".kzmDigitalSourceLabel($p['rate_source']):'');
}
function kzmDigitalNewOrder(int $id,int $revision): array {
    global $connection,$from_id,$update;
    kzmDigitalRequireSale();
    $uid=(string)$from_id;$event=(string)($update->update_id??'');
    if(!preg_match('/^[0-9]{1,19}$/D',$event))throw new DomainException('درخواست معتبر نیست.');
    $connection->begin_transaction();
    try{
        $u=kzmRRows('SELECT userid FROM users WHERE userid=? FOR UPDATE','s',$uid);
        if(count($u)!==1)throw new DomainException('حساب کاربر معتبر نیست.');
        $old=kzmRRows("SELECT p.hash_id FROM kzm_digital_orders d JOIN pays p ON p.id=d.pay_id WHERE d.update_id=? AND p.user_id=?",'ss',$event,$uid);
        if($old){$connection->commit();return kzmDigitalOrder($old[0]['hash_id'],$uid);}
        $p=kzmDigitalPlan($id,true);
        if((int)$p['active']!==1||(int)$p['revision']!==$revision)throw new DomainException('پلن تغییر کرده است؛ فهرست را دوباره باز کنید.');
        $cfg=kzmDigitalConfig(true);
        if(!kzmDigitalRateValid($cfg))throw new DomainException('نرخ معتبر دلار در دسترس نیست؛ بعداً تلاش کنید.');
        // USD prices are final for every customer and partner; never consult the club.
        $gross=kzmDigitalGross((int)$p['usd_cents'],(int)$cfg['rate']);$net=$gross;
        $hash=bin2hex(random_bytes(12));$now=time();
        $s=kzmSql("INSERT INTO pays(hash_id,user_id,type,plan_id,volume,day,price,request_date,state,kzm_reward_gross) VALUES (?,?,'DIGITAL_STORE',0,0,0,?,?,'pending',?)",'ssiii',$hash,$uid,$net,$now,$gross);
        $payId=(int)$s->insert_id;$s->close();
        if($payId<1)throw new RuntimeException('Digital invoice not created');
        if(kzmDigitalExec("INSERT INTO kzm_digital_orders(pay_id,update_id,catalog_id,category,title,usd_cents,usd_rate,rate_source,initial_net,expires_at) VALUES(?,?,?,?,?,?,?,?,?,?)",
            'isissiisii',$payId,$event,$id,$p['category'],$p['title'],(int)$p['usd_cents'],(int)$cfg['rate'],$cfg['rate_source'],$net,$now+900)!==1)
            throw new RuntimeException('Digital order details not created');
        $connection->commit();
        return kzmDigitalOrder($hash,$uid);
    }catch(Throwable $e){$connection->rollback();throw $e;}
}
function kzmDigitalHandoff(array $p): string {
    return "✅ پرداخت شما با موفقیت انجام شد.\n\n".kzmDigitalCategory($p['digital_category'])."\n".$p['digital_title'].
        "\n💳 مبلغ پرداختی: ".kzmRMoney((int)$p['price']).
        "\n\nبرای دریافت محصول به پیوی ادمین @Configsupporter پیام بده. نیازی به پرداخت مجدد نیست.";
}
// Older already-disclosed card invoices must remain payable at the original amount.
// Unissued discounted quotes are no longer payable; no repricing behind the customer's back.
function kzmDigitalFullPrice(array $p): bool {
    return isset($p['kzm_reward_gross'],$p['price'])&&(int)$p['price']>0&&(int)$p['price']===(int)$p['kzm_reward_gross'];
}
function kzmDigitalInvoice(array $p,bool $edit=true,string $notice=''): void {
    $rows=[];$h=$p['hash_id'];$msg=kzmDigitalOrderText($p);
    if(kzmDigitalPaid($p)){$msg=kzmDigitalHandoff($p);$rows[]=kzmDigitalSupportKey();}
    elseif($p['state']==='pending'){
        if((int)$p['card_issued_at']>0){
            $rows[]=kzmDigitalKey('📸 ارسال تصویر رسید / شماره کارت','card:'.$h,'success');
            $rows[]=kzmDigitalSupportKey();
            $msg.="\n\nاگر مبلغ را واریز کرده‌اید، همان رسید را ارسال کنید.";
        }elseif(!kzmDigitalFullPrice($p)){
            $rows[]=kzmDigitalKey('🔄 دریافت فاکتور جدید','cat:'.$p['digital_category']);
            $msg.="\n\nلطفاً فاکتور تازه بگیرید.";
        }elseif((int)$p['expires_at']>time()&&kzmDigitalEnabled()){
            if(($GLOBALS['botState']['walletState']??'')==='on')$rows[]=kzmDigitalKey('💰 پرداخت با کیف پول','wallet:'.$h,'success');
            if(($GLOBALS['botState']['cartToCartState']??'')==='on')$rows[]=kzmDigitalKey('💳 پرداخت کارت به کارت','card:'.$h,'success');
            $msg.="\n\nاعتبار قیمت فاکتور: ۱۵ دقیقه از زمان صدور.";
        }else $rows[]=kzmDigitalKey('🔄 مشاهده قیمت جدید','cat:'.$p['digital_category']);
        if((int)$p['card_issued_at']===0)$rows[]=kzmDigitalKey('❌ لغو سفارش','cancel:'.$h,'danger');
    }
    $rows[]=kzmDigitalKey('🔙 سوابق خرید','orders','danger');
    $rows[]=kzmDigitalMainBack();
    kzmDigitalShow($msg.($notice!==''?"\n\n".$notice:''),$rows,$edit);
}
function kzmDigitalArchiveConfirm(string $kind): void {
    if(!kzmIsManager()||!in_array($kind,['orders','payments'],true))throw new DomainException('دسترسی ندارید.');
    $info=kzmRRows("SELECT COUNT(*) AS n,MAX(id) AS last_id FROM pays WHERE type='DIGITAL_STORE'")[0]??[];
    $n=(int)($info['n']??0);
    $rows=[];
    if($n>0)$rows[]=kzmDigitalKey('🗑 تأیید حذف دائمی '.$n.' مورد','clean:'.(int)$info['last_id'],'danger');
    $rows[]=kzmDigitalKey('🔙 بازگشت','queue','danger');
    kzmDigitalShow($n>0?"🗑 حذف کامل سوابق خدمات دلاری\nتعداد: ".$n."\n\nتمام فاکتورها و رسیدهای ثبت‌شده، حتی در انتظار تأیید، حذف می‌شوند. ابتدا فروش را متوقف کنید و از پایان پردازش پرداخت‌ها مطمئن شوید. موجودی کیف پول تغییر نمی‌کند. حذف قابل برگشت نیست.":"سابقه‌ای برای حذف وجود ندارد.",$rows);
}
function kzmDigitalArchive(string $kind,int $cutoff): int {
    global $connection,$botState;
    if(!kzmIsManager()||$cutoff<1||!in_array($kind,['orders','payments'],true))throw new DomainException('درخواست معتبر نیست.');
    if(($botState['digitalStoreEnabled']??'off')!=='off')throw new DomainException('ابتدا فروش خدمات دلاری را غیرفعال کنید و سپس پاکسازی را انجام دهید.');
    kzmRequirePaymentSchema();
    $connection->begin_transaction();
    try {
        $rows=kzmRRows("SELECT id,state FROM pays WHERE type='DIGITAL_STORE' AND id<=? ORDER BY id FOR UPDATE",'i',$cutoff);
        foreach($rows as $r)if(!in_array($r['state'],['pending','have_sent','declined','cancelled','approved','paid','paid_with_wallet'],true))throw new DomainException('ابتدا پرداخت‌های در حال پردازش یا نامطمئن را تعیین تکلیف کنید.');
        $ids=array_map(fn($r)=>(int)$r['id'],$rows);
        $deleted=0;
        foreach(array_chunk($ids,200) as $chunk){
            $marks=implode(',',array_fill(0,count($chunk),'?'));
            $types=str_repeat('i',count($chunk));
            kzmDigitalExec("DELETE FROM kzm_payment_log WHERE pay_id IN ($marks)",$types,...$chunk);
            kzmDigitalExec("DELETE FROM kzm_digital_orders WHERE pay_id IN ($marks)",$types,...$chunk);
            $n=kzmDigitalExec("DELETE FROM pays WHERE type='DIGITAL_STORE' AND id IN ($marks)",$types,...$chunk);
            if($n!==count($chunk))throw new RuntimeException('Digital cleanup conflict');
            $deleted+=$n;
        }
        $connection->commit();
        return $deleted;
    }catch(Throwable $e){$connection->rollback();throw $e;}
}


function kzmDigitalOrders(bool $admin=false,int $page=0): void {
    $page=max(0,min(1000,$page));$offset=$page*15;
    $sql="SELECT p.hash_id,p.id,p.user_id,p.state,p.price,p.kzm_reward_gross,d.title AS digital_title,d.status AS digital_status,d.expires_at,d.card_issued_at
        FROM pays p JOIN kzm_digital_orders d ON p.id=d.pay_id WHERE p.type='DIGITAL_STORE'";
    $list=$admin?kzmRRows($sql.' ORDER BY p.id DESC LIMIT 16 OFFSET ?','i',$offset):
        kzmRRows($sql.' AND p.user_id=? ORDER BY p.id DESC LIMIT 16 OFFSET ?','si',(string)$GLOBALS['from_id'],$offset);
    $rows=[];foreach(array_slice($list,0,15) as $p)$rows[]=kzmDigitalKey(($admin?'#'.$p['id'].' | ':'').$p['digital_title'].' | '.kzmDigitalStatus($p),($admin?'manage:':'detail:').$p['hash_id']);
    $nav=kzmDigitalNav($admin?'queue':'orders',$page,count($list)>15);if($nav)$rows[]=$nav;
    if($admin)$rows[]=kzmDigitalKey('🗑 پاکسازی کامل سفارش‌ها و پرداخت‌ها','cleanAsk','danger');
    $rows[]=$admin?kzmDigitalKey('🔙 مدیریت خدمات دلاری','admin','danger'):kzmDigitalMainBack();
    kzmDigitalShow($list?'🧾 سوابق خرید خدمات دلاری':'هنوز سفارشی وجود ندارد.',$rows);
}
function kzmDigitalOnPaid(array $payment): void {
    $id=(int)$payment['id'];
    if(kzmDigitalExec("UPDATE kzm_digital_orders SET status='handed_off',paid_at=NOW() WHERE pay_id=? AND status='awaiting_payment'",'i',$id)!==1)
        throw new RuntimeException('Digital payment detail conflict');
    // Keep the financial record, but not a club benefit. The shared club
    // queries explicitly exclude this kind. An old uncredited referral is skipped.
    kzmRRecord($id);
    kzmDigitalExec("UPDATE kzm_referral_rewards SET stage='skipped' WHERE pay_id=? AND payment_type='DIGITAL_STORE' AND stage='pending'",'i',$id);
}
function kzmDigitalNotify(array $p,string $title): bool {
    global $admin;
    $uid=(string)$p['user_id'];
    $u=kzmRRows('SELECT name,username,phone,wallet FROM users WHERE userid=?','s',$uid)[0]??[];
    $method=$p['state']==='paid_with_wallet'?'کیف پول':'کارت به کارت';
    $msg=kzmREscape($title."\n\n".kzmDigitalOrderText($p,true)).
        "\n👤 نام: <b>".kzmREscape(kzmRDisplayName($u['name']??'',80))."</b>".kzmREscape("\n🆔 ".$uid."\n🔗 @".ltrim((string)($u['username']??''),'@').
        "\n📱 ".($u['phone']??'')."\n💳 روش: ".$method."\n💰 موجودی کیف پول: ".kzmRMoney((int)($u['wallet']??0)).
        "\n🕒 زمان ایران: ".(new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran')))->format('Y/m/d H:i:s'));
    $support=kzmAppleSupportId();$ok=false;
    try{
        $sent=sendMessage($msg,kzmDigitalKeys([kzmDigitalKey('📦 مشاهده سفارش','manage:'.$p['hash_id']),[['text'=>'مشاهده مشتری','url'=>'tg://user?id='.$uid]]]),'HTML',$support);
        $ok=!empty($sent->ok);
    }catch(Throwable $e){}
    if((string)$admin===$support)return $ok;
    $sent=sendMessage($msg."\n📨 اعلان پشتیبان: ".($ok?'موفق':'ناموفق؛ سفارش در مدیریت محفوظ است'),null,'HTML',(string)$admin);
    return !empty($sent->ok)&&$ok;
}
function kzmDigitalAfterPaid(string $hash): void {
    $p=kzmDigitalOrder($hash);
    try{sendMessage(kzmDigitalHandoff($p),kzmDigitalKeys([kzmDigitalSupportKey(),kzmDigitalMainBack()]),null,(string)$p['user_id']);}catch(Throwable $e){}
    try{
        $ok=kzmDigitalNotify($p,'💳 گزارش پرداخت خدمات دلاری');
        kzmDigitalExec('UPDATE kzm_payment_log SET report_status=? WHERE pay_id=?','si',$ok?'sent':'uncertain',(int)$p['id']);
    }catch(Throwable $e){}
    // No club/reward message or referral notification for digital purchases.
}
function kzmDigitalPay(string $hash,string $method): void {
    if($method==='wallet')kzmDigitalRequireSale();
    elseif(!receiptOperator())throw new DomainException('دسترسی ندارید.');
    kzmPaymentClaim($hash,$method,'/^DIGITAL_STORE$/D','kzmDigitalOnPaid');
    if($method==='card')try{editKeys(kzmDigitalKeys([[['text'=>'✅ پرداخت تأیید شد','callback_data'=>'dontsendanymore']]]));}catch(Throwable $e){}
    kzmDigitalAfterPaid($hash);
}
function kzmDigitalCardPrompt(string $hash,?string $cardId=null): void {
    global $connection,$from_id,$paymentKeys,$botState;
    $uid=(string)$from_id;
    $selected=kzmCardSelection($cardId);
    $card=$selected['number']??'';$holder=$selected['holder']??'';
    $connection->begin_transaction();
    try{
        $p=kzmDigitalOrder($hash,$uid,true);
        if($p['state']!=='pending')throw new DomainException('سفارش قابل پرداخت نیست.');
        if((int)$p['card_issued_at']===0){
            kzmDigitalRequireSale();
            if(!kzmDigitalFullPrice($p))throw new DomainException('لطفاً فاکتور جدید بگیرید.');
            if((int)$p['expires_at']<=time()||($botState['cartToCartState']??'')!=='on')throw new DomainException('فاکتور منقضی یا پرداخت کارت به کارت غیرفعال است.');
            if(!preg_match('/^[0-9 -]{16,24}$/D',$card)||strlen(preg_replace('/\D/','',$card))!==16||$holder==='')throw new DomainException('اطلاعات کارت در تنظیمات تکمیل نشده.');
            if(kzmDigitalExec('UPDATE kzm_digital_orders SET card_issued_at=? WHERE pay_id=? AND card_issued_at=0','ii',time(),(int)$p['id'])!==1)
                throw new RuntimeException('Digital card instruction conflict');
            $p['card_issued_at']=time();
        }
        $connection->commit();
    }catch(Throwable $e){$connection->rollback();throw $e;}
    setUser('kdReceipt:'.$hash);
    $late=!kzmDigitalFullPrice($p) || time()>(int)$p['card_issued_at']+1800 || !preg_match('/^[0-9 -]{16,24}$/D',$card) || strlen(preg_replace('/\D/','',$card))!==16 || $holder==='';
    $instruction=$late?kzmCardText('digital_late'):
        kzmCardText('digital_instruction',['{number}'=>$card,'{holder}'=>$holder]);
    kzmDigitalShow(kzmDigitalOrderText($p)."\n\n".$instruction,array_merge([
        kzmDigitalKey('🔙 مشاهده سفارش','detail:'.$hash,'danger'),kzmDigitalSupportKey()
    ],$late?[]:kzmCardOtherRows('kdReceipt:'.$hash)));
}
function kzmDigitalReceiptKeys(string $h): string {return kzmDigitalKeys([
    kzmDigitalKey('✅ تأیید پرداخت (پس از بررسی بانک)','approve:'.$h,'success'),
    kzmDigitalKey('❌ رد رسید','reject:'.$h,'danger'),
    kzmDigitalKey('📦 مشاهده سفارش','manage:'.$h)
]);}
function kzmDigitalReceiptCaption(array $p): string {
    $u=kzmRRows('SELECT name,username,phone FROM users WHERE userid=?','s',(string)$p['user_id'])[0]??[];
    return "💳 رسید خرید خدمات دلاری\n".kzmDigitalOrderText($p,true).
        "\n👤 ".($u['name']??'')." | @".ltrim((string)($u['username']??''),'@')."\n🆔 ".$p['user_id']."\n📱 ".($u['phone']??'').
        ((int)($p['receipt_sent_at']??time())>(int)$p['card_issued_at']+1800?"\n⚠️ رسید پس از مهلت واریز ارسال شده؛ مبلغ و زمان واریز را بررسی کنید.":'').
        "\n⚠️ قبل از تأیید واریز را در بانک بررسی کنید.";
}
function kzmDigitalSubmitReceipt(string $hash): void {
    global $update,$from_id;
    $p=kzmDigitalOrder($hash,(string)$from_id);
    if($p['state']!=='pending'||(int)$p['card_issued_at']===0)throw new DomainException('سفارش قابل ارسال رسید نیست یا رسید قبلاً ثبت شده.');
    $photos=$update->message->photo??[];
    if(!$photos){kzmDigitalShow('لطفاً فقط تصویر رسید ارسال کنید.',[kzmDigitalKey('🔙 مشاهده سفارش','detail:'.$hash,'danger')],false);return;}
    $photo=end($photos);$file=(string)($photo->file_id??'');$unique=(string)($photo->file_unique_id??'');
    if($file===''||$unique==='')throw new DomainException('تصویر معتبر نیست.');
    $receipt=hash('sha256',$unique);
    // Duplicate protection inside the digital catalogue; also check existing Apple hashes.
    if(kzmSchemaTableExists('appleid_orders')&&kzmRRows('SELECT pay_id FROM appleid_orders WHERE receipt_hash=? LIMIT 1','s',$receipt))
        throw new DomainException('این تصویر قبلاً برای سفارش اپل آیدی ثبت شده است.');
    try{kzmDigitalExec('UPDATE kzm_digital_orders SET receipt_hash=? WHERE pay_id=? AND (receipt_hash IS NULL OR receipt_hash=?)','sis',$receipt,(int)$p['id'],$receipt);}
    catch(Throwable $e){if((int)$e->getCode()===1062)throw new DomainException('این تصویر قبلاً برای سفارش دیگری ارسال شده است.');throw $e;}
    $r=kzmRRows('SELECT receipt_hash FROM kzm_digital_orders WHERE pay_id=?','i',(int)$p['id']);
    if(($r[0]['receipt_hash']??null)!==$receipt)throw new DomainException('برای این سفارش قبلاً تصویر دیگری ثبت شده؛ با مدیریت تماس بگیرید.');
    kzmReceiptSend($hash,$file,kzmREscape(kzmDigitalReceiptCaption($p)),kzmDigitalReceiptKeys($hash),kzmAppleSupportId());
    setUser();kzmDigitalInvoice(kzmDigitalOrder($hash,(string)$from_id),false);
}
function kzmDigitalReject(string $hash): void {
    global $chat_id,$message_id;
    if(!receiptOperator())throw new DomainException('دسترسی ندارید.');
    $p=kzmDigitalOrder($hash);
    if(!kzmIsManager()&&((string)$p['chat_id']!==(string)$chat_id||(string)$p['message_id']!==(string)$message_id))
        throw new DomainException('رسید متعلق به این پیام نیست.');
    kzmReceiptReject($hash);
    try{editKeys(kzmDigitalKeys([[['text'=>'❌ رد شد','callback_data'=>'dontsendanymore']]]));}catch(Throwable $e){}
    try{sendMessage('❌ رسید پرداخت شما تأیید نشد. برای پیگیری با پشتیبانی تماس بگیرید.',kzmDigitalKeys([kzmDigitalSupportKey()]),null,(string)$p['user_id']);}catch(Throwable $e){}
    try{kzmDigitalNotify(kzmDigitalOrder($hash),'❌ گزارش رد رسید خدمات دلاری');}catch(Throwable $e){}
}
function kzmDigitalManage(array $p): void {
    $rows=[];
    if(kzmIsManager()&&$p['state']==='have_sent')$rows[]=kzmDigitalKey('📸 مشاهده و بررسی رسید','receipt:'.$p['hash_id']);
    $rows[]=[['text'=>'💬 پیوی مشتری','url'=>'tg://user?id='.$p['user_id']]];
    $rows[]=kzmIsManager()?kzmDigitalKey('🔙 سوابق سفارش‌ها','queue','danger'):kzmDigitalMainBack();
    kzmDigitalShow(kzmDigitalOrderText($p,true)."\n👤 آیدی کاربر: ".$p['user_id'],$rows);
}
function kzmDigitalReceiptView(array $p): void {
    if(!kzmIsManager()||$p['state']!=='have_sent')throw new DomainException('رسید در انتظار تأیید نیست.');
    $l=kzmRRows('SELECT detail FROM kzm_payment_log WHERE pay_id=?','i',(int)$p['id'])[0]??[];
    $meta=json_decode($l['detail']??'',true);$file=$meta['receipt_file_id']??null;
    if(!$file)throw new DomainException('تصویر رسید در دسترس نیست؛ پیام اصلی پشتیبان را بررسی کنید.');
    $r=sendPhoto($file,kzmDigitalReceiptCaption($p),kzmDigitalReceiptKeys($p['hash_id']),null);
    if(empty($r->ok))throw new RuntimeException('Digital receipt display failed');
}
function kzmDigitalParsePlan(string $text): array {
    $parts=explode('|',$text);
    if(count($parts)!==2)throw new DomainException('نام و قیمت را با | جدا کنید. مثال: ChatGPT Go 1 Month | 8');
    $title=trim($parts[0]);$c=kzmDigitalCents($parts[1]);
    if(!preg_match('/^[^\p{C}\r\n]{1,70}$/uD',$title)||$c===null)
        throw new DomainException('نام ۱ تا ۷۰ کاراکتر و قیمت از ۰.۰۱ تا ۱۰٬۰۰۰ دلار با حداکثر دو رقم اعشار باشد.');
    return [$title,$c];
}
function kzmDigitalDispatch(): void {
    global $data,$text,$update,$userInfo,$chat_id,$chat_type,$from_id,$buttonValues,$connection,$message_id;
    $callback=isset($update->callback_query);$step=(string)($userInfo['step']??'');
    $action=$callback&&str_starts_with((string)$data,'kd:');
    $input=!$callback&&preg_match('/^kd(?:Add:[a-z]+|Edit:[1-9][0-9]*|API|Manual|Coupon:[a-f0-9]{24}|Receipt:[a-f0-9]{24})$/D',$step);
    if(!$action&&!$input)return;
    if((string)$chat_id!==(string)$from_id||($chat_type??'private')!=='private')kzmStop('لطفاً در گفتگوی خصوصی اقدام کنید.');
    if($input&&preg_match('/^\/start(?:\s|$|@)/D',(string)$text)){setUser();return;}
    $op=$action?explode(':',substr((string)$data,3)):[];
    $manager=kzmIsManager();
    $adminOps=['admin','mode','setmode','rate','api','manual','nobask','nob','refresh','acat','plan','add','edit','toggle','delask','del','queue','receipt','cleanAsk','clean'];
    if(($input&&preg_match('/^kd(?:Add:|Edit:|API$|Manual$)/D',$step)||$action&&in_array($op[0],$adminOps,true))&&!$manager)kzmStop('دسترسی ندارید.');
    if($action&&in_array($op[0],['approve','reject','manage'],true)&&!receiptOperator())kzmStop('دسترسی ندارید.');
    try{
        if(!kzmDigitalSchemaReady()){
            if(!$manager)throw new DomainException('فروشگاه در حال راه‌اندازی است.');
            kzmDigitalEnsureSchema();
        }
        if($input){
            if($text===($buttonValues['cancel']??'')||$text===($buttonValues['back_to_main']??'')){setUser();kzmDigitalShow('منوی اصلی',[[['text'=>'بازگشت','callback_data'=>'mainMenu','style'=>'danger']]],false);exit;}
            if(preg_match('/^kdReceipt:([a-f0-9]{24})$/D',$step,$m)){kzmDigitalSubmitReceipt($m[1]);exit;}
            if(preg_match('/^kdCoupon:([a-f0-9]{24})$/D',$step,$m)){
                // Clear a stale coupon prompt left by the previous version.
                setUser();$p=kzmDigitalOrder($m[1],(string)$from_id);
                kzmDigitalInvoice($p,false);exit;
            }
            if($step==='kdManual'){
                $v=kzmDigitalDigits((string)$text);$v=str_replace([',','٬'],'',$v);
                if(!preg_match('/^[0-9]{4,9}$/D',$v)||(int)$v<1000||(int)$v>100000000)throw new DomainException('نرخ هر دلار را فقط به تومان وارد کنید.');
                $now=time();kzmDigitalExec("UPDATE kzm_digital_config SET source='manual',rate_source='manual',rate=?,checked_at=?,source_at=?,last_attempt=0,last_status='ok' WHERE id=1",'iii',(int)$v,$now,$now);
                setUser();kzmDigitalRateAdmin('✅ نرخ دستی برای ۲۴ ساعت معتبر است.');exit;
            }
            if($step==='kdAPI'){
                $key=trim((string)$text);
                if(!preg_match('/^[A-Za-z0-9_-]{8,200}$/D',$key))throw new DomainException('کلید API معتبر وارد کنید.');
                kzmDigitalExec("UPDATE kzm_digital_config SET source='navasan',api_key=?,checked_at=0,last_attempt=0,last_status='waiting' WHERE id=1",'s',$key);
                try{bot('deleteMessage',['chat_id'=>$chat_id,'message_id'=>$message_id]);}catch(Throwable $e){}
                setUser();$ok=kzmDigitalRefresh(true);kzmDigitalRateAdmin($ok?'✅ اتصال و دریافت نرخ موفق بود.':'⚠️ نرخ دریافت نشد؛ کلید و دسترسی HTTPS سرور را بررسی کنید.');exit;
            }
            if(preg_match('/^kdAdd:([a-z]+)$/D',$step,$m)){
                kzmDigitalCategory($m[1]);[$title,$c]=kzmDigitalParsePlan((string)$text);
                kzmDigitalExec('INSERT INTO kzm_digital_plans(category,title,usd_cents) VALUES(?,?,?)','ssi',$m[1],$title,$c);
                setUser();kzmDigitalList($m[1],0,true);exit;
            }
            if(preg_match('/^kdEdit:([1-9][0-9]*)$/D',$step,$m)){
                $p=kzmDigitalPlan((int)$m[1]);[$title,$c]=kzmDigitalParsePlan((string)$text);
                kzmDigitalExec('UPDATE kzm_digital_plans SET title=?,usd_cents=?,revision=revision+1 WHERE id=?','sii',$title,$c,(int)$m[1]);
                setUser();kzmDigitalPlanAdmin((int)$m[1]);exit;
            }
            throw new DomainException('درخواست معتبر نیست.');
        }
        // Only validated role-specific actions can change step or data.
        setUser();setUser('','temp');
        $cmd=$op[0];$arg=$op[1]??'';$id=preg_match('/^[1-9][0-9]{0,9}$/D',$arg)?(int)$arg:0;
        $page=isset($op[2])&&ctype_digit($op[2])?(int)$op[2]:0;
        $uid=(string)$from_id;
        switch($cmd){
            case 'ai': case 'music': case 'virtual': kzmDigitalGroupMenu($cmd);break;
            case 'cat': kzmDigitalList($arg,$page);break;
            case 'acat': kzmDigitalList($arg,$page,true);break;
            case 'admin': kzmDigitalAdmin();break;
            case 'mode':
                kzmDigitalShow('وضعیت فروش خدمات دلاری را انتخاب کنید. ابتدا با حالت آزمایشی خرید و تأیید رسید را بررسی کنید.',[
                    kzmDigitalKey('🧪 آزمایشی (فقط مدیران)','setmode:test'),
                    kzmDigitalKey('🟢 فعال برای همه','setmode:on','success'),
                    kzmDigitalKey('🔴 خاموش','setmode:off','danger'),
                    kzmDigitalKey('🔙 بازگشت','admin','danger')
                ]);break;
            case 'setmode':
                $next=$arg;
                if(!in_array($next,['off','test','on'],true))throw new DomainException('وضعیت نامعتبر است.');
                if($next==='on'&&kzmDigitalMode()!=='test'&&kzmDigitalMode()!=='on')throw new DomainException('ابتدا حالت آزمایشی را فعال و بررسی کنید.');
                if($next!=='off'){
                    kzmDigitalEnsureSchema();
                    if(!kzmDigitalRateValid(kzmDigitalConfig()))throw new DomainException('ابتدا نرخ معتبر تنظیم کنید.');
                    if(!kzmRRows('SELECT id FROM kzm_digital_plans WHERE active=1 LIMIT 1'))throw new DomainException('ابتدا یک پلن فعال اضافه کنید.');
                }
                setSettings('digitalStoreEnabled',$next);kzmDigitalAdmin();break;
            case 'rate': kzmDigitalRateAdmin();break;
            case 'manual': setUser('kdManual');kzmDigitalShow('نرخ فروش هر دلار را به تومان وارد کنید. مثال: 150000',[kzmDigitalKey('❌ انصراف','rate','danger')]);break;
            case 'api': setUser('kdAPI');kzmDigitalShow('کلید API نوسان را ارسال کنید. برای استعلام هر ۱۰ دقیقه پلن API با ظرفیت کافی لازم است. کلید پس از ثبت نمایش داده نمی‌شود.',[kzmDigitalKey('❌ انصراف','rate','danger')]);break;
            case 'nobask': kzmDigitalShow('نوبیتکس قیمت فروش تتر را می‌دهد، نه دلار نقدی. این نرخ فقط تقریب دلار است. مایل به استفاده هستید؟',[kzmDigitalKey('✅ استفاده از معادل تتر','nob','success'),kzmDigitalKey('❌ انصراف','rate','danger')]);break;
            case 'nob':
                kzmDigitalExec("UPDATE kzm_digital_config SET source='nobitex',checked_at=0,last_attempt=0,last_status='waiting' WHERE id=1");
                $ok=kzmDigitalRefresh(true);kzmDigitalRateAdmin($ok?'✅ نرخ دریافت شد.':'⚠️ نرخ دریافت نشد. اتصال سرور را بررسی کنید.');break;
            case 'refresh': $ok=kzmDigitalRefresh(true);kzmDigitalRateAdmin($ok?'✅ نرخ به‌روز شد.':'نرخ خودکار دریافت نشد یا منبع روی دستی است.');break;
            case 'plan': kzmDigitalPlanAdmin($id);break;
            case 'add': kzmDigitalCategory($arg);setUser('kdAdd:'.$arg);kzmDigitalShow('نام پلن و قیمت فروش دلاری را وارد کنید. مثال: ChatGPT Go 1 Month | 8',[kzmDigitalKey('❌ انصراف','acat:'.$arg,'danger')]);break;
            case 'edit': $p=kzmDigitalPlan($id);setUser('kdEdit:'.$id);kzmDigitalShow('نام و قیمت جدید را وارد کنید: '.$p['title'].' | '.number_format((int)$p['usd_cents']/100,2,'.',''),[kzmDigitalKey('❌ انصراف','plan:'.$id,'danger')]);break;
            case 'toggle': kzmDigitalPlan($id);kzmDigitalExec('UPDATE kzm_digital_plans SET active=IF(active=1,0,1),revision=revision+1 WHERE id=?','i',$id);kzmDigitalPlanAdmin($id);break;
            case 'delask': $p=kzmDigitalPlan($id);kzmDigitalShow('پلن '.$p['title'].' از فهرست حذف شود؟ فاکتورهای قبلی محفوظ می‌مانند.',[kzmDigitalKey('🗑 تأیید حذف','del:'.$id,'danger'),kzmDigitalKey('❌ انصراف','plan:'.$id,'danger')]);break;
            case 'del': $p=kzmDigitalPlan($id);kzmDigitalExec('DELETE FROM kzm_digital_plans WHERE id=?','i',$id);kzmDigitalList($p['category'],0,true);break;
            case 'buy': if(!$id||$page<1)throw new DomainException('پلن معتبر نیست.');kzmDigitalInvoice(kzmDigitalNewOrder($id,$page));break;
            case 'orders': kzmDigitalOrders(false,ctype_digit($arg)?(int)$arg:0);break;
            case 'cleanAsk': kzmDigitalArchiveConfirm('orders');break;
            case 'clean': $n=kzmDigitalArchive('orders',$id);kzmDigitalShow('✅ '.$n.' مورد برای همیشه حذف شد.',[kzmDigitalKey('🔙 بازگشت','queue','danger')]);break;
            case 'queue': kzmDigitalOrders(true,ctype_digit($arg)?(int)$arg:0);break;
            case 'detail': kzmDigitalInvoice(kzmDigitalOrder($arg,$uid));break;
            case 'wallet': kzmDigitalOrder($arg,$uid);kzmDigitalPay($arg,'wallet');break;
            case 'card': kzmDigitalCardPrompt($arg);break;
            case 'coupon':
                // Old inline buttons cannot create a discount or consume a coupon.
                kzmDigitalInvoice(kzmDigitalOrder($arg,$uid),true);break;
            case 'cancel':
                $p=kzmDigitalOrder($arg,$uid);
                if(kzmDigitalExec("UPDATE pays p JOIN kzm_digital_orders d ON d.pay_id=p.id SET p.state='cancelled' WHERE p.id=? AND p.user_id=? AND p.type='DIGITAL_STORE' AND p.state='pending' AND d.card_issued_at=0",'is',(int)$p['id'],$uid)!==1)throw new DomainException('این سفارش پس از نمایش شماره کارت یا ارسال رسید قابل لغو نیست.');
                kzmDigitalInvoice(kzmDigitalOrder($arg,$uid));break;
            case 'manage': kzmDigitalManage(kzmDigitalOrder($arg));break;
            case 'receipt': kzmDigitalReceiptView(kzmDigitalOrder($arg));break;
            case 'approve': kzmDigitalOrder($arg);kzmDigitalPay($arg,'card');break;
            case 'reject': kzmDigitalReject($arg);break;
            default: throw new DomainException('گزینه معتبر نیست.');
        }
        exit;
    }catch(DomainException $e){kzmStop($e->getMessage());}
    catch(Throwable $e){error_log('KZM digital store error: '.get_class($e).' code='.$e->getCode());kzmStop('انجام عملیات ممکن نشد؛ در صورت پرداخت، دوباره پرداخت نکنید و با پشتیبانی تماس بگیرید.');}
}
