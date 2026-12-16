<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/components.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/../../includes/reporting.php';
require_once __DIR__ . '/../../includes/hr_modules.php';

start_session();
require_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verify_csrf()) {
    $action = post('action', '');
    try {
        db_transaction(function () use ($action): void {
            $uid = current_user_id();
            if ($action === 'create_type' || $action === 'update_type') {
                $name = trim((string) post('name'));
                $description = trim((string) post('description', ''));
                $entitlement = (float) post('annual_entitlement', 0);
                $carry = (float) post('carry_forward_days', 0);
                $max = post('max_consecutive_days', '');
                $max = $max === '' ? null : (int) $max;
                $accrual = (string) post('accrual_method', 'ANNUAL');
                if ($name === '' || !is_finite($entitlement) || $entitlement < 0
                    || !is_finite($carry) || $carry < 0 || $max !== null && $max < 1
                    || !in_array($accrual, ['ANNUAL','MONTHLY','NONE'], true)) {
                    throw new DomainException('Enter valid leave type details.');
                }
                $params = [$name, $description ?: null, $entitlement, post('is_paid', '0') === '1' ? 1 : 0,
                    post('requires_document', '0') === '1' ? 1 : 0, $accrual, $max, $carry];
                if ($action === 'create_type') {
                    db_insert("INSERT INTO leave_types (name,description,annual_entitlement,is_paid,requires_document,accrual_method,max_consecutive_days,carry_forward_days) VALUES (?,?,?,?,?,?,?,?)", $params);
                    log_audit('CREATE', 'leave_type', (string) db()->lastInsertId(), "Created leave type $name");
                } else {
                    $id = (int) post('id', 0);
                    if ($id <= 0 || !db_fetch_one("SELECT id FROM leave_types WHERE id=?", [$id])) throw new DomainException('Leave type not found.');
                    db_execute("UPDATE leave_types SET name=?,description=?,annual_entitlement=?,is_paid=?,requires_document=?,accrual_method=?,max_consecutive_days=?,carry_forward_days=? WHERE id=?", [...$params, $id]);
                    log_audit('UPDATE', 'leave_type', (string) $id, "Updated leave type $name");
                }
            } elseif ($action === 'toggle_type' || $action === 'delete_type') {
                $id = (int) post('id', 0);
                $type = db_fetch_one("SELECT id,name,is_active FROM leave_types WHERE id=? FOR UPDATE", [$id]);
                if (!$type) throw new DomainException('Leave type not found.');
                if ($action === 'toggle_type') {
                    db_execute("UPDATE leave_types SET is_active=1-is_active WHERE id=?", [$id]);
                    log_audit('UPDATE', 'leave_type', (string) $id, 'Changed leave type active status');
                } else {
                    if (db_fetch_scalar("SELECT COUNT(*) FROM leave_records WHERE leave_type_id=?", [$id])
                        || db_fetch_scalar("SELECT COUNT(*) FROM leave_balances WHERE leave_type_id=?", [$id])) {
                        throw new DomainException('This leave type is in use and cannot be deleted.');
                    }
                    db_execute("DELETE FROM leave_types WHERE id=?", [$id]);
                    log_audit('DELETE', 'leave_type', (string) $id, "Deleted leave type {$type['name']}");
                }
            } elseif ($action === 'create_application' || $action === 'update_application') {
                $typeId = (int) post('leave_type_id', 0);
                $start = (string) post('start_date', '');
                $end = (string) post('end_date', '');
                $reason = trim((string) post('reason', ''));
                $employeeIds = $action === 'create_application' ? post('employee_ids', []) : [(int) post('employee_id', 0)];
                if (!is_array($employeeIds)) $employeeIds = [];
                $employeeIds = array_values(array_unique(array_filter(array_map('intval', $employeeIds), static fn (int $id): bool => $id > 0)));
                if (!$employeeIds || $typeId <= 0 || !hr_valid_date_range($start, $end) || $reason === '') throw new DomainException('Select one or more employees and enter valid application details.');
                $type = db_fetch_one("SELECT * FROM leave_types WHERE id=? AND is_active=1", [$typeId]);
                if (!$type) throw new DomainException('The selected leave type is unavailable.');
                $days = hr_leave_days($start, $end);
                if ($days <= 0) throw new DomainException('The selected date range contains no working days.');
                if ($type['max_consecutive_days'] && $days > (float) $type['max_consecutive_days']) throw new DomainException('The requested leave exceeds the maximum consecutive days.');
                $document = hr_upload_file('supporting_document', 'leave', ['pdf','jpg','jpeg','png','doc','docx']);
                if ($type['requires_document'] && !$document) throw new DomainException('Supporting document is required for this leave type.');
                foreach ($employeeIds as $employeeId) {
                    $employee = db_fetch_one("SELECT id FROM employees WHERE id=? AND employment_status IN ('ACTIVE','PROBATION','ON_LEAVE')", [$employeeId]);
                    if (!$employee) throw new DomainException('One or more selected employees are not eligible for leave.');
                    $overlap = db_fetch_scalar("SELECT COUNT(*) FROM leave_records WHERE employee_id=? AND status IN ('PENDING','APPROVED') AND start_date<=? AND end_date>=?", [$employeeId, $end, $start]);
                    if ($overlap) throw new DomainException("An existing pending or approved leave overlaps the selected dates for employee ID $employeeId.");
                    $newId = db_insert("INSERT INTO leave_records (employee_id,leave_type_id,start_date,end_date,days_requested,reason,supporting_document_path,application_date,status,created_by_user_id) VALUES (?,?,?,?,?,?,?,?, 'PENDING',?)", [$employeeId,$typeId,$start,$end,$days,$reason,$document,today_date(),$uid]);
                    db_insert("INSERT INTO leave_status_history (leave_record_id,previous_status,new_status,changed_by_user_id,comments) VALUES (?,NULL,'PENDING',?,?)", [$newId,$uid,'Application submitted']);
                    log_audit('CREATE', 'leave_record', (string) $newId, 'Created leave application');
                }} elseif (in_array($action, ['approve','reject','cancel','archive'], true)) {
                $id = (int) post('id', 0);
                $record = db_fetch_one("SELECT * FROM leave_records WHERE id=?", [$id]);
                if (!$record) throw new DomainException('Leave application not found.');
                $new = $action === 'approve' ? 'APPROVED' : ($action === 'reject' ? 'REJECTED' : ($action === 'cancel' ? 'CANCELLED' : 'ARCHIVED'));
                if ($action === 'approve') {
                    if ($record['status'] !== 'PENDING') throw new DomainException('Only pending applications can be approved.');
                    $overlap = db_fetch_scalar("SELECT COUNT(*) FROM leave_records WHERE employee_id=? AND status='APPROVED' AND id<>? AND start_date<=? AND end_date>=?", [(int)$record['employee_id'],$id,$record['end_date'],$record['start_date']]);
                    if ($overlap) throw new DomainException('Approved leave already overlaps these dates.');
                    foreach (hr_leave_days_by_year($record['start_date'], $record['end_date']) as $year => $daysInYear) {
                        $balance = hr_leave_balance((int) $record['employee_id'], (int) $record['leave_type_id'], $year);
                        if (!$balance || (float) $balance['remaining_days'] < $daysInYear) {
                            throw new DomainException("The employee has insufficient leave balance for $year.");
                        }
                        $taken = max((float) $balance['days_taken'], hr_leave_taken((int) $record['employee_id'], (int) $record['leave_type_id'], $year)) + $daysInYear;
                        hr_leave_balance_upsert((int) $record['employee_id'], (int) $record['leave_type_id'], $year,
                            (float) $balance['entitled_days'], (float) $balance['accrued_days'], (float) $balance['previous_balance'],
                            (float) $balance['carried_forward'], $taken, $uid);
                    }
                } elseif ($action === 'reject' && $record['status'] !== 'PENDING') {
                    throw new DomainException('Only pending applications can be rejected.');
                } elseif ($action === 'reject' && trim((string) post('comments', '')) === '') {
                    throw new DomainException('A reason is required when rejecting leave.');
                } elseif ($action === 'cancel' && !in_array($record['status'], ['PENDING', 'APPROVED'], true)) {
                    throw new DomainException('Only pending or approved applications can be cancelled.');
                } elseif ($action === 'cancel' && $record['status'] === 'APPROVED') {
                    foreach (hr_leave_days_by_year($record['start_date'], $record['end_date']) as $year => $daysInYear) {
                        $balance = hr_leave_balance((int) $record['employee_id'], (int) $record['leave_type_id'], $year);
                        if (!$balance) throw new DomainException("Leave balance for $year was not found.");
                        $taken = max((float) $balance['days_taken'], hr_leave_taken((int) $record['employee_id'], (int) $record['leave_type_id'], $year)) - $daysInYear;
                        hr_leave_balance_upsert((int) $record['employee_id'], (int) $record['leave_type_id'], $year,
                            (float) $balance['entitled_days'], (float) $balance['accrued_days'], (float) $balance['previous_balance'],
                            (float) $balance['carried_forward'], max(0, $taken), $uid);
                    }
                } elseif ($action === 'archive' && !in_array($record['status'], ['REJECTED', 'CANCELLED'], true)) {
                    throw new DomainException('Only rejected or cancelled applications can be archived.');
                }
                db_execute("UPDATE leave_records SET status=?,comments=?,approved_by_user_id=?,approval_date=?,updated_by_user_id=? WHERE id=?",
                    [$new,trim((string)post('comments','')) ?: null,$uid,today_date(),$uid,$id]);
                db_insert("INSERT INTO leave_status_history (leave_record_id,previous_status,new_status,changed_by_user_id,comments) VALUES (?,?,?,?,?)",
                    [$id,$record['status'],$new,$uid,trim((string)post('comments','')) ?: null]);
                log_audit($new === 'APPROVED' ? 'APPROVE' : 'UPDATE', 'leave_record', (string) $id, "Changed leave application status from {$record['status']} to $new");
            } elseif ($action === 'save_balance') {
                $employeeId=(int)post('employee_id',0); $typeId=(int)post('leave_type_id',0); $year=(int)post('balance_year',0);
                if ($employeeId<=0||$typeId<=0||$year<2000) throw new DomainException('Select employee, leave type and year.');
                if (!db_fetch_scalar('SELECT COUNT(*) FROM employees WHERE id=?', [$employeeId])
                    || !db_fetch_scalar('SELECT COUNT(*) FROM leave_types WHERE id=?', [$typeId])) {
                    throw new DomainException('Select an existing employee and leave type.');
                }
                $daysTaken = (float) post('days_taken', 0);
                if ($daysTaken < hr_leave_taken($employeeId, $typeId, $year)) {
                    throw new DomainException("Days taken cannot be lower than the employee's approved leave.");
                }
                hr_leave_balance_upsert($employeeId,$typeId,$year,(float)post('entitled_days',0),(float)post('accrued_days',0),(float)post('previous_balance',0),(float)post('carried_forward',0),$daysTaken,$uid);
                log_audit('UPDATE', 'leave_balance', "$employeeId:$typeId:$year", 'Updated leave balance');
            } else {
                throw new DomainException('Unknown action.');
            }
        });
        redirect_with_success('/leave/index.php', 'Leave record updated.');
    } catch (Throwable $ex) {
        error_log('Leave action failed: '.$ex->getMessage());
        redirect_with_error('/leave/index.php', $ex instanceof DomainException ? $ex->getMessage() : 'Leave action could not be completed.');
    }
}

$types = db_fetch_all("SELECT lt.*,
    (SELECT COUNT(*) FROM leave_records lr WHERE lr.leave_type_id=lt.id) +
    (SELECT COUNT(*) FROM leave_balances lb WHERE lb.leave_type_id=lt.id) AS usage_count
    FROM leave_types lt ORDER BY lt.name");
$employees = db_fetch_all("SELECT e.id,e.employee_number,e.first_name,e.last_name,e.department_id,e.position_id,d.name AS department_name,p.title AS position_name FROM employees e LEFT JOIN departments d ON d.id=e.department_id LEFT JOIN positions p ON p.id=e.position_id WHERE e.employment_status IN ('ACTIVE','PROBATION','ON_LEAVE') ORDER BY e.first_name,e.last_name");
$leaveDepartments = db_fetch_all("SELECT id,name FROM departments WHERE is_active=1 ORDER BY name");
$leavePositions = db_fetch_all("SELECT id,title,department_id FROM positions WHERE is_active=1 ORDER BY title");
$records = db_fetch_all("SELECT lr.*, e.employee_number,e.first_name,e.last_name,lt.name AS leave_type FROM leave_records lr JOIN employees e ON e.id=lr.employee_id JOIN leave_types lt ON lt.id=lr.leave_type_id ORDER BY lr.created_at DESC LIMIT 100");
$balances = db_fetch_all("SELECT lb.*,e.employee_number,e.first_name,e.last_name,lt.name AS leave_type FROM leave_balances lb JOIN employees e ON e.id=lb.employee_id JOIN leave_types lt ON lt.id=lb.leave_type_id ORDER BY lb.balance_year DESC,e.first_name");

layout_header('Leave Management','Applications, types and balances');
breadcrumb([['label'=>'Leave Management','href'=>'/leave/index.php']]);
page_header('Leave Management','Manage leave types, applications and balances',
    btn('Reports', '/leave/reports.php', 'outline-primary', 'sm', 'file-bar-graph-fill'));
?>
<ul class="nav nav-tabs mb-3">
  <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#leave-apps">Applications</button></li>
  <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#leave-types">Leave Types</button></li>
  <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#leave-balances">Balances</button></li>
</ul>
<div class="tab-content">
<div class="tab-pane fade show active" id="leave-apps">
<?php card_start('New Application'); ?>
<form method="post" enctype="multipart/form-data">
<?= csrf_field() ?><input type="hidden" name="action" value="create_application">
<div class="row g-3">
<div class="col-12">
<label class="form-label">Employees <span class="text-muted small" id="leave-selected-count">0 selected</span></label>
<div class="row g-2 mb-2"><div class="col-md-4"><input type="search" id="leave-employee-search" class="form-control" placeholder="Search name or employee number"></div><div class="col-md-3"><select id="leave-department-filter" class="form-select" multiple size="3" aria-label="Filter by departments"><?php foreach($leaveDepartments as $d): ?><option value="<?= (int)$d['id'] ?>"><?= e($d['name']) ?></option><?php endforeach; ?></select></div><div class="col-md-3"><select id="leave-position-filter" class="form-select" multiple size="3" aria-label="Filter by positions"><?php foreach($leavePositions as $p): ?><option value="<?= (int)$p['id'] ?>"><?= e($p['title']) ?></option><?php endforeach; ?></select></div><div class="col-md-2 d-flex gap-1 align-items-start"><button type="button" class="btn btn-outline-primary btn-sm" id="leave-select-all">Select all</button><button type="button" class="btn btn-outline-secondary btn-sm" id="leave-clear-all">Clear</button></div></div>
<div class="border rounded p-2" style="max-height:220px;overflow:auto" id="leave-employee-list"><?php foreach($employees as $e): ?><label class="d-flex gap-2 align-items-center py-1 leave-employee-option" data-name="<?= e(strtolower($e['employee_number'].' '.$e['first_name'].' '.$e['last_name'].' '.($e['department_name'] ?: '').' '.($e['position_name'] ?: ''))) ?>" data-department="<?= (int)$e['department_id'] ?>" data-position="<?= (int)$e['position_id'] ?>"><input class="form-check-input leave-employee-checkbox" type="checkbox" name="employee_ids[]" value="<?= (int)$e['id'] ?>"><span><?= e($e['employee_number'].' - '.$e['first_name'].' '.$e['last_name']) ?><small class="text-muted d-block"><?= e(($e['department_name'] ?: 'No department').' Â· '.($e['position_name'] ?: 'No position')) ?></small></span></label><?php endforeach; ?></div>
</div>
<div class="col-md-4"><label class="form-label">Leave Type</label><select name="leave_type_id" class="form-select" required><option value="">Select</option><?php foreach($types as $t): if($t['is_active']): ?><option value="<?= $t['id'] ?>"><?= e($t['name']) ?></option><?php endif; endforeach; ?></select></div>
<div class="col-md-2"><label class="form-label">Start</label><input type="date" name="start_date" class="form-control" required></div>
<div class="col-md-2"><label class="form-label">End</label><input type="date" name="end_date" class="form-control" required></div>
<div class="col-12"><label class="form-label">Reason</label><textarea name="reason" class="form-control" required></textarea></div>
<div class="col-md-6"><label class="form-label">Supporting document</label><input type="file" name="supporting_document" class="form-control"></div>
<div class="col-12"><?= btn_submit('Submit Application','primary','','plus-circle') ?></div><script>
(function(){const search=document.getElementById('leave-employee-search'),dept=document.getElementById('leave-department-filter'),pos=document.getElementById('leave-position-filter'),rows=[...document.querySelectorAll('.leave-employee-option')],boxes=[...document.querySelectorAll('.leave-employee-checkbox')],count=document.getElementById('leave-selected-count');function values(el){return [...el.selectedOptions].map(o=>o.value)}function refresh(){const q=(search.value||'').toLowerCase().trim(),ds=values(dept),ps=values(pos);rows.forEach(row=>{const ok=(!q||row.dataset.name.includes(q))&&(!ds.length||ds.includes(row.dataset.department))&&(!ps.length||ps.includes(row.dataset.position));row.classList.toggle('d-none',!ok)});count.textContent=boxes.filter(b=>b.checked).length+' selected'}[search,dept,pos].forEach(el=>el&&el.addEventListener('input',refresh));boxes.forEach(b=>b.addEventListener('change',refresh));document.getElementById('leave-select-all')?.addEventListener('click',()=>{rows.forEach(row=>{if(!row.classList.contains('d-none'))row.querySelector('input').checked=true});refresh()});document.getElementById('leave-clear-all')?.addEventListener('click',()=>{boxes.forEach(b=>b.checked=false);refresh()});refresh()})();
</script>
</div></form><?php card_end(); ?>
<?php card_start('Applications', '', true); ?>
<?php if(!$records): empty_state('No leave applications','Create the first application.','calendar2-check'); else: table_start(['Employee','Type','Dates','Days','Status','Actions']); foreach($records as $r): ?>
<tr><td><?= e($r['employee_number'].' Ãƒâ€šÃ‚Â· '.$r['first_name'].' '.$r['last_name']) ?></td><td><?= e($r['leave_type']) ?></td><td><?= fmt_date($r['start_date']) ?> ÃƒÂ¢Ã¢â€šÂ¬Ã¢â‚¬Å“ <?= fmt_date($r['end_date']) ?></td><td><?= num($r['days_requested']) ?></td><td><?= badge(humanize_enum($r['status']), $r['status']==='APPROVED'?'success':($r['status']==='REJECTED'?'danger':'secondary')) ?></td>
<td><a class="btn btn-sm btn-outline-primary" href="<?= app_url('/leave/view.php?id='.$r['id']) ?>">View</a><?php if($r['status']==='PENDING'): ?>
<form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="approve"><input type="hidden" name="id" value="<?= $r['id'] ?>"><button class="btn btn-sm btn-success" onclick="return confirm('Approve this leave?')">Approve</button></form>
<form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="reject"><input type="hidden" name="id" value="<?= $r['id'] ?>"><input name="comments" class="form-control form-control-sm d-inline-block w-auto" placeholder="Reason"><button class="btn btn-sm btn-danger">Reject</button></form>
<form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="id" value="<?= $r['id'] ?>"><button class="btn btn-sm btn-outline-secondary" onclick="return confirm('Cancel this application?')">Cancel</button></form><?php elseif($r['status']==='APPROVED'): ?>
<form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="id" value="<?= $r['id'] ?>"><input name="comments" class="form-control form-control-sm d-inline-block w-auto" placeholder="Cancellation reason"><button class="btn btn-sm btn-outline-secondary" onclick="return confirm('Cancel approved leave and restore its balance?')">Cancel Leave</button></form><?php elseif(in_array($r['status'],['REJECTED','CANCELLED'],true)): ?>
<form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="archive"><input type="hidden" name="id" value="<?= $r['id'] ?>"><button class="btn btn-sm btn-outline-secondary">Archive</button></form><?php endif; ?></td></tr>
<?php endforeach; table_end(); endif; card_end(); ?>
</div>
<div class="tab-pane fade" id="leave-types">
<?php card_start('Create Leave Type'); ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="create_type">
<div class="row g-3"><div class="col-md-4"><label class="form-label">Name</label><input name="name" class="form-control" required></div><div class="col-md-2"><label class="form-label">Entitlement</label><input name="annual_entitlement" type="number" step=".01" min="0" value="0" class="form-control"></div><div class="col-md-2"><label class="form-label">Carry Forward</label><input name="carry_forward_days" type="number" step=".01" min="0" value="0" class="form-control"></div><div class="col-md-2"><label class="form-label">Accrual</label><select name="accrual_method" class="form-select"><option>ANNUAL</option><option>MONTHLY</option><option>NONE</option></select></div><div class="col-md-2"><label class="form-label">Max Consecutive</label><input name="max_consecutive_days" type="number" min="1" class="form-control"></div><div class="col-12"><label class="form-label">Description</label><textarea name="description" class="form-control"></textarea></div><div class="col-md-3"><label><input type="checkbox" name="is_paid" value="1" checked> Paid</label></div><div class="col-md-3"><label><input type="checkbox" name="requires_document" value="1"> Requires document</label></div><div class="col-12"><?= btn_submit('Create Type','primary','','plus-circle') ?></div></div></form><?php card_end(); ?>
<?php card_start('Leave Types','',true); table_start(['Name','Entitlement','Accrual','Paid','Document','Status','Actions']); foreach($types as $t): ?><tr><td><?= e($t['name']) ?></td><td><?= num($t['annual_entitlement']) ?></td><td><?= humanize_enum($t['accrual_method']) ?></td><td><?= $t['is_paid']?'Yes':'No' ?></td><td><?= $t['requires_document']?'Yes':'No' ?></td><td><?= badge($t['is_active']?'Active':'Inactive',$t['is_active']?'success':'secondary') ?></td><td><form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="update_type"><input type="hidden" name="id" value="<?= $t['id'] ?>"><input type="hidden" name="description" value="<?= e($t['description'] ?: '') ?>"><input type="hidden" name="is_paid" value="<?= $t['is_paid'] ?>"><input type="hidden" name="requires_document" value="<?= $t['requires_document'] ?>"><input type="hidden" name="max_consecutive_days" value="<?= e($t['max_consecutive_days'] ?: '') ?>"><input name="name" value="<?= e($t['name']) ?>" class="form-control form-control-sm d-inline-block w-auto" required><input name="annual_entitlement" type="number" step=".01" min="0" value="<?= e($t['annual_entitlement']) ?>" class="form-control form-control-sm d-inline-block w-auto"><input name="carry_forward_days" type="number" step=".01" min="0" value="<?= e($t['carry_forward_days']) ?>" class="form-control form-control-sm d-inline-block w-auto"><select name="accrual_method" class="form-select form-select-sm d-inline-block w-auto"><?php foreach(['ANNUAL','MONTHLY','NONE'] as$a):?><option value="<?= $a ?>" <?= $t['accrual_method']===$a?'selected':'' ?>><?= humanize_enum($a) ?></option><?php endforeach;?></select><button class="btn btn-sm btn-outline-primary">Edit</button></form><form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="toggle_type"><input type="hidden" name="id" value="<?= $t['id'] ?>"><button class="btn btn-sm btn-outline-secondary"><?= $t['is_active']?'Deactivate':'Activate' ?></button></form><?php if(!$t['usage_count']): ?><form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="delete_type"><input type="hidden" name="id" value="<?= $t['id'] ?>"><button class="btn btn-sm btn-outline-danger" onclick="return confirm('Delete this unused type?')">Delete</button></form><?php endif; ?></td></tr><?php endforeach; table_end(); card_end(); ?>
</div>
<div class="tab-pane fade" id="leave-balances">
<?php card_start('Save Leave Balance'); ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="save_balance"><div class="row g-3"><div class="col-md-3"><select name="employee_id" class="form-select" required><option value="">Employee</option><?php foreach($employees as $e): ?><option value="<?= $e['id'] ?>"><?= e($e['employee_number'].' '.$e['first_name'].' '.$e['last_name']) ?></option><?php endforeach; ?></select></div><div class="col-md-3"><select name="leave_type_id" class="form-select" required><option value="">Leave type</option><?php foreach($types as $t): ?><option value="<?= $t['id'] ?>"><?= e($t['name']) ?></option><?php endforeach; ?></select></div><div class="col-md-2"><input name="balance_year" type="number" min="2000" value="<?= date('Y') ?>" class="form-control" required></div><?php foreach(['entitled_days','accrued_days','previous_balance','carried_forward','days_taken'] as $f): ?><div class="col-md-2"><label class="form-label"><?= humanize_enum($f) ?></label><input name="<?= $f ?>" type="number" step=".01" min="0" value="0" class="form-control"></div><?php endforeach; ?><div class="col-12"><?= btn_submit('Save Balance','primary','','save') ?></div></div></form><?php card_end(); ?>
<?php card_start('Balances','',true); table_start(['Employee','Type','Year','Entitlement','Accrued','Previous','Carry','Taken','Remaining']); foreach($balances as $b): ?><tr><td><?= e($b['employee_number'].' '.$b['first_name'].' '.$b['last_name']) ?></td><td><?= e($b['leave_type']) ?></td><td><?= $b['balance_year'] ?></td><td><?= num($b['entitled_days']) ?></td><td><?= num($b['accrued_days']) ?></td><td><?= num($b['previous_balance']) ?></td><td><?= num($b['carried_forward']) ?></td><td><?= num($b['days_taken']) ?></td><td><?= num($b['remaining_days']) ?></td></tr><?php endforeach; table_end(); card_end(); ?>
</div></div>
<?php layout_footer(); ?>
