<?php
/**
 * Mark all entries in a payroll period as PAID.
 * Creates salary_payments rows and applies advance repayments.
 */
require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../../../includes/auth.php';
require_once __DIR__ . '/../../../includes/audit.php';
require_once __DIR__ . '/../../../includes/functions.php';
require_once __DIR__ . '/../../../includes/payroll.php';

start_session();
require_admin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_csrf()) {
    redirect_with_error('/payroll/monthly.php', 'Invalid request. Please try again.');
}

$id = (int) post('id', 0);
if (!$id) redirect_with_error('/payroll/monthly.php', 'Payroll period not found.');

try {
    $paymentSummary = db_transaction(function () use ($id): array {
        $period = db_fetch_one("SELECT * FROM payroll_periods WHERE id = ? FOR UPDATE", [$id]);
        if (!$period) throw new DomainException('Payroll period not found.');
        if ($period['status'] !== 'APPROVED') {
            throw new DomainException("Payroll must be APPROVED before paying; current status is {$period['status']}.");
        }

        $entries = db_fetch_all(
            "SELECT * FROM payroll_entries WHERE payroll_period_id = ? ORDER BY id FOR UPDATE",
            [$id]
        );
        if (!$entries) throw new DomainException('Payroll has no entries to pay.');

        $paymentRef = 'PAY-' . $period['year'] . str_pad((string) $period['month'], 2, '0', STR_PAD_LEFT);
        $totalPaid = 0.0;
        foreach ($entries as $pe) {
            if ($pe['status'] !== 'APPROVED') {
                throw new DomainException('Every payroll entry must be approved before payment.');
            }

            $reference = $paymentRef . '-' . $pe['id'];
            db_insert(
                "INSERT INTO salary_payments (payroll_entry_id, employee_id, payroll_period_id, amount, payment_date, payment_method, reference, recorded_by_user_id)
                 VALUES (?, ?, ?, ?, ?, 'BANK_TRANSFER', ?, ?)",
                [$pe['id'], $pe['employee_id'], $id, $pe['net_salary'], today_date(), $reference, current_user_id()]
            );
            $updated = db_execute(
                "UPDATE payroll_entries SET status = 'PAID', paid_at = NOW(), payment_reference = ? WHERE id = ? AND status = 'APPROVED'",
                [$reference, $pe['id']]
            );
            if ($updated !== 1) {
                throw new RuntimeException("Payroll entry {$pe['id']} was changed during payment.");
            }

            $breakdown = json_decode($pe['payroll_breakdown'] ?: '[]', true) ?: [];
            apply_advance_repayments_from_payroll(
                (int) $pe['id'],
                (int) $pe['employee_id'],
                current_user_id(),
                (float) $pe['advance_deduction'],
                is_array($breakdown['advance_breakdown'] ?? null) ? $breakdown['advance_breakdown'] : []
            );
            $totalPaid += (float) $pe['net_salary'];
        }

        $updated = db_execute(
            "UPDATE payroll_periods SET status = 'PAID', total_paid = ? WHERE id = ? AND status = 'APPROVED'",
            [round($totalPaid, 2), $id]
        );
        if ($updated !== 1) {
            throw new RuntimeException('Payroll period changed during payment.');
        }
        log_audit('PAY', 'payroll_period', (string) $id, "Marked " . count($entries) . " entries as paid — total " . money($totalPaid));
        return ['count' => count($entries), 'total' => $totalPaid];
    });
} catch (DomainException $ex) {
    redirect_with_error("/payroll/view.php?id=$id", $ex->getMessage());
} catch (Throwable $ex) {
    error_log('Payroll payment failed: ' . $ex->getMessage());
    redirect_with_error("/payroll/view.php?id=$id", 'Payment failed. No payroll or advance balances were changed.');
}

redirect_with_success(
    "/payroll/view.php?id=$id",
    "All {$paymentSummary['count']} entries marked as paid. Advance repayments applied."
);
