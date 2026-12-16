<?php
/**
 * Print one of the two payroll signing sheets for an entry or payroll period.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';

start_session();
require_login();

$requestedEntryId = query('entry_id', 0);
$requestedPeriodId = query('period_id', 0);
$requestedType = query('type', '');
$entryId = is_scalar($requestedEntryId) ? (int) $requestedEntryId : 0;
$periodId = is_scalar($requestedPeriodId) ? (int) $requestedPeriodId : 0;
$documentType = is_scalar($requestedType) ? (string) $requestedType : 'invalid';

if (($entryId > 0) === ($periodId > 0)) {
    http_response_code(400);
    exit('Select one payroll entry or one payroll period.');
}
if (!in_array($documentType, ['', 'salary', 'position'], true)) {
    http_response_code(400);
    exit('The requested payroll sheet is not available.');
}

if ($entryId > 0) {
    $entry = db_fetch_one(
        "SELECT pe.*,
                COALESCE(pe.employee_number_snapshot, e.employee_number) AS employee_number,
                COALESCE(pe.employee_name_snapshot, TRIM(CONCAT_WS(' ', e.first_name, e.last_name, NULLIF(e.other_names, '')))) AS employee_name,
                COALESCE(pe.department_name_snapshot, d.name) AS department_name,
                COALESCE(pe.position_title_snapshot, p.title) AS position_title,
                e.gender, e.department_id, e.position_id,
                e.bank_name, e.bank_account_number, e.bank_account_name,
                pp.month, pp.year, pp.status AS period_status
         FROM payroll_entries pe
         JOIN employees e ON e.id = pe.employee_id
         LEFT JOIN departments d ON d.id = e.department_id
         LEFT JOIN positions p ON p.id = e.position_id
         JOIN payroll_periods pp ON pp.id = pe.payroll_period_id
         WHERE pe.id = ?",
        [$entryId]
    );
    if (!$entry) {
        http_response_code(404);
        exit('Payslip not found.');
    }
    if ($entry['period_status'] === 'CANCELLED' || $entry['status'] === 'CANCELLED') {
        http_response_code(410);
        exit('This payslip was cancelled and is no longer available.');
    }

    $company = db_fetch_one("SELECT * FROM company LIMIT 1");
    $allowances = json_decode($entry['allowance_breakdown'] ?: '[]', true) ?: [];
    $deductions = json_decode($entry['deduction_breakdown'] ?: '[]', true) ?: [];
    $statutoryDeductions = array_values(array_filter(
        $deductions,
        static fn(array $deduction): bool => ($deduction['source'] ?? '') === 'tax_rule'
    ));
    $ordinaryDeductions = array_values(array_filter(
        $deductions,
        static fn(array $deduction): bool => ($deduction['source'] ?? '') !== 'tax_rule'
    ));
    $deductionRateLabel = static function (array $deduction): string {
        if (($deduction['calculation_method'] ?? '') !== 'PERCENTAGE') return '';
        $rate = $deduction['applied_percentage'] ?? 0;
        if (!empty($deduction['is_statutory']) || ($deduction['source'] ?? '') === 'tax_rule') {
            $wholeRate = parse_whole_percentage_rate((string) $rate);
            return $wholeRate === null ? ' (Invalid rate)' : " ($wholeRate%)";
        }
        return (float) $rate > 0 ? ' (' . number_format((float) $rate, 2) . '%)' : '';
    };
    $payrollBreakdown = json_decode($entry['payroll_breakdown'] ?: '[]', true) ?: [];
    $suspension = $payrollBreakdown['unpaid_suspension'] ?? [];
    $advanceBreakdown = is_array($payrollBreakdown['advance_breakdown'] ?? null)
        ? $payrollBreakdown['advance_breakdown']
        : [];
    $contractualBasicSalary = (float) ($payrollBreakdown['contractual_basic_salary'] ?? $entry['basic_salary']);
    $employeeName = $entry['employee_name'];
    $periodLabel = period_label((int) $entry['month'], (int) $entry['year']);
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Payslip — <?= e($employeeName) ?> — <?= e($periodLabel) ?></title>
        <link rel="stylesheet" href="<?= ASSETS_URL ?>/vendor/bootstrap/css/bootstrap.min.css">
        <link rel="stylesheet" href="<?= ASSETS_URL ?>/vendor/bootstrap-icons/font/bootstrap-icons.min.css">
        <style>
            body { background: #f4f6f9; }
            @media print {
                body { background: #fff; }
                .no-print { display: none !important; }
                .payslip-card { box-shadow: none !important; border: none !important; }
            }
            .payslip-card { max-width: 800px; margin: 24px auto; }
            .payslip-table th, .payslip-table td { padding: 0.5rem 0.75rem; }
            .signature-line { border-top: 1px dashed #999; margin-top: 36px; padding-top: 6px; }
        </style>
    </head>
    <body class="py-4">
    <div class="container">
        <div class="card shadow-sm payslip-card">
            <div class="card-header bg-white border-bottom">
                <div class="d-flex justify-content-between align-items-start flex-wrap">
                    <div>
                        <h4 class="mb-0 fw-bold"><?= e($company['name']) ?></h4>
                        <div class="small text-muted">
                            <?= e($company['address']) ?><br>
                            Tel: <?= e($company['phone']) ?> · Email: <?= e($company['email']) ?><br>
                            TIN: <?= e($company['tin_number']) ?> · NSSF: <?= e($company['nssf_registration_number']) ?>
                        </div>
                    </div>
                    <div class="text-end">
                        <h5 class="mb-0 text-primary">Payslip</h5>
                        <div class="small text-muted"><?= e($periodLabel) ?></div>
                    </div>
                </div>
            </div>
            <div class="card-body">
                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <div class="small text-uppercase text-muted fw-semibold">Employee Name</div>
                        <div class="fw-bold"><?= e($employeeName) ?></div>
                        <div class="small text-uppercase text-muted fw-semibold mt-2">Employee Number</div>
                        <div><code><?= e($entry['employee_number']) ?></code></div>
                    </div>
                    <div class="col-md-6">
                        <div class="small text-uppercase text-muted fw-semibold">Department / Position</div>
                        <div class="fw-bold"><?= e($entry['department_name'] ?: '—') ?> · <?= e($entry['position_title'] ?: '—') ?></div>
                        <div class="small text-uppercase text-muted fw-semibold mt-2">Bank Account</div>
                        <div class="small"><?= e($entry['bank_name'] ?: '—') ?> — <?= e($entry['bank_account_number'] ?: '—') ?></div>
                    </div>
                </div>

                <h6 class="text-primary fw-bold mt-4 mb-2"><i class="bi bi-plus-circle"></i> Earnings</h6>
                <table class="table table-sm table-bordered payslip-table mb-3">
                    <thead class="table-light">
                        <tr><th>Description</th><th class="text-end">Amount (UGX)</th></tr>
                    </thead>
                    <tbody>
                        <tr><td>Basic Salary</td><td class="text-end"><?= e(num($contractualBasicSalary)) ?></td></tr>
                        <?php if ((float) ($suspension['amount'] ?? 0) > 0): ?>
                            <tr class="text-danger">
                                <td>Unpaid Suspension (<?= (int) ($suspension['days'] ?? 0) ?> scheduled working days)</td>
                                <td class="text-end">-<?= e(num((float) $suspension['amount'])) ?></td>
                            </tr>
                        <?php endif; ?>
                        <?php foreach ($allowances as $allowance): ?>
                            <tr>
                                <td><?= e($allowance['name']) ?> (<?= !empty($allowance['is_taxable']) ? 'Taxable' : 'Non-taxable' ?> Allowance)</td>
                                <td class="text-end"><?= e(num((float) $allowance['amount'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <tr class="table-light fw-bold">
                            <td>Gross Salary</td>
                            <td class="text-end"><?= e(num((float) $entry['gross_salary'])) ?></td>
                        </tr>
                        <tr>
                            <td>Taxable Earnings</td>
                            <td class="text-end"><?= e(num((float) $entry['taxable_earnings'])) ?></td>
                        </tr>
                    </tbody>
                </table>

                <h6 class="text-danger fw-bold mt-4 mb-2"><i class="bi bi-dash-circle"></i> Deductions</h6>
                <table class="table table-sm table-bordered payslip-table mb-3">
                    <thead class="table-light">
                        <tr><th>Description</th><th class="text-end">Amount (UGX)</th></tr>
                    </thead>
                    <tbody>
                        <?php if ($statutoryDeductions): ?>
                            <tr class="table-light"><th colspan="2">Statutory taxes</th></tr>
                            <?php foreach ($statutoryDeductions as $deduction): ?>
                                <tr>
                                    <td><?= e($deduction['name'] . $deductionRateLabel($deduction)) ?></td>
                                    <td class="text-end"><?= e(num((float) $deduction['amount'])) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        <?php if ($ordinaryDeductions): ?>
                            <tr class="table-light"><th colspan="2">Other deductions</th></tr>
                        <?php endif; ?>
                        <?php foreach ($ordinaryDeductions as $deduction): ?>
                            <tr>
                                <td><?= e(($deduction['code'] ?? '') === 'DISCIPLINARY'
                                    ? 'Other Deductions - Disciplinary'
                                    : $deduction['name'] . $deductionRateLabel($deduction)) ?></td>
                                <td class="text-end"><?= e(($deduction['code'] ?? '') === 'DISCIPLINARY'
                                    ? money_precise($deduction['amount'])
                                    : num((float) $deduction['amount'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$statutoryDeductions && !$ordinaryDeductions): ?>
                            <tr><td colspan="2" class="text-muted text-center">No deductions</td></tr>
                        <?php endif; ?>
                        <tr>
                            <td>Salary Advance Recovery<?= (float) $entry['advance_deduction'] <= 0 ? ' (no deduction this payroll)' : '' ?></td>
                            <td class="text-end"><?= e(num((float) $entry['advance_deduction'])) ?></td>
                        </tr>
                        <?php foreach ($advanceBreakdown as $advance): ?>
                            <tr>
                                <td colspan="2" class="small text-muted">
                                    Advance #<?= (int) ($advance['advance_id'] ?? 0) ?> —
                                    original <?= e(money($advance['original_amount'] ?? 0)) ?>,
                                    previously repaid <?= e(money($advance['previous_repaid'] ?? 0)) ?>,
                                    deducted <?= e(money($advance['amount'] ?? 0)) ?>,
                                    remaining <?= e(money($advance['outstanding_after'] ?? 0)) ?>;
                                    <?= (float) ($advance['outstanding_after'] ?? 0) <= 0 ? 'cleared' : 'partially paid' ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <tr class="table-light fw-bold">
                            <td>Total Deductions</td>
                            <td class="text-end"><?= e(num((float) $entry['total_deductions'] + (float) $entry['advance_deduction'])) ?></td>
                        </tr>
                    </tbody>
                </table>

                <div class="alert alert-info py-2 small">
                    <strong>Employer NSSF:</strong>
                    <?= e(money($entry['employer_nssf'])) ?>
                    — recorded separately and not deducted from employee net pay.
                </div>

                <div class="d-flex justify-content-between align-items-center bg-primary text-white rounded p-3 mt-4">
                    <div class="text-uppercase fw-semibold small" style="letter-spacing:0.5px;">Net Pay for <?= e($periodLabel) ?></div>
                    <div class="h4 mb-0 fw-bold"><?= e(money($entry['net_salary'])) ?></div>
                </div>

                <div class="row mt-5">
                    <div class="col-6"><div class="signature-line small text-muted">HR Authorised Signature</div></div>
                    <div class="col-6"><div class="signature-line small text-muted">Employee Acknowledgement</div></div>
                </div>

                <div class="text-center text-muted mt-4" style="font-size: 11px;">
                    Generated by <?= e(APP_NAME) ?> on <?= e(fmt_date(now_datetime(), true)) ?> · Status: <?= e(humanize_enum($entry['status'])) ?>
                </div>
            </div>
        </div>

        <div class="text-center no-print mt-3">
            <button onclick="window.print()" class="btn btn-primary"><i class="bi bi-printer-fill"></i> Print / Save as PDF</button>
            <a href="javascript:window.close()" class="btn btn-outline-secondary"><i class="bi bi-x-lg"></i> Close</a>
        </div>
    </div>
    </body>
    </html>
    <?php
    exit;
}

$filterSql = $entryId > 0 ? 'pe.id = ?' : 'pe.payroll_period_id = ?';
$filterValue = $entryId > 0 ? $entryId : $periodId;
$employeeDetails = "
    COALESCE(pe.employee_name_snapshot, TRIM(CONCAT_WS(' ', e.first_name, e.last_name, NULLIF(e.other_names, '')))) AS employee_name,
    pp.month, pp.year";

if ($documentType === 'salary') {
    $selectFields = "pe.basic_salary, pe.status AS payment_status, $employeeDetails";
} elseif ($documentType === 'position') {
    $selectFields = "COALESCE(pe.position_title_snapshot, p.title) AS position_title,
        pe.status AS payment_status, $employeeDetails";
} else {
    $selectFields = "pe.id, $employeeDetails";
}

$entries = db_fetch_all(
    "SELECT $selectFields
     FROM payroll_entries pe
     JOIN employees e ON e.id = pe.employee_id
     LEFT JOIN positions p ON p.id = e.position_id
     JOIN payroll_periods pp ON pp.id = pe.payroll_period_id
     WHERE $filterSql
     ORDER BY COALESCE(pe.employee_number_snapshot, e.employee_number)",
    [$filterValue]
);
if (!$entries) {
    http_response_code(404);
    exit('No payroll entries were found for that selection.');
}

$periodLabel = period_label((int) $entries[0]['month'], (int) $entries[0]['year']);
$employeeCount = count($entries);
$scopeQuery = $entryId > 0 ? 'entry_id=' . $entryId : 'period_id=' . $periodId;

if ($documentType === ''):
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Choose Payroll Print Sheet — <?= e($periodLabel) ?></title>
    <link rel="stylesheet" href="<?= ASSETS_URL ?>/vendor/bootstrap/css/bootstrap.min.css">
    <style>
        body { background: #f4f6f9; }
        .choice-wrap { max-width: 760px; margin: 8vh auto; }
    </style>
</head>
<body class="py-4">
<main class="container choice-wrap">
    <div class="card shadow-sm">
        <div class="card-body p-4">
            <h1 class="h4 mb-1">Choose a payroll signing sheet</h1>
            <p class="text-muted mb-4"><?= e($periodLabel) ?> · <?= num($employeeCount) ?> employees</p>
            <div class="d-grid gap-2">
                <a class="btn btn-primary" href="<?= e(app_url('/payslips/view.php?' . $scopeQuery . '&type=salary')) ?>">
                    Salary and Signature Sheet
                </a>
                <a class="btn btn-outline-primary" href="<?= e(app_url('/payslips/view.php?' . $scopeQuery . '&type=position')) ?>">
                    Employee Position and Payment Acknowledgement Sheet
                </a>
            </div>
            <button type="button" class="btn btn-link mt-3 px-0" onclick="window.close()">Close</button>
        </div>
    </div>
</main>
</body>
</html>
<?php
    exit;
endif;

$company = db_fetch_one("SELECT name FROM company LIMIT 1");
$sheetTitle = $documentType === 'salary'
    ? 'Salary and Signature Sheet'
    : 'Employee Position and Payment Acknowledgement Sheet';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($sheetTitle) ?> — <?= e($periodLabel) ?></title>
    <link rel="stylesheet" href="<?= ASSETS_URL ?>/vendor/bootstrap/css/bootstrap.min.css">
    <style>
        body { background: #f4f6f9; }
        .sheet { max-width: 1000px; margin: 24px auto; }
        .sheet-title { text-align: center; margin-bottom: 4px; font-size: 1.35rem; font-weight: 700; }
        .sheet-subtitle { text-align: center; margin-bottom: 20px; color: #64748b; }
        .sheet-table { width: 100%; border-collapse: collapse; }
        .sheet-table th, .sheet-table td { border: 1px solid #495057; padding: 10px 12px; }
        .sheet-table th { background: #f1f3f5; font-weight: 700; }
        .sign-cell { min-width: 180px; height: 44px; }
        @media print {
            @page { margin: 14mm; }
            body { background: #fff; }
            .no-print { display: none !important; }
            .sheet { max-width: none; margin: 0; }
            .sheet-table thead { display: table-header-group; }
            .sheet-table tr { break-inside: avoid; page-break-inside: avoid; }
        }
    </style>
</head>
<body class="py-4">
<main class="container sheet">
    <h1 class="sheet-title"><?= e($company['name'] ?? APP_NAME) ?></h1>
    <div class="sheet-title"><?= e($sheetTitle) ?></div>
    <div class="sheet-subtitle"><?= e($periodLabel) ?></div>

    <table class="sheet-table">
        <thead>
            <?php if ($documentType === 'salary'): ?>
                <tr><th>Employee</th><th>Basic Pay</th><th>Status</th><th>Sign</th></tr>
            <?php else: ?>
                <tr><th>Employee</th><th>Position</th><th>Status</th><th>Sign</th></tr>
            <?php endif; ?>
        </thead>
        <tbody>
            <?php foreach ($entries as $entry): ?>
                <tr>
                    <td><?= e($entry['employee_name']) ?></td>
                    <?php if ($documentType === 'salary'): ?>
                        <td><?= e(money($entry['basic_salary'])) ?></td>
                    <?php else: ?>
                        <td><?= e($entry['position_title'] ?: '—') ?></td>
                    <?php endif; ?>
                    <td><?= $entry['payment_status'] === 'PAID' ? 'Paid' : 'Unpaid' ?></td>
                    <td class="sign-cell"></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <div class="text-center no-print mt-3">
        <button type="button" onclick="window.print()" class="btn btn-primary">Print / Save as PDF</button>
        <button type="button" onclick="window.close()" class="btn btn-outline-secondary">Close</button>
    </div>
</main>
</body>
</html>
