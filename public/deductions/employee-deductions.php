<?php
/**
 * Employee Deductions - assign deductions (single or bulk).
 *
 * When opened with ?employee_id=X (e.g. clicked from an employee profile)
 * the page is LOCKED to that particular employee: the scope selector is
 * hidden and the assignment history below shows only that employee's
 * deductions.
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
$lockedEmployee = null;
if ($prefillEmpId > 0) {
    $lockedEmployee = db_fetch_one(
        "SELECT id, employee_number, first_name, last_name FROM employees WHERE id = ?",
        [$prefillEmpId]
    );
    if (!$lockedEmployee) redirect_with_error('/employees/index.php', 'Employee not found.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'end_assignment') {
    if (!verify_csrf()) redirect_with_error('/deductions/employee-deductions.php', 'Invalid session token.');

    $back = $lockedEmployee ? '/deductions/employee-deductions.php?employee_id=' . $lockedEmployee['id'] : '/deductions/employee-deductions.php';
    $assignmentIdValue = post('assignment_id', '');
    $endDateValue = post('end_date', '');
    if (!is_scalar($assignmentIdValue) || !is_scalar($endDateValue)) {
        redirect_with_error($back, 'Choose a valid assignment end date.');
    }
    $assignmentIdText = trim((string) $assignmentIdValue);
    $assignmentId = ctype_digit($assignmentIdText) ? (int) $assignmentIdText : 0;
    $endDate = trim((string) $endDateValue);
    if (!$assignmentId || !is_valid_date($endDate)) {
        redirect_with_error($back, 'Choose a valid assignment end date.');
    }

    try {
        db_transaction(function () use ($assignmentId, $endDate, $lockedEmployee): void {
            $assignment = db_fetch_one(
                'SELECT id, employee_id, effective_date FROM employee_deductions WHERE id = ? AND is_active = 1 FOR UPDATE',
                [$assignmentId]
            );
            if (!$assignment || ($lockedEmployee && (int) $assignment['employee_id'] !== (int) $lockedEmployee['id'])) {
                throw new DomainException('The active deduction assignment was not found.');
            }
            if ($endDate < $assignment['effective_date']) {
                throw new DomainException('The end date cannot be before the assignment effective date.');
            }
            db_execute(
                'UPDATE employee_deductions SET is_active = 0, end_date = ? WHERE id = ? AND is_active = 1',
                [$endDate, $assignmentId]
            );
            log_audit('END', 'employee_deduction', (string) $assignmentId, "Ended deduction assignment on $endDate");
        });
    } catch (Throwable $ex) {
        error_log('Deduction assignment end failed: ' . $ex->getMessage());
        redirect_with_error(
            $back,
            $ex instanceof DomainException ? $ex->getMessage() : 'Deduction assignment could not be ended.'
        );
    }
    redirect_with_success($back, 'Deduction assignment ended.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verify_csrf()) {
    $scopeValue = post('scope', 'single');
    $typeIdValue = post('deduction_type_id', '');
    $amountValue = post('amount', '0');
    $percentageValue = post('percentage', '');
    $effectiveDateValue = post('effective_date', '');
    $notesValue = post('notes', '');
    $departmentIdValue = post('department_id', '0');
    $employeeIdValue = post('employee_id', '0');
    if (!is_scalar($scopeValue) || !is_scalar($typeIdValue) || !is_scalar($amountValue)
        || !is_scalar($percentageValue) || !is_scalar($effectiveDateValue)
        || !is_scalar($notesValue) || !is_scalar($departmentIdValue) || !is_scalar($employeeIdValue)) {
        redirect_with_error('/deductions/employee-deductions.php', 'Invalid deduction assignment details.');
    }
    $scope = (string) $scopeValue;
    $typeIdText = trim((string) $typeIdValue);
    $typeId = ctype_digit($typeIdText) ? (int) $typeIdText : 0;
    $type = db_fetch_one(
        "SELECT * FROM deduction_types
         WHERE id = ? AND is_active = 1 AND code NOT IN ('PAYE', 'NSSF-EMP')",
        [$typeId]
    );
    $back = $lockedEmployee ? '/deductions/employee-deductions.php?employee_id=' . $lockedEmployee['id'] : '/deductions/employee-deductions.php';
    if (!$type) redirect_with_error($back, 'Invalid deduction type.');
    if ($type['code'] === 'DISCIPLINARY') {
        redirect_with_error($back, 'Disciplinary deductions must be created by approving a disciplinary action.');
    }

    // When locked to an employee, only that employee is ever affected
    if ($lockedEmployee) {
        $scope = 'single';
        $_POST['employee_id'] = $lockedEmployee['id'];
    }

    $amount = parse_money((string) $amountValue);
    $percentageText = trim((string) $percentageValue);
    $percentage = 0.0;
    if ($type['calculation_method'] === 'PERCENTAGE') {
        $amount = 0; // amount recalculated at payroll time
        if ($type['is_statutory'] || $type['category'] === 'STATUTORY') {
            $parsedRate = $percentageText === ''
                ? parse_whole_percentage_rate((string) $type['default_percentage'])
                : parse_whole_percentage_rate($percentageText);
            if ($parsedRate === null) {
                redirect_with_error($back, 'Statutory percentage deductions require a whole-number rate from 0 to 100.');
            }
            $percentage = $parsedRate;
        } else {
            if ($percentageText !== '' && (!is_numeric($percentageText)
                || (float) $percentageText < 0 || (float) $percentageText > 100)) {
                redirect_with_error($back, 'Enter a percentage rate between 0 and 100.');
            }
            $percentage = $percentageText === '' || (float) $percentageText <= 0
                ? (float) $type['default_percentage']
                : (float) $percentageText;
        }
    } else {
        if ($amount <= 0) $amount = (float)$type['default_amount'];
        $percentage = 0;
    }
    $effectiveDate = trim((string) $effectiveDateValue) ?: today_date();
    $notes = trim((string) $notesValue);
    $departmentIdText = trim((string) $departmentIdValue);
    $deptId = ctype_digit($departmentIdText) ? (int) $departmentIdText : 0;
    $employeeIdText = trim((string) $employeeIdValue);
    $employeeId = ctype_digit($employeeIdText) ? (int) $employeeIdText : 0;
    $selected = post('selected_ids', []);
    if (!is_valid_date($effectiveDate)) redirect_with_error($back, 'Enter a valid effective date.');
    if (!is_array($selected)) $selected = [];
    foreach ($selected as $selectedId) {
        if (!is_scalar($selectedId) || !ctype_digit((string) $selectedId)) {
            redirect_with_error($back, 'Invalid employee selection.');
        }
    }

    // Determine target employees
    if ($scope === 'department' && $deptId > 0) {
        $emps = db_fetch_all("SELECT id FROM employees WHERE department_id = ? AND employment_status IN ('ACTIVE','PROBATION','ON_LEAVE')", [$deptId]);
    } elseif ($scope === 'all') {
        $emps = db_fetch_all("SELECT id FROM employees WHERE employment_status IN ('ACTIVE','PROBATION','ON_LEAVE')");
    } elseif ($scope === 'selected' && !empty($selected)) {
        $ids = array_map('intval', $selected);
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $emps = db_fetch_all("SELECT id FROM employees WHERE id IN ($ph)", $ids);
    } else {
        $empId = $employeeId;
        if (!$empId) redirect_with_error($back, 'Select an employee.');
        $emps = [['id' => $empId]];
    }

    if (!$emps) redirect_with_error($back, 'No employees matched the selected scope.');

    try {
        $count = db_transaction(function () use ($emps, $typeId, $amount, $percentage, $effectiveDate, $notes, $type): int {
            $employeeIds = array_values(array_unique(array_map(static fn(array $employee): int => (int) $employee['id'], $emps)));
            sort($employeeIds, SORT_NUMERIC);
            $placeholders = implode(',', array_fill(0, count($employeeIds), '?'));
            $lockedEmployees = db_fetch_all(
                "SELECT id FROM employees WHERE id IN ($placeholders) ORDER BY id FOR UPDATE",
                $employeeIds
            );
            if (count($lockedEmployees) !== count($employeeIds)) {
                throw new DomainException('One or more selected employees no longer exist.');
            }

            foreach ($employeeIds as $employeeId) {
                if (db_fetch_scalar(
                    'SELECT id FROM employee_deductions
                     WHERE employee_id = ? AND deduction_type_id = ?
                       AND (is_active = 1 OR (end_date IS NOT NULL AND end_date >= ?))
                     LIMIT 1',
                    [$employeeId, $typeId, $effectiveDate]
                ) !== null) {
                    throw new DomainException("Employee #$employeeId has an overlapping deduction assignment of this type. End it and choose a start date after its end date.");
                }
                db_insert(
                    "INSERT INTO employee_deductions (employee_id, deduction_type_id, amount, percentage, effective_date, is_active, notes, created_by_user_id)
                     VALUES (?, ?, ?, ?, ?, 1, ?, ?)",
                    [$employeeId, $typeId, $amount, $percentage, $effectiveDate, $notes, current_user_id()]
                );
            }
            $count = count($employeeIds);
            log_audit('ASSIGN', 'employee_deduction', null, "Assigned deduction type {$type['code']} to $count employee(s)");
            return $count;
        });
    } catch (Throwable $ex) {
        error_log('Deduction assignment failed: ' . $ex->getMessage());
        redirect_with_error(
            $back,
            $ex instanceof DomainException ? $ex->getMessage() : 'Deduction assignment failed. No employees were changed.'
        );
    }
    redirect_with_success($back, "Deduction assigned to $count employee(s).");
}

$types = db_fetch_all(
    "SELECT id, name, code, calculation_method, default_amount, default_percentage,
            is_statutory, category
     FROM deduction_types
     WHERE is_active = 1 AND code NOT IN ('PAYE', 'NSSF-EMP')
     ORDER BY name"
);
$departments = db_fetch_all("SELECT id, name FROM departments WHERE is_active = 1 ORDER BY name");
$employees = db_fetch_all("SELECT id, employee_number, first_name, last_name FROM employees WHERE employment_status IN ('ACTIVE','PROBATION','ON_LEAVE') ORDER BY employee_number");

// Assignment list: scoped to the locked employee when opened from a profile
$search = trim((string) query('search', ''));
$filterTypeId = (int) query('deduction_type_id', 0);
$status = query('status', '');
$format = query('format', '');
$printScope = query('print', '');
if (!in_array($status, ['', 'active', 'ended'], true)) $status = '';
$where = [];
$params = [];
if ($lockedEmployee) {
    $where[] = 'ed.employee_id = ?';
    $params[] = (int) $lockedEmployee['id'];
}
if ($search !== '') {
    $where[] = '(e.employee_number LIKE ? OR e.first_name LIKE ? OR e.last_name LIKE ? OR dt.name LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like);
}
if ($filterTypeId > 0) {
    $where[] = 'ed.deduction_type_id = ?';
    $params[] = $filterTypeId;
}
if ($status === 'active') $where[] = 'ed.is_active = 1';
if ($status === 'ended') $where[] = 'ed.is_active = 0';
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$totalRows = (int) db_fetch_scalar(
    "SELECT COUNT(*) FROM employee_deductions ed
     JOIN employees e ON e.id = ed.employee_id
     JOIN deduction_types dt ON dt.id = ed.deduction_type_id$whereSql",
    $params
);
$state = report_page_state($totalRows);
$limit = report_limit_sql($state, $format, $printScope);
$assignments = db_fetch_all(
    "SELECT ed.*, e.employee_number, e.first_name, e.last_name,
            dt.name AS type_name, dt.code AS type_code, dt.calculation_method, dt.is_statutory, dt.category,
            da.reason AS disciplinary_reason, da.status AS disciplinary_status
     FROM employee_deductions ed
     JOIN employees e ON e.id = ed.employee_id
     JOIN deduction_types dt ON dt.id = ed.deduction_type_id
     LEFT JOIN disciplinary_actions da ON da.id = ed.source_disciplinary_action_id
     $whereSql
     ORDER BY ed.created_at DESC, ed.id DESC$limit",
    $params
);

if ($format === 'csv') {
    header('Content-Type:text/csv;charset=utf-8');
    header('Content-Disposition:attachment;filename="nhl_employee_deduction_report_' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['Employee #', 'Employee', 'Deduction', 'Method', 'Amount / Rate', 'Effective', 'End', 'Status'], ',', '"', '\\');
    foreach ($assignments as $a) {
        $isStatutoryRate = $a['is_statutory'] || $a['category'] === 'STATUTORY';
        $value = $a['calculation_method'] === 'PERCENTAGE'
            ? ($isStatutoryRate
                ? (parse_whole_percentage_rate((string) $a['percentage']) === null ? 'Invalid rate' : (string) (int) $a['percentage']) . '%'
                : $a['percentage'] . '%')
            : $a['amount'];
        fputcsv($out, [
            csv_safe_text($a['employee_number']), csv_safe_text($a['first_name'] . ' ' . $a['last_name']),
            csv_safe_text($a['type_name']), csv_safe_text($a['calculation_method']),
            $value, $a['effective_date'], $a['end_date'], $a['is_active'] ? 'Active' : 'Ended',
        ], ',', '"', '\\');
    }
    fclose($out);
    exit;
}

// Active monthly total for the scoped employee
$empTotal = 0;
foreach ($assignments as $a) {
    if ($a['is_active'] && $a['calculation_method'] === 'FIXED') $empTotal += (float) $a['amount'];
}

$empOptions = array_map(fn($e) => [
    'value' => $e['id'],
    'label' => $e['employee_number'] . ' — ' . $e['first_name'] . ' ' . $e['last_name'],
    'selected' => $prefillEmpId === (int)$e['id'],
], $employees);
$deptOptions = array_map(fn($d) => ['value' => $d['id'], 'label' => $d['name']], $departments);
$assignableTypes = array_values(array_filter($types, static fn(array $type): bool => $type['code'] !== 'DISCIPLINARY'));
$typeOptions = array_map(fn($t) => [
    'value' => $t['id'],
    'label' => $t['name'] . ' (' . $t['code'] . ')',
    'data' => 'data-method="' . e($t['calculation_method']) . '" data-default="' . e($t['default_amount']) . '" data-pct="' . e(
        (($t['is_statutory'] || $t['category'] === 'STATUTORY')
            && parse_whole_percentage_rate((string) $t['default_percentage']) === null)
            ? ''
            : $t['default_percentage']
    ) . '" data-statutory="' . (($t['is_statutory'] || $t['category'] === 'STATUTORY') ? '1' : '0') . '"',
], $assignableTypes);
$scopeOptions = [
    ['value' => 'single', 'label' => 'Single employee'],
    ['value' => 'all', 'label' => 'All active employees'],
    ['value' => 'department', 'label' => 'Specific department'],
    ['value' => 'selected', 'label' => 'Selected employees'],
];

layout_header('Employee Deductions', ($lockedEmployee ? $lockedEmployee['employee_number'] . ' — ' : '') . $totalRows . ' assignment(s)');
render_report_header('Employee Deduction Report', array_values(report_filters_active([
    'search' => 'Search',
    'deduction_type_id' => 'Deduction type',
    'status' => 'Status',
])));
page_header('Employee Deductions', $lockedEmployee
    ? 'Deductions for this particular employee only'
    : 'Assign a deduction to one employee, a department, or many at once.',
    btn('Manage Types', '/deductions/types.php', 'outline-secondary', 'sm', 'tags'));
?>
<form method="get" class="card card-body shadow-sm mb-3 no-print">
    <?php if ($lockedEmployee): ?><input type="hidden" name="employee_id" value="<?= (int) $lockedEmployee['id'] ?>"><?php endif; ?>
    <div class="row g-2 align-items-end">
        <div class="col-md-4"><label class="form-label small text-muted mb-1">Search</label><input type="text" name="search" class="form-control" value="<?= e($search) ?>" placeholder="Employee or deduction"></div>
        <div class="col-md-3"><label class="form-label small text-muted mb-1">Deduction Type</label><select name="deduction_type_id" class="form-select"><option value="">All</option><?php foreach ($types as $t): ?><option value="<?= (int) $t['id'] ?>" <?= $filterTypeId === (int) $t['id'] ? 'selected' : '' ?>><?= e($t['name']) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Status</label><select name="status" class="form-select"><option value="">All</option><option value="active" <?= $status === 'active' ? 'selected' : '' ?>>Active</option><option value="ended" <?= $status === 'ended' ? 'selected' : '' ?>>Ended</option></select></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Rows</label><select name="per_page" class="form-select"><?php foreach ([5, 10, 25, 50, 100] as $size): ?><option value="<?= $size ?>" <?= $state['per_page'] === $size ? 'selected' : '' ?>><?= $size ?></option><?php endforeach; ?><option value="all" <?= $state['per_page'] === 0 ? 'selected' : '' ?>>All</option></select></div>
        <div class="col-auto"><button type="submit" class="btn btn-primary">Apply Filters</button><a href="<?= e(app_url('/deductions/employee-deductions.php' . ($lockedEmployee ? '?employee_id=' . (int) $lockedEmployee['id'] : ''))) ?>" class="btn btn-outline-secondary">Clear</a></div>
    </div>
</form>
<div class="mb-3 no-print"><?= render_report_print_buttons(report_print_href('all'), report_export_href('csv')) ?></div>
<?php if ($lockedEmployee): ?>
    <div class="alert alert-primary d-flex align-items-center justify-content-between flex-wrap gap-2">
        <div class="fw-semibold">
            <i class="bi bi-person-check-fill"></i>
            Assigning for: <?= e($lockedEmployee['first_name'] . ' ' . $lockedEmployee['last_name']) ?>
            <code><?= e($lockedEmployee['employee_number']) ?></code>
            — this page is scoped to this employee only.
        </div>
        <?= btn('Clear scope', '/deductions/employee-deductions.php', 'outline-secondary', 'sm', 'x-circle') ?>
    </div>
<?php endif; ?>
<?php form_section($lockedEmployee ? 'Assign Deduction to ' . e($lockedEmployee['first_name'] . ' ' . $lockedEmployee['last_name']) : 'Assign Deduction'); ?>
    <form method="post">
        <?= csrf_field() ?>
        <?php if ($lockedEmployee): ?>
            <input type="hidden" name="scope" value="single">
            <input type="hidden" name="employee_id" value="<?= (int) $lockedEmployee['id'] ?>">
        <?php endif; ?>
        <div class="row g-2">
            <?php if (!$lockedEmployee): ?>
                <div class="col-md-3"><?php form_group('Scope', form_select('scope', $scopeOptions)); ?></div>
            <?php endif; ?>
            <div class="col-md-4" id="emp-single"<?php if ($lockedEmployee) echo ' style="display:none;"'; ?>><?php form_group('Employee', form_select('employee_id', $empOptions, 'Select…')); ?></div>
            <div class="col-md-4" id="dept-pick" style="display:none;"><?php form_group('Department', form_select('department_id', $deptOptions, 'Select…')); ?></div>
            <div class="col-md-3"><?php form_group('Deduction Type', form_select('deduction_type_id', $typeOptions, 'Select…'), true); ?></div>
            <div class="col-md-3" id="amt-group"><?php form_group('Amount (UGX)', form_money_input('amount', '', false, 'e.g. 100,000', 'id="amount"')); ?></div>
            <div class="col-md-3" id="pct-group" style="display:none;"><?php form_group('Percentage (%)', form_input('percentage', '', 'number', false, 'e.g. 5', 'step="0.01" min="0" max="100" id="pct"')); ?></div>
            <div class="col-md-3"><?php form_group('Effective Date', form_input('effective_date', today_date(), 'date')); ?></div>
            <div class="col-12"><?php form_group('Notes', form_input('notes', '', 'text', false, 'e.g. Loan recovery schedule')); ?></div>
        </div>
        <div class="mb-3" id="emp-multi" style="display:none;">
            <label class="form-label small fw-semibold">Select Employees</label>
            <div class="border rounded p-2" style="max-height: 240px; overflow-y: auto;">
                <?php foreach ($employees as $e): ?>
                    <div class="form-check py-1">
                        <input class="form-check-input" type="checkbox" name="selected_ids[]" value="<?= (int)$e['id'] ?>" id="ed_emp_<?= (int)$e['id'] ?>">
                        <label class="form-check-label small" for="ed_emp_<?= (int)$e['id'] ?>">
                            <?= e($e['employee_number'] . ' — ' . $e['first_name'] . ' ' . $e['last_name']) ?>
                        </label>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?= btn_submit('Assign Deduction', 'primary', '', 'credit-card') ?>
    </form>
<?php card_end(); ?>

<script>
document.querySelector('select[name="scope"]').addEventListener('change', function() {
    var v = this.value;
    document.getElementById('emp-single').style.display = (v === 'single') ? '' : 'none';
    document.getElementById('dept-pick').style.display = (v === 'department') ? '' : 'none';
    document.getElementById('emp-multi').style.display = (v === 'selected') ? '' : 'none';
});
document.querySelector('select[name="deduction_type_id"]').addEventListener('change', function() {
    var opt = this.options[this.selectedIndex];
    var method = opt.dataset.method;
    document.getElementById('amt-group').style.display = (method === 'FIXED') ? '' : 'none';
    document.getElementById('pct-group').style.display = (method === 'PERCENTAGE') ? '' : 'none';
    document.getElementById('pct').step = opt.dataset.statutory === '1' ? '1' : '0.01';
    document.getElementById('pct').placeholder = opt.dataset.statutory === '1' ? 'e.g. 5' : 'e.g. 5.00';
    if (method === 'FIXED' && opt.dataset.default) document.getElementById('amount').value = Number(opt.dataset.default).toLocaleString('en-US');
    if (method === 'PERCENTAGE') document.getElementById('pct').value = opt.dataset.pct || '';
});
</script>

<?php
card_start(($lockedEmployee ? 'Deductions for ' . e($lockedEmployee['first_name'] . ' ' . $lockedEmployee['last_name']) : 'Recent Assignments') .
    ($lockedEmployee && $empTotal > 0 ? ' — active fixed monthly total ' . money($empTotal) : ''), '', true);
if (empty($assignments)):
    empty_state('No assignments yet', $lockedEmployee ? 'This employee has no deductions yet.' : 'Deduction assignments will appear here.', 'credit-card');
else:
    table_start(['Employee', 'Type', 'Method', 'Amount/Rate', 'Effective', 'Status', 'Action']);
    foreach ($assignments as $a):
        $isStatutoryRate = $a['is_statutory'] || $a['category'] === 'STATUTORY';
        $val = $a['calculation_method'] === 'PERCENTAGE'
            ? ($isStatutoryRate
                ? (parse_whole_percentage_rate((string) $a['percentage']) === null ? 'Invalid rate' : (string) (int) $a['percentage'])
                : number_format((float) $a['percentage'], 2)) . '%'
            : (!empty($a['source_disciplinary_action_id']) ? money_precise($a['amount']) : money($a['amount']));
        ?>
        <tr>
            <td>
                <a href="<?= e(app_url('/employees/profile.php?id=' . (int) $a['employee_id'])) ?>" class="text-decoration-none">
                    <div class="fw-semibold"><?= e($a['first_name'] . ' ' . $a['last_name']) ?></div>
                    <div class="text-muted small"><code><?= e($a['employee_number']) ?></code></div>
                </a>
            </td>
            <td>
                <?= e($a['type_name']) ?>
                <span class="text-muted small">(<?= e($a['type_code']) ?>)</span>
                <?php if (!empty($a['source_disciplinary_action_id'])): ?>
                    <div class="small text-muted">
                        Disciplinary action #<?= (int) $a['source_disciplinary_action_id'] ?>:
                        <?= e($a['disciplinary_reason'] ?: '—') ?>
                    </div>
                <?php endif; ?>
            </td>
            <td><?= e(humanize_enum($a['calculation_method'])) ?></td>
            <td class="fw-semibold"><?= e($val) ?></td>
            <td class="text-muted small"><?= e(fmt_date($a['effective_date'])) ?></td>
            <td>
                <?php if (!empty($a['source_disciplinary_action_id'])): ?>
                    <?= badge(humanize_enum($a['disciplinary_status'] ?: 'PENDING'), $a['disciplinary_status'] === 'APPLIED' ? 'success' : 'secondary') ?>
                <?php else: ?>
                    <?= badge($a['is_active'] ? 'Active' : 'Ended', $a['is_active'] ? 'success' : 'secondary') ?>
                <?php endif; ?>
            </td>
            <td>
                <?php if ($a['is_active']): ?>
                    <form method="post" class="d-flex align-items-center gap-1">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="end_assignment">
                        <input type="hidden" name="assignment_id" value="<?= (int) $a['id'] ?>">
                        <input class="form-control form-control-sm" type="date" name="end_date"
                               min="<?= e($a['effective_date']) ?>" value="<?= e(max(today_date(), $a['effective_date'])) ?>" required>
                        <button class="btn btn-sm btn-outline-danger" type="submit">End</button>
                    </form>
                <?php else: ?>
                    <span class="text-muted small"><?= e(fmt_date($a['end_date'] ?? null)) ?></span>
                <?php endif; ?>
            </td>
        </tr>
        <?php
    endforeach;
    table_end();
    if ($printScope !== 'all') render_report_pagination($state);
endif;
card_end();
render_report_auto_print();
layout_footer();
