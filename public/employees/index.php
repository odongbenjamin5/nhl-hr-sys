<?php

/**
 * All Employees - searchable, filterable list (Bootstrap 5).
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

// Filters
$search   = trim(query('search', ''));
$deptId   = (int) query('department_id', 0);
$positionId = (int) query('position_id', 0);
$status   = query('status', '');
$contractType = query('contract_type', '');
$periodId = (int) query('period_id', 0);
$paymentStatus = query('payment_status', '');
$printScope = query('print', '');
$perPageValue = trim((string) query('per_page', '20'));
$perPage = $perPageValue === 'all' ? 0 : max(5, min(100, (int) $perPageValue));
$page     = max(1, (int) query('page', 1));

if (!in_array($paymentStatus, ['', 'PAID', 'UNPAID'], true)) $paymentStatus = '';
if ($paymentStatus !== '' && $periodId < 1) {
    redirect_with_error('/employees/index.php', 'Select a payroll period to filter by payment status.');
}

// Build WHERE
$where = [];
$params = [];
if ($search !== '') {
    $where[] = "(e.employee_number LIKE ? OR e.first_name LIKE ? OR e.last_name LIKE ? OR e.national_id LIKE ? OR e.phone LIKE ? OR e.email LIKE ?)";
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like, $like, $like);
}
if ($deptId > 0) {
    $where[] = "e.department_id = ?";
    $params[] = $deptId;
}
if ($positionId > 0) {
    $where[] = "e.position_id = ?";
    $params[] = $positionId;
}
if ($status !== '') {
    $where[] = "e.employment_status = ?";
    $params[] = $status;
}
if ($contractType !== '') {
    $where[] = "e.contract_type = ?";
    $params[] = $contractType;
}
$payrollJoin = '';
$joinParams = [];
if ($periodId > 0) {
    $payrollJoin = 'JOIN payroll_entries pe ON pe.employee_id = e.id AND pe.payroll_period_id = ?';
    $joinParams[] = $periodId;
}
if ($paymentStatus === 'PAID') {
    $where[] = "pe.status = 'PAID'";
}
if ($paymentStatus === 'UNPAID') {
    $where[] = "pe.status <> 'PAID'";
}
$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';
$baseFrom = "FROM employees e
     LEFT JOIN departments d ON d.id = e.department_id
     LEFT JOIN positions p ON p.id = e.position_id
     LEFT JOIN job_grades j ON j.id = e.job_grade_id
     $payrollJoin
     $whereSql";
$queryParams = array_merge($joinParams, $params);

$totalRows = (int) db_fetch_scalar("SELECT COUNT(*) $baseFrom", $queryParams);
$totalPages = $perPage > 0 ? max(1, (int) ceil($totalRows / $perPage)) : 1;
if ($perPage > 0 && $page > $totalPages) $page = $totalPages;
$offset = $perPage > 0 ? ($page - 1) * $perPage : 0;
report_save_clamped_page('page', $page);
$dataLimit = $printScope === 'all' || $perPage === 0 ? '' : " LIMIT $perPage OFFSET $offset";

$rows = db_fetch_all(
    "SELECT e.*, d.name AS department_name, p.title AS position_title, j.name AS grade_name" .
        ($periodId > 0 ? ', pe.status AS payment_status' : ', NULL AS payment_status') . "
     $baseFrom
     ORDER BY e.employee_number ASC
     $dataLimit",
    $queryParams
);

$departments = db_fetch_all("SELECT id, name FROM departments WHERE is_active = 1 ORDER BY name");
$positions = db_fetch_all("SELECT id, title FROM positions WHERE is_active = 1 ORDER BY title");
$periods = db_fetch_all("SELECT id, month, year FROM payroll_periods ORDER BY year DESC, month DESC");
$activeFilters = [];
if ($search !== '') $activeFilters[] = 'Search: ' . $search;
if ($deptId > 0) {
    $selectedDepartment = array_values(array_filter($departments, fn($d) => (int) $d['id'] === $deptId));
    if ($selectedDepartment) $activeFilters[] = 'Department: ' . $selectedDepartment[0]['name'];
}
if ($positionId > 0) {
    $selectedPosition = array_values(array_filter($positions, fn($p) => (int) $p['id'] === $positionId));
    if ($selectedPosition) $activeFilters[] = 'Position: ' . $selectedPosition[0]['title'];
}
if ($status !== '') $activeFilters[] = 'Employment Status: ' . humanize_enum($status);
if ($contractType !== '') $activeFilters[] = 'Employment Type: ' . humanize_enum($contractType);
if ($periodId > 0) {
    $selectedPeriod = array_values(array_filter($periods, fn($p) => (int) $p['id'] === $periodId));
    if ($selectedPeriod) $activeFilters[] = 'Payroll Period: ' . period_label((int) $selectedPeriod[0]['month'], (int) $selectedPeriod[0]['year']);
}
if ($paymentStatus !== '') $activeFilters[] = 'Payment Status: ' . ($paymentStatus === 'PAID' ? 'Paid' : 'Unpaid');
$printFilters = $activeFilters ?: ['Scope: All employees'];
$printTitle = $paymentStatus !== '' ? 'Payment Acknowledgement Report' : 'Employee Report';

layout_header('Employees', $totalRows . ' employees registered');
render_report_header($printTitle, $printFilters);

$pageActions = btn('Bulk Import', '/employees/bulk-import.php', 'outline-secondary', 'sm', 'cloud-upload-fill')
    . btn('Add Employee', '/employees/create.php', 'primary', 'sm', 'person-plus-fill');
page_header('All Employees', 'HR-managed employee records', $pageActions);
?>

<form method="get" class="card card-body shadow-sm mb-3 no-print">
    <div class="row g-2 align-items-end">
        <div class="col-md-4">
            <label class="form-label small text-muted mb-1">Search</label>
            <input type="text" name="search" class="form-control" placeholder="Name, number, NIN, phone, email..." value="<?= e($search) ?>">
        </div>
        <div class="col-md-2">
            <label class="form-label small text-muted mb-1">Department</label>
            <select name="department_id" class="form-select">
                <option value="">All</option>
                <?php foreach ($departments as $d): ?>
                    <option value="<?= (int)$d['id'] ?>" <?= $deptId === (int)$d['id'] ? 'selected' : '' ?>><?= e($d['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2">
            <label class="form-label small text-muted mb-1">Position</label>
            <select name="position_id" class="form-select">
                <option value="">All</option>
                <?php foreach ($positions as $p): ?>
                    <option value="<?= (int)$p['id'] ?>" <?= $positionId === (int)$p['id'] ? 'selected' : '' ?>><?= e($p['title']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2">
            <label class="form-label small text-muted mb-1">Status</label>
            <select name="status" class="form-select">
                <option value="">All</option>
                <?php foreach (['ACTIVE', 'PROBATION', 'ON_LEAVE', 'SUSPENDED', 'RESIGNED', 'TERMINATED', 'RETIRED'] as $s): ?>
                    <option value="<?= e($s) ?>" <?= $status === $s ? 'selected' : '' ?>><?= e(humanize_enum($s)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2">
            <label class="form-label small text-muted mb-1">Contract</label>
            <select name="contract_type" class="form-select">
                <option value="">All</option>
                <?php foreach (['PERMANENT', 'CONTRACT', 'PROBATION', 'INTERN', 'CONSULTANT'] as $c): ?>
                    <option value="<?= e($c) ?>" <?= $contractType === $c ? 'selected' : '' ?>><?= e(humanize_enum($c)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2">
            <label class="form-label small text-muted mb-1">Payroll Period</label>
            <select name="period_id" class="form-select">
                <option value="">All periods</option>
                <?php foreach ($periods as $p): ?>
                    <option value="<?= (int)$p['id'] ?>" <?= $periodId === (int)$p['id'] ? 'selected' : '' ?>><?= e(period_label((int)$p['month'], (int)$p['year'])) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2">
            <label class="form-label small text-muted mb-1">Payment Status</label>
            <select name="payment_status" class="form-select" <?= $periodId > 0 ? '' : 'disabled' ?>>
                <option value="">All</option>
                <option value="PAID" <?= $paymentStatus === 'PAID' ? 'selected' : '' ?>>Paid</option>
                <option value="UNPAID" <?= $paymentStatus === 'UNPAID' ? 'selected' : '' ?>>Unpaid</option>
            </select>
            <?php if ($periodId < 1): ?><div class="form-text">Choose a period first.</div><?php endif; ?>
        </div>
        <div class="col-md-2">
            <label class="form-label small text-muted mb-1">Rows per page</label>
            <select name="per_page" class="form-select">
                <?php foreach ([5, 10, 20, 25, 50, 100] as $size): ?>
                    <option value="<?= $size ?>" <?= $perPage === $size ? 'selected' : '' ?>><?= $size ?></option>
                <?php endforeach; ?>
                <option value="all" <?= $perPage === 0 ? 'selected' : '' ?>>All</option>
            </select>
        </div>
        <div class="col-auto">
            <button type="submit" class="btn btn-primary"><i class="bi bi-funnel-fill"></i> Filter</button>
            <a href="<?= e(app_url('/employees/index.php')) ?>" class="btn btn-outline-secondary"><i class="bi bi-arrow-counterclockwise"></i></a>
        </div>
    </div>
</form>

<div class="mb-3 no-print">
    <?= render_report_print_buttons(report_print_href('all')) ?>
    <?php if ($activeFilters): ?><div class="small text-muted mt-2"><?= e(implode(' | ', $activeFilters)) ?></div><?php endif; ?>
</div>

<?php
card_start('', '', true);
if (empty($rows)):
    empty_state('No employees found', 'Try adjusting filters or add a new employee.', 'people');
else:
    $employeeHeaders = [
        'Employee',
        ['label' => 'Number', 'class' => 'd-none d-md-table-cell'],
        'Department',
        ['label' => 'Position', 'class' => 'd-none d-md-table-cell'],
        ['label' => 'Employed', 'class' => 'd-none d-md-table-cell'],
        ['label' => 'Salary', 'class' => 'd-none d-md-table-cell'],
        'Status',
    ];
    if ($periodId > 0) $employeeHeaders[] = ['label' => 'Payment Status', 'class' => 'd-none d-md-table-cell'];
    if ($printScope !== 'all') $employeeHeaders[] = ['label' => 'Actions', 'class' => 'text-end'];
    table_start($employeeHeaders, true, 'employee-directory-table');
    foreach ($rows as $e):
        $name = $e['first_name'] . ' ' . $e['last_name'];
        $inits = initials($name);
?>
        <tr>
            <td data-label="Employee" class="employee-primary-cell">
                <a href="<?= e(app_url('/employees/profile.php?id=' . (int) $e['id'])) ?>" class="text-decoration-none d-flex align-items-center gap-2">
                    <?= emp_photo($e['photograph'], $inits) ?>
                    <div>
                        <div class="fw-semibold"><?= e($name) ?></div>
                        <div class="text-muted small"><?= e($e['email'] ?: '—') ?></div>
                    </div>
                </a>
            </td>
            <td class="d-none d-md-table-cell"><code><?= e($e['employee_number']) ?></code></td>
            <td data-label="Department"><?= e($e['department_name'] ?: '—') ?></td>
            <td class="d-none d-md-table-cell"><?= e($e['position_title'] ?: '—') ?></td>
            <td class="d-none d-md-table-cell text-muted small"><?= e(fmt_date($e['employment_date'])) ?></td>
            <td class="d-none d-md-table-cell fw-semibold"><?= e(money($e['basic_salary'])) ?></td>
            <td data-label="Status"><?= status_badge($e['employment_status']) ?></td>
            <?php if ($periodId > 0): ?><td class="d-none d-md-table-cell"><?= e($e['payment_status'] === 'PAID' ? 'Paid' : 'Unpaid') ?></td><?php endif; ?>
            <?php if ($printScope !== 'all'): ?>
                <td class="text-end employee-actions">
                    <a href="<?= e(app_url('/employees/profile.php?id=' . (int) $e['id'])) ?>" class="btn btn-outline-secondary btn-sm" aria-label="View <?= e($name) ?>"><i class="bi bi-eye"></i></a>
                    <a href="<?= e(app_url('/employees/edit.php?id=' . (int) $e['id'])) ?>" class="btn btn-outline-primary btn-sm" aria-label="Edit <?= e($name) ?>"><i class="bi bi-pencil"></i></a>
                </td>
            <?php endif; ?>
        </tr>
    <?php
    endforeach;
    table_end();
    ?>
    <?php if ($printScope !== 'all'): ?><div class="d-flex justify-content-between align-items-center p-3 border-top bg-light small no-print">
            <div class="text-muted"><?= $perPage === 0 ? 'Showing all ' . number_format($totalRows) . ' records' : 'Showing ' . number_format($offset + 1) . '–' . number_format(min($offset + $perPage, $totalRows)) . ' of ' . number_format($totalRows) ?></div>
            <div class="btn-group btn-group-sm">
                <?php if ($page > 1): ?>
                    <a href="?<?= http_build_query(array_merge($_GET, ['page' => $page - 1])) ?>" class="btn btn-outline-secondary">← Prev</a>
                <?php endif; ?>
                <span class="btn btn-light disabled"><?= $page ?> / <?= $totalPages ?></span>
                <?php if ($page < $totalPages): ?>
                    <a href="?<?= http_build_query(array_merge($_GET, ['page' => $page + 1])) ?>" class="btn btn-outline-secondary">Next →</a>
                <?php endif; ?>
            </div>
        </div><?php endif; ?>
<?php
endif;
card_end();
render_report_auto_print();
?>
<?php layout_footer(); ?>