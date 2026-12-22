<?php
// MIDGARD card display and manager-only settings. No payment state, amount,
// receipt approval, wallet, referral, discount or order record is modified here.
if(!defined('KZM_WEBHOOK_ENTRY')) return;

function kzmCardText(string $key,array $vars=[]): string {
    return strtr((string)($GLOBALS['cardValues'][$key]??''),$vars);
}
function kzmCardNumber($value): ?string {
    $value=trim(strtr((string)$value,[
        '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
        '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9'
    ]));
    if(!preg_match('/^[0-9 -]{16,24}$/D',$value))return null;
    $digits=str_replace([' ','-'],'',$value);
    return strlen($digits)===16?$digits:null;
}
function kzmCardHolderValid($holder): bool {
    return preg_match('/^[^\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}|]{2,80}$/uD',trim((string)$holder))===1;
}
function kzmCardRecords(?array $doc=null): array {
    $doc=$doc??($GLOBALS['paymentKeys']??[]);
    // The original bankAccount and holderName remain the primary card.
    $all=['p'=>['number'=>trim((string)($doc['bankAccount']??'')),
        'holder'=>trim((string)($doc['holderName']??'')),
        'enabled'=>empty($doc['primaryCardDisabled'])]];
    $extras=$doc['extraCards']??[];
    if(is_array($extras)){
        foreach($extras as $id=>$row){
            if(!is_string($id)||!preg_match('/^c[a-f0-9]{12}$/D',$id)||!is_array($row))continue;
            $all[$id]=['number'=>trim((string)($row['number']??'')),
                'holder'=>trim((string)($row['holder']??'')),
                'enabled'=>!empty($row['enabled'])];
        }
    }
    $n=0;
    foreach($all as $id=>&$card){
        $card['n']=++$n;
        $card['id']=$id;
        $card['digits']=kzmCardNumber($card['number']);
        $card['ready']=$card['digits']!==null&&($id==='p'?$card['holder']!=='':kzmCardHolderValid($card['holder']));
        $card['revision']=substr(hash('sha256',$id."\0".$card['number']."\0".$card['holder']."\0".(int)$card['enabled']),0,12);
        // Keep the original display format of existing valid ASCII card numbers.
        $card['display']=$card['digits']!==null&&preg_match('/^[0-9 -]{16,24}$/D',$card['number'])
            ?$card['number']:($card['digits']??$card['number']);
    }
    unset($card);
    return $all;
}
function kzmCardActive(?array $doc=null): array {
    return array_filter(kzmCardRecords($doc),static fn($c)=>$c['enabled']&&$c['ready']);
}
function kzmCardSelection(?string $id=null): ?array {
    $cards=kzmCardActive();
    if($id!==null){
        if(!isset($cards[$id]))return null;
        $c=$cards[$id];
    }else{
        $c=reset($cards);
        if($c===false)return null;
    }
    $c['number']=$c['display'];
    return $c;
}
function kzmCardSignature(string $step,string $uid): string {
    return substr(hash('sha256',$uid."\0".$step),0,16);
}
function kzmCardOtherRows(string $step): array {
    if(count(kzmCardActive())<2||($GLOBALS['botState']['cartToCartState']??'')!=='on')return [];
    return [[['text'=>kzmCardText('other'),'callback_data'=>'mc:u:other:'.kzmCardSignature($step,(string)$GLOBALS['from_id'])]]];
}
function kzmCardVpnPrompt(string $template,string $step,?string $id=null): void {
    global $mainValues,$cancelKey;
    $card=kzmCardSelection($id);
    if(!$card){sendMessage(kzmCardText('no_cards'),$cancelKey,null);return;}
    // Same template and same original reply keyboard; only the bank details
    // are selected. Inline and reply keyboards cannot coexist in one message.
    sendMessage(strtr($mainValues[$template],[
        'ACCOUNT-NUMBER'=>kzmREscape($card['number']),
        'HOLDER-NAME'=>kzmREscape($card['holder'])
    ]),$cancelKey,'HTML');
    $rows=kzmCardOtherRows($step);
    if($rows)sendMessage(kzmCardText('other_prompt'),json_encode(['inline_keyboard'=>$rows],JSON_UNESCAPED_UNICODE),null);
}
function kzmCardPaymentContext(string $step): array {
    global $from_id,$botState;
    if(($botState['cartToCartState']??'')!=='on')throw new DomainException(kzmCardText('unavailable'));
    if(preg_match('/^(increaseWalletWithCartToCart|payCustomWithCartToCart|payWithCartToCart|payRenewWithCartToCart|payIncreaseDayWithCartToCart|payIncreaseWithCartToCart)([A-Za-z0-9]{1,64})$/D',$step,$m)){
        $prefix=$m[1];$hash=$m[2];
        $types=[
            'increaseWalletWithCartToCart'=>'/^INCREASE_WALLET$/D',
            'payCustomWithCartToCart'=>'/^BUY_SUB$/D',
            'payWithCartToCart'=>'/^(BUY_SUB|RENEW_SCONFIG)$/D',
            'payRenewWithCartToCart'=>'/^RENEW_ACCOUNT$/D',
            'payIncreaseDayWithCartToCart'=>'/^INCREASE_DAY_[0-9]+_[0-9]+$/D',
            'payIncreaseWithCartToCart'=>'/^INCREASE_VOLUME_[0-9]+_[0-9]+$/D'
        ];
        $template=$prefix==='increaseWalletWithCartToCart'?'increase_wallet_cart_to_cart':
            (in_array($prefix,['payCustomWithCartToCart','payWithCartToCart'],true)?'buy_account_cart_to_cart':'renew_ccount_cart_to_cart');
        $kind='vpn';$type=$types[$prefix];
    }elseif(preg_match('/^kzmAppleReceipt:([a-f0-9]{24})$/D',$step,$m)){
        $hash=$m[1];$kind='apple';$type='/^APPLE_ID$/D';$template='';
    }elseif(preg_match('/^kdReceipt:([a-f0-9]{24})$/D',$step,$m)){
        $hash=$m[1];$kind='digital';$type='/^DIGITAL_STORE$/D';$template='';
    }else throw new DomainException(kzmCardText('stale'));
    $p=kzmPaymentRow($hash);
    if(!$p||(string)$p['user_id']!==(string)$from_id||$p['state']!=='pending'||!preg_match($type,(string)$p['type']))
        throw new DomainException(kzmCardText('stale'));
    if($kind==='apple'){
        kzmAppleRequireSale();
        $order=kzmAppleOrder($hash,(string)$from_id);
        if($order['state']!=='pending')throw new DomainException(kzmCardText('stale'));
    }elseif($kind==='digital'){
        $order=kzmDigitalOrder($hash,(string)$from_id);
        if($order['state']!=='pending'||(int)$order['card_issued_at']<=0||
            time()>(int)$order['card_issued_at']+1800||!kzmDigitalFullPrice($order))
            throw new DomainException(kzmCardText('unavailable'));
    }
    return ['kind'=>$kind,'hash'=>$hash,'template'=>$template,'step'=>$step];
}
function kzmCardListForBuyer(string $step): void {
    global $message_id,$from_id;
    $cards=kzmCardActive();
    if(!$cards)throw new DomainException(kzmCardText('no_cards'));
    $sig=kzmCardSignature($step,(string)$from_id);
    $rows=[];
    foreach($cards as $id=>$c){
        $rows[]=[['text'=>kzmCardText('customer_card',['{n}'=>(string)$c['n'],'{last}'=>'•••• '.substr($c['digits'],-4)]),
            'callback_data'=>'mc:u:use:'.$id.':'.$c['revision'].':'.$sig]];
    }
    $res=editText($message_id,kzmCardText('select'),json_encode(['inline_keyboard'=>$rows],JSON_UNESCAPED_UNICODE),null);
    if(empty($res->ok)&&stripos((string)($res->description??''),'message is not modified')===false)
        sendMessage(kzmCardText('select'),json_encode(['inline_keyboard'=>$rows],JSON_UNESCAPED_UNICODE),null);
}

// All card settings writes use the SAME advisory lock as the existing
// kzmWriteSettingField('PAYMENT_KEYS', ...). No new table or column is needed.
function kzmCardMutate(callable $change): array {
    global $paymentKeys,$dbName;
    $type='PAYMENT_KEYS';
    $lock='kzm_setting_'.substr(hash('sha256',(string)($dbName??'').'|'.$type),0,48);
    $s=kzmSql('SELECT GET_LOCK(?,5)','s',$lock);
    $ok=(int)($s->get_result()->fetch_row()[0]??0);$s->close();
    if($ok!==1)throw new RuntimeException('Card settings busy');
    try{
        $s=kzmSql('SELECT value FROM setting WHERE type=? ORDER BY id DESC LIMIT 1','s',$type);
        $row=$s->get_result()->fetch_assoc();$s->close();
        $doc=$row?json_decode($row['value'],true,512,JSON_THROW_ON_ERROR):[];
        if(!is_array($doc))throw new RuntimeException('Invalid payment settings');
        $doc=$change($doc);
        $json=json_encode($doc,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        // Existing settings storage and all other JSON fields are preserved.
        $s=kzmSql($row?'UPDATE setting SET value=? WHERE type=?':'INSERT INTO setting(value,type) VALUES(?,?)','ss',$json,$type);
        $s->close();$paymentKeys=$doc;
        return $doc;
    }finally{
        $s=kzmSql('SELECT RELEASE_LOCK(?)','s',$lock);$s->close();
    }
}
function kzmCardStatus(array $card): string {
    return kzmCardText(!$card['ready']?'incomplete':($card['enabled']?'active':'disabled'));
}
function kzmCardAdminShow(string $msg,array $rows,bool $edit=true): void {
    global $message_id,$update;
    $keys=json_encode(['inline_keyboard'=>$rows],JSON_UNESCAPED_UNICODE);
    if($edit&&isset($update->callback_query)){
        $res=editText($message_id,$msg,$keys,null);
        if(!empty($res->ok)||stripos((string)($res->description??''),'message is not modified')!==false)return;
    }
    sendMessage($msg,$keys,null);
}
function kzmCardAdminList(bool $edit=true): void {
    global $buttonValues;
    $rows=[];
    foreach(kzmCardRecords() as $id=>$c){
        $last=$c['digits']===null?kzmCardText('empty'):'•••• '.substr($c['digits'],-4);
        $rows[]=[['text'=>kzmCardText('admin_card',['{n}'=>(string)$c['n'],'{last}'=>$last,'{status}'=>kzmCardStatus($c)]),
            'callback_data'=>'mc:a:view:'.$id]];
    }
    $rows[]=[['text'=>kzmCardText('add'),'callback_data'=>'mc:a:add','style'=>'success']];
    $rows[]=[['text'=>$buttonValues['back_button'],'callback_data'=>'gateWays_Channels','style'=>'danger']];
    kzmCardAdminShow(kzmCardText('admin_title'),$rows,$edit);
}
function kzmCardAdminDetail(string $id,bool $edit=true): void {
    global $buttonValues;
    $c=kzmCardRecords()[$id]??null;
    if(!$c)throw new DomainException(kzmCardText('stale'));
    $suffix=$id.':'.$c['revision'];
    $rows=[[['text'=>kzmCardText('edit'),'callback_data'=>'mc:a:edit:'.$suffix]]];
    $rows[]=[['text'=>kzmCardText($c['enabled']?'disable':'enable'),
        'callback_data'=>'mc:a:'.($c['enabled']?'disable':'enable').':'.$suffix]];
    $rows[]=[['text'=>kzmCardText('delete'),'callback_data'=>'mc:a:askdel:'.$suffix,'style'=>'danger']];
    $rows[]=[['text'=>$buttonValues['back_button'],'callback_data'=>'mc:a:list','style'=>'danger']];
    kzmCardAdminShow(kzmCardText('admin_detail',['{n}'=>(string)$c['n'],
        '{number}'=>$c['number']!==''?$c['number']:kzmCardText('empty'),
        '{holder}'=>$c['holder']!==''?$c['holder']:kzmCardText('empty'),
        '{status}'=>kzmCardStatus($c)]),$rows,$edit);
}
function kzmCardCheckRevision(array $doc,string $id,string $revision): array {
    $c=kzmCardRecords($doc)[$id]??null;
    if(!$c||!hash_equals($c['revision'],$revision))throw new DomainException(kzmCardText('stale'));
    return $c;
}
function kzmCardInput(string $text): array {
    $parts=explode('|',$text,2);
    $number=kzmCardNumber($parts[0]??'');
    $holder=trim((string)($parts[1]??''));
    if($number===null||!kzmCardHolderValid($holder))throw new DomainException(kzmCardText('invalid'));
    return ['number'=>$number,'holder'=>$holder];
}
function kzmCardSaveDocument(array $doc,array $input,?string $id,?string $revision=null): array {
    $all=kzmCardRecords($doc);
    if($id!==null) $existing=kzmCardCheckRevision($doc,$id,(string)$revision);
    foreach($all as $key=>$c)if($key!==$id&&$c['digits']===$input['number'])
        throw new DomainException(kzmCardText('duplicate'));
    if($id===null){
        // Use the legacy slot first when it is completely empty.
        if($all['p']['number']===''&&$all['p']['holder']==='')$id='p';
        else{
            if(count($all)>=20)throw new DomainException(kzmCardText('limit'));
            do{$id='c'.bin2hex(random_bytes(6));}while(isset($all[$id]));
        }
        $enabled=true;
    }else $enabled=$existing['enabled'];
    if($id==='p'){
        $doc['bankAccount']=$input['number'];$doc['holderName']=$input['holder'];
        $doc['primaryCardDisabled']=!$enabled;
    }else $doc['extraCards'][$id]=['number'=>$input['number'],'holder'=>$input['holder'],'enabled'=>$enabled];
    return $doc;
}
function kzmCardChangeDocument(array $doc,string $id,string $revision,string $op): array {
    kzmCardCheckRevision($doc,$id,$revision);
    if($op==='delete'){
        if($id==='p'){
            $doc['bankAccount']='';$doc['holderName']='';unset($doc['primaryCardDisabled']);
        }else unset($doc['extraCards'][$id]);
    }elseif(in_array($op,['enable','disable'],true)){
        if($id==='p')$doc['primaryCardDisabled']=$op==='disable';
        else $doc['extraCards'][$id]['enabled']=$op==='enable';
    }else throw new DomainException(kzmCardText('stale'));
    return $doc;
}
function kzmCardsDispatch(): void {
    global $data,$text,$from_id,$chat_id,$chat_type,$userInfo,$update,$buttonValues,$cancelKey,$removeKeyboard,$message_id,$paymentKeys,$mainValues;
    $callback=isset($update->callback_query);
    $step=(string)($userInfo['step']??'');
    $isCallback=$callback&&str_starts_with((string)$data,'mc:');
    $isInput=!$callback&&str_starts_with($step,'mcIn:');
    if(!$isCallback&&!$isInput)return;
    if((string)$chat_id!==(string)$from_id||($chat_type??'private')!=='private')kzmStop(kzmCardText('private'));
    // Existing cancel and /start handlers retain their original semantics.
    if($isInput&&($text===$buttonValues['cancel']||preg_match('/^\/start\b/u',(string)$text)))return;
    try{
        if($isCallback&&str_starts_with($data,'mc:u:')){
            if(!preg_match('/^mc:u:(?:other:([a-f0-9]{16})|use:(p|c[a-f0-9]{12}):([a-f0-9]{12}):([a-f0-9]{16}))$/D',$data,$m))
                throw new DomainException(kzmCardText('stale'));
            $sig=$m[1]!==''?$m[1]:($m[4]??'');
            if(!hash_equals(kzmCardSignature($step,(string)$from_id),$sig))throw new DomainException(kzmCardText('stale'));
            $ctx=kzmCardPaymentContext($step);
            if($m[1]!==''){kzmCardListForBuyer($step);exit;}
            $card=kzmCardCheckRevision($paymentKeys,$m[2],$m[3]);
            if(!$card['enabled']||!$card['ready'])throw new DomainException(kzmCardText('stale'));
            if($ctx['kind']==='vpn'){
                delMessage();
                kzmCardVpnPrompt($ctx['template'],$step,$m[2]);
            }elseif($ctx['kind']==='apple'){
                kzmAppleCardPrompt(kzmAppleOrder($ctx['hash'],(string)$from_id),$m[2]);
            }else kzmDigitalCardPrompt($ctx['hash'],$m[2]);
            exit;
        }
        if(!kzmIsManager())throw new DomainException(kzmCardText('unavailable'));
        if($isInput){
            if(!isset($update->message->text))throw new DomainException(kzmCardText('invalid'));
            $input=kzmCardInput($text);
            if($step==='mcIn:add'){$id=null;$revision=null;}
            elseif(preg_match('/^mcIn:edit:(p|c[a-f0-9]{12}):([a-f0-9]{12})$/D',$step,$m)){$id=$m[1];$revision=$m[2];}
            else throw new DomainException(kzmCardText('stale'));
            kzmCardMutate(static fn($doc)=>kzmCardSaveDocument($doc,$input,$id,$revision));
            setUser();sendMessage($mainValues['saved_successfuly'],$removeKeyboard,null);kzmCardAdminList(false);exit;
        }
        if($data==='mc:a:list'){setUser();kzmCardAdminList();exit;}
        if($data==='mc:a:add'){setUser('mcIn:add');sendMessage(kzmCardText('entry'),$cancelKey,null);exit;}
        if(preg_match('/^mc:a:view:(p|c[a-f0-9]{12})$/D',$data,$m)){setUser();kzmCardAdminDetail($m[1]);exit;}
        if(!preg_match('/^mc:a:(edit|enable|disable|askdel|delete):(p|c[a-f0-9]{12}):([a-f0-9]{12})$/D',$data,$m))
            throw new DomainException(kzmCardText('stale'));
        [$unused,$op,$id,$revision]=$m;
        if($op==='edit'){
            kzmCardCheckRevision($paymentKeys,$id,$revision);
            setUser('mcIn:edit:'.$id.':'.$revision);sendMessage(kzmCardText('entry'),$cancelKey,null);exit;
        }
        if($op==='askdel'){
            kzmCardCheckRevision($paymentKeys,$id,$revision);
            kzmCardAdminShow(kzmCardText('delete_prompt'),[
                [['text'=>kzmCardText('confirm_delete'),'callback_data'=>'mc:a:delete:'.$id.':'.$revision,'style'=>'danger']],
                [['text'=>$buttonValues['back_button'],'callback_data'=>'mc:a:view:'.$id,'style'=>'danger']]
            ]);exit;
        }
        kzmCardMutate(static fn($doc)=>kzmCardChangeDocument($doc,$id,$revision,$op));
        setUser();kzmCardAdminList();exit;
    }catch(DomainException $e){kzmStop($e->getMessage());}
    catch(Throwable $e){error_log('Card settings operation failed: '.get_class($e));kzmStop(kzmCardText('failed'));}
}
