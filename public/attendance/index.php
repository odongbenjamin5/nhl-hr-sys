<?php
/**
 * Attendance dashboard.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/components.php';
require_once __DIR__ . '/../../includes/layout.php';

start_session();
require_login();

$today = today_date();
$summary = [
    'today' => (int) db_fetch_scalar(
        "SELECT COUNT(*) FROM attendance_records WHERE attendance_date = ?",
        [$today]
    ),
    'present' => (int) db_fetch_scalar(
        "SELECT COUNT(*) FROM attendance_records WHERE attendance_date = ? AND status IN ('PRESENT','LATE','OVERTIME')",
        [$today]
    ),
    'absent' => (int) db_fetch_scalar(
        "SELECT COUNT(*) FROM attendance_records WHERE attendance_date = ? AND status = 'ABSENT'",
        [$today]
    ),
    'late' => (int) db_fetch_scalar(
        "SELECT COUNT(*) FROM attendance_records WHERE attendance_date = ? AND status = 'LATE'",
        [$today]
    ),
    'overtime' => (int) db_fetch_scalar(
        "SELECT COUNT(*) FROM attendance_records WHERE attendance_date = ? AND status = 'OVERTIME'",
        [$today]
    ),
];
$recent = db_fetch_all(
    "SELECT ar.*, e.employee_number, e.first_name, e.last_name, d.name AS department_name
     FROM attendance_records ar
     JOIN employees e ON e.id = ar.employee_id
     LEFT JOIN departments d ON d.id = e.department_id
     ORDER BY ar.attendance_date DESC, ar.updated_at DESC, ar.id DESC
     LIMIT 10"
);

layout_header('Attendance Dashboard', 'Daily attendance overview');
page_header(
    'Attendance Dashboard',
    'Record, import, review and export employee attendance',
    btn('Record Attendance', '/attendance/record.php', 'primary', 'sm', 'clock')
        . btn('Excel Import', '/attendance/excel.php?mode=import', 'outline-primary', 'sm', 'file-earmark-arrow-up')
        . btn('Excel Export', '/attendance/excel.php?mode=export', 'outline-secondary', 'sm', 'file-earmark-arrow-down')
);
?>
<div class="row row-cols-1 row-cols-sm-2 row-cols-lg-5 g-3 mb-3">
    <div class="col"><?php stat_card('Today Records', num($summary['today']), 'calendar-check', 'primary'); ?></div>
    <div class="col"><?php stat_card('Present', num($summary['present']), 'check-circle', 'success'); ?></div>
    <div class="col"><?php stat_card('Absent', num($summary['absent']), 'x-circle', 'danger'); ?></div>
    <div class="col"><?php stat_card('Late', num($summary['late']), 'clock-history', 'warning'); ?></div>
    <div class="col"><?php stat_card('Overtime', num($summary['overtime']), 'clock', 'info'); ?></div>
</div>

<?php
card_start('Recent Attendance', '', true);
if (empty($recent)):
    empty_state('No attendance records', 'Record attendance or import an Excel sheet.', 'calendar-check');
else:
    table_start(['Date', 'Employee', 'Department', 'Check In', 'Check Out', 'Status', 'Source']);
    foreach ($recent as $row):
        ?>
        <tr>
            <td><?= e(fmt_date($row['attendance_date'])) ?></td>
            <td>
                <div class="fw-semibold"><?= e($row['first_name'] . ' ' . $row['last_name']) ?></div>
                <div class="text-muted small"><code><?= e($row['employee_number']) ?></code></div>
            </td>
            <td><?= e($row['department_name'] ?: '—') ?></td>
            <td><?= e($row['check_in'] ?: '—') ?></td>
            <td><?= e($row['check_out'] ?: '—') ?></td>
            <td><?= badge(humanize_enum($row['status']), $row['status'] === 'ABSENT' ? 'danger' : 'primary') ?></td>
            <td><?= e(humanize_enum($row['source'])) ?></td>
        </tr>
        <?php
    endforeach;
    table_end();
endif;
card_end();
layout_footer();
