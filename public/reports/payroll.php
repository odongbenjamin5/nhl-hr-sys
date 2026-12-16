<?php
/**
 * Payroll Reports - filtered, paginated, printable and exportable.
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

$periodId = (int) query('period_id', 0);
$deptId = (int) query('department_id', 0);
$status = query('status', '');
$search = trim(query('search', ''));
$format = query('format', '');
$printScope = query('print', '');

$where = [];
$params = [];
if ($periodId > 0) { $where[] = "pe.payroll_period_id = ?"; $params[] = $periodId; }
if ($deptId > 0) { $where[] = "COALESCE(pe.department_name_snapshot, d.name) = (SELECT name FROM departments WHERE id = ?)"; $params[] = $deptId; }
if ($status !== '') { $where[] = "pe.status = ?"; $params[] = $status; }
if ($search !== '') {
    $where[] = "(COALESCE(pe.employee_number_snapshot,e.employee_number) LIKE ? OR COALESCE(pe.employee_name_snapshot,e.first_name) LIKE ?)";
    $like = '%' . $search . '%';
    array_push($params, $like, $like);
}
$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';
$baseSelect = "FROM payroll_entries pe
     JOIN employees e ON e.id = pe.employee_id
     LEFT JOIN departments d ON d.id = e.department_id
     $whereSql";

$totalRows = $periodId > 0
    ? (int) db_fetch_scalar("SELECT COUNT(*) $baseSelect", $params)
    : 0;
$summary = $periodId > 0
    ? db_fetch_one("SELECT COUNT(*) AS employee_count, COALESCE(SUM(pe.basic_salary),0) AS basic,
                           COALESCE(SUM(pe.total_allowances),0) AS allowances,
                           COALESCE(SUM(pe.total_deductions),0) AS deductions,
                           COALESCE(SUM(pe.advance_deduction),0) AS advances,
                           COALESCE(SUM(pe.gross_salary),0) AS gross,
                           COALESCE(SUM(pe.net_salary),0) AS net
                    $baseSelect", $params)
    : null;
$state = report_page_state($totalRows);
$limit = report_limit_sql($state, $format, $printScope);
$rows = $periodId > 0
    ? db_fetch_all(
        "SELECT pe.*,
                COALESCE(pe.employee_number_snapshot,e.employee_number) AS employee_number,
                COALESCE(pe.employee_name_snapshot,TRIM(CONCAT_WS(' ',e.first_name,e.last_name,NULLIF(e.other_names,'')))) AS employee_name,
                COALESCE(pe.department_name_snapshot,d.name) AS department_name
         $baseSelect
         ORDER BY COALESCE(pe.employee_number_snapshot,e.employee_number) ASC, pe.id ASC$limit",
        $params
    )
    : [];

if ($format === 'csv' && $periodId > 0) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="nhl_payroll_report_' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['Employee #','Name','Department','Basic','Allowances','Gross','Deductions','Advance','Net','Status'], ',', '"', '\\');
    foreach ($rows as $r) fputcsv($out, [
        csv_safe_text($r['employee_number']), csv_safe_text($r['employee_name']), csv_safe_text($r['department_name']),
        $r['basic_salary'], $r['total_allowances'], $r['gross_salary'], $r['total_deductions'], $r['advance_deduction'], $r['net_salary'], csv_safe_text($r['status'])
    ], ',', '"', '\\');
    fclose($out);
    exit;
}

$periods = db_fetch_all("SELECT id, month, year, status, total_net FROM payroll_periods ORDER BY year DESC, month DESC");
$departments = db_fetch_all("SELECT id, name FROM departments WHERE is_active=1 ORDER BY name");
$periodOptions = array_map(fn($p) => ['value'=>$p['id'],'label'=>period_label((int)$p['month'],(int)$p['year']).' — '.humanize_enum($p['status']), 'selected'=>$periodId === (int)$p['id']], $periods);
$deptOptions = array_map(fn($d) => ['value'=>$d['id'],'label'=>$d['name'],'selected'=>$deptId === (int)$d['id']], $departments);
$statusOptions = array_map(fn($s) => ['value'=>$s,'label'=>humanize_enum($s),'selected'=>$status === $s], ['PENDING','APPROVED','PAID']);
$csvHref = $periodId ? report_export_href('csv') : '';
$printAllHref = $periodId ? report_print_href('all') : '';
$activeFilters = report_filters_active(['period_id'=>'Payroll period','department_id'=>'Department','status'=>'Entry status','search'=>'Search']);

layout_header('Payroll Reports', 'Filtered per-period payroll details');
render_report_header('Payroll Report', array_values($activeFilters));
page_header('Payroll Reports', 'View, print and export payroll details');
?>
<form method="get" class="card card-body shadow-sm mb-3 no-print">
    <div class="row g-2 align-items-end">
        <div class="col-md-3"><label class="form-label small text-muted mb-1">Payroll Period</label><?= form_select('period_id',$periodOptions,'Select payroll period…') ?></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Department</label><?= form_select('department_id',$deptOptions,'All departments') ?></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Status</label><?= form_select('status',$statusOptions,'All statuses') ?></div>
        <div class="col-md-3"><label class="form-label small text-muted mb-1">Search</label><input type="text" name="search" class="form-control" value="<?= e($search) ?>" placeholder="Employee or number"></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Rows</label><select name="per_page" class="form-select"><?php foreach ([5, 10, 25, 50, 100] as $size):?><option value="<?= $size ?>" <?= $state['per_page']===$size?'selected':'' ?>><?= $size ?></option><?php endforeach;?> <option value="all" <?= $state['per_page']===0?'selected':'' ?>>All</option></select></div>
        <div class="col-auto"><button class="btn btn-primary" type="submit">Apply Filters</button><a href="<?= e(report_clear_preferences_href()) ?>" class="btn btn-outline-secondary">Clear</a></div>
    </div>
</form>
<?php if ($periodId): ?>
<div class="d-flex justify-content-between align-items-center mb-3"><div><?= render_report_print_buttons($printAllHref,$csvHref); ?></div><?php if($activeFilters):?><div class="small text-muted no-print"><?=e(implode(' | ', $activeFilters))?></div><?php endif;?></div>
<div class="row g-3 mb-3">
    <div class="col-md-2"><div class="card shadow-sm"><div class="card-body"><div class="text-muted small">Employees</div><div class="fs-5 fw-bold"><?=num((int)($summary['employee_count']??0))?></div></div></div></div>
    <div class="col-md-2"><div class="card shadow-sm"><div class="card-body"><div class="text-muted small">Basic</div><div class="fs-6 fw-bold"><?=e(money((float)($summary['basic']??0)))?></div></div></div></div>
    <div class="col-md-2"><div class="card shadow-sm"><div class="card-body"><div class="text-muted small">Allowances</div><div class="fs-6 fw-bold"><?=e(money((float)($summary['allowances']??0)))?></div></div></div></div>
    <div class="col-md-2"><div class="card shadow-sm"><div class="card-body"><div class="text-muted small">Deductions</div><div class="fs-6 fw-bold"><?=e(money((float)(($summary['deductions']??0)+($summary['advances']??0))))?></div></div></div></div>
    <div class="col-md-2"><div class="card shadow-sm"><div class="card-body"><div class="text-muted small">Gross</div><div class="fs-6 fw-bold"><?=e(money((float)($summary['gross']??0)))?></div></div></div></div>
    <div class="col-md-2"><div class="card shadow-sm"><div class="card-body"><div class="text-muted small">Net</div><div class="fs-6 fw-bold text-success"><?=e(money((float)($summary['net']??0)))?></div></div></div></div>
</div>
<?php endif;
card_start('', '', true);
if ($periodId && !empty($rows)) {
    table_start(['Emp #','Name','Dept','Basic','Allow.','Gross','Deduct.','Advance','Net','Status']);
    foreach($rows as $r) {
        echo '<tr>';
        echo '<td><code>'.e($r['employee_number']).'</code></td>';
        echo '<td>'.e($r['employee_name']).'</td>';
        echo '<td>'.e(!empty($r['department_name']) ? $r['department_name'] : '—').'</td>';
        echo '<td>'.e(money($r['basic_salary'])).'</td>';
        echo '<td>'.e(money($r['total_allowances'])).'</td>';
        echo '<td class="fw-semibold">'.e(money($r['gross_salary'])).'</td>';
        echo '<td>'.e(money($r['total_deductions'])).'</td>';
        echo '<td>'.e(money($r['advance_deduction'])).'</td>';
        echo '<td class="fw-semibold text-success">'.e(money($r['net_salary'])).'</td>';
        echo '<td>'.badge(humanize_enum($r['status']), $r['status'] === 'PAID' ? 'success' : 'warning').'</td>';
        echo '</tr>';
    }
    table_end();
    if ($printScope !== 'all') render_report_pagination($state);
} elseif ($periodId) {
    empty_state('No payroll entries', 'No entries match the selected filters.', 'inbox');
} else {
    empty_state('Select a payroll period', 'Choose a period and apply filters to view the report.', 'calendar3');
}
card_end();
render_report_auto_print();
layout_footer();
