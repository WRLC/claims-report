<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__.'/../src/bootstrap.php';

try {
    $sql = file_get_contents(__DIR__.'/../migrations/2026-12-09-university-catalog.sql');
    if (!$sql) throw new RuntimeException('Migration file is missing.');
    db()->exec($sql);
    if (university_catalog_rows() === null) throw new RuntimeException('The catalog table is unavailable.');
    echo "University catalog is ready. Existing cases, contact entries and accounts were not changed.\n";
} catch (Throwable $e) {
    fwrite(STDERR,"University catalog migration failed. Check the database configuration and migration permissions.\n");
    exit(1);
}
