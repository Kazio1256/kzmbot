<?php
// Only the installer can initialize an empty database from the current schema.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    require __DIR__.'/baseInfo.php';
    $db = new mysqli('localhost',$dbUserName,$dbPassword,$dbName);
    $db->set_charset('utf8mb4');
    if ($db->query('SHOW TABLES')->num_rows !== 0) throw new RuntimeException('Database must be empty; use the update migration instead.');
    $sql=file_get_contents(__DIR__.'/install/schema.sql');
    if ($sql===false || $sql==='') throw new RuntimeException('Schema missing.');
    $db->multi_query($sql);
    do {
        if ($result=$db->store_result()) $result->free();
    } while ($db->more_results() && $db->next_result());
    echo "MIDGARD database initialized.\n";
} catch (Throwable $e) {
    fwrite(STDERR,"Database initialization failed. Check MySQL logs and the installation state.\n");
    exit(1);
}
