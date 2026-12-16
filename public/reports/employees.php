<?php
/**
 * Employee Reports - filtered, paginated, printable and exportable.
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

$search = trim(query('search', ''));
$deptId = (int) query('department_id', 0);
$positionId = (int) query('position_id', 0);
$gradeId = (int) query('job_grade_id', 0);
$status = query('status', '');
$contractType = query('contract_type', '');
$periodId = (int) query('period_id', 0);
$paymentStatus = query('payment_status', '');
$startDate = trim(query('start_date', ''));
$endDate = trim(query('end_date', ''));
$format = query('format', '');
$printScope = query('print', '');

if (($startDate !== '' && !is_valid_date($startDate)) || ($endDate !== '' && !is_valid_date($endDate)) ||
    ($startDate !== '' && $endDate !== '' && $endDate < $startDate)) {
    redirect_with_error('/reports/employees.php', 'Enter a valid inclusive date range.');
}
if (!in_array($paymentStatus, ['', 'PAID', 'UNPAID'], true)) $paymentStatus = '';
if ($paymentStatus !== '' && $periodId < 1) {
    redirect_with_error('/reports/employees.php', 'Select a payroll period to filter by payment status.');
}

$where = [];
$params = [];
if ($search !== '') {
    $where[] = "(e.employee_number LIKE ? OR e.first_name LIKE ? OR e.last_name LIKE ? OR e.phone LIKE ? OR e.email LIKE ?)";
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like, $like);
}
if ($deptId > 0) { $where[] = "e.department_id = ?"; $params[] = $deptId; }
if ($positionId > 0) { $where[] = "e.position_id = ?"; $params[] = $positionId; }
if ($gradeId > 0) { $where[] = "e.job_grade_id = ?"; $params[] = $gradeId; }
if ($status !== '') { $where[] = "e.employment_status = ?"; $params[] = $status; }
if ($contractType !== '') { $where[] = "e.contract_type = ?"; $params[] = $contractType; }
if ($startDate !== '') { $where[] = "e.employment_date >= ?"; $params[] = $startDate; }
if ($endDate !== '') { $where[] = "e.employment_date <= ?"; $params[] = $endDate; }
if ($paymentStatus === 'PAID') { $where[] = "pe.status = 'PAID'"; }
if ($paymentStatus === 'UNPAID') { $where[] = "pe.status <> 'PAID'"; }
$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';
$payrollJoin = '';
$joinParams = [];
if ($periodId > 0) {
    $payrollJoin = 'JOIN payroll_entries pe ON pe.employee_id = e.id AND pe.payroll_period_id = ?';
    $joinParams[] = $periodId;
}
$queryParams = array_merge($joinParams, $params);

$baseSelect = "FROM employees e
     LEFT JOIN departments d ON d.id = e.department_id
     LEFT JOIN positions p ON p.id = e.position_id
     LEFT JOIN job_grades j ON j.id = e.job_grade_id
     $payrollJoin
     $whereSql";

$totalRows = (int) db_fetch_scalar("SELECT COUNT(*) $baseSelect", $queryParams);
$summary = db_fetch_one(
    "SELECT COUNT(*) AS total_employees,
            SUM(CASE WHEN e.employment_status IN ('ACTIVE','PROBATION','ON_LEAVE') THEN 1 ELSE 0 END) AS active_employees,
            COALESCE(SUM(e.basic_salary), 0) AS total_basic_salary
     $baseSelect",
    $queryParams
);
$state = report_page_state($totalRows);

$dataLimit = report_limit_sql($state, $format, $printScope);
$rows = db_fetch_all(
    "SELECT e.employee_number, e.first_name, e.last_name, e.gender, e.national_id, e.phone, e.email,
            e.employment_date, e.contract_type, e.employment_status, e.basic_salary,
            d.name AS department_name, p.title AS position_title, j.name AS grade_name
     $baseSelect
     ORDER BY e.employee_number ASC, e.id ASC$dataLimit",
    $queryParams
);

if ($format === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="nhl_employee_report_' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['Employee #', 'First Name', 'Last Name', 'Gender', 'National ID', 'Phone', 'Email', 'Department', 'Position', 'Grade', 'Employed', 'Contract Type', 'Status', 'Basic Salary'], ',', '"', '\\');
    foreach ($rows as $r) {
        fputcsv($out, [
            csv_safe_text($r['employee_number']), csv_safe_text($r['first_name']), csv_safe_text($r['last_name']),
            csv_safe_text($r['gender']), csv_safe_text($r['national_id']), csv_safe_text($r['phone']), csv_safe_text($r['email']),
            csv_safe_text($r['department_name']), csv_safe_text($r['position_title']), csv_safe_text($r['grade_name']),
            $r['employment_date'], csv_safe_text($r['contract_type']), csv_safe_text($r['employment_status']), $r['basic_salary']
        ], ',', '"', '\\');
    }
    fclose($out);
    exit;
}

$departments = db_fetch_all("SELECT id, name FROM departments WHERE is_active = 1 ORDER BY name");
$positions = db_fetch_all("SELECT id, title FROM positions WHERE is_active = 1 ORDER BY title");
$grades = db_fetch_all("SELECT id, name, level FROM job_grades ORDER BY level, name");
$periods = db_fetch_all("SELECT id, month, year FROM payroll_periods ORDER BY year DESC, month DESC");
$deptOptions = array_map(fn($d) => ['value' => $d['id'], 'label' => $d['name'], 'selected' => $deptId === (int)$d['id']], $departments);
$positionOptions = array_map(fn($p) => ['value' => $p['id'], 'label' => $p['title'], 'selected' => $positionId === (int)$p['id']], $positions);
$gradeOptions = array_map(fn($g) => ['value' => $g['id'], 'label' => 'L' . $g['level'] . ' - ' . $g['name'], 'selected' => $gradeId === (int)$g['id']], $grades);
$periodOptions = array_map(fn($p) => ['value' => $p['id'], 'label' => period_label((int)$p['month'], (int)$p['year']), 'selected' => $periodId === (int)$p['id']], $periods);
$statusOptions = array_map(fn($s) => ['value' => $s, 'label' => humanize_enum($s), 'selected' => $status === $s], ['ACTIVE', 'PROBATION', 'ON_LEAVE', 'SUSPENDED', 'RESIGNED', 'TERMINATED', 'RETIRED']);
$contractOptions = array_map(fn($c) => ['value' => $c, 'label' => humanize_enum($c), 'selected' => $contractType === $c], ['PERMANENT', 'CONTRACT', 'PROBATION', 'INTERN', 'CONSULTANT']);

$activeFilters = [];
if ($search !== '') $activeFilters[] = 'Search: ' . $search;
if ($deptId > 0) {
    foreach ($departments as $department) {
        if ((int) $department['id'] === $deptId) $activeFilters[] = 'Department: ' . $department['name'];
    }
}
if ($positionId > 0) {
    foreach ($positions as $position) {
        if ((int) $position['id'] === $positionId) $activeFilters[] = 'Position: ' . $position['title'];
    }
}
if ($status !== '') $activeFilters[] = 'Employment Status: ' . humanize_enum($status);
if ($contractType !== '') $activeFilters[] = 'Employment Type: ' . humanize_enum($contractType);
if ($periodId > 0) {
    foreach ($periods as $periodOption) {
        if ((int) $periodOption['id'] === $periodId) {
            $activeFilters[] = 'Payroll Period: ' . period_label((int) $periodOption['month'], (int) $periodOption['year']);
        }
    }
}
if ($paymentStatus !== '') $activeFilters[] = 'Payment Status: ' . ($paymentStatus === 'PAID' ? 'Paid' : 'Unpaid');
if ($startDate !== '') $activeFilters[] = 'Hired from: ' . $startDate;
if ($endDate !== '') $activeFilters[] = 'Hired through: ' . $endDate;
$printFilters = $activeFilters ?: ['Scope: All employees'];
$printTitle = $paymentStatus !== '' ? 'Payment Acknowledgement Report' : 'Employee Report';
$csvHref = report_export_href('csv');
$printAllHref = report_print_href('all');

layout_header('Employee Reports', num((int)$totalRows) . ' employees match');
render_report_header($printTitle, $printFilters);
page_header('Employee Reports', 'Filter, print and export employee data');
?>

<form method="get" class="card card-body shadow-sm mb-3 no-print">
    <div class="row g-2 align-items-end">
        <div class="col-md-3"><label class="form-label small text-muted mb-1">Search</label><input type="text" name="search" class="form-control" value="<?= e($search) ?>" placeholder="Name, number, phone or email"></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Department</label><?= form_select('department_id', $deptOptions, 'All departments') ?></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Position</label><?= form_select('position_id', $positionOptions, 'All positions') ?></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Status</label><?= form_select('status', $statusOptions, 'All statuses') ?></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Job Grade</label><?= form_select('job_grade_id', $gradeOptions, 'All grades') ?></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Employment Type</label><?= form_select('contract_type', $contractOptions, 'All types') ?></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Payroll Period</label><?= form_select('period_id', $periodOptions, 'All periods') ?></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Payment Status</label><select name="payment_status" class="form-select" <?= $periodId > 0 ? '' : 'disabled' ?>><option value="">All</option><option value="PAID" <?= $paymentStatus === 'PAID' ? 'selected' : '' ?>>Paid</option><option value="UNPAID" <?= $paymentStatus === 'UNPAID' ? 'selected' : '' ?>>Unpaid</option></select></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Hired From</label><input type="date" name="start_date" class="form-control" value="<?= e($startDate) ?>"></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Hired Through</label><input type="date" name="end_date" class="form-control" value="<?= e($endDate) ?>"></div>
        <div class="col-md-2">
            <label class="form-label small text-muted mb-1">Rows per page</label>
            <select name="per_page" class="form-select">
                <?php foreach ([5, 10, 25, 50, 100] as $size): ?><option value="<?= $size ?>" <?= $state['per_page'] === $size ? 'selected' : '' ?>><?= $size ?></option><?php endforeach; ?>
                <option value="all" <?= $state['per_page'] === 0 ? 'selected' : '' ?>>All</option>
            </select>
        </div>
        <div class="col-auto">
            <button type="submit" class="btn btn-primary"><i class="bi bi-funnel-fill"></i> Apply Filters</button>
            <a href="<?= e(report_clear_preferences_href()) ?>" class="btn btn-outline-secondary">Clear</a>
        </div>
    </div>
</form>

<div class="d-flex justify-content-between align-items-center mb-3">
    <div class="no-print"><?= render_report_print_buttons($printAllHref, $csvHref); ?></div>
    <?php if ($activeFilters): ?><div class="small text-muted no-print"><?= e(implode(' | ', $activeFilters)) ?></div><?php endif; ?>
</div>

<div class="row g-3 mb-3">
    <div class="col-md-4"><div class="card shadow-sm"><div class="card-body"><div class="text-muted small">Employees</div><div class="fs-4 fw-bold"><?= num((int)($summary['total_employees'] ?? 0)) ?></div></div></div></div>
    <div class="col-md-4"><div class="card shadow-sm"><div class="card-body"><div class="text-muted small">Active / Probation / Leave</div><div class="fs-4 fw-bold"><?= num((int)($summary['active_employees'] ?? 0)) ?></div></div></div></div>
    <div class="col-md-4"><div class="card shadow-sm"><div class="card-body"><div class="text-muted small">Basic Salary Total</div><div class="fs-5 fw-bold"><?= e(money((float)($summary['total_basic_salary'] ?? 0))) ?></div></div></div></div>
</div>

<?php
card_start('', '', true);
if (empty($rows)):
    empty_state('No employees match', 'Clear or change the filters to see employee records.', 'inbox');
else:
    table_start(['Emp #', 'Name', 'Dept', 'Position', 'Status', 'Contract', 'Salary']);
    foreach ($rows as $r): ?>
        <tr>
            <td><code><?= e($r['employee_number']) ?></code></td>
            <td><?= e($r['first_name'] . ' ' . $r['last_name']) ?></td>
            <td><?= e($r['department_name'] ?: '—') ?></td>
            <td><?= e($r['position_title'] ?: '—') ?></td>
            <td><?= status_badge($r['employment_status']) ?></td>
            <td><?= e(humanize_enum($r['contract_type'])) ?></td>
            <td class="fw-semibold"><?= e(money($r['basic_salary'])) ?></td>
        </tr>
    <?php endforeach;
    table_end();
    if ($printScope !== 'all') render_report_pagination($state);
endif;
card_end();
render_report_auto_print();
layout_footer();
