<?php
/**
 * Attendance Excel import history.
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

$search = trim((string) query('search', ''));
$status = query('status', '');
$templateType = query('template_type', '');
$startDate = trim((string) query('start_date', ''));
$endDate = trim((string) query('end_date', ''));
$printScope = query('print', '');
if (!in_array($status, ['', 'PREVIEW', 'IMPORTED', 'FAILED'], true)) $status = '';
if (!in_array($templateType, ['', 'DAILY', 'WEEKLY', 'MONTHLY', 'DEPARTMENT'], true)) $templateType = '';
if (($startDate !== '' && !is_valid_date($startDate))
    || ($endDate !== '' && !is_valid_date($endDate))
    || ($startDate !== '' && $endDate !== '' && $endDate < $startDate)) {
    redirect_with_error('/attendance/import-history.php', 'Enter a valid import date range.');
}

$where = [];
$params = [];
if ($search !== '') {
    $where[] = 'ai.original_file_name LIKE ?';
    $params[] = '%' . $search . '%';
}
if ($status !== '') {
    $where[] = 'ai.status = ?';
    $params[] = $status;
}
if ($templateType !== '') {
    $where[] = 'ai.template_type = ?';
    $params[] = $templateType;
}
if ($startDate !== '') {
    $where[] = 'DATE(ai.created_at) >= ?';
    $params[] = $startDate;
}
if ($endDate !== '') {
    $where[] = 'DATE(ai.created_at) <= ?';
    $params[] = $endDate;
}
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$totalRows = (int) db_fetch_scalar("SELECT COUNT(*) FROM attendance_imports ai$whereSql", $params);
$state = report_page_state($totalRows);
$limit = report_limit_sql($state, '', $printScope);
$imports = db_fetch_all(
    "SELECT ai.*, u.name AS uploaded_by_name
     FROM attendance_imports ai
     LEFT JOIN users u ON u.id = ai.uploaded_by_user_id
     $whereSql
     ORDER BY ai.created_at DESC, ai.id DESC
     $limit",
    $params
);

$activeFilters = report_filters_active([
    'search' => 'Search',
    'status' => 'Status',
    'template_type' => 'Template',
    'start_date' => 'From',
    'end_date' => 'Through',
]);
$printAllHref = report_print_href('all');

layout_header('Attendance Import History', num($totalRows) . ' imports');
render_report_header('Attendance Excel Import History', array_values($activeFilters));
page_header('Attendance Import History', 'Review attendance Excel imports and validation results');
?>
<form method="get" class="card card-body shadow-sm mb-3 no-print">
    <div class="row g-2 align-items-end">
        <div class="col-md-3"><label class="form-label small text-muted mb-1">Search File</label><input type="text" name="search" class="form-control" value="<?= e($search) ?>"></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Status</label><select name="status" class="form-select"><option value="">All</option><?php foreach (['PREVIEW','IMPORTED','FAILED'] as $s): ?><option value="<?= $s ?>" <?= $status === $s ? 'selected' : '' ?>><?= e(humanize_enum($s)) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Template</label><select name="template_type" class="form-select"><option value="">All</option><?php foreach (['DAILY','WEEKLY','MONTHLY','DEPARTMENT'] as $t): ?><option value="<?= $t ?>" <?= $templateType === $t ? 'selected' : '' ?>><?= e(humanize_enum($t)) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">From</label><input type="date" name="start_date" class="form-control" value="<?= e($startDate) ?>"></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Through</label><input type="date" name="end_date" class="form-control" value="<?= e($endDate) ?>"></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Rows</label><select name="per_page" class="form-select"><?php foreach ([5, 10, 25, 50, 100] as $size): ?><option value="<?= $size ?>" <?= $state['per_page'] === $size ? 'selected' : '' ?>><?= $size ?></option><?php endforeach; ?><option value="all" <?= $state['per_page'] === 0 ? 'selected' : '' ?>>All</option></select></div>
        <div class="col-auto"><button type="submit" class="btn btn-primary">Apply Filters</button><a href="<?= e(app_url('/attendance/import-history.php')) ?>" class="btn btn-outline-secondary">Clear</a></div>
    </div>
</form>
<div class="mb-3 no-print"><?= render_report_print_buttons($printAllHref) ?></div>

<?php
card_start('Attendance Imports', '', true);
if (empty($imports)):
    empty_state('No attendance imports', 'Upload an attendance Excel file to create an import record.', 'file-earmark-arrow-up');
else:
    table_start(['Date', 'File', 'Template', 'Rows', 'Valid', 'Invalid', 'Duplicates', 'Imported', 'Skipped', 'Status', 'By', ['label' => 'Actions', 'class' => 'text-end']]);
    foreach ($imports as $import):
        ?>
        <tr>
            <td><?= e(fmt_date($import['created_at'], true)) ?></td>
            <td><div class="fw-semibold"><?= e($import['original_file_name']) ?></div><div class="text-muted small"><code><?= e(substr($import['file_hash'], 0, 12)) ?></code></div></td>
            <td><?= e(humanize_enum($import['template_type'])) ?></td>
            <td><?= num((int) $import['total_rows']) ?></td>
            <td><?= num((int) $import['valid_rows']) ?></td>
            <td><?= num((int) $import['invalid_rows']) ?></td>
            <td><?= num((int) $import['duplicate_rows']) ?></td>
            <td><?= num((int) $import['imported_rows']) ?></td>
            <td><?= num((int) $import['skipped_rows']) ?></td>
            <td><?= badge(humanize_enum($import['status']), $import['status'] === 'IMPORTED' ? 'success' : ($import['status'] === 'FAILED' ? 'danger' : 'warning')) ?></td>
            <td><?= e($import['uploaded_by_name'] ?: '—') ?></td>
            <td class="text-end">
                <a href="<?= e(app_url('/attendance/excel.php?mode=import&import_id=' . (int) $import['id'])) ?>" class="btn btn-outline-secondary btn-sm"><i class="bi bi-eye"></i></a>
                <?php if ((int) $import['invalid_rows'] + (int) $import['duplicate_rows'] > 0): ?>
                    <a href="<?= e(app_url('/attendance/excel.php?action=errors&import_id=' . (int) $import['id'])) ?>" class="btn btn-outline-danger btn-sm"><i class="bi bi-download"></i> Errors</a>
                <?php endif; ?>
            </td>
        </tr>
        <?php
    endforeach;
    table_end();
    if ($printScope !== 'all') render_report_pagination($state);
endif;
card_end();
render_report_auto_print();
layout_footer();
