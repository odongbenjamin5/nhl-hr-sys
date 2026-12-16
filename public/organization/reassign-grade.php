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

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verify_csrf()) {
    $employeeIds = post('employee_ids', []);
    $employeeIds = is_array($employeeIds) ? array_values(array_unique(array_filter(array_map('intval', $employeeIds), static fn (int $id): bool => $id > 0))) : [];
    $newGradeId = (int) post('new_grade_id', 0);
    $effectiveDate = post('effective_date') ?: today_date();
    $reason = trim((string) post('reason', ''));
    $newGrade = db_fetch_one("SELECT * FROM job_grades WHERE id = ?", [$newGradeId]);
    if (!$employeeIds || !$newGrade || !is_valid_date($effectiveDate) || $reason === '') {
        redirect_with_error('/organization/reassign-grade.php', 'Select employees, a valid destination grade, effective date and reason.');
    }
    try {
        db_transaction(function () use ($employeeIds, $newGradeId, $effectiveDate, $reason): void {
            foreach ($employeeIds as $employeeId) {
                $employee = db_fetch_one(
                    "SELECT e.*, p.job_grade_id AS position_grade_id FROM employees e LEFT JOIN positions p ON p.id = e.position_id WHERE e.id = ? FOR UPDATE",
                    [$employeeId]
                );
                if (!$employee) throw new DomainException('One or more selected employees no longer exist.');
                if ((int) $employee['job_grade_id'] === $newGradeId) continue;
                if ($employee['position_grade_id'] !== null && (int) $employee['position_grade_id'] !== $newGradeId) {
                    throw new DomainException("{$employee['employee_number']} cannot be moved to this grade because their position is assigned to a different grade.");
                }
                db_insert(
                    "INSERT INTO employee_grade_history (employee_id, previous_grade_id, new_grade_id, effective_date, reason, changed_by_user_id) VALUES (?, ?, ?, ?, ?, ?)",
                    [$employeeId, $employee['job_grade_id'] ?: null, $newGradeId, $effectiveDate, $reason, current_user_id()]
                );
                db_execute("UPDATE employees SET job_grade_id = ?, updated_at = NOW() WHERE id = ?", [$newGradeId, $employeeId]);
                log_audit('UPDATE', 'employee_grade', (string) $employeeId, "Reassigned {$employee['employee_number']} to grade {$newGradeId}", ['reason' => $reason, 'effective_date' => $effectiveDate]);
            }
        });
        redirect_with_success('/organization/reassign-grade.php', 'Employee grade assignments updated and recorded in history.');
    } catch (Throwable $ex) {
        redirect_with_error('/organization/reassign-grade.php', $ex instanceof DomainException ? $ex->getMessage() : 'Grade reassignment could not be completed.');
    }
}

$grades = db_fetch_all("SELECT id, name, level, min_salary, max_salary FROM job_grades ORDER BY level, name");
$employees = db_fetch_all(
    "SELECT e.id, e.employee_number, e.first_name, e.last_name, e.basic_salary, j.name AS grade_name, p.title AS position_name, d.name AS department_name
     FROM employees e LEFT JOIN job_grades j ON j.id = e.job_grade_id LEFT JOIN positions p ON p.id = e.position_id LEFT JOIN departments d ON d.id = e.department_id
     WHERE e.employment_status IN ('ACTIVE','PROBATION','ON_LEAVE','SUSPENDED') ORDER BY e.employee_number"
);
$gradeOptions = array_map(fn ($g) => ['value' => $g['id'], 'label' => $g['name'] . ' (' . money($g['min_salary']) . ' - ' . money($g['max_salary']) . ')'], $grades);
layout_header('Reassign Job Grades', 'Preserve grade history and salary-band rules');
page_header('Reassign Job Grades', 'Only positions assigned to the destination grade are eligible. Promotions and demotions remain separate workflows.', btn('Back to Job Grades', '/organization/job-grades.php', 'outline-secondary', 'sm', 'arrow-left'));
?>
<form method="post" class="card card-body shadow-sm">
    <?= csrf_field() ?>
    <div class="row g-3">
        <div class="col-md-4"><?php form_group('Destination Grade', form_select('new_grade_id', $gradeOptions, 'Select grade'), true); ?></div>
        <div class="col-md-4"><?php form_group('Effective Date', form_input('effective_date', today_date(), 'date'), true); ?></div>
        <div class="col-md-4"><?php form_group('Reason', form_input('reason', '', 'text', true, 'e.g. approved grade correction')); ?></div>
    </div>
    <label class="form-label fw-semibold mt-2">Employees</label>
    <input type="search" id="grade-employee-search" class="form-control mb-2" placeholder="Search employee, number, department, position or grade" aria-label="Search employees">
    <div class="border rounded p-2" style="max-height:360px;overflow:auto">
        <?php foreach ($employees as $employee): ?>
            <label class="d-flex gap-2 align-items-start py-2 grade-employee-option" data-search="<?= e(strtolower(implode(' ', [$employee['employee_number'], $employee['first_name'], $employee['last_name'], $employee['department_name'], $employee['position_name'], $employee['grade_name']]))) ?>">
                <input class="form-check-input mt-1" type="checkbox" name="employee_ids[]" value="<?= (int) $employee['id'] ?>">
                <span><?= e($employee['employee_number'] . ' - ' . $employee['first_name'] . ' ' . $employee['last_name']) ?><small class="d-block text-muted"><?= e(($employee['department_name'] ?: 'No department') . ' · ' . ($employee['position_name'] ?: 'No position') . ' · ' . ($employee['grade_name'] ?: 'No grade')) ?></small></span>
            </label>
        <?php endforeach; ?>
    </div>
    <div class="form-text mb-3">Employees whose positions use another grade are rejected server-side.</div>
    <?= btn_submit('Save Grade Reassignment', 'primary', '', 'save') ?>
</form>
<script>
const gradeSearch=document.getElementById('grade-employee-search');
gradeSearch?.addEventListener('input',()=>{const q=gradeSearch.value.toLowerCase().trim();document.querySelectorAll('.grade-employee-option').forEach(row=>row.classList.toggle('d-none',q!==''&&!row.dataset.search.includes(q)));});
</script>
<?php layout_footer(); ?>
