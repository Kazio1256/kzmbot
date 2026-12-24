<?php if(!defined('MIDGARD_WEB_ENTRY')){http_response_code(404);exit;} ?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#11182c"><meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="MIDGARD">
<title>فروشگاه MIDGARD | اتصال هوشمند</title>
<link rel="manifest" href="/manifest.webmanifest"><link rel="apple-touch-icon" href="/assets/apple-touch-icon.png"><link rel="icon" type="image/png" sizes="192x192" href="/assets/icon-192.png">
<link rel="stylesheet" href="/assets/style.css"><script defer src="/assets/app.js"></script>
</head>
<body>
<header class="topbar"><div class="shell head">
<a href="/" class="brand"><img src="/assets/icon-192.png" width="47" height="47" alt=""><span><b>MIDGARD</b><small>اتصال هوشمند</small></span></a>
<nav aria-label="منوی اصلی"><?php foreach($nav as $k=>$label): ?><a href="/?page=<?=e($k)?>" <?= $page===$k?'aria-current="page"':''?>><?=e($label)?></a><?php endforeach;?></nav>
<a class="button secondary small" href="/?page=<?=$u?'account':'login'?>"><?=$u?'حساب کاربری':'ورود با تلگرام'?></a>
</div></header>
<main class="shell">
<?php if($notice!==''):?><div class="notice" role="status"><?=e($notice)?></div><?php endif;?>
<?php if($page==='home'):?>
<section class="hero">
<div><span class="overline">MIDGARD NETWORK</span><h1>اتصال هوشمند،<br><em>بدون محدودیت.</em></h1><p>اشتراک اینترنت و خدمات دیجیتال خود را انتخاب کنید. حساب، کیف پول و اشتراک‌های شما با ربات تلگرام مشترک هستند.</p>
<div class="buttons"><a class="button" href="/?page=vpn">مشاهده پلن‌ها</a><a class="button secondary" href="/?page=account">مدیریت اشتراک</a></div></div>
<div class="orb" aria-hidden="true"><div class="orbit o1"></div><div class="orbit o2"></div><div class="orbit o3"></div><img src="/assets/icon-512.png" alt=""></div>
</section>
<section class="strip"><div><b>یک حساب مشترک</b><small>اتصال به ربات تلگرام</small></div><div><b>کیف پول یکپارچه</b><small>پرداخت مستقیم در سایت</small></div><div><b>نصب روی گوشی</b><small>وب‌اپ برای آیفون و اندروید</small></div></section>
<div class="section-title"><h2>فروشگاه</h2><p>سرویس مورد نیاز خود را انتخاب کنید.</p></div>
<div class="grid three">
<a class="tile" href="/?page=vpn"><span class="symbol">VPN</span><h3>اشتراک VPN</h3><p>پلن‌های فعال، تمدید و افزایش حجم</p><span class="link">مشاهده پلن‌ها ←</span></a>
<a class="tile" href="/?page=digital"><span class="symbol">AI</span><h3>خدمات دیجیتال</h3><p>هوش مصنوعی، موزیک، تلگرام، شماره مجازی و اپل آیدی</p><span class="link">مشاهده خدمات ←</span></a>
<a class="tile" href="/?page=account"><span class="symbol">◈</span><h3>اشتراک‌های من</h3><p>موجودی کیف پول و سوابق اشتراک‌ها</p><span class="link">ورود به حساب ←</span></a>
</div>
<?php elseif($page==='vpn'):?>
<div class="section-title"><h1>اشتراک VPN</h1><p><?=$u?'قیمت‌ها با تخفیف فعلی حساب شما محاسبه شده‌اند.':'برای مشاهده قیمت اختصاصی با تخفیف، وارد حساب شوید.'?></p></div>
<?php if(!$plans):?><div class="tile empty">در حال حاضر پلن فعالی برای فروش وجود ندارد.</div><?php else:?>
<div class="filter"><label for="duration">مدت اشتراک</label><select id="duration"><option value="">همه پلن‌ها</option><?php foreach(array_unique(array_column($plans,'days')) as $d):?><option value="<?=e($d)?>"><?=e($d)?> روز</option><?php endforeach;?></select></div>
<div class="grid three" id="plans"><?php foreach($plans as $p):?>
<article class="tile plan" data-days="<?=e($p['days'])?>"><div class="plan-top"><span><?=e($p['server'])?></span><span class="pill"><?=e($p['category'])?></span></div><h3><?=e($p['title'])?></h3><div class="spec"><div><strong><?=e($p['volume'])?></strong><small>گیگابایت</small></div><div><strong><?=e($p['days'])?></strong><small>روز</small></div></div><div class="price"><?=e(money($p['net_price']??$p['price']))?></div><?php if($u):?><form method="post" class="action-form name-form"><?=csrf()?><input type="hidden" name="request_key" value="<?=e(bin2hex(random_bytes(16)))?>"><input type="hidden" name="action" value="buy"><input type="hidden" name="value" value="<?=e($p['id'])?>"><label>نام اشتراک (۳ تا ۲۰ کاراکتر)<input name="service_name" type="text" minlength="3" maxlength="20" dir="auto" placeholder="نام اشتراک" autocomplete="off"></label><small>یک نام برای این اشتراک وارد کنید و سپس دریافت فاکتور خرید را بزنید.</small><small>خالی بگذارید تا نام تصادفی ۱۰ رقمی انتخاب شود.</small><button class="button" type="submit">دریافت فاکتور خرید</button></form><?php else:?><a class="button" href="/?page=login">ورود و خرید</a><?php endif;?></article>
<?php endforeach;?></div><?php endif;?>
<?php elseif($page==='install'):?>
<div class="section-title"><h1>نصب وب برنامه</h1><p>فروشگاه MIDGARD را روی گوشی یا کامپیوتر خود نصب کنید.</p></div><section class="tile login"><img src="/assets/icon-192.png" width="96" height="96" alt="MIDGARD"><h2>نصب MIDGARD</h2><button class="button" id="install-page" type="button" hidden>نصب وب برنامه</button><h3>آیفون</h3><p>در Safari گزینه Share و سپس Add to Home Screen را انتخاب کنید.</p><h3>اندروید</h3><p>در Chrome از منو گزینه Install app یا Add to Home screen را انتخاب کنید.</p><h3>ویندوز</h3><p>در Google Chrome از منوی سه‌نقطه، بخش Cast, save, and share و سپس Install page as app را انتخاب کنید.</p><p>در Microsoft Edge از منوی سه‌نقطه، بخش Apps و سپس Install this site as an app را انتخاب کنید.</p></section>
<?php elseif($page==='digital'):?>
<div class="section-title"><h1>خدمات دیجیتال</h1><p>این خدمات هنوز برای پرداخت وب فعال نشده‌اند.</p></div>
<div class="grid three">
<?php if($sales&&($botState['appleStoreEnabled']??'off')==='on'):foreach(['personal'=>'اپل آیدی اختصاصی','random'=>'اپل آیدی آماده'] as $kind=>$name):?>
<article class="tile"><span class="symbol">ID</span><h3><?=e($name)?></h3><p>ثبت سفارش و تحویل با هماهنگی پشتیبانی</p><?php if($u):?><p>فروش وب این محصول به‌زودی فعال می‌شود.</p><?php else:?><a class="button" href="/?page=login">ورود و خرید</a><?php endif;?></article>
<?php endforeach;endif;?>
<?php foreach($digital as $p):if(!isset(mwDigitalNames()[$p['category']]))continue;?>
<article class="tile"><span class="symbol"><?=e(strtoupper(substr($p['category'],0,2)))?></span><h3><?=e(mwDigitalNames()[$p['category']])?></h3><p><?=e($p['title'])?></p><div class="price ltr">$<?=e(number_format((int)$p['usd_cents']/100,2))?></div><?php if($u):?><p>فروش وب این محصول به‌زودی فعال می‌شود.</p><?php else:?><a class="button" href="/?page=login">ورود و خرید</a><?php endif;?></article>
<?php endforeach;?>
</div>
<?php if(!$digital&&(!$sales||($botState['appleStoreEnabled']??'off')!=='on')):?><div class="tile empty">خدمات دیجیتال فعلاً فعال نیستند.</div><?php endif;?>
<?php elseif($page==='login'):?>
<section class="login tile"><span class="symbol">↗</span><h1>ورود به MIDGARD</h1><p>به جای رمز عبور، یک کد یک‌بارمصرف از ربات رسمی دریافت کنید.</p>
<ol><li>ربات رسمی را باز کنید و روی Start بزنید.</li><li>کد ۳۲ کاراکتری را کپی کرده و همینجا وارد کنید.</li></ol>
<a class="button secondary" href="<?=e($botUrl.'?start=web_login')?>" target="_blank" rel="noopener noreferrer">دریافت کد از تلگرام</a>
<form method="post" class="loginform"><?=csrf()?><input type="hidden" name="action" value="login"><label for="code">کد ورود</label><input id="code" name="value" type="text" required maxlength="32" minlength="32" pattern="[a-f0-9]{32}" dir="ltr" spellcheck="false" autocomplete="one-time-code" placeholder="کد را وارد کنید"><button class="button" type="submit">ورود به حساب</button></form>
<p class="muted">اعتبار کد: ۵ دقیقه. پس از ورود، نشست تا ۹۰ روز با تمدید روزانه حفظ می‌شود. مشتری جدید ابتدا ثبت‌نام و شرایط عضویت را در ربات تکمیل کند.</p></section>
<?php elseif($page==='service'&&$u&&$liveOrder):?>
<div class="section-title"><h1><?=e($liveOrder['remark'])?></h1><p>وضعیت لحظه‌ای اشتراک در مرزبان</p><a class="link" href="/?page=account">بازگشت به حساب ←</a></div>
<article class="tile">
<?php if($live):$status=['active'=>'فعال','disabled'=>'غیرفعال','expired'=>'منقضی','limited'=>'حجم تمام شده','on_hold'=>'در انتظار شروع'];$pct=$live['limit']>0?min(100,round(100*$live['used']/$live['limit'])):0;?>
<h3><?=e($status[$live['status']]??'نامشخص')?></h3>
<div class="spec"><div><strong><?=e(round($live['used']/1073741824,2))?></strong><small>مصرف‌شده (گیگ)</small></div><div><strong><?=$live['limit']>0?e(round(max(0,$live['limit']-$live['used'])/1073741824,2)):'نامحدود'?></strong><small>باقی‌مانده (گیگ)</small></div></div>
<?php if($live['limit']>0):?><label for="usage">مصرف <?=e($pct)?>٪</label><progress id="usage" max="100" value="<?=e($pct)?>"></progress><?php endif;?>
<p>آخرین اتصال: <?=e($live['last_online'])?></p>
<p>زمان باقی‌مانده: <?=$live['expire']>0?e(max(0,ceil(($live['expire']-time())/86400))).' روز':'بدون تاریخ انقضای مشخص'?></p>
<?php else:?><p>اطلاعات زنده فعلاً در دسترس نیست یا درخواست‌ها با فاصله کم ارسال شده‌اند. چند ثانیه بعد دوباره تلاش کنید.</p><?php endif;?>
<?php if($live&&($botState['subLinkState']??'off')==='on'&&preg_match('~^https://~i',$live['subscription'])):?><label>لینک اشتراک</label><textarea readonly dir="ltr" rows="2"><?=e($live['subscription'])?></textarea><?=mwQrImage($live['subscription'])?><?php endif;?>
<?php if($live&&($botState['configLinkState']??'off')==='on'):foreach(array_slice($live['links'],0,10) as $ln):if(is_string($ln)&&preg_match('~^(?:vmess|vless|trojan|ss)://~i',$ln)):?><textarea readonly dir="ltr" rows="2"><?=e($ln)?></textarea><?=mwQrImage($ln)?><?php endif;endforeach;endif;?>
<div class="service-actions">
<?php foreach(['revoke'=>'🔗 قطع لینک قبلی و دریافت لینک جدید','delete'=>'🗑 حذف کانفیگ'] as $act=>$label):if($act==='revoke'&&($botState['renewConfigLinkState']??'off')!=='on')continue;?>
<details><summary class="button secondary"><?=e($label)?></summary><p><?=$act==='delete'?'اشتراک و حجم و زمان باقی‌مانده برای همیشه حذف می‌شوند؛ مبلغی بازگردانده نمی‌شود.':'لینک قبلی و دسترسی‌های وابسته به آن ممکن است از کار بیفتند.'?></p><form method="post" class="action-form"><?=csrf()?><input type="hidden" name="action" value="<?=e($act)?>"><input type="hidden" name="value" value="<?=e($liveOrder['id'])?>"><input type="hidden" name="confirm" value="yes"><button class="button danger" type="submit">تأیید <?=e($label)?></button></form></details>
<?php endforeach;?></div>
<div class="buttons"><?=actionForm('auto_on',(string)$liveOrder['id'],'فعال‌سازی تمدید خودکار','button secondary')?><?=actionForm('auto_off',(string)$liveOrder['id'],'غیرفعال‌سازی تمدید خودکار','button secondary')?></div>
</article>
<?php if($renewPlans||$volumePlans||$dayPlans):?><div class="section-title"><h2>تمدید و افزایش</h2></div><div class="grid three">
<?php foreach($renewPlans as $r):?><article class="tile"><h3><?=e($r['title'])?></h3><p><?=e($r['volume'])?> گیگ | <?=e($r['days'])?> روز</p><p><?=e(money($r['net_price']))?></p><?=actionForm('renew',$liveOrder['id'].'_'.$r['id'],'فاکتور تمدید')?></article><?php endforeach;?>
<?php foreach(['volume'=>$volumePlans,'day'=>$dayPlans] as $kind=>$rows):foreach($rows as $r):?><article class="tile"><h3><?=e($r['volume'])?> <?=$kind==='volume'?'گیگ حجم':'روز زمان'?></h3><p><?=e(money($r['net_price']))?></p><?=actionForm($kind,$liveOrder['id'].'_'.$r['id'],'دریافت فاکتور')?></article><?php endforeach;endforeach;?></div><?php endif;?>
<?php elseif($page==='checkout'&&$checkout):?>
<div class="section-title"><h1>فاکتور خرید</h1></div><section class="tile login"><h2><?=e($checkout['web_title'])?></h2><p>مبلغ نهایی: <strong><?=e(money($checkout['price']))?></strong></p><p>موجودی: <?=e(money($u['wallet']))?></p>
<?php if($checkout['state']==='pending'):?>
<?php if((int)$checkout['web_card_issued']===0):?>
<?php if(in_array($checkout['type'],['BUY_SUB','RENEW_ACCOUNT'],true)&&!kzmRFixedAgent($userInfo)):?><form method="post" class="loginform"><?=csrf()?><input type="hidden" name="action" value="coupon"><input type="hidden" name="value" value="<?=e($checkout['hash_id'])?>"><label>کد تخفیف</label><input name="coupon" maxlength="100" required><button class="button secondary">اعمال کد</button></form><?php endif;?>
<?php if($checkout['type']!=='INCREASE_WALLET'&&($botState['walletState']??'')==='on'):?><?=actionForm('walletpay',$checkout['hash_id'],'پرداخت مستقیم با کیف پول')?><?php endif;?>
<?php if(($botState['cartToCartState']??'')==='on'):?><?=actionForm('card',$checkout['hash_id'],'پرداخت کارت به کارت','button secondary')?><?php endif;?>
<p class="muted">پس از دریافت شماره کارت، پرداخت مجدد با کیف پول برای همین فاکتور غیرفعال می‌شود.</p>
<?php else:?>
<p>مبلغ دقیق فاکتور را به یکی از کارت‌های فعال زیر واریز و تصویر رسید را آپلود کنید. اگر قبلاً پرداخت کرده‌اید دوباره واریز نکنید.</p>
<?php foreach($cards as $c):?><div class="tile"><b dir="ltr"><?=e($c['display'])?></b><span><?=e($c['holder'])?></span></div><?php endforeach;?>
<form method="post" enctype="multipart/form-data" class="loginform"><?=csrf()?><input type="hidden" name="action" value="receipt"><input type="hidden" name="value" value="<?=e($checkout['hash_id'])?>"><label>تصویر رسید (JPEG یا PNG، حداکثر ۵ مگابایت)</label><input name="receipt" type="file" accept="image/jpeg,image/png" required><button class="button">ارسال رسید به پشتیبان</button></form>
<?php endif;?>
<?php elseif(in_array($checkout['state'],['approved','paid_with_wallet'],true)):?><div class="notice">پرداخت تأیید شده است.</div><a class="button" href="/?page=account">مشاهده حساب و سرویس‌ها</a>
<?php elseif($checkout['state']==='declined'):?><div class="notice">رسید رد شده؛ با پشتیبانی تماس بگیرید.</div>
<?php else:?><div class="notice">سفارش در انتظار بررسی یا پردازش است. دوباره پرداخت نکنید.</div><a class="button secondary" href="/?page=checkout&amp;hash=<?=e($checkout['hash_id'])?>">بروزرسانی وضعیت</a><?php endif;?>
</section>
<?php elseif($page==='club'&&$club):?><div class="section-title"><h1>باشگاه مشتریان</h1></div><article class="tile"><h2><?=e($club['rate'])?>٪ تخفیف فعلی</h2><p>خرید مؤثر: <?=e(money($club['spend']))?></p><p>قیمت نهایی بر اساس پلن و تنظیمات باشگاه محاسبه می‌شود.</p></article><article class="tile"><h3>معرفی دوستان</h3><p>تعداد معرفی: <?=e($club['invites'])?></p><p>پورسانت واریزشده: <?=e(money($club['ref_total']))?></p><label>لینک معرفی (برای ورود اولیه دوستان در تلگرام)</label><textarea readonly dir="ltr" rows="2"><?=e($botUrl.'?start='.$u['userid'])?></textarea></article>
<?php elseif($page==='account'&&$u):?>
<div class="section-title account-title"><div><h1>سلام، <?=e(strip_tags(html_entity_decode($u['name'],ENT_QUOTES,'UTF-8')))?></h1><p>حساب مشترک شما با ربات MIDGARD</p></div><div class="buttons"><?=actionForm('logout','','خروج','button secondary small')?><?=actionForm('logout_all','','خروج از همه دستگاه‌ها','button secondary small')?></div></div>
<div class="grid two"><article class="tile wallet"><span>موجودی کیف پول</span><h2><?=e(money($u['wallet']))?></h2><form method="post" class="loginform"><?=csrf()?><input type="hidden" name="request_key" value="<?=e(bin2hex(random_bytes(16)))?>"><input type="hidden" name="action" value="wallet"><label>مبلغ شارژ (تومان)</label><input name="value" type="number" min="5000" max="100000000" required><button class="button">دریافت فاکتور شارژ</button></form></article>
<article class="tile"><h3>باشگاه و معرفی دوستان</h3><p>تخفیف و پورسانت مطابق تنظیمات ربات</p><div class="buttons"><a class="button secondary" href="/?page=club">مشاهده تخفیف</a></div></article></div>
<div class="section-title"><h2>اشتراک‌های من</h2><p>این فهرست از دیتابیس ربات است؛ وضعیت و مصرف لحظه‌ای در صفحه اشتراک قابل بررسی است.</p></div>
<?php if(!$orders):?><div class="tile empty">اشتراکی در حساب شما ثبت نشده است. <a href="/?page=vpn">خرید اشتراک</a></div><?php else:?>
<div class="service-search"><label for="service-search">جست‌وجوی نام کانفیگ</label><input id="service-search" type="search" dir="auto" placeholder="نام کانفیگ را وارد کنید…" autocomplete="off"><small id="service-count" aria-live="polite"><?=count($orders)?> اشتراک</small></div><div class="grid two" id="service-list"><?php foreach($orders as $o):?><article class="tile service" data-service-name="<?=e($o['remark'])?>"><div class="plan-top"><b><?=e($o['remark'])?></b><span class="pill"><?=!empty($o['enabled'])?'تمدید خودکار روشن':'تمدید خودکار خاموش'?></span></div><p><?=e($o['title']??'اشتراک VPN')?></p><div class="muted">انقضای ثبت‌شده: <?=((int)$o['expire_date']>0?e(gmdate('Y-m-d',(int)$o['expire_date'])):'نامشخص')?></div><a class="button secondary" href="/?page=service&amp;id=<?=e($o['id'])?>">مشاهده وضعیت زنده</a></article><?php endforeach;?></div><p class="tile empty" id="service-no-results" hidden>اشتراکی با این نام پیدا نشد.</p><?php endif;?>
<div class="section-title"><h2>فاکتورهای وب</h2></div><div class="grid two"><?php foreach($webOrders as $w):?><article class="tile"><h3><?=e($w['title'])?></h3><p><?=e(money($w['price']))?></p><a class="button secondary" href="/?page=checkout&amp;hash=<?=e($w['hash_id'])?>">مشاهده وضعیت فاکتور</a></article><?php endforeach;?></div>
<div class="section-title"><h2>آخرین سفارش‌ها</h2></div>
<div class="tile tablewrap"><?php if(!$payments):?><p>هنوز سفارشی ثبت نشده است.</p><?php else:?>
<table><thead><tr><th>نوع سفارش</th><th>مبلغ</th><th>وضعیت</th><th>تاریخ</th></tr></thead><tbody>
<?php $states=['pending'=>'در انتظار پرداخت','have_sent'=>'رسید ارسال شده','sending_receipt'=>'در حال ارسال','processing'=>'در حال پردازش','approved'=>'تأیید شده','paid_with_wallet'=>'پرداخت با کیف پول','paid'=>'پرداخت شده','review_required'=>'نیازمند بررسی','declined'=>'رد شده','canceled'=>'لغو شده'];foreach($payments as $p):$type=match($p['type']){'BUY_SUB'=>'خرید VPN','RENEW_ACCOUNT','RENEW_SCONFIG'=>'تمدید','INCREASE_WALLET'=>'شارژ کیف پول','APPLE_ID'=>'اپل آیدی','DIGITAL_STORE'=>'خدمات دیجیتال',default=>str_starts_with((string)$p['type'],'INCREASE_')?'افزایش حجم/زمان':'سفارش'};?>
<tr><td><?=e($type)?></td><td><?=e(money($p['price']))?></td><td><span class="pill"><?=e($states[$p['state']]??'وضعیت دیگر')?></span></td><td class="ltr"><?=e(gmdate('Y-m-d',(int)$p['request_date']))?></td></tr><?php endforeach;?></tbody></table>
<?php endif;?></div>
<?php endif;?>
</main>
<footer class="shell footer"><div><b>MIDGARD</b><p>اتصال هوشمند</p></div><div class="buttons"><button class="button secondary small" id="install" type="button" hidden>نصب وب‌اپ</button><button class="button secondary small" id="install-help" type="button">راهنمای نصب وب برنامه</button><a class="button secondary small" href="https://t.me/Configsupporter" target="_blank" rel="noopener noreferrer">پشتیبانی</a></div><p hidden id="instructions">آیفون: در Safari منوی Share و سپس Add to Home Screen را انتخاب کنید. اندروید: در منوی Chrome گزینه Install app یا Add to Home screen را بزنید. ویندوز: در Chrome از بخش Cast, save, and share گزینه Install page as app یا در Edge از بخش Apps گزینه Install this site as an app را انتخاب کنید.</p></footer>
</body></html>
