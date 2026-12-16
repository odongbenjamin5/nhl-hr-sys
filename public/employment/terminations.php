<?php
/**
 * Terminations.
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
    $type = post('termination_type', 'RESIGNATION');
    $effectiveDate = post('effective_date') ?: today_date();
    $reason = trim(post('reason', ''));
    $notice = trim(post('notice_given', ''));
    if (!$empId || !in_array($type, ['RESIGNATION', 'DISMISSAL', 'RETIREMENT', 'CONTRACT_EXPIRY', 'DEATH', 'OTHER'], true)
        || !is_valid_date($effectiveDate)) {
        redirect_with_error('/employment/terminations.php', 'Select a valid employee, termination type, and effective date.');
    }

    $emp = db_fetch_one("SELECT employee_number, first_name, last_name, employment_status FROM employees WHERE id = ?", [$empId]);
    if (!$emp) redirect_with_error('/employment/terminations.php', 'Employee not found.');
    if (!in_array($emp['employment_status'], ['ACTIVE', 'PROBATION', 'ON_LEAVE', 'SUSPENDED'], true)) {
        redirect_with_error('/employment/terminations.php', 'Only current employees can be terminated.');
    }

    $newStatus = match ($type) {
        'RESIGNATION' => 'RESIGNED',
        'DISMISSAL'   => 'TERMINATED',
        'RETIREMENT'  => 'RETIRED',
        'CONTRACT_EXPIRY' => 'TERMINATED',
        default       => 'TERMINATED',
    };

    try {
        db_transaction(function () use ($empId, $type, $effectiveDate, $reason, $notice, $newStatus, $emp): void {
            db_insert(
                "INSERT INTO terminations (employee_id, termination_type, effective_date, reason, notice_given, recorded_by_user_id)
                 VALUES (?, ?, ?, ?, ?, ?)",
                [$empId, $type, $effectiveDate, $reason, $notice, current_user_id()]
            );
            db_insert(
                "INSERT INTO employee_status_history (employee_id, previous_status, new_status, effective_date, changed_by_user_id)
                 VALUES (?, ?, ?, ?, ?)",
                [$empId, $emp['employment_status'], $newStatus, $effectiveDate, current_user_id()]
            );
            db_execute(
                "UPDATE employees SET employment_status = ?, termination_date = ?, status_effective_date = ?, updated_at = NOW() WHERE id = ?",
                [$newStatus, $effectiveDate, $effectiveDate, $empId]
            );
            log_audit('CREATE', 'termination', null, "Recorded $type for {$emp['employee_number']} effective $effectiveDate");
        });
    } catch (Throwable $ex) {
        error_log('Employee termination failed: ' . $ex->getMessage());
        redirect_with_error('/employment/terminations.php', 'Termination could not be recorded. Please try again.');
    }
    redirect_with_success("/employees/profile.php?id=$empId", 'Termination recorded and employee status updated.');
}

$employees = db_fetch_all("SELECT id, employee_number, first_name, last_name FROM employees WHERE employment_status IN ('ACTIVE','PROBATION','ON_LEAVE','SUSPENDED') ORDER BY employee_number");
$search = trim((string) query('search', ''));
$terminationType = query('termination_type', '');
$startDate = trim((string) query('start_date', ''));
$endDate = trim((string) query('end_date', ''));
$format = query('format', '');
$printScope = query('print', '');
if (!in_array($terminationType, ['', 'RESIGNATION', 'DISMISSAL', 'RETIREMENT', 'CONTRACT_EXPIRY', 'DEATH', 'OTHER'], true)) $terminationType = '';
if (($startDate && !is_valid_date($startDate)) || ($endDate && !is_valid_date($endDate))
    || ($startDate && $endDate && $endDate < $startDate)) {
    redirect_with_error('/employment/terminations.php', 'Enter a valid termination date range.');
}
$where = [];
$params = [];
if ($search !== '') {
    $where[] = '(e.employee_number LIKE ? OR e.first_name LIKE ? OR e.last_name LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like);
}
if ($terminationType !== '') { $where[] = 't.termination_type = ?'; $params[] = $terminationType; }
if ($startDate !== '') { $where[] = 't.effective_date >= ?'; $params[] = $startDate; }
if ($endDate !== '') { $where[] = 't.effective_date <= ?'; $params[] = $endDate; }
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$totalRows = (int) db_fetch_scalar(
    "SELECT COUNT(*) FROM terminations t JOIN employees e ON e.id = t.employee_id$whereSql",
    $params
);
$state = report_page_state($totalRows);
$limit = report_limit_sql($state, $format, $printScope);
$terminations = db_fetch_all(
    "SELECT t.*, e.employee_number, e.first_name, e.last_name
     FROM terminations t JOIN employees e ON e.id = t.employee_id
    $whereSql
    ORDER BY t.effective_date DESC, t.id DESC$limit",
    $params
);

if ($format === 'csv') {
    header('Content-Type:text/csv;charset=utf-8');
    header('Content-Disposition:attachment;filename="nhl_termination_report_' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['Date', 'Employee #', 'Employee', 'Type', 'Notice', 'Reason'], ',', '"', '\\');
    foreach ($terminations as $t) {
       fputcsv($out, [
           $t['effective_date'], csv_safe_text($t['employee_number']),
           csv_safe_text($t['first_name'] . ' ' . $t['last_name']),
           csv_safe_text($t['termination_type']), csv_safe_text($t['notice_given']), csv_safe_text($t['reason']),
       ], ',', '"', '\\');
    }
    fclose($out);
    exit;
}

$empOptions = array_map(fn($e) => ['value' => $e['id'], 'label' => $e['employee_number'] . ' — ' . $e['first_name'] . ' ' . $e['last_name']], $employees);
$typeOptions = array_map(fn($t) => ['value' => $t, 'label' => humanize_enum($t), 'selected' => $t === 'RESIGNATION'],
    ['RESIGNATION', 'DISMISSAL', 'RETIREMENT', 'CONTRACT_EXPIRY', 'DEATH', 'OTHER']);

layout_header('Terminations', $totalRows . ' recorded');
render_report_header('Termination Report', array_values(report_filters_active([
    'search' => 'Search',
    'termination_type' => 'Termination type',
    'start_date' => 'Effective from',
    'end_date' => 'Effective through',
])));
page_header('Terminations', 'Record resignations, dismissals, retirements');
?>
<form method="get" class="card card-body shadow-sm mb-3 no-print">
    <div class="row g-2 align-items-end">
        <div class="col-md-3"><label class="form-label small text-muted mb-1">Search</label><input type="text" name="search" class="form-control" value="<?= e($search) ?>" placeholder="Employee or number"></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Type</label><select name="termination_type" class="form-select"><option value="">All</option><?php foreach (['RESIGNATION','DISMISSAL','RETIREMENT','CONTRACT_EXPIRY','DEATH','OTHER'] as $t): ?><option value="<?= $t ?>" <?= $terminationType === $t ? 'selected' : '' ?>><?= e(humanize_enum($t)) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Effective From</label><input type="date" name="start_date" class="form-control" value="<?= e($startDate) ?>"></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Effective Through</label><input type="date" name="end_date" class="form-control" value="<?= e($endDate) ?>"></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Rows</label><select name="per_page" class="form-select"><?php foreach ([5, 10, 25, 50, 100] as $size): ?><option value="<?= $size ?>" <?= $state['per_page'] === $size ? 'selected' : '' ?>><?= $size ?></option><?php endforeach; ?><option value="all" <?= $state['per_page'] === 0 ? 'selected' : '' ?>>All</option></select></div>
        <div class="col-auto"><button type="submit" class="btn btn-primary">Apply Filters</button><a href="<?= e(app_url('/employment/terminations.php')) ?>" class="btn btn-outline-secondary">Clear</a></div>
    </div>
</form>
<div class="mb-3 no-print"><?= render_report_print_buttons(report_print_href('all'), report_export_href('csv')) ?></div>
<div class="row g-3">
    <div class="col-lg-5">
        <?php form_section('Record Termination'); ?>
            <form method="post">
                <?= csrf_field() ?>
                <?php form_group('Employee', form_select('employee_id', $empOptions, 'Select…'), true); ?>
                <?php form_group('Type', form_select('termination_type', $typeOptions), true); ?>
                <?php form_group('Effective Date', form_input('effective_date', today_date(), 'date')); ?>
                <?php form_group('Notice Given', form_input('notice_given', '', 'text', false, 'e.g. 1 month')); ?>
                <?php form_group('Reason', form_textarea('reason', '')); ?>
                <?= btn_submit('Record Termination', 'danger', '', 'x-circle') ?>
            </form>
        <?php card_end(); ?>
    </div>
    <div class="col-lg-7">
        <?php card_start('Terminations (' . $totalRows . ')', '', true); ?>
            <?php if (empty($terminations)): ?>
                <?php empty_state('No terminations recorded', 'Termination history will appear here.', 'x-circle'); ?>
            <?php else: ?>
                <?php table_start(['Date', 'Employee', 'Type', 'Reason']); ?>
                    <?php foreach ($terminations as $t): ?>
                        <tr>
                            <td class="text-muted small"><?= e(fmt_date($t['effective_date'])) ?></td>
                            <td><a href="<?= e(app_url('/employees/profile.php?id=' . (int) $t['employee_id'])) ?>" class="text-decoration-none fw-semibold"><?= e($t['first_name'] . ' ' . $t['last_name']) ?></a></td>
                            <td><?= badge(humanize_enum($t['termination_type']), $t['termination_type'] === 'RESIGNATION' ? 'warning' : 'danger') ?></td>
                            <td class="text-muted small"><?= e(truncate($t['reason'], 50)) ?></td>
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
