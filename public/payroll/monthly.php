<?php
/**
 * Monthly Payroll - list of payroll periods.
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

$status = query('status', '');
$month = (int) query('month', 0);
$year = (int) query('year', 0);
$format = query('format', '');
$printScope = query('print', '');
if (!in_array($status, ['', 'DRAFT', 'PREPARED', 'APPROVED', 'PAID', 'CLOSED', 'CANCELLED'], true)) $status = '';
$where = [];
$params = [];
if ($status !== '') { $where[] = 'pp.status = ?'; $params[] = $status; }
if ($month >= 1 && $month <= 12) { $where[] = 'pp.month = ?'; $params[] = $month; }
if ($year >= 2020) { $where[] = 'pp.year = ?'; $params[] = $year; }
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$totalRows = (int) db_fetch_scalar("SELECT COUNT(*) FROM payroll_periods pp$whereSql", $params);
$state = report_page_state($totalRows);
$limit = report_limit_sql($state, $format, $printScope);

$periods = db_fetch_all(
    "SELECT pp.*,
            (SELECT COUNT(*) FROM payroll_entries pe WHERE pe.payroll_period_id = pp.id) AS entry_count,
            u1.name AS prepared_by_name, u2.name AS approved_by_name
     FROM payroll_periods pp
     LEFT JOIN users u1 ON u1.id = pp.prepared_by_user_id
     LEFT JOIN users u2 ON u2.id = pp.approved_by_user_id
     $whereSql
     ORDER BY pp.year DESC, pp.month DESC$limit",
    $params
);

if ($format === 'csv') {
    header('Content-Type:text/csv;charset=utf-8');
    header('Content-Disposition:attachment;filename="nhl_payroll_period_report_' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['Period', 'Employees', 'Gross', 'Deductions', 'Net', 'Paid', 'Status', 'Prepared By', 'Approved By'], ',', '"', '\\');
    foreach ($periods as $p) {
        fputcsv($out, [
            period_label((int) $p['month'], (int) $p['year']), (int) $p['entry_count'],
            $p['total_gross'], $p['total_deductions'], $p['total_net'], $p['total_paid'],
            csv_safe_text($p['status']), csv_safe_text($p['prepared_by_name']), csv_safe_text($p['approved_by_name']),
        ], ',', '"', '\\');
    }
    fclose($out);
    exit;
}

layout_header('Monthly Payroll', $totalRows . ' periods');
render_report_header('Payroll Period Register', array_values(report_filters_active([
    'month' => 'Month',
    'year' => 'Year',
    'status' => 'Status',
])));
page_header('Monthly Payroll', 'All payroll periods and their statuses',
    btn('Prepare New Payroll', '/payroll/prepare.php', 'primary', 'sm', 'gear-fill'));

?>
<form method="get" class="card card-body shadow-sm mb-3 no-print">
    <div class="row g-2 align-items-end">
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Month</label><select name="month" class="form-select"><option value="">All</option><?php for ($m=1;$m<=12;$m++): ?><option value="<?= $m ?>" <?= $month === $m ? 'selected' : '' ?>><?= e(month_name($m)) ?></option><?php endfor; ?></select></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Year</label><input type="number" name="year" class="form-control" value="<?= $year ?: '' ?>" min="2020"></div>
        <div class="col-md-3"><label class="form-label small text-muted mb-1">Status</label><select name="status" class="form-select"><option value="">All</option><?php foreach (['DRAFT','PREPARED','APPROVED','PAID','CLOSED','CANCELLED'] as $s): ?><option value="<?= $s ?>" <?= $status === $s ? 'selected' : '' ?>><?= e(humanize_enum($s)) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Rows</label><select name="per_page" class="form-select"><?php foreach ([5, 10, 25, 50, 100] as $size): ?><option value="<?= $size ?>" <?= $state['per_page'] === $size ? 'selected' : '' ?>><?= $size ?></option><?php endforeach; ?><option value="all" <?= $state['per_page'] === 0 ? 'selected' : '' ?>>All</option></select></div>
        <div class="col-auto"><button type="submit" class="btn btn-primary">Apply Filters</button><a href="<?= e(app_url('/payroll/monthly.php')) ?>" class="btn btn-outline-secondary">Clear</a></div>
    </div>
</form>
<div class="mb-3 no-print"><?= render_report_print_buttons(report_print_href('all'), report_export_href('csv')) ?></div>

<?php
card_start('', '', true);
if (empty($periods)):
    empty_state('No payroll periods yet', 'Prepare your first payroll.', 'calendar-check');
else:
    table_start(['Period', 'Employees', 'Gross', 'Deductions', 'Net', 'Paid', 'Status', 'Prepared By', 'Approved By', ['label' => 'Actions', 'class' => 'text-end']]);
    foreach ($periods as $p): ?>
        <tr>
            <td class="fw-semibold"><?= e(period_label((int)$p['month'], (int)$p['year'])) ?></td>
            <td><?= (int)$p['entry_count'] ?></td>
            <td><?= e(money($p['total_gross'])) ?></td>
            <td class="text-danger"><?= e(money($p['total_deductions'])) ?></td>
            <td class="fw-semibold"><?= e(money($p['total_net'])) ?></td>
            <td class="text-success"><?= e(money($p['total_paid'])) ?></td>
            <td><?= payroll_status_badge($p['status']) ?></td>
            <td class="text-muted small"><?= e($p['prepared_by_name'] ?: '—') ?></td>
            <td class="text-muted small"><?= e($p['approved_by_name'] ?: '—') ?></td>
            <td class="text-end text-nowrap">
                <a href="<?= e(app_url('/payroll/view.php?id=' . (int) $p['id'])) ?>" class="btn btn-outline-secondary btn-sm"><i class="bi bi-eye"></i></a>
                <?php if ($p['status'] === 'PREPARED'): ?>
                    <a href="<?= e(app_url('/actions/payroll/approve.php?id=' . (int) $p['id'])) ?>" class="btn btn-warning btn-sm" onclick="return confirm('Approve this payroll?')"><i class="bi bi-check2-circle"></i> Approve</a>
                <?php endif; ?>
                <?php if ($p['status'] === 'APPROVED'): ?>
                    <a href="<?= e(app_url('/actions/payroll/pay.php?id=' . (int) $p['id'])) ?>" class="btn btn-success btn-sm" onclick="return confirm('Mark all entries as paid?')"><i class="bi bi-cash-stack"></i> Pay All</a>
                <?php endif; ?>
                <?php if (in_array($p['status'], ['PAID', 'CLOSED'])): ?>
                    <a href="<?= e(app_url('/payslips/generate.php?period_id=' . (int) $p['id'])) ?>" class="btn btn-outline-secondary btn-sm"><i class="bi bi-printer"></i> Payslips</a>
                <?php endif; ?>
            </td>
        </tr>
        <?php
    endforeach;
    table_end();
    if ($printScope !== 'all') render_report_pagination($state);
endif;
card_end();
render_report_auto_print();
layout_footer();
