<?php
/**
 * Employee Profile - comprehensive single-employee view (Bootstrap 5).
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/payroll.php';
require_once __DIR__ . '/../../includes/components.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/../../includes/reporting.php';
require_once __DIR__ . '/../../includes/hr_modules.php';
require_once __DIR__ . '/../../includes/contract_documents.php';

start_session();
require_login();

$id = (int) query('id', 0);
if ($id <= 0) redirect_with_error('/employees/index.php', 'Employee not found.');

$emp = db_fetch_one(
    "SELECT e.*, d.name AS department_name, d.code AS department_code,
            p.title AS position_title, p.code AS position_code,
            j.name AS grade_name
     FROM employees e
     LEFT JOIN departments d ON d.id = e.department_id
     LEFT JOIN positions p ON p.id = e.position_id
     LEFT JOIN job_grades j ON j.id = e.job_grade_id
     WHERE e.id = ?",
    [$id]
);
if (!$emp) redirect_with_error('/employees/index.php', 'Employee not found.');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verify_csrf() && post('action') === 'update_payroll_settings') {
    $effectiveDateValue = post('effective_date', '');
    if (!is_scalar($effectiveDateValue)) {
        redirect_with_error("/employees/profile.php?id=$id", 'Invalid payroll settings effective date.');
    }
    $effectiveDate = trim((string) $effectiveDateValue);
    foreach (['paye_applicable', 'nssf_applicable'] as $field) {
        $value = post($field);
        if ($value !== null && !is_scalar($value)) {
            redirect_with_error("/employees/profile.php?id=$id", 'Invalid payroll tax setting.');
        }
    }
    $payeApplicable = post('paye_applicable', 'NO') === 'YES' ? 1 : 0;
    $nssfApplicable = post('nssf_applicable', 'NO') === 'YES' ? 1 : 0;
    if (!is_valid_date($effectiveDate)) {
        redirect_with_error("/employees/profile.php?id=$id", 'Enter a valid payroll settings effective date.');
    }
    try {
        $taxApplicabilityInput = post('tax_applicability', []);
        if (!is_array($taxApplicabilityInput)) {
            throw new DomainException('Invalid statutory tax settings.');
        }
        foreach ($taxApplicabilityInput as $taxCode => $value) {
            if (!is_string($taxCode) || !is_scalar($value) || !in_array((string) $value, ['0', '1'], true)) {
                throw new DomainException('Invalid statutory tax settings.');
            }
        }
        $taxApplicability = [];
        foreach (load_other_salary_tax_types($effectiveDate) as $taxType) {
            $type = (string) $taxType['tax_type'];
            $taxApplicability[$type] = isset($taxApplicabilityInput[$type])
                && is_scalar($taxApplicabilityInput[$type])
                && (string) $taxApplicabilityInput[$type] === '1';
        }
        $taxApplicabilityJson = json_encode($taxApplicability, JSON_THROW_ON_ERROR);
        db_transaction(function () use (
            $id,
            $effectiveDate,
            $payeApplicable,
            $nssfApplicable,
            $taxApplicabilityJson
        ): void {
            db_insert(
                "INSERT INTO employee_payroll_settings
                 (employee_id, paye_applicable, nssf_applicable, tax_applicability,
                  effective_date, changed_by_user_id)
                 VALUES (?, ?, ?, ?, ?, ?)",
                [$id, $payeApplicable, $nssfApplicable, $taxApplicabilityJson,
                 $effectiveDate, current_user_id()]
            );
            log_audit(
                'UPDATE',
                'employee_payroll_settings',
                (string) $id,
                "Updated employee payroll settings effective $effectiveDate"
            );
        });
        redirect_with_success("/employees/profile.php?id=$id", 'Employee payroll settings updated.');
    } catch (Throwable $ex) {
        error_log('Employee payroll settings update failed: ' . $ex->getMessage());
        redirect_with_error(
            "/employees/profile.php?id=$id",
            $ex instanceof DomainException ? $ex->getMessage() : 'Employee payroll settings could not be updated.'
        );
    }
}

$fullName = $emp['first_name'] . ' ' . $emp['last_name'] . ($emp['other_names'] ? ' ' . $emp['other_names'] : '');
$inits = initials($emp['first_name'] . ' ' . $emp['last_name']);
$profileEmploymentStatus = $emp['employment_status'] === 'ACTIVE' && $emp['contract_type'] === 'PERMANENT'
    ? 'PERMANENT'
    : $emp['employment_status'];
$profileEmploymentStatusBadge = $profileEmploymentStatus === 'PERMANENT'
    ? badge('Permanent', 'success')
    : status_badge($profileEmploymentStatus);

$salaryHistoryTotal = (int) db_fetch_scalar("SELECT COUNT(*) FROM salary_history WHERE employee_id = ?", [$id]);
$salaryHistoryState = report_page_state_named($salaryHistoryTotal, 'salary_page', 'salary_per_page');
$salaryHistory = db_fetch_all(
    "SELECT sh.*, u.name AS changed_by_name FROM salary_history sh LEFT JOIN users u ON u.id = sh.changed_by_user_id
     WHERE sh.employee_id = ? ORDER BY sh.effective_date DESC, sh.id DESC" .
    report_limit_sql($salaryHistoryState),
    [$id]
);

$allowanceTotal = (int) db_fetch_scalar("SELECT COUNT(*) FROM employee_allowances WHERE employee_id = ?", [$id]);
$allowanceState = report_page_state_named($allowanceTotal, 'allowance_page', 'allowance_per_page');
$allowances = db_fetch_all(
    "SELECT ea.*, at.name AS type_name, at.code AS type_code, at.is_taxable
     FROM employee_allowances ea JOIN allowance_types at ON at.id = ea.allowance_type_id
     WHERE ea.employee_id = ? ORDER BY ea.is_active DESC, at.name" .
    report_limit_sql($allowanceState),
    [$id]
);

$deductionTotal = (int) db_fetch_scalar("SELECT COUNT(*) FROM employee_deductions WHERE employee_id = ?", [$id]);
$deductionState = report_page_state_named($deductionTotal, 'deduction_page', 'deduction_per_page');
$deductions = db_fetch_all(
    "SELECT ed.*, dt.name AS type_name, dt.code AS type_code, dt.calculation_method,
            dt.is_statutory, dt.category
     FROM employee_deductions ed JOIN deduction_types dt ON dt.id = ed.deduction_type_id
     WHERE ed.employee_id = ? ORDER BY ed.is_active DESC, dt.name" .
    report_limit_sql($deductionState),
    [$id]
);

$advanceTotal = (int) db_fetch_scalar("SELECT COUNT(*) FROM salary_advances WHERE employee_id = ?", [$id]);
$advanceState = report_page_state_named($advanceTotal, 'advance_page', 'advance_per_page');
$advances = db_fetch_all(
    "SELECT sa.*,
            COALESCE(repaid.total_repaid, 0) AS confirmed_repaid,
            GREATEST(sa.amount - COALESCE(repaid.total_repaid, 0), 0) AS confirmed_outstanding
     FROM salary_advances sa
     LEFT JOIN (
         SELECT salary_advance_id, SUM(amount) AS total_repaid
         FROM advance_repayments WHERE status = 'POSTED'
         GROUP BY salary_advance_id
     ) repaid ON repaid.salary_advance_id = sa.id
     WHERE sa.employee_id = ? ORDER BY sa.date_issued DESC, sa.id DESC" .
    report_limit_sql($advanceState),
    [$id]
);

$payrollHistoryTotal = (int) db_fetch_scalar("SELECT COUNT(*) FROM payroll_entries WHERE employee_id = ?", [$id]);
$payrollHistoryState = report_page_state_named($payrollHistoryTotal, 'payroll_page', 'payroll_per_page');
$payrollHistory = db_fetch_all(
    "SELECT pe.*, pp.month, pp.year, pp.status AS period_status
     FROM payroll_entries pe JOIN payroll_periods pp ON pp.id = pe.payroll_period_id
     WHERE pe.employee_id = ? ORDER BY pp.year DESC, pp.month DESC" .
    report_limit_sql($payrollHistoryState),
    [$id]
);

$promotionTotal = (int) db_fetch_scalar("SELECT COUNT(*) FROM promotions WHERE employee_id = ?", [$id]);
$promotionState = report_page_state_named($promotionTotal, 'promotion_page', 'promotion_per_page');
$promotions = db_fetch_all(
    "SELECT pr.*, p1.title AS prev_position, p2.title AS new_position
     FROM promotions pr LEFT JOIN positions p1 ON p1.id = pr.previous_position_id
     LEFT JOIN positions p2 ON p2.id = pr.new_position_id
     WHERE pr.employee_id = ? ORDER BY pr.effective_date DESC, pr.id DESC" .
    report_limit_sql($promotionState),
    [$id]
);

$transferTotal = (int) db_fetch_scalar("SELECT COUNT(*) FROM transfers WHERE employee_id = ?", [$id]);
$transferState = report_page_state_named($transferTotal, 'transfer_page', 'transfer_per_page');
$transfers = db_fetch_all(
    "SELECT t.*, d1.name AS prev_dept, d2.name AS new_dept
     FROM transfers t LEFT JOIN departments d1 ON d1.id = t.previous_department_id
     LEFT JOIN departments d2 ON d2.id = t.new_department_id
     WHERE t.employee_id = ? ORDER BY t.effective_date DESC, t.id DESC" .
    report_limit_sql($transferState),
    [$id]
);

$terminationTotal = (int) db_fetch_scalar("SELECT COUNT(*) FROM terminations WHERE employee_id = ?", [$id]);
$terminationState = report_page_state_named($terminationTotal, 'termination_page', 'termination_per_page');
$terminations = db_fetch_all(
    "SELECT * FROM terminations WHERE employee_id = ? ORDER BY effective_date DESC, id DESC" .
    report_limit_sql($terminationState),
    [$id]
);
$payrollSettings = load_employee_payroll_settings($id, today_date());
$otherTaxTypes = load_other_salary_tax_types(today_date());
$payrollSettingsHistory = db_fetch_all(
    "SELECT eps.*, u.name AS changed_by_name
     FROM employee_payroll_settings eps
     LEFT JOIN users u ON u.id = eps.changed_by_user_id
     WHERE eps.employee_id = ?
     ORDER BY eps.effective_date DESC, eps.id DESC",
    [$id]
);
$taxRules = db_fetch_all(
    "SELECT name, tax_type, tax_level, calculation_base, effective_date, expiry_date
     FROM salary_tax_rules
     WHERE is_active = 1 AND effective_date <= CURDATE()
       AND (expiry_date IS NULL OR expiry_date >= CURDATE())
     ORDER BY tax_type, tax_level, effective_date",
    []
);

$leaveHistory = db_fetch_all(
    "SELECT lr.*, lt.name AS leave_type
     FROM leave_records lr JOIN leave_types lt ON lt.id = lr.leave_type_id
     WHERE lr.employee_id = ? ORDER BY lr.start_date DESC, lr.id DESC LIMIT 25",
    [$id]
);
$trainingHistory = db_fetch_all(
    "SELECT eta.*, tp.title AS programme_name, tp.start_date, tp.end_date,
            COALESCE(eta.training_category_snapshot, tp.category) AS training_category,
            pc.status AS confirmation_status, pc.effective_date AS confirmation_effective_date,
            pc.reviewed_at AS confirmation_reviewed_at, pc.applied_at AS confirmation_applied_at,
            pc.application_message,
            pc.request_remarks, pc.decision_remarks, confirmation_reviewer.name AS confirmation_reviewer
     FROM employee_training_assignments eta
     JOIN training_programmes tp ON tp.id = eta.training_programme_id
     LEFT JOIN probation_confirmations pc ON pc.assignment_id = eta.id
     LEFT JOIN users confirmation_reviewer ON confirmation_reviewer.id = pc.reviewed_by_user_id
     WHERE eta.employee_id = ? ORDER BY tp.start_date DESC, eta.id DESC LIMIT 25",
    [$id]
);
$trainingAwards = db_fetch_all(
    "SELECT ta.*, tp.title AS programme_name
     FROM training_awards ta
     JOIN employee_training_assignments eta ON eta.id = ta.assignment_id
     JOIN training_programmes tp ON tp.id = eta.training_programme_id
     WHERE eta.employee_id = ?" . (is_admin() ? '' : " AND ta.status = 'APPROVED'") . "
     ORDER BY ta.award_date DESC, ta.id DESC LIMIT 50",
    [$id]
);
$documentHistory = db_fetch_all(
    "SELECT d.*, c.name AS category_name
     FROM employee_documents d JOIN employee_document_categories c ON c.id = d.category_id
     WHERE d.employee_id = ? ORDER BY d.created_at DESC LIMIT 25",
    [$id]
);
$contractHistory = db_fetch_all(
    "SELECT c.*, u.name AS created_by_name
     FROM contracts c
     LEFT JOIN users u ON u.id = c.created_by_user_id
     WHERE c.employee_id = ? ORDER BY c.start_date DESC, c.id DESC",
    [$id]
);
$contractExpiryWarningDays = (int) (db_fetch_scalar("SELECT document_expiry_warning_days FROM company LIMIT 1") ?: 30);
if ($contractExpiryWarningDays < 1) $contractExpiryWarningDays = 30;
$disciplinaryHistory = is_admin() ? db_fetch_all(
    "SELECT dc.*, c.name AS category_name, COALESCE(s.label, dc.status) AS status_label
     FROM disciplinary_cases dc JOIN disciplinary_categories c ON c.id = dc.category_id
     LEFT JOIN disciplinary_case_statuses s ON s.status_code = dc.status
     WHERE dc.employee_id = ? ORDER BY dc.incident_date DESC, dc.id DESC",
    [$id]
) : [];
$disciplinaryActions = is_admin() ? db_fetch_all(
    "SELECT da.*, dc.case_reference, u.name AS approver_name,
            ed.id AS deduction_assignment_id
     FROM disciplinary_actions da
     JOIN disciplinary_cases dc ON dc.id = da.case_id
     LEFT JOIN users u ON u.id = da.approved_by_user_id
     LEFT JOIN employee_deductions ed ON ed.source_disciplinary_action_id = da.id
     WHERE da.employee_id = ?
     ORDER BY da.action_date DESC, da.id DESC",
    [$id]
) : [];
$disciplinaryPayrollEffects = [];
if (is_admin()) {
    $payrollEffectRows = db_fetch_all(
        'SELECT pp.month, pp.year, pe.payroll_breakdown
         FROM payroll_entries pe
         JOIN payroll_periods pp ON pp.id = pe.payroll_period_id
         WHERE pe.employee_id = ?
         ORDER BY pp.year, pp.month',
        [$id]
    );
    foreach ($payrollEffectRows as $payrollEffectRow) {
        $breakdown = json_decode($payrollEffectRow['payroll_breakdown'] ?: '[]', true) ?: [];
        foreach (($breakdown['unpaid_suspension']['effects'] ?? []) as $effect) {
            $disciplinaryPayrollEffects[(int) $effect['action_id']][] =
                period_label((int) $payrollEffectRow['month'], (int) $payrollEffectRow['year'])
                . ': ' . money($effect['amount']) . ' (' . (int) $effect['days'] . ' scheduled working days)';
        }
    }
}

layout_header("Employee: $fullName", $emp['employee_number']);

breadcrumb([['label' => 'Employees', 'href' => '/employees/index.php'], ['label' => $fullName]]);
page_header('', '',
    btn('Edit Profile', "/employees/edit.php?id=$id", 'primary', 'sm', 'pencil-fill')
    . btn('New Advance', "/advances/new.php?employee_id=$id", 'outline-secondary', 'sm', 'plus-circle')
    . btn('Adjust Salary', "/salary/adjustments.php?employee_id=$id", 'outline-secondary', 'sm', 'graph-up-arrow')
    . btn('Generate Contract', "/employment/contract-generate.php?employee_id=$id", 'outline-primary', 'sm', 'file-earmark-arrow-down-fill')
    . btn('Back', '/employees/index.php', 'outline-secondary', 'sm', 'arrow-left')
);
?>

<!-- Profile header -->
<div class="card shadow-sm mb-3">
    <div class="card-body d-flex gap-3 align-items-start flex-wrap">
        <?= emp_photo_lg($emp['photograph'], $inits) ?>
        <div class="flex-grow-1">
            <h4 class="mb-1 fw-bold"><?= e($fullName) ?></h4>
            <div class="text-muted small mb-2"><?= e($emp['employee_number']) ?> · <?= e($emp['position_title'] ?: '—') ?> · <?= e($emp['department_name'] ?: '—') ?></div>
            <div class="d-flex flex-wrap gap-3 small">
                <div><?= $profileEmploymentStatusBadge ?></div>
                <div><i class="bi bi-briefcase-fill text-muted"></i> <?= e(humanize_enum($emp['contract_type'])) ?></div>
                <div><i class="bi bi-currency-exchange text-muted"></i> <?= e(money($emp['basic_salary'])) ?></div>
                <div><i class="bi bi-calendar-event text-muted"></i> <?= e(fmt_date($emp['employment_date'])) ?></div>
                <?php if ($emp['phone']): ?><div><i class="bi bi-telephone-fill text-muted"></i> <?= e($emp['phone']) ?></div><?php endif; ?>
                <?php if ($emp['email']): ?><div><i class="bi bi-envelope-fill text-muted"></i> <?= e($emp['email']) ?></div><?php endif; ?>
            </div>
        </div>
    </div>
</div>

<div class="overflow-auto mb-3">
    <ul class="nav nav-tabs flex-nowrap" role="tablist" aria-label="Employee profile sections">
        <li class="nav-item" role="presentation">
            <button class="nav-link active" id="overview-tab" data-bs-toggle="tab" data-bs-target="#overview-pane" type="button" role="tab" aria-controls="overview-pane" aria-selected="true">Overview</button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link" id="compensation-tab" data-bs-toggle="tab" data-bs-target="#compensation-pane" type="button" role="tab" aria-controls="compensation-pane" aria-selected="false">Compensation</button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link" id="benefits-tab" data-bs-toggle="tab" data-bs-target="#benefits-pane" type="button" role="tab" aria-controls="benefits-pane" aria-selected="false">Benefits</button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link" id="payroll-tab" data-bs-toggle="tab" data-bs-target="#payroll-pane" type="button" role="tab" aria-controls="payroll-pane" aria-selected="false">Advances &amp; Payroll</button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link" id="history-tab" data-bs-toggle="tab" data-bs-target="#history-pane" type="button" role="tab" aria-controls="history-pane" aria-selected="false">Movement History</button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link" id="leave-tab" data-bs-toggle="tab" data-bs-target="#leave-pane" type="button" role="tab" aria-controls="leave-pane" aria-selected="false">Leave</button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link" id="training-tab" data-bs-toggle="tab" data-bs-target="#training-pane" type="button" role="tab" aria-controls="training-pane" aria-selected="false">Training</button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link" id="documents-tab" data-bs-toggle="tab" data-bs-target="#documents-pane" type="button" role="tab" aria-controls="documents-pane" aria-selected="false">Documents</button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link" id="contracts-tab" data-bs-toggle="tab" data-bs-target="#contracts-pane" type="button" role="tab" aria-controls="contracts-pane" aria-selected="false">Contracts</button>
        </li>
        <?php if (is_admin()): ?>
        <li class="nav-item" role="presentation">
            <button class="nav-link" id="disciplinary-tab" data-bs-toggle="tab" data-bs-target="#disciplinary-pane" type="button" role="tab" aria-controls="disciplinary-pane" aria-selected="false">Disciplinary</button>
        </li>
        <?php endif; ?>
    </ul>
</div>
<div class="tab-content">
<div class="tab-pane fade show active" id="overview-pane" role="tabpanel" aria-labelledby="overview-tab" tabindex="0">
<?php
// Personal Details
card_start('Personal Details', btn('Edit', "/employees/edit.php?id=$id#personal", 'outline-secondary', 'sm', 'pencil'));
detail_list([
    ['label' => 'Employee Number', 'value' => $emp['employee_number']],
    ['label' => 'Full Name', 'value' => $fullName],
    ['label' => 'Gender', 'value' => humanize_enum($emp['gender'])],
    ['label' => 'Date of Birth', 'value' => fmt_date($emp['date_of_birth'])],
    ['label' => 'Nationality', 'value' => $emp['nationality'] ?: '—'],
    ['label' => 'National ID', 'value' => $emp['national_id'] ?: '—'],
    ['label' => 'Passport Number', 'value' => $emp['passport_number'] ?: '—'],
]);
card_end();

// Contact Details
card_start('Contact Details', btn('Edit', "/employees/edit.php?id=$id#contact", 'outline-secondary', 'sm', 'pencil'));
detail_list([
    ['label' => 'Phone', 'value' => $emp['phone'] ?: '—'],
    ['label' => 'Email', 'value' => $emp['email'] ?: '—'],
    ['label' => 'Residential Address', 'value' => $emp['residential_address'] ?: '—'],
    ['label' => 'Emergency Contact', 'value' => $emp['emergency_contact_name'] ?: '—'],
    ['label' => 'Emergency Phone', 'value' => $emp['emergency_contact_phone'] ?: '—'],
    ['label' => 'Relationship', 'value' => $emp['emergency_contact_relationship'] ?: '—'],
]);
card_end();

// Employment
card_start('Employment', btn('Edit', "/employees/edit.php?id=$id#employment", 'outline-secondary', 'sm', 'pencil'));
detail_list([
    ['label' => 'Department', 'value' => $emp['department_name'] ?: '—'],
    ['label' => 'Position', 'value' => $emp['position_title'] ?: '—'],
    ['label' => 'Job Grade', 'value' => $emp['grade_name'] ?: '—'],
    ['label' => 'Employment Date', 'value' => fmt_date($emp['employment_date'])],
    ['label' => 'Contract Type', 'value' => humanize_enum($emp['contract_type'])],
    ['label' => 'Contract Start', 'value' => fmt_date($emp['contract_start_date'])],
    ['label' => 'Contract End', 'value' => fmt_date($emp['contract_end_date'])],
    ['label' => 'Status', 'html' => $profileEmploymentStatusBadge],
    ['label' => 'Status Effective', 'value' => fmt_date($emp['status_effective_date'])],
    ['label' => 'Termination Date', 'value' => fmt_date($emp['termination_date'])],
    ['label' => 'Termination Reason', 'value' => $emp['termination_reason'] ?: '—'],
]);
?>
<form method="post" action="<?= e(app_url('/actions/employee/change-status.php')) ?>" class="mt-3 pt-3 border-top">
    <?= csrf_field() ?>
    <input type="hidden" name="employee_id" value="<?= (int)$id ?>">
    <div class="row g-2 align-items-end">
        <div class="col-md-3">
            <label class="form-label small text-muted mb-1">Change Status</label>
            <select name="new_status" class="form-select">
                <?php foreach (['ACTIVE','PROBATION','ON_LEAVE','SUSPENDED','RESIGNED','TERMINATED','RETIRED'] as $s): ?>
                    <option value="<?= e($s) ?>"><?= e(humanize_enum($s)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-3">
            <label class="form-label small text-muted mb-1">Effective Date</label>
            <input type="date" name="effective_date" class="form-control" value="<?= e(today_date()) ?>">
        </div>
        <div class="col-auto">
            <button type="submit" class="btn btn-warning"><i class="bi bi-arrow-repeat"></i> Apply</button>
        </div>
    </div>
</form>
<?php
card_end();

echo '</div><div class="tab-pane fade" id="compensation-pane" role="tabpanel" aria-labelledby="compensation-tab" tabindex="0">';

// Salary & Bank
card_start('Salary & Bank Details', btn('Adjust', "/salary/adjustments.php?employee_id=$id", 'outline-secondary', 'sm', 'graph-up-arrow'));
detail_list([
    ['label' => 'Basic Salary', 'html' => '<span class="fw-bold text-primary">' . money($emp['basic_salary']) . '</span>'],
    ['label' => 'Bank Name', 'value' => $emp['bank_name'] ?: '—'],
    ['label' => 'Account Name', 'value' => $emp['bank_account_name'] ?: '—'],
    ['label' => 'Account Number', 'value' => $emp['bank_account_number'] ?: '—'],
    ['label' => 'Bank Branch', 'value' => $emp['bank_branch'] ?: '—'],
]);
card_end();

// Payroll settings
card_start('Payroll Settings');
$payrollSettingDetails = [
    ['label' => 'PAYE Applicable', 'value' => $payrollSettings['paye_applicable'] ? 'YES' : 'NO'],
    ['label' => 'NSSF Applicable', 'value' => $payrollSettings['nssf_applicable'] ? 'YES' : 'NO'],
    ['label' => 'Applicable Tax Rules', 'value' => empty($taxRules)
        ? 'None configured'
        : implode(', ', array_map(fn($rule) => $rule['name'] . ' (' . humanize_enum($rule['tax_type']) . ')', $taxRules))],
];
foreach ($otherTaxTypes as $taxType) {
    $code = (string) $taxType['tax_type'];
    $payrollSettingDetails[] = [
        'label' => $taxType['name'] . ' Applicable',
        'value' => !empty($payrollSettings['tax_applicability'][$code]) ? 'YES' : 'NO',
    ];
}
detail_list($payrollSettingDetails);
?>
<form method="post" class="mt-3 pt-3 border-top">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="update_payroll_settings">
    <div class="row g-2">
        <div class="col-md-4">
            <label class="form-label small fw-semibold">PAYE Applicable</label>
            <select name="paye_applicable" class="form-select">
                <option value="YES" <?= $payrollSettings['paye_applicable'] ? 'selected' : '' ?>>YES</option>
                <option value="NO" <?= !$payrollSettings['paye_applicable'] ? 'selected' : '' ?>>NO</option>
            </select>
        </div>
        <div class="col-md-4">
            <label class="form-label small fw-semibold">NSSF Applicable</label>
            <select name="nssf_applicable" class="form-select">
                <option value="YES" <?= $payrollSettings['nssf_applicable'] ? 'selected' : '' ?>>YES</option>
                <option value="NO" <?= !$payrollSettings['nssf_applicable'] ? 'selected' : '' ?>>NO</option>
            </select>
        </div>
        <div class="col-md-4">
            <label class="form-label small fw-semibold">Effective Date</label>
            <input type="date" name="effective_date" class="form-control" value="<?= e(today_date()) ?>" required>
        </div>
        <?php foreach ($otherTaxTypes as $taxType): ?>
            <?php $taxCode = (string) $taxType['tax_type']; ?>
            <div class="col-md-4">
                <div class="form-check mt-3">
                    <input class="form-check-input" type="checkbox" name="tax_applicability[<?= e($taxCode) ?>]"
                           value="1" id="tax_<?= e(strtolower($taxCode)) ?>"
                           <?= !empty($payrollSettings['tax_applicability'][$taxCode]) ? 'checked' : '' ?>>
                    <label class="form-check-label small fw-semibold" for="tax_<?= e(strtolower($taxCode)) ?>">
                        <?= e($taxType['name']) ?> Applicable
                    </label>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
    <?= btn_submit('Save Payroll Settings', 'primary', 'mt-3', 'save') ?>
</form>
<?php
card_end();

card_start('Payroll Settings History', '', true);
if (empty($payrollSettingsHistory)):
    empty_state('No payroll settings history', '', 'clock-history');
else:
    table_start(['Effective', 'PAYE', 'NSSF', 'Other Statutory Taxes', 'Changed By']);
    foreach ($payrollSettingsHistory as $setting):
        $historicalTaxApplicability = $setting['tax_applicability']
            ? json_decode((string) $setting['tax_applicability'], true, 512, JSON_THROW_ON_ERROR)
            : [];
        $historicalTaxLabels = [];
        foreach ($otherTaxTypes as $taxType) {
            $code = (string) $taxType['tax_type'];
            $historicalTaxLabels[] = $taxType['name'] . ': '
                . (!empty($historicalTaxApplicability[$code]) ? 'YES' : 'NO');
        }
        ?>
        <tr>
            <td><?= e(fmt_date($setting['effective_date'])) ?></td>
            <td><?= badge($setting['paye_applicable'] ? 'YES' : 'NO', $setting['paye_applicable'] ? 'success' : 'secondary') ?></td>
            <td><?= badge($setting['nssf_applicable'] ? 'YES' : 'NO', $setting['nssf_applicable'] ? 'success' : 'secondary') ?></td>
            <td><?= e($historicalTaxLabels ? implode(', ', $historicalTaxLabels) : '—') ?></td>
            <td class="text-muted small"><?= e($setting['changed_by_name'] ?: 'System backfill') ?></td>
        </tr>
        <?php
    endforeach;
    table_end();
    render_report_pagination_named($salaryHistoryState, 'salary_page', 'salary_per_page');
endif;
card_end();

// Salary History
card_start('Salary History', '', true);
if (empty($salaryHistory)):
    empty_state('No salary history', 'Salary changes will appear here.', 'cash-stack');
else:
    table_start(['Date', 'Previous', 'New', 'Change', 'Reason', 'By']);
    foreach ($salaryHistory as $h):
        $diff = (float)$h['new_salary'] - (float)$h['previous_salary'];
        ?>
        <tr>
            <td class="text-muted small"><?= e(fmt_date($h['effective_date'])) ?></td>
            <td><?= e(money($h['previous_salary'])) ?></td>
            <td class="fw-semibold"><?= e(money($h['new_salary'])) ?></td>
            <td class="<?= $diff >= 0 ? 'text-success' : 'text-danger' ?>"><?= ($diff >= 0 ? '+' : '') . money($diff) ?></td>
            <td class="text-muted small"><?= e($h['reason'] ?: '—') ?></td>
            <td class="text-muted small"><?= e($h['changed_by_name'] ?: '—') ?></td>
        </tr>
        <?php
    endforeach;
    table_end();
    render_report_pagination_named($allowanceState, 'allowance_page', 'allowance_per_page');
endif;
card_end();

echo '</div><div class="tab-pane fade" id="benefits-pane" role="tabpanel" aria-labelledby="benefits-tab" tabindex="0">';

// Allowances
card_start('Allowances', btn('Manage', "/allowances/employee-allowances.php?employee_id=$id", 'outline-secondary', 'sm'), true);
if (empty($allowances)):
    empty_state('No allowances assigned', 'Assign allowances to this employee.', 'plus-circle');
else:
    $taxableAllowanceTotal = 0.0;
    $nonTaxableAllowanceTotal = 0.0;
    foreach ($allowances as $allowance) {
        if ((bool) $allowance['is_taxable']) {
            $taxableAllowanceTotal += (float) $allowance['amount'];
        } else {
            $nonTaxableAllowanceTotal += (float) $allowance['amount'];
        }
    }
    detail_list([
        ['label' => 'Taxable Allowances', 'value' => money($taxableAllowanceTotal)],
        ['label' => 'Non-Taxable Allowances', 'value' => money($nonTaxableAllowanceTotal)],
    ]);
    table_start(['Type', 'Amount', 'Taxable', 'Effective', 'End', 'Status']);
    foreach ($allowances as $a):
        ?>
        <tr>
            <td><?= e($a['type_name']) ?> <span class="text-muted small">(<?= e($a['type_code']) ?>)</span></td>
            <td class="fw-semibold"><?= e(money($a['amount'])) ?></td>
            <td><?= badge($a['is_taxable'] ? 'YES' : 'NO', $a['is_taxable'] ? 'info' : 'secondary') ?></td>
            <td class="text-muted small"><?= e(fmt_date($a['effective_date'])) ?></td>
            <td class="text-muted small"><?= e(fmt_date($a['end_date'])) ?></td>
            <td><?= badge($a['is_active'] ? 'Active' : 'Ended', $a['is_active'] ? 'success' : 'secondary') ?></td>
        </tr>
        <?php
    endforeach;
    table_end();
    render_report_pagination_named($deductionState, 'deduction_page', 'deduction_per_page');
endif;
card_end();

// Deductions
card_start('Deductions', btn('Manage', "/deductions/employee-deductions.php?employee_id=$id", 'outline-secondary', 'sm'), true);
if (empty($deductions)):
    empty_state('No deductions assigned', 'Assign deductions to this employee.', 'dash-circle');
else:
    table_start(['Type', 'Method', 'Amount/Rate', 'Effective', 'Status']);
    foreach ($deductions as $d):
        $isStatutoryRate = $d['is_statutory'] || $d['category'] === 'STATUTORY';
        $val = $d['calculation_method'] === 'PERCENTAGE'
            ? ($isStatutoryRate
                ? (parse_whole_percentage_rate((string) $d['percentage']) === null
                    ? 'Invalid rate'
                    : (string) (int) $d['percentage'])
                : number_format((float) $d['percentage'], 2)) . '%'
            : money($d['amount']);
        ?>
        <tr>
            <td><?= e($d['type_name']) ?> <span class="text-muted small">(<?= e($d['type_code']) ?>)</span></td>
            <td><?= e(humanize_enum($d['calculation_method'])) ?></td>
            <td class="fw-semibold"><?= e($val) ?></td>
            <td class="text-muted small"><?= e(fmt_date($d['effective_date'])) ?></td>
            <td><?= badge($d['is_active'] ? 'Active' : 'Ended', $d['is_active'] ? 'success' : 'secondary') ?></td>
        </tr>
        <?php
    endforeach;
    table_end();
    render_report_pagination_named($advanceState, 'advance_page', 'advance_per_page');
endif;
card_end();

echo '</div><div class="tab-pane fade" id="payroll-pane" role="tabpanel" aria-labelledby="payroll-tab" tabindex="0">';

// Advances
card_start('Salary Advances & Loans', btn('New', "/advances/new.php?employee_id=$id", 'outline-secondary', 'sm'), true);
if (empty($advances)):
    empty_state('No advances', 'Issue a salary advance or loan.', 'arrow-left-right');
else:
    table_start(['Date Issued', 'Amount', 'Repaid', 'Outstanding', 'Monthly', 'Status']);
    foreach ($advances as $a):
        ?>
        <tr>
            <td class="text-muted small"><?= e(fmt_date($a['date_issued'])) ?></td>
            <td class="fw-semibold"><?= e(money($a['amount'])) ?></td>
            <td class="text-success"><?= e(money($a['confirmed_repaid'])) ?></td>
            <td class="text-danger fw-semibold"><?= e(money($a['confirmed_outstanding'])) ?></td>
            <td><?= e(money($a['repayment_amount'])) ?></td>
            <td><?= badge(
                humanize_enum($a['status']),
                in_array($a['status'], ['ACTIVE', 'PARTIALLY_PAID'], true)
                    ? 'warning'
                    : ($a['status'] === 'CLEARED' ? 'success' : 'secondary')
            ) ?></td>
        </tr>
        <?php
    endforeach;
    table_end();
    render_report_pagination_named($payrollHistoryState, 'payroll_page', 'payroll_per_page');
endif;
card_end();

// Payroll History
card_start('Payroll History', '', true);
if (empty($payrollHistory)):
    empty_state('No payroll records', 'Payroll entries will appear here.', 'calendar-check');
else:
    table_start(['Period', 'Basic', 'Allowances', 'Deductions', 'Advance', 'Net', 'Status', '']);
    foreach ($payrollHistory as $pe):
        ?>
        <tr>
            <td class="fw-semibold"><?= e(period_label((int)$pe['month'], (int)$pe['year'])) ?></td>
            <td><?= e(money($pe['basic_salary'])) ?></td>
            <td><?= e(money($pe['total_allowances'])) ?></td>
            <td><?= e(money($pe['total_deductions'])) ?></td>
            <td><?= e(money($pe['advance_deduction'])) ?></td>
            <td class="fw-semibold"><?= e(money($pe['net_salary'])) ?></td>
            <td><?= payroll_status_badge($pe['period_status']) ?></td>
            <td>
                <?php if (in_array($pe['period_status'], ['PAID','CLOSED']) || $pe['status'] === 'PAID'): ?>
                    <a href="<?= e(app_url('/payslips/view.php?entry_id=' . (int) $pe['id'])) ?>" class="btn btn-outline-secondary btn-sm" target="_blank" rel="noopener" title="Choose payslip document type" aria-label="Choose payslip document type"><i class="bi bi-printer"></i></a>
                <?php endif; ?>
            </td>
        </tr>
        <?php
    endforeach;
    table_end();
    render_report_pagination_named($promotionState, 'promotion_page', 'promotion_per_page');
endif;
card_end();
?>
</div>
<div class="tab-pane fade" id="history-pane" role="tabpanel" aria-labelledby="history-tab" tabindex="0">
<!-- Promotions / Transfers / Terminations -->
<div class="row g-3">
    <div class="col-md-4">
        <?php card_start('Promotions', '', true);
        if (empty($promotions)): empty_state('No promotions', '', 'arrow-up-circle');
        else:
            table_start(['Date', 'Position', 'Salary']);
            foreach ($promotions as $p):
                ?>
                <tr>
                    <td class="text-muted small"><?= e(fmt_date($p['effective_date'])) ?></td>
                    <td class="small"><?= e($p['prev_position'] ?: '—') ?> → <?= e($p['new_position'] ?: '—') ?></td>
                    <td class="small"><?= e(money($p['previous_salary'])) ?> → <?= e(money($p['new_salary'])) ?></td>
                </tr>
                <?php
            endforeach;
            table_end();
            render_report_pagination_named($transferState, 'transfer_page', 'transfer_per_page');
        endif;
        card_end(); ?>
    </div>
    <div class="col-md-4">
        <?php card_start('Transfers', '', true);
        if (empty($transfers)): empty_state('No transfers', '', 'shuffle');
        else:
            table_start(['Date', 'From → To']);
            foreach ($transfers as $t):
                ?>
                <tr>
                    <td class="text-muted small"><?= e(fmt_date($t['effective_date'])) ?></td>
                    <td class="small"><?= e($t['prev_dept'] ?: '—') ?> → <?= e($t['new_dept'] ?: '—') ?></td>
                </tr>
                <?php
            endforeach;
            table_end();
            render_report_pagination_named($terminationState, 'termination_page', 'termination_per_page');
        endif;
        card_end(); ?>
    </div>
    <div class="col-md-4">
        <?php card_start('Terminations', '', true);
        if (empty($terminations)): empty_state('No terminations', '', 'x-circle');
        else:
            table_start(['Date', 'Type']);
            foreach ($terminations as $t):
                ?>
                <tr>
                    <td class="text-muted small"><?= e(fmt_date($t['effective_date'])) ?></td>
                    <td><?= e(humanize_enum($t['termination_type'])) ?></td>
                </tr>
                <?php
            endforeach;
            table_end();
        endif;
        card_end(); ?>
    </div>
</div>
</div>

<div class="tab-pane fade" id="leave-pane" role="tabpanel" aria-labelledby="leave-tab" tabindex="0">
<?php card_start('Leave History', btn('Manage Leave', "/leave/index.php", 'outline-primary', 'sm', 'calendar2-check'), true);
if (empty($leaveHistory)): empty_state('No leave history', '', 'calendar2-check');
else:
    table_start(['Type', 'Dates', 'Days', 'Status']);
    foreach ($leaveHistory as $leave): ?>
        <tr>
            <td><?= e($leave['leave_type']) ?></td>
            <td><?= e(fmt_date($leave['start_date'])) ?> – <?= e(fmt_date($leave['end_date'])) ?></td>
            <td><?= e(num($leave['days_requested'])) ?></td>
            <td><?= e(humanize_enum($leave['status'])) ?></td>
        </tr>
    <?php endforeach;
    table_end();
endif;
card_end(); ?>
</div>

<div class="tab-pane fade" id="training-pane" role="tabpanel" aria-labelledby="training-tab" tabindex="0">
<?php card_start('Training History', btn('Manage Training', "/training/index.php", 'outline-primary', 'sm', 'mortarboard'), true);
if (empty($trainingHistory)): empty_state('No training history', '', 'mortarboard');
else:
    table_start(['Programme', 'Category', 'Dates', 'Department / Position at Assignment', 'Participation', 'Outcome', 'Review', 'Assessment', 'Confirmation', 'Certificate']);
    foreach ($trainingHistory as $training): ?>
        <tr>
            <td><?= e($training['programme_name']) ?></td>
            <td><?= e($training['training_category'] ?: 'Historical category not recorded') ?></td>
            <td><?= e(fmt_date($training['start_date'])) ?> – <?= e(fmt_date($training['end_date'])) ?></td>
            <td><?= e(($training['department_name_snapshot'] ?: 'Not recorded') . ' / ' . ($training['position_title_snapshot'] ?: 'Not recorded')) ?></td>
            <td><?= e(humanize_enum($training['participation_status'])) ?></td>
            <td><?= e($training['training_outcome'] ? humanize_enum($training['training_outcome']) : '—') ?>
                <?php if ($training['performance_score'] !== null): ?><div class="small text-muted"><?= e(number_format((float) $training['performance_score'], 2)) ?>/100</div><?php endif; ?>
            </td>
            <td><?= e(humanize_enum($training['review_status'])) ?></td>
            <td><?= e($training['assessment_result'] ?: '—') ?></td>
            <td>
                <?php if ($training['confirmation_status']): ?>
                    <?= e(humanize_enum($training['confirmation_status'])) ?>
                    <div class="small text-muted"><?= e(fmt_date($training['confirmation_effective_date'])) ?></div>
                    <?php if ($training['confirmation_applied_at']): ?><div class="small text-muted">Applied</div><?php endif; ?>
                    <?php if ($training['application_message']): ?><div class="small text-danger"><?= e($training['application_message']) ?></div><?php endif; ?>
                    <?php if (is_admin() && $training['confirmation_reviewer']): ?><div class="small text-muted"><?= e($training['confirmation_reviewer']) ?></div><?php endif; ?>
                    <?php if (is_admin() && ($training['decision_remarks'] || $training['request_remarks'])): ?>
                        <div class="small text-muted"><?= e($training['decision_remarks'] ?: $training['request_remarks']) ?></div>
                    <?php endif; ?>
                <?php else: ?>—<?php endif; ?>
            </td>
            <td><?php if ($training['certificate_path']): ?><a href="<?= e(app_url('/training/certificate.php?id=' . (int) $training['id'])) ?>">Download</a><?php else: ?>—<?php endif; ?></td>
        </tr>
        <?php if (is_admin() && ($training['management_remarks'] || $training['strengths'] || $training['improvement_areas'] || $training['follow_up_action'])): ?>
            <tr class="table-light">
                <td colspan="10" class="small">
                    <?php if ($training['management_remarks']): ?><strong>Management remarks:</strong> <?= e($training['management_remarks']) ?>. <?php endif; ?>
                    <?php if ($training['strengths']): ?><strong>Strengths:</strong> <?= e($training['strengths']) ?>. <?php endif; ?>
                    <?php if ($training['improvement_areas']): ?><strong>Improvement:</strong> <?= e($training['improvement_areas']) ?>. <?php endif; ?>
                    <?php if ($training['follow_up_action']): ?><strong>Follow-up:</strong> <?= e($training['follow_up_action']) ?>.<?php endif; ?>
                </td>
            </tr>
        <?php endif; ?>
    <?php endforeach;
    table_end();
endif;
card_end(); ?>
<?php card_start('Awards and Recognition', '', true);
if (empty($trainingAwards)): empty_state('No awards recorded', 'Approved training awards will appear here.', 'award');
else:
    table_start(['Award', 'Programme', 'Award Date', 'Status', 'Amount']);
    foreach ($trainingAwards as $award): ?>
        <tr>
            <td><?= e($award['award_type']) ?>
                <?php if (is_admin() && $award['reason']): ?><div class="small text-muted"><?= e($award['reason']) ?></div><?php endif; ?>
            </td>
            <td><?= e($award['programme_name']) ?></td>
            <td><?= e(fmt_date($award['award_date'])) ?></td>
            <td><?= e(humanize_enum($award['status'])) ?></td>
            <td><?= $award['monetary_amount'] === null ? '—' : e(money($award['monetary_amount'])) ?></td>
        </tr>
    <?php endforeach;
    table_end();
endif;
card_end(); ?>
</div>

<div class="tab-pane fade" id="documents-pane" role="tabpanel" aria-labelledby="documents-tab" tabindex="0">
<?php card_start('Employee Documents', btn('Manage Documents', "/documents/index.php", 'outline-primary', 'sm', 'folder2-open'), true);
if (empty($documentHistory)): empty_state('No employee documents', '', 'folder2-open');
else:
    table_start(['Category', 'Title', 'Expiry', 'Status']);
    foreach ($documentHistory as $document): ?>
        <tr>
            <td><?= e($document['category_name']) ?></td>
            <td><a href="<?= e(app_url('/documents/view.php?id=' . $document['id'])) ?>"><?= e($document['title']) ?></a></td>
            <td><?= e(fmt_date($document['expiry_date'])) ?></td>
            <td><?= e(humanize_enum($document['status'])) ?></td>
        </tr>
    <?php endforeach;
    table_end();
endif;
card_end(); ?>
</div>

<div class="tab-pane fade" id="contracts-pane" role="tabpanel" aria-labelledby="contracts-tab" tabindex="0">
<?php card_start('Contract History', btn('Generate Contract', "/employment/contract-generate.php?employee_id=$id", 'outline-primary', 'sm', 'file-earmark-arrow-down-fill'), true);
if (empty($contractHistory)): empty_state('No contract history', 'Generate or record a contract for this employee.', 'file-earmark-text');
else:
    table_start(['Type', 'Start', 'End', 'Expiry', 'Signed By', 'Recorded By', 'Source / Notes', 'Document']);
    foreach ($contractHistory as $contract):
        $expiryState = contract_expiry_state($contract['end_date'], $contractExpiryWarningDays); ?>
        <tr>
            <td><?= badge(humanize_enum($contract['contract_type']), 'primary') ?></td>
            <td><?= e(fmt_date($contract['start_date'])) ?></td>
            <td><?= e(fmt_date($contract['end_date'])) ?></td>
            <td><?= badge($expiryState['label'], $expiryState['variant']) ?></td>
            <td><?= e($contract['signed_by'] ?: '—') ?></td>
            <td><?= e($contract['created_by_name'] ?: '—') ?><div class="small text-muted"><?= e(date('d M Y H:i', strtotime($contract['created_at']))) ?></div></td>
            <td class="text-muted small" title="<?= e($contract['notes'] ?: '') ?>"><?= e($contract['notes'] ? truncate($contract['notes'], 48) : '—') ?></td>
            <td>
                <?php if ($contract['document_path']): ?>
                    <?php if (strtolower(pathinfo($contract['document_path'], PATHINFO_EXTENSION)) === 'pdf'): ?>
                        <a href="<?= e(private_file_url($contract['document_path'], true)) ?>" target="_blank" class="btn btn-outline-secondary btn-sm" aria-label="View contract PDF"><i class="bi bi-eye"></i></a>
                    <?php endif; ?>
                    <a href="<?= e(private_file_url($contract['document_path'])) ?>" class="btn btn-outline-primary btn-sm" aria-label="Download contract"><i class="bi bi-download"></i></a>
                <?php else: ?>
                    —
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach;
    table_end();
endif;
card_end(); ?>
</div>

<?php if (is_admin()): ?>
<div class="tab-pane fade" id="disciplinary-pane" role="tabpanel" aria-labelledby="disciplinary-tab" tabindex="0">
<?php card_start('Disciplinary History', btn('Manage Cases', "/disciplinary/index.php", 'outline-primary', 'sm', 'shield-exclamation'), true);
if (empty($disciplinaryHistory)): empty_state('No disciplinary history', '', 'shield-exclamation');
else:
    table_start(['Reference', 'Category', 'Incident', 'Status']);
    foreach ($disciplinaryHistory as $case): ?>
        <tr>
            <td><a href="<?= e(app_url('/disciplinary/view.php?id=' . $case['id'])) ?>"><?= e($case['case_reference']) ?></a></td>
            <td><?= e($case['category_name']) ?></td>
            <td><?= e(fmt_date($case['incident_date'])) ?></td>
            <td><?= e($case['status_label']) ?></td>
        </tr>
    <?php endforeach;
    table_end();
endif;
if (empty($disciplinaryActions)):
    empty_state('No typed disciplinary actions', '', 'shield-exclamation');
else:
    table_start(['Case', 'Action', 'Reason', 'Date / Effective Period', 'Amount', 'Approval', 'Approving Officer', 'Payroll Effect']);
    foreach ($disciplinaryActions as $action):
        if ($action['action_type'] === 'UNPAID_SUSPENSION') {
            $effectivePeriod = fmt_date($action['start_date']) . ' - ' . fmt_date($action['end_date'])
                . ' (' . (int) $action['suspension_days'] . ' scheduled working days)';
        } elseif ($action['action_type'] === 'MONETARY_DEDUCTION') {
            $effectivePeriod = period_label(
                (int) date('n', strtotime($action['payroll_month'])),
                (int) date('Y', strtotime($action['payroll_month']))
            );
        } else {
            $effectivePeriod = fmt_date($action['effective_date'] ?: $action['action_date']);
        }
        $payrollEffect = match ($action['action_type']) {
            'TERMINATION' => 'Employment status updated',
            'UNPAID_SUSPENSION' => !empty($disciplinaryPayrollEffects[(int) $action['id']])
                ? implode('; ', $disciplinaryPayrollEffects[(int) $action['id']])
                : (in_array($action['status'], ['APPROVED', 'APPLIED'], true)
                    ? 'Approved; awaiting payroll calculation'
                    : 'No effect until approved'),
            'WARNING' => 'No payroll effect',
            'MONETARY_DEDUCTION' => $action['deduction_assignment_id']
                ? 'Other Deductions #' . (int) $action['deduction_assignment_id']
                : 'No effect until approved',
            default => '—',
        };
        ?>
        <tr>
            <td><a href="<?= e(app_url('/disciplinary/view.php?id=' . (int) $action['case_id'])) ?>"><?= e($action['case_reference']) ?></a></td>
            <td><?= e(humanize_enum($action['action_type'])) ?></td>
            <td><?= e($action['reason']) ?></td>
            <td><?= e($effectivePeriod) ?></td>
            <td><?= $action['amount'] !== null ? e(money_precise($action['amount'])) : '—' ?></td>
            <td><?= badge(humanize_enum($action['status']), $action['status'] === 'APPLIED' ? 'success' : ($action['status'] === 'APPROVED' ? 'primary' : 'secondary')) ?></td>
            <td><?= e($action['approver_name'] ?: '—') ?></td>
            <td><?= e($payrollEffect) ?></td>
        </tr>
        <?php
    endforeach;
    table_end();
endif;
card_end(); ?>
</div>
<?php endif; ?>
</div>

<?php layout_footer(); ?>
