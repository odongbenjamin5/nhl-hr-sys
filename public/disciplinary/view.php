<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/components.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/../../includes/hr_modules.php';

start_session();
hr_require_disciplinary_access();
$id = (int) query('id', 0);

$case = db_fetch_one(
    "SELECT dc.*, e.employee_number, e.first_name, e.last_name,
            d.name AS department_name, cat.name AS category
     FROM disciplinary_cases dc
     JOIN employees e ON e.id = dc.employee_id
     LEFT JOIN departments d ON d.id = dc.department_id
     JOIN disciplinary_categories cat ON cat.id = dc.category_id
     WHERE dc.id = ?",
    [$id]
);
if (!$case) redirect_with_error('/disciplinary/index.php', 'Case not found.');

$caseStatusLabels = db_fetch_all(
    'SELECT status_code, label FROM disciplinary_case_statuses',
);
$caseStatusLabels = array_column($caseStatusLabels, 'label', 'status_code');
$employees = db_fetch_all(
    "SELECT id, employee_number, first_name, last_name
     FROM employees
     WHERE employment_status IN ('ACTIVE','PROBATION','ON_LEAVE','SUSPENDED')
     ORDER BY first_name, last_name"
);
$categories = db_fetch_all(
    'SELECT id, name FROM disciplinary_categories WHERE is_active = 1 ORDER BY name'
);
$history = db_fetch_all(
    'SELECT h.*, u.name AS changed_by
     FROM disciplinary_case_status_history h
     LEFT JOIN users u ON u.id = h.changed_by_user_id
     WHERE h.case_id = ? ORDER BY h.created_at',
    [$id]
);
$attachments = db_fetch_all(
    'SELECT a.*, u.name AS uploaded_by
     FROM disciplinary_case_attachments a
     LEFT JOIN users u ON u.id = a.uploaded_by_user_id
     WHERE a.case_id = ? ORDER BY a.created_at',
    [$id]
);
$actions = db_fetch_all(
    'SELECT da.*, approver.name AS approver_name,
            ed.id AS deduction_assignment_id
     FROM disciplinary_actions da
     LEFT JOIN users approver ON approver.id = da.approved_by_user_id
     LEFT JOIN employee_deductions ed ON ed.source_disciplinary_action_id = da.id
     WHERE da.case_id = ?
     ORDER BY da.created_at DESC, da.id DESC',
    [$id]
);
$disciplinaryPayrollEffects = [];
$payrollEffectRows = db_fetch_all(
    'SELECT pp.month, pp.year, pe.payroll_breakdown
     FROM payroll_entries pe
     JOIN payroll_periods pp ON pp.id = pe.payroll_period_id
     WHERE pe.employee_id = ?
     ORDER BY pp.year, pp.month',
    [(int) $case['employee_id']]
);
foreach ($payrollEffectRows as $payrollEffectRow) {
    $breakdown = json_decode($payrollEffectRow['payroll_breakdown'] ?: '[]', true) ?: [];
    foreach (($breakdown['unpaid_suspension']['effects'] ?? []) as $effect) {
        $disciplinaryPayrollEffects[(int) $effect['action_id']][] =
            period_label((int) $payrollEffectRow['month'], (int) $payrollEffectRow['year'])
            . ': ' . money($effect['amount']) . ' (' . (int) $effect['days'] . ' scheduled working days)';
    }
}
$actionHistory = db_fetch_all(
    'SELECT h.*, u.name AS changed_by
     FROM disciplinary_action_history h
     JOIN disciplinary_actions da ON da.id = h.disciplinary_action_id
     LEFT JOIN users u ON u.id = h.changed_by_user_id
     WHERE da.case_id = ?
     ORDER BY h.created_at, h.id',
    [$id]
);
$actionHistoryById = [];
foreach ($actionHistory as $event) {
    $actionHistoryById[(int) $event['disciplinary_action_id']][] = $event;
}

$actionLabels = [
    'TERMINATION' => 'Termination',
    'UNPAID_SUSPENSION' => 'Unpaid Suspension',
    'WARNING' => 'Warning',
    'MONETARY_DEDUCTION' => 'Monetary Deduction',
];

layout_header('Disciplinary Case', $case['case_reference']);
breadcrumb([
    ['label' => 'Disciplinary', 'href' => '/disciplinary/index.php'],
    ['label' => $case['case_reference']],
]);
page_header(
    'Case ' . $case['case_reference'],
    'Confidential disciplinary record',
    btn('Back', '/disciplinary/index.php', 'outline-secondary', 'sm', 'arrow-left')
);

card_start('Case Details');
detail_list([
    ['label' => 'Employee', 'value' => $case['employee_number'] . ' - ' . $case['first_name'] . ' ' . $case['last_name']],
    ['label' => 'Department', 'value' => $case['department_name'] ?: '—'],
    ['label' => 'Category', 'value' => $case['category']],
    ['label' => 'Incident Date', 'value' => fmt_date($case['incident_date'])],
    ['label' => 'Reported Date', 'value' => fmt_date($case['reported_date'])],
    ['label' => 'Description', 'value' => $case['incident_description']],
    ['label' => 'Reported By', 'value' => $case['reported_by'] ?: '—'],
    ['label' => 'Investigation', 'value' => $case['investigation_details'] ?: '—'],
    ['label' => 'Employee Response', 'value' => $case['employee_response'] ?: '—'],
    ['label' => 'Hearing', 'value' => fmt_date($case['hearing_date'])],
    ['label' => 'Outcome', 'value' => $case['hearing_outcome'] ?: '—'],
    ['label' => 'Previously Recorded Action', 'value' => $case['disciplinary_action'] ?: '—'],
    ['label' => 'Resolution', 'value' => $case['resolution'] ?: '—'],
    ['label' => 'Status', 'value' => $caseStatusLabels[$case['status']] ?? humanize_enum($case['status'])],
]);
card_end();
?>

<?php card_start('Disciplinary Actions'); ?>
<p class="text-muted small">
    Actions require HR Administrator approval. Approved deductions use the existing Other Deductions payroll flow.
    Suspension days follow the configured company workweek and exclude configured public holidays.
</p>
<?php if (!$actions): ?>
    <div class="alert alert-light border">No typed disciplinary actions have been recorded for this case.</div>
<?php else: ?>
    <?php table_start(['Action', 'Reason', 'Effective Period', 'Amount', 'Status', 'Approval / Payroll', '']); ?>
    <?php foreach ($actions as $action): ?>
        <?php
        $actionId = (int) $action['id'];
        $period = '—';
        if ($action['action_type'] === 'TERMINATION') {
            $period = 'Effective ' . fmt_date($action['effective_date']);
        } elseif ($action['action_type'] === 'UNPAID_SUSPENSION') {
            $period = fmt_date($action['start_date']) . ' - ' . fmt_date($action['end_date'])
                . ' (' . (int) $action['suspension_days'] . ' scheduled working days)';
        } elseif ($action['action_type'] === 'WARNING') {
            $period = humanize_enum($action['warning_level']) . ' warning, issued ' . fmt_date($action['action_date']);
        } elseif ($action['action_type'] === 'MONETARY_DEDUCTION') {
            $period = 'Action ' . fmt_date($action['action_date'])
                . ', payroll ' . period_label((int) date('n', strtotime($action['payroll_month'])), (int) date('Y', strtotime($action['payroll_month'])));
        }
        $payrollEffect = match ($action['action_type']) {
            'TERMINATION' => 'Employee status workflow',
            'UNPAID_SUSPENSION' => !empty($disciplinaryPayrollEffects[$actionId])
                ? implode('; ', $disciplinaryPayrollEffects[$actionId])
                : (in_array($action['status'], ['APPROVED', 'APPLIED'], true)
                    ? 'Approved; awaiting payroll calculation'
                    : 'No effect until approved'),
            'WARNING' => 'No salary or payroll effect',
            'MONETARY_DEDUCTION' => $action['deduction_assignment_id']
                ? 'Other Deductions assignment #' . (int) $action['deduction_assignment_id']
                : 'No payroll effect until approved',
            default => '—',
        };
        ?>
        <tr>
            <td class="text-nowrap"><?= e($actionLabels[$action['action_type']] ?? $action['action_type']) ?></td>
            <td><?= e($action['reason']) ?></td>
            <td><?= e($period) ?></td>
            <td><?= $action['amount'] !== null ? e(money_precise($action['amount'])) : '—' ?></td>
            <td><?= badge(humanize_enum($action['status']), $action['status'] === 'APPLIED' ? 'success' : ($action['status'] === 'APPROVED' ? 'primary' : 'secondary')) ?></td>
            <td>
                <?php if ($action['approved_by_user_id']): ?>
                    <div><?= e($action['approver_name'] ?: '—') ?></div>
                    <div class="small text-muted"><?= e(fmt_date($action['approved_at'], true)) ?></div>
                <?php else: ?>
                    <div class="small text-muted">Not approved</div>
                <?php endif; ?>
                <div class="small"><?= e($payrollEffect) ?></div>
            </td>
            <td class="text-nowrap">
                <?php if ($action['status'] === 'PENDING'): ?>
                    <form method="post" action="<?= e(app_url('/disciplinary/action.php')) ?>" class="d-inline">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="approve">
                        <input type="hidden" name="disciplinary_action_id" value="<?= $actionId ?>">
                        <button class="btn btn-sm btn-outline-success" type="submit">Approve</button>
                    </form>
                <?php endif; ?>
                <?php if (in_array($action['status'], ['PENDING', 'APPROVED', 'APPLIED'], true)): ?>
                    <form method="post" action="<?= e(app_url('/disciplinary/action.php')) ?>" class="d-inline">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="cancel">
                        <input type="hidden" name="disciplinary_action_id" value="<?= $actionId ?>">
                        <button class="btn btn-sm btn-outline-danger" type="submit">
                            <?= $action['status'] === 'APPLIED' ? 'Reverse' : 'Cancel' ?>
                        </button>
                    </form>
                <?php endif; ?>
            </td>
        </tr>
        <?php if (!empty($actionHistoryById[$actionId])): ?>
            <tr>
                <td colspan="7">
                    <details>
                        <summary class="small text-muted">Action audit history</summary>
                        <ul class="small mb-0 mt-2">
                            <?php foreach ($actionHistoryById[$actionId] as $event): ?>
                                <li>
                                    <?= e(fmt_date($event['created_at'], true)) ?>:
                                    <?= e($event['changed_by'] ?: '—') ?> —
                                    <?= e($event['previous_status'] ? humanize_enum($event['previous_status']) . ' to ' : '') ?>
                                    <?= e(humanize_enum($event['new_status'])) ?>
                                    <?= $event['comments'] ? ' - ' . e($event['comments']) : '' ?>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </details>
                </td>
            </tr>
        <?php endif; ?>
    <?php endforeach; ?>
    <?php table_end(); ?>
<?php endif; ?>

<hr>
<h6 class="fw-semibold">Record a disciplinary action</h6>
<form method="post" action="<?= e(app_url('/disciplinary/action.php')) ?>" id="disciplinary-action-form">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="create">
    <input type="hidden" name="case_id" value="<?= $id ?>">
    <div class="row g-3">
        <div class="col-md-4">
            <label class="form-label">Action Type</label>
            <select class="form-select" name="action_type" id="disciplinary-action-type" required>
                <option value="">Select...</option>
                <?php foreach ($actionLabels as $value => $label): ?>
                    <option value="<?= e($value) ?>"><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-8">
            <label class="form-label">Reason</label>
            <input class="form-control" name="reason" required maxlength="2000">
        </div>
        <div class="col-12" data-action-fields="TERMINATION" hidden>
            <label class="form-label">Effective termination date</label>
            <input class="form-control" type="date" name="effective_date" data-required>
        </div>
        <div class="col-md-6" data-action-fields="UNPAID_SUSPENSION" hidden>
            <label class="form-label">Suspension start date</label>
            <input class="form-control" type="date" name="start_date" data-required>
        </div>
        <div class="col-md-6" data-action-fields="UNPAID_SUSPENSION" hidden>
            <label class="form-label">Suspension end date</label>
            <input class="form-control" type="date" name="end_date" data-required>
        </div>
        <div class="col-12 text-muted small" data-action-fields="UNPAID_SUSPENSION" hidden>
            Scheduled working days are calculated using the configured workweek and public holidays.
        </div>
        <div class="col-md-6" data-action-fields="WARNING" hidden>
            <label class="form-label">Warning type or level</label>
            <input class="form-control" name="warning_level" maxlength="60" data-required>
        </div>
        <div class="col-md-6" data-action-fields="WARNING MONETARY_DEDUCTION" hidden>
            <label class="form-label">Action date</label>
            <input class="form-control" type="date" name="action_date" value="<?= e(today_date()) ?>" data-required>
        </div>
        <div class="col-md-4" data-action-fields="MONETARY_DEDUCTION" hidden>
            <label class="form-label">Deduction amount (UGX)</label>
            <input class="form-control" type="text" inputmode="decimal" autocomplete="off" name="amount" id="disciplinary-action-amount" data-required>
        </div>
        <div class="col-md-4" data-action-fields="MONETARY_DEDUCTION" hidden>
            <label class="form-label">Effective payroll month</label>
            <input class="form-control" type="month" name="payroll_month" data-required>
        </div>
        <div class="col-12"><?= btn_submit('Submit for Approval', 'primary', '', 'shield-check') ?></div>
    </div>
</form>
<?php card_end(); ?>

<?php card_start('Edit Case'); ?>
<form method="post" action="<?= e(app_url('/disciplinary/index.php')) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="update_case">
    <input type="hidden" name="id" value="<?= $id ?>">
    <div class="row g-3">
        <div class="col-md-4">
            <select name="employee_id" class="form-select" required>
                <?php foreach ($employees as $employee): ?>
                    <option value="<?= (int) $employee['id'] ?>" <?= (int) $employee['id'] === (int) $case['employee_id'] ? 'selected' : '' ?>>
                        <?= e($employee['employee_number'] . ' ' . $employee['first_name'] . ' ' . $employee['last_name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-4">
            <select name="category_id" class="form-select" required>
                <?php foreach ($categories as $category): ?>
                    <option value="<?= (int) $category['id'] ?>" <?= (int) $category['id'] === (int) $case['category_id'] ? 'selected' : '' ?>>
                        <?= e($category['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2"><input type="date" name="incident_date" value="<?= e($case['incident_date']) ?>" class="form-control" required></div>
        <div class="col-md-2"><input type="date" name="reported_date" value="<?= e($case['reported_date']) ?>" class="form-control" required></div>
        <div class="col-12"><textarea name="incident_description" class="form-control" required><?= e($case['incident_description']) ?></textarea></div>
        <div class="col-md-6"><input name="reported_by" value="<?= e($case['reported_by'] ?: '') ?>" class="form-control" placeholder="Reported by"></div>
        <div class="col-md-6"><textarea name="investigation_details" class="form-control" placeholder="Investigation"><?= e($case['investigation_details'] ?: '') ?></textarea></div>
        <div class="col-md-6"><textarea name="employee_response" class="form-control" placeholder="Employee response"><?= e($case['employee_response'] ?: '') ?></textarea></div>
        <div class="col-md-3"><input type="date" name="hearing_date" value="<?= e($case['hearing_date'] ?: '') ?>" class="form-control"></div>
        <div class="col-md-3"><textarea name="hearing_outcome" class="form-control" placeholder="Hearing outcome"><?= e($case['hearing_outcome'] ?: '') ?></textarea></div>
        <div class="col-md-6"><textarea name="resolution" class="form-control" placeholder="Resolution"><?= e($case['resolution'] ?: '') ?></textarea></div>
        <div class="col-12"><?= btn_submit('Save Case', 'primary', '', 'save') ?></div>
    </div>
</form>
<?php card_end(); ?>

<?php card_start('Upload Supporting Documents'); ?>
<form method="post" action="<?= e(app_url('/disciplinary/index.php')) ?>" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="upload_evidence">
    <input type="hidden" name="id" value="<?= $id ?>">
    <div class="d-flex gap-2">
        <input type="file" name="evidence" class="form-control" required>
        <?= btn_submit('Upload', 'primary', '', 'paperclip') ?>
    </div>
</form>
<?php card_end(); ?>

<?php card_start('Supporting Documents', '', true); ?>
<?php if (!$attachments): ?>
    <?php empty_state('No supporting documents', 'Upload documents to the disciplinary case.', 'paperclip'); ?>
<?php else: ?>
    <?php table_start(['File', 'Type', 'Size', 'Uploaded By', 'Date']); ?>
    <?php foreach ($attachments as $attachment): ?>
        <tr>
            <td><a href="<?= e(app_url('/disciplinary/file.php?id=' . (int) $attachment['id'])) ?>"><?= e($attachment['original_file_name']) ?></a></td>
            <td><?= e($attachment['mime_type'] ?: '—') ?></td>
            <td><?= num($attachment['file_size']) ?> bytes</td>
            <td><?= e($attachment['uploaded_by'] ?: '—') ?></td>
            <td><?= e(fmt_date($attachment['created_at'], true)) ?></td>
        </tr>
    <?php endforeach; ?>
    <?php table_end(); ?>
<?php endif; ?>
<?php card_end(); ?>

<?php card_start('Case Status History', '', true); ?>
<?php table_start(['Date', 'Previous', 'New', 'Changed By', 'Comments']); ?>
<?php foreach ($history as $event): ?>
    <tr>
        <td><?= e(fmt_date($event['created_at'], true)) ?></td>
        <td><?= e($caseStatusLabels[$event['previous_status']] ?? humanize_enum($event['previous_status'] ?: '—')) ?></td>
        <td><?= e($caseStatusLabels[$event['new_status']] ?? humanize_enum($event['new_status'])) ?></td>
        <td><?= e($event['changed_by'] ?: '—') ?></td>
        <td><?= e($event['comments'] ?: '—') ?></td>
    </tr>
<?php endforeach; ?>
<?php table_end(); ?>
<?php card_end(); ?>

<script>
document.getElementById('disciplinary-action-type').addEventListener('change', function () {
    var type = this.value;
    document.querySelectorAll('[data-action-fields]').forEach(function (section) {
        var visible = section.dataset.actionFields.split(' ').indexOf(type) !== -1;
        section.hidden = !visible;
        section.querySelectorAll('input, select, textarea').forEach(function (field) {
            field.disabled = !visible;
            field.required = visible && field.hasAttribute('data-required');
        });
    });
});

var disciplinaryAmountInput = document.getElementById('disciplinary-action-amount');
disciplinaryAmountInput.addEventListener('input', function () {
    var value = this.value;
    var cursor = this.selectionStart === null ? value.length : this.selectionStart;
    var meaningfulCharsBeforeCursor = value.slice(0, cursor).replace(/[^\d.]/g, '').length;
    var numericChars = value.replace(/[^\d.]/g, '');
    var decimalIndex = numericChars.indexOf('.');
    var whole = decimalIndex === -1 ? numericChars : numericChars.slice(0, decimalIndex);
    var fraction = decimalIndex === -1
        ? ''
        : numericChars.slice(decimalIndex + 1).replace(/\./g, '');
    var formatted = whole.replace(/\B(?=(\d{3})+(?!\d))/g, ',')
        + (decimalIndex === -1 ? '' : '.' + fraction);

    this.value = formatted;
    var formattedCursor = 0;
    var meaningfulChars = 0;
    while (formattedCursor < formatted.length && meaningfulChars < meaningfulCharsBeforeCursor) {
        if (formatted.charAt(formattedCursor) !== ',') meaningfulChars++;
        formattedCursor++;
    }
    this.setSelectionRange(formattedCursor, formattedCursor);
});

document.getElementById('disciplinary-action-form').addEventListener('submit', function () {
    disciplinaryAmountInput.value = disciplinaryAmountInput.value.replace(/,/g, '');
});
</script>
<?php layout_footer(); ?>
