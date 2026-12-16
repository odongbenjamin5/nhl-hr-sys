<?php
/**
 * NHL HR & Payroll Management System
 * Configuration file
 *
 * Procedural PHP + MySQL + PDO
 * All sensitive values read from environment variables with safe defaults
 * for the local sandbox only. In production, ALWAYS use env vars.
 */

// ---------------------------------------------------------------------
// Database configuration
// ---------------------------------------------------------------------
$dbUser = getenv('NHL_DB_USER');
$dbPassword = getenv('NHL_DB_PASS');

define('DB_HOST', getenv('NHL_DB_HOST') ?: '127.0.0.1');
define('DB_PORT', getenv('NHL_DB_PORT') ?: '3306');
define('DB_NAME', getenv('NHL_DB_NAME') ?: 'nhl_hr');
define('DB_USER', $dbUser ?: 'root');
define('DB_PASS', $dbPassword === false ? '' : $dbPassword);
define('DB_SOCKET', getenv('NHL_DB_SOCKET') ?: '');

// ---------------------------------------------------------------------
// Application configuration
// ---------------------------------------------------------------------
define('APP_NAME', 'NHL HR & Payroll');
define('APP_SHORT_NAME', 'NHL HR');
define('APP_VERSION', '1.0.0');
$appUrl = trim((string) (getenv('APP_URL') ?: ''));
if ($appUrl === '') {
    $publicRoot = realpath(__DIR__ . '/../public');
    $scriptFile = realpath($_SERVER['SCRIPT_FILENAME'] ?? '');
    $scriptName = parse_url($_SERVER['SCRIPT_NAME'] ?? '', PHP_URL_PATH);

    if ($publicRoot !== false && $scriptFile !== false && is_string($scriptName)
        && str_starts_with($scriptFile, $publicRoot . DIRECTORY_SEPARATOR)) {
        $relativeScript = '/' . str_replace(DIRECTORY_SEPARATOR, '/', substr($scriptFile, strlen($publicRoot) + 1));
        if (str_ends_with($scriptName, $relativeScript)) {
            $appUrl = substr($scriptName, 0, -strlen($relativeScript));
        }
    }
}
define('APP_URL', rtrim($appUrl, '/'));

function app_url(string $path = ''): string
{
    $baseUrl = rtrim(APP_URL, '/');
    if ($path === '') {
        return $baseUrl === '' ? '/' : $baseUrl . '/';
    }
    if (!str_starts_with($path, '/') || str_starts_with($path, '//')) {
        return $path;
    }
    $basePath = parse_url($baseUrl, PHP_URL_PATH);
    if (is_string($basePath) && $basePath !== '' && $basePath !== '/') {
        $basePath = rtrim($basePath, '/');
        if ($path === $basePath || str_starts_with($path, $basePath . '/')) {
            $scheme = parse_url($baseUrl, PHP_URL_SCHEME);
            if ($scheme === null) {
                return $path;
            }
            $host = parse_url($baseUrl, PHP_URL_HOST);
            $port = parse_url($baseUrl, PHP_URL_PORT);
            return $scheme . '://' . $host . ($port === null ? '' : ':' . $port) . $path;
        }
    }
    if ($baseUrl === '' || $path === $baseUrl || str_starts_with($path, $baseUrl . '/')) {
        return $path;
    }
    return $baseUrl . $path;
}

define('APP_TIMEZONE', 'Africa/Kampala');
define('APP_CURRENCY', 'UGX');
define('APP_LOCALE', 'en_UG');

date_default_timezone_set(APP_TIMEZONE);

// ---------------------------------------------------------------------
// Paths
// ---------------------------------------------------------------------
define('ROOT_PATH', dirname(__DIR__));
define('PUBLIC_PATH', ROOT_PATH . '/public');
define('UPLOAD_PATH', ROOT_PATH . '/storage/uploads');
define('PHOTO_PATH', UPLOAD_PATH . '/photos');
define('DOC_PATH', UPLOAD_PATH . '/documents');
define('ASSETS_URL', app_url('/assets'));

// ---------------------------------------------------------------------
// Session configuration
// ---------------------------------------------------------------------
define('SESSION_NAME', 'NHL_HR_SESSION');
define('SESSION_LIFETIME', 28800); // 8 hours
$secureCookieSetting = getenv('NHL_COOKIE_SECURE');
$secureCookie = $secureCookieSetting === false
    ? (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    : filter_var($secureCookieSetting, FILTER_VALIDATE_BOOLEAN);
define('SESSION_COOKIE_SECURE', $secureCookie);

// ---------------------------------------------------------------------
// Initial HR administrator identity (the password is supplied out-of-band)
// ---------------------------------------------------------------------
define('DEFAULT_HR_EMAIL', 'admin@nhl.co.ug');
define('DEFAULT_HR_NAME', 'HR Administrator');

// ---------------------------------------------------------------------
// Error reporting (production vs development)
// ---------------------------------------------------------------------
if (getenv('APP_ENV') === 'production') {
    error_reporting(E_ALL & ~E_DEPRECATED & ~E_STRICT);
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
    if (!$dbUser || strtolower($dbUser) === 'root' || $dbPassword === false || $dbPassword === '') {
        error_log('Production configuration rejected: database credentials must use a non-root account and non-empty password.');
        http_response_code(500);
        echo 'Application configuration error: production database credentials are not configured safely.';
        exit(1);
    }
} else {
    error_reporting(E_ALL);
    ini_set('display_errors', '1');
    ini_set('log_errors', '1');
}

// Ensure upload directories exist
foreach ([UPLOAD_PATH, PHOTO_PATH, DOC_PATH] as $dir) {
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
}
