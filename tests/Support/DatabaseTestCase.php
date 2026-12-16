<?php

use PHPUnit\Framework\TestCase;

abstract class DatabaseTestCase extends TestCase
{
    protected int $testUserId;

    protected function setUp(): void
    {
        parent::setUp();

        $pdo = db();
        if ($pdo->inTransaction()) {
            throw new LogicException('A test started with an active database transaction.');
        }

        $pdo->beginTransaction();
        $userId = db_fetch_scalar(
            'SELECT id FROM users WHERE email = ?',
            [getenv('NHL_TEST_ADMIN_EMAIL') ?: 'test-admin@example.test']
        );
        if ($userId === null) {
            $pdo->rollBack();
            throw new RuntimeException('Test database is not initialized. Run tests/database/rebuild.php first.');
        }
        $this->testUserId = (int) $userId;
    }

    protected function tearDown(): void
    {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        parent::tearDown();
    }
}
