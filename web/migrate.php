<?php
if(PHP_SAPI!=='cli')exit(1);
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
try{
 require dirname(__DIR__).'/config.php';
 $sql=file_get_contents(__DIR__.'/schema.sql');
 if(!$connection->multi_query($sql))throw new RuntimeException('migration failed');
 do{if($r=$connection->store_result())$r->free();if(!$connection->more_results())break;}while($connection->next_result());
 echo "MIDGARD WEB schema ready\n";
}catch(Throwable $e){fwrite(STDERR,"MIDGARD WEB migration failed.\n");exit(1);}
