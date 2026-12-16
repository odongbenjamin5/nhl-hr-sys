<?php
/**
 * Payroll Period detail view - shows all entries for a period.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/components.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/../../includes/reporting.php';

start_session();
require_login();

$id = (int) query('id', 0);
if (!$id) redirect_with_error('/payroll/monthly.php', 'Payroll period not found.');

$period = db_fetch_one(
    "SELECT pp.*, u1.name AS prepared_by_name, u2.name AS approved_by_name
     FROM payroll_periods pp
     LEFT JOIN users u1 ON u1.id = pp.prepared_by_user_id
     LEFT JOIN users u2 ON u2.id = pp.approved_by_user_id
     WHERE pp.id = ?",
    [$id]
);
if (!$period) redirect_with_error('/payroll/monthly.php', 'Payroll period not found.');

$search = trim((string) query('search', ''));
$deptId = (int) query('department_id', 0);
$status = query('status', '');
$paye = query('paye_applicable', '');
$nssf = query('nssf_applicable', '');
$format = query('format', '');
$printScope = query('print', '');
if (!in_array($status, ['', 'PENDING', 'APPROVED', 'PAID', 'CANCELLED'], true)) $status = '';
if (!in_array($paye, ['', 'yes', 'no'], true)) $paye = '';
if (!in_array($nssf, ['', 'yes', 'no'], true)) $nssf = '';
$where = ['pe.payroll_period_id = ?'];
$params = [$id];
if ($search !== '') {
    $where[] = '(COALESCE(pe.employee_number_snapshot,e.employee_number) LIKE ?
                 OR COALESCE(pe.employee_name_snapshot,e.first_name) LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like);
}
if ($deptId > 0) { $where[] = 'e.department_id = ?'; $params[] = $deptId; }
if ($status !== '') { $where[] = 'pe.status = ?'; $params[] = $status; }
if ($paye !== '') {
    $where[] = "JSON_UNQUOTE(JSON_EXTRACT(pe.payroll_breakdown, '$.paye_applicable')) = ?";
    $params[] = $paye === 'yes' ? 'true' : 'false';
}
if ($nssf !== '') {
    $where[] = "JSON_UNQUOTE(JSON_EXTRACT(pe.payroll_breakdown, '$.nssf_applicable')) = ?";
    $params[] = $nssf === 'yes' ? 'true' : 'false';
}
$whereSql = ' WHERE ' . implode(' AND ', $where);
$totalRows = (int) db_fetch_scalar(
    "SELECT COUNT(*) FROM payroll_entries pe JOIN employees e ON e.id = pe.employee_id$whereSql",
    $params
);
$state = report_page_state($totalRows);
$limit = report_limit_sql($state, $format, $printScope);

$entries = db_fetch_all(
    "SELECT pe.*,
            COALESCE(pe.employee_number_snapshot, e.employee_number) AS employee_number,
            COALESCE(pe.employee_name_snapshot, TRIM(CONCAT_WS(' ', e.first_name, e.last_name, NULLIF(e.other_names, '')))) AS employee_name,
            COALESCE(pe.department_name_snapshot, d.name) AS department_name,
            COALESCE(pe.position_title_snapshot, p.title) AS position_title
     FROM payroll_entries pe
     JOIN employees e ON e.id = pe.employee_id
     LEFT JOIN departments d ON d.id = e.department_id
     LEFT JOIN positions p ON p.id = e.position_id
     $whereSql
     ORDER BY COALESCE(pe.employee_number_snapshot, e.employee_number)$limit",
    $params
);

if ($format === 'csv') {
    header('Content-Type:text/csv;charset=utf-8');
    header('Content-Disposition:attachment;filename="nhl_payroll_view_' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['Employee #', 'Employee', 'Department', 'Basic', 'Allowances', 'Gross', 'Deductions', 'PAYE', 'NSSF', 'Other Statutory Taxes', 'Other Deductions', 'Employer NSSF', 'Advance', 'Net', 'Status'], ',', '"', '\\');
    foreach ($entries as $pe) {
        $breakdown = json_decode($pe['payroll_breakdown'] ?: '[]', true) ?: [];
        $advanceBreakdown = is_array($breakdown['advance_breakdown'] ?? null)
            ? $breakdown['advance_breakdown']
            : [];
        $payeApplicable = array_key_exists('paye_applicable', $breakdown) ? (bool) $breakdown['paye_applicable'] : null;
        $nssfApplicable = array_key_exists('nssf_applicable', $breakdown) ? (bool) $breakdown['nssf_applicable'] : null;
        $deductions = json_decode($pe['deduction_breakdown'] ?: '[]', true) ?: [];
        $otherStatutoryTaxes = array_sum(array_map(
            static fn(array $deduction): float => (float) $deduction['amount'],
            array_filter(
                $deductions,
                static fn(array $deduction): bool => ($deduction['source'] ?? '') === 'tax_rule'
                    && !in_array(($deduction['code'] ?? ''), ['PAYE', 'NSSF-EMP'], true)
            )
        ));
        $other = (float) $pe['total_deductions'] - (float) $pe['paye']
            - (float) $pe['employee_nssf'] - $otherStatutoryTaxes;
        fputcsv($out, [
            csv_safe_text($pe['employee_number']), csv_safe_text($pe['employee_name']),
            csv_safe_text($pe['department_name']), $pe['basic_salary'], $pe['total_allowances'],
            $pe['gross_salary'], $pe['total_deductions'],
            $payeApplicable === null ? 'Not Recorded' : ($payeApplicable ? $pe['paye'] : 'Not Applicable'),
            $nssfApplicable === null ? 'Not Recorded' : ($nssfApplicable ? $pe['employee_nssf'] : 'Not Applicable'),
            $otherStatutoryTaxes, $other, $pe['employer_nssf'], $pe['advance_deduction'], $pe['net_salary'], csv_safe_text($pe['status']),
        ], ',', '"', '\\');
    }
    fclose($out);
    exit;
}

$departments = db_fetch_all("SELECT id, name FROM departments WHERE is_active = 1 ORDER BY name");

$actions = btn('Back', '/payroll/monthly.php', 'outline-secondary', 'sm', 'arrow-left');
if ($period['status'] === 'PREPARED') {
    $actions .= '<form method="post" action="' . e(app_url('/actions/payroll/approve.php')) . '" class="d-inline" onsubmit="return confirm(\'Approve this payroll period?\')">'
        . csrf_field()
        . '<input type="hidden" name="id" value="' . (int) $id . '">'
        . btn_submit('Approve Payroll', 'warning', 'sm', 'check2-circle')
        . '</form>';
}
if ($period['status'] === 'APPROVED') {
    $actions .= '<form method="post" action="' . e(app_url('/actions/payroll/pay.php')) . '" class="d-inline" onsubmit="return confirm(\'Record payment for every payroll entry?\')">'
        . csrf_field()
        . '<input type="hidden" name="id" value="' . (int) $id . '">'
        . btn_submit('Mark All Paid', 'success', 'sm', 'cash-stack')
        . '</form>';
}
$canRecalculate = in_array($period['status'], ['PREPARED', 'APPROVED'], true)
    && (current_user()['role'] ?? '') === 'HR_ADMIN';
if ($canRecalculate) {
    $actions .= '<form method="post" action="' . e(app_url('/payroll/prepare.php')) . '" class="d-inline" onsubmit="return confirm(\'Recalculate this payroll from current HR and advance data? It will require approval again.\')">'
        . csrf_field()
        . '<input type="hidden" name="month" value="' . (int) $period['month'] . '">'
        . '<input type="hidden" name="year" value="' . (int) $period['year'] . '">'
        . '<input type="hidden" name="action" value="recalculate">'
        . btn_submit('Recalculate', 'outline-primary', 'sm', 'arrow-repeat')
        . '</form>';
}
if (in_array($period['status'], ['PAID', 'CLOSED'])) {
    $actions .= btn('Generate Payslips', '/payslips/generate.php?period_id=' . (int)$id, 'primary', 'sm', 'printer-fill');
}
$canCancelPayroll = in_array($period['status'], ['DRAFT', 'PREPARED', 'APPROVED', 'PAID'], true)
    && (current_user()['role'] ?? '') === 'HR_ADMIN';
if ($canCancelPayroll) {
    $actions .= '<a href="#cancel-payroll" class="btn btn-outline-danger btn-sm"><i class="bi bi-x-circle"></i> Cancel Payroll</a>';
}

layout_header('Payroll: ' . period_label((int)$period['month'], (int)$period['year']), 'Status: ' . humanize_enum($period['status']));
render_report_header('Employee Payroll View', array_values(report_filters_active([
    'search' => 'Search',
    'department_id' => 'Department',
    'status' => 'Payment status',
    'paye_applicable' => 'PAYE applicability',
    'nssf_applicable' => 'NSSF applicability',
])));
breadcrumb([
    ['label' => 'Payroll', 'href' => '/payroll/monthly.php'],
    ['label' => period_label((int)$period['month'], (int)$period['year'])],
]);
page_header('Payroll: ' . period_label((int)$period['month'], (int)$period['year']), 'Status: ' . humanize_enum($period['status']), $actions);
?>
<?php if ($period['status'] === 'CANCELLED'): ?>
    <div class="alert alert-warning">
        <strong>Payroll cancelled.</strong>
        <?= e($period['cancellation_reason'] ?: 'No cancellation reason recorded.') ?>
        <?php if (!empty($period['cancelled_at'])): ?>
            <span class="d-block small mt-1">Cancelled <?= e(fmt_date($period['cancelled_at'], true)) ?>.</span>
        <?php endif; ?>
    </div>
<?php elseif ($canCancelPayroll): ?>
    <form method="post" action="<?= e(app_url('/actions/payroll/cancel.php')) ?>"
          id="cancel-payroll" class="card card-body border-danger mb-3 no-print"
          onsubmit="return confirm('Cancel this payroll period and reverse any associated advance repayments?');">
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= (int) $id ?>">
        <div class="fw-semibold text-danger mb-1">Cancel this payroll period</div>
        <?php if ($period['status'] === 'PAID'): ?>
            <p class="small text-muted mb-2">
                This voids the system payment records and reverses linked advance repayments. It cannot retrieve funds;
                all external salary disbursements must already have been reversed.
            </p>
        <?php else: ?>
            <p class="small text-muted mb-2">This cancels the unpaid payroll and reverses any linked advance repayment records.</p>
        <?php endif; ?>
        <label class="form-label" for="cancellation-reason">Authorised reason</label>
        <textarea class="form-control mb-2" id="cancellation-reason" name="reason" rows="2"
                  minlength="10" maxlength="255" required></textarea>
        <?php if ($period['status'] === 'PAID'): ?>
            <div class="form-check mb-3">
                <input class="form-check-input" type="checkbox" id="external-reversal-confirmed"
                       name="external_reversal_confirmed" value="1" required>
                <label class="form-check-label" for="external-reversal-confirmed">
                    I confirm every salary disbursement in this payroll was reversed outside NHL-HR.
                </label>
            </div>
        <?php endif; ?>
        <div><button type="submit" class="btn btn-danger">Confirm Payroll Cancellation</button></div>
    </form>
<?php endif; ?>
<form method="get" class="card card-body shadow-sm mb-3 no-print">
    <input type="hidden" name="id" value="<?= (int) $id ?>">
    <div class="row g-2 align-items-end">
        <div class="col-md-3"><label class="form-label small text-muted mb-1">Search</label><input type="text" name="search" class="form-control" value="<?= e($search) ?>" placeholder="Employee or number"></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Department</label><select name="department_id" class="form-select"><option value="">All</option><?php foreach ($departments as $d): ?><option value="<?= (int) $d['id'] ?>" <?= $deptId === (int) $d['id'] ? 'selected' : '' ?>><?= e($d['name']) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Payment Status</label><select name="status" class="form-select"><option value="">All</option><?php foreach (['PENDING','APPROVED','PAID'] as $s): ?><option value="<?= $s ?>" <?= $status === $s ? 'selected' : '' ?>><?= e(humanize_enum($s)) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">PAYE</label><select name="paye_applicable" class="form-select"><option value="">All</option><option value="yes" <?= $paye === 'yes' ? 'selected' : '' ?>>Applicable</option><option value="no" <?= $paye === 'no' ? 'selected' : '' ?>>Not Applicable</option></select></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">NSSF</label><select name="nssf_applicable" class="form-select"><option value="">All</option><option value="yes" <?= $nssf === 'yes' ? 'selected' : '' ?>>Applicable</option><option value="no" <?= $nssf === 'no' ? 'selected' : '' ?>>Not Applicable</option></select></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Rows</label><select name="per_page" class="form-select"><?php foreach ([5, 10, 25, 50, 100] as $size): ?><option value="<?= $size ?>" <?= $state['per_page'] === $size ? 'selected' : '' ?>><?= $size ?></option><?php endforeach; ?><option value="all" <?= $state['per_page'] === 0 ? 'selected' : '' ?>>All</option></select></div>
        <div class="col-auto"><button type="submit" class="btn btn-primary">Apply Filters</button><a href="<?= e(app_url('/payroll/view.php?id=' . (int) $id)) ?>" class="btn btn-outline-secondary">Clear</a></div>
    </div>
</form>
<div class="mb-3 no-print"><?= render_report_print_buttons(report_print_href('all'), report_export_href('csv')) ?></div>

<div class="row row-cols-1 row-cols-sm-2 row-cols-lg-3 g-3 mb-2">
    <div class="col"><?php stat_card('Employees', num(count($entries)), 'people-fill', 'primary'); ?></div>
    <div class="col"><?php stat_card('Total Gross', money($period['total_gross']), 'currency-exchange', 'success'); ?></div>
    <div class="col"><?php stat_card('Total Deductions', money($period['total_deductions']), 'dash-circle-fill', 'danger'); ?></div>
    <div class="col"><?php stat_card('Total Net', money($period['total_net']), 'cash-coin', 'primary'); ?></div>
    <div class="col"><?php stat_card('Total Paid', money($period['total_paid']), 'check-circle-fill', 'success'); ?></div>
    <div class="col">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body d-flex align-items-center">
                <div class="flex-shrink-0 me-3">
                    <div class="rounded-3 d-flex align-items-center justify-content-center bg-secondary-subtle text-secondary" style="width:44px;height:44px;">
                        <i class="bi bi-flag-fill fs-4"></i>
                    </div>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <div class="text-uppercase small text-muted fw-semibold stat-label" style="letter-spacing:0.5px;">Status</div>
                    <div class="mt-1"><?= payroll_status_badge($period['status']) ?></div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php
card_start('Payroll Entries', '<span class="text-muted small">Prepared by ' . e($period['prepared_by_name'] ?: '—') . ' on ' . e(fmt_date($period['prepared_at'], true)) . ' · Approved by ' . e($period['approved_by_name'] ?: '—') . '</span>', true);
if (empty($entries)):
    empty_state('No entries', 'This payroll period has no entries.', 'inbox');
else:
    table_start([
        'Employee', 'Dept', 'Basic', 'Allow.', 'Gross', 'Deduct.', 'PAYE', 'NSSF',
        'Other Statutory Tax', 'Other Deductions', 'Advance', 'Net', 'Status',
        ['label' => 'Actions', 'class' => 'text-end']
    ]);
    foreach ($entries as $pe): ?>
        <?php
        $breakdown = json_decode($pe['payroll_breakdown'] ?: '[]', true) ?: [];
        $employmentStatus = $breakdown['employment_status'] ?? null;
        $payeApplicable = array_key_exists('paye_applicable', $breakdown)
            ? (bool) $breakdown['paye_applicable']
            : null;
        $nssfApplicable = array_key_exists('nssf_applicable', $breakdown)
            ? (bool) $breakdown['nssf_applicable']
            : null;
        $taxableAllowances = (float) ($pe['taxable_allowances'] ?? 0);
        $nonTaxableAllowances = (float) ($pe['non_taxable_allowances'] ?? 0);
        $deductionBreakdown = json_decode($pe['deduction_breakdown'] ?: '[]', true) ?: [];
        $otherStatutoryTax = array_sum(array_map(
            static fn(array $deduction): float => (float) $deduction['amount'],
            array_filter(
                $deductionBreakdown,
                static fn(array $deduction): bool => ($deduction['source'] ?? '') === 'tax_rule'
                    && !in_array(($deduction['code'] ?? ''), ['PAYE', 'NSSF-EMP'], true)
            )
        ));
        $disciplinaryDeductions = array_values(array_filter(
            $deductionBreakdown,
            static fn(array $deduction): bool => ($deduction['code'] ?? '') === 'DISCIPLINARY'
        ));
        $unpaidSuspension = $breakdown['unpaid_suspension'] ?? [];
        $otherDeductions = (float) $pe['total_deductions']
            - (float) $pe['paye']
            - (float) $pe['employee_nssf']
            - $otherStatutoryTax;
        ?>
        <tr>
            <td>
                <div class="fw-semibold"><?= e($pe['employee_name']) ?></div>
                <div class="text-muted small"><code><?= e($pe['employee_number']) ?></code></div>
                <?php if ($employmentStatus): ?>
                    <div class="mt-1"><?= status_badge($employmentStatus) ?></div>
                <?php else: ?>
                    <div class="text-muted small mt-1">Employment status not recorded</div>
                <?php endif; ?>
            </td>
            <td class="text-muted small"><?= e($pe['department_name'] ?: '—') ?></td>
            <td>
                <?= e(money($pe['basic_salary'])) ?>
                <?php if ((float) ($unpaidSuspension['amount'] ?? 0) > 0): ?>
                    <div class="small text-muted">
                        Unpaid suspension: <?= e(money($unpaidSuspension['amount'])) ?>
                        (<?= (int) ($unpaidSuspension['days'] ?? 0) ?> scheduled workdays)
                    </div>
                <?php endif; ?>
            </td>
            <td class="text-success">
                <div><?= e(money($pe['total_allowances'])) ?></div>
                <?php if ($taxableAllowances > 0): ?>
                    <div class="small text-muted">Taxable: <?= e(money($taxableAllowances)) ?></div>
                <?php endif; ?>
                <?php if ($nonTaxableAllowances > 0): ?>
                    <div class="small text-muted">Non-taxable: <?= e(money($nonTaxableAllowances)) ?></div>
                <?php endif; ?>
            </td>
            <td class="fw-semibold"><?= e(money($pe['gross_salary'])) ?></td>
            <td class="text-danger"><?= e(money($pe['total_deductions'])) ?></td>
            <td class="text-danger">
                <?= $payeApplicable === null
                    ? 'Not Recorded'
                    : ($payeApplicable ? e(money($pe['paye'])) : 'Not Applicable') ?>
            </td>
            <td class="text-danger">
                <?= $nssfApplicable === null
                    ? 'Not Recorded'
                    : ($nssfApplicable ? e(money($pe['employee_nssf'])) : 'Not Applicable') ?>
                <?php if ((float) $pe['employer_nssf'] > 0): ?>
                    <div class="small text-info">Employer: <?= e(money($pe['employer_nssf'])) ?></div>
                <?php endif; ?>
            </td>
            <td class="text-danger">
                <?= $otherStatutoryTax > 0 ? e(money($otherStatutoryTax)) : '—' ?>
            </td>
            <td class="text-danger">
                <?= e(money($otherDeductions)) ?>
                <?php foreach ($disciplinaryDeductions as $deduction): ?>
                    <div class="small">Other Deductions - Disciplinary: <?= e(money_precise($deduction['amount'])) ?></div>
                <?php endforeach; ?>
            </td>
            <td class="text-danger">
                <?= (float) $pe['advance_deduction'] > 0 ? e(money($pe['advance_deduction'])) : '—' ?>
                <?php foreach ($advanceBreakdown as $advance): ?>
                    <div class="small text-muted mt-1">
                        Advance <?= (int) ($advance['advance_id'] ?? 0) ?>:
                        Original <?= e(money($advance['original_amount'] ?? 0)) ?>;
                        previously repaid <?= e(money($advance['previous_repaid'] ?? 0)) ?>;
                        remaining <?= e(money($advance['outstanding_after'] ?? 0)) ?>
                        (<?= (float) ($advance['outstanding_after'] ?? 0) <= 0 ? 'Cleared' : 'Partially paid' ?>)
                    </div>
                <?php endforeach; ?>
                <?php if ((float) $pe['advance_deduction'] <= 0): ?>
                    <div class="small text-muted">No advance deduction in this payroll</div>
                <?php endif; ?>
            </td>
            <td class="fw-semibold text-success"><?= e(money($pe['net_salary'])) ?></td>
            <td><?= badge(
                humanize_enum($pe['status']),
                $pe['status'] === 'PAID' ? 'success' : ($pe['status'] === 'APPROVED' ? 'warning' : ($pe['status'] === 'CANCELLED' ? 'danger' : 'secondary'))
            ) ?></td>
            <td class="text-end">
                <a href="<?= e(app_url('/payslips/view.php?entry_id=' . (int) $pe['id'])) ?>" class="btn btn-outline-secondary btn-sm" target="_blank" rel="noopener"><i class="bi bi-printer"></i> Payslip Options</a>
            </td>
        </tr>
        <?php
    endforeach;
    $footer = '<tr class="fw-bold border-top">'
        . '<td colspan="2">TOTALS</td>'
        . '<td>' . e(money(array_sum(array_column($entries, 'basic_salary')))) . '</td>'
        . '<td>' . e(money(array_sum(array_column($entries, 'total_allowances')))) . '</td>'
        . '<td>' . e(money(array_sum(array_column($entries, 'gross_salary')))) . '</td>'
        . '<td>' . e(money(array_sum(array_column($entries, 'total_deductions')))) . '</td>'
        . '<td>' . e(money(array_sum(array_column($entries, 'paye')))) . '</td>'
        . '<td>' . e(money(array_sum(array_column($entries, 'employee_nssf')))) . '</td>'
        . '<td>' . e(money(array_sum(array_map(static function (array $entry): float {
            $deductions = json_decode($entry['deduction_breakdown'] ?: '[]', true) ?: [];
            return array_sum(array_map(
                static fn(array $deduction): float => (float) $deduction['amount'],
                array_filter(
                    $deductions,
                    static fn(array $deduction): bool => ($deduction['source'] ?? '') === 'tax_rule'
                        && !in_array(($deduction['code'] ?? ''), ['PAYE', 'NSSF-EMP'], true)
                )
            ));
        }, $entries)))) . '</td>'
        . '<td>' . e(money(array_sum(array_map(static function (array $entry): float {
            $deductions = json_decode($entry['deduction_breakdown'] ?: '[]', true) ?: [];
            $otherStatutory = array_sum(array_map(
                static fn(array $deduction): float => (float) $deduction['amount'],
                array_filter(
                    $deductions,
                    static fn(array $deduction): bool => ($deduction['source'] ?? '') === 'tax_rule'
                        && !in_array(($deduction['code'] ?? ''), ['PAYE', 'NSSF-EMP'], true)
                )
            ));
            return (float) $entry['total_deductions'] - (float) $entry['paye']
                - (float) $entry['employee_nssf'] - $otherStatutory;
        }, $entries)))) . '</td>'
        . '<td>' . e(money(array_sum(array_column($entries, 'advance_deduction')))) . '</td>'
        . '<td>' . e(money(array_sum(array_column($entries, 'net_salary')))) . '</td>'
        . '<td colspan="2"></td>'
        . '</tr>';
    table_end($footer);
    if ($printScope !== 'all') render_report_pagination($state);
endif;
card_end();
render_report_auto_print();
layout_footer();
