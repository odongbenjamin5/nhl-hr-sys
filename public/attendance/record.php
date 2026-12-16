<?php
/**
 * Manual attendance recording.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/components.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/../../includes/reporting.php';
require_once __DIR__ . '/../../includes/attendance.php';

start_session();
require_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) redirect_with_error('/attendance/record.php', 'Invalid session token.');
    $employeeIds = post('employee_ids', []);
    $specificEmployeeIds = post('specific_employee_ids', []);
    $departmentIds = post('department_ids', []);
    if (!is_array($employeeIds) || !is_array($specificEmployeeIds) || !is_array($departmentIds)) {
        redirect_with_error('/attendance/record.php', 'Invalid employee or department selection.');
    }
    $attendance = [
        'attendance_date' => post('attendance_date', ''),
        'check_in' => post('check_in', ''),
        'check_out' => post('check_out', ''),
        'shift' => post('shift', 'DEFAULT'),
        'status' => post('status', ''),
        'remarks' => post('remarks', ''),
        'branch' => post('branch', ''),
        'late_minutes' => post('late_minutes', 0),
        'overtime_minutes' => post('overtime_minutes', 0),
    ];
    foreach ($attendance as $field => $value) {
        if (!is_scalar($value)) {
            redirect_with_error('/attendance/record.php', 'Invalid attendance field: ' . $field . '.');
        }
        $attendance[$field] = (string) $value;
    }
    try {
        $summary = attendance_record_bulk(
            $employeeIds,
            $specificEmployeeIds,
            $departmentIds,
            post('all_employees') === '1',
            $attendance,
            current_user_id()
        );
        $_SESSION['attendance_bulk_results'] = $summary;
        $recorded = count($summary['recorded']);
        $skipped = count($summary['skipped']);
        $failed = count($summary['failed']);
        if ($recorded > 0) {
            set_flash('success', "Attendance recorded for $recorded employee(s).");
        }
        if ($skipped > 0 || $failed > 0) {
            set_flash(
                $recorded > 0 ? 'warning' : 'error',
                "$skipped employee(s) skipped and $failed employee(s) failed. See the one-time results below."
            );
        }
        if ($recorded === 0 && $skipped === 0 && $failed === 0) {
            set_flash('error', 'No employees were selected for attendance.');
        }
        redirect('/attendance/record.php');
    } catch (Throwable $ex) {
        error_log('Bulk attendance record failed: ' . $ex->getMessage());
        redirect_with_error('/attendance/record.php', 'Attendance could not be recorded. No partial transaction was committed.');
    }
}

$employees = db_fetch_all(
    "SELECT e.id, e.employee_number, e.first_name, e.last_name, e.department_id,
            d.name AS department_name
     FROM employees e
     LEFT JOIN departments d ON d.id = e.department_id
     WHERE e.employment_status IN ('ACTIVE','PROBATION','ON_LEAVE')
     ORDER BY e.employee_number"
);
$departments = db_fetch_all('SELECT id, name FROM departments WHERE is_active = 1 ORDER BY name');
$bulkResults = $_SESSION['attendance_bulk_results'] ?? null;
unset($_SESSION['attendance_bulk_results']);

$search = trim((string) query('search', ''));
$date = trim((string) query('attendance_date', ''));
$where = [];
$params = [];
if ($search !== '') {
    $where[] = "(e.employee_number LIKE ? OR e.first_name LIKE ? OR e.last_name LIKE ?)";
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like);
}
if ($date !== '' && is_valid_date($date)) {
    $where[] = 'ar.attendance_date = ?';
    $params[] = $date;
}
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$totalRows = (int) db_fetch_scalar(
    "SELECT COUNT(*) FROM attendance_records ar
     JOIN employees e ON e.id = ar.employee_id$whereSql",
    $params
);
$state = report_page_state($totalRows);
$limit = report_limit_sql($state);
$records = db_fetch_all(
    "SELECT ar.*, e.employee_number, e.first_name, e.last_name
     FROM attendance_records ar
     JOIN employees e ON e.id = ar.employee_id
     $whereSql
     ORDER BY ar.attendance_date DESC, ar.updated_at DESC
     $limit",
    $params
);

layout_header('Record Attendance', 'Manual attendance entry');
page_header('Record Attendance', 'Record the same attendance details for active employees across the organization',
    btn('Attendance Dashboard', '/attendance/index.php', 'outline-secondary', 'sm', 'calendar-check'));
?>
<?php if (is_array($bulkResults)): ?>
    <div class="card shadow-sm mb-3">
        <div class="card-header fw-semibold">Bulk Attendance Results</div>
        <div class="card-body">
            <?php
            $resultCount = count($bulkResults['recorded']) + count($bulkResults['skipped']) + count($bulkResults['failed']);
            ?>
            <p class="mb-3">
                <span class="text-success fw-semibold"><?= count($bulkResults['recorded']) ?> recorded</span>,
                <span class="text-warning-emphasis fw-semibold"><?= count($bulkResults['skipped']) ?> skipped</span>,
                <span class="text-danger fw-semibold"><?= count($bulkResults['failed']) ?> failed</span>
                from <?= $resultCount ?> result(s).
            </p>
            <?php if ($resultCount > 0): ?>
                <div class="table-responsive">
                    <?php table_start(['Result', 'Employee', 'Reason']); ?>
                        <?php foreach (['recorded' => 'Recorded', 'skipped' => 'Skipped', 'failed' => 'Failed'] as $group => $label): ?>
                            <?php foreach ($bulkResults[$group] as $entry): ?>
                                <tr>
                                    <td><?= badge($label, $group === 'recorded' ? 'success' : ($group === 'failed' ? 'danger' : 'warning')) ?></td>
                                    <td>
                                        <?= e($entry['employee_name'] ?: 'Selection') ?>
                                        <?php if (!empty($entry['employee_number'])): ?>
                                            <div class="small text-muted"><code><?= e($entry['employee_number']) ?></code></div>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= e($entry['reason']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endforeach; ?>
                    <?php table_end(); ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>
<div class="row g-3">
    <div class="col-lg-6">
        <?php form_section('Record Attendance'); ?>
            <form method="post" id="attendance-bulk-form">
                <?= csrf_field() ?>
                <fieldset class="mb-3">
                    <legend class="form-label small fw-semibold">Employee Selection</legend>
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="checkbox" name="all_employees" value="1" id="attendance-all-employees">
                        <label class="form-check-label fw-semibold" for="attendance-all-employees">
                            All Employees <span class="text-muted fw-normal">(all active employees)</span>
                        </label>
                    </div>
                    <div class="border rounded p-2 mb-3">
                        <label for="department-search" class="form-label small text-muted mb-1">Select by department</label>
                        <input id="department-search" class="form-control form-control-sm mb-2" type="search" placeholder="Search departments">
                        <div id="department-list" class="row g-1">
                            <?php foreach ($departments as $department): ?>
                                <div class="col-sm-6 department-option" data-search="<?= e(strtolower($department['name'])) ?>">
                                    <div class="form-check">
                                        <input class="form-check-input attendance-department" type="checkbox"
                                               name="department_ids[]" value="<?= (int) $department['id'] ?>"
                                               id="attendance-department-<?= (int) $department['id'] ?>">
                                        <label class="form-check-label small" for="attendance-department-<?= (int) $department['id'] ?>">
                                            <?= e($department['name']) ?>
                                        </label>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                            <?php if (!$departments): ?>
                                <div class="col-12 small text-muted">No active departments. Select employees individually.</div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-2">
                        <div>
                            <label for="employee-search" class="form-label small text-muted mb-1">Search employees</label>
                            <input id="employee-search" class="form-control form-control-sm" type="search"
                                   placeholder="Name or employee number">
                        </div>
                        <div class="btn-group btn-group-sm">
                            <button type="button" class="btn btn-outline-secondary" id="select-visible-employees">Select visible</button>
                            <button type="button" class="btn btn-outline-secondary" id="clear-employee-selection">Deselect all</button>
                        </div>
                    </div>
                    <div id="employee-list" class="border rounded p-2" style="max-height: 280px; overflow-y: auto;">
                        <?php foreach ($employees as $employee): ?>
                            <?php
                            $employeeName = trim($employee['first_name'] . ' ' . $employee['last_name']);
                            $searchText = strtolower($employee['employee_number'] . ' ' . $employeeName);
                            ?>
                            <div class="form-check py-1 attendance-employee-option"
                                 data-search="<?= e($searchText) ?>"
                                 data-department-id="<?= (int) ($employee['department_id'] ?? 0) ?>">
                                <input class="form-check-input attendance-employee" type="checkbox"
                                       value="<?= (int) $employee['id'] ?>"
                                       id="attendance-employee-<?= (int) $employee['id'] ?>"
                                       data-department-id="<?= (int) ($employee['department_id'] ?? 0) ?>">
                                <label class="form-check-label small" for="attendance-employee-<?= (int) $employee['id'] ?>">
                                    <?= e($employee['employee_number'] . ' — ' . $employeeName) ?>
                                    <span class="text-muted"><?= e($employee['department_name'] ?: 'No department') ?></span>
                                </label>
                            </div>
                        <?php endforeach; ?>
                        <?php if (!$employees): ?>
                            <div class="small text-muted">No active employees are available for attendance.</div>
                        <?php endif; ?>
                    </div>
                    <div class="small mt-2">
                        <span id="attendance-selected-count" class="fw-semibold">0 employees selected</span>
                        <span class="text-muted" id="attendance-selected-summary"></span>
                    </div>
                    <div class="small text-muted mt-1" id="attendance-department-summary">No departments selected</div>
                    <div id="attendance-generated-selection"></div>
                </fieldset>
                <?php form_group('Attendance Date', form_input('attendance_date', today_date(), 'date', true), true); ?>
                <div class="row g-2">
                    <div class="col-6"><?php form_group('Check In', form_input('check_in', '', 'time')); ?></div>
                    <div class="col-6"><?php form_group('Check Out', form_input('check_out', '', 'time')); ?></div>
                </div>
                <?php form_group('Shift', form_select('shift', [
                    ['value' => 'DEFAULT', 'label' => 'Default'],
                    ['value' => 'DAY', 'label' => 'Day'],
                    ['value' => 'NIGHT', 'label' => 'Night'],
                ])); ?>
                <?php form_group('Status', form_select('status', array_map(
                    fn($s) => ['value' => $s, 'label' => humanize_enum($s)],
                    attendance_statuses()
                ), 'Select status'), true); ?>
                <div class="row g-2">
                    <div class="col-6"><?php form_group('Late Minutes', form_input('late_minutes', '0', 'number', false, '', 'min="0"')); ?></div>
                    <div class="col-6"><?php form_group('Overtime Minutes', form_input('overtime_minutes', '0', 'number', false, '', 'min="0"')); ?></div>
                </div>
                <?php form_group('Branch', form_input('branch', '', 'text')); ?>
                <?php form_group('Remarks', form_textarea('remarks', '')); ?>
                <?= btn_submit('Record Attendance for Selected Employees', 'primary', '', 'check-circle') ?>
            </form>
        <?php card_end(); ?>
    </div>
    <div class="col-lg-6">
        <?php card_start('Attendance Records', '', true); ?>
            <form method="get" class="row g-2 mb-3">
                <div class="col-md-6"><input type="text" name="search" class="form-control" value="<?= e($search) ?>" placeholder="Employee name or number"></div>
                <div class="col-md-3"><input type="date" name="attendance_date" class="form-control" value="<?= e($date) ?>"></div>
                <div class="col-md-3"><button type="submit" class="btn btn-primary w-100">Apply Filters</button></div>
            </form>
            <?php if (empty($records)): ?>
                <?php empty_state('No attendance records', 'Adjust filters or record attendance.', 'calendar-check'); ?>
            <?php else: ?>
                <?php table_start(['Date', 'Employee', 'Check In', 'Check Out', 'Status', 'Source']); ?>
                    <?php foreach ($records as $record): ?>
                        <tr>
                            <td><?= e(fmt_date($record['attendance_date'])) ?></td>
                            <td>
                                <div class="fw-semibold"><?= e($record['first_name'] . ' ' . $record['last_name']) ?></div>
                                <div class="text-muted small"><code><?= e($record['employee_number']) ?></code></div>
                            </td>
                            <td><?= e($record['check_in'] ?: '—') ?></td>
                            <td><?= e($record['check_out'] ?: '—') ?></td>
                            <td><?= badge(humanize_enum($record['status']), $record['status'] === 'ABSENT' ? 'danger' : 'primary') ?></td>
                            <td><?= e(humanize_enum($record['source'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php table_end(); ?>
                <?php render_report_pagination($state); ?>
            <?php endif; ?>
        <?php card_end(); ?>
    </div>
</div>
<script>
(() => {
    const form = document.getElementById('attendance-bulk-form');
    const allEmployees = document.getElementById('attendance-all-employees');
    const departmentInputs = Array.from(document.querySelectorAll('.attendance-department'));
    const employeeInputs = Array.from(document.querySelectorAll('.attendance-employee'));
    const employeeOptions = Array.from(document.querySelectorAll('.attendance-employee-option'));
    const selectedCount = document.getElementById('attendance-selected-count');
    const selectedSummary = document.getElementById('attendance-selected-summary');
    const departmentSummary = document.getElementById('attendance-department-summary');
    const generatedSelection = document.getElementById('attendance-generated-selection');

    const selectedDepartments = () => new Set(
        departmentInputs.filter(input => input.checked).map(input => input.value)
    );
    const updateSummary = () => {
        const selected = employeeInputs.filter(input => input.checked);
        const departmentNames = departmentInputs
            .filter(input => input.checked)
            .map(input => input.nextElementSibling.textContent.trim());
        selectedCount.textContent = `${selected.length} employee${selected.length === 1 ? '' : 's'} selected`;
        const names = selected.slice(0, 8).map(input =>
            input.nextElementSibling.textContent.trim().split(' — ').slice(1).join(' — ')
        );
        selectedSummary.textContent = names.length
            ? ` — ${names.join(', ')}${selected.length > names.length ? ` and ${selected.length - names.length} more` : ''}`
            : '';
        departmentSummary.textContent = departmentNames.length
            ? `Departments: ${departmentNames.join(', ')}`
            : 'No departments selected';
    };

    departmentInputs.forEach(input => input.addEventListener('change', () => {
        const departmentId = input.value;
        employeeInputs.forEach(employee => {
            if (employee.dataset.departmentId !== departmentId) return;
            employee.checked = input.checked || (allEmployees.checked && !input.checked);
        });
        updateSummary();
    }));

    allEmployees.addEventListener('change', () => {
        const departments = selectedDepartments();
        employeeInputs.forEach(employee => {
            employee.checked = allEmployees.checked
                || departments.has(employee.dataset.departmentId);
        });
        updateSummary();
    });

    employeeInputs.forEach(input => input.addEventListener('change', () => {
        if (!input.checked) allEmployees.checked = false;
        updateSummary();
    }));

    document.getElementById('select-visible-employees').addEventListener('click', () => {
        employeeOptions.forEach(option => {
            if (option.hidden) return;
            option.querySelector('.attendance-employee').checked = true;
        });
        updateSummary();
    });

    document.getElementById('clear-employee-selection').addEventListener('click', () => {
        allEmployees.checked = false;
        departmentInputs.forEach(input => { input.checked = false; });
        employeeInputs.forEach(input => { input.checked = false; });
        updateSummary();
    });

    document.getElementById('employee-search').addEventListener('input', event => {
        const search = event.target.value.trim().toLocaleLowerCase();
        employeeOptions.forEach(option => {
            option.hidden = !option.dataset.search.includes(search);
        });
    });

    document.getElementById('department-search').addEventListener('input', event => {
        const search = event.target.value.trim().toLocaleLowerCase();
        document.querySelectorAll('.department-option').forEach(option => {
            option.hidden = !option.dataset.search.includes(search);
        });
    });

    form.addEventListener('submit', () => {
        generatedSelection.replaceChildren();
        const departments = selectedDepartments();
        employeeInputs.filter(input => input.checked).forEach(employee => {
            const employeeId = document.createElement('input');
            employeeId.type = 'hidden';
            employeeId.name = 'employee_ids[]';
            employeeId.value = employee.value;
            generatedSelection.appendChild(employeeId);

            if (!allEmployees.checked && !departments.has(employee.dataset.departmentId)) {
                const specificId = document.createElement('input');
                specificId.type = 'hidden';
                specificId.name = 'specific_employee_ids[]';
                specificId.value = employee.value;
                generatedSelection.appendChild(specificId);
            }
        });
    });

    updateSummary();
})();
</script>
<?php layout_footer(); ?>
