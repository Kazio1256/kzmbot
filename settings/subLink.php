<?php
require_once __DIR__.'/../config.php';
$token=$_GET['token']??null;
if(!is_string($token)||!preg_match('/^[a-zA-Z0-9_-]{30,512}$/D',$token)){http_response_code(404);exit('Wrong token');}
$s=$connection->prepare("SELECT o.* FROM orders_list o JOIN server_config c ON o.server_id=c.id AND c.type='marzban' WHERE o.token=? AND o.status=1");
$s->bind_param('s',$token);$s->execute();$r=$s->get_result();$info=$r->num_rows===1?$r->fetch_assoc():null;$s->close();
if(!$info||!hash_equals((string)$info['token'],$token)){http_response_code(404);exit('Wrong token');}
$live=getMarzbanUser((int)$info['server_id'],(string)$info['remark']);
if(!is_object($live)||($live->username??null)!==$info['remark']||!is_array($live->links??null)){http_response_code(503);exit('Service unavailable');}
header('Content-Type: text/plain; charset=UTF-8');header('Cache-Control: no-store');
echo base64_encode(implode("\n",array_filter($live->links,'is_string')));
