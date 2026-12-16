<?php
/**
 * Change employee status action.
 */
require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../../../includes/auth.php';
require_once __DIR__ . '/../../../includes/audit.php';
require_once __DIR__ . '/../../../includes/functions.php';
require_once __DIR__ . '/../../../includes/hr_modules.php';

start_session();
require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_csrf()) {
    redirect('/employees/index.php');
}

$employeeId = (int) post('employee_id');
$newStatus  = post('new_status');
$effectiveDate = post('effective_date') ?: today_date();

if (!$employeeId || !in_array($newStatus, ['ACTIVE','PROBATION','ON_LEAVE','SUSPENDED','RESIGNED','TERMINATED','RETIRED'], true) || !is_valid_date($effectiveDate)) {
    redirect_with_error("/employees/profile.php?id=$employeeId", 'Invalid status.');
}

$emp = db_fetch_one("SELECT employee_number, first_name, last_name, employment_status FROM employees WHERE id = ?", [$employeeId]);
if (!$emp) redirect_with_error('/employees/index.php', 'Employee not found.');

try {
    db_transaction(function () use ($employeeId, $newStatus, $effectiveDate): void {
        hr_apply_employee_status_change($employeeId, $newStatus, $effectiveDate);
    });
} catch (Throwable $ex) {
    error_log('Employee status update failed: ' . $ex->getMessage());
    redirect_with_error("/employees/profile.php?id=$employeeId", 'Employee status could not be updated. Please try again.');
}

redirect_with_success("/employees/profile.php?id=$employeeId", "Status changed to " . humanize_enum($newStatus) . ".");
