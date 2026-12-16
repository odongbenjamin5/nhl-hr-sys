<?php

use PHPUnit\Framework\TestCase;

final class AuthenticationTest extends TestCase
{
    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testLoginVerifiesPasswordsAndRejectsInactiveAccounts(): void
    {
        $pdo = db();
        if ($pdo->inTransaction()) {
            self::fail('Authentication test requires a clean connection.');
        }

        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $pdo->beginTransaction();

        $suffix = bin2hex(random_bytes(6));
        $activeEmail = 'auth-' . $suffix . '@example.test';
        $inactiveEmail = 'inactive-' . $suffix . '@example.test';
        $password = 'UnitTest!Password2026';

        try {
            db_insert(
                'INSERT INTO users (name, email, password_hash, role, is_active) VALUES (?, ?, ?, ?, 1)',
                ['Authentication Test', $activeEmail, password_hash($password, PASSWORD_BCRYPT), 'HR_ADMIN']
            );
            db_insert(
                'INSERT INTO users (name, email, password_hash, role, is_active) VALUES (?, ?, ?, ?, 0)',
                ['Inactive Test', $inactiveEmail, password_hash($password, PASSWORD_BCRYPT), 'HR_OFFICER']
            );
            $_SESSION = [];
            $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
            $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';

            self::assertFalse(attempt_login($activeEmail, 'incorrect-password'));
            self::assertFalse(attempt_login($inactiveEmail, $password));
            self::assertTrue(attempt_login(strtoupper($activeEmail), $password));
            self::assertSame($activeEmail, current_user()['email']);
        } finally {
            $_SESSION = [];
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_destroy();
            }
        }
    }
}
