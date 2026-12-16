<?php
/**
 * Allowance and deduction assignment reports.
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

$kind = query('kind','deduction');
if(!in_array($kind,['allowance','deduction'],true))$kind='deduction';
$search=trim(query('search',''));
$deptId=(int)query('department_id',0);
$typeId=(int)query('type_id',0);
$status=query('status','');
$startDate=trim(query('start_date',''));
$endDate=trim(query('end_date',''));
$format=query('format','');
$printScope=query('print','');
if (($startDate&& !is_valid_date($startDate))||($endDate&&!is_valid_date($endDate))||($startDate&&$endDate&&$endDate<$startDate))redirect_with_error('/reports/deductions.php','Enter a valid inclusive date range.');

$employeeAlias=$kind==='allowance'? 'ea':'ed';
$typeAlias=$kind==='allowance'? 'at':'dt';
$baseTypeTable=$kind==='allowance'? 'allowance_types':'deduction_types';
$baseAssignmentTable=$kind==='allowance'? 'employee_allowances':'employee_deductions';
$where=[];$params=[];
if($search!==''){ $where[]="(e.employee_number LIKE ? OR e.first_name LIKE ? OR e.last_name LIKE ?)";$like='%'.$search.'%';array_push($params,$like,$like,$like);}
if($deptId>0){$where[]='e.department_id=?';$params[]=$deptId;}
if($typeId>0){$where[]=$employeeAlias.'.'.$kind.'_type_id=?';$params[]=$typeId;}
if($status==='active'){$where[]=$employeeAlias.'.is_active=1';}
if($status==='ended'){$where[]=$employeeAlias.'.is_active=0';}
if($startDate!==''){$where[]=$employeeAlias.'.effective_date>=?';$params[]=$startDate;}
if($endDate!==''){$where[]=$employeeAlias.'.effective_date<=?';$params[]=$endDate;}
$whereSql=$where?'WHERE '.implode(' AND ',$where):'';
$base="FROM $baseAssignmentTable $employeeAlias
 JOIN employees e ON e.id={$employeeAlias}.employee_id
 JOIN $baseTypeTable $typeAlias ON {$typeAlias}.id={$employeeAlias}.{$kind}_type_id
 LEFT JOIN departments d ON d.id=e.department_id
 $whereSql";
$total=(int)db_fetch_scalar("SELECT COUNT(*) $base",$params);
$summary=$kind==='allowance'
 ? db_fetch_one("SELECT COUNT(*) AS assignment_count,COALESCE(SUM(CASE WHEN {$employeeAlias}.is_active=1 THEN {$employeeAlias}.amount ELSE 0 END),0) AS active_amount $base",$params)
 : db_fetch_one("SELECT COUNT(*) AS assignment_count,COALESCE(SUM(CASE WHEN {$employeeAlias}.is_active=1 AND {$typeAlias}.calculation_method='FIXED' THEN {$employeeAlias}.amount ELSE 0 END),0) AS active_amount $base",$params);
$state=report_page_state($total);
$limit=report_limit_sql($state,$format,$printScope);
$select=$kind==='allowance'
 ? "SELECT {$employeeAlias}.*,e.employee_number,e.first_name,e.last_name,d.name AS department_name,{$typeAlias}.name AS type_name,{$typeAlias}.code AS type_code,{$typeAlias}.is_taxable AS is_special"
 : "SELECT {$employeeAlias}.*,e.employee_number,e.first_name,e.last_name,d.name AS department_name,{$typeAlias}.name AS type_name,{$typeAlias}.code AS type_code,{$typeAlias}.calculation_method,{$typeAlias}.is_statutory AS is_special,{$typeAlias}.category AS deduction_category";
$rows=db_fetch_all("$select $base ORDER BY {$typeAlias}.name, e.employee_number ASC$limit",$params);

if($format==='csv'){
 header('Content-Type:text/csv;charset=utf-8');
 header('Content-Disposition:attachment;filename="nhl_'.$kind.'_report_'.date('Ymd').'.csv"');
 $out=fopen('php://output','w');fprintf($out,chr(0xEF).chr(0xBB).chr(0xBF));
 fputcsv($out,['Employee #','Name','Department','Type','Code','Effective','Status','Amount / Rate'],',','"','\\');
 foreach($rows as$r){
  $isWholeRate=$kind==='deduction'&&($r['is_special']||$r['deduction_category']==='STATUTORY');
  $value=$kind==='allowance'? $r['amount']:(($r['calculation_method']==='PERCENTAGE'
   ? ($isWholeRate?(parse_whole_percentage_rate((string)$r['percentage'])===null?'Invalid rate':(string)(int)$r['percentage']):number_format((float)$r['percentage'],2)).'%'
   :$r['amount']));
  fputcsv($out,[csv_safe_text($r['employee_number']),csv_safe_text($r['first_name'].' '.$r['last_name']),csv_safe_text($r['department_name']),csv_safe_text($r['type_name']),csv_safe_text($r['type_code']),$r['effective_date'],$r['is_active']?'Active':'Ended',$value],',','"','\\');
 }
 fclose($out);exit;
}
$departments=db_fetch_all("SELECT id,name FROM departments WHERE is_active=1 ORDER BY name");
$types=db_fetch_all("SELECT id,name FROM $baseTypeTable WHERE is_active=1 ORDER BY name");
$deptOptions=array_map(fn($d)=>['value'=>$d['id'],'label'=>$d['name'],'selected'=>$deptId==(int)$d['id']],$departments);
$typeOptions=array_map(fn($t)=>['value'=>$t['id'],'label'=>$t['name'],'selected'=>$typeId==(int)$t['id']],$types);
$statusOptions=[['value'=>'active','label'=>'Active','selected'=>$status==='active'],['value'=>'ended','label'=>'Ended','selected'=>$status==='ended']];
$active=report_filters_active(['search'=>'Search','department_id'=>'Department','type_id'=>($kind==='allowance'?'Allowance':'Deduction').' type','status'=>'Status','start_date'=>'Effective from','end_date'=>'Effective through']);
$csv=report_export_href('csv',['kind'=>$kind]);$printAll=report_print_href('all',['kind'=>$kind]);
$title=($kind==='allowance'?'Allowance':'Deduction').' Report';
layout_header($title,$total.' assignments');
render_report_header($title,array_values($active));
page_header($title,'Filtered '.$kind.' assignments');
?>
<div class="btn-group no-print mb-3"><a class="btn btn-<?=$kind==='allowance'?'primary':'outline-primary'?> btn-sm" href="?kind=allowance">Allowances</a><a class="btn btn-<?=$kind==='deduction'?'primary':'outline-primary'?> btn-sm" href="?kind=deduction">Deductions</a></div>
<form method="get" class="card card-body shadow-sm mb-3 no-print">
<input type="hidden" name="kind" value="<?=e($kind)?>">
<div class="row g-2 align-items-end">
<div class="col-md-2"><label class="form-label small text-muted mb-1">Search</label><input type="text" name="search" class="form-control" value="<?=e($search)?>" placeholder="Employee or number"></div>
<div class="col-md-2"><label class="form-label small text-muted mb-1">Department</label><?=form_select('department_id',$deptOptions,'All departments')?></div>
<div class="col-md-2"><label class="form-label small text-muted mb-1">Type</label><?=form_select('type_id',$typeOptions,'All types')?></div>
<div class="col-md-2"><label class="form-label small text-muted mb-1">Status</label><?=form_select('status',$statusOptions,'All statuses')?></div>
<div class="col-md-2"><label class="form-label small text-muted mb-1">Effective From</label><input type="date" name="start_date" class="form-control" value="<?=e($startDate)?>"></div>
<div class="col-md-2"><label class="form-label small text-muted mb-1">Effective Through</label><input type="date" name="end_date" class="form-control" value="<?=e($endDate)?>"></div>
<div class="col-md-2"><label class="form-label small text-muted mb-1">Rows</label><select name="per_page" class="form-select"><?php foreach ([5, 10, 25, 50, 100]as$s):?><option value="<?=$s?>"<?=$state['per_page']===$s?' selected':''?>><?=$s?></option><?php endforeach;?> <option value="all"<?=$state['per_page']===0?' selected':''?>>All</option></select></div>
<div class="col-auto"><button class="btn btn-primary">Apply Filters</button><a href="<?= e(report_clear_preferences_href(['kind' => $kind])) ?>" class="btn btn-outline-secondary">Clear</a></div>
</div></form>
<div class="d-flex justify-content-between align-items-center mb-3"><div><?=render_report_print_buttons($printAll,$csv)?></div><?php if($active):?><div class="small text-muted no-print"><?=e(implode(' | ',$active))?></div><?php endif;?></div>
<div class="row g-3 mb-3"><div class="col-md-6"><div class="card shadow-sm"><div class="card-body"><div class="text-muted small">Assignments</div><div class="fs-4 fw-bold"><?=num((int)($summary['assignment_count']??0))?></div></div></div></div><div class="col-md-6"><div class="card shadow-sm"><div class="card-body"><div class="text-muted small"><?=$kind==='allowance'?'Active Allowances':'Active Fixed Deductions'?></div><div class="fs-4 fw-bold"><?=e(money((float)($summary['active_amount']??0)))?></div></div></div></div></div>
<?php card_start('', '', true);
if(empty($rows))empty_state('No assignments match','Change or clear the selected filters.','inbox');
else{table_start(['Emp #','Name','Department','Type','Method / Type','Amount / Rate','Effective','Status']);foreach($rows as$r){$isWholeRate=$kind==='deduction'&&($r['is_special']||$r['deduction_category']==='STATUTORY');$value=$kind==='allowance'?money($r['amount']):($r['calculation_method']==='PERCENTAGE'?($isWholeRate?(parse_whole_percentage_rate((string)$r['percentage'])===null?'Invalid rate':(string)(int)$r['percentage']):number_format((float)$r['percentage'],2)).'%':money($r['amount']));echo '<tr><td><code>'.e($r['employee_number']).'</code></td><td>'.e($r['first_name'].' '.$r['last_name']).'</td><td>'.e($r['department_name']?:'—').'</td><td>'.e($r['type_name']).'</td><td>'.e($kind==='allowance'?($r['is_special']?'Taxable':'Non-taxable'):humanize_enum($r['calculation_method'])).'</td><td class="fw-semibold">'.e($value).'</td><td>'.e(fmt_date($r['effective_date'])).'</td><td>'.badge($r['is_active']?'Active':'Ended',$r['is_active']?'success':'secondary').'</td></tr>';}table_end();if($printScope!=='all')render_report_pagination($state);}card_end();render_report_auto_print();layout_footer();
