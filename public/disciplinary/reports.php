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
hr_require_disciplinary_access();

$statusOptions = db_fetch_all('SELECT status_code, label FROM disciplinary_case_statuses ORDER BY sort_order, label');
$statusLabels = array_column($statusOptions, 'label', 'status_code');
$allowedStatuses = array_keys($statusLabels);
$status = trim((string) query('status', ''));
if (!in_array($status, $allowedStatuses, true)) $status = '';
$search = trim((string) query('search', ''));
$employeeId = max(0, (int) query('employee_id', 0));
$categoryId = max(0, (int) query('category_id', 0));
$departmentId = max(0, (int) query('department_id', 0));
$fromDate = trim((string) query('from_date', ''));
$toDate = trim((string) query('to_date', ''));
$format = trim((string) query('format', ''));
$print = trim((string) query('print', ''));

$employees = db_fetch_all(
    'SELECT id, employee_number, first_name, last_name FROM employees ORDER BY first_name, last_name'
);
$categories = db_fetch_all('SELECT id, name FROM disciplinary_categories ORDER BY name');
$departments = db_fetch_all('SELECT id, name FROM departments ORDER BY name');

$where = [];
$params = [];
if ($status !== '') {
    $where[] = 'dc.status = ?';
    $params[] = $status;
}
if ($search !== '') {
    $where[] = '(dc.case_reference LIKE ? OR dc.incident_description LIKE ?
        OR e.employee_number LIKE ? OR e.first_name LIKE ? OR e.last_name LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like, $like);
}
if ($employeeId > 0) {
    $where[] = 'dc.employee_id = ?';
    $params[] = $employeeId;
}
if ($categoryId > 0) {
    $where[] = 'dc.category_id = ?';
    $params[] = $categoryId;
}
if ($departmentId > 0) {
    $where[] = 'e.department_id = ?';
    $params[] = $departmentId;
}
if ($fromDate !== '' && is_valid_date($fromDate)) {
    $where[] = 'dc.incident_date >= ?';
    $params[] = $fromDate;
} else {
    $fromDate = '';
}
if ($toDate !== '' && is_valid_date($toDate)) {
    $where[] = 'dc.incident_date <= ?';
    $params[] = $toDate;
} else {
    $toDate = '';
}
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$joinSql = ' FROM disciplinary_cases dc JOIN employees e ON e.id = dc.employee_id';
$total = (int) db_fetch_scalar("SELECT COUNT(*)$joinSql$whereSql", $params);
$state = report_page_state($total);
$limit = report_limit_sql($state, $format, $print);
$rows = db_fetch_all(
    "SELECT dc.*, e.employee_number, e.first_name, e.last_name,
            d.name AS department, c.name AS category
     $joinSql
     LEFT JOIN departments d ON d.id = e.department_id
     JOIN disciplinary_categories c ON c.id = dc.category_id
     $whereSql
     ORDER BY dc.incident_date DESC, dc.id DESC$limit",
    $params
);

$filterDescriptions = [];
if ($status !== '') $filterDescriptions[] = 'Status: ' . ($statusLabels[$status] ?? humanize_enum($status));
foreach ([
    [$employeeId, $employees, 'Employee', static fn(array $item): string => $item['employee_number'] . ' - ' . $item['first_name'] . ' ' . $item['last_name']],
    [$categoryId, $categories, 'Category', static fn(array $item): string => $item['name']],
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
if ($search !== '') $filterDescriptions[] = 'Search: ' . $search;
if ($fromDate !== '') $filterDescriptions[] = 'Incident from: ' . $fromDate;
if ($toDate !== '') $filterDescriptions[] = 'Incident to: ' . $toDate;

if ($format === 'xlsx') {
    $excel = [];
    foreach ($rows as $row) {
        $excel[] = [
            csv_safe_text($row['case_reference']),
            csv_safe_text($row['employee_number'] . ' ' . $row['first_name'] . ' ' . $row['last_name']),
            csv_safe_text($row['department'] ?? ''),
            csv_safe_text($row['category']),
            $row['incident_date'],
            $row['status'],
        ];
    }
    hr_export_excel(
        ['Reference', 'Employee', 'Department', 'Category', 'Incident Date', 'Status'],
        $excel,
        'Disciplinary Report',
        'disciplinary_report'
    );
}

layout_header('Disciplinary Reports', 'Confidential report');
render_report_header('Disciplinary Report', $filterDescriptions);
page_header(
    'Disciplinary Reports',
    '',
    btn('Back', '/disciplinary/index.php', 'outline-secondary', 'sm', 'arrow-left')
);
?>
<form method="get" class="card card-body mb-3 no-print">
  <div class="row g-2">
    <div class="col-md-4"><input name="search" class="form-control" value="<?= e($search) ?>" placeholder="Reference, description or employee"></div>
    <div class="col-md-2">
      <select name="status" class="form-select">
        <option value="">All statuses</option>
        <?php foreach ($allowedStatuses as $option): ?>
          <option value="<?= e($option) ?>" <?= $status === $option ? 'selected' : '' ?>><?= e($statusLabels[$option] ?? humanize_enum($option)) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-2">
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
      <select name="category_id" class="form-select">
        <option value="">All categories</option>
        <?php foreach ($categories as $category): ?>
          <option value="<?= (int) $category['id'] ?>" <?= $categoryId === (int) $category['id'] ? 'selected' : '' ?>><?= e($category['name']) ?></option>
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
    <div class="col-md-2"><label class="form-label">Incident from</label><input name="from_date" type="date" class="form-control" value="<?= e($fromDate) ?>"></div>
    <div class="col-md-2"><label class="form-label">Incident to</label><input name="to_date" type="date" class="form-control" value="<?= e($toDate) ?>"></div>
    <div class="col-md-2">
      <select name="per_page" class="form-select">
        <?php foreach ([5, 10, 25, 50, 100] as $size): ?>
          <option value="<?= $size ?>" <?= $state['per_page'] === $size ? 'selected' : '' ?>><?= $size ?></option>
        <?php endforeach; ?>
        <option value="all" <?= $state['per_page'] === 0 ? 'selected' : '' ?>>All</option>
      </select>
    </div>
    <div class="col-md-6 d-flex align-items-end gap-2">
      <button class="btn btn-primary">Apply</button>
      <a class="btn btn-outline-secondary" href="<?= e(report_clear_preferences_href()) ?>">Clear</a>
    </div>
  </div>
</form>
<div class="mb-3 no-print"><?= render_report_print_buttons(report_print_href('all'), report_export_href('xlsx'), true, 'Export Excel') ?></div>
<?php card_start('Disciplinary Report (' . num($total) . ' records)', '', true); ?>
<?php if (!$rows): empty_state('No cases match these filters.', '', 'shield-exclamation'); else: ?>
  <?php table_start(['Reference', 'Employee', 'Department', 'Category', 'Incident', 'Status']); foreach ($rows as $row): ?>
    <tr>
      <td><a href="<?= e(app_url('/disciplinary/view.php?id=' . (int) $row['id'])) ?>"><?= e($row['case_reference']) ?></a></td>
      <td><?= e($row['employee_number'] . ' ' . $row['first_name'] . ' ' . $row['last_name']) ?></td>
      <td><?= e($row['department'] ?? '—') ?></td>
      <td><?= e($row['category']) ?></td>
      <td><?= fmt_date($row['incident_date']) ?></td>
      <td><?= e($statusLabels[$row['status']] ?? humanize_enum($row['status'])) ?></td>
    </tr>
  <?php endforeach; table_end(); ?>
<?php endif; ?>
<?php if ($print !== 'all') render_report_pagination($state); card_end(); render_report_auto_print(); layout_footer(); ?>
