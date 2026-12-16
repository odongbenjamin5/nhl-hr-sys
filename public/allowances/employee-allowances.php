<?php
/**
 * Employee Allowances - assign allowances to one or many employees.
 *
 * When opened with ?employee_id=X (e.g. clicked from an employee profile)
 * the page is LOCKED to that particular employee: the scope selector is
 * hidden and the assignment history below shows only that employee's
 * allowances.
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
    if (!verify_csrf()) redirect_with_error('/allowances/employee-allowances.php', 'Invalid session token.');

    $back = $lockedEmployee ? '/allowances/employee-allowances.php?employee_id=' . $lockedEmployee['id'] : '/allowances/employee-allowances.php';
    $assignmentId = (int) post('assignment_id');
    $endDate = trim(post('end_date', ''));
    if (!$assignmentId || !is_valid_date($endDate)) {
        redirect_with_error($back, 'Choose a valid assignment end date.');
    }

    try {
        db_transaction(function () use ($assignmentId, $endDate, $lockedEmployee): void {
            $assignment = db_fetch_one(
                'SELECT id, employee_id, effective_date FROM employee_allowances WHERE id = ? AND is_active = 1 FOR UPDATE',
                [$assignmentId]
            );
            if (!$assignment || ($lockedEmployee && (int) $assignment['employee_id'] !== (int) $lockedEmployee['id'])) {
                throw new DomainException('The active allowance assignment was not found.');
            }
            if ($endDate < $assignment['effective_date']) {
                throw new DomainException('The end date cannot be before the assignment effective date.');
            }
            db_execute(
                'UPDATE employee_allowances SET is_active = 0, end_date = ? WHERE id = ? AND is_active = 1',
                [$endDate, $assignmentId]
            );
            log_audit('END', 'employee_allowance', (string) $assignmentId, "Ended allowance assignment on $endDate");
        });
    } catch (Throwable $ex) {
        error_log('Allowance assignment end failed: ' . $ex->getMessage());
        redirect_with_error(
            $back,
            $ex instanceof DomainException ? $ex->getMessage() : 'Allowance assignment could not be ended.'
        );
    }
    redirect_with_success($back, 'Allowance assignment ended.');
}

// Handle assignment
if ($_SERVER['REQUEST_METHOD'] === 'POST' && verify_csrf()) {
    $scope = post('scope', 'single');
    $typeId = (int) post('allowance_type_id');
    $amount = parse_money(post('amount', '0'));
    $effectiveDate = post('effective_date') ?: today_date();
    $notes = trim(post('notes', ''));
    $deptId = (int) post('department_id');
    $selected = post('selected_ids', []);

    // When locked to an employee, only that employee is ever affected
    if ($lockedEmployee) {
        $scope = 'single';
        $_POST['employee_id'] = $lockedEmployee['id'];
    }

    $back = '/allowances/employee-allowances.php' . ($lockedEmployee ? '?employee_id=' . $lockedEmployee['id'] : '');
    if (!$typeId || $amount <= 0 || !is_valid_date($effectiveDate)
        || !db_fetch_one("SELECT id FROM allowance_types WHERE id = ? AND is_active = 1", [$typeId])) {
        redirect_with_error($back, 'Select an active allowance type, positive amount, and valid effective date.');
    }
    if (!is_array($selected)) $selected = [];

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
        // single
        $empId = (int) post('employee_id');
        if (!$empId) redirect_with_error('/allowances/employee-allowances.php', 'Select an employee.');
        $emps = [['id' => $empId]];
    }

    if (!$emps) redirect_with_error($back, 'No employees matched the selected scope.');

    try {
        $count = db_transaction(function () use ($emps, $typeId, $amount, $effectiveDate, $notes): int {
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
                    'SELECT id FROM employee_allowances
                     WHERE employee_id = ? AND allowance_type_id = ?
                       AND (is_active = 1 OR (end_date IS NOT NULL AND end_date >= ?))
                     LIMIT 1',
                    [$employeeId, $typeId, $effectiveDate]
                ) !== null) {
                    throw new DomainException("Employee #$employeeId has an overlapping allowance assignment of this type. End it and choose a start date after its end date.");
                }
                db_insert(
                    "INSERT INTO employee_allowances (employee_id, allowance_type_id, amount, effective_date, is_active, notes, created_by_user_id)
                     VALUES (?, ?, ?, ?, 1, ?, ?)",
                    [$employeeId, $typeId, $amount, $effectiveDate, $notes, current_user_id()]
                );
            }
            $count = count($employeeIds);
            log_audit('ASSIGN', 'employee_allowance', null, "Assigned allowance type $typeId to $count employee(s) — amount " . money($amount));
            return $count;
        });
    } catch (Throwable $ex) {
        error_log('Allowance assignment failed: ' . $ex->getMessage());
        redirect_with_error(
            $back,
            $ex instanceof DomainException ? $ex->getMessage() : 'Allowance assignment failed. No employees were changed.'
        );
    }
    redirect_with_success($back, "Allowance assigned to $count employee(s).");
}

$types = db_fetch_all("SELECT id, name, code, default_amount FROM allowance_types WHERE is_active = 1 ORDER BY name");
$departments = db_fetch_all("SELECT id, name FROM departments WHERE is_active = 1 ORDER BY name");
$employees = db_fetch_all("SELECT id, employee_number, first_name, last_name FROM employees WHERE employment_status IN ('ACTIVE','PROBATION','ON_LEAVE') ORDER BY employee_number");

// Assignment list: scoped to the locked employee when opened from a profile
$search = trim((string) query('search', ''));
$filterTypeId = (int) query('allowance_type_id', 0);
$status = query('status', '');
$format = query('format', '');
$printScope = query('print', '');
if (!in_array($status, ['', 'active', 'ended'], true)) $status = '';
$where = [];
$params = [];
if ($lockedEmployee) {
    $where[] = 'ea.employee_id = ?';
    $params[] = (int) $lockedEmployee['id'];
}
if ($search !== '') {
    $where[] = '(e.employee_number LIKE ? OR e.first_name LIKE ? OR e.last_name LIKE ? OR at.name LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like);
}
if ($filterTypeId > 0) {
    $where[] = 'ea.allowance_type_id = ?';
    $params[] = $filterTypeId;
}
if ($status === 'active') $where[] = 'ea.is_active = 1';
if ($status === 'ended') $where[] = 'ea.is_active = 0';
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$totalRows = (int) db_fetch_scalar(
    "SELECT COUNT(*) FROM employee_allowances ea
     JOIN employees e ON e.id = ea.employee_id
     JOIN allowance_types at ON at.id = ea.allowance_type_id$whereSql",
    $params
);
$state = report_page_state($totalRows);
$limit = report_limit_sql($state, $format, $printScope);
$assignments = db_fetch_all(
    "SELECT ea.*, e.employee_number, e.first_name, e.last_name, at.name AS type_name, at.code AS type_code
     FROM employee_allowances ea
     JOIN employees e ON e.id = ea.employee_id
     JOIN allowance_types at ON at.id = ea.allowance_type_id
     $whereSql
     ORDER BY ea.created_at DESC, ea.id DESC$limit",
    $params
);

if ($format === 'csv') {
    header('Content-Type:text/csv;charset=utf-8');
    header('Content-Disposition:attachment;filename="nhl_employee_allowance_report_' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['Employee #', 'Employee', 'Allowance', 'Amount', 'Effective', 'End', 'Status'], ',', '"', '\\');
    foreach ($assignments as $a) {
        fputcsv($out, [
            csv_safe_text($a['employee_number']), csv_safe_text($a['first_name'] . ' ' . $a['last_name']),
            csv_safe_text($a['type_name']), $a['amount'], $a['effective_date'], $a['end_date'],
            $a['is_active'] ? 'Active' : 'Ended',
        ], ',', '"', '\\');
    }
    fclose($out);
    exit;
}

// Per-employee monthly total (helps HR confirm the totals for this employee)
$empTotal = 0;
foreach ($assignments as $a) {
    if ($a['is_active']) $empTotal += (float) $a['amount'];
}

$empOptions = array_map(fn($e) => [
    'value' => $e['id'],
    'label' => $e['employee_number'] . ' — ' . $e['first_name'] . ' ' . $e['last_name'],
    'selected' => $prefillEmpId === (int)$e['id'],
], $employees);
$deptOptions = array_map(fn($d) => ['value' => $d['id'], 'label' => $d['name']], $departments);
$typeOptions = array_map(fn($t) => [
    'value' => $t['id'],
    'label' => $t['name'] . ' (' . $t['code'] . ')',
    'data' => 'data-default="' . e($t['default_amount']) . '"',
], $types);
$scopeOptions = [
    ['value' => 'single', 'label' => 'Single employee'],
    ['value' => 'all', 'label' => 'All active employees'],
    ['value' => 'department', 'label' => 'Specific department'],
    ['value' => 'selected', 'label' => 'Selected employees'],
];

layout_header('Employee Allowances', ($lockedEmployee ? $lockedEmployee['employee_number'] . ' — ' : '') . $totalRows . ' assignment(s)');
render_report_header('Employee Allowance Report', array_values(report_filters_active([
    'search' => 'Search',
    'allowance_type_id' => 'Allowance type',
    'status' => 'Status',
])));
page_header('Employee Allowances', $lockedEmployee
    ? 'Allowances for this particular employee only'
    : 'Assign an allowance to one employee, a department, or many at once.',
    btn('Manage Types', '/allowances/types.php', 'outline-secondary', 'sm', 'tags'));
?>
<form method="get" class="card card-body shadow-sm mb-3 no-print">
    <?php if ($lockedEmployee): ?><input type="hidden" name="employee_id" value="<?= (int) $lockedEmployee['id'] ?>"><?php endif; ?>
    <div class="row g-2 align-items-end">
        <div class="col-md-4"><label class="form-label small text-muted mb-1">Search</label><input type="text" name="search" class="form-control" value="<?= e($search) ?>" placeholder="Employee or allowance"></div>
        <div class="col-md-3"><label class="form-label small text-muted mb-1">Allowance Type</label><select name="allowance_type_id" class="form-select"><option value="">All</option><?php foreach ($types as $t): ?><option value="<?= (int) $t['id'] ?>" <?= $filterTypeId === (int) $t['id'] ? 'selected' : '' ?>><?= e($t['name']) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Status</label><select name="status" class="form-select"><option value="">All</option><option value="active" <?= $status === 'active' ? 'selected' : '' ?>>Active</option><option value="ended" <?= $status === 'ended' ? 'selected' : '' ?>>Ended</option></select></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Rows</label><select name="per_page" class="form-select"><?php foreach ([5, 10, 25, 50, 100] as $size): ?><option value="<?= $size ?>" <?= $state['per_page'] === $size ? 'selected' : '' ?>><?= $size ?></option><?php endforeach; ?><option value="all" <?= $state['per_page'] === 0 ? 'selected' : '' ?>>All</option></select></div>
        <div class="col-auto"><button type="submit" class="btn btn-primary">Apply Filters</button><a href="<?= e(app_url('/allowances/employee-allowances.php' . ($lockedEmployee ? '?employee_id=' . (int) $lockedEmployee['id'] : ''))) ?>" class="btn btn-outline-secondary">Clear</a></div>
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
        <?= btn('Clear scope', '/allowances/employee-allowances.php', 'outline-secondary', 'sm', 'x-circle') ?>
    </div>
<?php endif; ?>
<?php form_section($lockedEmployee ? 'Assign Allowance to ' . e($lockedEmployee['first_name'] . ' ' . $lockedEmployee['last_name']) : 'Assign Allowance'); ?>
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
            <div class="col-md-3"><?php form_group('Allowance Type', form_select('allowance_type_id', $typeOptions, 'Select…'), true); ?></div>
            <div class="col-md-3"><?php form_group('Amount (UGX)', form_money_input('amount', '', true, 'e.g. 150,000', 'id="amount"'), true); ?></div>
            <div class="col-md-3"><?php form_group('Effective Date', form_input('effective_date', today_date(), 'date')); ?></div>
            <div class="col-12"><?php form_group('Notes', form_input('notes', '', 'text', false, 'e.g. Approved by HR Manager')); ?></div>
        </div>
        <div class="mb-3" id="emp-multi" style="display:none;">
            <label class="form-label small fw-semibold">Select Employees</label>
            <div class="border rounded p-2" style="max-height: 240px; overflow-y: auto;">
                <?php foreach ($employees as $e): ?>
                    <div class="form-check py-1">
                        <input class="form-check-input" type="checkbox" name="selected_ids[]" value="<?= (int)$e['id'] ?>" id="ea_emp_<?= (int)$e['id'] ?>">
                        <label class="form-check-label small" for="ea_emp_<?= (int)$e['id'] ?>">
                            <?= e($e['employee_number'] . ' — ' . $e['first_name'] . ' ' . $e['last_name']) ?>
                        </label>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?= btn_submit('Assign Allowance', 'primary', '', 'cash-stack') ?>
    </form>
<?php card_end(); ?>

<script>
document.querySelector('select[name="scope"]').addEventListener('change', function() {
    var v = this.value;
    document.getElementById('emp-single').style.display = (v === 'single') ? '' : 'none';
    document.getElementById('dept-pick').style.display = (v === 'department') ? '' : 'none';
    document.getElementById('emp-multi').style.display = (v === 'selected') ? '' : 'none';
});
document.querySelector('select[name="allowance_type_id"]').addEventListener('change', function() {
    var def = this.options[this.selectedIndex].dataset.default;
    var amount = document.getElementById('amount');
    if (def && amount && !amount.value) amount.value = Number(def).toLocaleString('en-US');
});
</script>

<?php
card_start(($lockedEmployee ? 'Allowances for ' . e($lockedEmployee['first_name'] . ' ' . $lockedEmployee['last_name']) : 'Recent Assignments') .
    ($lockedEmployee && $empTotal > 0 ? ' — active monthly total ' . money($empTotal) : ''), '', true);
if (empty($assignments)):
    empty_state('No assignments yet', $lockedEmployee ? 'This employee has no allowances yet.' : 'Allowance assignments will appear here.', 'cash-stack');
else:
    table_start(['Employee', 'Type', 'Amount', 'Effective', 'Status', 'Action']);
    foreach ($assignments as $a): ?>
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
            </td>
            <td class="fw-semibold"><?= e(money($a['amount'])) ?></td>
            <td class="text-muted small"><?= e(fmt_date($a['effective_date'])) ?></td>
            <td><?= badge($a['is_active'] ? 'Active' : 'Ended', $a['is_active'] ? 'success' : 'secondary') ?></td>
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
