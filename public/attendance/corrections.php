<?php
/**
 * Authorized attendance corrections for HR administrators.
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
require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verify_csrf()) {
    $recordId = (int) post('record_id', 0);
    $record = db_fetch_one(
        "SELECT ar.*, e.employee_number
         FROM attendance_records ar JOIN employees e ON e.id = ar.employee_id
         WHERE ar.id = ? FOR UPDATE",
        [$recordId]
    );
    if (!$record) redirect_with_error('/attendance/corrections.php', 'Attendance record not found.');
    if ((int) $record['is_locked'] === 1 || $record['payroll_period_id'] !== null) {
        redirect_with_error('/attendance/corrections.php', 'Locked payroll-related attendance cannot be corrected.');
    }

    $row = [
        'employee_id' => $record['employee_number'],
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
    $existingKeys = attendance_existing_key_map();
    unset($existingKeys[
        (int) $record['employee_id'] . '|' . $record['attendance_date'] . '|' . strtoupper($record['shift'])
    ]);
    $seen = [];
    $result = attendance_validate_row($row, attendance_employee_map(), $existingKeys, $seen);
    if (!$result['is_valid']) {
        redirect_with_error('/attendance/corrections.php?edit=' . $recordId, implode(' ', $result['errors']));
    }

    try {
        db_transaction(function () use ($record, $result): void {
            db_execute(
                "UPDATE attendance_records
                 SET attendance_date = ?, shift = ?, check_in = ?, check_out = ?, status = ?,
                     late_minutes = ?, overtime_minutes = ?, branch = ?, remarks = ?,
                     is_locked = ?, updated_by_user_id = ?
                 WHERE id = ?",
                [
                    $result['attendance_date'],
                    $result['shift'],
                    $result['check_in'],
                    $result['check_out'],
                    $result['status'],
                    $result['late_minutes'],
                    $result['overtime_minutes'],
                    $result['branch'],
                    $result['remarks'],
                    post('is_locked') ? 1 : 0,
                    current_user_id(),
                    $record['id'],
                ]
            );
            log_audit(
                'UPDATE',
                'attendance_record',
                (string) $record['id'],
                'Attendance record corrected',
                [
                    'employee_id' => $record['employee_id'],
                    'date' => $result['attendance_date'],
                    'shift' => $result['shift'],
                    'status' => $result['status'],
                    'locked' => post('is_locked') ? 1 : 0,
                ]
            );
        });
        redirect_with_success('/attendance/corrections.php', 'Attendance record corrected.');
    } catch (Throwable $ex) {
        error_log('Attendance correction failed: ' . $ex->getMessage());
        redirect_with_error('/attendance/corrections.php', 'Attendance correction could not be saved.');
    }
}

$editId = (int) query('edit', 0);
$editing = null;
if ($editId > 0) {
    $editing = db_fetch_one(
        "SELECT ar.*, e.employee_number, e.first_name, e.last_name
         FROM attendance_records ar JOIN employees e ON e.id = ar.employee_id
         WHERE ar.id = ?",
        [$editId]
    );
}

$search = trim((string) query('search', ''));
$startDate = trim((string) query('start_date', ''));
$endDate = trim((string) query('end_date', ''));
$where = [];
$params = [];
if ($search !== '') {
    $where[] = "(e.employee_number LIKE ? OR e.first_name LIKE ? OR e.last_name LIKE ?)";
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like);
}
if ($startDate !== '' && is_valid_date($startDate)) {
    $where[] = 'ar.attendance_date >= ?';
    $params[] = $startDate;
}
if ($endDate !== '' && is_valid_date($endDate)) {
    $where[] = 'ar.attendance_date <= ?';
    $params[] = $endDate;
}
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$totalRows = (int) db_fetch_scalar(
    "SELECT COUNT(*) FROM attendance_records ar JOIN employees e ON e.id = ar.employee_id$whereSql",
    $params
);
$state = report_page_state($totalRows);
$limit = report_limit_sql($state);
$records = db_fetch_all(
    "SELECT ar.*, e.employee_number, e.first_name, e.last_name
     FROM attendance_records ar JOIN employees e ON e.id = ar.employee_id
     $whereSql
     ORDER BY ar.attendance_date DESC, ar.updated_at DESC
     $limit",
    $params
);
$auditHistory = db_fetch_all(
    "SELECT * FROM audit_logs
     WHERE entity = 'attendance_record'
     ORDER BY created_at DESC, id DESC
     LIMIT 10"
);

layout_header('Attendance Corrections', 'Admin-only attendance correction');
page_header('Attendance Corrections', 'Correct attendance records without overwriting locked payroll-related records');
?>
<form method="get" class="card card-body shadow-sm mb-3 no-print">
    <div class="row g-2 align-items-end">
        <div class="col-md-4"><label class="form-label small text-muted mb-1">Search</label><input type="text" name="search" class="form-control" value="<?= e($search) ?>" placeholder="Employee name or number"></div>
        <div class="col-md-3"><label class="form-label small text-muted mb-1">From</label><input type="date" name="start_date" class="form-control" value="<?= e($startDate) ?>"></div>
        <div class="col-md-3"><label class="form-label small text-muted mb-1">Through</label><input type="date" name="end_date" class="form-control" value="<?= e($endDate) ?>"></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Rows</label><select name="per_page" class="form-select"><?php foreach ([5, 10, 25, 50, 100] as $size): ?><option value="<?= $size ?>" <?= $state['per_page'] === $size ? 'selected' : '' ?>><?= $size ?></option><?php endforeach; ?><option value="all" <?= $state['per_page'] === 0 ? 'selected' : '' ?>>All</option></select></div>
        <div class="col-auto"><button type="submit" class="btn btn-primary">Apply Filters</button><a href="<?= e(app_url('/attendance/corrections.php')) ?>" class="btn btn-outline-secondary">Clear</a></div>
    </div>
</form>

<?php if ($editing): ?>
    <?php form_section('Correct Attendance: ' . e($editing['first_name'] . ' ' . $editing['last_name'])); ?>
        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="record_id" value="<?= (int) $editing['id'] ?>">
            <div class="row g-2">
                <div class="col-md-3"><?php form_group('Date', form_input('attendance_date', $editing['attendance_date'], 'date', true), true); ?></div>
                <div class="col-md-2"><?php form_group('Check In', form_input('check_in', $editing['check_in'] ?? '', 'time')); ?></div>
                <div class="col-md-2"><?php form_group('Check Out', form_input('check_out', $editing['check_out'] ?? '', 'time')); ?></div>
                <div class="col-md-2"><?php form_group('Shift', form_select('shift', [
                    ['value' => 'DEFAULT', 'label' => 'Default', 'selected' => $editing['shift'] === 'DEFAULT'],
                    ['value' => 'DAY', 'label' => 'Day', 'selected' => $editing['shift'] === 'DAY'],
                    ['value' => 'NIGHT', 'label' => 'Night', 'selected' => $editing['shift'] === 'NIGHT'],
                ])); ?></div>
                <div class="col-md-3"><?php form_group('Status', form_select('status', array_map(
                    fn($s) => ['value' => $s, 'label' => humanize_enum($s), 'selected' => $editing['status'] === $s],
                    attendance_statuses()
                ))); ?></div>
                <div class="col-md-3"><?php form_group('Late Minutes', form_input('late_minutes', (string) $editing['late_minutes'], 'number', false, '', 'min="0"')); ?></div>
                <div class="col-md-3"><?php form_group('Overtime Minutes', form_input('overtime_minutes', (string) $editing['overtime_minutes'], 'number', false, '', 'min="0"')); ?></div>
                <div class="col-md-3"><?php form_group('Branch', form_input('branch', $editing['branch'] ?? '', 'text')); ?></div>
                <div class="col-md-3">
                    <div class="form-check mt-4">
                        <input class="form-check-input" type="checkbox" name="is_locked" value="1" id="is_locked" <?= $editing['is_locked'] ? 'checked' : '' ?>>
                        <label class="form-check-label" for="is_locked">Lock record</label>
                    </div>
                </div>
                <div class="col-12"><?php form_group('Remarks', form_textarea('remarks', $editing['remarks'] ?? '')); ?></div>
            </div>
            <?= btn_submit('Save Correction', 'primary', '', 'save') ?>
            <?= btn('Cancel', '/attendance/corrections.php', 'outline-secondary') ?>
        </form>
    <?php card_end(); ?>
<?php endif; ?>

<?php
card_start('Attendance Records', '', true);
if (empty($records)):
    empty_state('No attendance records', 'Adjust filters.', 'calendar-check');
else:
    table_start(['Date', 'Employee', 'Shift', 'Status', 'Check In', 'Check Out', 'Locked', 'Action']);
    foreach ($records as $record):
        ?>
        <tr>
            <td><?= e(fmt_date($record['attendance_date'])) ?></td>
            <td><div class="fw-semibold"><?= e($record['first_name'] . ' ' . $record['last_name']) ?></div><div class="text-muted small"><code><?= e($record['employee_number']) ?></code></div></td>
            <td><?= e($record['shift']) ?></td>
            <td><?= badge(humanize_enum($record['status']), $record['status'] === 'ABSENT' ? 'danger' : 'primary') ?></td>
            <td><?= e($record['check_in'] ?: '—') ?></td>
            <td><?= e($record['check_out'] ?: '—') ?></td>
            <td><?= badge($record['is_locked'] ? 'Locked' : 'Editable', $record['is_locked'] ? 'secondary' : 'success') ?></td>
            <td><?= btn('Correct', '/attendance/corrections.php?edit=' . (int) $record['id'], 'outline-primary', 'sm', 'pencil') ?></td>
        </tr>
        <?php
    endforeach;
    table_end();
    render_report_pagination($state);
endif;
card_end();

card_start('Attendance Audit History', '', true);
if (empty($auditHistory)):
    empty_state('No audit entries', '', 'shield-check');
else:
    table_start(['Date', 'User', 'Action', 'Description']);
    foreach ($auditHistory as $entry):
        ?>
        <tr>
            <td><?= e(fmt_date($entry['created_at'], true)) ?></td>
            <td><?= e($entry['user_name'] ?: '—') ?></td>
            <td><?= badge($entry['action'], 'primary') ?></td>
            <td><?= e($entry['description'] ?: '—') ?></td>
        </tr>
        <?php
    endforeach;
    table_end();
endif;
card_end();
layout_footer();
