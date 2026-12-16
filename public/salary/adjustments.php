<?php
/**
 * Salary Adjustments - record single or bulk salary changes.
 * Each adjustment creates a salary_history row and updates employees.basic_salary.
 *
 * RULE: every new salary must be within the employee's job grade band
 * (job_grades.min_salary .. job_grades.max_salary). Single adjustments are
 * rejected when outside the band; bulk adjustments skip affected employees
 * and report them.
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

$prefillEmpId = (int) query('employee_id', 0);
$mode = query('mode', 'single'); // single | bulk

// Handle single adjustment
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('form_mode') === 'single' && verify_csrf()) {
    $empId = (int) post('employee_id');
    $newSalary = parse_money(post('new_salary', '0'));
    $effectiveDate = post('effective_date') ?: today_date();
    $reason = trim(post('reason', ''));

    if (!$empId || $newSalary <= 0 || !is_valid_date($effectiveDate)) {
        redirect_with_error('/salary/adjustments.php', 'Select an employee, enter a positive salary, and provide a valid effective date.');
    }

    $emp = db_fetch_one("SELECT * FROM employees WHERE id = ?", [$empId]);
    if (!$emp) redirect_with_error('/salary/adjustments.php', 'Employee not found.');

    $grade = employee_grade($emp);
    $salaryBandError = basic_salary_band_error($newSalary, $grade);
    if ($salaryBandError !== null) {
        redirect_with_error('/salary/adjustments.php',
            $salaryBandError . ' Salary adjustments must stay within the set grade range.');
    }

    $prev = (float) $emp['basic_salary'];
    try {
        db_transaction(function () use ($newSalary, $empId, $prev, $effectiveDate, $reason, $emp, $grade): void {
            db_execute("UPDATE employees SET basic_salary = ?, updated_at = NOW() WHERE id = ?", [$newSalary, $empId]);
            db_insert(
                "INSERT INTO salary_history (employee_id, previous_salary, new_salary, effective_date, reason, changed_by_user_id)
                 VALUES (?, ?, ?, ?, ?, ?)",
                [$empId, $prev, $newSalary, $effectiveDate, $reason ?: 'Salary adjustment', current_user_id()]
            );
            log_audit('UPDATE', 'employee', (string) $empId, "Adjusted salary of {$emp['employee_number']} from " . money($prev) . " to " . money($newSalary),
                ['from' => $prev, 'to' => $newSalary, 'reason' => $reason, 'grade' => $grade['name'] ?? null]);
        });
    } catch (Throwable $ex) {
        error_log('Salary adjustment failed: ' . $ex->getMessage());
        redirect_with_error('/salary/adjustments.php', 'Salary adjustment failed. No changes were saved.');
    }
    redirect_with_success("/employees/profile.php?id=$empId", 'Salary adjusted successfully.');
}

// Handle bulk adjustment
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('form_mode') === 'bulk' && verify_csrf()) {
    $scope = post('scope', 'all'); // all | department(s) | position(s) | selected
    $departmentIds = post('department_ids', []);
    $positionIds = post('position_ids', []);
    $deptId = (int) post('department_id');
    $selected = post('selected_ids', []); // array
    $multiplier = (float) post('multiplier', 0); // percentage change e.g. 10 for +10%
    $fixedNew = post('fixed_new'); // optional: set same value for all
    $effectiveDate = post('effective_date') ?: today_date();
    $reason = trim(post('reason', ''));

    if (!in_array($scope, ['all', 'department', 'departments', 'position', 'positions', 'selected'], true)
        || !is_valid_date($effectiveDate)
        || ($multiplier == 0 && $fixedNew === '')
        || ($fixedNew !== '' && parse_money((string) $fixedNew) <= 0)) {
        redirect_with_error('/salary/adjustments.php?mode=bulk', 'Choose a valid scope, effective date, and positive salary change.');
    }
    if (!is_array($selected)) $selected = [];
    if ($scope === 'department' && $deptId <= 0) {
        redirect_with_error('/salary/adjustments.php?mode=bulk', 'Select a department for this adjustment.');
    }
    if (in_array($scope, ['departments', 'positions'], true)) {
        if (!is_array($departmentIds)) $departmentIds = [];
        if (!is_array($positionIds)) $positionIds = [];
        $departmentIds = array_values(array_unique(array_filter(array_map('intval', $departmentIds), static fn (int $id): bool => $id > 0)));
        $positionIds = array_values(array_unique(array_filter(array_map('intval', $positionIds), static fn (int $id): bool => $id > 0)));
        if (($scope === 'departments' && !$departmentIds) || ($scope === 'positions' && !$positionIds)) redirect_with_error('/salary/adjustments.php?mode=bulk', 'Select at least one department or position.');
    }
    if ($scope === 'selected' && !$selected) {
        redirect_with_error('/salary/adjustments.php?mode=bulk', 'Select at least one employee.');
    }

    // Build the affected employee list with grade-band data.
    $activeSql = "e.employment_status IN ('ACTIVE','PROBATION','ON_LEAVE')";
    if ($scope === 'department' && $deptId > 0) {
        $emps = db_fetch_all("SELECT e.*,j.name AS grade_name,j.min_salary AS grade_min,j.max_salary AS grade_max FROM employees e LEFT JOIN job_grades j ON j.id=e.job_grade_id WHERE e.department_id=? AND $activeSql", [$deptId]);
    } elseif ($scope === 'departments') {
        $marks = implode(',', array_fill(0, count($departmentIds), '?'));
        $emps = db_fetch_all("SELECT e.*,j.name AS grade_name,j.min_salary AS grade_min,j.max_salary AS grade_max FROM employees e LEFT JOIN job_grades j ON j.id=e.job_grade_id WHERE e.department_id IN ($marks) AND $activeSql", $departmentIds);
    } elseif (in_array($scope, ['position','positions'], true)) {
        $ids = $scope === 'position' ? [(int) post('position_id', 0)] : $positionIds;
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) redirect_with_error('/salary/adjustments.php?mode=bulk', 'Select at least one position.');
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $emps = db_fetch_all("SELECT e.*,j.name AS grade_name,j.min_salary AS grade_min,j.max_salary AS grade_max FROM employees e LEFT JOIN job_grades j ON j.id=e.job_grade_id WHERE e.position_id IN ($marks) AND $activeSql", $ids);
    } elseif ($scope === 'selected' && !empty($selected)) {
        $ids = array_values(array_unique(array_filter(array_map('intval', $selected))));
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $emps = db_fetch_all("SELECT e.*,j.name AS grade_name,j.min_salary AS grade_min,j.max_salary AS grade_max FROM employees e LEFT JOIN job_grades j ON j.id=e.job_grade_id WHERE e.id IN ($marks)", $ids);
    } else {
        $emps = db_fetch_all("SELECT e.*,j.name AS grade_name,j.min_salary AS grade_min,j.max_salary AS grade_max FROM employees e LEFT JOIN job_grades j ON j.id=e.job_grade_id WHERE $activeSql");
    }
    try {
        $result = db_transaction(function () use ($emps, $fixedNew, $multiplier, $effectiveDate, $reason): array {
            $count = 0;
            $skipped = [];
            foreach ($emps as $emp) {
                $prev = (float) $emp['basic_salary'];
                $newSalary = $fixedNew !== '' ? parse_money((string) $fixedNew) : round($prev * (1 + $multiplier / 100), 2);
                if ($newSalary <= 0) {
                    $skipped[] = $emp['employee_number'] . ' ' . $emp['first_name'] . ' ' . $emp['last_name'] . ' Ã¢â‚¬â€ salary must be positive';
                    continue;
                }
                if (abs($prev - $newSalary) < 0.005) continue;

                $grade = employee_grade($emp);
                $salaryBandError = basic_salary_band_error($newSalary, $grade);
                if ($salaryBandError !== null) {
                    $skipped[] = $emp['employee_number'] . ' ' . $emp['first_name'] . ' ' . $emp['last_name'] .
                        ' Ã¢â‚¬â€ ' . $salaryBandError;
                    continue;
                }

                db_execute("UPDATE employees SET basic_salary = ?, updated_at = NOW() WHERE id = ?", [$newSalary, $emp['id']]);
                db_insert(
                    "INSERT INTO salary_history (employee_id, previous_salary, new_salary, effective_date, reason, changed_by_user_id)
                     VALUES (?, ?, ?, ?, ?, ?)",
                    [$emp['id'], $prev, $newSalary, $effectiveDate, $reason ?: 'Bulk salary adjustment', current_user_id()]
                );
                log_audit('UPDATE', 'employee', (string) $emp['id'], "Bulk salary adjustment {$emp['employee_number']}: " . money($prev) . ' to ' . money($newSalary),
                    ['from' => $prev, 'to' => $newSalary, 'reason' => $reason]);
                $count++;
            }
            return ['count' => $count, 'skipped' => $skipped];
        });
    } catch (Throwable $ex) {
        error_log('Bulk salary adjustment failed: ' . $ex->getMessage());
        redirect_with_error('/salary/adjustments.php?mode=bulk', 'Bulk salary adjustment failed. No changes were saved.');
    }
    $count = $result['count'];
    $skipped = $result['skipped'];

    $msg = "Bulk adjustment complete: $count employees updated.";
    if ($skipped) {
        $msg .= ' ' . count($skipped) . ' skipped (outside or missing grade band): ' . implode('; ', array_slice($skipped, 0, 4)) .
            (count($skipped) > 4 ? ' Ã¢â‚¬Â¦ and ' . (count($skipped) - 4) . ' more' : '');
        set_flash('warning', 'Skipped: ' . implode(' | ', array_slice($skipped, 0, 6)));
    }
    redirect_with_success('/salary/adjustments.php', $msg);
}

// Load history
$historySearch = trim((string) query('history_search', ''));
$historyStart = trim((string) query('history_start', ''));
$historyEnd = trim((string) query('history_end', ''));
$format = query('format', '');
$printScope = query('print', '');
if (($historyStart && !is_valid_date($historyStart)) || ($historyEnd && !is_valid_date($historyEnd))
    || ($historyStart && $historyEnd && $historyEnd < $historyStart)) {
    redirect_with_error('/salary/adjustments.php', 'Enter a valid salary history date range.');
}
$historyWhere = [];
$historyParams = [];
if ($historySearch !== '') {
    $historyWhere[] = '(e.employee_number LIKE ? OR e.first_name LIKE ? OR e.last_name LIKE ?)';
    $like = '%' . $historySearch . '%';
    array_push($historyParams, $like, $like, $like);
}
if ($historyStart !== '') { $historyWhere[] = 'sh.effective_date >= ?'; $historyParams[] = $historyStart; }
if ($historyEnd !== '') { $historyWhere[] = 'sh.effective_date <= ?'; $historyParams[] = $historyEnd; }
$historyWhereSql = $historyWhere ? ' WHERE ' . implode(' AND ', $historyWhere) : '';
$historyTotal = (int) db_fetch_scalar(
    "SELECT COUNT(*) FROM salary_history sh JOIN employees e ON e.id = sh.employee_id$historyWhereSql",
    $historyParams
);
$historyState = report_page_state($historyTotal);
$historyLimit = report_limit_sql($historyState, $format, $printScope);
$history = db_fetch_all(
    "SELECT sh.*, e.employee_number, e.first_name, e.last_name, u.name AS changed_by_name
     FROM salary_history sh
     JOIN employees e ON e.id = sh.employee_id
     LEFT JOIN users u ON u.id = sh.changed_by_user_id
     $historyWhereSql
     ORDER BY sh.created_at DESC, sh.id DESC$historyLimit",
    $historyParams
);

if ($format === 'csv') {
    header('Content-Type:text/csv;charset=utf-8');
    header('Content-Disposition:attachment;filename="nhl_salary_history_report_' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['Effective Date', 'Employee #', 'Employee', 'Previous', 'New', 'Change', 'Reason', 'Changed By'], ',', '"', '\\');
    foreach ($history as $h) {
        fputcsv($out, [
            $h['effective_date'], csv_safe_text($h['employee_number']),
            csv_safe_text($h['first_name'] . ' ' . $h['last_name']),
            $h['previous_salary'], $h['new_salary'],
            (float) $h['new_salary'] - (float) $h['previous_salary'],
            csv_safe_text($h['reason']), csv_safe_text($h['changed_by_name']),
        ], ',', '"', '\\');
    }
    fclose($out);
    exit;
}

$departments = db_fetch_all("SELECT id, name FROM departments WHERE is_active = 1 ORDER BY name");
$adjustmentPositions = db_fetch_all("SELECT id, title FROM positions WHERE is_active = 1 ORDER BY title");
$employees = db_fetch_all(
    "SELECT e.id, e.employee_number, e.first_name, e.last_name, e.basic_salary, d.name AS department_name, p.title AS position_name,
            COALESCE(j.level, jp.level) AS grade_level,
            COALESCE(j.name, jp.name) AS grade_name,
            COALESCE(j.min_salary, jp.min_salary) AS grade_min,
            COALESCE(j.max_salary, jp.max_salary) AS grade_max
     FROM employees e LEFT JOIN job_grades j ON j.id = e.job_grade_id
     LEFT JOIN positions p ON p.id = e.position_id LEFT JOIN departments d ON d.id = e.department_id
     LEFT JOIN job_grades jp ON jp.id = p.job_grade_id
     WHERE e.employment_status IN ('ACTIVE','PROBATION','ON_LEAVE','SUSPENDED')
     ORDER BY e.employee_number"
);

$empOptions = array_map(fn($e) => [
    'value' => $e['id'],
    'label' => $e['employee_number'] . ' Ã¢â‚¬â€ ' . $e['first_name'] . ' ' . $e['last_name'] . ' (' . money($e['basic_salary']) . ')',
    'selected' => $prefillEmpId === (int)$e['id'],
    'data' => 'data-salary="' . e($e['basic_salary']) . '" data-min="' . e($e['grade_min'] ?? '') . '" data-max="' . e($e['grade_max'] ?? '') . '" data-grade="' . e($e['grade_name'] ?? '') . '"',
], $employees);
$deptOptions = array_map(fn($d) => ['value' => $d['id'], 'label' => $d['name']], $departments);
$scopeOptions = [
    ['value' => 'all', 'label' => 'All active employees'],
    ['value' => 'department', 'label' => 'Specific department'],
    ['value' => 'departments', 'label' => 'Multiple departments'],
    ['value' => 'positions', 'label' => 'Multiple positions'],
    ['value' => 'selected', 'label' => 'Selected employees'],
];

$modeActions = btn('Single', '/salary/adjustments.php?mode=single', $mode === 'single' ? 'primary' : 'outline-secondary', 'sm')
    . btn('Bulk', '/salary/adjustments.php?mode=bulk', $mode === 'bulk' ? 'primary' : 'outline-secondary', 'sm');

layout_header('Salary Adjustments', 'Single and bulk salary changes Ã¢â‚¬â€ validated against grade bands');
page_header('Salary Adjustments', 'Salary changes must stay within the employee\'s grade band.', $modeActions);
?>
<form method="get" class="card card-body shadow-sm mb-3 no-print">
    <input type="hidden" name="mode" value="<?= e($mode) ?>">
    <div class="row g-2 align-items-end">
        <div class="col-md-4"><label class="form-label small text-muted mb-1">Search History</label><input type="text" name="history_search" class="form-control" value="<?= e($historySearch) ?>" placeholder="Employee or number"></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Effective From</label><input type="date" name="history_start" class="form-control" value="<?= e($historyStart) ?>"></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Effective Through</label><input type="date" name="history_end" class="form-control" value="<?= e($historyEnd) ?>"></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Rows</label><select name="per_page" class="form-select"><?php foreach ([5, 10, 25, 50, 100] as $size): ?><option value="<?= $size ?>" <?= $historyState['per_page'] === $size ? 'selected' : '' ?>><?= $size ?></option><?php endforeach; ?><option value="all" <?= $historyState['per_page'] === 0 ? 'selected' : '' ?>>All</option></select></div>
        <div class="col-auto"><button type="submit" class="btn btn-primary">Apply Filters</button><a href="<?= e(app_url('/salary/adjustments.php?mode=' . $mode)) ?>" class="btn btn-outline-secondary">Clear</a></div>
    </div>
</form>
<div class="mb-3 no-print"><?= render_report_print_buttons(report_print_href('all'), report_export_href('csv')) ?></div>

<?php if ($mode === 'single'): ?>
    <?php form_section('Single Salary Adjustment'); ?>
        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="form_mode" value="single">
            <div class="row g-2">
                <div class="col-md-5"><?php form_group('Employee', form_select('employee_id', $empOptions, 'Select employeeÃ¢â‚¬Â¦'), true); ?></div>
                <div class="col-md-3"><?php form_group('New Salary (UGX)', form_money_input('new_salary', '', true, 'e.g. 2,000,000'), true); ?></div>
                <div class="col-md-4"><?php form_group('Effective Date', form_input('effective_date', today_date(), 'date')); ?></div>
                <div class="col-12"><?php form_group('Reason', form_input('reason', '', 'text', false, 'e.g. Annual increment, promotion, performance review')); ?></div>
            </div>
            <div class="form-text mb-2" id="band-hint"></div>
            <?= btn_submit('Apply Adjustment', 'primary', '', 'check2-circle') ?>
        </form>
    <?php card_end(); ?>
<?php else: ?>
    <?php form_section('Bulk Salary Adjustment'); ?>
        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="form_mode" value="bulk">
            <div class="row g-2">
                <div class="col-md-3"><?php form_group('Scope', form_select('scope', $scopeOptions, '')); ?></div>
                <div class="col-md-3" id="dept-select" style="display:none;"><?php form_group('Department', form_select('department_id', $deptOptions, 'SelectÃ¢â‚¬Â¦')); ?></div>
<div class="col-md-3" id="depts-select" style="display:none;"><label class="form-label small text-muted mb-1">Departments</label><select name="department_ids[]" class="form-select" multiple size="4"><?php foreach ($deptOptions as $opt): ?><option value="<?= e($opt['value']) ?>"><?= e($opt['label']) ?></option><?php endforeach; ?></select><div class="form-text">Ctrl/Cmd-click to select multiple.</div></div>
                <div class="col-md-3" id="positions-select" style="display:none;"><label class="form-label small text-muted mb-1">Positions</label><select name="position_ids[]" class="form-select" multiple size="4"><?php foreach ($adjustmentPositions as $position): ?><option value="<?= (int) $position['id'] ?>"><?= e($position['title']) ?></option><?php endforeach; ?></select><div class="form-text">Ctrl/Cmd-click to select multiple.</div></div>
                <div class="col-md-3"><?php form_group('Percentage Change (%)', form_input('multiplier', '', 'number', false, 'e.g. 10 for +10%', 'step="0.1"'), false, 'Use 10 for +10%, -5 for Ã¢Ë†â€™5%. Leave blank to use fixed salary.'); ?></div>
                <div class="col-md-3"><?php form_group('OR Fixed New Salary (UGX)', form_money_input('fixed_new', '', false, 'e.g. 1,500,000'), false, 'If set, applies the same value to all selected employees (within each grade band).'); ?></div>
                <div class="col-md-3"><?php form_group('Effective Date', form_input('effective_date', today_date(), 'date')); ?></div>
                <div class="col-12"><?php form_group('Reason', form_input('reason', '', 'text', false, 'e.g. Annual salary review 2026')); ?></div>
            </div>
            <div class="alert alert-info py-2 small"><i class="bi bi-shield-check"></i> Employees whose new salary would fall outside their grade band are <strong>skipped</strong> and reported.</div>
            <div class="mb-3" id="emp-select" style="display:none;">
                <label class="form-label small fw-semibold">Select Employees</label>
                <input type="search" class="form-control form-control-sm mb-2" id="salary-employee-search" placeholder="Search employee, number, department, position or grade"><div class="border rounded p-2" style="max-height: 240px; overflow-y: auto;">
                    <?php foreach ($employees as $e): ?>
                        <div class="form-check py-1 salary-employee-option">
                            <input class="form-check-input" type="checkbox" name="selected_ids[]" value="<?= (int)$e['id'] ?>" id="emp_<?= (int)$e['id'] ?>">
                            <label class="form-check-label small" for="emp_<?= (int)$e['id'] ?>">
                                <?= e($e['employee_number'] . ' Ã¢â‚¬â€ ' . $e['first_name'] . ' ' . $e['last_name'] . ' (' . money($e['basic_salary']) . ')') ?>
                                <span class="text-muted">
                                    <?= $e['grade_name']
                                        ? e($e['grade_name'] . ': ' . money($e['grade_min']) . ' Ã¢â‚¬â€œ ' . money($e['grade_max']))
                                        : 'No configured grade; salary changes will be skipped' ?>
                                </span>
                            </label>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?= btn_submit('Apply Bulk Adjustment', 'primary', '', 'check2-circle') ?><script>
(function(){const input=document.getElementById('salary-employee-search');if(!input)return;const rows=[...document.querySelectorAll('.salary-employee-option')];input.addEventListener('input',function(){const q=input.value.toLowerCase().trim();rows.forEach(row=>row.classList.toggle('d-none',q!==''&&!row.textContent.toLowerCase().includes(q)))})})();
</script>
        </form>
    <?php card_end(); ?>
    <script>
    document.querySelector('select[name="scope"]').addEventListener('change', function() {
        document.getElementById('dept-select').style.display = (this.value === 'department') ? '' : 'none';
        document.getElementById('depts-select').style.display = (this.value === 'departments') ? '' : 'none';
        document.getElementById('positions-select').style.display = (this.value === 'positions') ? '' : 'none';
        document.getElementById('emp-select').style.display = (this.value === 'selected') ? '' : 'none';
    });
    document.querySelector('select[name="scope"]').dispatchEvent(new Event('change'));
    </script>
<?php endif; ?>

<script>
// Show the selected employee's grade band and prefill the current salary
var empSel = document.querySelector('select[name="employee_id"]');
var bandHint = document.getElementById('band-hint');
function updateBand() {
    if (!empSel || !bandHint) return;
    if (!empSel.value) { bandHint.textContent = ''; return; }
    var d = empSel.options[empSel.selectedIndex].dataset;
    if (d.min && d.max) {
        bandHint.textContent = 'Grade ' + (d.grade || '') + ' band: ' +
            Number(d.min).toLocaleString('en-US') + ' Ã¢â‚¬â€œ ' + Number(d.max).toLocaleString('en-US') + ' UGX' +
            ' Ã‚Â· Current: ' + Number(d.salary || 0).toLocaleString('en-US') + ' UGX';
    } else {
        bandHint.textContent = 'No configured job grade is assigned. Salary changes cannot be saved until a grade is assigned.';
    }
}
if (empSel) empSel.addEventListener('change', updateBand);
updateBand();
</script>

<?php
card_start('Recent Adjustments', '', true);
if (empty($history)):
    empty_state('No adjustments yet', 'Salary changes will appear here.', 'graph-up-arrow');
else:
    table_start(['Date', 'Employee', 'Previous', 'New', 'Change', 'Reason', 'By']);
    foreach ($history as $h):
        $diff = (float)$h['new_salary'] - (float)$h['previous_salary'];
        ?>
        <tr>
            <td class="text-muted small"><?= e(fmt_date($h['effective_date'])) ?></td>
            <td>
                <a href="<?= e(app_url('/employees/profile.php?id=' . (int) $h['employee_id'])) ?>" class="text-decoration-none">
                    <div class="fw-semibold"><?= e($h['first_name'] . ' ' . $h['last_name']) ?></div>
                    <div class="text-muted small"><code><?= e($h['employee_number']) ?></code></div>
                </a>
            </td>
            <td><?= e(money($h['previous_salary'])) ?></td>
            <td class="fw-semibold"><?= e(money($h['new_salary'])) ?></td>
            <td class="<?= $diff >= 0 ? 'text-success' : 'text-danger' ?> fw-semibold"><?= ($diff >= 0 ? '+' : '') . money($diff) ?></td>
            <td class="text-muted small"><?= e(truncate($h['reason'], 50)) ?></td>
            <td class="text-muted small"><?= e($h['changed_by_name']) ?></td>
        </tr>
        <?php
    endforeach;
    table_end();
    if ($printScope !== 'all') render_report_pagination($historyState);
endif;
card_end();
render_report_auto_print();
layout_footer();