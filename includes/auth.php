<?php
/**
 * Authentication functions (HR-only login).
 *
 * There is NO employee login in this system. Only HR personnel have accounts.
 * Authentication uses password_hash / password_verify (bcrypt).
 *
 * Authentication uses PHP sessions transported only in protected cookies.
 */

require_once __DIR__ . '/functions.php';

/**
 * Start the cookie-based PHP session.
 */
function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;

    session_set_cookie_params([
        'lifetime' => SESSION_LIFETIME,
        'path'     => '/',
        'domain'   => '',
        'secure'   => SESSION_COOKIE_SECURE,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_name(SESSION_NAME);
    session_start();
}

/**
 * Attempt to log in an HR user with email + password.
 * Returns true on success, false on failure.
 */
function attempt_login(string $email, string $password): bool
{
    $email = trim(strtolower($email));
    $user = db_fetch_one(
        "SELECT id, name, email, password_hash, role, is_active
         FROM users
         WHERE email = ? AND is_active = 1
         LIMIT 1",
        [$email]
    );
    if (!$user) return false;
    if (!password_verify($password, $user['password_hash'])) return false;

    // Persist identity in session
    session_regenerate_id(true);
    $_SESSION['user_id']   = (int) $user['id'];
    $_SESSION['user_name'] = $user['name'];
    $_SESSION['user_email'] = $user['email'];
    $_SESSION['user_role'] = $user['role'];
    $_SESSION['created_at'] = time();

    // Update last login timestamp
    db_execute("UPDATE users SET last_login_at = NOW() WHERE id = ?", [$user['id']]);

    // Audit log
    log_audit('LOGIN', 'user', (string) $user['id'], 'HR user logged in', ['email' => $email]);
    return true;
}

/**
 * Log out the current user.
 */
function logout(): void
{
    if (!empty($_SESSION['user_id'])) {
        log_audit('LOGOUT', 'user', (string) $_SESSION['user_id'], 'HR user logged out');
    }
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $p['path'],
            'domain' => $p['domain'],
            'secure' => $p['secure'],
            'httponly' => $p['httponly'],
            'samesite' => $p['samesite'] ?? 'Lax',
        ]);
    }
    session_destroy();
}

/**
 * Is a user currently logged in?
 */
function is_logged_in(): bool
{
    return !empty($_SESSION['user_id']);
}

/**
 * Require an authenticated HR user; redirect to login otherwise.
 */
function require_login(): void
{
    if (!is_logged_in()) {
        $here = $_SERVER['REQUEST_URI'] ?? '/';
        // Strip legacy token parameters from the "next" URL.
        $here = preg_replace('/[?&]tok=[^&]*/', '', $here);
        redirect('/?next=' . urlencode($here));
    }

    require_once __DIR__ . '/../config/database.php';
    require_once __DIR__ . '/hr_modules.php';
    if (!db()->inTransaction()) {
        hr_apply_due_probation_confirmations();
    }
}

/**
 * Require the user to be an HR_ADMIN (for sensitive actions).
 */
function require_admin(): void
{
    require_login();
    if (($_SESSION['user_role'] ?? '') !== 'HR_ADMIN') {
        http_response_code(403);
        die('Access denied. HR Administrator role required.');
    }
}

/**
 * Get the current user's ID.
 */
function current_user_id(): int
{
    return (int) ($_SESSION['user_id'] ?? 0);
}

/**
 * Get the current user's display name.
 */
function current_user_name(): string
{
    return $_SESSION['user_name'] ?? '';
}

/**
 * Get the current user's role.
 */
function current_user_role(): string
{
    return $_SESSION['user_role'] ?? '';
}

/**
 * Is the current user an HR admin?
 */
function is_admin(): bool
{
    return current_user_role() === 'HR_ADMIN';
}

/**
 * Get the current user as an array (fresh from DB).
 */
function current_user(): ?array
{
    if (!is_logged_in()) return null;
    return db_fetch_one(
        "SELECT id, name, email, role, profile_photo_path, is_active, last_login_at
         FROM users WHERE id = ?",
        [current_user_id()]
    );
}
