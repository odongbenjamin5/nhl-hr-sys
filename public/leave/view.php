<?php
require_once __DIR__.'/../../config/config.php';
require_once __DIR__.'/../../config/database.php';
require_once __DIR__.'/../../includes/auth.php';
require_once __DIR__.'/../../includes/functions.php';
require_once __DIR__.'/../../includes/components.php';
require_once __DIR__.'/../../includes/layout.php';
require_once __DIR__.'/../../includes/hr_modules.php';
start_session(); require_login();
$id=(int)query('id',0);
$r=db_fetch_one("SELECT lr.*,e.employee_number,e.first_name,e.last_name,lt.name AS leave_type FROM leave_records lr JOIN employees e ON e.id=lr.employee_id JOIN leave_types lt ON lt.id=lr.leave_type_id WHERE lr.id=?",[$id]);
if(!$r) redirect_with_error('/leave/index.php','Leave application not found.');
$types=db_fetch_all("SELECT id,name FROM leave_types WHERE is_active=1 OR id=? ORDER BY name",[(int)$r['leave_type_id']]);
$employees=db_fetch_all("SELECT id,employee_number,first_name,last_name FROM employees WHERE employment_status IN ('ACTIVE','PROBATION','ON_LEAVE') ORDER BY first_name,last_name");
$history=db_fetch_all("SELECT h.*,u.name AS changed_by FROM leave_status_history h LEFT JOIN users u ON u.id=h.changed_by_user_id WHERE h.leave_record_id=? ORDER BY h.created_at",[$id]);
layout_header('Leave Application',$r['employee_number']); breadcrumb([['label'=>'Leave','href'=>'/leave/index.php'],['label'=>'Application']]); page_header('Leave Application','',btn('Back','/leave/index.php','outline-secondary','sm','arrow-left'));
card_start('Application Details');
detail_list([['label'=>'Employee','value'=>$r['first_name'].' '.$r['last_name']],['label'=>'Leave Type','value'=>$r['leave_type']],['label'=>'Dates','value'=>fmt_date($r['start_date']).' – '.fmt_date($r['end_date'])],['label'=>'Days','value'=>$r['days_requested']],['label'=>'Reason','value'=>$r['reason']],['label'=>'Status','value'=>humanize_enum($r['status'])],['label'=>'Comments','value'=>$r['comments'] ?: '—']]);
if($r['supporting_document_path']) echo '<a class="btn btn-outline-primary" href="'.e(app_url('/files.php?path='.urlencode($r['supporting_document_path']))).'">View Supporting Document</a>';
card_end(); ?>
<?php if($r['status']==='PENDING'): ?>
<?php card_start('Edit Pending Application'); ?>
<form method="post" action="<?= e(app_url('/leave/index.php')) ?>" enctype="multipart/form-data">
<?= csrf_field() ?><input type="hidden" name="action" value="update_application"><input type="hidden" name="id" value="<?= $r['id'] ?>">
<div class="row g-3">
<div class="col-md-4"><label class="form-label">Employee</label><select name="employee_id" class="form-select" required><?php foreach($employees as$e):?><option value="<?= $e['id'] ?>" <?= $e['id']===$r['employee_id']?'selected':'' ?>><?= e($e['employee_number'].' '.$e['first_name'].' '.$e['last_name']) ?></option><?php endforeach;?></select></div>
<div class="col-md-4"><label class="form-label">Leave Type</label><select name="leave_type_id" class="form-select" required><?php foreach($types as$t):?><option value="<?= $t['id'] ?>" <?= $t['id']===$r['leave_type_id']?'selected':'' ?>><?= e($t['name']) ?></option><?php endforeach;?></select></div>
<div class="col-md-2"><label class="form-label">Start</label><input type="date" name="start_date" value="<?= e($r['start_date']) ?>" class="form-control" required></div>
<div class="col-md-2"><label class="form-label">End</label><input type="date" name="end_date" value="<?= e($r['end_date']) ?>" class="form-control" required></div>
<div class="col-12"><label class="form-label">Reason</label><textarea name="reason" class="form-control" required><?= e($r['reason']) ?></textarea></div>
<div class="col-md-6"><label class="form-label">Replace Supporting Document</label><input type="file" name="supporting_document" class="form-control"></div>
<div class="col-12"><?= btn_submit('Save Changes','primary','','save') ?></div>
</div></form><?php card_end(); ?>
<?php endif; ?>
<?php card_start('Status History','',true); table_start(['Date','Previous','New','Changed By','Comments']); foreach($history as $h): ?><tr><td><?= fmt_date($h['created_at'],true) ?></td><td><?= e(humanize_enum($h['previous_status'] ?: '—')) ?></td><td><?= e(humanize_enum($h['new_status'])) ?></td><td><?= e($h['changed_by'] ?: '—') ?></td><td><?= e($h['comments'] ?: '—') ?></td></tr><?php endforeach; table_end(); card_end();
layout_footer();
