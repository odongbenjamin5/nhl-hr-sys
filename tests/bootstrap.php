<?php

$testDatabase = $_ENV['NHL_TEST_DB_NAME'] ?? getenv('NHL_TEST_DB_NAME') ?: 'nhl_hr_test';
if (!preg_match('/^[a-zA-Z0-9_]+_test$/', $testDatabase)) {
    throw new RuntimeException('Tests are restricted to a database name ending in _test.');
}

putenv('APP_ENV=test');
putenv('NHL_DB_NAME=' . $testDatabase);
$_ENV['NHL_DB_NAME'] = $testDatabase;
$_SERVER['NHL_DB_NAME'] = $testDatabase;

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/payroll.php';
require_once __DIR__ . '/../includes/reporting.php';
require_once __DIR__ . '/../includes/attendance.php';
require_once __DIR__ . '/Support/DatabaseTestCase.php';

if (DB_NAME !== $testDatabase) {
    throw new RuntimeException('The test database guard rejected the configured database.');
}
