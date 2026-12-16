<?php
/**
 * Per-user display and report preferences.
 */

function &user_preference_cache(): array
{
    static $cache = [];
    return $cache;
}

function user_preference_key_is_valid(string $key): bool
{
    return $key === 'sidebar.collapsed'
        || (strlen($key) <= 150 && preg_match('/^report\.state\.[A-Za-z0-9._\/-]+$/D', $key) === 1);
}

function user_preference_get(string $key, mixed $default = null): mixed
{
    $cache =& user_preference_cache();
    if (!user_preference_key_is_valid($key)) {
        throw new InvalidArgumentException('Unsupported preference key.');
    }

    $userId = function_exists('current_user_id') ? current_user_id() : 0;
    if ($userId < 1) return $default;
    $cacheKey = $userId . ':' . $key;
    if (array_key_exists($cacheKey, $cache)) return $cache[$cacheKey] ?? $default;

    $row = db_fetch_one(
        'SELECT preference_value FROM user_preferences WHERE user_id = ? AND preference_key = ?',
        [$userId, $key]
    );
    if (!$row) {
        $cache[$cacheKey] = null;
        return $default;
    }

    $value = json_decode((string) $row['preference_value'], true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        throw new RuntimeException('A saved user preference could not be decoded.');
    }
    $cache[$cacheKey] = $value;
    return $value ?? $default;
}

function user_preference_set(string $key, mixed $value): void
{
    $cache =& user_preference_cache();
    if (!user_preference_key_is_valid($key)) {
        throw new InvalidArgumentException('Unsupported preference key.');
    }

    if ($key === 'sidebar.collapsed') {
        if (!is_bool($value)) {
            throw new InvalidArgumentException('The sidebar preference must be a boolean.');
        }
    } elseif (!is_array($value) || count($value) > 50) {
        throw new InvalidArgumentException('Report preferences must be a bounded parameter map.');
    }

    $userId = function_exists('current_user_id') ? current_user_id() : 0;
    if ($userId < 1) {
        throw new RuntimeException('An authenticated user is required to save preferences.');
    }

    $encoded = json_encode($value, JSON_THROW_ON_ERROR);
    if (strlen($encoded) > 12000) {
        throw new InvalidArgumentException('The preference value is too large.');
    }

    db_execute(
        'INSERT INTO user_preferences (user_id, preference_key, preference_value)
         VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE preference_value = VALUES(preference_value), updated_at = CURRENT_TIMESTAMP',
        [$userId, $key, $encoded]
    );
    $cacheKey = $userId . ':' . $key;
    $cache[$cacheKey] = $value;
}

function user_preference_delete(string $key): void
{
    $cache =& user_preference_cache();
    if (!user_preference_key_is_valid($key)) {
        throw new InvalidArgumentException('Unsupported preference key.');
    }

    $userId = function_exists('current_user_id') ? current_user_id() : 0;
    if ($userId < 1) {
        throw new RuntimeException('An authenticated user is required to delete preferences.');
    }

    db_execute(
        'DELETE FROM user_preferences WHERE user_id = ? AND preference_key = ?',
        [$userId, $key]
    );
    unset($cache[$userId . ':' . $key]);
}

function user_preferences_reset(): void
{
    $cache =& user_preference_cache();
    $userId = function_exists('current_user_id') ? current_user_id() : 0;
    if ($userId < 1) {
        throw new RuntimeException('An authenticated user is required to reset preferences.');
    }

    db_execute('DELETE FROM user_preferences WHERE user_id = ?', [$userId]);
    $prefix = $userId . ':';
    foreach (array_keys($cache) as $cacheKey) {
        if (str_starts_with($cacheKey, $prefix)) unset($cache[$cacheKey]);
    }
}
