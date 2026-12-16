<?php
/**
 * Payment History - searchable history of all payments.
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

$search = trim(query('search', ''));
$method = query('method', '');
$status = query('status', 'POSTED');
$startDate=trim(query('start_date',''));
$endDate=trim(query('end_date',''));
$format=query('format','');
$printScope=query('print','');
if (($startDate&&!is_valid_date($startDate))||($endDate&&!is_valid_date($endDate))||($startDate&&$endDate&&$endDate<$startDate))redirect_with_error('/payments/history.php','Enter a valid inclusive date range.');
if (!in_array($status, ['', 'POSTED', 'VOIDED'], true)) $status = 'POSTED';

$where = []; $params = [];
if ($search !== '') {
    $where[] = "(e.employee_number LIKE ? OR e.first_name LIKE ? OR e.last_name LIKE ? OR sp.reference LIKE ?)";
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like);
}
if ($method !== '') { $where[] = "sp.payment_method = ?"; $params[] = $method; }
if ($status !== '') { $where[] = "sp.status = ?"; $params[] = $status; }
if($startDate!==''){$where[]="sp.payment_date>=?";$params[]=$startDate;}
if($endDate!==''){$where[]="sp.payment_date<=?";$params[]=$endDate;}
$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

$total=(int)db_fetch_scalar("SELECT COUNT(*) FROM salary_payments sp JOIN employees e ON e.id=sp.employee_id LEFT JOIN payroll_periods pp ON pp.id=sp.payroll_period_id $whereSql",$params);
$summary=db_fetch_one("SELECT COALESCE(SUM(CASE WHEN sp.status = 'POSTED' THEN sp.amount ELSE 0 END),0) AS total_amount FROM salary_payments sp JOIN employees e ON e.id=sp.employee_id LEFT JOIN payroll_periods pp ON pp.id=sp.payroll_period_id $whereSql",$params);
$state=report_page_state($total);
$limit=report_limit_sql($state,$format,$printScope);
$rows=db_fetch_all(
    "SELECT sp.*, e.employee_number, e.first_name, e.last_name, pp.month, pp.year, u.name AS recorded_by_name
     FROM salary_payments sp
     JOIN employees e ON e.id = sp.employee_id
     LEFT JOIN payroll_periods pp ON pp.id = sp.payroll_period_id
     LEFT JOIN users u ON u.id = sp.recorded_by_user_id
     $whereSql
     ORDER BY sp.payment_date DESC, sp.id DESC$limit",
    $params
);
$totalAmount=(float)($summary['total_amount']??0);

$methodOptions = array_map(fn($m) => [
    'value' => $m, 'label' => humanize_enum($m), 'selected' => $method === $m,
], ['BANK_TRANSFER', 'CASH', 'CHEQUE', 'MOBILE_MONEY']);

if ($format === 'csv') {
    header('Content-Type:text/csv;charset=utf-8');
    header('Content-Disposition:attachment;filename="nhl_payment_history_'.date('Ymd').'.csv"');
    $out=fopen('php://output','w');fprintf($out,chr(0xEF).chr(0xBB).chr(0xBF));
    fputcsv($out,['Date','Employee #','Name','Period','Amount','Method','Reference','Status','Recorded By'],',','"','\\');
    foreach($rows as$p) fputcsv($out,[ $p['payment_date'],csv_safe_text($p['employee_number']),csv_safe_text($p['first_name'].' '.$p['last_name']),$p['month']?period_label((int)$p['month'],(int)$p['year']):'', $p['amount'],csv_safe_text($p['payment_method']),csv_safe_text($p['reference']),csv_safe_text($p['status']),csv_safe_text($p['recorded_by_name'])],',','"','\\');
    fclose($out);exit;
}
$active=report_filters_active(['search'=>'Search','method'=>'Method','status'=>'Status','start_date'=>'Paid from','end_date'=>'Paid through']);

layout_header('Payment History', count($rows) . ' payments · ' . money($totalAmount));
render_report_header('Payment History',array_values($active));
page_header('Payment History', 'All salary payments, searchable');
?>
<div class="d-flex gap-2 mb-3 no-print"><?=render_report_print_buttons(report_print_href('all'),report_export_href('csv'))?></div>

<form method="get" class="card card-body shadow-sm mb-3">
    <div class="row g-2 align-items-end">
        <div class="col-md-6">
            <label class="form-label small text-muted mb-1">Search</label>
            <input type="text" name="search" class="form-control" placeholder="Search employee or reference..." value="<?= e($search) ?>">
        </div>
        <div class="col-md-3">
            <label class="form-label small text-muted mb-1">Method</label>
            <?= form_select('method', $methodOptions, 'All methods') ?>
        </div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Status</label><select name="status" class="form-select"><option value="POSTED" <?= $status === 'POSTED' ? 'selected' : '' ?>>Posted</option><option value="VOIDED" <?= $status === 'VOIDED' ? 'selected' : '' ?>>Voided</option><option value="" <?= $status === '' ? 'selected' : '' ?>>All</option></select></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Paid From</label><input type="date" name="start_date" class="form-control" value="<?=e($startDate)?>"></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Paid Through</label><input type="date" name="end_date" class="form-control" value="<?=e($endDate)?>"></div>
        <div class="col-md-1"><label class="form-label small text-muted mb-1">Rows</label><select name="per_page" class="form-select"><?php foreach ([5, 10, 25, 50, 100]as$s):?><option value="<?=$s?>"<?=$state['per_page']===$s?' selected':''?>><?=$s?></option><?php endforeach;?> <option value="all"<?=$state['per_page']==0?' selected':''?>>All</option></select></div>
        <div class="col-auto">
            <button type="submit" class="btn btn-primary"><i class="bi bi-funnel-fill"></i> Filter</button>
            <a href="<?= e(app_url('/payments/history.php')) ?>" class="btn btn-outline-secondary"><i class="bi bi-arrow-counterclockwise"></i></a>
        </div>
    </div>
</form>

<?php
card_start('', '', true);
if (empty($rows)):
    empty_state('No payments found', 'Adjust filters or process a payroll.', 'bank2');
else:
    table_start(['Date', 'Employee', 'Period', 'Amount', 'Method', 'Reference', 'Status', 'Recorded By']);
    foreach ($rows as $p): ?>
        <tr>
            <td class="text-muted small"><?= e(fmt_date($p['payment_date'])) ?></td>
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
            <td class="text-muted small"><?= e($p['recorded_by_name'] ?: '—') ?></td>
        </tr>
        <?php
    endforeach;
    $footer = '<tr class="fw-bold border-top"><td colspan="3">TOTAL</td><td>' . e(money($totalAmount)) . '</td><td colspan="4"></td></tr>';
    table_end($footer);
endif;
if ($printScope !== 'all' && !empty($rows)) render_report_pagination($state);
card_end();
layout_footer();
