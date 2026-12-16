<?php
/**
 * Database connection helper (PDO)
 *
 * CRITICAL: ALL queries in this application MUST use prepared statements
 * via PDO with bound parameters. Never concatenate user input into SQL.
 * This file provides the single shared PDO instance + helper functions.
 */

require_once __DIR__ . '/../config/config.php';

/**
 * Get the shared PDO connection (singleton).
 * Uses persistent connection for performance.
 *
 * @return PDO
 */
function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $dsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4';
        if (DB_SOCKET && DB_SOCKET !== '') {
            // Prefer Unix socket for local performance
            $dsn = 'mysql:unix_socket=' . DB_SOCKET . ';dbname=' . DB_NAME . ';charset=utf8mb4';
        }
        try {
            $pdo = new PDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_PERSISTENT => false,
            ]);
            // Strict SQL mode for safer behaviour
            $pdo->exec("SET sql_mode = 'STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';");
            $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;");
            $pdo->exec("SET time_zone = '+03:00';"); // East Africa Time
        } catch (PDOException $e) {
            // In production, log details; show generic message
            http_response_code(500);
            error_log('Database connection failed: ' . $e->getMessage());
            die('System is unable to connect to the database. Please contact the system administrator.');
        }
    }
    return $pdo;
}

/**
 * Run an INSERT/UPDATE/DELETE and return the number of affected rows.
 *
 * @param string $sql       SQL with placeholders (?, :name)
 * @param array  $params    Bound parameters
 * @return int              Affected row count
 */
function db_execute(string $sql, array $params = []): int
{
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->rowCount();
}

/**
 * Run an INSERT and return the new auto-increment ID.
 *
 * @param string $sql
 * @param array  $params
 * @return string|int       Last insert ID
 */
function db_insert(string $sql, array $params = []): int|string
{
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return (int) db()->lastInsertId();
}

/**
 * Fetch a single row as associative array, or null if not found.
 *
 * @param string $sql
 * @param array  $params
 * @return array|null
 */
function db_fetch_one(string $sql, array $params = []): ?array
{
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $row = $stmt->fetch();
    return $row === false ? null : $row;
}

/**
 * Fetch all rows as an array of associative arrays.
 *
 * @param string $sql
 * @param array  $params
 * @return array
 */
function db_fetch_all(string $sql, array $params = []): array
{
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/**
 * Fetch a single scalar value (first column of first row).
 *
 * @param string $sql
 * @param array  $params
 * @return mixed|null
 */
function db_fetch_scalar(string $sql, array $params = []): mixed
{
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $val = $stmt->fetchColumn();
    return $val === false ? null : $val;
}

/**
 * Begin a transaction.
 */
function db_begin_transaction(): void
{
    db()->beginTransaction();
}

/**
 * Commit the active transaction.
 */
function db_commit(): void
{
    db()->commit();
}

/**
 * Roll back the active transaction.
 */
function db_roll_back(): void
{
    if (db()->inTransaction()) {
        db()->rollBack();
    }
}

/**
 * Run a group of database changes atomically.
 *
 * @param callable(): mixed $operation
 */
function db_transaction(callable $operation): mixed
{
    $pdo = db();
    if ($pdo->inTransaction()) {
        throw new LogicException('Nested database transactions are not supported.');
    }

    $pdo->beginTransaction();
    try {
        $result = $operation();
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Test that the database connection is alive.
 * Used by health checks.
 *
 * @return bool
 */
function db_ping(): bool
{
    try {
        db_fetch_scalar("SELECT 1");
        return true;
    } catch (Throwable $e) {
        return false;
    }
}
