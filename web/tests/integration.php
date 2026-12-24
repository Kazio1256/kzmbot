<?php
// Run against a disposable MySQL database only. No configuration loads or API calls.
// PHP 8.1+ and mysqli required. Create a dedicated empty midgard_web_test_* DB first.
if(PHP_SAPI!=='cli')exit(1);
$db=getenv('MIDGARD_TEST_DB')?:'';
if(!preg_match('/^midgard_web_test_[a-z0-9_]+$/D',$db)) throw new RuntimeException('Refuse non-test database');
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$connection=new mysqli(getenv('MIDGARD_TEST_HOST')?:'localhost',getenv('MIDGARD_TEST_USER')?:'',getenv('MIDGARD_TEST_PASSWORD')?:'',$db);
$connection->set_charset('utf8mb4');
if((int)$connection->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()')->fetch_row()[0]!==0)throw new RuntimeException('Require empty disposable DB');
define('MIDGARD_WEB_ENTRY',true);
require dirname(__DIR__).'/shared.php';
function ok(bool $v,string $name): void {if(!$v)throw new RuntimeException('FAIL '.$name);echo "PASS $name\n";}
$connection->multi_query(file_get_contents(dirname(__DIR__).'/schema.sql'));
do{if($r=$connection->store_result())$r->free();if(!$connection->more_results())break;}while($connection->next_result());
$connection->query("CREATE TABLE users(userid VARCHAR(40) PRIMARY KEY,name VARCHAR(100),wallet INT,phone VARCHAR(15),step VARCHAR(100),is_agent INT) ENGINE=InnoDB");
$connection->query("INSERT INTO users VALUES('1001','Test user',100000,'09900000000','none',0),('1002','Other',200000,NULL,'none',0),('1003','Blocked',0,NULL,'banned',0)");
$connection->query("CREATE TABLE orders_list(id INT PRIMARY KEY,userid VARCHAR(40),remark VARCHAR(100),server_id INT,fileid INT,expire_date INT,status INT) ENGINE=InnoDB");
$connection->query("INSERT INTO orders_list VALUES(1,'1001','demo-one',1,1,2000000000,1),(2,'1002','demo-two',1,1,2000000000,1),(3,'1001','demo-old',1,1,2000000000,0)");
$connection->query("CREATE TABLE server_plans(id INT PRIMARY KEY,catid INT,server_id INT,title VARCHAR(100),days INT,volume INT,price INT,active INT,inbound_id INT)");
$connection->query("CREATE TABLE server_categories(id INT PRIMARY KEY,title VARCHAR(100),parent INT)");
$connection->query("CREATE TABLE server_info(id INT PRIMARY KEY,title VARCHAR(100),ucount INT,active INT,state INT)");
$connection->query("CREATE TABLE server_config(id INT PRIMARY KEY,type VARCHAR(100))");
$connection->query("INSERT INTO server_categories VALUES(1,'Test plans',0)");
$connection->query("INSERT INTO server_info VALUES(1,'Healthy',10,1,1),(2,'Disabled',10,1,0)");
$connection->query("INSERT INTO server_config VALUES(1,'marzban'),(2,'marzban')");
$connection->query("INSERT INTO server_plans VALUES (1,1,1,'Active',30,20,100000,1,0),(2,1,1,'Disabled',30,20,100000,0,0),(3,1,2,'Server disabled',30,20,100000,1,0),(4,1,1,'Free',30,1,0,1,0)");
$code=mwCode();
ok(mwValidCode($code)&&strlen($code)===32&&$code!==mwCode(),'cryptographic code format');
mwExec('INSERT INTO kzm_web_login VALUES(?,?,?,?)','ssii','1001',mwCodeHash($code),time(),time()+300);
ok(mwConsume($code)==='1001','valid code maps to correct account');
ok(mwConsume($code)===null,'replay rejected');
$expired=mwCode();mwExec('INSERT INTO kzm_web_login VALUES(?,?,?,?)','ssii','1002',mwCodeHash($expired),time()-400,time()-100);
ok(mwConsume($expired)===null,'expired code rejected');
$blocked=mwCode();mwExec('INSERT INTO kzm_web_login VALUES(?,?,?,?)','ssii','1003',mwCodeHash($blocked),time(),time()+100);
ok(mwConsume($blocked)===null,'blocked account rejected');
ok(mwConsume("' OR 1=1 --")===null,'malformed token rejected');
ok(mwOrder('1001',1)!==null&&mwOrder('1002',1)===null&&mwOrder('1001',3)===null,'order ownership and active-state check');
ok(mwPlan(1)!==null&&mwPlan(2)===null&&mwPlan(3)===null&&mwPlan(4)===null,'active paid plan and active server validation');
ok(mwUser('1001')['wallet']==100000&&mwUser('1003')===null,'wallet read and blocked user filter');
require dirname(__DIR__).'/session.php';
$token=bin2hex(random_bytes(32));$now=time();
mwExec('INSERT INTO kzm_web_sessions VALUES(?,?,?,?,?)','ssiii',hash('sha256',$token),'1001',$now,$now+MW_SESSION_TTL,$now);
$_COOKIE[MW_SESSION_COOKIE]=$token;
ok(mwRememberUser()['userid']==='1001','persistent token restores the correct customer without Telegram');
mwExec('DELETE FROM kzm_web_sessions WHERE token_hash=?','s',hash('sha256',$token));
ok(mwRememberUser()===null,'revoked token cannot restore customer');
echo "Finished. Drop the disposable DB manually.\n";
