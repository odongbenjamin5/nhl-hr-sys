<?php
/**
 * Attendance Excel templates, import preview, confirm, error report and export.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/components.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/../../includes/attendance.php';

start_session();
require_login();

$mode = query('mode', 'import');
if (!in_array($mode, ['import', 'export'], true)) $mode = 'import';
$action = query('action', '');

if ($action === 'template') {
    $templateType = strtoupper((string) query('template_type', 'DAILY'));
    if (!in_array($templateType, ['DAILY', 'WEEKLY', 'MONTHLY', 'DEPARTMENT'], true)) {
        redirect_with_error('/attendance/excel.php?mode=import', 'Invalid attendance template type.');
    }
    $startDate = trim((string) query('start_date', today_date()));
    $endDate = trim((string) query('end_date', ''));
    $departmentId = (int) query('department_id', 0);
    if ($templateType === 'DEPARTMENT' && $departmentId <= 0) {
        redirect_with_error('/attendance/excel.php?mode=import', 'Select a department for the department-based template.');
    }
    try {
        $workbook = attendance_template_workbook(
            $templateType,
            $startDate,
            $endDate === '' ? null : $endDate,
            $departmentId > 0 ? $departmentId : null
        );
        attendance_download_workbook($workbook, 'nhl_' . strtolower($templateType) . '_attendance_template');
    } catch (Throwable $ex) {
        error_log('Attendance template generation failed: ' . $ex->getMessage());
        redirect_with_error('/attendance/excel.php?mode=import', 'The attendance template could not be generated.');
    }
}

if ($action === 'export') {
    $employeeNumber = strtoupper(trim((string) query('employee_number', '')));
    $departmentId = (int) query('department_id', 0);
    $startDate = trim((string) query('start_date', ''));
    $endDate = trim((string) query('end_date', ''));
    $status = strtoupper(trim((string) query('status', '')));
    $branch = trim((string) query('branch', ''));
    $late = query('late', '') === '1';
    $absence = query('absence', '') === '1';
    $overtime = query('overtime', '') === '1';

    if (($startDate !== '' && !is_valid_date($startDate))
        || ($endDate !== '' && !is_valid_date($endDate))
        || ($startDate !== '' && $endDate !== '' && $endDate < $startDate)) {
        redirect_with_error('/attendance/excel.php?mode=export', 'Enter a valid attendance date range.');
    }
    if ($status !== '' && !in_array($status, attendance_statuses(), true)) {
        redirect_with_error('/attendance/excel.php?mode=export', 'Invalid attendance status.');
    }

    $where = [];
    $params = [];
    if ($employeeNumber !== '') {
        $where[] = 'e.employee_number = ?';
        $params[] = $employeeNumber;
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
    $records = db_fetch_all(
        "SELECT ar.*, e.employee_number, e.first_name, e.last_name, d.name AS department_name
         FROM attendance_records ar
         JOIN employees e ON e.id = ar.employee_id
         LEFT JOIN departments d ON d.id = e.department_id
         $whereSql
         ORDER BY ar.attendance_date ASC, e.employee_number ASC, ar.shift ASC",
        $params
    );
    if (!$records) {
        redirect_with_error('/attendance/excel.php?mode=export', 'No attendance records match the selected filters.');
    }
    $workbook = attendance_export_workbook($records);
    attendance_download_workbook($workbook, 'nhl_attendance_export');
}

if ($action === 'errors') {
    $importId = (int) query('import_id', 0);
    $rows = db_fetch_all(
        "SELECT * FROM attendance_import_rows
         WHERE import_id = ? AND (is_valid = 0 OR is_duplicate = 1)
         ORDER BY source_row_number",
        [$importId]
    );
    if (!$rows) {
        redirect_with_error('/attendance/excel.php?mode=import', 'No validation errors were found for that import.');
    }
    attendance_download_workbook(attendance_error_report_workbook($rows), 'nhl_attendance_import_errors');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verify_csrf()) {
    $postAction = post('action', '');
    if ($postAction === 'upload') {
        $templateType = strtoupper((string) post('template_type', 'DAILY'));
        if (!in_array($templateType, ['DAILY', 'WEEKLY', 'MONTHLY', 'DEPARTMENT'], true)) {
            redirect_with_error('/attendance/excel.php?mode=import', 'Invalid attendance template type.');
        }
        $departmentId = (int) post('department_id', 0);
        $periodStart = trim((string) post('period_start', ''));
        $periodEnd = trim((string) post('period_end', ''));
        if ($templateType === 'DEPARTMENT' && $departmentId <= 0) {
            redirect_with_error('/attendance/excel.php?mode=import', 'Select a department for department-based attendance.');
        }
        if ($periodStart === '' || !is_valid_date($periodStart)
            || ($periodEnd !== '' && !is_valid_date($periodEnd))
            || ($periodEnd !== '' && $periodEnd < $periodStart)) {
            redirect_with_error('/attendance/excel.php?mode=import', 'Enter a valid attendance period.');
        }
        try {
            $upload = attendance_save_upload($_FILES['attendance_file'] ?? []);
            try {
                $importId = attendance_store_preview(
                    $upload,
                    $templateType,
                    $departmentId > 0 ? $departmentId : null,
                    $periodStart,
                    $periodEnd === '' ? null : $periodEnd,
                    current_user_id()
                );
            } catch (Throwable $ex) {
                @unlink($upload['path']);
                throw $ex;
            }
            @unlink($upload['path']);
            redirect_with_success(
                '/attendance/excel.php?mode=import&import_id=' . $importId,
                'Attendance Excel file validated. Review the preview before importing.'
            );
        } catch (Throwable $ex) {
            error_log('Attendance Excel upload failed: ' . $ex->getMessage());
            redirect_with_error('/attendance/excel.php?mode=import', $ex instanceof RuntimeException
                ? $ex->getMessage()
                : 'The attendance Excel file could not be processed.');
        }
    }

    if ($postAction === 'confirm') {
        $importId = (int) post('import_id', 0);
        try {
            $summary = attendance_confirm_import($importId, current_user_id());
            redirect_with_success(
                '/attendance/excel.php?mode=import&import_id=' . $importId,
                "Attendance import complete: {$summary['imported']} imported, {$summary['skipped']} skipped."
            );
        } catch (Throwable $ex) {
            error_log('Attendance Excel import failed: ' . $ex->getMessage());
            db_execute(
                "UPDATE attendance_imports
                 SET status = 'FAILED', completed_at = NOW()
                 WHERE id = ? AND status = 'PREVIEW'",
                [$importId]
            );
            redirect_with_error('/attendance/excel.php?mode=import', 'The attendance import failed. No partial records were saved.');
        }
    }
}

$departments = db_fetch_all("SELECT id, name FROM departments WHERE is_active = 1 ORDER BY name");
$departmentOptions = array_map(fn($d) => ['value' => $d['id'], 'label' => $d['name']], $departments);
$importId = (int) query('import_id', 0);
$import = null;
$importRows = [];
if ($importId > 0) {
    $import = db_fetch_one("SELECT * FROM attendance_imports WHERE id = ?", [$importId]);
    if ($import) {
        $importRows = db_fetch_all(
            "SELECT * FROM attendance_import_rows WHERE import_id = ? ORDER BY source_row_number",
            [$importId]
        );
    }
}

layout_header('Excel Attendance Management', 'Templates, import validation and export');
page_header(
    'Excel Attendance Management',
    'Download templates, validate uploads and export existing attendance',
    btn('Attendance Dashboard', '/attendance/index.php', 'outline-secondary', 'sm', 'calendar-check')
        . btn('Import History', '/attendance/import-history.php', 'outline-secondary', 'sm', 'clock-history')
);
?>
<ul class="nav nav-tabs mb-3">
    <li class="nav-item"><a class="nav-link <?= $mode === 'import' ? 'active' : '' ?>" href="<?= e(app_url('/attendance/excel.php?mode=import')) ?>">Excel Import</a></li>
    <li class="nav-item"><a class="nav-link <?= $mode === 'export' ? 'active' : '' ?>" href="<?= e(app_url('/attendance/excel.php?mode=export')) ?>">Excel Export</a></li>
</ul>

<?php if ($mode === 'import'): ?>
    <div class="row g-3">
        <div class="col-lg-5">
            <?php form_section('Download Attendance Template'); ?>
                <form method="get">
                    <input type="hidden" name="action" value="template">
                    <input type="hidden" name="mode" value="import">
                    <?php form_group('Template Type', form_select('template_type', [
                        ['value' => 'DAILY', 'label' => 'Daily attendance'],
                        ['value' => 'WEEKLY', 'label' => 'Weekly attendance'],
                        ['value' => 'MONTHLY', 'label' => 'Monthly attendance'],
                        ['value' => 'DEPARTMENT', 'label' => 'Department-based attendance'],
                    ]), true); ?>
                    <?php form_group('Start Date', form_input('start_date', today_date(), 'date', true), true); ?>
                    <?php form_group('End Date', form_input('end_date', '', 'date')); ?>
                    <?php form_group('Department', form_select('department_id', $departmentOptions, 'All departments')); ?>
                    <?= btn_submit('Download Excel Template', 'primary', '', 'file-earmark-arrow-down') ?>
                </form>
            <?php card_end(); ?>

            <?php form_section('Upload Completed Attendance'); ?>
                <form method="post" enctype="multipart/form-data">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="upload">
                    <?php form_group('Template Type', form_select('template_type', [
                        ['value' => 'DAILY', 'label' => 'Daily attendance'],
                        ['value' => 'WEEKLY', 'label' => 'Weekly attendance'],
                        ['value' => 'MONTHLY', 'label' => 'Monthly attendance'],
                        ['value' => 'DEPARTMENT', 'label' => 'Department-based attendance'],
                    ]), true); ?>
                    <?php form_group('Department', form_select('department_id', $departmentOptions, 'All departments')); ?>
                    <?php form_group('Period Start', form_input('period_start', today_date(), 'date', true), true); ?>
                    <?php form_group('Period End', form_input('period_end', '', 'date')); ?>
                    <div class="mb-3">
                        <label class="form-label">Completed .xlsx file</label>
                        <input type="file" name="attendance_file" class="form-control" accept=".xlsx" required>
                        <div class="form-text">Maximum 10 MB. Only .xlsx files are accepted.</div>
                    </div>
                    <?= btn_submit('Upload & Validate', 'primary', '', 'file-earmark-arrow-up') ?>
                </form>
            <?php card_end(); ?>
        </div>
        <div class="col-lg-7">
            <?php if ($import): ?>
                <?php card_start('Import Preview #' . (int) $import['id'], '', true); ?>
                    <div class="row g-2 mb-3">
                        <div class="col-3"><div class="border rounded p-2"><div class="text-muted small">Total</div><div class="fw-bold"><?= num((int) $import['total_rows']) ?></div></div></div>
                        <div class="col-3"><div class="border rounded p-2"><div class="text-muted small">Valid</div><div class="fw-bold text-success"><?= num((int) $import['valid_rows']) ?></div></div></div>
                        <div class="col-3"><div class="border rounded p-2"><div class="text-muted small">Invalid</div><div class="fw-bold text-danger"><?= num((int) $import['invalid_rows']) ?></div></div></div>
                        <div class="col-3"><div class="border rounded p-2"><div class="text-muted small">Duplicates</div><div class="fw-bold text-warning"><?= num((int) $import['duplicate_rows']) ?></div></div></div>
                    </div>
                    <?php if ($import['status'] === 'PREVIEW'): ?>
                        <form method="post" class="mb-3">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="confirm">
                            <input type="hidden" name="import_id" value="<?= (int) $import['id'] ?>">
                            <button type="submit" class="btn btn-success" onclick="return confirm('Import only valid attendance rows?')">
                                <i class="bi bi-check-circle"></i> Confirm Import
                            </button>
                            <?php if ((int) $import['invalid_rows'] + (int) $import['duplicate_rows'] > 0): ?>
                                <a href="<?= e(app_url('/attendance/excel.php?action=errors&import_id=' . (int) $import['id'])) ?>" class="btn btn-outline-danger">
                                    <i class="bi bi-download"></i> Download Error Report
                                </a>
                            <?php endif; ?>
                        </form>
                    <?php else: ?>
                        <div class="alert alert-info">
                            Status: <?= e(humanize_enum($import['status'])) ?> —
                            <?= num((int) $import['imported_rows']) ?> imported,
                            <?= num((int) $import['skipped_rows']) ?> skipped.
                        </div>
                    <?php endif; ?>

                    <?php if (empty($importRows)): ?>
                        <?php empty_state('No preview rows', '', 'table'); ?>
                    <?php else: ?>
                        <?php table_start(['Row', 'Employee', 'Date', 'Check In', 'Check Out', 'Status', 'Result']); ?>
                            <?php foreach ($importRows as $row): ?>
                                <?php $errors = json_decode($row['errors'] ?: '[]', true) ?: []; ?>
                                <tr>
                                    <td><?= (int) $row['source_row_number'] ?></td>
                                    <td><code><?= e($row['employee_number'] ?: '—') ?></code></td>
                                    <td><?= e($row['attendance_date'] ?: '—') ?></td>
                                    <td><?= e($row['check_in'] ?: '—') ?></td>
                                    <td><?= e($row['check_out'] ?: '—') ?></td>
                                    <td><?= e($row['status'] ?: '—') ?></td>
                                    <td>
                                        <?php if ($row['is_valid']): ?>
                                            <?= badge('Valid', 'success') ?>
                                        <?php elseif ($row['is_duplicate']): ?>
                                            <?= badge('Duplicate', 'warning') ?>
                                        <?php else: ?>
                                            <?= badge('Invalid', 'danger') ?>
                                            <div class="small text-danger"><?= e(implode('; ', $errors)) ?></div>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php table_end(); ?>
                    <?php endif; ?>
                <?php card_end(); ?>
            <?php else: ?>
                <?php empty_state('No import preview', 'Upload a completed Excel attendance sheet.', 'file-earmark-arrow-up'); ?>
            <?php endif; ?>
        </div>
    </div>
<?php else: ?>
    <?php form_section('Export Existing Attendance'); ?>
        <form method="get">
            <input type="hidden" name="action" value="export">
            <input type="hidden" name="mode" value="export">
            <div class="row g-2">
                <div class="col-md-3"><?php form_group('Employee Code', form_input('employee_number', '', 'text')); ?></div>
                <div class="col-md-3"><?php form_group('Department', form_select('department_id', $departmentOptions, 'All departments')); ?></div>
                <div class="col-md-2"><?php form_group('Start Date', form_input('start_date', '', 'date')); ?></div>
                <div class="col-md-2"><?php form_group('End Date', form_input('end_date', '', 'date')); ?></div>
                <div class="col-md-2"><?php form_group('Status', form_select('status', array_map(
                    fn($s) => ['value' => $s, 'label' => humanize_enum($s)],
                    attendance_statuses()
                ), 'All statuses')); ?></div>
                <div class="col-md-3"><?php form_group('Branch', form_input('branch', '', 'text')); ?></div>
                <div class="col-md-9 d-flex gap-3 align-items-center">
                    <div class="form-check"><input class="form-check-input" type="checkbox" name="late" value="1" id="late"><label class="form-check-label" for="late">Late arrivals</label></div>
                    <div class="form-check"><input class="form-check-input" type="checkbox" name="absence" value="1" id="absence"><label class="form-check-label" for="absence">Absences</label></div>
                    <div class="form-check"><input class="form-check-input" type="checkbox" name="overtime" value="1" id="overtime"><label class="form-check-label" for="overtime">Overtime</label></div>
                </div>
            </div>
            <?= btn_submit('Download Excel Export', 'primary', '', 'file-earmark-arrow-down') ?>
        </form>
    <?php card_end(); ?>
<?php endif; ?>
<?php layout_footer(); ?>
