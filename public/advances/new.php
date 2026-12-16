<?php
/**
 * New Salary Advance / Loan.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/components.php';
require_once __DIR__ . '/../../includes/layout.php';

start_session();
require_login();

$prefillEmpId = (int) query('employee_id', 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verify_csrf()) {
    $empId = (int) post('employee_id');
    $amount = parse_money(post('amount', '0'));
    $dateIssued = post('date_issued') ?: today_date();
    $repaymentAmount = parse_money(post('repayment_amount', '0'));
    $repaymentStart = post('repayment_start_date') ?: today_date();
    $periods = (int) post('repayment_periods', 1);
    $reason = trim(post('reason', ''));

    if (!$empId || $amount <= 0) redirect_with_error('/advances/new.php', 'Employee and a positive amount are required.');
    if ($periods < 1) $periods = 1;

    // Auto-calculate repayment amount if not provided
    if ($repaymentAmount <= 0) {
        $repaymentAmount = round($amount / $periods, 2);
    }

    $emp = db_fetch_one("SELECT employee_number, first_name, last_name FROM employees WHERE id = ?", [$empId]);
    if (!$emp) redirect_with_error('/advances/new.php', 'Employee not found.');

    $advanceId = db_insert(
        "INSERT INTO salary_advances (employee_id, amount, date_issued, repayment_amount, repayment_start_date, repayment_periods, total_repaid, outstanding_balance, reason, status, issued_by_user_id)
         VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?, 'ACTIVE', ?)",
        [$empId, $amount, $dateIssued, $repaymentAmount, $repaymentStart, $periods, $amount, $reason, current_user_id()]
    );
    log_audit('CREATE', 'salary_advance', (string)$advanceId, "Issued advance of " . money($amount) . " to {$emp['employee_number']}", [
        'employee_id' => $empId, 'amount' => $amount, 'repayment' => $repaymentAmount, 'periods' => $periods
    ]);
    redirect_with_success("/employees/profile.php?id=$empId", 'Salary advance issued.');
}

$employees = db_fetch_all("SELECT id, employee_number, first_name, last_name FROM employees WHERE employment_status IN ('ACTIVE','PROBATION','ON_LEAVE') ORDER BY employee_number");
$outstandingByEmp = [];
foreach (db_fetch_all(
    "SELECT sa.employee_id, SUM(GREATEST(sa.amount - COALESCE(repaid.total_repaid, 0), 0)) AS outstanding
     FROM salary_advances sa
     LEFT JOIN (
         SELECT salary_advance_id, SUM(amount) AS total_repaid
         FROM advance_repayments WHERE status = 'POSTED'
         GROUP BY salary_advance_id
     ) repaid ON repaid.salary_advance_id = sa.id
     WHERE sa.status IN ('ACTIVE', 'PARTIALLY_PAID')
     GROUP BY sa.employee_id"
) as $r) {
    $outstandingByEmp[(int)$r['employee_id']] = (float)$r['outstanding'];
}

$empOptions = array_map(fn($e) => [
    'value' => $e['id'],
    'label' => $e['employee_number'] . ' — ' . $e['first_name'] . ' ' . $e['last_name'],
    'selected' => $prefillEmpId === (int)$e['id'],
    'data' => 'data-outstanding="' . e($outstandingByEmp[(int)$e['id']] ?? 0) . '"',
], $employees);

layout_header('New Salary Advance', 'Issue a loan or salary advance');
breadcrumb([
    ['label' => 'Advances', 'href' => '/advances/history.php'],
    ['label' => 'New'],
]);
page_header('New Salary Advance', 'Issue a loan or salary advance',
    btn('View History', '/advances/history.php', 'outline-secondary', 'sm', 'clock-history'));
?>
<?php form_section('Issue Salary Advance / Loan'); ?>
    <form method="post">
        <?= csrf_field() ?>
        <div class="row g-2">
            <div class="col-md-6">
                <?php
                form_group('Employee', form_select('employee_id', $empOptions, 'Select…'), true, '', '');
                echo '<div class="form-text" id="outstanding-hint"></div>';
                ?>
            </div>
            <div class="col-md-3"><?php form_group('Amount (UGX)', form_input('amount', '', 'text', true, 'e.g. 1,000,000', 'id="amount"'), true); ?></div>
            <div class="col-md-3"><?php form_group('Date Issued', form_input('date_issued', today_date(), 'date')); ?></div>
            <div class="col-md-3"><?php form_group('Repayment Periods (months)', form_input('repayment_periods', '1', 'number', false, '', 'min="1" id="periods"')); ?></div>
            <div class="col-md-3"><?php form_group('Monthly Repayment (UGX)', form_input('repayment_amount', '', 'text', false, 'Auto-calculated if blank', 'id="repayment"')); ?></div>
            <div class="col-md-3"><?php form_group('Repayment Start Date', form_input('repayment_start_date', today_date(), 'date')); ?></div>
            <div class="col-12"><?php form_group('Reason', form_input('reason', '', 'text', false, 'e.g. School fees, medical emergency, rent')); ?></div>
        </div>
        <?= btn_submit('Issue Advance', 'primary', '', 'cash-coin') ?>
    </form>
<?php card_end(); ?>

<script>
function calcRepayment() {
    var amt = parseFloat((document.getElementById('amount').value || '').replace(/[^0-9.]/g, '')) || 0;
    var periods = parseInt(document.getElementById('periods').value) || 1;
    var rep = document.getElementById('repayment');
    if (amt > 0 && periods > 0 && !rep.value) {
        rep.placeholder = (Math.round(amt / periods * 100) / 100).toLocaleString();
    }
}
document.getElementById('amount').addEventListener('input', calcRepayment);
document.getElementById('periods').addEventListener('input', calcRepayment);
document.querySelector('select[name="employee_id"]').addEventListener('change', function() {
    var opt = this.options[this.selectedIndex];
    var out = parseFloat(opt.dataset.outstanding) || 0;
    var hint = document.getElementById('outstanding-hint');
    if (hint) hint.textContent = out > 0 ? ('Outstanding balance: ' + out.toLocaleString() + ' UGX') : '';
});
</script>
<?php layout_footer(); ?>
