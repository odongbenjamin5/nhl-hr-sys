<?php
/**
 * Salary Payments - list recent payments + record manual payment.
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

$search = trim((string) query('search', ''));
$method = query('method', '');
$status = query('status', 'POSTED');
$format = query('format', '');
$printScope = query('print', '');
if (!in_array($method, ['', 'BANK_TRANSFER', 'CASH', 'CHEQUE', 'MOBILE_MONEY'], true)) $method = '';
if (!in_array($status, ['', 'POSTED', 'VOIDED'], true)) $status = 'POSTED';
$where = [];
$params = [];
if ($search !== '') {
    $where[] = '(e.employee_number LIKE ? OR e.first_name LIKE ? OR e.last_name LIKE ? OR sp.reference LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like);
}
if ($method !== '') { $where[] = 'sp.payment_method = ?'; $params[] = $method; }
if ($status !== '') { $where[] = 'sp.status = ?'; $params[] = $status; }
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$totalRows = (int) db_fetch_scalar(
    "SELECT COUNT(*) FROM salary_payments sp JOIN employees e ON e.id = sp.employee_id$whereSql",
    $params
);
$state = report_page_state($totalRows);
$limit = report_limit_sql($state, $format, $printScope);
$payments = db_fetch_all(
    "SELECT sp.*, e.employee_number, e.first_name, e.last_name,
            pp.month, pp.year, u.name AS recorded_by_name
     FROM salary_payments sp
     JOIN employees e ON e.id = sp.employee_id
     LEFT JOIN payroll_periods pp ON pp.id = sp.payroll_period_id
     LEFT JOIN users u ON u.id = sp.recorded_by_user_id
     $whereSql
     ORDER BY sp.created_at DESC, sp.id DESC$limit",
    $params
);

if ($format === 'csv') {
    header('Content-Type:text/csv;charset=utf-8');
    header('Content-Disposition:attachment;filename="nhl_salary_payment_report_' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['Date', 'Employee #', 'Employee', 'Period', 'Amount', 'Method', 'Reference', 'Status', 'Recorded By'], ',', '"', '\\');
    foreach ($payments as $p) {
        fputcsv($out, [
            $p['payment_date'], csv_safe_text($p['employee_number']), csv_safe_text($p['first_name'] . ' ' . $p['last_name']),
            $p['month'] ? period_label((int) $p['month'], (int) $p['year']) : '',
            $p['amount'], csv_safe_text($p['payment_method']), csv_safe_text($p['reference']), csv_safe_text($p['status']),
            csv_safe_text($p['recorded_by_name']),
        ], ',', '"', '\\');
    }
    fclose($out);
    exit;
}

layout_header('Salary Payments', $totalRows . ' payments');
render_report_header('Salary Payment Register', array_values(report_filters_active([
    'search' => 'Search',
    'method' => 'Payment method',
    'status' => 'Payment status',
])));
page_header('Salary Payments', 'Records of all salary disbursements',
    btn('Payment History', '/payments/history.php', 'outline-secondary', 'sm', 'clock-history'));

?>
<form method="get" class="card card-body shadow-sm mb-3 no-print">
    <div class="row g-2 align-items-end">
        <div class="col-md-5"><label class="form-label small text-muted mb-1">Search</label><input type="text" name="search" class="form-control" value="<?= e($search) ?>" placeholder="Employee or reference"></div>
        <div class="col-md-3"><label class="form-label small text-muted mb-1">Method</label><select name="method" class="form-select"><option value="">All</option><?php foreach (['BANK_TRANSFER','CASH','CHEQUE','MOBILE_MONEY'] as $m): ?><option value="<?= $m ?>" <?= $method === $m ? 'selected' : '' ?>><?= e(humanize_enum($m)) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Status</label><select name="status" class="form-select"><option value="POSTED" <?= $status === 'POSTED' ? 'selected' : '' ?>>Posted</option><option value="VOIDED" <?= $status === 'VOIDED' ? 'selected' : '' ?>>Voided</option><option value="" <?= $status === '' ? 'selected' : '' ?>>All</option></select></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Rows</label><select name="per_page" class="form-select"><?php foreach ([5, 10, 25, 50, 100] as $size): ?><option value="<?= $size ?>" <?= $state['per_page'] === $size ? 'selected' : '' ?>><?= $size ?></option><?php endforeach; ?><option value="all" <?= $state['per_page'] === 0 ? 'selected' : '' ?>>All</option></select></div>
        <div class="col-auto"><button type="submit" class="btn btn-primary">Apply Filters</button><a href="<?= e(app_url('/payments/payments.php')) ?>" class="btn btn-outline-secondary">Clear</a></div>
    </div>
</form>
<div class="mb-3 no-print"><?= render_report_print_buttons(report_print_href('all'), report_export_href('csv')) ?></div>

<?php
card_start('', '', true);
if (empty($payments)):
    empty_state('No payments yet', 'Payroll payments will appear here once you process a payroll.', 'bank2');
else:
    table_start(['Employee', 'Period', 'Amount', 'Method', 'Reference', 'Status', 'Date', 'By']);
    foreach ($payments as $p): ?>
        <tr>
            <td>
                <a href="<?= e(app_url('/employees/profile.php?id=' . (int) $p['employee_id'])) ?>" class="text-decoration-none">
                    <div class="fw-semibold"><?= e($p['first_name'] . ' ' . $p['last_name']) ?></div>
                    <div class="text-muted small"><code><?= e($p['employee_number']) ?></code></div>
                </a>
            </td>
            <td><?= $p['month'] ? e(period_label((int)$p['month'], (int)$p['year'])) : '—' ?></td>
            <td class="fw-semibold"><?= e(money($p['amount'])) ?></td>
            <td><?= badge(humanize_enum($p['payment_method']), 'primary') ?></td>
            <td class="small"><code><?= e($p['reference'] ?: '—') ?></code></td>
            <td><?= badge(humanize_enum($p['status']), $p['status'] === 'POSTED' ? 'success' : 'secondary') ?></td>
            <td class="text-muted small"><?= e(fmt_date($p['payment_date'])) ?></td>
            <td class="text-muted small"><?= e($p['recorded_by_name'] ?: '—') ?></td>
        </tr>
        <?php
    endforeach;
    table_end();
    if ($printScope !== 'all') render_report_pagination($state);
endif;
card_end();
render_report_auto_print();
layout_footer();
