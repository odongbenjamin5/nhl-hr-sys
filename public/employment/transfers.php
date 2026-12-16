<?php
/**
 * Transfers.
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

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verify_csrf()) {
    $empId = (int) post('employee_id');
    $newDeptId = (int) post('new_department_id');
    $newPosId = (int) post('new_position_id');
    $effectiveDate = post('effective_date') ?: today_date();
    $reason = trim(post('reason', ''));
    if (!$empId || !$newDeptId || !is_valid_date($effectiveDate)) {
        redirect_with_error('/employment/transfers.php', 'Employee, new department, and a valid effective date are required.');
    }

    $emp = db_fetch_one("SELECT department_id, position_id, job_grade_id FROM employees WHERE id = ?", [$empId]);
    if (!$emp) redirect_with_error('/employment/transfers.php', 'Employee not found.');

    if (!$newPosId) redirect_with_error('/employment/transfers.php', 'Select an eligible destination position.');
    $destination = db_fetch_one("SELECT id, department_id, job_grade_id FROM positions WHERE id = ? AND department_id = ? AND is_active = 1", [$newPosId, $newDeptId]);
    if (!$destination) redirect_with_error('/employment/transfers.php', 'The selected position does not belong to the selected department.');
    $currentGrade = (int) ($emp['job_grade_id'] ?? 0);
    $destinationGrade = (int) ($destination['job_grade_id'] ?? 0);
    if ($currentGrade <= 0 || $destinationGrade !== $currentGrade) {
        redirect_with_error('/employment/transfers.php', 'Transfers must retain the employee\'s current job grade. Use promotion or demotion for a grade change.');
    }

    try {
        db_transaction(function () use ($empId, $emp, $newDeptId, $newPosId, $effectiveDate, $reason): void {
            db_insert(
                "INSERT INTO transfers (employee_id, previous_department_id, new_department_id, previous_position_id, new_position_id, effective_date, reason, recorded_by_user_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
                [$empId, (int)$emp['department_id'] ?: null, $newDeptId, (int)$emp['position_id'] ?: null, $newPosId ?: null, $effectiveDate, $reason, current_user_id()]
            );
            db_execute("UPDATE employees SET department_id = ?, position_id = ?, updated_at = NOW() WHERE id = ?", [$newDeptId, $newPosId ?: null, $empId]);
            log_audit('CREATE', 'transfer', null, "Transferred employee $empId to dept $newDeptId");
        });
    } catch (Throwable $ex) {
        error_log('Employee transfer failed: ' . $ex->getMessage());
        redirect_with_error('/employment/transfers.php', 'Transfer could not be recorded. Please try again.');
    }
    redirect_with_success("/employees/profile.php?id=$empId", 'Transfer recorded.');
}

$employees = db_fetch_all("SELECT id, employee_number, first_name, last_name FROM employees ORDER BY employee_number");
$departments = db_fetch_all("SELECT id, name FROM departments ORDER BY name");
$positions = db_fetch_all("SELECT id, title, department_id FROM positions ORDER BY title");
$search = trim((string) query('search', ''));
$deptId = (int) query('department_id', 0);
$startDate = trim((string) query('start_date', ''));
$endDate = trim((string) query('end_date', ''));
$format = query('format', '');
$printScope = query('print', '');
if (($startDate && !is_valid_date($startDate)) || ($endDate && !is_valid_date($endDate))
    || ($startDate && $endDate && $endDate < $startDate)) {
    redirect_with_error('/employment/transfers.php', 'Enter a valid transfer date range.');
}
$where = [];
$params = [];
if ($search !== '') {
    $where[] = '(e.employee_number LIKE ? OR e.first_name LIKE ? OR e.last_name LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like);
}
if ($deptId > 0) {
    $where[] = '(t.previous_department_id = ? OR t.new_department_id = ?)';
    array_push($params, $deptId, $deptId);
}
if ($startDate !== '') { $where[] = 't.effective_date >= ?'; $params[] = $startDate; }
if ($endDate !== '') { $where[] = 't.effective_date <= ?'; $params[] = $endDate; }
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$totalRows = (int) db_fetch_scalar(
    "SELECT COUNT(*) FROM transfers t JOIN employees e ON e.id = t.employee_id$whereSql",
    $params
);
$state = report_page_state($totalRows);
$limit = report_limit_sql($state, $format, $printScope);
$transfers = db_fetch_all(
    "SELECT t.*, e.employee_number, e.first_name, e.last_name, d1.name AS prev_dept, d2.name AS new_dept
     FROM transfers t JOIN employees e ON e.id = t.employee_id
     LEFT JOIN departments d1 ON d1.id = t.previous_department_id
     LEFT JOIN departments d2 ON d2.id = t.new_department_id
     $whereSql
     ORDER BY t.effective_date DESC, t.id DESC$limit",
    $params
);

if ($format === 'csv') {
    header('Content-Type:text/csv;charset=utf-8');
    header('Content-Disposition:attachment;filename="nhl_transfer_report_' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['Date', 'Employee #', 'Employee', 'Previous Department', 'New Department', 'Reason'], ',', '"', '\\');
    foreach ($transfers as $t) {
        fputcsv($out, [
            $t['effective_date'], csv_safe_text($t['employee_number']),
            csv_safe_text($t['first_name'] . ' ' . $t['last_name']),
            csv_safe_text($t['prev_dept']), csv_safe_text($t['new_dept']), csv_safe_text($t['reason']),
        ], ',', '"', '\\');
    }
    fclose($out);
    exit;
}

$empOptions = array_map(fn($e) => ['value' => $e['id'], 'label' => $e['employee_number'] . ' â€” ' . $e['first_name'] . ' ' . $e['last_name']], $employees);
$deptOptions = array_map(fn($d) => ['value' => $d['id'], 'label' => $d['name']], $departments);
$posOptions = array_map(fn($p) => ['value' => $p['id'], 'label' => $p['title']], $positions);

layout_header('Transfers', $totalRows . ' recorded');
render_report_header('Employee Transfer Report', array_values(report_filters_active([
    'search' => 'Search',
    'department_id' => 'Department',
    'start_date' => 'Effective from',
    'end_date' => 'Effective through',
])));
page_header('Transfers', 'Move an employee between departments or positions');
?>
<form method="get" class="card card-body shadow-sm mb-3 no-print">
    <div class="row g-2 align-items-end">
        <div class="col-md-3"><label class="form-label small text-muted mb-1">Search</label><input type="text" name="search" class="form-control" value="<?= e($search) ?>" placeholder="Employee or number"></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Department</label><select name="department_id" class="form-select"><option value="">All</option><?php foreach ($departments as $d): ?><option value="<?= (int) $d['id'] ?>" <?= $deptId === (int) $d['id'] ? 'selected' : '' ?>><?= e($d['name']) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Effective From</label><input type="date" name="start_date" class="form-control" value="<?= e($startDate) ?>"></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Effective Through</label><input type="date" name="end_date" class="form-control" value="<?= e($endDate) ?>"></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Rows</label><select name="per_page" class="form-select"><?php foreach ([5, 10, 25, 50, 100] as $size): ?><option value="<?= $size ?>" <?= $state['per_page'] === $size ? 'selected' : '' ?>><?= $size ?></option><?php endforeach; ?><option value="all" <?= $state['per_page'] === 0 ? 'selected' : '' ?>>All</option></select></div>
        <div class="col-auto"><button type="submit" class="btn btn-primary">Apply Filters</button><a href="<?= e(app_url('/employment/transfers.php')) ?>" class="btn btn-outline-secondary">Clear</a></div>
    </div>
</form>
<div class="mb-3 no-print"><?= render_report_print_buttons(report_print_href('all'), report_export_href('csv')) ?></div>
<div class="row g-3">
    <div class="col-lg-5">
        <?php form_section('Record Transfer'); ?>
            <form method="post">
                <?= csrf_field() ?>
                <?php form_group('Employee', form_select('employee_id', $empOptions, 'Selectâ€¦'), true); ?>
                <?php form_group('New Department', form_select('new_department_id', $deptOptions, 'Selectâ€¦'), true); ?>
                <?php form_group('New Position', form_select('new_position_id', $posOptions, 'â€”')); ?>
                <?php form_group('Effective Date', form_input('effective_date', today_date(), 'date')); ?>
                <?php form_group('Reason', form_input('reason', '', 'text')); ?>
                <?= btn_submit('Record Transfer', 'primary', '', 'shuffle') ?>
            </form>
        <?php card_end(); ?>
    </div>
    <div class="col-lg-7">
        <?php card_start('Transfers (' . $totalRows . ')', '', true); ?>
            <?php if (empty($transfers)): ?>
                <?php empty_state('No transfers recorded', 'Transfer history will appear here.', 'shuffle'); ?>
            <?php else: ?>
                <?php table_start(['Date', 'Employee', 'From â†’ To']); ?>
                    <?php foreach ($transfers as $t): ?>
                        <tr>
                            <td class="text-muted small"><?= e(fmt_date($t['effective_date'])) ?></td>
                            <td><a href="<?= e(app_url('/employees/profile.php?id=' . (int) $t['employee_id'])) ?>" class="text-decoration-none fw-semibold"><?= e($t['first_name'] . ' ' . $t['last_name']) ?></a></td>
                            <td class="small"><?= e($t['prev_dept'] ?: 'â€”') ?> <i class="bi bi-arrow-right mx-1 text-muted"></i> <?= e($t['new_dept'] ?: 'â€”') ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php table_end(); ?>
                <?php if ($printScope !== 'all') render_report_pagination($state); ?>
            <?php endif; ?>
        <?php card_end(); ?>
    </div>
</div>
<?php render_report_auto_print(); ?>
<?php layout_footer(); ?>
