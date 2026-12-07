<?php
declare(strict_types=1);

require __DIR__.'/../src/claim-duplicates.php';

function intake_expect(bool $result, string $description): void {
    if (!$result) throw new RuntimeException($description);
}

$session = [];
$token = claim_intake_form_token($session);
intake_expect(claim_intake_submitted_id($session, $token) === 0, 'Fresh form is unused');
claim_intake_mark_submitted($session, 'unknown', 10);
intake_expect(!isset($session['claim_intake_forms']['unknown']), 'Unknown token cannot be recorded');
claim_intake_mark_submitted($session, $token, 41);
intake_expect(claim_intake_submitted_id($session, $token) === 41, 'Replay is associated with original case');
intake_expect(claim_intake_submitted_id([], $token) === 0, 'Replay state is session-local');
for ($i = 0; $i < 24; $i++) claim_intake_form_token($session);
intake_expect(count($session['claim_intake_forms']) === 24, 'Replay map is bounded');
intake_expect(claim_intake_submitted_id($session, $token) === 0, 'Old form is evicted');

$dsn = getenv('CLAIMS_TEST_MYSQL_DSN');
if (!$dsn) {
    echo "Intake token checks passed. MySQL checks skipped (set CLAIMS_TEST_MYSQL_DSN to run).\n";
    exit(0);
}
$pdo = new PDO($dsn, (string)getenv('CLAIMS_TEST_MYSQL_USER'), (string)getenv('CLAIMS_TEST_MYSQL_PASSWORD'), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
]);
// Connection-local fixtures only; never read or modify application tables.
$pdo->exec('CREATE TEMPORARY TABLE institutions (id INT PRIMARY KEY, active BOOLEAN NOT NULL) ENGINE=InnoDB');
$pdo->exec('CREATE TEMPORARY TABLE claims_cases (id INT PRIMARY KEY, institution_id INT NOT NULL, public_id VARCHAR(16) NOT NULL, stage VARCHAR(16) NOT NULL, item_barcode VARCHAR(100), patron_primary_id VARCHAR(100), closed_at DATETIME, resolution VARCHAR(16)) ENGINE=InnoDB');
$pdo->exec('INSERT INTO institutions VALUES (1,1),(2,1),(3,0)');
$pdo->exec("INSERT INTO claims_cases
    VALUES (11,1,'A','search_2',' AbC123X ','a',NULL,NULL),
           (12,2,'B','search_1','abc123x','a',NULL,NULL),
           (13,1,'C','closed','abc123x','a','2026-12-01','complete'),
           (14,1,'D','closed','abc123x','b','2026-12-02','not_found'),
           (15,1,'E','closed','abc123x','a','2026-11-01','complete'),
           (16,1,'F','search_1','','a',NULL,NULL)");
claim_intake_with_institution_lock($pdo, 1, static function(PDO $db): void {
    intake_expect($db->inTransaction(), 'Check runs in transaction');
    intake_expect((int)claim_intake_find_open($db, 1, ' abc123x ')['id'] === 11, 'Active match normalizes case and outer spaces');
    intake_expect((int)claim_intake_find_open($db, 2, 'abc123x')['id'] === 12, 'Matches are isolated by institution');
    intake_expect(claim_intake_find_open($db, 1, ' ') === null, 'Missing barcode is not treated as item identity');
    intake_expect((int)claim_intake_find_prior($db, 1, 'abc123x', 'a')['id'] === 13, 'Latest prior match belongs to same patron');
    intake_expect(claim_intake_find_prior($db, 1, 'abc123x', 'unknown') === null, 'Earlier claim hidden for another patron');
    intake_expect(claim_intake_find_prior($db, 2, 'abc123x', 'a') === null, 'Earlier claim hidden in another institution');
    intake_expect(claim_intake_find_prior($db, 1, 'abc123', 'a') === null, 'A different barcode suffix is not assumed equivalent');
}, true);
try {
    claim_intake_with_institution_lock($pdo, 3, static fn() => throw new LogicException('Inactive institution must not run callback'), true);
    throw new LogicException('Expected inactive institution to be refused');
} catch (DomainException) {
    intake_expect(!$pdo->inTransaction(), 'Unavailable institution rolls back and releases lock');
}
try {
    claim_intake_with_institution_lock($pdo, 1, static function(PDO $db): void {
        $db->exec("UPDATE claims_cases SET public_id='changed' WHERE id=11");
        throw new LogicException('Injected failure');
    });
    throw new RuntimeException('Expected rollback');
} catch (LogicException $error) {
    intake_expect($error->getMessage() === 'Injected failure', 'Original error propagates');
    intake_expect(!$pdo->inTransaction(), 'Failure ends transaction');
    intake_expect($pdo->query('SELECT public_id FROM claims_cases WHERE id=11')->fetchColumn() === 'A', 'Failed write was rolled back');
}

echo "Intake token and MySQL duplicate checks passed.\n";
