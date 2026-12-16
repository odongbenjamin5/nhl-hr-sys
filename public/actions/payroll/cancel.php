<?php
/** Cancel a payroll period and reverse any associated advance repayments. */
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

$periodId = (int) post('id', 0);
$reason = trim((string) post('reason', ''));
if (!$periodId || strlen($reason) < 10) {
    redirect_with_error(
        $periodId ? "/payroll/view.php?id=$periodId" : '/payroll/monthly.php',
        'Enter an authorised cancellation reason of at least 10 characters.'
    );
}

try {
    $result = db_transaction(fn(): array => cancel_payroll_period(
        $periodId,
        current_user_id(),
        $reason,
        post('external_reversal_confirmed') === '1'
    ));
} catch (DomainException $exception) {
    redirect_with_error("/payroll/view.php?id=$periodId", $exception->getMessage());
} catch (Throwable $exception) {
    error_log('Payroll cancellation failed: ' . $exception->getMessage());
    redirect_with_error("/payroll/view.php?id=$periodId", 'Payroll cancellation failed. No payroll or advance records were changed.');
}

redirect_with_success(
    "/payroll/view.php?id=$periodId",
    "Payroll cancelled; {$result['payments']} salary payments voided and {$result['repayments']} advance repayments reversed."
);
