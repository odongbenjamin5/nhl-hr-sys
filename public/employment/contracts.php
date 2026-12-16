<?php
/**
 * Contracts - list + record.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/components.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/../../includes/reporting.php';
require_once __DIR__ . '/../../includes/contract_documents.php';

start_session();
require_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verify_csrf()) {
    $empId = (int) post('employee_id');
    $type = post('contract_type', 'PERMANENT');
    $start = post('start_date');
    $end = post('end_date') ?: null;
    $signedBy = trim(post('signed_by', ''));
    $notes = trim(post('notes', ''));

    if (!$empId || !in_array($type, ['PERMANENT', 'CONTRACT', 'PROBATION', 'INTERN', 'CONSULTANT'], true)
        || !is_valid_date($start) || ($end && (!is_valid_date($end) || $end < $start))
        || ($type === 'CONTRACT' && !$end)) {
        redirect_with_error('/employment/contracts.php', 'Select an employee, a valid contract type and date range; fixed-term contracts need an end date.');
    }

    $emp = db_fetch_one("SELECT employee_number, first_name, last_name FROM employees WHERE id = ?", [$empId]);
    if (!$emp) redirect_with_error('/employment/contracts.php', 'Employee not found.');

    $docPath = null;
    if (isset($_FILES['document']) && $_FILES['document']['error'] === UPLOAD_ERR_OK) {
        $docPath = save_document($_FILES['document'], 'contract_' . $emp['employee_number']);
    }

    try {
        db_transaction(function () use ($empId, $type, $start, $end, $docPath, $signedBy, $notes, $emp): void {
            db_insert(
                "INSERT INTO contracts (employee_id, contract_type, start_date, end_date, document_path, signed_by, notes, created_by_user_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
                [$empId, $type, $start, $end, $docPath, $signedBy, $notes, current_user_id()]
            );
            db_execute(
                "UPDATE employees SET contract_type = ?, contract_start_date = ?, contract_end_date = ? WHERE id = ?",
                [$type, $start, $end, $empId]
            );
            log_audit('CREATE', 'contract', null, "Recorded contract for {$emp['employee_number']} ($type)");
        });
    } catch (Throwable $ex) {
        error_log('Contract recording failed: ' . $ex->getMessage());
        redirect_with_error('/employment/contracts.php', 'Contract could not be recorded. Please try again.');
    }
    redirect_with_success('/employment/contracts.php', 'Contract recorded.');
}

$search = trim((string) query('search', ''));
$contractType = query('contract_type', '');
$startDate = trim((string) query('start_date', ''));
$endDate = trim((string) query('end_date', ''));
$endDateFrom = trim((string) query('end_date_from', ''));
$endDateTo = trim((string) query('end_date_to', ''));
$expiry = query('expiry', '');
$format = query('format', '');
$printScope = query('print', '');
$expiryWarningDays = (int) (db_fetch_scalar("SELECT document_expiry_warning_days FROM company LIMIT 1") ?: 30);
if ($expiryWarningDays < 1) $expiryWarningDays = 30;
if (!in_array($contractType, ['', 'PERMANENT', 'CONTRACT', 'PROBATION', 'INTERN', 'CONSULTANT'], true)) $contractType = '';
if (!in_array($expiry, ['', 'soon'], true)) $expiry = '';
if (($startDate && !is_valid_date($startDate)) || ($endDate && !is_valid_date($endDate))
    || ($startDate && $endDate && $endDate < $startDate)
    || ($endDateFrom && !is_valid_date($endDateFrom)) || ($endDateTo && !is_valid_date($endDateTo))
    || ($endDateFrom && $endDateTo && $endDateTo < $endDateFrom)) {
    redirect_with_error('/employment/contracts.php', 'Enter a valid contract date range.');
}
$where = [];
$params = [];
if ($search !== '') {
    $where[] = '(e.employee_number LIKE ? OR e.first_name LIKE ? OR e.last_name LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like);
}
if ($contractType !== '') { $where[] = 'c.contract_type = ?'; $params[] = $contractType; }
if ($startDate !== '') { $where[] = 'c.start_date >= ?'; $params[] = $startDate; }
if ($endDate !== '') { $where[] = 'c.start_date <= ?'; $params[] = $endDate; }
if ($endDateFrom !== '') { $where[] = 'c.end_date >= ?'; $params[] = $endDateFrom; }
if ($endDateTo !== '') { $where[] = 'c.end_date <= ?'; $params[] = $endDateTo; }
if ($expiry === 'soon') {
    $where[] = "c.end_date >= CURDATE() AND c.end_date <= DATE_ADD(CURDATE(), INTERVAL $expiryWarningDays DAY)";
}
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$totalRows = (int) db_fetch_scalar(
    "SELECT COUNT(*) FROM contracts c JOIN employees e ON e.id = c.employee_id$whereSql",
    $params
);
$state = report_page_state($totalRows);
$limit = report_limit_sql($state, $format, $printScope);
$contracts = db_fetch_all(
    "SELECT c.*, e.employee_number, e.first_name, e.last_name, u.name AS created_by_name
     FROM contracts c JOIN employees e ON e.id = c.employee_id
     LEFT JOIN users u ON u.id = c.created_by_user_id
    $whereSql
    ORDER BY c.start_date DESC, c.id DESC$limit",
    $params
);

if ($format === 'csv') {
    header('Content-Type:text/csv;charset=utf-8');
    header('Content-Disposition:attachment;filename="nhl_contract_report_' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['Employee #', 'Employee', 'Type', 'Start', 'End', 'Signed By', 'Recorded By', 'Recorded At', 'Notes', 'Document'], ',', '"', '\\');
    foreach ($contracts as $c) {
       fputcsv($out, [
           csv_safe_text($c['employee_number']), csv_safe_text($c['first_name'] . ' ' . $c['last_name']),
           csv_safe_text($c['contract_type']), $c['start_date'], $c['end_date'],
           csv_safe_text($c['signed_by']), csv_safe_text($c['created_by_name']), $c['created_at'],
           csv_safe_text($c['notes']), csv_safe_text($c['document_path']),
       ], ',', '"', '\\');
    }
    fclose($out);
    exit;
}

$employees = db_fetch_all("SELECT id, employee_number, first_name, last_name FROM employees ORDER BY employee_number");

$empOptions = array_map(fn($e) => [
    'value' => $e['id'],
    'label' => $e['employee_number'] . ' â€” ' . $e['first_name'] . ' ' . $e['last_name'],
], $employees);

$typeOptions = array_map(fn($t) => ['value' => $t, 'label' => humanize_enum($t), 'selected' => $t === 'PERMANENT'],
    ['PERMANENT', 'CONTRACT', 'PROBATION', 'INTERN', 'CONSULTANT']);

layout_header('Contracts', $totalRows . ' contracts');
render_report_header('Contract Register', array_values(report_filters_active([
    'search' => 'Search',
    'contract_type' => 'Contract type',
    'start_date' => 'Start from',
    'end_date' => 'Start through',
    'end_date_from' => 'End from',
    'end_date_to' => 'End through',
    'expiry' => 'Expiry status',
])));
page_header('Contracts', 'Track contract history per employee',
    btn('Generate from Template', '/employment/contract-generate.php', 'primary', 'sm', 'file-earmark-arrow-down-fill')
    . btn('Manage Templates', '/employment/contract-templates.php', 'outline-secondary', 'sm', 'file-earmark-ruled-fill')
    . btn('Renew / Terminate', '/employment/contract-lifecycle.php', 'outline-secondary', 'sm', 'arrow-repeat'));
?>
<form method="get" class="card card-body shadow-sm mb-3 no-print">
    <div class="row g-2 align-items-end">
        <div class="col-md-3"><label class="form-label small text-muted mb-1">Search</label><input type="text" name="search" class="form-control" value="<?= e($search) ?>" placeholder="Employee or number"></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Type</label><select name="contract_type" class="form-select"><option value="">All</option><?php foreach (['PERMANENT','CONTRACT','PROBATION','INTERN','CONSULTANT'] as $t): ?><option value="<?= $t ?>" <?= $contractType === $t ? 'selected' : '' ?>><?= e(humanize_enum($t)) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Start From</label><input type="date" name="start_date" class="form-control" value="<?= e($startDate) ?>"></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Start Through</label><input type="date" name="end_date" class="form-control" value="<?= e($endDate) ?>"></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">End From</label><input type="date" name="end_date_from" class="form-control" value="<?= e($endDateFrom) ?>"></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">End Through</label><input type="date" name="end_date_to" class="form-control" value="<?= e($endDateTo) ?>"></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Expiry</label><select name="expiry" class="form-select"><option value="">All</option><option value="soon" <?= $expiry === 'soon' ? 'selected' : '' ?>>Expiring within <?= $expiryWarningDays ?> days</option></select></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Rows</label><select name="per_page" class="form-select"><?php foreach ([5, 10, 25, 50, 100] as $size): ?><option value="<?= $size ?>" <?= $state['per_page'] === $size ? 'selected' : '' ?>><?= $size ?></option><?php endforeach; ?><option value="all" <?= $state['per_page'] === 0 ? 'selected' : '' ?>>All</option></select></div>
        <div class="col-auto"><button type="submit" class="btn btn-primary">Apply Filters</button><a href="<?= e(app_url('/employment/contracts.php')) ?>" class="btn btn-outline-secondary">Clear</a></div>
    </div>
</form>
<div class="mb-3 no-print"><?= render_report_print_buttons(report_print_href('all'), report_export_href('csv')) ?></div>
<div class="row g-3">
    <div class="col-lg-5">
        <?php form_section('Record Contract'); ?>
            <form method="post" enctype="multipart/form-data">
                <?= csrf_field() ?>
                <?php form_group('Employee', form_select('employee_id', $empOptions, 'Selectâ€¦'), true); ?>
                <?php form_group('Type', form_select('contract_type', $typeOptions)); ?>
                <div class="row g-2">
                    <div class="col-6"><?php form_group('Start Date', form_input('start_date', '', 'date', true), true); ?></div>
                    <div class="col-6"><?php form_group('End Date', form_input('end_date', '', 'date'), false, 'Required for fixed-term contracts; blank for permanent.'); ?></div>
                </div>
                <?php form_group('Signed By', form_input('signed_by', '', 'text', false, 'e.g. HR Manager')); ?>
                <?php form_group('Contract Document (PDF/DOC)', '<input type="file" class="form-control" name="document" accept=".pdf,.doc,.docx">'); ?>
                <?php form_group('Notes', form_textarea('notes', '')); ?>
                <?= btn_submit('Record Contract', 'primary', '', 'file-earmark-plus') ?>
            </form>
        <?php card_end(); ?>
    </div>

    <div class="col-lg-7">
        <?php card_start('Contracts (' . $totalRows . ')', '', true); ?>
            <?php if (empty($contracts)): ?>
                <?php empty_state('No contracts recorded', 'Record your first contract.', 'file-earmark-text'); ?>
            <?php else: ?>
                <?php table_start(['Employee', 'Type', 'Start', 'End', 'Expiry', 'Signed By', 'Recorded By', 'Source / Notes', 'Doc']); ?>
                    <?php foreach ($contracts as $c): ?>
                        <?php $expiryState = contract_expiry_state($c['end_date'], $expiryWarningDays); ?>
                        <tr>
                            <td>
                                <a href="<?= e(app_url('/employees/profile.php?id=' . (int) $c['employee_id'])) ?>" class="text-decoration-none">
                                    <div class="fw-semibold"><?= e($c['first_name'] . ' ' . $c['last_name']) ?></div>
                                    <div class="text-muted small"><code><?= e($c['employee_number']) ?></code></div>
                                </a>
                            </td>
                            <td><?= badge(humanize_enum($c['contract_type']), 'primary') ?></td>
                            <td class="text-muted"><?= e(fmt_date($c['start_date'])) ?></td>
                            <td class="text-muted"><?= e(fmt_date($c['end_date'])) ?></td>
                            <td><?= badge($expiryState['label'], $expiryState['variant']) ?></td>
                            <td class="text-muted small"><?= e($c['signed_by'] ?: 'â€”') ?></td>
                            <td class="text-muted small"><?= e($c['created_by_name'] ?: 'â€”') ?><div><?= e(date('d M Y H:i', strtotime($c['created_at']))) ?></div></td>
                            <td class="text-muted small" title="<?= e($c['notes'] ?: '') ?>"><?= e($c['notes'] ? truncate($c['notes'], 48) : 'â€”') ?></td>
                            <td>
                                <?php if ($c['document_path']): ?>
                                    <?php if (strtolower(pathinfo($c['document_path'], PATHINFO_EXTENSION)) === 'pdf'): ?>
                                        <a href="<?= e(private_file_url($c['document_path'], true)) ?>" target="_blank" class="btn btn-outline-secondary btn-sm" aria-label="View contract PDF"><i class="bi bi-eye"></i></a>
                                    <?php endif; ?>
                                    <a href="<?= e(private_file_url($c['document_path'])) ?>" class="btn btn-outline-primary btn-sm" aria-label="Download contract"><i class="bi bi-download"></i></a>
                                <?php else: ?>
                                    â€”
                                <?php endif; ?>
                            </td>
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
