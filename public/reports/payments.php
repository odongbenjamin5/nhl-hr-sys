<?php
/**
 * Payment Reports - filtered, paginated, printable and exportable.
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

$search = trim(query('search',''));
$method = query('method','');
$status = query('status','POSTED');
$periodId = (int) query('period_id',0);
$startDate = trim(query('start_date',''));
$endDate = trim(query('end_date',''));
$format = query('format','');
$printScope = query('print','');
if (($startDate && !is_valid_date($startDate)) || ($endDate && !is_valid_date($endDate)) ||
    ($startDate && $endDate && $endDate < $startDate)) redirect_with_error('/reports/payments.php','Enter a valid inclusive date range.');
if (!in_array($status, ['', 'POSTED', 'VOIDED'], true)) $status = 'POSTED';

$where=[];$params=[];
if($search!==''){ $where[]="(e.employee_number LIKE ? OR e.first_name LIKE ? OR e.last_name LIKE ? OR sp.reference LIKE ?)"; $like='%'.$search.'%'; array_push($params,$like,$like,$like,$like); }
if($method!==''){ $where[]="sp.payment_method=?";$params[]=$method; }
if($status!==''){ $where[]="sp.status=?";$params[]=$status; }
if($periodId>0){ $where[]="sp.payroll_period_id=?";$params[]=$periodId; }
if($startDate!==''){ $where[]="sp.payment_date>=?";$params[]=$startDate; }
if($endDate!==''){ $where[]="sp.payment_date<=?";$params[]=$endDate; }
$whereSql=$where?'WHERE '.implode(' AND ',$where):'';
$base="FROM salary_payments sp
 JOIN employees e ON e.id=sp.employee_id
 LEFT JOIN payroll_periods pp ON pp.id=sp.payroll_period_id
 LEFT JOIN users u ON u.id=sp.recorded_by_user_id
 $whereSql";
$total=(int)db_fetch_scalar("SELECT COUNT(*) $base",$params);
$summary=db_fetch_one("SELECT COALESCE(SUM(CASE WHEN sp.status='POSTED' THEN sp.amount ELSE 0 END),0) AS total_amount, COUNT(*) AS payment_count $base",$params);
$state=report_page_state($total);
$limit=report_limit_sql($state,$format,$printScope);
$rows=db_fetch_all("SELECT sp.*,e.employee_number,e.first_name,e.last_name,pp.month,pp.year,u.name AS recorded_by_name
 $base ORDER BY sp.payment_date DESC,sp.id DESC$limit",$params);

if($format==='csv'){
 header('Content-Type:text/csv;charset=utf-8');
 header('Content-Disposition:attachment;filename="nhl_payment_report_'.date('Ymd').'.csv"');
 $out=fopen('php://output','w');fprintf($out,chr(0xEF).chr(0xBB).chr(0xBF));
 fputcsv($out,['Date','Employee #','Name','Period','Amount','Method','Reference','Status','Recorded By'],',','"','\\');
 foreach($rows as$r) fputcsv($out,[ $r['payment_date'],csv_safe_text($r['employee_number']),csv_safe_text($r['first_name'].' '.$r['last_name']),csv_safe_text($r['month']?period_label((int)$r['month'],(int)$r['year']):''),$r['amount'],csv_safe_text($r['payment_method']),csv_safe_text($r['reference']),csv_safe_text($r['status']),csv_safe_text($r['recorded_by_name'])],',','"','\\');
 fclose($out);exit;
}

$periods=db_fetch_all("SELECT id,month,year,status FROM payroll_periods ORDER BY year DESC,month DESC");
$periodOptions=array_map(fn($p)=>['value'=>$p['id'],'label'=>period_label((int)$p['month'],(int)$p['year']).' — '.humanize_enum($p['status']), 'selected'=>$periodId==(int)$p['id']],$periods);
$methodOptions=array_map(fn($m)=>['value'=>$m,'label'=>humanize_enum($m),'selected'=>$method==$m],['BANK_TRANSFER','CASH','CHEQUE','MOBILE_MONEY']);
$active=report_filters_active(['search'=>'Search','method'=>'Payment method','status'=>'Status','period_id'=>'Payroll period','start_date'=>'Paid from','end_date'=>'Paid through']);
$csv=report_export_href('csv');$printAll=report_print_href('all');
layout_header('Payment Reports',$total.' payments');
render_report_header('Payment Report',array_values($active));
page_header('Payment Reports','Filtered salary payment records');
?>
<form method="get" class="card card-body shadow-sm mb-3 no-print">
<div class="row g-2 align-items-end">
<div class="col-md-3"><label class="form-label small text-muted mb-1">Search</label><input type="text" name="search" class="form-control" value="<?=e($search)?>" placeholder="Employee or reference"></div>
<div class="col-md-2"><label class="form-label small text-muted mb-1">Method</label><?=form_select('method',$methodOptions,'All methods')?></div>
<div class="col-md-2"><label class="form-label small text-muted mb-1">Status</label><select name="status" class="form-select"><option value="POSTED" <?= $status === 'POSTED' ? 'selected' : '' ?>>Posted</option><option value="VOIDED" <?= $status === 'VOIDED' ? 'selected' : '' ?>>Voided</option><option value="" <?= $status === '' ? 'selected' : '' ?>>All</option></select></div>
<div class="col-md-2"><label class="form-label small text-muted mb-1">Payroll Period</label><?=form_select('period_id',$periodOptions,'All periods')?></div>
<div class="col-md-2"><label class="form-label small text-muted mb-1">Paid From</label><input type="date" name="start_date" class="form-control" value="<?=e($startDate)?>"></div>
<div class="col-md-2"><label class="form-label small text-muted mb-1">Paid Through</label><input type="date" name="end_date" class="form-control" value="<?=e($endDate)?>"></div>
<div class="col-md-1"><label class="form-label small text-muted mb-1">Rows</label><select name="per_page" class="form-select"><?php foreach ([5, 10, 25, 50, 100]as$s):?><option value="<?=$s?>"<?=$state['per_page']===$s?' selected':''?>><?=$s?></option><?php endforeach;?> <option value="all"<?=$state['per_page']===0?' selected':''?>>All</option></select></div>
<div class="col-auto"><button class="btn btn-primary">Apply Filters</button><a href="<?= e(report_clear_preferences_href()) ?>" class="btn btn-outline-secondary">Clear</a></div>
</div></form>
<div class="d-flex justify-content-between align-items-center mb-3"><div><?=render_report_print_buttons($printAll,$csv);?></div><?php if($active):?><div class="small text-muted no-print"><?=e(implode(' | ',$active))?></div><?php endif;?></div>
<div class="row g-3 mb-3">
<div class="col-md-6"><div class="card shadow-sm"><div class="card-body"><div class="text-muted small">Filtered Payment Count</div><div class="fs-4 fw-bold"><?=num((int)($summary['payment_count']??0))?></div></div></div></div>
<div class="col-md-6"><div class="card shadow-sm"><div class="card-body"><div class="text-muted small">Filtered Payment Total</div><div class="fs-4 fw-bold"><?=e(money((float)($summary['total_amount']??0)))?></div></div></div></div>
</div>
<?php card_start('', '', true);
if(empty($rows)) empty_state('No payments match','Change or clear the selected filters.','bank2');
else{table_start(['Date','Employee','Period','Amount','Method','Reference','Status','Recorded By']);foreach($rows as$r):?>
<tr><td><?=e(fmt_date($r['payment_date']))?></td><td><div class="fw-semibold"><?=e($r['first_name'].' '.$r['last_name'])?></div><div class="text-muted small"><code><?=e($r['employee_number'])?></code></div></td><td><?=$r['month']?e(period_label((int)$r['month'],(int)$r['year'])):'—'?></td><td class="fw-semibold"><?=e(money($r['amount']))?></td><td><?=badge(humanize_enum($r['payment_method']),'primary')?></td><td><code><?=e($r['reference']?:'—')?></code></td><td><?=badge(humanize_enum($r['status']),$r['status']==='POSTED'?'success':'secondary')?></td><td><?=e($r['recorded_by_name']?:'—')?></td></tr>
<?php endforeach;table_end();if($printScope!=='all')render_report_pagination($state);}card_end();render_report_auto_print();layout_footer();
