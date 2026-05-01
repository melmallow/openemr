<?php

/**
 * Loads clinical seed data into an empty OpenEMR database.
 *
 * Only runs when patient_data has zero rows (fresh install or volume reset).
 * Uses the OpenEMR bootstrap so it inherits the same DB connection the app uses.
 */

$_GET['site'] = 'default';
$ignoreAuth   = true;
require_once '/var/www/localhost/htdocs/openemr/interface/globals.php';

$row = sqlQuery("SELECT COUNT(*) AS cnt FROM patient_data");
$count = (int) ($row['cnt'] ?? 0);

if ($count > 0) {
    echo "seed-data: patient_data already has {$count} rows, skipping seed.\n";
    exit(0);
}

echo "seed-data: patient_data is empty, loading seed data...\n";

$seedFile = '/var/www/localhost/htdocs/openemr/interface/modules/custom_modules/oe-module-clinical-copilot/sql/seed-clinical-copilot.sql';
if (!file_exists($seedFile)) {
    fwrite(STDERR, "seed-data: seed file not found at {$seedFile}\n");
    exit(1);
}

$sql = file_get_contents($seedFile);

// Split on semicolons but respect strings containing semicolons
$statements = array_filter(
    explode(";\n", $sql),
    static fn (string $s): bool => trim($s) !== '' && !str_starts_with(trim($s), '--'),
);

$executed = 0;
$errors = 0;
foreach ($statements as $stmt) {
    $stmt = trim($stmt);
    // Skip pure comment lines
    if ($stmt === '' || str_starts_with($stmt, '--')) {
        continue;
    }
    // Remove trailing semicolon if present
    $stmt = rtrim($stmt, ';');
    if ($stmt === '') {
        continue;
    }
    try {
        sqlStatement($stmt);
        $executed++;
    } catch (\Throwable $e) {
        $errors++;
        fwrite(STDERR, "seed-data: error on statement {$executed}: " . $e->getMessage() . "\n");
    }
}

echo "seed-data: executed {$executed} statements ({$errors} errors).\n";

$newCount = sqlQuery("SELECT COUNT(*) AS cnt FROM patient_data");
echo "seed-data: patient_data now has " . ($newCount['cnt'] ?? 0) . " rows.\n";
