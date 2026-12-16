<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/database.php';

$pending = [];
$applied = [];

$hasMigrationTable = db_fetch_scalar(
    "SELECT COUNT(*) FROM information_schema.tables
     WHERE table_schema = DATABASE() AND table_name = 'schema_migrations'"
);

if ((int) $hasMigrationTable > 0) {
    foreach (db_fetch_all('SELECT version, applied_at FROM schema_migrations ORDER BY version') as $row) {
        $applied[$row['version']] = $row['applied_at'];
    }
}

foreach (glob(__DIR__ . '/migrations/*.sql') ?: [] as $file) {
    $version = basename($file, '.sql');
    if (!isset($applied[$version])) {
        $pending[] = $version;
    }
}

echo "Database: " . DB_NAME . PHP_EOL;
echo "Applied migrations: " . count($applied) . PHP_EOL;
foreach ($applied as $version => $appliedAt) {
    echo "  [applied] $version ($appliedAt)" . PHP_EOL;
}
echo "Pending migrations: " . count($pending) . PHP_EOL;
foreach ($pending as $version) {
    echo "  [pending] $version" . PHP_EOL;
}
