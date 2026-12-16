<?php
/**
 * Advance History - list all advances with outstanding balances.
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
$search = trim(query('search', ''));
$deptId=(int)query('department_id',0);
$startDate=trim(query('start_date',''));
$endDate=trim(query('end_date',''));
$format=query('format','');
$printScope=query('print','');
if (!in_array($status, ['', 'ACTIVE', 'PARTIALLY_PAID', 'CLEARED', 'CANCELLED', 'WRITTEN_OFF'], true)) $status = '';
if (($startDate&&!is_valid_date($startDate))||($endDate&&!is_valid_date($endDate))||($startDate&&$endDate&&$endDate<$startDate))redirect_with_error('/advances/history.php','Enter a valid inclusive date range.');

$where = [];
$params = [];
if ($status !== '') { $where[] = "sa.status = ?"; $params[] = $status; }
if ($search !== '') {
    $where[] = "(e.employee_number LIKE ? OR e.first_name LIKE ? OR e.last_name LIKE ?)";
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like);
}
if($deptId>0){$where[]="e.department_id=?";$params[]=$deptId;}
if($startDate!==''){ $where[]="sa.date_issued>=?";$params[]=$startDate;}
if($endDate!==''){ $where[]="sa.date_issued<=?";$params[]=$endDate;}
$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

$repaymentJoin = " LEFT JOIN (
    SELECT salary_advance_id,
           SUM(CASE WHEN status = 'POSTED' THEN amount ELSE 0 END) AS total_repaid,
           SUM(CASE WHEN status = 'POSTED' AND payroll_entry_id IS NULL THEN amount ELSE 0 END) AS direct_repaid,
           SUM(CASE WHEN status = 'POSTED' AND payroll_entry_id IS NOT NULL THEN amount ELSE 0 END) AS payroll_repaid
    FROM advance_repayments GROUP BY salary_advance_id
) repayments ON repayments.salary_advance_id = sa.id";
$total=(int)db_fetch_scalar(
    "SELECT COUNT(*) FROM salary_advances sa JOIN employees e ON e.id=sa.employee_id $repaymentJoin $whereSql",
    $params
);
$summary=db_fetch_one(
    "SELECT COALESCE(SUM(sa.amount),0) AS total_issued,
            COALESCE(SUM(COALESCE(repayments.total_repaid,0)),0) AS total_repaid,
            COALESCE(SUM(GREATEST(sa.amount - COALESCE(repayments.total_repaid,0),0)),0) AS outstanding
     FROM salary_advances sa JOIN employees e ON e.id=sa.employee_id $repaymentJoin $whereSql",
    $params
);
$state=report_page_state($total);
$limit=report_limit_sql($state,$format,$printScope);
$rows = db_fetch_all(
    "SELECT sa.*, e.employee_number, e.first_name, e.last_name,
            COALESCE(repayments.total_repaid, 0) AS confirmed_repaid,
            COALESCE(repayments.direct_repaid, 0) AS direct_repaid,
            COALESCE(repayments.payroll_repaid, 0) AS payroll_repaid,
            GREATEST(sa.amount - COALESCE(repayments.total_repaid, 0), 0) AS confirmed_outstanding
     FROM salary_advances sa
     JOIN employees e ON e.id = sa.employee_id
     $repaymentJoin
     $whereSql
     ORDER BY sa.date_issued DESC, sa.id DESC$limit",
    $params
);
if($format==='csv'){
 header('Content-Type:text/csv;charset=utf-8');header('Content-Disposition:attachment;filename="nhl_advance_report_'.date('Ymd').'.csv"');
 $out=fopen('php://output','w');fprintf($out,chr(0xEF).chr(0xBB).chr(0xBF));
 fputcsv($out,['Employee #','Name','Issued','Amount','Repaid','Direct Repayments','Payroll Repayments','Outstanding','Monthly Repayment','Periods','Status'],',','"','\\');
 foreach($rows as$a)fputcsv($out,[csv_safe_text($a['employee_number']),csv_safe_text($a['first_name'].' '.$a['last_name']),$a['date_issued'],$a['amount'],$a['confirmed_repaid'],$a['direct_repaid'],$a['payroll_repaid'],$a['confirmed_outstanding'],$a['repayment_amount'],$a['repayment_periods'],csv_safe_text($a['status'])],',','"','\\');
 fclose($out);exit;
}
$totalOutstanding=(float)($summary['outstanding']??0);
$departments=db_fetch_all("SELECT id,name FROM departments WHERE is_active=1 ORDER BY name");

$statusOptions = array_map(fn($s) => [
    'value' => $s, 'label' => humanize_enum($s), 'selected' => $status === $s,
], ['ACTIVE', 'PARTIALLY_PAID', 'CLEARED', 'CANCELLED', 'WRITTEN_OFF']);
$deptOptions=array_map(fn($d)=>['value'=>$d['id'],'label'=>$d['name'],'selected'=>$deptId==(int)$d['id']],$departments);
$active=report_filters_active(['search'=>'Search','status'=>'Status','department_id'=>'Department','start_date'=>'Issued from','end_date'=>'Issued through']);

layout_header('Advance History', count($rows) . ' advances · outstanding ' . money($totalOutstanding));
render_report_header('Salary Advance Report',array_values($active));
page_header('Salary Advances & Loans', 'All advances with outstanding balances',
    btn('New Advance', '/advances/new.php', 'primary', 'sm', 'plus-circle'));
?>
<div class="d-flex gap-2 mb-3 no-print"><?=render_report_print_buttons(report_print_href('all'),report_export_href('csv'))?></div>

<form method="get" class="card card-body shadow-sm mb-3">
    <div class="row g-2 align-items-end">
        <div class="col-md-6">
            <label class="form-label small text-muted mb-1">Search</label>
            <input type="text" name="search" class="form-control" placeholder="Search by name or employee number..." value="<?= e($search) ?>">
        </div>
        <div class="col-md-3">
            <label class="form-label small text-muted mb-1">Status</label>
            <?= form_select('status', $statusOptions, 'All statuses') ?>
        </div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Department</label><?=form_select('department_id',$deptOptions,'All departments')?></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Issued From</label><input type="date" name="start_date" class="form-control" value="<?=e($startDate)?>"></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Issued Through</label><input type="date" name="end_date" class="form-control" value="<?=e($endDate)?>"></div>
        <div class="col-md-1"><label class="form-label small text-muted mb-1">Rows</label><select name="per_page" class="form-select"><?php foreach ([5, 10, 25, 50, 100]as$s):?><option value="<?=$s?>"<?=$state['per_page']===$s?' selected':''?>><?=$s?></option><?php endforeach;?> <option value="all"<?=$state['per_page']==0?' selected':''?>>All</option></select></div>
        <div class="col-auto">
            <button type="submit" class="btn btn-primary"><i class="bi bi-funnel-fill"></i> Filter</button>
            <a href="<?= e(app_url('/advances/history.php')) ?>" class="btn btn-outline-secondary"><i class="bi bi-arrow-counterclockwise"></i></a>
        </div>
    </div>
</form>

<?php
card_start('', '', true);
if (empty($rows)):
    empty_state('No advances found', 'Issue a salary advance to get started.', 'arrow-left-right');
else:
    table_start(['Employee', 'Issued', 'Amount', 'Repaid', 'Outstanding', 'Monthly', 'Periods', 'Status', ['label' => 'Actions', 'class' => 'text-end']]);
    foreach ($rows as $a):
        $stColor = in_array($a['status'], ['ACTIVE', 'PARTIALLY_PAID'], true)
            ? 'warning'
            : ($a['status'] === 'CLEARED' ? 'success' : 'secondary');
        ?>
        <tr>
            <td>
                <a href="<?= e(app_url('/employees/profile.php?id=' . (int) $a['employee_id'])) ?>" class="text-decoration-none">
                    <div class="fw-semibold"><?= e($a['first_name'] . ' ' . $a['last_name']) ?></div>
                    <div class="text-muted small"><code><?= e($a['employee_number']) ?></code></div>
                </a>
            </td>
            <td class="text-muted small"><?= e(fmt_date($a['date_issued'])) ?></td>
            <td class="fw-semibold"><?= e(money($a['amount'])) ?></td>
            <td class="text-success"><?= e(money($a['confirmed_repaid'])) ?></td>
            <td class="text-danger fw-semibold"><?= e(money($a['confirmed_outstanding'])) ?></td>
            <td><?= e(money($a['repayment_amount'])) ?></td>
            <td><?= (int)$a['repayment_periods'] ?> mo</td>
            <td><?= badge(humanize_enum($a['status']), $stColor) ?></td>
            <td class="text-end">
                <a href="<?= e(app_url('/advances/repayments.php?advance_id=' . (int) $a['id'])) ?>" class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-repeat"></i> Repayments</a>
            </td>
        </tr>
        <?php
    endforeach;
    table_end();
endif;
if ($printScope !== 'all' && !empty($rows)) render_report_pagination($state);
card_end();
layout_footer();
