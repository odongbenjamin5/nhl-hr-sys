<?php
/**
 * Login POST handler.
 *
 * Receives email + password from the inline login form on /,
 * attempts authentication, then redirects back to / on success or failure.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/functions.php';

start_session();

// If already logged in, go to dashboard
if (is_logged_in()) {
    clear_login_flash();
    redirect('/index.php');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('/');
}

clear_login_flash();
$emailInput = $_POST['email'] ?? null;
$passwordInput = $_POST['password'] ?? null;
$email = is_string($emailInput) ? trim($emailInput) : '';
$password = is_string($passwordInput) ? $passwordInput : '';

if ($email === '' || $password === '' || !is_valid_email($email)) {
    set_login_error_flash('Invalid email or password. Only HR accounts can log in.');
    redirect('/');
}

if (attempt_login($email, $password)) {
    clear_login_flash();
    $next = $_GET['next'] ?? '/index.php';
    if (!str_starts_with($next, '/')) $next = '/index.php';
    redirect($next);
}
set_login_error_flash('Invalid email or password. Only HR accounts can log in.');
redirect('/');
