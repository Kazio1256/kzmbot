<?php
// MIDGARD Apple store. No passwords, OTPs, security answers or mailbox access.
if (!defined('KZM_WEBHOOK_ENTRY')) exit;

function kzmAppleExec(string $sql,string $types='',...$args): int {
    $s=kzmSql($sql,$types,...$args);
    try { return $s->affected_rows; } finally { $s->close(); }
}
function kzmAppleCheckSchema(): bool {
    $rows=kzmRRows("SELECT ENGINE AS e FROM information_schema.TABLES
      WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='appleid_orders'");
    if(strtoupper((string)($rows[0]['e']??''))!=='INNODB')return false;
    return kzmSchemaColumnExists('appleid_orders','order_archived_at')
        && kzmSchemaColumnExists('appleid_orders','payment_archived_at');
}
function kzmAppleEnsureSchema(): void {
    global $connection;
    if(!kzmIsManager())throw new DomainException('فقط مدیر می‌تواند فروشگاه را راه‌اندازی کند.');
    kzmRequirePaymentSchema();kzmRRequireSchema();kzmReferralEnsureSchema();kzmEnsureReceiptTime();
    if(kzmAppleCheckSchema())return;
    kzmSchemaWithLock('apple_store_v1',function()use($connection){
        $connection->query("CREATE TABLE IF NOT EXISTS appleid_orders (
          pay_id INT NOT NULL PRIMARY KEY,
          update_id BIGINT UNSIGNED NOT NULL,
          kind VARCHAR(20) NOT NULL,
          order_archived_at DATETIME NULL,
          payment_archived_at DATETIME NULL,
          initial_net INT UNSIGNED NOT NULL,
          status VARCHAR(24) NOT NULL DEFAULT 'awaiting_payment',
          receipt_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          paid_at DATETIME NULL,
          fulfilled_at DATETIME NULL,
          fulfilled_by VARCHAR(40) NULL,
          UNIQUE KEY apple_update (update_id),
          UNIQUE KEY apple_receipt (receipt_hash),
          KEY apple_pending (status,pay_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $alter=[];
        foreach(['order_archived_at','payment_archived_at'] as $name)
            if(!kzmSchemaColumnExists('appleid_orders',$name))$alter[]='ADD COLUMN '.$name.' DATETIME NULL';
        if($alter)$connection->query('ALTER TABLE appleid_orders '.implode(', ',$alter));
        if(!kzmAppleCheckSchema())throw new RuntimeException('Apple schema not prepared');
    });
}
// Existing legacy tables/columns are left untouched. No inventory access or customer account data.
function kzmApplePriceFields(): array {return ['personal'=>'applePersonalPrice','random'=>'appleRandomPrice','email'=>'appleEmailPrice'];}
function kzmApplePrice(string $kind): int {
    global $botState;
    $fields=kzmApplePriceFields();
    if (!isset($fields[$kind])) throw new InvalidArgumentException('Invalid Apple product');
    $price=filter_var($botState[$fields[$kind]]??0,FILTER_VALIDATE_INT);
    return $price!==false && $price>=0 && $price<=1000000000 ? $price : 0;
}
function kzmAppleGross(string $kind): int {
    $base=kzmApplePrice($kind==='random'?'random':'personal');
    if($base<1) return 0;
    return $base+($kind==='new_email'?kzmApplePrice('email'):0);
}
function kzmApplePriceLabel(string $kind): string {
    $price=kzmApplePrice($kind);
    return $price>0 ? kzmRMoney($price) : 'تعیین نشده';
}
function kzmAppleKind(string $kind): string {
    global $buttonValues;
    return match($kind) {
        'personal'=>$buttonValues['apple_personal'],
        'new_email'=>$buttonValues['apple_personal'].' + راه‌اندازی ایمیل',
        'random'=>$buttonValues['apple_random'],
        default=>'محصول اپل'
    };
}
function kzmAppleKey(string $label,string $data,string $style='primary'): array {
    return [['text'=>$label,'callback_data'=>$data,'style'=>$style]];
}
function kzmAppleKeys(array $rows): string {return kzmStyleReplyMarkup(['inline_keyboard'=>$rows]);}
function kzmAppleBalance(?string $uid=null): string {
    $uid=$uid??(string)$GLOBALS['from_id'];
    $u=kzmRRows('SELECT wallet FROM users WHERE userid=?','s',$uid);
    if (count($u)!==1) throw new DomainException('کاربر معتبر نیست.');
    return '💰 موجودی کیف پول: '.kzmRMoney((int)$u[0]['wallet']);
}
function kzmAppleShow(string $message,array $rows,bool $edit=true): void {
    global $message_id,$update;
    $txt=kzmAppleBalance()."\n\n".$message;
    $keys=kzmAppleKeys($rows);
    if ($edit && isset($update->callback_query)) {
        $res=editText($message_id,$txt,$keys,null);
        if (!empty($res->ok) || stripos((string)($res->description??''),'message is not modified')!==false) return;
    }
    sendMessage($txt,$keys,null);
}
function kzmAppleEnabled(bool $purchase=false): bool {
    global $botState;
    $mode=$botState['appleStoreEnabled']??'off';
    return ($mode==='on' || ($mode==='test' && kzmIsManager())) &&
        (!$purchase || ($botState['sellState']??'')==='on');
}
// Dedicated receipt operator for Apple payments only, independent of global VPN roles.
function kzmAppleSupportId(): string {return '199397065';}
function kzmAppleSupportHandle(): string {return 'Configsupporter';}
function kzmAppleSupportDestination(bool $required=true): ?string {return kzmAppleSupportId();}
function kzmAppleSupportKey(): array {
    return [['text'=>'💬 ورود به پیوی ادمین','url'=>'https://t.me/'.kzmAppleSupportHandle(),'style'=>'success']];
}
function kzmAppleHandoffText(array $p): string {
    if(!kzmAppleIsPaid($p))throw new DomainException('ابتدا پرداخت انجام شود.');
    return '✅ پرداخت شما با موفقیت انجام شد.'."\n\n".kzmAppleKind($p['apple_kind']).
        "\n💳 مبلغ پرداختی: ".kzmRMoney((int)$p['price']).
        "\n\nبرای پیگیری و دریافت محصول، به پیوی ادمین پیام بده: @".kzmAppleSupportHandle().
        "\n\nنیازی به کد سفارش یا پرداخت مجدد نیست.";
}
function kzmAppleRequireSale(): void {
    global $botState;
    if (!kzmAppleEnabled(true)) throw new DomainException('فروش اپل آیدی فعلاً غیرفعال است.');
    kzmAppleSupportDestination();
    if (($botState['walletState']??'')!=='on' && ($botState['cartToCartState']??'')!=='on')
        throw new DomainException('روش پرداخت فعالی وجود ندارد.');
}
function kzmAppleParsePrice(string $s): ?int {
    $s=trim(strtr($s,['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']));
    if (!preg_match('/^[0-9]{1,10}$/D',$s)) return null;
    $n=(int)$s;return $n<=1000000000?$n:null;
}
function kzmAppleMenu(): void {
    global $mainValues,$buttonValues,$botState;
    $txt=$mainValues['apple_select_type'];
    if (!kzmAppleEnabled(true)) $txt.="\n\n🔴 فروش فعلاً غیرفعال است؛ قیمت‌ها از مدیریت قابل تنظیم‌اند.";
    else $txt.="\n\n📩 پس از پرداخت، برای دریافت سفارش به پیوی ادمین هدایت می‌شی.";
    kzmAppleShow($txt,[
        kzmAppleKey($buttonValues['apple_personal'].' | '.kzmApplePriceLabel('personal'),'kzmApple:personal','success'),
        kzmAppleKey($buttonValues['apple_random'].' | '.kzmApplePriceLabel('random'),'kzmApple:random','success'),
        kzmAppleKey($buttonValues['apple_orders'],'kzmApple:orders','success'),
        kzmAppleKey($buttonValues['back_to_main'],'mainMenu','danger')
    ]);
}
function kzmAppleAdmin(bool $edit=true): void {
    global $buttonValues,$botState;
    $state=match($botState['appleStoreEnabled']??'off'){'on'=>'🟢 فعال برای همه','test'=>'🧪 آزمایشی فقط مدیران',default=>'🔴 غیرفعال'};
    kzmAppleShow("⚙️ مدیریت اپل آیدی\nوضعیت فروش: ".$state,[
        kzmAppleKey('وضعیت فروش | '.$state,'kzmApple:toggleStore'),
        kzmAppleKey('تغییر قیمت اختصاصی | '.kzmApplePriceLabel('personal'),'kzmApple:price:personal'),
        kzmAppleKey('تغییر قیمت آماده | '.kzmApplePriceLabel('random'),'kzmApple:price:random'),
        kzmAppleKey('هزینه راه‌اندازی ایمیل | '.kzmRMoney(kzmApplePrice('email')),'kzmApple:price:email'),
        kzmAppleKey('📦 سفارش‌ها و پرداخت‌ها','kzmApple:queue'),
        kzmAppleKey('🔎 فروشگاه','kzmApple:menu','success'),
        kzmAppleKey($buttonValues['back_button'],'managePanel','danger')
    ],$edit);
}
function kzmAppleOrder(string $hash,?string $uid=null,bool $lock=false): array {
    if (!preg_match('/^[a-f0-9]{24}$/D',$hash)) throw new DomainException('شناسه سفارش معتبر نیست.');
    $sql="SELECT p.*,a.kind AS apple_kind,a.initial_net,a.status AS apple_status,
        a.paid_at,a.fulfilled_at FROM pays p JOIN appleid_orders a ON a.pay_id=p.id
        WHERE p.hash_id=? AND p.type='APPLE_ID'";
    if ($uid!==null) $rows=kzmRRows($sql.' AND p.user_id=?'.($lock?' FOR UPDATE':''),'ss',$hash,$uid);
    else $rows=kzmRRows($sql.($lock?' FOR UPDATE':''),'s',$hash);
    if(count($rows)!==1) throw new DomainException('سفارش موجود نیست یا متعلق به شما نیست.');
    return $rows[0];
}
function kzmAppleIsPaid(array $p): bool {return in_array($p['state'],['approved','paid_with_wallet','paid'],true);}
function kzmAppleStatus(array $p): string {
    if (kzmAppleIsPaid($p)) return match($p['apple_status']){
        'delivered'=>'✅ تحویل تکمیل شده',
        default=>'🟢 پرداخت شده؛ پیگیری با ادمین'
    };
    return match($p['state']){
        'pending'=>'🟡 در انتظار پرداخت',
        'have_sent'=>'🟠 رسید در انتظار بررسی',
        'sending_receipt','processing'=>'🟠 در حال پردازش',
        'review_required'=>'⚠️ نیازمند بررسی؛ دوباره پرداخت نکنید',
        'declined'=>'🔴 رد شده',
        'cancelled'=>'🔴 لغو شده',
        default=>'⚪ نامشخص'
    };
}
function kzmAppleOrderText(array $p,bool $internal=false): string {
    return '🍏 '.kzmAppleKind($p['apple_kind']).
        ($internal?"\n🧾 شماره داخلی پرداخت: #".$p['id']:'')."\n".kzmAppleStatus($p).
        "\n🏷 قیمت اصلی: ".kzmRMoney((int)$p['kzm_reward_gross']).
        "\n🎁 تخفیف: ".kzmRMoney(max(0,(int)$p['kzm_reward_gross']-(int)$p['price'])).
        "\n💳 مبلغ نهایی: ".kzmRMoney((int)$p['price']);
}
// One invoice per Telegram update. No service is provisioned or money deducted here.
function kzmAppleNewOrder(string $kind): array {
    global $connection,$from_id,$update,$userInfo;
    kzmAppleRequireSale();
    if(!in_array($kind,['personal','new_email','random'],true)) throw new DomainException('محصول معتبر نیست.');
    $gross=kzmAppleGross($kind);
    if($gross<=0) throw new DomainException('قیمت این محصول تنظیم نشده است.');
    $uid=(string)$from_id;$event=(string)($update->update_id??'');
    if(!preg_match('/^[0-9]{1,19}$/D',$event)) throw new DomainException('درخواست معتبر نیست.');
    $net=kzmRPrice($gross);$tx=false;
    try {
        $connection->begin_transaction();$tx=true;
        $u=kzmRRows('SELECT userid FROM users WHERE userid=? FOR UPDATE','s',$uid);
        if(count($u)!==1) throw new DomainException('حساب کاربر معتبر نیست.');
        $old=kzmRRows("SELECT p.hash_id FROM appleid_orders a JOIN pays p ON p.id=a.pay_id WHERE a.update_id=? AND p.user_id=?",'ss',$event,$uid);
        if($old){$connection->commit();$tx=false;return kzmAppleOrder($old[0]['hash_id'],$uid);}
        $hash=bin2hex(random_bytes(12));
        $s=kzmSql("INSERT INTO pays(hash_id,user_id,type,plan_id,volume,day,price,request_date,state,kzm_reward_gross) VALUES (?,?,'APPLE_ID',0,0,0,?,?,'pending',?)",
            'ssiii',$hash,$uid,$net,time(),$gross);
        $id=(int)$s->insert_id;$s->close();
        if($id<1) throw new RuntimeException('Apple invoice not created');
        if(kzmAppleExec("INSERT INTO appleid_orders(pay_id,update_id,kind,initial_net) VALUES(?,?,?,?)",'issi',$id,$event,$kind,$net)!==1)
            throw new RuntimeException('Apple detail not created');
        $connection->commit();$tx=false;
        return kzmAppleOrder($hash,$uid);
    } catch(Throwable $e){if($tx)$connection->rollback();throw $e;}
}
function kzmAppleInvoice(array $p,bool $edit=true,string $notice=''): void {
    global $botState,$userInfo,$buttonValues;
    if($p['state']!=='pending') {kzmAppleCustomerDetail($p,$edit);return;}
    $hash=$p['hash_id'];$rows=[];
    if(kzmAppleEnabled(true)) {
        if(($botState['walletState']??'')==='on')$rows[]=kzmAppleKey('💰 پرداخت با کیف پول','kzmApple:wallet:'.$hash,'success');
        if(($botState['cartToCartState']??'')==='on')$rows[]=kzmAppleKey('💳 پرداخت کارت به کارت','kzmApple:card:'.$hash,'success');
        if(!kzmRFixedAgent($userInfo) && (int)$p['price']===(int)$p['initial_net'])
            $rows[]=kzmAppleKey('🎁 وارد کردن کد تخفیف','kzmApple:coupon:'.$hash);
    }
    $rows[]=kzmAppleKey('❌ لغو سفارش','kzmApple:cancel:'.$hash,'danger');
    $rows[]=kzmAppleKey($buttonValues['back_button'],'kzmApple:menu','danger');
    kzmAppleShow(kzmAppleOrderText($p).($notice!==''?"\n\n".$notice:'').(!kzmAppleEnabled(true)?"\n\nفروش موقتاً غیرفعال است.":''),$rows,$edit);
}
function kzmAppleCustomerDetail(array $p,bool $edit=true): void {
    if($p['state']==='pending'){kzmAppleInvoice($p,$edit);return;}
    $rows=[];
    if(kzmAppleIsPaid($p))$rows[]=kzmAppleSupportKey();
    $rows[]=kzmAppleKey('🔙 سوابق پرداخت','kzmApple:orders','danger');
    kzmAppleShow(kzmAppleIsPaid($p)?kzmAppleHandoffText($p):kzmAppleOrderText($p),$rows,$edit);
}
function kzmAppleCustomerOrders(): void {
    global $from_id,$buttonValues;
    $rows=kzmRRows("SELECT p.*,a.kind AS apple_kind,a.status AS apple_status FROM pays p JOIN appleid_orders a ON a.pay_id=p.id
        WHERE p.user_id=? AND p.type='APPLE_ID' ORDER BY p.id DESC LIMIT 15",'s',(string)$from_id);
    $keys=[];foreach($rows as $p)$keys[]=kzmAppleKey(kzmAppleKind($p['apple_kind']).' | '.kzmAppleStatus($p).' | '.kzmRMoney((int)$p['price']),'kzmApple:detail:'.$p['hash_id']);
    $keys[]=kzmAppleKey($buttonValues['back_button'],'kzmApple:menu','danger');
    kzmAppleShow($rows?'💳 سوابق پرداخت اپل آیدی':'هنوز خریدی ثبت نکردید.',$keys);
}
function kzmAppleCancel(array $p): void {
    global $from_id;
    if(kzmAppleExec("UPDATE pays SET state='cancelled' WHERE id=? AND user_id=? AND type='APPLE_ID' AND state='pending'",'is',(int)$p['id'],(string)$from_id)!==1)
        throw new DomainException('سفارش پس از ارسال رسید یا پرداخت قابل لغو نیست.');
    kzmAppleCustomerDetail(kzmAppleOrder($p['hash_id'],(string)$from_id));
}

// Payment is final as soon as the shared debit/approval commits. The bot
// does not mark the product delivered; manual delivery happens outside it.
// The payment and loyalty/referral ledgers share the same transaction.
function kzmAppleOnPaid(array $payment): void {
    $id=(int)$payment['id'];
    $p=kzmRRows('SELECT kind,status FROM appleid_orders WHERE pay_id=? FOR UPDATE','i',$id);
    if(count($p)!==1||$p[0]['status']!=='awaiting_payment')throw new RuntimeException('Apple order state conflict');
    if(kzmAppleExec("UPDATE appleid_orders SET status=?,paid_at=NOW() WHERE pay_id=? AND status='awaiting_payment'",'si','handed_off',$id)!==1)
        throw new RuntimeException('Apple paid order update failed');
    kzmRRecord($id);
    kzmReferralSettle($id);
}
// Previously paid orders from the former module remain available for individual
// reconciliation. This operation never touches the legacy product table.
function kzmAppleCloseLegacy(string $hash): bool {
    global $connection;
    if(!kzmIsManager())throw new DomainException('دسترسی ندارید.');
    kzmRRequireSchema();kzmReferralEnsureSchema();$tx=false;
    try{
        $connection->begin_transaction();$tx=true;
        $p=kzmAppleOrder($hash,null,true);
        if(!kzmAppleIsPaid($p))throw new DomainException('پرداخت تأیید نشده است.');
        if(!in_array($p['apple_status'],['paid','ready'],true)){$connection->commit();return false;}
        if(kzmAppleExec("UPDATE appleid_orders SET status='handed_off' WHERE pay_id=? AND status IN ('paid','ready')",'i',(int)$p['id'])!==1)
            throw new RuntimeException('Apple legacy payment state conflict');
        kzmRRecord((int)$p['id']);kzmReferralSettle((int)$p['id']);
        $connection->commit();$tx=false;
    }catch(Throwable $e){if($tx)$connection->rollback();throw $e;}
    try{kzmReferralNotify((int)$p['id'],microtime(true)+12);}catch(Throwable $ignored){}
    kzmRNotifyResolvedSale((int)$p['id'],(string)$p['user_id']);
    return true;
}
function kzmAppleNotifyManagers(array $p,string $title): bool {
    global $admin;
    $u=kzmRRows('SELECT name,username,phone,wallet FROM users WHERE userid=?','s',(string)$p['user_id'])[0]??[];
    $method=$p['state']==='paid_with_wallet'?'کیف پول':($p['state']==='approved'?'کارت‌به‌کارت':($p['state']==='declined'?'کارت‌به‌کارت (رد شده)':'در انتظار تأیید'));
    $userDetails="\n👤 نام: <b>".kzmREscape(kzmRDisplayName($u['name']??'',80))."</b>".kzmREscape("\n🆔 آیدی عددی: ".$p['user_id'].
        "\n🔗 نام کاربری: ".($u['username']??'')."\n📱 تماس: ".($u['phone']??'')."\n💳 روش: ".$method.
        "\n👛 موجودی فعلی: ".kzmRMoney((int)($u['wallet']??0))."\n🕒 زمان ایران: ".(new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran')))->format('Y-m-d H:i:s'));

    // Only the configured receipt support admin receives the actionable order.
    // Never use the owner as a fallback destination for a receipt or order.
    $support=kzmAppleSupportDestination(false);$supportOk=false;
    if ($support!==null) {
        try {
            $keys=kzmAppleKeys([kzmAppleKey('📦 مشاهده سفارش','kzmApple:manage:'.$p['hash_id']),[['text'=>'مشاهده مشتری','url'=>'tg://user?id='.$p['user_id']]]]);
            $sent=sendMessage(kzmREscape($title."\n\n".kzmAppleOrderText($p,true)).$userDetails,$keys,'HTML',$support);
            $supportOk=!empty($sent->ok);
        } catch (Throwable $ignored) {}
    }
    // Owner gets a plain status/financial report, without action buttons,
    // email, delivery link or attached receipt.
    $report=kzmREscape($title."\n\n".kzmAppleOrderText($p,false)).$userDetails.
        "\n📨 ارسال اعلان به ادمین پشتیبان: ".($supportOk?'موفق':'ناموفق؛ سفارش در بخش مدیریت محفوظ است');
    $res=sendMessage($report,null,'HTML',(string)$admin);
    return !empty($res->ok);
}
function kzmAppleAfterPaid(string $hash): void {
    $p=kzmAppleOrder($hash);
    // Customer gets the support link first, even if a report fails.
    try{
        sendMessage(kzmAppleHandoffText($p),kzmAppleKeys([kzmAppleSupportKey(),kzmAppleKey('🔙 منوی اصلی','mainMenu','danger')]),null,(string)$p['user_id']);
    }catch(Throwable $ignored){}
    try{
        $ok=kzmAppleNotifyManagers($p,'💳 گزارش پرداخت اپل آیدی');
        kzmAppleExec('UPDATE kzm_payment_log SET report_status=? WHERE pay_id=?','si',$ok?'sent':'uncertain',(int)$p['id']);
    }catch(Throwable $ignored){}
    try{kzmReferralNotify((int)$p['id'],microtime(true)+12);}catch(Throwable $ignored){}
    kzmRNotifyResolvedSale((int)$p['id'],(string)$p['user_id']);
}
function kzmApplePay(string $hash,string $method): void {
    global $from_id,$message_id,$chat_id;
    $p=kzmAppleOrder($hash,$method==='wallet'?(string)$from_id:null);
    if($method==='wallet')kzmAppleRequireSale();
    if($method==='card' && !receiptOperator())throw new DomainException('دسترسی ندارید.');
    kzmPaymentClaim($hash,$method,'/^APPLE_ID$/D','kzmAppleOnPaid');
    if($method==='card'){
        try{editKeys(kzmAppleKeys([[['text'=>'✅ پرداخت تأیید شد','callback_data'=>'dontsendanymore']]]),$message_id,$chat_id);}catch(Throwable $ignored){}
    }
    kzmAppleAfterPaid($hash);
}

function kzmAppleCardPrompt(array $p,?string $cardId=null): void {
    global $paymentKeys,$botState;
    kzmAppleRequireSale();
    if($p['state']!=='pending'||($botState['cartToCartState']??'')!=='on')throw new DomainException('این سفارش با کارت به کارت قابل پرداخت نیست.');
    $selected=kzmCardSelection($cardId);
    $card=$selected['number']??'';
    $holder=$selected['holder']??'';
    if(!preg_match('/^[0-9 -]{16,24}$/D',$card) || strlen(preg_replace('/\D/','',$card))!==16 || $holder==='')throw new DomainException('اطلاعات کارت در تنظیمات مدیریت تکمیل نشده است.');
    setUser('kzmAppleReceipt:'.$p['hash_id']);
    kzmAppleShow(kzmAppleOrderText($p)."\n\n".kzmCardText('apple_instruction',['{number}'=>$card,'{holder}'=>$holder]),array_merge([
        kzmAppleKey('❌ لغو سفارش','kzmApple:cancel:'.$p['hash_id'],'danger'),
        kzmAppleKey('🔙 روش پرداخت','kzmApple:detail:'.$p['hash_id'],'danger')
    ],kzmCardOtherRows('kzmAppleReceipt:'.$p['hash_id'])));
}
function kzmAppleReceiptKeys(string $hash): string {return kzmAppleKeys([
    kzmAppleKey('✅ تأیید پرداخت (پس از بررسی بانک)','kzmApple:approve:'.$hash,'success'),
    kzmAppleKey('❌ رد رسید','kzmApple:reject:'.$hash,'danger'),
    kzmAppleKey('📦 مشاهده سفارش','kzmApple:manage:'.$hash)
]);}
function kzmAppleReceiptCaption(array $p): string {
    $u=kzmRRows('SELECT name,username,phone FROM users WHERE userid=?','s',(string)$p['user_id'])[0]??[];
    return "💳 رسید خرید اپل آیدی\n".kzmAppleOrderText($p,true)."\n👤 ".($u['name']??'')." | @".ltrim((string)($u['username']??''),'@').
      "\n🆔 ".$p['user_id']."\n📱 ".($u['phone']??'')."\n⚠️ قبل از تأیید، واریز را در بانک بررسی کنید.";
}
function kzmAppleSubmitReceipt(string $hash): void {
    global $update,$from_id;
    $p=kzmAppleOrder($hash,(string)$from_id);
    if($p['state']!=='pending')throw new DomainException('رسید قبلاً ثبت شده یا سفارش قابل پرداخت نیست.');
    $dest=kzmAppleSupportDestination();
    // Honor an already-issued card instruction even if the shop closes meanwhile.
    $photos=$update->message->photo??[];
    if(!$photos){kzmAppleShow('لطفاً فقط تصویر رسید ارسال کنید.',[kzmAppleKey('❌ لغو سفارش','kzmApple:cancel:'.$hash,'danger')],false);return;}
    $photo=end($photos);$file=(string)($photo->file_id??'');$unique=(string)($photo->file_unique_id??'');
    if($file===''||$unique==='')throw new DomainException('تصویر معتبر نیست؛ دوباره ارسال کنید.');
    $receipt=hash('sha256',$unique);
    // Uniqueness is enforced by the DB to protect simultaneous receipt submissions.
    $old=kzmRRows('SELECT pay_id FROM appleid_orders WHERE receipt_hash=?','s',$receipt);
    if($old && (int)$old[0]['pay_id']!==(int)$p['id'])throw new DomainException('این تصویر قبلاً برای سفارش دیگری ارسال شده است.');
    try{
        kzmAppleExec("UPDATE appleid_orders SET receipt_hash=? WHERE pay_id=? AND (receipt_hash IS NULL OR receipt_hash=?)",'sis',$receipt,(int)$p['id'],$receipt);
    }catch(Throwable $e){if((int)$e->getCode()===1062)throw new DomainException('این تصویر قبلاً ثبت شده است.');throw $e;}
    $check=kzmRRows('SELECT receipt_hash FROM appleid_orders WHERE pay_id=?','i',(int)$p['id']);
    if(($check[0]['receipt_hash']??null)!==$receipt)throw new DomainException('برای این سفارش قبلاً تصویر دیگری ثبت شده؛ با مدیریت تماس بگیرید.');
    $caption=kzmAppleReceiptCaption($p);$keys=kzmAppleReceiptKeys($hash);
    kzmReceiptSend($hash,$file,kzmREscape($caption),$keys,$dest);
    setUser();
    kzmAppleCustomerDetail(kzmAppleOrder($hash,(string)$from_id),false);
}
function kzmAppleReject(string $hash): void {
    global $from_id,$message_id,$chat_id;
    if(!receiptOperator())throw new DomainException('دسترسی ندارید.');
    $p=kzmAppleOrder($hash);
    if(!kzmIsManager() && ((string)$p['chat_id']!==(string)$chat_id || (string)$p['message_id']!==(string)$message_id))
        throw new DomainException('این رسید متعلق به این پیام نیست.');
    kzmReceiptReject($hash);
    try{editKeys(kzmAppleKeys([[['text'=>'❌ رد شد','callback_data'=>'dontsendanymore']]]),$message_id,$chat_id);}catch(Throwable $ignored){}
    sendMessage('❌ رسید پرداخت شما تأیید نشد. برای پیگیری با پشتیبانی تماس بگیرید.',
      kzmAppleKeys([kzmAppleKey('📦 مشاهده سفارش','kzmApple:detail:'.$hash)]),null,(string)$p['user_id']);
    try{kzmAppleNotifyManagers(kzmAppleOrder($hash),'❌ گزارش رد رسید');}catch(Throwable $ignored){}
}
// Permanent cleanup of Apple invoices, including previously archived invoices.
function kzmAppleArchiveConfirm(string $kind): void {
    if(!kzmIsManager()||!in_array($kind,['orders','payments'],true))throw new DomainException('دسترسی ندارید.');
    $info=kzmRRows("SELECT COUNT(*) AS n,MAX(id) AS last_id FROM pays WHERE type='APPLE_ID'")[0]??[];
    $n=(int)($info['n']??0);
    $rows=[];
    if($n>0)$rows[]=kzmAppleKey('🗑 تأیید حذف دائمی '.$n.' مورد','kzmApple:clean:'.$kind.':'.(int)$info['last_id'],'danger');
    $rows[]=kzmAppleKey('🔙 بازگشت','kzmApple:payments','danger');
    kzmAppleShow($n>0?"🗑 حذف کامل سوابق اپل آیدی\nتعداد: ".$n."\n\nتمام فاکتورها و رسیدهای ثبت‌شده، حتی در انتظار تأیید، حذف می‌شوند. ابتدا فروش را متوقف کنید و از پایان پردازش پرداخت‌ها مطمئن شوید. موجودی کیف پول تغییر نمی‌کند. حذف قابل برگشت نیست.":"سابقه‌ای برای حذف وجود ندارد.",$rows);
}
function kzmAppleArchive(string $kind,int $cutoff): int {
    global $connection,$botState;
    if(!kzmIsManager()||$cutoff<1||!in_array($kind,['orders','payments'],true))throw new DomainException('درخواست معتبر نیست.');
    if(($botState['appleStoreEnabled']??'off')!=='off')throw new DomainException('ابتدا فروش اپل آیدی را غیرفعال کنید و سپس پاکسازی را انجام دهید.');
    kzmRequirePaymentSchema();
    $connection->begin_transaction();
    try {
        $rows=kzmRRows("SELECT id FROM pays WHERE type='APPLE_ID' AND id<=? ORDER BY id FOR UPDATE",'i',$cutoff);
        $ids=array_map(fn($r)=>(int)$r['id'],$rows);
        $deleted=0;
        foreach(array_chunk($ids,200) as $chunk){
            $marks=implode(',',array_fill(0,count($chunk),'?'));
            $types=str_repeat('i',count($chunk));
            kzmAppleExec("DELETE FROM kzm_payment_log WHERE pay_id IN ($marks)",$types,...$chunk);
            kzmAppleExec("DELETE FROM appleid_orders WHERE pay_id IN ($marks)",$types,...$chunk);
            $n=kzmAppleExec("DELETE FROM pays WHERE type='APPLE_ID' AND id IN ($marks)",$types,...$chunk);
            if($n!==count($chunk))throw new RuntimeException('Apple cleanup conflict');
            $deleted+=$n;
        }
        $connection->commit();
        return $deleted;
    }catch(Throwable $e){$connection->rollback();throw $e;}
}

// Permanent deletion of unpaid Apple invoices only, including manually
// rejected/cancelled invoices and receipts still awaiting a decision.
// Never touch a completed/sending/processing/uncertain payment or reward ledger.
function kzmAppleUnpaidCondition(): string {
    return "p.type='APPLE_ID' AND a.status='awaiting_payment'
        AND p.state IN ('pending','have_sent','declined','cancelled')
        AND NOT EXISTS (SELECT 1 FROM kzm_reward_sales r WHERE r.pay_id=p.id)
        AND NOT EXISTS (SELECT 1 FROM kzm_referral_rewards r WHERE r.pay_id=p.id)
        AND NOT EXISTS (SELECT 1 FROM kzm_payment_log l WHERE l.pay_id=p.id AND l.stage NOT IN ('have_sent','declined','manual_retry'))";
}
function kzmAppleDeleteUnpaidConfirm(): void {
    if(!kzmIsManager())throw new DomainException('دسترسی ندارید.');
    kzmRequirePaymentSchema();kzmRRequireSchema();kzmReferralEnsureSchema();
    $condition=kzmAppleUnpaidCondition();
    $info=kzmRRows("SELECT COUNT(*) AS n,MAX(p.id) AS last_id FROM pays p JOIN appleid_orders a ON a.pay_id=p.id WHERE ".$condition)[0]??[];
    $n=(int)($info['n']??0);
    $keys=[];
    if($n>0)$keys[]=kzmAppleKey('🗑 تأیید حذف دائمی '.$n.' مورد','kzmApple:deleteUnpaid:'.(int)$info['last_id'],'danger');
    $keys[]=kzmAppleKey('🔙 بازگشت','kzmApple:payments','danger');
    kzmAppleShow($n>0?"🗑 حذف دائمی پرداخت‌های ناتمام\nتعداد: ".$n."\n\nفاکتورهای پرداخت‌نشده، ردشده، لغوشده و رسیدهای هنوز تأییدنشده حذف می‌شوند. اگر مشتری وجهی واریز کرده، قبل از حذف بررسی و تعیین تکلیف کنید. پرداخت‌های تأییدشده و پردازش‌های نامطمئن حذف نمی‌شوند. این عملیات قابل برگشت نیست.":"پرداخت ناتمامی برای حذف وجود ندارد.",$keys);
}
function kzmAppleDeleteUnpaid(int $cutoff): int {
    global $connection;
    if(!kzmIsManager()||$cutoff<1)throw new DomainException('دسترسی ندارید.');
    kzmRequirePaymentSchema();kzmRRequireSchema();kzmReferralEnsureSchema();
    $tx=false;
    try{
        $connection->begin_transaction();$tx=true;
        // Lock matching invoices before touching child records. Payment claims
        // lock the same pays row; a payment cannot be approved and deleted together.
        $condition=kzmAppleUnpaidCondition();
        $rows=kzmRRows("SELECT p.id FROM pays p JOIN appleid_orders a ON a.pay_id=p.id WHERE ".$condition." AND p.id<=? ORDER BY p.id FOR UPDATE",'i',$cutoff);
        $ids=array_map(fn($r)=>(int)$r['id'],$rows);
        $deleted=0;
        foreach(array_chunk($ids,200) as $chunk){
            $marks=implode(',',array_fill(0,count($chunk),'?'));
            $types=str_repeat('i',count($chunk));
            kzmAppleExec("DELETE FROM kzm_payment_log WHERE pay_id IN ($marks)",$types,...$chunk);
            $n=kzmAppleExec("DELETE FROM appleid_orders WHERE pay_id IN ($marks)",$types,...$chunk);
            if($n!==count($chunk))throw new RuntimeException('Apple unpaid detail cleanup conflict');
            $n=kzmAppleExec("DELETE FROM pays WHERE type='APPLE_ID' AND state IN ('pending','have_sent','declined','cancelled') AND id IN ($marks)",$types,...$chunk);
            if($n!==count($chunk))throw new RuntimeException('Apple unpaid cleanup conflict');
            $deleted+=$n;
        }
        $connection->commit();$tx=false;
        return $deleted;
    }catch(Throwable $e){if($tx)$connection->rollback();throw $e;}
}
function kzmAppleAdminQueue(bool $all=false,bool $archived=false,string $notice=''): void {
    $filter=$all||$archived?'':"AND (p.state IN ('have_sent','review_required','sending_receipt','processing') OR (p.state IN ('approved','paid','paid_with_wallet') AND a.status NOT IN ('delivered','handed_off')))";
    $archive=$archived?'IS NOT NULL':'IS NULL';
    $orders=kzmRRows("SELECT p.*,a.kind AS apple_kind,a.status AS apple_status FROM pays p JOIN appleid_orders a ON a.pay_id=p.id
        WHERE p.type='APPLE_ID' AND a.order_archived_at $archive ".$filter." ORDER BY p.id DESC LIMIT 20");
    $rows=[];
    foreach($orders as $p)$rows[]=kzmAppleKey('#'.$p['id'].' | '.kzmAppleStatus($p).' | '.$p['user_id'],'kzmApple:manage:'.$p['hash_id']);
    if(!$archived){
        $rows[]=kzmAppleKey($all?'⏳ فقط نیازمند اقدام':'📚 همه سفارش‌ها',$all?'kzmApple:queue':'kzmApple:queueAll');
        $rows[]=kzmAppleKey('💳 پرداخت‌ها','kzmApple:payments');
        $rows[]=kzmAppleKey('🗑 حذف کامل سفارش‌ها و پرداخت‌ها','kzmApple:cleanOrders','danger');
        $rows[]=kzmAppleKey('🗑 پاکسازی کامل سوابق پرداخت اپل آیدی','kzmApple:cleanPayments','danger');
        $rows[]=kzmAppleKey('🗑 حذف دائمی پرداخت‌های در انتظار','kzmApple:deleteUnpaid','danger');
    }else $rows[]=kzmAppleKey('🔙 سفارش‌ها','kzmApple:queueAll','danger');
    $rows[]=kzmAppleKey('👤 جستجو با آیدی کاربر','kzmApple:findUser');
    $rows[]=kzmAppleKey('🔙 مدیریت اپل آیدی','kzmApple:admin','danger');
    kzmAppleShow(($notice!==''?$notice."\n\n":'').($orders?($archived?'📚 سفارش‌های بایگانی‌شده':'📦 آخرین ۲۰ سفارش'):'سفارشی در این بخش نیست.'),$rows);
}
function kzmAppleAdminPayments(bool $archived=false,string $notice=''): void {
    $archive=$archived?'IS NOT NULL':'IS NULL';
    $payments=kzmRRows("SELECT p.*,a.kind AS apple_kind,a.status AS apple_status FROM pays p JOIN appleid_orders a ON a.pay_id=p.id WHERE p.type='APPLE_ID' AND a.payment_archived_at $archive ORDER BY p.id DESC LIMIT 20");
    $rows=[];
    foreach($payments as $p)$rows[]=kzmAppleKey('#'.$p['id'].' | '.kzmAppleStatus($p).' | '.kzmRMoney((int)$p['price']),'kzmApple:manage:'.$p['hash_id']);
    if(!$archived){
        $rows[]=kzmAppleKey('🗑 پاکسازی کامل سوابق پرداخت اپل آیدی','kzmApple:cleanPayments','danger');
        $rows[]=kzmAppleKey('🗑 حذف دائمی پرداخت‌های در انتظار','kzmApple:deleteUnpaid','danger');
    }else $rows[]=kzmAppleKey('🔙 پرداخت‌ها','kzmApple:payments','danger');
    $rows[]=kzmAppleKey('🔙 سفارش‌ها','kzmApple:queueAll','danger');
    kzmAppleShow(($notice!==''?$notice."\n\n":'').($payments?($archived?'📚 پرداخت‌های بایگانی‌شده':'💳 آخرین ۲۰ پرداخت'):'پرداختی در این بخش نیست.'),$rows);
}
function kzmAppleAdminDetail(array $p,bool $edit=true): void {
    $rows=[];
    if($p['state']==='have_sent'&&kzmIsManager())$rows[]=kzmAppleKey('💳 مشاهده تصویر رسید','kzmApple:receipt:'.$p['hash_id']);
    if(kzmIsManager()&&kzmAppleIsPaid($p)&&in_array($p['apple_status'],['paid','ready'],true))
        $rows[]=kzmAppleKey('✅ نهایی‌کردن پرداخت قدیمی','kzmApple:confirmDone:'.$p['hash_id'],'success');
    $rows[]=[['text'=>'💬 پیوی مشتری','url'=>'tg://user?id='.$p['user_id']]];
    if(kzmIsManager())$rows[]=kzmAppleKey('🔙 پرداخت‌ها','kzmApple:queue','danger');
    else $rows[]=kzmAppleKey('🔙 منوی اصلی','mainMenu','danger');
    kzmAppleShow(kzmAppleOrderText($p,true)."\n👤 آیدی کاربر: ".$p['user_id'],$rows,$edit);
}
function kzmAppleViewReceipt(array $p): void {
    if($p['state']!=='have_sent')throw new DomainException('رسید در انتظار تأیید نیست.');
    $log=kzmRRows('SELECT detail FROM kzm_payment_log WHERE pay_id=?','i',(int)$p['id'])[0]??[];
    $meta=json_decode($log['detail']??'',true);$file=$meta['receipt_file_id']??null;
    if(!$file)throw new DomainException('تصویر رسید در دسترس نیست؛ پیام اصلی پشتیبان را بررسی کنید.');
    // Non-manager receipt operators must use the original bound approval message.
    if(!kzmIsManager())throw new DomainException('برای تأیید یا رد، از پیام اصلی رسید استفاده کنید.');
    $r=sendPhoto($file,kzmAppleReceiptCaption($p),kzmAppleReceiptKeys($p['hash_id']),null);
    if(empty($r->ok))throw new RuntimeException('Apple receipt display failed');
}
// All handlers below run after the original private-chat, phone and channel gates.
function kzmAppleDispatch(): void {
    global $data,$text,$update,$userInfo,$chat_id,$chat_type,$from_id,$mainValues,$buttonValues,$botState;
    $step=(string)($userInfo['step']??'');$callback=isset($update->callback_query);
    $action=$callback && str_starts_with((string)$data,'kzmApple:');
    $input=!$callback && preg_match('/^kzmApple(?:Price:(?:personal|random|email)|Receipt:[a-f0-9]{24}|Coupon:[a-f0-9]{24}|FindUser)$/D',$step);
    $legacy=!$callback&&!$input&&str_starts_with($step,'kzmApple');
    if(!$action&&!$input&&!$legacy)return;
    if((string)$chat_id!==(string)$from_id||($chat_type??'private')!=='private')kzmStop('لطفاً در گفتگوی خصوصی اقدام کنید.');
    if(($input||$legacy)&&preg_match('/^\/start(?:\s|$|@)/D',(string)$text)){setUser();return;}
    if($legacy){
        setUser();
        sendMessage('فروشگاه به‌روزرسانی شد. لطفاً از منوی اصلی دوباره وارد فروشگاه شوید.',kzmAppleKeys([kzmAppleKey('🔙 منوی اصلی','mainMenu','danger')]),null);
        exit;
    }
    $manager=kzmIsManager();$uid=(string)$from_id;
    $adminInput=$input && preg_match('/^kzmApple(?:Price:|FindUser$)/D',$step);
    $adminAction=$action && preg_match('/^kzmApple:(?:admin$|toggleStore$|price:|queue(?:All)?$|archivedOrders$|payments(?:Archived)?$|clean(?:Orders|Payments)$|clean:|deleteUnpaid(?::|$)|findUser$|confirmDone:|done:|receipt:)/D',$data);
    if(($adminInput||$adminAction)&&!$manager)kzmStop('دسترسی ندارید.');
    if($action && preg_match('/^kzmApple:(?:approve|reject|manage):/D',$data) && !receiptOperator())kzmStop('دسترسی ندارید.');
    try{
        if(!kzmAppleCheckSchema()){
            if(!$manager)throw new DomainException('فروشگاه در حال راه‌اندازی است.');
            kzmAppleEnsureSchema();
        }
        if($input){
            if($text===($buttonValues['cancel']??'')||$text===($buttonValues['back_to_main']??'')){
                setUser();if($adminInput)kzmAppleAdmin(false);else kzmAppleMenu();exit;
            }
            if(preg_match('/^kzmApplePrice:(personal|random|email)$/D',$step,$m)){
                $price=kzmAppleParsePrice((string)$text);
                if($price===null||($m[1]!=='email'&&$price===0))throw new DomainException('مبلغ صحیح را به تومان وارد کنید (حداکثر یک میلیارد).');
                setSettings(kzmApplePriceFields()[$m[1]],$price);setUser();kzmAppleAdmin(false);exit;
            }
            if(preg_match('/^kzmAppleReceipt:([a-f0-9]{24})$/D',$step,$m)){kzmAppleSubmitReceipt($m[1]);exit;}
            if(preg_match('/^kzmAppleCoupon:([a-f0-9]{24})$/D',$step,$m)){
                kzmAppleRequireSale();$p=kzmAppleOrder($m[1],$uid);
                if(kzmRFixedAgent($userInfo))throw new DomainException('تخفیف همکار ثابت است.');
                $coupon=trim((string)$text);if($coupon===''||strlen($coupon)>100)throw new DomainException('کد تخفیف معتبر نیست.');
                $r=kzmRCoupon((int)$p['id'],$coupon,'APPLE_ID');setUser();kzmAppleInvoice(kzmAppleOrder($m[1],$uid),false,$r['message']);exit;
            }
            if($step==='kzmAppleFindUser'){
                $id=trim((string)$text);if(!preg_match('/^[1-9][0-9]{0,18}$/D',$id))throw new DomainException('آیدی عددی معتبر وارد کنید.');
                $orders=kzmRRows("SELECT p.*,a.kind AS apple_kind,a.status AS apple_status FROM pays p JOIN appleid_orders a ON a.pay_id=p.id WHERE p.type='APPLE_ID' AND p.user_id=? ORDER BY p.id DESC LIMIT 20",'s',$id);
                $keys=[];foreach($orders as $p)$keys[]=kzmAppleKey('#'.$p['id'].' | '.kzmAppleStatus($p),'kzmApple:manage:'.$p['hash_id']);
                $keys[]=kzmAppleKey('🔙 بازگشت','kzmApple:queue','danger');setUser();kzmAppleShow($orders?'سفارش‌های کاربر '.$id:'سفارشی یافت نشد.',$keys,false);exit;
            }
            throw new DomainException('درخواست معتبر نیست.');
        }
        // Do not let a forged callback reset an unrelated flow for a user without access.
        setUser();setUser('', 'temp');
        switch($data){
            case 'kzmApple:menu': kzmAppleMenu();break;
            case 'kzmApple:admin': kzmAppleAdmin();break;
            case 'kzmApple:toggleStore':
                $mode=$botState['appleStoreEnabled']??'off';
                if($mode==='on')setSettings('appleStoreEnabled','off');
                else {
                    kzmAppleEnsureSchema();
                    if(kzmApplePrice('personal')<1||kzmApplePrice('random')<1)throw new DomainException('ابتدا قیمت هر دو محصول را مشخص کنید.');
                    kzmAppleSupportDestination();
                    // First click makes real checkout available ONLY to managers;
                    // second click publishes it to customers.
                    setSettings('appleStoreEnabled',$mode==='test'?'on':'test');
                }
                kzmAppleAdmin();break;
            case 'kzmApple:personal':
                kzmAppleRequireSale();
                kzmAppleShow($mainValues['apple_select_email'],[
                    kzmAppleKey($buttonValues['apple_have_email'],'kzmApple:personalEmail','success'),
                    kzmAppleKey($buttonValues['apple_need_email'],'kzmApple:newEmail','success'),
                    kzmAppleKey('🔙 بازگشت','kzmApple:menu','danger')]);break;
            case 'kzmApple:personalEmail':
                kzmAppleInvoice(kzmAppleNewOrder('personal'),true,$mainValues['apple_email_info']);break;
            case 'kzmApple:newEmail':
                kzmAppleInvoice(kzmAppleNewOrder('new_email'),true,$mainValues['apple_new_email_info']);break;
            case 'kzmApple:random': kzmAppleInvoice(kzmAppleNewOrder('random'),true,$mainValues['apple_random_info']);break;
            case 'kzmApple:orders': kzmAppleCustomerOrders();break;
            case 'kzmApple:queue': kzmAppleAdminQueue();break;
            case 'kzmApple:queueAll': kzmAppleAdminQueue(true);break;
            case 'kzmApple:archivedOrders': kzmAppleAdminQueue(true,true);break;
            case 'kzmApple:payments': kzmAppleAdminPayments();break;
            case 'kzmApple:paymentsArchived': kzmAppleAdminPayments(true);break;
            case 'kzmApple:cleanOrders': kzmAppleArchiveConfirm('orders');break;
            case 'kzmApple:cleanPayments': kzmAppleArchiveConfirm('payments');break;
            case 'kzmApple:deleteUnpaid': kzmAppleDeleteUnpaidConfirm();break;
            case 'kzmApple:findUser': setUser('kzmAppleFindUser');kzmAppleShow('آیدی عددی کاربر را ارسال کنید.',[kzmAppleKey('❌ انصراف','kzmApple:queue','danger')]);break;
            default:
                if(preg_match('/^kzmApple:deleteUnpaid:([1-9][0-9]{0,9})$/D',$data,$m)){
                    $n=kzmAppleDeleteUnpaid((int)$m[1]);
                    kzmAppleAdminPayments(false,'✅ '.$n.' پرداخت ناتمام برای همیشه حذف شد.');break;
                }
                if(preg_match('/^kzmApple:clean:(orders|payments):([1-9][0-9]{0,9})$/D',$data,$m)){
                    $n=kzmAppleArchive($m[1],(int)$m[2]);
                    $notice='✅ '.$n.' مورد برای همیشه حذف شد.';
                    if($m[1]==='orders')kzmAppleAdminQueue(true,false,$notice);else kzmAppleAdminPayments(false,$notice);
                    break;
                }
                if(preg_match('/^kzmApple:price:(personal|random|email)$/D',$data,$m)){
                    setUser('kzmApplePrice:'.$m[1]);kzmAppleShow('قیمت جدید به تومان:'.($m[1]==='email'?"\nصفر یعنی بدون هزینه جداگانه.":''),[kzmAppleKey('❌ انصراف','kzmApple:admin','danger')]);break;
                }
                if(!preg_match('/^kzmApple:(detail|wallet|card|coupon|cancel|collect|approve|reject|manage|receipt|confirmDone|done):([a-f0-9]{24})$/D',$data,$m))
                    throw new DomainException('گزینه معتبر نیست.');
                $op=$m[1];$hash=$m[2];
                $customer=in_array($op,['detail','wallet','card','coupon','cancel','collect'],true);
                $p=kzmAppleOrder($hash,$customer?$uid:null);
                switch($op){
                    case 'detail':kzmAppleCustomerDetail($p);break;
                    case 'wallet':kzmApplePay($hash,'wallet');break;
                    case 'card':kzmAppleCardPrompt($p);break;
                    case 'coupon':
                        kzmAppleRequireSale();
                        if($p['state']!=='pending'||(int)$p['price']!==(int)$p['initial_net']||kzmRFixedAgent($userInfo))throw new DomainException('کد تخفیف قابل اعمال نیست.');
                        setUser('kzmAppleCoupon:'.$hash);kzmAppleShow('کد تخفیف را ارسال کنید.',[kzmAppleKey('🔙 برگشت','kzmApple:detail:'.$hash,'danger')]);break;
                    case 'cancel':kzmAppleCancel($p);break;
                    case 'collect':kzmAppleCustomerDetail($p);break;
                    case 'approve':kzmApplePay($hash,'card');break;
                    case 'reject':kzmAppleReject($hash);break;
                    case 'manage':kzmAppleAdminDetail($p);break;
                    case 'receipt':kzmAppleViewReceipt($p);break;
                    case 'confirmDone':
                        if(!kzmAppleIsPaid($p)||!in_array($p['apple_status'],['paid','ready'],true))throw new DomainException('این پرداخت نیاز به نهایی‌سازی ندارد.');
                        kzmAppleShow('پرداخت این خرید قدیمی قبلاً ثبت شده است. با تأیید، باشگاه مشتریان و پورسانت آن نهایی می‌شود و پیگیری تحویل با ادمین خواهد بود.',[
                            kzmAppleKey('✅ تأیید','kzmApple:done:'.$hash,'success'),
                            kzmAppleKey('❌ انصراف','kzmApple:manage:'.$hash,'danger')]);break;
                    case 'done':
                        kzmAppleCloseLegacy($hash);
                        kzmAppleAdminDetail(kzmAppleOrder($hash));break;
                }
        }
        exit;
    }catch(DomainException $e){kzmStop($e->getMessage());}
    catch(Throwable $e){error_log('KZM Apple error: '.get_class($e).' code='.$e->getCode());kzmStop('انجام عملیات ممکن نشد؛ وضعیت سفارش را بررسی کنید و در صورت پرداخت دوباره پرداخت نکنید.');}
}
