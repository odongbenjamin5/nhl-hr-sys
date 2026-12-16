<?php
/**
 * Approve a payroll period (PREPARED -> APPROVED).
 */
require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../../../includes/auth.php';
require_once __DIR__ . '/../../../includes/audit.php';
require_once __DIR__ . '/../../../includes/functions.php';

start_session();
require_admin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_csrf()) {
    redirect_with_error('/payroll/monthly.php', 'Invalid request. Please try again.');
}

$id = (int) post('id', 0);
if (!$id) redirect_with_error('/payroll/monthly.php', 'Payroll period not found.');

try {
    $period = db_transaction(function () use ($id): array {
        $period = db_fetch_one("SELECT * FROM payroll_periods WHERE id = ? FOR UPDATE", [$id]);
        if (!$period) throw new DomainException('Payroll period not found.');
        if ($period['status'] !== 'PREPARED') {
            throw new DomainException("Cannot approve payroll in status {$period['status']}.");
        }

        db_execute(
            "UPDATE payroll_periods SET status = 'APPROVED', approved_by_user_id = ?, approved_at = NOW() WHERE id = ? AND status = 'PREPARED'",
            [current_user_id(), $id]
        );
        db_execute(
            "UPDATE payroll_entries SET status = 'APPROVED' WHERE payroll_period_id = ? AND status = 'PENDING'",
            [$id]
        );
        log_audit('APPROVE', 'payroll_period', (string) $id, "Approved payroll for " . period_label((int) $period['month'], (int) $period['year']));
        return $period;
    });
} catch (DomainException $ex) {
    redirect_with_error("/payroll/view.php?id=$id", $ex->getMessage());
} catch (Throwable $ex) {
    error_log('Payroll approval failed: ' . $ex->getMessage());
    redirect_with_error("/payroll/view.php?id=$id", 'Payroll approval failed. No changes were saved.');
}

redirect_with_success("/payroll/view.php?id=$id", 'Payroll approved. Ready to record payments.');
