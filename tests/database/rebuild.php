<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$testDatabase = getenv('NHL_TEST_DB_NAME') ?: 'nhl_hr_test';
if (!preg_match('/^[a-zA-Z0-9_]+_test$/', $testDatabase)) {
    fwrite(STDERR, "Refusing to set up a database not suffixed with _test.\n");
    exit(1);
}

$host = getenv('NHL_DB_HOST') ?: '127.0.0.1';
$port = getenv('NHL_DB_PORT') ?: '3306';
$user = getenv('NHL_DB_USER') ?: 'root';
$password = getenv('NHL_DB_PASS') ?: '';
$reset = in_array('--reset', $argv, true);

putenv('APP_ENV=test');
try {
    $server = new PDO(
        "mysql:host=$host;port=$port;charset=utf8mb4",
        $user,
        $password,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    if ($reset) {
        $server->exec("DROP DATABASE IF EXISTS `$testDatabase`");
    }
    $server->exec("CREATE DATABASE IF NOT EXISTS `$testDatabase` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

    putenv('NHL_DB_NAME=' . $testDatabase);
    $_ENV['NHL_DB_NAME'] = $testDatabase;
    $_SERVER['NHL_DB_NAME'] = $testDatabase;

    require_once __DIR__ . '/../../config/database.php';
    $existingTables = (int) db_fetch_scalar(
        'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()'
    );
    if ($existingTables > 0 && !$reset) {
        throw new RuntimeException(
            "The test database already contains tables. Pass --reset to rebuild only $testDatabase."
        );
    }

    $schema = file_get_contents(__DIR__ . '/../../database/schema.sql');
    if ($schema === false) {
        throw new RuntimeException('Unable to read database/schema.sql.');
    }

    $schemaConnection = new PDO(
        "mysql:host=$host;port=$port;dbname=$testDatabase;charset=utf8mb4",
        $user,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::MYSQL_ATTR_MULTI_STATEMENTS => true,
        ]
    );
    $schemaConnection->exec($schema);
    $schemaConnection->exec(
        "DROP TABLE IF EXISTS employee_documents, probation_confirmations,
         training_review_history, training_awards,
         employee_training_assignments,
         disciplinary_case_statuses,
         disciplinary_case_attachments, disciplinary_case_status_history, disciplinary_cases,
         leave_status_history, leave_records, leave_balances,
         employee_document_categories, training_programmes, disciplinary_categories,
         leave_types, public_holidays;
         ALTER TABLE company DROP COLUMN document_expiry_warning_days;"
    );
    $schemaConnection->exec('DROP TABLE IF EXISTS schema_migrations');

    require __DIR__ . '/../../database/migrate.php';

    $adminEmail = getenv('NHL_TEST_ADMIN_EMAIL') ?: 'test-admin@example.test';
    $adminPassword = getenv('NHL_TEST_ADMIN_PASSWORD') ?: 'TestOnlyAdmin!2026';
    $officerEmail = getenv('NHL_TEST_OFFICER_EMAIL') ?: 'test-officer@example.test';
    $officerPassword = getenv('NHL_TEST_OFFICER_PASSWORD') ?: 'TestOnlyOfficer!2026';

    db_insert(
        "INSERT INTO users (name, email, password_hash, role, is_active) VALUES (?, ?, ?, 'HR_ADMIN', 1)",
        ['Test Administrator', $adminEmail, password_hash($adminPassword, PASSWORD_BCRYPT)]
    );
    db_insert(
        "INSERT INTO users (name, email, password_hash, role, is_active) VALUES (?, ?, ?, 'HR_OFFICER', 1)",
        ['Test HR Officer', $officerEmail, password_hash($officerPassword, PASSWORD_BCRYPT)]
    );
    db_insert("INSERT INTO company (name) VALUES (?)", ['NHL Test Company']);
    $departmentId = db_insert(
        'INSERT INTO departments (name, code) VALUES (?, ?)',
        ['Test Department', 'TST']
    );
    $gradeId = db_insert(
        'INSERT INTO job_grades (name, level, min_salary, max_salary) VALUES (?, ?, ?, ?)',
        ['Test Grade', 1, 500000, 2000000]
    );
    db_insert(
        'INSERT INTO positions (title, code, department_id, job_grade_id) VALUES (?, ?, ?, ?)',
        ['Test Analyst', 'TST-ANALYST', $departmentId, $gradeId]
    );

    echo "Test database $testDatabase is ready. Test-only admin and officer accounts were created.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    exit(1);
}
