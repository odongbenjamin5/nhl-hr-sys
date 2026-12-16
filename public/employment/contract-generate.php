<?php
/**
 * Generate Contract - fill a contract template with a specific employee's
 * data and produce a printable, downloadable, and recordable contract.
 *
 * Flow:
 *   1. Pick employee + template (+ dates, signatory) -> Preview
 *   2. Preview shows the filled contract; actions:
 *        - Download as PDF or Word (.doc)
 *        - Record Contract (saves an immutable PDF in Contract history)
 *        - Print
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/components.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../includes/contract_documents.php';

start_session();
require_login();

// ---------------------------------------------------------------------
// POST handling (preview / export / record)
// ---------------------------------------------------------------------
$posted = [];
$isPreview = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verify_csrf()) {
    $posted = [
        'employee_id'   => (int) post('employee_id'),
        'template_id'   => (int) post('template_id'),
        'contract_type' => trim(post('contract_type', '')),
        'start_date'    => trim(post('start_date', '')),
        'end_date'      => trim(post('end_date', '')),
        'signed_by'     => trim(post('signed_by', current_user_name())),
    ];
    $employee = db_fetch_one(
        "SELECT * FROM employees
         WHERE id = ? AND employment_status IN ('ACTIVE','PROBATION','ON_LEAVE','SUSPENDED')",
        [$posted['employee_id']]
    );
    $template = db_fetch_one(
        "SELECT * FROM contract_templates WHERE id = ? AND is_active = 1",
        [$posted['template_id']]
    );
    if (!$employee) {
        redirect_with_error('/employment/contract-generate.php', 'Select an active employee to generate a contract.');
    }
    if (!$template) {
        redirect_with_error('/employment/contract-generate.php', 'Select an active contract template.');
    }
    if ($posted['contract_type'] === '') {
        $posted['contract_type'] = $employee['contract_type'] ?: 'PERMANENT';
    }
    if ($posted['start_date'] === '') {
        $posted['start_date'] = $employee['contract_start_date'] ?: ($employee['employment_date'] ?: '');
    }
    if ($posted['end_date'] === '') {
        $posted['end_date'] = $employee['contract_end_date'] ?: '';
    }
    if ($posted['signed_by'] === '') {
        $posted['signed_by'] = current_user_name();
    }
    $validationError = contract_submission_error(
        $posted['employee_id'],
        $posted['template_id'],
        $posted['contract_type'],
        $posted['start_date'],
        $posted['end_date'],
        $posted['signed_by']
    );
    if ($validationError !== null) {
        redirect_with_error('/employment/contract-generate.php', $validationError);
    }

    $company = db_fetch_one("SELECT * FROM company LIMIT 1") ?: [];
    $vars = contract_template_vars(
        $employee,
        $company,
        $posted['contract_type'],
        $posted['start_date'],
        $posted['end_date'],
        $posted['signed_by']
    );
    $filled = fill_contract_template($template['body'], $vars);
    $documentHtml = contract_document_html($vars, $filled);

    if (post('do') === 'record') {
        $documentPath = null;
        try {
            $documentPath = contract_save_pdf($documentHtml);
            db_transaction(function () use ($posted, $employee, $template, $documentPath): void {
                db_insert(
                    "INSERT INTO contracts (employee_id, contract_type, start_date, end_date, document_path, signed_by, notes, created_by_user_id)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
                    [
                        $posted['employee_id'],
                        $posted['contract_type'],
                        $posted['start_date'],
                        $posted['end_date'] ?: null,
                        $documentPath,
                        $posted['signed_by'],
                        'Generated from contract template: ' . $template['name'],
                        current_user_id(),
                    ]
                );
                db_execute(
                    "UPDATE employees SET contract_type = ?, contract_start_date = ?, contract_end_date = ? WHERE id = ?",
                    [$posted['contract_type'], $posted['start_date'], $posted['end_date'] ?: null, $posted['employee_id']]
                );
                log_audit(
                    'CREATE',
                    'contract',
                    null,
                    "Generated {$posted['contract_type']} contract from '{$template['name']}' for {$employee['employee_number']}"
                );
            });
        } catch (Throwable $ex) {
            if ($documentPath !== null) {
                contract_remove_pdf($documentPath);
            }
            error_log('Generated contract recording failed: ' . $ex->getMessage());
            redirect_with_error('/employment/contract-generate.php', 'Generated contract could not be saved. No changes were recorded.');
        }

        set_flash('success', 'Contract PDF saved in the employee contract history.');
        redirect('/employment/contracts.php');
    }

    if (post('export') === 'pdf') {
        try {
            $pdfBytes = contract_pdf_bytes($documentHtml);
        } catch (Throwable $ex) {
            error_log('Contract PDF download failed: ' . $ex->getMessage());
            redirect_with_error('/employment/contract-generate.php', 'The contract PDF could not be generated.');
        }
        $filename = 'Contract_' . preg_replace('/[^A-Za-z0-9_-]/', '', $employee['employee_number']) . '_' . date('Ymd') . '.pdf';
        header('Content-Type: application/pdf');
        header('Content-Length: ' . strlen($pdfBytes));
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: private, no-store');
        echo $pdfBytes;
        exit;
    }

    if (post('export') === 'doc') {
        $filename = 'Contract_' . preg_replace('/[^A-Za-z0-9_-]/', '', $employee['employee_number']) . '_' . date('Ymd') . '.doc';
        header('Content-Type: application/msword; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        echo $documentHtml;
        exit;
    }

    $isPreview = true;
}

// ---------------------------------------------------------------------
// Load selections
// ---------------------------------------------------------------------
$employees = db_fetch_all(
    "SELECT e.*, d.name AS department_name, p.title AS position_title
     FROM employees e
     LEFT JOIN departments d ON d.id = e.department_id
     LEFT JOIN positions p ON p.id = e.position_id
     WHERE e.employment_status IN ('ACTIVE','PROBATION','ON_LEAVE','SUSPENDED')
     ORDER BY e.employee_number"
);
$templates = db_fetch_all("SELECT * FROM contract_templates WHERE is_active = 1 ORDER BY is_default DESC, name");

$prefillEmpId = (int) ($posted['employee_id'] ?? query('employee_id', 0));
$selectedEmployee = null;
foreach ($employees as $employeeOption) {
    if ((int) $employeeOption['id'] === $prefillEmpId) {
        $selectedEmployee = $employeeOption;
        break;
    }
}

$empOptions = array_map(fn($e) => [
    'value' => $e['id'],
    'label' => $e['employee_number'] . ' — ' . $e['first_name'] . ' ' . $e['last_name'],
    'selected' => $prefillEmpId === (int)$e['id'],
    'data' => 'data-contract-type="' . e($e['contract_type']) . '"'
        . ' data-contract-start="' . e($e['contract_start_date'] ?? '') . '"'
        . ' data-employment-start="' . e($e['employment_date'] ?? '') . '"'
        . ' data-contract-end="' . e($e['contract_end_date'] ?? '') . '"',
], $employees);
$tplOptions = array_map(fn($t) => [
    'value' => $t['id'],
    'label' => $t['name'] . ($t['is_default'] ? ' (default)' : ''),
    'selected' => isset($posted['template_id'])
        ? (int) $posted['template_id'] === (int) $t['id']
        : (bool) $t['is_default'],
], $templates);
$typeOptions = array_map(fn($t) => [
    'value' => $t,
    'label' => humanize_enum($t),
    'selected' => $t === ($posted['contract_type'] ?? ($selectedEmployee['contract_type'] ?? 'PERMANENT')),
],
    ['PERMANENT', 'CONTRACT', 'PROBATION', 'INTERN', 'CONSULTANT']);
$startDateValue = $posted['start_date']
    ?? (($selectedEmployee['contract_start_date'] ?? '') ?: (($selectedEmployee['employment_date'] ?? '') ?: ''));
$endDateValue = $posted['end_date'] ?? (($selectedEmployee['contract_end_date'] ?? '') ?: '');
$signedByValue = $posted['signed_by'] ?? current_user_name();

// ---------------------------------------------------------------------
layout_header('Generate Contract', 'Fill a template with employee data');
page_header('Generate Contract', 'Generate a printable or downloadable contract from a template',
    btn('Manage Templates', '/employment/contract-templates.php', 'outline-secondary', 'sm', 'file-earmark-ruled-fill')
    . btn('Contract History', '/employment/contracts.php', 'outline-secondary', 'sm', 'clock-history'));
?>
<div class="row g-3">
    <div class="col-lg-4">
        <?php form_section('1. Choose Employee & Template'); ?>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="do" value="preview">
                <?php form_group('Employee', form_select('employee_id', $empOptions, 'Select…'), true); ?>
                <?php form_group('Contract Template', form_select('template_id', $tplOptions, 'Select…'), true); ?>
                <?php form_group('Contract Type', form_select('contract_type', $typeOptions)); ?>
                <div class="row g-2">
                    <div class="col-6"><?php form_group('Start Date', form_input('start_date', $startDateValue, 'date', true), true, 'Prefilled from the employee contract or employment date.'); ?></div>
                    <div class="col-6"><?php form_group('End Date', form_input('end_date', $endDateValue, 'date'), false, 'Prefilled from the employee contract; blank for permanent.'); ?></div>
                </div>
                <?php form_group('Signed By', form_input('signed_by', $signedByValue, 'text', true), true, 'Defaults to your account name; enter the authorized signatory.'); ?>
                <?= btn_submit('Generate Preview', 'primary', '', 'file-earmark-arrow-down-fill') ?>
            </form>
        <?php card_end(); ?>
    </div>

    <div class="col-lg-8">
        <?php if ($isPreview): ?>
        <?php card_start('2. Preview: ' . e($template['name']) . ' — ' . e($employee['first_name'] . ' ' . $employee['last_name'])); ?>
            <div class="border rounded p-4 bg-white" style="font-size:13px;">
                <div class="text-center mb-3">
                    <div class="fw-bold fs-5" style="color:var(--nhl-primary); letter-spacing:2px;"><?= e($vars['company_name']) ?></div>
                    <div class="text-muted small"><?= e($vars['company_address']) ?></div>
                </div>
                <hr>
                <?= contract_body_html($filled) ?>
                <div class="row mt-4 pt-3">
                    <div class="col-6 text-center small text-muted border-top d-inline-block">_______________________<br><?= e($vars['signed_by']) ?><br>For: <?= e($vars['company_name']) ?></div>
                    <div class="col-6 text-center small text-muted">_______________________<br><?= e($vars['employee_name']) ?><br>Employee: <?= e($vars['employee_number']) ?></div>
                </div>
            </div>
            <div class="d-flex gap-2 mt-3 flex-wrap">
                <form method="post">
                    <?= csrf_field() ?>
                    <?php foreach ($posted as $k => $v): ?><input type="hidden" name="<?= e($k) ?>" value="<?= e($v) ?>"><?php endforeach; ?>
                    <input type="hidden" name="export" value="pdf">
                    <input type="hidden" name="do" value="preview">
                    <?= btn_submit('Download as PDF', 'success', '', 'file-earmark-pdf-fill') ?>
                </form>
                <form method="post">
                    <?= csrf_field() ?>
                    <?php foreach ($posted as $k => $v): ?><input type="hidden" name="<?= e($k) ?>" value="<?= e($v) ?>"><?php endforeach; ?>
                    <input type="hidden" name="export" value="doc">
                    <input type="hidden" name="do" value="preview">
                    <?= btn_submit('Download as Word (.doc)', 'success', '', 'file-earmark-word-fill') ?>
                </form>
                <form method="post" onsubmit="return confirm('Record this contract in Contract History and update the employee contract fields?');">
                    <?= csrf_field() ?>
                    <?php foreach ($posted as $k => $v): ?><input type="hidden" name="<?= e($k) ?>" value="<?= e($v) ?>"><?php endforeach; ?>
                    <input type="hidden" name="do" value="record">
                    <?= btn_submit('Record Contract', 'primary', '', 'save') ?>
                </form>
                <button type="button" class="btn btn-outline-secondary" onclick="window.print()"><i class="bi bi-printer-fill"></i> Print</button>
            </div>
        <?php card_end(); ?>
        <?php else: ?>
        <?php card_start('2. Preview'); ?>
            <?php empty_state('Nothing to preview yet', 'Choose an employee and a template, then Generate Preview.', 'file-earmark'); ?>
        <?php card_end(); ?>
        <?php endif; ?>
    </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const employeeSelect = document.querySelector('select[name="employee_id"]');
    const contractType = document.querySelector('select[name="contract_type"]');
    const startDate = document.querySelector('input[name="start_date"]');
    const endDate = document.querySelector('input[name="end_date"]');
    if (!employeeSelect || !contractType || !startDate || !endDate) return;

    employeeSelect.addEventListener('change', function () {
        const option = employeeSelect.selectedOptions[0];
        if (!option || !option.value) return;
        contractType.value = option.dataset.contractType || 'PERMANENT';
        startDate.value = option.dataset.contractStart || option.dataset.employmentStart || '';
        endDate.value = option.dataset.contractEnd || '';
    });
});
</script>
<style>
@media print {
    .sidebar, .topbar, .no-print, .btn, form.d-inline, .card-header form { display: none !important; }
    .main { margin-left: 0 !important; }
    .page-content { padding: 0 !important; }
    body { background: white !important; }
}
</style>
<?php layout_footer(); ?>
