<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/components.php';
require_once __DIR__ . '/../../includes/layout.php';

start_session();
require_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) redirect_with_error('/organization/reassign.php', 'Invalid session token.');
    $employeeIds = post('employee_ids', []);
    $departmentId = (int) post('department_id', 0);
    $positionId = (int) post('position_id', 0);
    $effectiveDate = post('effective_date', today_date());
    $reason = trim(post('reason', ''));
    if (!is_array($employeeIds)) $employeeIds = [];
    $employeeIds = array_values(array_unique(array_filter(array_map('intval', $employeeIds), static fn (int $id): bool => $id > 0)));
    if (!$employeeIds || $departmentId <= 0 || $positionId <= 0 || !is_valid_date($effectiveDate)) {
        redirect_with_error('/organization/reassign.php', 'Select employees, an active destination department and position, and a valid effective date.');
    }

    try {
        db_transaction(function () use ($employeeIds, $departmentId, $positionId, $effectiveDate, $reason): void {
            $destination = db_fetch_one('SELECT id, department_id, job_grade_id FROM positions WHERE id=? AND department_id=? AND is_active=1', [$positionId, $departmentId]);
            if (!$destination) throw new DomainException('The destination position must belong to the selected active department.');
            foreach ($employeeIds as $employeeId) {
                $employee = db_fetch_one('SELECT id,employee_number,department_id,position_id,job_grade_id FROM employees WHERE id=? FOR UPDATE', [$employeeId]);
                if (!$employee) throw new DomainException('One or more selected employees no longer exist.');
                if ((int)$employee['job_grade_id'] <= 0 || (int)$employee['job_grade_id'] !== (int)$destination['job_grade_id']) {
                    throw new DomainException("Employee {$employee['employee_number']} must retain the same job grade; choose a matching destination position.");
                }
                if ((int)$employee['department_id'] === $departmentId && (int)$employee['position_id'] === $positionId) continue;
                db_insert('INSERT INTO employee_assignment_history (employee_id,previous_department_id,new_department_id,previous_position_id,new_position_id,job_grade_id,effective_date,reason,changed_by_user_id) VALUES (?,?,?,?,?,?,?,?,?)', [
                    $employeeId, (int)$employee['department_id'] ?: null, $departmentId, (int)$employee['position_id'] ?: null, $positionId, (int)$employee['job_grade_id'], $effectiveDate, $reason ?: 'Department/position reassignment', current_user_id(),
                ]);
                db_execute('UPDATE employees SET department_id=?,position_id=?,updated_at=NOW() WHERE id=?', [$departmentId, $positionId, $employeeId]);
                log_audit('UPDATE', 'employee_assignment', (string)$employeeId, "Reassigned {$employee['employee_number']} to department $departmentId and position $positionId", ['reason'=>$reason,'effective_date'=>$effectiveDate]);
            }
        });
        redirect_with_success('/organization/reassign.php', 'Employee assignment(s) updated and history preserved.');
    } catch (Throwable $exception) {
        error_log('Employee reassignment failed: ' . $exception->getMessage());
        redirect_with_error('/organization/reassign.php', $exception instanceof DomainException ? $exception->getMessage() : 'Employee reassignment failed. No changes were saved.');
    }
}

$employees = db_fetch_all("SELECT e.id,e.employee_number,e.first_name,e.last_name,e.department_id,e.position_id,e.job_grade_id,d.name AS department_name,p.title AS position_name,j.name AS grade_name FROM employees e LEFT JOIN departments d ON d.id=e.department_id LEFT JOIN positions p ON p.id=e.position_id LEFT JOIN job_grades j ON j.id=e.job_grade_id WHERE e.employment_status IN ('ACTIVE','PROBATION','ON_LEAVE','SUSPENDED') ORDER BY e.employee_number");
$departments = db_fetch_all('SELECT id,name FROM departments WHERE is_active=1 ORDER BY name');
$positions = db_fetch_all('SELECT id,title,department_id,job_grade_id FROM positions WHERE is_active=1 ORDER BY title');

layout_header('Reassign Employees', 'Move employees safely between departments and positions while preserving history');
breadcrumb([['label'=>'Organization','href'=>'/organization/departments.php'],['label'=>'Reassign Employees']]);
page_header('Reassign Employees', 'Destination positions must match the employee job grade.');
?>
<div class="alert alert-info small"><i class="bi bi-info-circle me-1"></i>Use this workflow before deactivating a department or position. Each change is recorded in assignment history and does not change salary or job grade.</div>
<form method="post">
    <?= csrf_field() ?>
    <div class="row g-3">
        <div class="col-lg-7">
            <?php card_start('Employees to Reassign'); ?>
            <div class="d-flex flex-wrap gap-2 mb-2"><input type="search" id="assignment-search" class="form-control" placeholder="Search employee, number, department, position or grade" style="max-width:32rem"><button type="button" class="btn btn-outline-primary" id="assignment-select-all">Select visible</button><button type="button" class="btn btn-outline-secondary" id="assignment-clear">Clear</button></div>
            <div class="small text-muted mb-2" id="assignment-count">0 selected</div>
            <div class="border rounded p-2" style="max-height:420px;overflow:auto" id="assignment-list">
                <?php foreach ($employees as $employee): ?>
                    <label class="assignment-row d-flex gap-2 align-items-start py-2 border-bottom" data-search="<?= e(strtolower($employee['employee_number'].' '.$employee['first_name'].' '.$employee['last_name'].' '.($employee['department_name'] ?? '').' '.($employee['position_name'] ?? '').' '.($employee['grade_name'] ?? ''))) ?>">
                        <input class="form-check-input assignment-checkbox mt-1" type="checkbox" name="employee_ids[]" value="<?= (int)$employee['id'] ?>">
                        <span><strong><?= e($employee['employee_number'].' — '.$employee['first_name'].' '.$employee['last_name']) ?></strong><small class="d-block text-muted"><?= e(($employee['department_name'] ?: 'No department').' · '.($employee['position_name'] ?: 'No position').' · '.($employee['grade_name'] ?: 'No grade')) ?></small></span>
                    </label>
                <?php endforeach; ?>
            </div>
            <?php card_end(); ?>
        </div>
        <div class="col-lg-5">
            <?php card_start('Destination'); ?>
            <label class="form-label">Department</label><select name="department_id" id="assignment-department" class="form-select mb-3" required><option value="">Select department</option><?php foreach($departments as $department): ?><option value="<?= (int)$department['id'] ?>"><?= e($department['name']) ?></option><?php endforeach; ?></select>
            <label class="form-label">Position</label><select name="position_id" id="assignment-position" class="form-select mb-3" required><option value="">Select department first</option><?php foreach($positions as $position): ?><option value="<?= (int)$position['id'] ?>" data-department="<?= (int)$position['department_id'] ?>" data-grade="<?= (int)$position['job_grade_id'] ?>"><?= e($position['title']) ?></option><?php endforeach; ?></select>
            <label class="form-label">Effective date</label><input type="date" name="effective_date" class="form-control mb-3" value="<?= e(today_date()) ?>" required>
            <label class="form-label">Reason</label><textarea name="reason" class="form-control mb-3" rows="3" placeholder="Reason for reassignment"></textarea>
            <button type="submit" class="btn btn-primary"><i class="bi bi-arrow-left-right"></i> Confirm Reassignment</button>
            <?php card_end(); ?>
        </div>
    </div>
</form>
<script>
(function(){const search=document.getElementById('assignment-search'),rows=[...document.querySelectorAll('.assignment-row')],boxes=[...document.querySelectorAll('.assignment-checkbox')],count=document.getElementById('assignment-count'),dept=document.getElementById('assignment-department'),pos=document.getElementById('assignment-position');function refresh(){const q=(search.value||'').toLowerCase().trim();rows.forEach(r=>r.classList.toggle('d-none',q!==''&&!r.dataset.search.includes(q)));count.textContent=boxes.filter(b=>b.checked).length+' selected';}search.addEventListener('input',refresh);boxes.forEach(b=>b.addEventListener('change',refresh));document.getElementById('assignment-select-all').addEventListener('click',()=>{rows.forEach(r=>{if(!r.classList.contains('d-none'))r.querySelector('input').checked=true});refresh()});document.getElementById('assignment-clear').addEventListener('click',()=>{boxes.forEach(b=>b.checked=false);refresh()});dept.addEventListener('change',()=>{const id=dept.value;[...pos.options].forEach(o=>{o.hidden=o.value!==''&&o.dataset.department!==id});pos.value='';});refresh()})();
</script>
<?php layout_footer(); ?>
