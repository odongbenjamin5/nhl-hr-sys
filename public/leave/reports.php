<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/components.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/../../includes/reporting.php';
require_once __DIR__ . '/../../includes/hr_modules.php';

start_session();
require_login();

$status = trim((string) query('status', ''));
$employeeId = max(0, (int) query('employee_id', 0));
$typeId = max(0, (int) query('leave_type_id', 0));
$departmentId = max(0, (int) query('department_id', 0));
$fromDate = trim((string) query('from_date', ''));
$toDate = trim((string) query('to_date', ''));
$format = trim((string) query('format', ''));
$print = trim((string) query('print', ''));

$employees = db_fetch_all(
    'SELECT id, employee_number, first_name, last_name FROM employees ORDER BY first_name, last_name'
);
$types = db_fetch_all('SELECT id, name FROM leave_types ORDER BY name');
$departments = db_fetch_all('SELECT id, name FROM departments ORDER BY name');

$where = [];
$params = [];
if (in_array($status, ['PENDING', 'APPROVED', 'REJECTED', 'CANCELLED', 'ARCHIVED'], true)) {
    $where[] = 'lr.status = ?';
    $params[] = $status;
}
if ($employeeId > 0) {
    $where[] = 'lr.employee_id = ?';
    $params[] = $employeeId;
}
if ($typeId > 0) {
    $where[] = 'lr.leave_type_id = ?';
    $params[] = $typeId;
}
if ($departmentId > 0) {
    $where[] = 'e.department_id = ?';
    $params[] = $departmentId;
}
if ($fromDate !== '' && is_valid_date($fromDate)) {
    $where[] = 'lr.end_date >= ?';
    $params[] = $fromDate;
} else {
    $fromDate = '';
}
if ($toDate !== '' && is_valid_date($toDate)) {
    $where[] = 'lr.start_date <= ?';
    $params[] = $toDate;
} else {
    $toDate = '';
}
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$joinSql = ' FROM leave_records lr
    JOIN employees e ON e.id = lr.employee_id
    JOIN leave_types lt ON lt.id = lr.leave_type_id';
$total = (int) db_fetch_scalar(
    "SELECT COUNT(*)$joinSql$whereSql",
    $params
);
$state = report_page_state($total);
$limit = report_limit_sql($state, $format, $print);
$rows = db_fetch_all(
    "SELECT lr.*, e.employee_number, e.first_name, e.last_name,
            d.name AS department, lt.name AS leave_type
     $joinSql
     LEFT JOIN departments d ON d.id = e.department_id
     $whereSql
     ORDER BY lr.start_date DESC, lr.id DESC$limit",
    $params
);

$balanceWhere = [];
$balanceParams = [];
if ($employeeId > 0) {
    $balanceWhere[] = 'lb.employee_id = ?';
    $balanceParams[] = $employeeId;
}
if ($typeId > 0) {
    $balanceWhere[] = 'lb.leave_type_id = ?';
    $balanceParams[] = $typeId;
}
if ($departmentId > 0) {
    $balanceWhere[] = 'e.department_id = ?';
    $balanceParams[] = $departmentId;
}
$balanceWhereSql = $balanceWhere ? ' WHERE ' . implode(' AND ', $balanceWhere) : '';
$balances = db_fetch_all(
    "SELECT lb.*, e.employee_number, e.first_name, e.last_name, lt.name AS leave_type
     FROM leave_balances lb
     JOIN employees e ON e.id = lb.employee_id
     JOIN leave_types lt ON lt.id = lb.leave_type_id
     $balanceWhereSql
     ORDER BY lb.balance_year DESC, e.first_name, e.last_name",
    $balanceParams
);
$onLeave = db_fetch_all(
    "SELECT lr.*, e.employee_number, e.first_name, e.last_name, lt.name AS leave_type
     FROM leave_records lr
     JOIN employees e ON e.id = lr.employee_id
     JOIN leave_types lt ON lt.id = lr.leave_type_id
     WHERE lr.status = 'APPROVED' AND CURDATE() BETWEEN lr.start_date AND lr.end_date
       AND (? = 0 OR lr.employee_id = ?)
       AND (? = 0 OR lr.leave_type_id = ?)
       AND (? = 0 OR e.department_id = ?)
     ORDER BY lr.end_date",
    [$employeeId, $employeeId, $typeId, $typeId, $departmentId, $departmentId]
);

$filterDescriptions = [];
if (in_array($status, ['PENDING', 'APPROVED', 'REJECTED', 'CANCELLED', 'ARCHIVED'], true)) {
    $filterDescriptions[] = 'Status: ' . humanize_enum($status);
}
foreach ([
    [$employeeId, $employees, 'Employee', static fn(array $item): string => $item['employee_number'] . ' - ' . $item['first_name'] . ' ' . $item['last_name']],
    [$typeId, $types, 'Leave type', static fn(array $item): string => $item['name']],
    [$departmentId, $departments, 'Department', static fn(array $item): string => $item['name']],
] as [$selectedId, $options, $label, $formatOption]) {
    if ($selectedId <= 0) continue;
    foreach ($options as $option) {
        if ((int) $option['id'] === $selectedId) {
            $filterDescriptions[] = $label . ': ' . $formatOption($option);
            break;
        }
    }
}
if ($fromDate !== '') $filterDescriptions[] = 'From: ' . $fromDate;
if ($toDate !== '') $filterDescriptions[] = 'To: ' . $toDate;

if ($format === 'xlsx') {
    $excel = [];
    foreach ($rows as $row) {
        $excel[] = [
            csv_safe_text($row['employee_number'] . ' ' . $row['first_name'] . ' ' . $row['last_name']),
            csv_safe_text($row['department'] ?? ''),
            csv_safe_text($row['leave_type']),
            $row['start_date'],
            $row['end_date'],
            $row['days_requested'],
            $row['status'],
        ];
    }
    hr_export_excel(
        ['Employee', 'Department', 'Type', 'Start', 'End', 'Days', 'Status'],
        $excel,
        'Leave Report',
        'leave_report'
    );
}

layout_header('Leave Reports', 'Filtered leave records');
render_report_header('Leave Report', $filterDescriptions);
page_header(
    'Leave Reports',
    '',
    btn('Back', '/leave/index.php', 'outline-secondary', 'sm', 'arrow-left')
);
?>
<form method="get" class="card card-body mb-3 no-print">
  <div class="row g-2">
    <div class="col-md-2">
      <select name="status" class="form-select">
        <option value="">All statuses</option>
        <?php foreach (['PENDING', 'APPROVED', 'REJECTED', 'CANCELLED', 'ARCHIVED'] as $option): ?>
          <option value="<?= e($option) ?>" <?= $status === $option ? 'selected' : '' ?>><?= e(humanize_enum($option)) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-3">
      <select name="employee_id" class="form-select">
        <option value="">All employees</option>
        <?php foreach ($employees as $employee): ?>
          <option value="<?= (int) $employee['id'] ?>" <?= $employeeId === (int) $employee['id'] ? 'selected' : '' ?>>
            <?= e($employee['employee_number'] . ' - ' . $employee['first_name'] . ' ' . $employee['last_name']) ?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-2">
      <select name="leave_type_id" class="form-select">
        <option value="">All leave types</option>
        <?php foreach ($types as $type): ?>
          <option value="<?= (int) $type['id'] ?>" <?= $typeId === (int) $type['id'] ? 'selected' : '' ?>><?= e($type['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-2">
      <select name="department_id" class="form-select">
        <option value="">All departments</option>
        <?php foreach ($departments as $department): ?>
          <option value="<?= (int) $department['id'] ?>" <?= $departmentId === (int) $department['id'] ? 'selected' : '' ?>><?= e($department['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-3">
      <select name="per_page" class="form-select">
        <?php foreach ([5, 10, 25, 50, 100] as $size): ?>
          <option value="<?= $size ?>" <?= $state['per_page'] === $size ? 'selected' : '' ?>><?= $size ?></option>
        <?php endforeach; ?>
        <option value="all" <?= $state['per_page'] === 0 ? 'selected' : '' ?>>All</option>
      </select>
    </div>
    <div class="col-md-3"><label class="form-label">From date</label><input name="from_date" type="date" class="form-control" value="<?= e($fromDate) ?>"></div>
    <div class="col-md-3"><label class="form-label">To date</label><input name="to_date" type="date" class="form-control" value="<?= e($toDate) ?>"></div>
    <div class="col-md-6 d-flex align-items-end gap-2">
      <button class="btn btn-primary">Apply</button>
      <a class="btn btn-outline-secondary" href="<?= e(report_clear_preferences_href()) ?>">Clear</a>
    </div>
  </div>
</form>
<div class="mb-3 no-print"><?= render_report_print_buttons(report_print_href('all'), report_export_href('xlsx'), false, 'Export Excel') ?></div>
<?php card_start('Leave Report (' . num($total) . ' records)', '', true); ?>
<?php if (!$rows): empty_state('No leave records match these filters.', '', 'calendar2-check'); else: ?>
  <?php table_start(['Employee', 'Department', 'Type', 'Dates', 'Days', 'Status']); foreach ($rows as $row): ?>
    <tr>
      <td><?= e($row['employee_number'] . ' ' . $row['first_name'] . ' ' . $row['last_name']) ?></td>
      <td><?= e($row['department'] ?? '—') ?></td>
      <td><?= e($row['leave_type']) ?></td>
      <td><?= fmt_date($row['start_date']) ?> – <?= fmt_date($row['end_date']) ?></td>
      <td><?= num($row['days_requested']) ?></td>
      <td><?= humanize_enum($row['status']) ?></td>
    </tr>
  <?php endforeach; table_end(); ?>
<?php endif; ?>
<?php if ($print !== 'all') render_report_pagination($state); card_end(); ?>
<?php card_start('Current Balances', '', true); ?>
<?php if (!$balances): empty_state('No leave balances match these filters.', '', 'calendar2-check'); else: ?>
  <?php table_start(['Employee', 'Type', 'Year', 'Remaining']); foreach ($balances as $balance): ?>
    <tr>
      <td><?= e($balance['employee_number'] . ' ' . $balance['first_name'] . ' ' . $balance['last_name']) ?></td>
      <td><?= e($balance['leave_type']) ?></td>
      <td><?= (int) $balance['balance_year'] ?></td>
      <td><?= num($balance['remaining_days']) ?></td>
    </tr>
  <?php endforeach; table_end(); ?>
<?php endif; ?>
<?php card_end(); ?>
<?php card_start('Employees Currently on Leave', '', true); ?>
<?php if (!$onLeave): empty_state('No employees are currently on leave.', '', 'calendar2-check'); else: ?>
  <?php table_start(['Employee', 'Type', 'Dates']); foreach ($onLeave as $row): ?>
    <tr>
      <td><?= e($row['employee_number'] . ' ' . $row['first_name'] . ' ' . $row['last_name']) ?></td>
      <td><?= e($row['leave_type']) ?></td>
      <td><?= fmt_date($row['start_date']) ?> – <?= fmt_date($row['end_date']) ?></td>
    </tr>
  <?php endforeach; table_end(); ?>
<?php endif; ?>
<?php card_end(); render_report_auto_print(); layout_footer(); ?>
