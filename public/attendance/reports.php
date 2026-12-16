<?php
/**
 * Attendance reports with filters, pagination, print and Excel export.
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

$search = trim((string) query('search', ''));
$departmentId = (int) query('department_id', 0);
$startDate = trim((string) query('start_date', ''));
$endDate = trim((string) query('end_date', ''));
$status = strtoupper(trim((string) query('status', '')));
$branch = trim((string) query('branch', ''));
$late = query('late', '') === '1';
$absence = query('absence', '') === '1';
$overtime = query('overtime', '') === '1';
$printScope = query('print', '');

if (($startDate !== '' && !is_valid_date($startDate))
    || ($endDate !== '' && !is_valid_date($endDate))
    || ($startDate !== '' && $endDate !== '' && $endDate < $startDate)) {
    redirect_with_error('/attendance/reports.php', 'Enter a valid attendance date range.');
}
if ($status !== '' && !in_array($status, attendance_statuses(), true)) {
    redirect_with_error('/attendance/reports.php', 'Invalid attendance status.');
}

$where = [];
$params = [];
if ($search !== '') {
    $where[] = "(e.employee_number LIKE ? OR e.first_name LIKE ? OR e.last_name LIKE ?)";
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like);
}
if ($departmentId > 0) {
    $where[] = 'e.department_id = ?';
    $params[] = $departmentId;
}
if ($startDate !== '') {
    $where[] = 'ar.attendance_date >= ?';
    $params[] = $startDate;
}
if ($endDate !== '') {
    $where[] = 'ar.attendance_date <= ?';
    $params[] = $endDate;
}
if ($status !== '') {
    $where[] = 'ar.status = ?';
    $params[] = $status;
}
if ($branch !== '') {
    $where[] = 'ar.branch = ?';
    $params[] = $branch;
}
if ($late) $where[] = "(ar.status = 'LATE' OR ar.late_minutes > 0)";
if ($absence) $where[] = "ar.status = 'ABSENT'";
if ($overtime) $where[] = "(ar.status = 'OVERTIME' OR ar.overtime_minutes > 0)";
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

$base = "FROM attendance_records ar
         JOIN employees e ON e.id = ar.employee_id
         LEFT JOIN departments d ON d.id = e.department_id
         $whereSql";
$totalRows = (int) db_fetch_scalar("SELECT COUNT(*) $base", $params);
$summary = db_fetch_one(
    "SELECT COUNT(*) AS total_records,
            SUM(CASE WHEN ar.status IN ('PRESENT','LATE','OVERTIME') THEN 1 ELSE 0 END) AS present,
            SUM(CASE WHEN ar.status = 'ABSENT' THEN 1 ELSE 0 END) AS absent,
            SUM(CASE WHEN ar.status = 'LATE' OR ar.late_minutes > 0 THEN 1 ELSE 0 END) AS late,
            SUM(CASE WHEN ar.status = 'OVERTIME' OR ar.overtime_minutes > 0 THEN 1 ELSE 0 END) AS overtime
     $base",
    $params
);
$state = report_page_state($totalRows);
$limit = report_limit_sql($state, '', $printScope);
$records = db_fetch_all(
    "SELECT ar.*, e.employee_number, e.first_name, e.last_name, d.name AS department_name
     $base
     ORDER BY ar.attendance_date DESC, e.employee_number ASC, ar.shift ASC
     $limit",
    $params
);

$departments = db_fetch_all("SELECT id, name FROM departments WHERE is_active = 1 ORDER BY name");
$activeFilters = [];
if ($search !== '') $activeFilters[] = 'Search: ' . $search;
foreach ($departments as $department) {
    if ((int) $department['id'] === $departmentId) $activeFilters[] = 'Department: ' . $department['name'];
}
if ($startDate !== '') $activeFilters[] = 'From: ' . $startDate;
if ($endDate !== '') $activeFilters[] = 'Through: ' . $endDate;
if ($status !== '') $activeFilters[] = 'Status: ' . humanize_enum($status);
if ($branch !== '') $activeFilters[] = 'Branch: ' . $branch;
if ($late) $activeFilters[] = 'Late arrivals';
if ($absence) $activeFilters[] = 'Absences';
if ($overtime) $activeFilters[] = 'Overtime';

$exportParams = $_GET;
unset($exportParams['page'], $exportParams['per_page'], $exportParams['print'], $exportParams['format']);
$exportParams['action'] = 'export';
$exportParams['mode'] = 'export';
$excelHref = app_url('/attendance/excel.php?' . http_build_query($exportParams));
$printAllHref = report_print_href('all');

layout_header('Attendance Reports', num($totalRows) . ' records');
render_report_header('Attendance Report', $activeFilters ?: ['Scope: All attendance records']);
page_header('Attendance Reports', 'Filtered attendance records with print and Excel export');
?>
<form method="get" class="card card-body shadow-sm mb-3 no-print">
    <div class="row g-2 align-items-end">
        <div class="col-md-3"><label class="form-label small text-muted mb-1">Search</label><input type="text" name="search" class="form-control" value="<?= e($search) ?>" placeholder="Employee name or number"></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Department</label><select name="department_id" class="form-select"><option value="">All</option><?php foreach ($departments as $d): ?><option value="<?= (int) $d['id'] ?>" <?= $departmentId === (int) $d['id'] ? 'selected' : '' ?>><?= e($d['name']) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Start Date</label><input type="date" name="start_date" class="form-control" value="<?= e($startDate) ?>"></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">End Date</label><input type="date" name="end_date" class="form-control" value="<?= e($endDate) ?>"></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Status</label><select name="status" class="form-select"><option value="">All</option><?php foreach (attendance_statuses() as $s): ?><option value="<?= $s ?>" <?= $status === $s ? 'selected' : '' ?>><?= e(humanize_enum($s)) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Branch</label><input type="text" name="branch" class="form-control" value="<?= e($branch) ?>"></div>
        <div class="col-md-3 d-flex gap-3 align-items-center">
            <div class="form-check"><input class="form-check-input" type="checkbox" name="late" value="1" id="report_late" <?= $late ? 'checked' : '' ?>><label class="form-check-label" for="report_late">Late</label></div>
            <div class="form-check"><input class="form-check-input" type="checkbox" name="absence" value="1" id="report_absence" <?= $absence ? 'checked' : '' ?>><label class="form-check-label" for="report_absence">Absences</label></div>
            <div class="form-check"><input class="form-check-input" type="checkbox" name="overtime" value="1" id="report_overtime" <?= $overtime ? 'checked' : '' ?>><label class="form-check-label" for="report_overtime">Overtime</label></div>
        </div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Rows</label><select name="per_page" class="form-select"><?php foreach ([5, 10, 25, 50, 100] as $size): ?><option value="<?= $size ?>" <?= $state['per_page'] === $size ? 'selected' : '' ?>><?= $size ?></option><?php endforeach; ?><option value="all" <?= $state['per_page'] === 0 ? 'selected' : '' ?>>All</option></select></div>
        <div class="col-auto"><button type="submit" class="btn btn-primary">Apply Filters</button><a href="<?= e(report_clear_preferences_href()) ?>" class="btn btn-outline-secondary">Clear</a></div>
    </div>
</form>

<div class="d-flex justify-content-between align-items-center mb-3">
    <div><?= render_report_print_buttons($printAllHref, $excelHref, false, 'Export Excel') ?></div>
    <?php if ($activeFilters): ?><div class="small text-muted no-print"><?= e(implode(' | ', $activeFilters)) ?></div><?php endif; ?>
</div>

<div class="row g-3 mb-3">
    <div class="col-md-3"><div class="card shadow-sm"><div class="card-body"><div class="text-muted small">Records</div><div class="fs-4 fw-bold"><?= num((int) ($summary['total_records'] ?? 0)) ?></div></div></div></div>
    <div class="col-md-3"><div class="card shadow-sm"><div class="card-body"><div class="text-muted small">Present</div><div class="fs-4 fw-bold"><?= num((int) ($summary['present'] ?? 0)) ?></div></div></div></div>
    <div class="col-md-3"><div class="card shadow-sm"><div class="card-body"><div class="text-muted small">Absences</div><div class="fs-4 fw-bold"><?= num((int) ($summary['absent'] ?? 0)) ?></div></div></div></div>
    <div class="col-md-3"><div class="card shadow-sm"><div class="card-body"><div class="text-muted small">Late / Overtime</div><div class="fs-4 fw-bold"><?= num((int) ($summary['late'] ?? 0)) ?> / <?= num((int) ($summary['overtime'] ?? 0)) ?></div></div></div></div>
</div>

<?php
card_start('Attendance Records', '', true);
if (empty($records)):
    empty_state('No attendance records match', 'Change or clear the selected filters.', 'calendar-check');
else:
    table_start(['Date', 'Employee', 'Department', 'Branch', 'Check In', 'Check Out', 'Status', 'Late', 'Overtime', 'Source']);
    foreach ($records as $record):
        ?>
        <tr>
            <td><?= e(fmt_date($record['attendance_date'])) ?></td>
            <td>
                <div class="fw-semibold"><?= e($record['first_name'] . ' ' . $record['last_name']) ?></div>
                <div class="text-muted small"><code><?= e($record['employee_number']) ?></code></div>
            </td>
            <td><?= e($record['department_name'] ?: '—') ?></td>
            <td><?= e($record['branch'] ?: '—') ?></td>
            <td><?= e($record['check_in'] ?: '—') ?></td>
            <td><?= e($record['check_out'] ?: '—') ?></td>
            <td><?= badge(humanize_enum($record['status']), $record['status'] === 'ABSENT' ? 'danger' : 'primary') ?></td>
            <td><?= num((int) $record['late_minutes']) ?></td>
            <td><?= num((int) $record['overtime_minutes']) ?></td>
            <td><?= e(humanize_enum($record['source'])) ?></td>
        </tr>
        <?php
    endforeach;
    table_end();
    if ($printScope !== 'all') render_report_pagination($state);
endif;
card_end();
render_report_auto_print();
layout_footer();
