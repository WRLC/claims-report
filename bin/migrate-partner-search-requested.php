<?php
require __DIR__.'/../src/bootstrap.php';
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}

$pdo=db();
for($number=1;$number<=4;$number++){
    $name='search_'.$number.'_status';
    $q=$pdo->query("SHOW COLUMNS FROM claims_cases LIKE '{$name}'");
    $column=$q->fetch();
    if(!$column)throw new RuntimeException("Missing claims_cases.{$name} column.");
    if(str_contains((string)$column['Type'],"'partner_requested'")){
        echo "{$name} already supports Partner Search Requested.\n";
        continue;
    }
    $pdo->exec("ALTER TABLE claims_cases MODIFY {$name} ENUM('','not_found','complete','partner_requested') NOT NULL DEFAULT ''");
    echo "Updated {$name}.\n";
}
echo "Partner Search Requested is ready to save.\n";
