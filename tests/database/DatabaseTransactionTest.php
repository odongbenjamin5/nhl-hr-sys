<?php

use PHPUnit\Framework\TestCase;

final class DatabaseTransactionTest extends TestCase
{
    public function testTransactionCommitsAndRollsBackAtomically(): void
    {
        self::assertStringEndsWith('_test', DB_NAME);
        $pdo = db();
        if ($pdo->inTransaction()) {
            self::fail('Transaction test requires a clean connection.');
        }

        $pdo->exec('DROP TEMPORARY TABLE IF EXISTS phpunit_transaction_probe');
        $pdo->exec('CREATE TEMPORARY TABLE phpunit_transaction_probe (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB');

        try {
            self::assertSame(
                'committed',
                db_transaction(function (): string {
                    db_execute('INSERT INTO phpunit_transaction_probe (id) VALUES (?)', [1]);
                    return 'committed';
                })
            );
            self::assertSame(1, (int) db_fetch_scalar('SELECT COUNT(*) FROM phpunit_transaction_probe'));

            try {
                db_transaction(function (): void {
                    db_execute('INSERT INTO phpunit_transaction_probe (id) VALUES (?)', [2]);
                    throw new RuntimeException('force rollback');
                });
                self::fail('The transaction callback should have thrown.');
            } catch (RuntimeException $exception) {
                self::assertSame('force rollback', $exception->getMessage());
            }

            self::assertSame(1, (int) db_fetch_scalar('SELECT COUNT(*) FROM phpunit_transaction_probe'));

            $pdo->beginTransaction();
            try {
                db_transaction(static function (): void {});
                self::fail('Nested transactions should be rejected.');
            } catch (LogicException $exception) {
                self::assertSame('Nested database transactions are not supported.', $exception->getMessage());
            } finally {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            }
        } finally {
            $pdo->exec('DROP TEMPORARY TABLE IF EXISTS phpunit_transaction_probe');
        }
    }

    public function testServerGeneratedEmployeeAndPositionCodesAreUnique(): void
    {
        $departmentId = db_insert(
            'INSERT INTO departments (name, code) VALUES (?, ?)',
            ['Code Fixture Department', 'CFD-' . strtoupper(bin2hex(random_bytes(3)))]
        );

        $first = db_transaction(function () use ($departmentId): array {
            $employee = allocate_next_employee_number();
            $position = allocate_next_position_code($departmentId);
            return [$employee, $position];
        });
        $second = db_transaction(function () use ($departmentId): array {
            $employee = allocate_next_employee_number();
            $position = allocate_next_position_code($departmentId);
            return [$employee, $position];
        });

        self::assertNotSame($first[0], $second[0]);
        self::assertNotSame($first[1], $second[1]);
    }
}
