<?php
require __DIR__.'/../src/bootstrap.php';
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}

$pdo=db();
$column=$pdo->query("SHOW COLUMNS FROM claims_cases LIKE 'partner_status'")->fetch();
if(!$column)throw new RuntimeException('Missing claims_cases.partner_status column.');
if(str_contains((string)$column['Type'],"'under_review'")){
    echo "Partner request review status is already available.\n";
    exit;
}
$pdo->exec("ALTER TABLE claims_cases MODIFY partner_status ENUM('not_required','pending','requested','under_review','in_progress','complete','not_found') NOT NULL DEFAULT 'not_required'");
echo "Partner request review status is ready.\n";
