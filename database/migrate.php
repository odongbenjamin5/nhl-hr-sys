<?php
/**
 * Apply ordered SQL migrations to the configured database.
 *
 * Run only after the database schema exists and config.php is configured.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/database.php';

function migration_column_exists(string $table, string $column): bool
{
    return (int) db_fetch_scalar(
        'SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?',
        [$table, $column]
    ) > 0;
}

function migration_index_exists(string $table, string $index): bool
{
    return (int) db_fetch_scalar(
        'SELECT COUNT(*) FROM information_schema.statistics
         WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?',
        [$table, $index]
    ) > 0;
}

function migration_foreign_key_exists(string $table, string $constraint): bool
{
    return (int) db_fetch_scalar(
        'SELECT COUNT(*) FROM information_schema.referential_constraints
         WHERE constraint_schema = DATABASE() AND table_name = ? AND constraint_name = ?',
        [$table, $constraint]
    ) > 0;
}

function migration_add_column_if_missing(string $table, string $column, string $definition): void
{
    if (!migration_column_exists($table, $column)) {
        db()->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
    }
}

function migration_ensure_enum(string $table, string $column, array $values, string $default): void
{
    $escaped = array_map(static fn(string $value): string => "'" . str_replace("'", "''", $value) . "'", $values);
    $defaultValue = "'" . str_replace("'", "''", $default) . "'";
    db()->exec(
        "ALTER TABLE `$table` MODIFY COLUMN `$column` ENUM(" . implode(',', $escaped)
        . ") NOT NULL DEFAULT $defaultValue"
    );
}

function migration_add_foreign_key_if_missing(
    string $table,
    string $constraint,
    string $column,
    string $referencedTable,
    string $referencedColumn,
    string $onDelete
): void {
    if (!migration_foreign_key_exists($table, $constraint)) {
        db()->exec(
            "ALTER TABLE `$table` ADD CONSTRAINT `$constraint` FOREIGN KEY (`$column`) "
            . "REFERENCES `$referencedTable` (`$referencedColumn`) ON DELETE $onDelete"
        );
    }
}

function apply_advance_reconciliation_migration(): void
{
    migration_ensure_enum(
        'salary_advances',
        'status',
        ['ACTIVE', 'PARTIALLY_PAID', 'CLEARED', 'CANCELLED', 'FULLY_REPAID', 'WRITTEN_OFF'],
        'ACTIVE'
    );
    migration_add_column_if_missing('salary_advances', 'cancelled_at', 'DATETIME NULL AFTER `status`');
    migration_add_column_if_missing('salary_advances', 'cancelled_by_user_id', 'INT UNSIGNED NULL AFTER `cancelled_at`');
    migration_add_column_if_missing('salary_advances', 'cancellation_reason', 'VARCHAR(255) NULL AFTER `cancelled_by_user_id`');
    migration_add_foreign_key_if_missing(
        'salary_advances',
        'fk_salary_advances_cancelled_by',
        'cancelled_by_user_id',
        'users',
        'id',
        'SET NULL'
    );

    migration_add_column_if_missing('advance_repayments', 'transaction_reference', 'VARCHAR(80) NULL AFTER `repayment_date`');
    migration_add_column_if_missing('advance_repayments', 'status', "ENUM('POSTED','REVERSED') NOT NULL DEFAULT 'POSTED' AFTER `transaction_reference`");
    migration_add_column_if_missing('advance_repayments', 'reversed_at', 'DATETIME NULL AFTER `status`');
    migration_add_column_if_missing('advance_repayments', 'reversed_by_user_id', 'INT UNSIGNED NULL AFTER `reversed_at`');
    migration_add_column_if_missing('advance_repayments', 'reversal_reason', 'VARCHAR(255) NULL AFTER `reversed_by_user_id`');
    migration_ensure_enum('advance_repayments', 'status', ['POSTED', 'REVERSED'], 'POSTED');
    $overpaidAdvances = (int) db_fetch_scalar(
        "SELECT COUNT(*) FROM (
            SELECT sa.id
            FROM salary_advances sa
            LEFT JOIN (
                SELECT salary_advance_id, SUM(amount) AS total_repaid
                FROM advance_repayments
                WHERE status = 'POSTED'
                GROUP BY salary_advance_id
            ) confirmed ON confirmed.salary_advance_id = sa.id
            WHERE COALESCE(confirmed.total_repaid, 0) > sa.amount
         ) overpaid_advances"
    );
    if ($overpaidAdvances > 0) {
        throw new RuntimeException(
            "Found $overpaidAdvances advance(s) with confirmed repayments above the original amount. "
            . 'No balances were changed; reconcile these records before retrying.'
        );
    }
    db_execute(
        "UPDATE advance_repayments
         SET transaction_reference = CONCAT('ADV-', LPAD(id, 12, '0'))
         WHERE transaction_reference IS NULL OR transaction_reference = ''"
    );
    $duplicateReferences = (int) db_fetch_scalar(
        'SELECT COUNT(*) FROM (
            SELECT transaction_reference
            FROM advance_repayments
            GROUP BY transaction_reference
            HAVING COUNT(*) > 1
         ) duplicate_references'
    );
    if ($duplicateReferences > 0) {
        throw new RuntimeException(
            "Found $duplicateReferences duplicate advance repayment reference(s). "
            . 'References must be resolved before retrying.'
        );
    }
    db()->exec('ALTER TABLE advance_repayments MODIFY COLUMN transaction_reference VARCHAR(80) NOT NULL');
    if (!migration_index_exists('advance_repayments', 'uq_advance_repayments_reference')) {
        db()->exec('ALTER TABLE advance_repayments ADD UNIQUE KEY uq_advance_repayments_reference (transaction_reference)');
    }
    if (!migration_index_exists('advance_repayments', 'idx_advance_repayments_status')) {
        db()->exec('ALTER TABLE advance_repayments ADD KEY idx_advance_repayments_status (salary_advance_id, status)');
    }
    migration_add_foreign_key_if_missing(
        'advance_repayments',
        'fk_advance_repayments_reversed_by',
        'reversed_by_user_id',
        'users',
        'id',
        'SET NULL'
    );

    db_execute(
        "UPDATE salary_advances sa
         LEFT JOIN (
             SELECT salary_advance_id, SUM(amount) AS total_repaid
             FROM advance_repayments
             WHERE status = 'POSTED'
             GROUP BY salary_advance_id
         ) confirmed ON confirmed.salary_advance_id = sa.id
         SET sa.total_repaid = COALESCE(confirmed.total_repaid, 0),
             sa.outstanding_balance = GREATEST(sa.amount - COALESCE(confirmed.total_repaid, 0), 0),
             sa.status = CASE
                 WHEN sa.status IN ('WRITTEN_OFF', 'CANCELLED') THEN sa.status
                 WHEN COALESCE(confirmed.total_repaid, 0) >= sa.amount THEN 'CLEARED'
                 WHEN COALESCE(confirmed.total_repaid, 0) > 0 THEN 'PARTIALLY_PAID'
                 ELSE 'ACTIVE'
             END"
    );

    migration_ensure_enum('payroll_periods', 'status', ['DRAFT', 'PREPARED', 'APPROVED', 'PAID', 'CLOSED', 'CANCELLED'], 'DRAFT');
    migration_add_column_if_missing('payroll_periods', 'cancelled_at', 'DATETIME NULL AFTER `closed_at`');
    migration_add_column_if_missing('payroll_periods', 'cancelled_by_user_id', 'INT UNSIGNED NULL AFTER `cancelled_at`');
    migration_add_column_if_missing('payroll_periods', 'cancellation_reason', 'VARCHAR(255) NULL AFTER `cancelled_by_user_id`');
    migration_add_foreign_key_if_missing(
        'payroll_periods',
        'fk_payroll_cancelled_by',
        'cancelled_by_user_id',
        'users',
        'id',
        'SET NULL'
    );
    migration_ensure_enum('payroll_entries', 'status', ['PENDING', 'APPROVED', 'PAID', 'CANCELLED'], 'PENDING');

    migration_add_column_if_missing('salary_payments', 'status', "ENUM('POSTED','VOIDED') NOT NULL DEFAULT 'POSTED' AFTER `reference`");
    migration_ensure_enum('salary_payments', 'status', ['POSTED', 'VOIDED'], 'POSTED');
    migration_add_column_if_missing('salary_payments', 'voided_at', 'DATETIME NULL AFTER `status`');
    migration_add_column_if_missing('salary_payments', 'voided_by_user_id', 'INT UNSIGNED NULL AFTER `voided_at`');
    migration_add_column_if_missing('salary_payments', 'void_reason', 'VARCHAR(255) NULL AFTER `voided_by_user_id`');
    migration_add_foreign_key_if_missing(
        'salary_payments',
        'fk_salary_payments_voided_by',
        'voided_by_user_id',
        'users',
        'id',
        'SET NULL'
    );
}

$pdo = db();
$pdo->exec(
    "CREATE TABLE IF NOT EXISTS schema_migrations (
        version VARCHAR(120) NOT NULL PRIMARY KEY,
        applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
     ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);

$files = glob(__DIR__ . '/migrations/*.sql');
if ($files === false) {
    throw new RuntimeException('Unable to list database migrations.');
}
sort($files, SORT_STRING);
$onlyMigration = null;
foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with((string) $argument, '--only=')) {
        $onlyMigration = substr((string) $argument, 7);
        break;
    }
    if (!str_starts_with((string) $argument, '--')) {
        $onlyMigration = preg_replace('/\.sql$/', '', (string) $argument);
        break;
    }
}
if ($onlyMigration !== null && !preg_match('/^\d{3}_[a-z0-9_]+$/', $onlyMigration)) {
    throw new InvalidArgumentException('Specify one exact migration version, such as 041_advance_reconciliation.');
}

foreach ($files as $file) {
    $filename = basename($file);
    if (!preg_match('/^\d{3}_[a-z0-9_]+\.sql$/', $filename)) {
        throw new RuntimeException("Invalid migration filename: $filename");
    }

    $version = substr($filename, 0, -4);
    if ($onlyMigration !== null && $version !== $onlyMigration) {
        continue;
    }
    if (db_fetch_scalar('SELECT version FROM schema_migrations WHERE version = ?', [$version]) !== null) {
        echo "Skipped $version (already applied)\n";
        continue;
    }

    $sql = file_get_contents($file);
    if ($sql === false || trim($sql) === '') {
        throw new RuntimeException("Migration is missing or empty: $filename");
    }

    echo "Applying $version...\n";
    try {
        if ($version === '032_consolidate_salary_tax_rules') {
            $invalidTaxRates = (int) db_fetch_scalar(
                'SELECT COUNT(*) FROM salary_tax_rules
                 WHERE tax_rate < 0 OR tax_rate > 100 OR tax_rate <> TRUNCATE(tax_rate, 0)'
            );
            $invalidStatutoryDefaults = (int) db_fetch_scalar(
                "SELECT COUNT(*) FROM deduction_types
                 WHERE is_active = 1
                   AND (is_statutory = 1 OR category = 'STATUTORY')
                   AND calculation_method = 'PERCENTAGE'
                   AND (default_percentage < 0 OR default_percentage > 100
                        OR default_percentage <> TRUNCATE(default_percentage, 0))"
            );
            $invalidStatutoryAssignments = (int) db_fetch_scalar(
                "SELECT COUNT(*) FROM employee_deductions ed
                 JOIN deduction_types dt ON dt.id = ed.deduction_type_id
                 WHERE (dt.is_statutory = 1 OR dt.category = 'STATUTORY')
                   AND dt.calculation_method = 'PERCENTAGE'
                   AND ed.is_active = 1
                   AND (ed.percentage < 0 OR ed.percentage > 100
                        OR ed.percentage <> TRUNCATE(ed.percentage, 0))"
            );
            if ($invalidTaxRates > 0 || $invalidStatutoryDefaults > 0 || $invalidStatutoryAssignments > 0) {
                throw new RuntimeException(
                    "Found $invalidTaxRates invalid salary-tax rate(s), $invalidStatutoryDefaults invalid active statutory deduction default(s), "
                    . "and $invalidStatutoryAssignments invalid active statutory deduction assignment(s). "
                    . 'No rates were changed; review and correct them before retrying.'
                );
            }
        } elseif ($version === '033_unique_salary_tax_rule_bands') {
            $duplicateTaxBands = (int) db_fetch_scalar(
                'SELECT COUNT(*) FROM (
                    SELECT tax_type, tax_level, minimum_taxable_amount, effective_date
                    FROM salary_tax_rules
                    GROUP BY tax_type, tax_level, minimum_taxable_amount, effective_date
                    HAVING COUNT(*) > 1
                 ) duplicate_bands'
            );
            if ($duplicateTaxBands > 0) {
                throw new RuntimeException(
                    "Found $duplicateTaxBands duplicate salary-tax band key(s). "
                    . 'No index was created; review duplicate rules before retrying.'
                );
            }
        } elseif ($version === '041_advance_reconciliation') {
            apply_advance_reconciliation_migration();
            $sql = '';
        }
        if (trim($sql) !== '') $pdo->exec($sql);
        db_insert('INSERT INTO schema_migrations (version) VALUES (?)', [$version]);
    } catch (Throwable $e) {
        fwrite(STDERR, "Migration $version failed: {$e->getMessage()}\n");
        exit(1);
    }
}

echo "Database migrations are up to date.\n";
