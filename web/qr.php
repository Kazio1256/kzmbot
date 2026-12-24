<?php
if(!defined('MIDGARD_WEB_ENTRY'))exit;
// Encode locally, no external service, no persistent customer QR files.
function mwQrImage(string $value): string {
    if($value===''||strlen($value)>2900)return '';
    try {
        require_once dirname(__DIR__).'/phpqrcode/qrlib.php';
        $matrix=QRcode::text($value,false,QR_ECLEVEL_L);
        if(!is_array($matrix)||!count($matrix))return '';
        $n=count($matrix)+8;$path='';
        foreach($matrix as $y=>$line)for($x=0;$x<strlen($line);$x++)if($line[$x]==='1')$path.='M'.($x+4).' '.($y+4).'h1v1h-1z';
        $svg='<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 '.$n.' '.$n.'" shape-rendering="crispEdges"><path fill="white" d="M0 0H'.$n.'V'.$n.'H0z"/><path fill="black" d="'.$path.'"/></svg>';
        return '<img class="subscription-qr" width="256" height="256" alt="QR Code اشتراک" src="data:image/svg+xml;base64,'.base64_encode($svg).'">';
    } catch(Throwable $ex){error_log('MIDGARD QR generation failed');return '<p>ساخت QR موقتاً ممکن نیست؛ از لینک اشتراک استفاده کنید.</p>';}
}
