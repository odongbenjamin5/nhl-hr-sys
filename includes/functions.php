<?php
/**
 * Core helper functions: formatting, validation, dates, IDs, IO.
 * Procedural style. No classes.
 */

// ---------------------------------------------------------------------
// Money / number formatting
// ---------------------------------------------------------------------

/**
 * Format a number as money in UGX.
 * Example: 1500000 -> "1,500,000 UGX"
 */
function money(float|int|string|null $amount): string
{
    $amount = (float) ($amount ?? 0);
    return number_format($amount, 0, '.', ',') . ' UGX';
}

/**
 * Parse a whole-number percentage rate without silently rounding decimals.
 */
function parse_whole_percentage_rate(mixed $value): ?int
{
    if (!is_string($value) && !is_int($value)) {
        return null;
    }

    $text = trim((string) $value);
    if (!preg_match('/^\d+$/D', $text)) {
        return null;
    }

    $rate = (int) $text;
    return $rate <= 100 ? $rate : null;
}

function money_precise(float|int|string|null $amount): string
{
    return number_format((float) ($amount ?? 0), 2, '.', ',') . ' UGX';
}

/**
 * Format a number with thousands separator (no currency).
 */
function num(float|int|string|null $number): string
{
    return number_format((float) ($number ?? 0), 0, '.', ',');
}

/**
 * Parse a user-entered money string ("1,500,000" or "1500000" or "1.5m")
 * into a float. Strips commas and spaces.
 */
function parse_money(string $input): float
{
    $input = trim($input);
    $input = str_replace([',', ' '], '', $input);
    $input = preg_replace('/[^0-9.\-]/', '', $input);
    return (float) ($input === '' ? 0 : $input);
}

// ---------------------------------------------------------------------
// Date formatting
// ---------------------------------------------------------------------

/**
 * Format a MySQL DATE/DATETIME as "06 Dec 2026" or "06 Dec 2026, 14:30".
 */
function fmt_date(?string $mysqlDate, bool $withTime = false): string
{
    if (!$mysqlDate || $mysqlDate === '0000-00-00' || $mysqlDate === '0000-00-00 00:00:00') {
        return '—';
    }
    $ts = strtotime($mysqlDate);
    if ($ts === false) return '—';
    return date($withTime ? 'd M Y, H:i' : 'd M Y', $ts);
}

/**
 * Today's date as MySQL DATE string.
 */
function today_date(): string
{
    return date('Y-m-d');
}

/**
 * Current timestamp as MySQL DATETIME.
 */
function now_datetime(): string
{
    return date('Y-m-d H:i:s');
}

/**
 * Name of a month (1-12).
 */
function month_name(int $month): string
{
    $names = [1 => 'January', 'February', 'March', 'April', 'May', 'June',
        'July', 'August', 'September', 'October', 'November', 'December'];
    return $names[$month] ?? '';
}

/**
 * "January 2026" given month + year.
 */
function period_label(int $month, int $year): string
{
    return month_name($month) . ' ' . $year;
}

// ---------------------------------------------------------------------
// String / HTML helpers
// ---------------------------------------------------------------------

/**
 * Escape a string for safe HTML output.
 */
function e(?string $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/**
 * Truncate a string to a max length, appending "…".
 */
function truncate(?string $value, int $max = 60): string
{
    $value = (string) ($value ?? '');
    if (mb_strlen($value) <= $max) return $value;
    return mb_substr($value, 0, $max - 1) . '…';
}

/**
 * Generate a URL-safe slug.
 */
function slugify(string $text): string
{
    $text = preg_replace('~[^\pL\d]+~u', '-', $text);
    $text = trim($text, '-');
    $text = strtolower($text);
    return $text ?: 'n-a';
}

/**
 * Get a value from $_POST with default.
 */
function post(string $key, mixed $default = ''): mixed
{
    return isset($_POST[$key]) ? $_POST[$key] : $default;
}

/**
 * Get a value from $_GET with default.
 */
function query(string $key, mixed $default = ''): mixed
{
    if (function_exists('report_preferences_bootstrap')) {
        report_preferences_bootstrap();
    }
    return isset($_GET[$key]) ? $_GET[$key] : $default;
}

// ---------------------------------------------------------------------
// Number to words (for contract documents)
// ---------------------------------------------------------------------

/**
 * Convert an integer to English words (supports up to hundreds of billions).
 * Example: 1250000 -> "One Million Two Hundred Fifty Thousand"
 */
function number_to_words(int $number): string
{
    $number = (int) $number;
    if ($number === 0) return 'Zero';

    $ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine',
        'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen',
        'Seventeen', 'Eighteen', 'Nineteen'];
    $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];
    $scales = [
        1_000_000_000 => 'Billion',
        1_000_000     => 'Million',
        1_000         => 'Thousand',
        100           => 'Hundred',
    ];

    if ($number < 0) return 'Negative ' . number_to_words(-$number);

    $parts = [];
    foreach ($scales as $value => $label) {
        if ($number >= $value) {
            $count = intdiv($number, $value);
            $parts[] = trim(number_to_words($count) . ' ' . $label);
            $number %= $value;
        }
    }
    if ($number >= 20) {
        $t = intdiv($number, 10);
        $r = $number % 10;
        $parts[] = $tens[$t] . ($r > 0 ? '-' . $ones[$r] : '');
    } elseif ($number > 0) {
        $parts[] = $ones[$number];
    }
    return implode(' ', array_filter($parts));
}

/**
 * Money amount in words for contract documents.
 * Example: 1250000 -> "Uganda Shillings One Million Two Hundred Fifty Thousand Only"
 */
function money_to_words(float|int|string|null $amount): string
{
    $value = round((float) ($amount ?? 0), 2);
    $minorUnits = (int) round(abs($value) * 100);
    $words = number_to_words(intdiv($minorUnits, 100));
    $cents = $minorUnits % 100;
    if ($cents > 0) {
        $words .= ' and ' . number_to_words($cents) . ' Cents';
    }
    if ($value < 0) {
        $words = 'Negative ' . $words;
    }
    return 'Uganda Shillings ' . $words . ' Only';
}

/**
 * Long date format for contract documents: "1 December 2026".
 */
function long_date(?string $date): string
{
    if (!$date || $date === '0000-00-00') return '—';
    $ts = strtotime($date);
    if ($ts === false) return '—';
    return date('j F Y', $ts);
}

// ---------------------------------------------------------------------
// Job grade / salary band helpers
// ---------------------------------------------------------------------

/**
 * Resolve the effective job grade for an employee row.
 * Prefers employees.job_grade_id, falls back to the position's grade.
 * Returns the job_grades row or null when no grade is set.
 */
function employee_grade(array $employee): ?array
{
    $gradeId = (int) ($employee['job_grade_id'] ?? 0);
    if (!$gradeId && !empty($employee['position_id'])) {
        $gradeId = (int) db_fetch_scalar("SELECT job_grade_id FROM positions WHERE id = ?", [$employee['position_id']]);
    }
    if (!$gradeId) return null;
    return db_fetch_one("SELECT * FROM job_grades WHERE id = ?", [$gradeId]);
}

/**
 * Is a salary within the grade's [min, max] band?
 * A missing grade is not considered a valid salary band.
 */
function salary_in_range(float $salary, ?array $grade): bool
{
    if (!$grade) return false;
    return $salary >= (float) $grade['min_salary'] && $salary <= (float) $grade['max_salary'];
}

/**
 * Validate basic salary against a configured job grade.
 * A missing grade is an error; salary entry must never silently bypass bands.
 */
function basic_salary_band_error(float $salary, ?array $grade): ?string
{
    if (!$grade) return 'A configured job grade is required to validate basic salary.';
    if (!salary_in_range($salary, $grade)) {
        return 'Basic salary ' . money($salary) . ' is outside the grade band for ' . $grade['name'] .
            ' (' . grade_range_label($grade) . ').';
    }
    return null;
}

/**
 * Human-readable grade band, e.g. "2,000,000 – 4,000,000 UGX".
 */
function grade_range_label(?array $grade): string
{
    if (!$grade) return '';
    return money($grade['min_salary']) . ' – ' . money($grade['max_salary']);
}

// ---------------------------------------------------------------------
// Position code generation
// ---------------------------------------------------------------------

/**
 * Generate the next incremental position code for a department.
 * Format: {DEPARTMENT_CODE}-001, -002, ...
 * Example: department OPS -> OPS-001, OPS-002, ...
 */
function next_position_code(int $departmentId): string
{
    $code = db_fetch_scalar("SELECT code FROM departments WHERE id = ?", [$departmentId]);
    if (!$code) return '';
    $prefix = strtoupper(trim((string) $code));
    $startPos = strlen($prefix) + 2; // position right after the "-": "OPS-001" -> SUBSTRING(code, 5)
    $max = (int) db_fetch_scalar(
        "SELECT COALESCE(MAX(CAST(SUBSTRING(code, ?) AS UNSIGNED)), 0) FROM positions WHERE code LIKE ?",
        [$startPos, $prefix . '-%']
    );
    return $prefix . '-' . str_pad((string) ($max + 1), 3, '0', STR_PAD_LEFT);
}

// ---------------------------------------------------------------------
// Employee number generation
// ---------------------------------------------------------------------

/**
 * Generate the next employee number in the NHL-XXX sequence.
 */
function next_employee_number(): string
{
    $last = db_fetch_scalar(
        "SELECT COALESCE(MAX(CAST(SUBSTRING(employee_number, 5) AS UNSIGNED)), 0)
         FROM employees WHERE employee_number LIKE 'NHL-%'"
    );
    return 'NHL-' . str_pad((string) ((int) $last + 1), 3, '0', STR_PAD_LEFT);
}

/**
 * Reserve the next employee number inside the current database transaction.
 */
function allocate_next_employee_number(): string
{
    $pdo = db();
    if (!$pdo->inTransaction()) {
        throw new LogicException('Employee numbers must be allocated inside a transaction.');
    }

    $row = db_fetch_one(
        "SELECT `last_value` FROM code_sequences WHERE entity_key = 'employee' FOR UPDATE"
    );
    if (!$row) {
        $maximum = (int) db_fetch_scalar(
            "SELECT COALESCE(MAX(CAST(SUBSTRING(employee_number, 5) AS UNSIGNED)), 0)
             FROM employees WHERE employee_number LIKE 'NHL-%'"
        );
        db_insert(
            "INSERT INTO code_sequences (entity_key, `last_value`) VALUES ('employee', ?)
             ON DUPLICATE KEY UPDATE `last_value` = GREATEST(`last_value`, VALUES(`last_value`))",
            [$maximum]
        );
        $row = db_fetch_one(
            "SELECT `last_value` FROM code_sequences WHERE entity_key = 'employee' FOR UPDATE"
        );
    }

    $next = (int) $row['last_value'] + 1;
    db_execute(
        "UPDATE code_sequences SET `last_value` = ? WHERE entity_key = 'employee'",
        [$next]
    );

    while (db_fetch_scalar(
        "SELECT COUNT(*) FROM employees WHERE employee_number = ?",
        ['NHL-' . str_pad((string) $next, 3, '0', STR_PAD_LEFT)]
    )) {
        $next++;
        db_execute(
            "UPDATE code_sequences SET `last_value` = ? WHERE entity_key = 'employee'",
            [$next]
        );
    }

    return 'NHL-' . str_pad((string) $next, 3, '0', STR_PAD_LEFT);
}

/**
 * Generate a short code from a human-readable name.
 */
function name_acronym(string $name, int $maxLength = 12): string
{
    $name = trim(preg_replace('/[^A-Za-z0-9 ]+/', ' ', $name) ?? '');
    $words = preg_split('/\s+/', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    if (count($words) === 1) {
        $single = strtoupper(preg_replace('/[^A-Z0-9]/i', '', $words[0]) ?: '');
        return substr($single, 0, $maxLength);
    }
    $acronym = '';
    foreach ($words as $word) {
        $acronym .= strtoupper(substr($word, 0, 1));
    }
    return substr($acronym, 0, $maxLength);
}

/**
 * Reserve a unique named-code candidate inside the current transaction.
 */
function allocate_named_code(string $entity, string $name, int $maxLength = 12): string
{
    $prefix = name_acronym($name, $maxLength);
    if ($prefix === '') $prefix = strtoupper(substr($entity, 0, $maxLength));

    $table = match ($entity) {
        'department' => 'departments',
        'allowance' => 'allowance_types',
        'deduction' => 'deduction_types',
        default => throw new InvalidArgumentException('Unknown code entity.')
    };
    $entityKey = $entity . ':' . $prefix;
    $row = db_fetch_one(
        "SELECT `last_value` FROM code_sequences WHERE entity_key = ? FOR UPDATE",
        [$entityKey]
    );
    $suffix = $row ? (int) $row['last_value'] : 0;
    if (!$row) {
        db_insert(
            "INSERT INTO code_sequences (entity_key, `last_value`) VALUES (?, 0)",
            [$entityKey]
        );
    }

    while (true) {
        $candidate = $suffix === 0
            ? $prefix
            : $prefix . '-' . str_pad((string) $suffix, 3, '0', STR_PAD_LEFT);
        if (!db_fetch_scalar("SELECT COUNT(*) FROM $table WHERE code = ?", [$candidate])) {
            db_execute(
                "UPDATE code_sequences SET `last_value` = ? WHERE entity_key = ?",
                [$suffix + 1, $entityKey]
            );
            return $candidate;
        }
        $suffix++;
    }
}

/**
 * Reserve the next position code for a department inside the current transaction.
 */
function allocate_next_position_code(int $departmentId): string
{
    $pdo = db();
    if (!$pdo->inTransaction()) {
        throw new LogicException('Position codes must be allocated inside a transaction.');
    }

    $department = db_fetch_one("SELECT code FROM departments WHERE id = ? FOR UPDATE", [$departmentId]);
    if (!$department) return '';

    $prefix = strtoupper(trim((string) $department['code']));
    $entityKey = 'position:' . $departmentId;
    $row = db_fetch_one(
        "SELECT `last_value` FROM code_sequences WHERE entity_key = ? FOR UPDATE",
        [$entityKey]
    );
    if (!$row) {
        $maximum = (int) db_fetch_scalar(
            "SELECT COALESCE(MAX(CAST(SUBSTRING(code, LOCATE('-', code) + 1) AS UNSIGNED)), 0)
             FROM positions WHERE department_id = ?",
            [$departmentId]
        );
        db_insert(
            "INSERT INTO code_sequences (entity_key, `last_value`) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE `last_value` = GREATEST(`last_value`, VALUES(`last_value`))",
            [$entityKey, $maximum]
        );
        $row = db_fetch_one(
            "SELECT `last_value` FROM code_sequences WHERE entity_key = ? FOR UPDATE",
            [$entityKey]
        );
    }

    $next = (int) $row['last_value'] + 1;
    while (true) {
        $candidate = $prefix . '-' . str_pad((string) $next, 3, '0', STR_PAD_LEFT);
        if (!db_fetch_scalar("SELECT COUNT(*) FROM positions WHERE code = ?", [$candidate])) {
            db_execute(
                "UPDATE code_sequences SET `last_value` = ? WHERE entity_key = ?",
                [$next, $entityKey]
            );
            return $candidate;
        }
        $next++;
    }
}

// ---------------------------------------------------------------------
// Validation
// ---------------------------------------------------------------------

/**
 * Validate an email address.
 */
function is_valid_email(string $email): bool
{
    return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}

/**
 * Validate a date string (YYYY-MM-DD).
 */
function is_valid_date(?string $date): bool
{
    if (!$date || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) return false;
    $parts = explode('-', $date);
    return checkdate((int) $parts[1], (int) $parts[2], (int) $parts[0]);
}

/**
 * Validate a CSV monetary value before parsing it.
 */
function is_valid_import_money(string $amount): bool
{
    return (bool) preg_match(
        '/^-?(?:\d+|\d{1,3}(?:[ ,]\d{3})+)(?:\.\d{1,2})?$/D',
        trim($amount)
    );
}

/**
 * Normalize phone numbers for duplicate checks and unique storage.
 */
function normalize_phone(string $phone): string
{
    return preg_replace('/[^0-9]/', '', $phone) ?: '';
}

/**
 * Normalize email addresses for duplicate checks and unique storage.
 */
function normalize_email(string $email): string
{
    return strtolower(trim($email));
}

/**
 * Convert a supported bulk-import date to YYYY-MM-DD.
 */
function parse_import_date(string $value): ?string
{
    $value = trim($value);
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)
        && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
        return $m[1] . '-' . $m[2] . '-' . $m[3];
    }
    if (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/', $value, $m)
        && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
        return sprintf('%04d-%02d-%02d', (int) $m[3], (int) $m[2], (int) $m[1]);
    }
    return null;
}

/**
 * Validate that a string is a valid Ugandan phone number (basic check).
 */
function is_valid_phone(string $phone): bool
{
    $phone = preg_replace('/\s+/', '', $phone);
    return (bool) preg_match('/^\+?\d{9,15}$/', $phone);
}

/**
 * Neutralize spreadsheet formula prefixes in exported text fields.
 */
function csv_safe_text($value): string
{
    $value = (string) $value;
    if (preg_match('/^[\x00-\x20]*[=+\-@]/', $value) || preg_match('/^[\x00-\x1F]/', $value)) {
        return "'" . $value;
    }
    return $value;
}

/**
 * Build an authenticated URL for a privately stored employee file.
 */
function private_file_url(string $relativePath, bool $inline = false): string
{
    return app_url('/files.php?path=' . rawurlencode($relativePath) . ($inline ? '&disposition=inline' : ''));
}

// ---------------------------------------------------------------------
// File upload helpers
// ---------------------------------------------------------------------

/**
 * Save an uploaded photo. Returns the relative path or null on failure.
 */
function save_employee_photo(array $file, string $employeeNumber): ?string
{
    if (!isset($file['tmp_name']) || $file['error'] !== UPLOAD_ERR_OK) return null;
    $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);
    if (!isset($allowed[$mime])) return null;
    $ext = $allowed[$mime];
    $filename = bin2hex(random_bytes(16)) . '.' . $ext;
    $dest = PHOTO_PATH . '/' . $filename;
    if (!move_uploaded_file($file['tmp_name'], $dest)) return null;
    return 'photos/' . $filename;
}

/**
 * Save an uploaded document. Returns the relative path or null on failure.
 */
function save_document(array $file, string $prefix): ?string
{
    if (!isset($file['tmp_name']) || $file['error'] !== UPLOAD_ERR_OK) return null;
    $allowed = ['application/pdf' => 'pdf',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'image/jpeg' => 'jpg', 'image/png' => 'png'];
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);
    if (!isset($allowed[$mime])) return null;
    $ext = $allowed[$mime];
    $filename = bin2hex(random_bytes(16)) . '.' . $ext;
    $dest = DOC_PATH . '/' . $filename;
    if (!move_uploaded_file($file['tmp_name'], $dest)) return null;
    return 'documents/' . $filename;
}

// ---------------------------------------------------------------------
// Flash messages
// ---------------------------------------------------------------------

/**
 * Set a flash message (success, error, warning, info).
 */
function set_flash(string $type, string $message): void
{
    if (!isset($_SESSION['flash'])) $_SESSION['flash'] = [];
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

/**
 * Get and clear all flash messages.
 */
function get_flash(): array
{
    $flash = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return array_values(array_filter($flash, static function ($message): bool {
        return !is_array($message)
            || ($message['message'] ?? null) !== 'Report preferences saved to your account.';
    }));
}

/**
 * Store the one-time error shown after a failed login attempt.
 */
function set_login_error_flash(string $message): void
{
    $_SESSION['login_flash'] = ['type' => 'error', 'message' => $message];
}

/**
 * Consume and clear the login-only flash message.
 */
function consume_login_flash(): ?array
{
    $flash = $_SESSION['login_flash'] ?? null;
    unset($_SESSION['login_flash']);

    if (!is_array($flash) || ($flash['type'] ?? null) !== 'error' || !is_string($flash['message'] ?? null)) {
        return null;
    }
    return $flash;
}

/**
 * Clear a pending login error before a new attempt or after successful login.
 */
function clear_login_flash(): void
{
    unset($_SESSION['login_flash']);
}

// ---------------------------------------------------------------------
// Redirect
// ---------------------------------------------------------------------

/**
 * Redirect to a path inside the app.
 */
function redirect(string $path): void
{
    header('Location: ' . app_url($path));
    exit;
}

/**
 * Redirect with a flash success message.
 */
function redirect_with_success(string $path, string $message): void
{
    set_flash('success', $message);
    redirect($path);
}

/**
 * Redirect with a flash error message.
 */
function redirect_with_error(string $path, string $message): void
{
    set_flash('error', $message);
    redirect($path);
}

// ---------------------------------------------------------------------
// Misc
// ---------------------------------------------------------------------

/**
 * Compute initials from a name (max 2 chars).
 */
function initials(string $name): string
{
    $parts = explode(' ', trim($name));
    $out = '';
    foreach ($parts as $p) {
        if ($p !== '') $out .= strtoupper($p[0]);
        if (strlen($out) >= 2) break;
    }
    return $out;
}

/**
 * Generate a CSRF token and store in session.
 */
function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Render a hidden CSRF input field.
 */
function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

/**
 * Verify a CSRF token from POST against the session.
 */
function verify_csrf(): bool
{
    $token = $_POST['csrf_token'] ?? '';
    return !empty($token) && hash_equals($_SESSION['csrf_token'] ?? '', $token);
}

/**
 * Get the client IP address (best-effort).
 */
function client_ip(): string
{
    $headers = ['HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'REMOTE_ADDR'];
    foreach ($headers as $h) {
        if (!empty($_SERVER[$h])) {
            $ip = trim(explode(',', $_SERVER[$h])[0]);
            if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
        }
    }
    return '0.0.0.0';
}

/**
 * Get the user agent (truncated).
 */
function user_agent(): string
{
    $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
    return substr($ua, 0, 250);
}

/**
 * Make a label from an enum value like "ON_LEAVE" -> "On Leave".
 */
function humanize_enum(string $value): string
{
    return ucwords(strtolower(str_replace('_', ' ', $value)));
}

/**
 * Status badge CSS class for an employee status.
 * Returns Bootstrap 5 text-bg-* class.
 */
function status_badge_class(string $status): string
{
    return match ($status) {
        'ACTIVE'     => 'text-bg-success',
        'PROBATION'  => 'text-bg-info',
        'ON_LEAVE'   => 'text-bg-warning',
        'SUSPENDED'  => 'text-bg-warning',
        'RESIGNED'   => 'text-bg-secondary',
        'TERMINATED' => 'text-bg-danger',
        'RETIRED'    => 'text-bg-secondary',
        default      => 'text-bg-secondary',
    };
}

/**
 * Status badge CSS class for a payroll period status.
 * Returns Bootstrap 5 text-bg-* class.
 */
function payroll_status_badge_class(string $status): string
{
    return match ($status) {
        'DRAFT'    => 'text-bg-secondary',
        'PREPARED' => 'text-bg-info',
        'APPROVED' => 'text-bg-warning',
        'PAID'     => 'text-bg-success',
        'CLOSED'   => 'text-bg-secondary',
        'CANCELLED' => 'text-bg-danger',
        default    => 'text-bg-secondary',
    };
}
