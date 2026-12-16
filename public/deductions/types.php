<?php
/**
 * Deduction type management - create, edit, search, filter and deactivate.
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

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array(post('action'), ['save_tax_rule', 'toggle_tax_rule'], true)) {
    if (!verify_csrf()) redirect_with_error('/deductions/types.php#tax-rules', 'Invalid session token.');
    require_admin();

    $taxRuleIdValue = post('tax_rule_id', '0');
    if (!is_scalar($taxRuleIdValue)) {
        redirect_with_error('/deductions/types.php#tax-rules', 'Invalid tax rule identifier.');
    }
    $taxRuleId = (int) $taxRuleIdValue;
    if (post('action') === 'toggle_tax_rule') {
        if ($taxRuleId < 1) {
            redirect_with_error('/deductions/types.php#tax-rules', 'Invalid tax rule identifier.');
        }
        try {
            db_transaction(function () use ($taxRuleId): void {
                $rule = db_fetch_one(
                    'SELECT id, name, is_active FROM salary_tax_rules WHERE id = ? FOR UPDATE',
                    [$taxRuleId]
                );
                if (!$rule) throw new DomainException('Tax rule not found.');
                $active = (int) !$rule['is_active'];
                db_execute('UPDATE salary_tax_rules SET is_active = ? WHERE id = ?', [$active, $taxRuleId]);
                log_audit(
                    $active ? 'ACTIVATE' : 'DEACTIVATE',
                    'salary_tax_rule',
                    (string) $taxRuleId,
                    ($active ? 'Activated' : 'Deactivated') . " tax rule {$rule['name']}"
                );
            });
            redirect_with_success('/deductions/types.php#tax-rules', 'Tax rule status updated.');
        } catch (Throwable $ex) {
            error_log('Tax rule status update failed: ' . $ex->getMessage());
            redirect_with_error(
                '/deductions/types.php#tax-rules',
                $ex instanceof DomainException ? $ex->getMessage() : 'Tax rule status could not be updated.'
            );
        }
    }

    $taxForm = [];
    foreach ([
        'tax_name', 'tax_description', 'tax_type', 'tax_level',
        'minimum_taxable_amount', 'maximum_taxable_amount', 'tax_rate',
        'fixed_tax_amount', 'calculation_base', 'effective_date', 'expiry_date',
    ] as $field) {
        $value = post($field, '');
        if (!is_scalar($value)) {
            redirect_with_error('/deductions/types.php#tax-rules', 'Invalid tax rule field: ' . $field . '.');
        }
        $taxForm[$field] = trim((string) $value);
    }
    $taxName = $taxForm['tax_name'];
    $taxDescription = $taxForm['tax_description'];
    $taxType = strtoupper($taxForm['tax_type']);
    $taxLevelText = $taxForm['tax_level'];
    $taxLevel = ctype_digit($taxLevelText) ? (int) $taxLevelText : 0;
    $minimumText = $taxForm['minimum_taxable_amount'] !== '' ? $taxForm['minimum_taxable_amount'] : '0';
    $minimum = parse_money($minimumText);
    $maximumText = $taxForm['maximum_taxable_amount'];
    $maximum = $maximumText === '' ? null : parse_money($maximumText);
    $rate = parse_whole_percentage_rate($taxForm['tax_rate']);
    $fixedText = $taxForm['fixed_tax_amount'] !== '' ? $taxForm['fixed_tax_amount'] : '0';
    $fixed = parse_money($fixedText);
    $base = $taxForm['calculation_base'];
    $effectiveDate = $taxForm['effective_date'];
    $expiryText = $taxForm['expiry_date'];
    $expiryDate = $expiryText === '' ? null : $expiryText;
    $isActive = post('is_active') === '1' ? 1 : 0;
    $activeInput = post('is_active');
    if ($activeInput !== null && !is_scalar($activeInput)) {
        redirect_with_error('/deductions/types.php#tax-rules', 'Invalid tax rule status.');
    }
    $moneyPattern = '/^(?:\d+|\d{1,3}(?:,\d{3})+)(?:\.\d{1,2})?$/D';
    $validBases = ['BASIC_PAY', 'GROSS_EARNINGS', 'TAXABLE_EARNINGS', 'GROSS_TAXABLE_EARNINGS', 'OTHER_TAXABLE_EARNINGS'];

    if ($taxName === '' || strlen($taxName) > 150 || strlen($taxDescription) > 2000
        || ($taxRuleIdValue !== '0' && $taxRuleId < 1)
        || !preg_match('/^[A-Z][A-Z0-9_]{0,29}$/D', $taxType)
        || $taxLevel < 1 || !preg_match($moneyPattern, $minimumText)
        || ($maximumText !== '' && !preg_match($moneyPattern, $maximumText))
        || !preg_match($moneyPattern, $fixedText)
        || $minimum < 0 || $rate === null || $fixed < 0
        || !in_array($base, $validBases, true) || !is_valid_date($effectiveDate)
        || ($maximum !== null && $maximum < $minimum)
        || ($expiryDate !== null && (!is_valid_date($expiryDate) || $expiryDate < $effectiveDate))) {
        redirect_with_error(
            '/deductions/types.php#tax-rules',
            'Enter a valid tax name, code, bracket, whole-number rate (0–100), calculation base and effective dates.'
        );
    }

    $taxAction = $taxRuleId > 0 ? 'update' : 'create';
    try {
        db_transaction(function () use (
            $taxAction,
            $taxRuleId,
            $taxName,
            $taxDescription,
            $taxType,
            $taxLevel,
            $minimum,
            $maximum,
            $rate,
            $fixed,
            $base,
            $effectiveDate,
            $expiryDate,
            $isActive
        ): void {
            $duplicateParams = [$taxType, $taxLevel, $minimum, $effectiveDate];
            $duplicateSql = 'SELECT id FROM salary_tax_rules
                             WHERE tax_type = ? AND tax_level = ?
                               AND minimum_taxable_amount = ? AND effective_date = ?';
            if ($taxAction === 'update') {
                $duplicateSql .= ' AND id <> ?';
                $duplicateParams[] = $taxRuleId;
                $rule = db_fetch_one('SELECT id FROM salary_tax_rules WHERE id = ? FOR UPDATE', [$taxRuleId]);
                if (!$rule) throw new DomainException('Tax rule not found.');
            }
            if (db_fetch_scalar($duplicateSql . ' LIMIT 1', $duplicateParams) !== null) {
                throw new DomainException('A tax band with this type, level, minimum and effective date already exists.');
            }

            if ($taxAction === 'update') {
                db_execute(
                    "UPDATE salary_tax_rules
                     SET name = ?, description = ?, tax_type = ?, tax_level = ?,
                         minimum_taxable_amount = ?, maximum_taxable_amount = ?, tax_rate = ?,
                         fixed_tax_amount = ?, calculation_base = ?, effective_date = ?,
                         expiry_date = ?, is_active = ?
                     WHERE id = ?",
                    [$taxName, $taxDescription, $taxType, $taxLevel, $minimum, $maximum, $rate,
                     $fixed, $base, $effectiveDate, $expiryDate, $isActive, $taxRuleId]
                );
                log_audit('UPDATE', 'salary_tax_rule', (string) $taxRuleId, "Updated tax rule $taxName");
            } else {
                $newId = db_insert(
                    "INSERT INTO salary_tax_rules
                     (name, description, tax_type, tax_level, minimum_taxable_amount,
                      maximum_taxable_amount, tax_rate, fixed_tax_amount, calculation_base,
                      effective_date, expiry_date, is_active, created_by_user_id)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                    [$taxName, $taxDescription, $taxType, $taxLevel, $minimum, $maximum, $rate,
                     $fixed, $base, $effectiveDate, $expiryDate, $isActive, current_user_id()]
                );
                log_audit('CREATE', 'salary_tax_rule', (string) $newId, "Created tax rule $taxName");
            }
        });
        redirect_with_success(
            '/deductions/types.php#tax-rules',
            $taxAction === 'update' ? 'Tax rule updated.' : 'Tax rule created.'
        );
    } catch (Throwable $ex) {
        error_log('Tax rule save failed: ' . $ex->getMessage());
        $duplicateBand = $ex instanceof PDOException
            && (int) ($ex->errorInfo[1] ?? 0) === 1062;
        redirect_with_error(
            '/deductions/types.php#tax-rules',
            $ex instanceof DomainException
                ? $ex->getMessage()
                : ($duplicateBand
                    ? 'A tax band with this type, level, minimum and effective date already exists.'
                    : 'Tax rule could not be saved.')
        );
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verify_csrf()) {
    $action = post('action', 'create');
    $typeId = (int) post('type_id', 0);
    $back = '/deductions/types.php';

    if ($action === 'deactivate') {
        try {
            db_transaction(function () use ($typeId): void {
                $type = db_fetch_one(
                    "SELECT id, name FROM deduction_types
                     WHERE id = ? AND code NOT IN ('PAYE', 'NSSF-EMP') FOR UPDATE",
                    [$typeId]
                );
                if (!$type) throw new DomainException('Deduction type not found.');
                db_execute(
                    "UPDATE deduction_types SET is_active = 0, expiry_date = COALESCE(expiry_date, CURDATE()) WHERE id = ?",
                    [$typeId]
                );
                log_audit('DEACTIVATE', 'deduction_type', (string) $typeId, "Deactivated deduction type {$type['name']}");
            });
            redirect_with_success($back, 'Deduction type deactivated.');
        } catch (Throwable $ex) {
            error_log('Deduction type deactivation failed: ' . $ex->getMessage());
            redirect_with_error($back, 'Deduction type could not be deactivated.');
        }
    }

    $typeForm = [];
    foreach ([
        'name', 'calculation_method', 'default_amount', 'default_percentage',
        'category', 'calculation_base', 'effective_date', 'expiry_date', 'description',
    ] as $field) {
        $value = post($field, '');
        if (!is_scalar($value)) redirect_with_error($back, 'Invalid deduction type field: ' . $field . '.');
        $typeForm[$field] = trim((string) $value);
    }
    $typeIdValue = post('type_id', '0');
    if (!is_scalar($typeIdValue) || !ctype_digit((string) $typeIdValue)) {
        redirect_with_error($back, 'Invalid deduction type identifier.');
    }
    foreach (['is_statutory', 'is_mandatory', 'is_active'] as $field) {
        $value = post($field);
        if ($value !== null && !is_scalar($value)) redirect_with_error($back, 'Invalid deduction type option.');
    }
    $name = $typeForm['name'];
    $method = $typeForm['calculation_method'] !== '' ? $typeForm['calculation_method'] : 'FIXED';
    $default = parse_money($typeForm['default_amount'] !== '' ? $typeForm['default_amount'] : '0');
    $percentageText = $typeForm['default_percentage'] !== '' ? $typeForm['default_percentage'] : '0';
    $category = $typeForm['category'] !== '' ? $typeForm['category'] : 'OTHER';
    $base = $typeForm['calculation_base'] !== '' ? $typeForm['calculation_base'] : 'GROSS_EARNINGS';
    $effectiveDate = $typeForm['effective_date'];
    $expiryText = $typeForm['expiry_date'];
    $expiryDate = $expiryText === '' ? null : $expiryText;
    $statutory = (post('is_statutory') || $category === 'STATUTORY') ? 1 : 0;
    $mandatory = post('is_mandatory') ? 1 : 0;
    $isActive = post('is_active') ? 1 : 0;
    $desc = $typeForm['description'];
    $typeId = (int) $typeIdValue;

    $validMethods = ['FIXED', 'PERCENTAGE'];
    $validCategories = ['STATUTORY', 'LOAN', 'ADVANCE', 'ABSENCE', 'WELFARE', 'OTHER'];
    $validBases = ['BASIC_PAY', 'GROSS_EARNINGS', 'TAXABLE_EARNINGS', 'GROSS_TAXABLE_EARNINGS', 'OTHER_TAXABLE_EARNINGS'];
    if (!$name || !in_array($method, $validMethods, true) || !in_array($category, $validCategories, true)
        || !in_array($base, $validBases, true) || !is_valid_date($effectiveDate)) {
        redirect_with_error($back, 'Enter a valid name, method, category, base and effective date.');
    }
    $percentageIsWhole = $statutory && $method === 'PERCENTAGE';
    $parsedRate = $percentageIsWhole
        ? parse_whole_percentage_rate($percentageText)
        : ($percentageText === ''
            ? 0.0
            : (is_numeric($percentageText) && (float) $percentageText >= 0 && (float) $percentageText <= 100
                ? (float) $percentageText
                : null));
    if ($default < 0 || $parsedRate === null
        || ($expiryDate !== null && (!is_valid_date($expiryDate) || $expiryDate < $effectiveDate))) {
        redirect_with_error($back, 'Enter valid amounts and dates.');
    }
    $pct = $parsedRate;

    try {
        db_transaction(function () use (
            $action,
            $typeId,
            $name,
            $desc,
            $statutory,
            $mandatory,
            $method,
            $default,
            $pct,
            $category,
            $base,
            $effectiveDate,
            $expiryDate,
            $isActive
        ): void {
            $duplicate = db_fetch_scalar(
                'SELECT id FROM deduction_types WHERE name = ?' . ($action === 'update' ? ' AND id <> ?' : ''),
                $action === 'update' ? [$name, $typeId] : [$name]
            );
            if ($duplicate !== null) throw new DomainException('A deduction type with that name already exists.');

            if ($action === 'update') {
                $type = db_fetch_one(
                    "SELECT id FROM deduction_types
                     WHERE id = ? AND code NOT IN ('PAYE', 'NSSF-EMP') FOR UPDATE",
                    [$typeId]
                );
                if (!$type) throw new DomainException('Deduction type not found.');
                db_execute(
                    "UPDATE deduction_types
                     SET name = ?, description = ?, category = ?, is_statutory = ?, is_mandatory = ?,
                         calculation_method = ?, default_amount = ?, default_percentage = ?,
                         calculation_base = ?, effective_date = ?, expiry_date = ?, is_active = ?
                     WHERE id = ?",
                    [$name, $desc, $category, $statutory, $mandatory, $method, $default, $pct,
                     $base, $effectiveDate, $expiryDate, $isActive, $typeId]
                );
                log_audit('UPDATE', 'deduction_type', (string) $typeId, "Updated deduction type $name");
            } else {
                $code = allocate_named_code('deduction', $name);
                $id = db_insert(
                    "INSERT INTO deduction_types
                     (name, code, description, category, is_statutory, is_mandatory,
                      calculation_method, default_amount, default_percentage, calculation_base,
                      effective_date, expiry_date, is_active)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                    [$name, $code, $desc, $category, $statutory, $mandatory, $method,
                     $default, $pct, $base, $effectiveDate, $expiryDate, $isActive]
                );
                log_audit('CREATE', 'deduction_type', (string) $id, "Created deduction type $code ($name)");
            }
        });
        redirect_with_success($back, $action === 'update' ? 'Deduction type updated.' : 'Deduction type created.');
    } catch (Throwable $ex) {
        error_log('Deduction type save failed: ' . $ex->getMessage());
        redirect_with_error($back, $ex instanceof DomainException ? $ex->getMessage() : 'Deduction type could not be saved.');
    }
}

$editId = (int) query('edit', 0);
$editType = $editId > 0
    ? db_fetch_one("SELECT * FROM deduction_types WHERE id = ? AND code NOT IN ('PAYE', 'NSSF-EMP')", [$editId])
    : null;
if ($editId > 0 && $editType === null) {
    $legacyTaxType = db_fetch_one(
        "SELECT id, code FROM deduction_types WHERE id = ? AND code IN ('PAYE', 'NSSF-EMP')",
        [$editId]
    );
    if ($legacyTaxType) {
        redirect_with_error(
            '/deductions/types.php#tax-rules',
            'PAYE and NSSF rules are managed in Statutory Tax Rules.'
        );
    }
}
$search = trim((string) query('q', ''));
$filterCategory = (string) query('category', '');
$filterStatus = (string) query('status', '');
$where = ["dt.code NOT IN ('PAYE', 'NSSF-EMP')"];
$params = [];
if ($search !== '') {
    $where[] = '(name LIKE ? OR code LIKE ? OR description LIKE ?)';
    $params[] = '%' . $search . '%';
    $params[] = '%' . $search . '%';
    $params[] = '%' . $search . '%';
}
if (in_array($filterCategory, ['STATUTORY', 'LOAN', 'ADVANCE', 'ABSENCE', 'WELFARE', 'OTHER'], true)) {
    $where[] = 'category = ?';
    $params[] = $filterCategory;
}
if ($filterStatus === 'active') {
    $where[] = 'is_active = 1';
} elseif ($filterStatus === 'inactive') {
    $where[] = 'is_active = 0';
}
$sql = "SELECT dt.*, (SELECT COUNT(*) FROM employee_deductions ed WHERE ed.deduction_type_id = dt.id) AS assignment_count FROM deduction_types dt";
$sql .= ' WHERE ' . implode(' AND ', $where);
$sql .= ' ORDER BY dt.is_statutory DESC, dt.name';
$totalRows = (int) db_fetch_scalar(
    'SELECT COUNT(*) FROM deduction_types dt WHERE ' . implode(' AND ', $where),
    $params
);
$state = report_page_state($totalRows);
$format = query('format', '');
$printScope = query('print', '');
$sql .= report_limit_sql($state, $format, $printScope);
$types = db_fetch_all($sql, $params);

$taxEditId = (int) query('edit_tax', 0);
$editTaxRule = $taxEditId > 0
    ? db_fetch_one('SELECT * FROM salary_tax_rules WHERE id = ?', [$taxEditId])
    : null;
$taxSearch = trim((string) query('tax_q', ''));
$taxTypeFilter = strtoupper(trim((string) query('tax_rule_type', '')));
$taxStatusFilter = (string) query('tax_rule_status', '');
$taxWhere = [];
$taxParams = [];
if ($taxSearch !== '') {
    $taxWhere[] = '(name LIKE ? OR tax_type LIKE ? OR description LIKE ?)';
    $taxLike = '%' . $taxSearch . '%';
    array_push($taxParams, $taxLike, $taxLike, $taxLike);
}
if ($taxTypeFilter !== '') {
    $taxWhere[] = 'tax_type = ?';
    $taxParams[] = $taxTypeFilter;
}
if ($taxStatusFilter === 'active') {
    $taxWhere[] = 'is_active = 1';
} elseif ($taxStatusFilter === 'inactive') {
    $taxWhere[] = 'is_active = 0';
}
$taxSql = 'SELECT * FROM salary_tax_rules';
if ($taxWhere) $taxSql .= ' WHERE ' . implode(' AND ', $taxWhere);
$taxSql .= ' ORDER BY tax_type, tax_level, minimum_taxable_amount, effective_date, id';
$taxRules = db_fetch_all($taxSql, $taxParams);
$taxRuleTypes = db_fetch_all('SELECT DISTINCT tax_type FROM salary_tax_rules ORDER BY tax_type');

if ($format === 'csv' && query('section', '') === 'tax-rules') {
    header('Content-Type:text/csv;charset=utf-8');
    header('Content-Disposition:attachment;filename="nhl_salary_tax_rules_' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['Tax', 'Tax Type', 'Band', 'Minimum Salary', 'Maximum Salary', 'Rate', 'Fixed Amount', 'Calculation Base', 'Effective Date', 'Expiry Date', 'Status'], ',', '"', '\\');
    foreach ($taxRules as $rule) {
        fputcsv($out, [
            csv_safe_text($rule['name']),
            csv_safe_text($rule['tax_type']),
            (int) $rule['tax_level'],
            $rule['minimum_taxable_amount'],
            $rule['maximum_taxable_amount'],
            parse_whole_percentage_rate((string) $rule['tax_rate']) === null
                ? 'Invalid rate'
                : (string) (int) $rule['tax_rate'] . '%',
            $rule['fixed_tax_amount'],
            csv_safe_text($rule['calculation_base']),
            $rule['effective_date'],
            $rule['expiry_date'],
            $rule['is_active'] ? 'Active' : 'Inactive',
        ], ',', '"', '\\');
    }
    fclose($out);
    exit;
}

if ($format === 'csv') {
    header('Content-Type:text/csv;charset=utf-8');
    header('Content-Disposition:attachment;filename="nhl_deduction_type_report_' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['Code', 'Name', 'Category', 'Method', 'Base', 'Default', 'Status', 'Assignments'], ',', '"', '\\');
    foreach ($types as $t) {
        fputcsv($out, [
            csv_safe_text($t['code']), csv_safe_text($t['name']), csv_safe_text($t['category']),
            csv_safe_text($t['calculation_method']), csv_safe_text($t['calculation_base']),
            $t['calculation_method'] === 'PERCENTAGE'
                ? (($t['is_statutory'] || $t['category'] === 'STATUTORY')
                    ? (parse_whole_percentage_rate((string) $t['default_percentage']) === null
                        ? 'Invalid rate'
                        : (string) (int) $t['default_percentage'] . '%')
                    : $t['default_percentage'])
                : $t['default_amount'],
            $t['is_active'] ? 'Active' : 'Inactive', (int) $t['assignment_count'],
        ], ',', '"', '\\');
    }
    fclose($out);
    exit;
}

$methodOptions = [
    ['value' => 'FIXED', 'label' => 'Fixed amount', 'selected' => ($editType['calculation_method'] ?? 'FIXED') === 'FIXED'],
    ['value' => 'PERCENTAGE', 'label' => 'Percentage', 'selected' => ($editType['calculation_method'] ?? '') === 'PERCENTAGE'],
];
$categoryOptions = [
    ['value' => 'STATUTORY', 'label' => 'Statutory', 'selected' => ($editType['category'] ?? '') === 'STATUTORY'],
    ['value' => 'LOAN', 'label' => 'Loan', 'selected' => ($editType['category'] ?? '') === 'LOAN'],
    ['value' => 'ADVANCE', 'label' => 'Advance', 'selected' => ($editType['category'] ?? '') === 'ADVANCE'],
    ['value' => 'ABSENCE', 'label' => 'Absence', 'selected' => ($editType['category'] ?? '') === 'ABSENCE'],
    ['value' => 'WELFARE', 'label' => 'Welfare', 'selected' => ($editType['category'] ?? '') === 'WELFARE'],
    ['value' => 'OTHER', 'label' => 'Other', 'selected' => ($editType['category'] ?? 'OTHER') === 'OTHER'],
];
$baseOptions = [
    ['value' => 'BASIC_PAY', 'label' => 'Basic Pay', 'selected' => ($editType['calculation_base'] ?? '') === 'BASIC_PAY'],
    ['value' => 'GROSS_EARNINGS', 'label' => 'Gross Earnings', 'selected' => ($editType['calculation_base'] ?? 'GROSS_EARNINGS') === 'GROSS_EARNINGS'],
    ['value' => 'TAXABLE_EARNINGS', 'label' => 'Taxable Earnings', 'selected' => ($editType['calculation_base'] ?? '') === 'TAXABLE_EARNINGS'],
    ['value' => 'GROSS_TAXABLE_EARNINGS', 'label' => 'Gross Taxable Earnings', 'selected' => ($editType['calculation_base'] ?? '') === 'GROSS_TAXABLE_EARNINGS'],
    ['value' => 'OTHER_TAXABLE_EARNINGS', 'label' => 'Other Configured Taxable Earnings', 'selected' => ($editType['calculation_base'] ?? '') === 'OTHER_TAXABLE_EARNINGS'],
];
$editTypeIsStatutoryPercentage = $editType
    && ((bool) $editType['is_statutory'] || $editType['category'] === 'STATUTORY')
    && $editType['calculation_method'] === 'PERCENTAGE';
$editRateIsValid = !$editTypeIsStatutoryPercentage
    || parse_whole_percentage_rate((string) $editType['default_percentage']) !== null;
$editTypeRate = $editTypeIsStatutoryPercentage && !$editRateIsValid
    ? ''
    : (string) ($editType['default_percentage'] ?? '0');
$editRateAttributes = $editTypeIsStatutoryPercentage
    ? 'step="1" min="0" max="100" id="deduction-default-percentage"'
    : 'step="0.01" min="0" max="100" id="deduction-default-percentage"';

layout_header('Deduction Types', $totalRows . ' types');
render_report_header('Deduction Type Register', array_values(report_filters_active([
    'q' => 'Search',
    'category' => 'Category',
    'status' => 'Status',
])));
page_header('Deduction Types', 'Create and configure reusable deduction policies',
    btn('Statutory Tax Rules', '/deductions/types.php#tax-rules', 'outline-primary', 'sm', 'percent')
        . ' ' . btn('Assign to Employees', '/deductions/employee-deductions.php', 'primary', 'sm', 'credit-card'));
?>
<div class="mb-3 no-print"><?= render_report_print_buttons(report_print_href('all'), report_export_href('csv')) ?></div>
<div class="row g-3">
    <div class="col-lg-5">
        <?php form_section($editType ? 'Edit Deduction Type' : 'Add Deduction Type'); ?>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="<?= $editType ? 'update' : 'create' ?>">
                <?php if ($editType): ?><input type="hidden" name="type_id" value="<?= (int) $editType['id'] ?>"><?php endif; ?>
                <?php form_group('Name', form_input('name', $editType['name'] ?? '', 'text', true), true); ?>
                <?php form_group('Category', form_select('category', $categoryOptions), true); ?>
                <?php form_group('Calculation Method', form_select('calculation_method', $methodOptions), true); ?>
                <?php form_group('Default Amount (UGX)', form_money_input('default_amount', $editType ? number_format((float) $editType['default_amount'], 2, '.', '') : '0')); ?>
                <?php form_group('Default Percentage (%)', form_input('default_percentage', $editTypeRate, 'number', false, '', $editRateAttributes)); ?>
                <?php if ($editTypeIsStatutoryPercentage && !$editRateIsValid): ?>
                    <div class="form-text text-danger mb-2">The stored rate is not a whole percentage. Enter a valid whole number; the existing value was not rounded.</div>
                <?php endif; ?>
                <?php form_group('Calculation Base', form_select('calculation_base', $baseOptions), true); ?>
                <?php form_group('Effective Date', form_input('effective_date', $editType['effective_date'] ?? today_date(), 'date', true)); ?>
                <?php form_group('Expiry Date', form_input('expiry_date', $editType['expiry_date'] ?? '', 'date')); ?>
                <div class="form-check mb-2">
                    <input class="form-check-input" type="checkbox" name="is_statutory" value="1" id="deduction_statutory"
                           <?= ($editType['is_statutory'] ?? 0) || (($editType['category'] ?? '') === 'STATUTORY') ? 'checked' : '' ?>>
                    <label class="form-check-label" for="deduction_statutory">Statutory deduction</label>
                </div>
                <div class="form-check mb-2">
                    <input class="form-check-input" type="checkbox" name="is_mandatory" value="1" id="deduction_mandatory"
                           <?= ($editType['is_mandatory'] ?? 0) ? 'checked' : '' ?>>
                    <label class="form-check-label" for="deduction_mandatory">Mandatory classification</label>
                </div>
                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" name="is_active" value="1" id="deduction_active"
                           <?= ($editType['is_active'] ?? 1) ? 'checked' : '' ?>>
                    <label class="form-check-label" for="deduction_active">Active</label>
                </div>
                <?php form_group('Description', form_textarea('description', $editType['description'] ?? '')); ?>
                <?= btn_submit($editType ? 'Update Deduction Type' : 'Add Deduction Type', 'primary', '', 'save') ?>
            </form>
        <?php card_end(); ?>
    </div>
    <div class="col-lg-7">
        <?php card_start('Search & Filter', '', true); ?>
            <form method="get" class="row g-2">
                <div class="col-md-5"><?php form_group('Search', form_input('q', $search, 'search', false, 'Name, code or description')); ?></div>
                <div class="col-md-3"><?php form_group('Category', form_select('category', [
                    ['value' => '', 'label' => 'All'],
                    ['value' => 'STATUTORY', 'label' => 'Statutory'],
                    ['value' => 'LOAN', 'label' => 'Loan'],
                    ['value' => 'ADVANCE', 'label' => 'Advance'],
                    ['value' => 'ABSENCE', 'label' => 'Absence'],
                    ['value' => 'WELFARE', 'label' => 'Welfare'],
                    ['value' => 'OTHER', 'label' => 'Other'],
                ])); ?></div>
                <div class="col-md-3"><?php form_group('Status', form_select('status', [
                    ['value' => '', 'label' => 'All'],
                    ['value' => 'active', 'label' => 'Active'],
                    ['value' => 'inactive', 'label' => 'Inactive'],
                ])); ?></div>
                <div class="col-md-2">
                    <label class="form-label small text-muted mb-1">Rows</label>
                    <select name="per_page" class="form-select">
                        <?php foreach ([5, 10, 25, 50, 100] as $size): ?><option value="<?= $size ?>" <?= $state['per_page'] === $size ? 'selected' : '' ?>><?= $size ?></option><?php endforeach; ?>
                        <option value="all" <?= $state['per_page'] === 0 ? 'selected' : '' ?>>All</option>
                    </select>
                </div>
                <div class="col-md-1 d-flex align-items-end"><button class="btn btn-outline-secondary w-100" type="submit"><i class="bi bi-search"></i></button></div>
            </form>
        <?php card_end(); ?>

        <?php card_start('Deduction Types (' . $totalRows . ')', '', true); ?>
            <?php if (empty($types)): ?>
                <?php empty_state('No deduction types', 'Add a deduction type or adjust filters.', 'dash-circle'); ?>
            <?php else: ?>
                <?php table_start(['Code', 'Name', 'Category', 'Method / Base', 'Default', 'Effective', 'Status', 'Actions']); ?>
                    <?php foreach ($types as $t): ?>
                        <tr>
                            <td><code><?= e($t['code']) ?></code></td>
                            <td>
                                <div class="fw-semibold"><?= e($t['name']) ?></div>
                                <div class="text-muted small"><?= e(truncate($t['description'], 45)) ?></div>
                            </td>
                            <td><?= e(humanize_enum($t['category'])) ?><?= $t['is_mandatory'] ? '<div class="small text-muted">Mandatory</div>' : '' ?></td>
                            <td class="small"><?= e(humanize_enum($t['calculation_method'])) ?><div class="text-muted"><?= e(humanize_enum($t['calculation_base'])) ?></div></td>
                            <td>
                                <?php if ($t['calculation_method'] === 'PERCENTAGE'): ?>
                                    <?php if ($t['is_statutory'] || $t['category'] === 'STATUTORY'): ?>
                                        <?= parse_whole_percentage_rate((string) $t['default_percentage']) === null
                                            ? '<span class="text-danger">Invalid rate</span>'
                                            : e((string) (int) $t['default_percentage'] . '%') ?>
                                    <?php else: ?>
                                        <?= e(number_format((float) $t['default_percentage'], 2) . '%') ?>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <?= e(money($t['default_amount'])) ?>
                                <?php endif; ?>
                            </td>
                            <td class="small"><?= e(fmt_date($t['effective_date'])) ?><?= $t['expiry_date'] ? '<div class="text-muted">to ' . e(fmt_date($t['expiry_date'])) . '</div>' : '' ?></td>
                            <td><?= badge($t['is_active'] ? 'Active' : 'Inactive', $t['is_active'] ? 'success' : 'secondary') ?></td>
                            <td class="text-nowrap">
                                <?= btn('Edit', '/deductions/types.php?edit=' . (int) $t['id'], 'outline-secondary', 'sm', 'pencil') ?>
                                <?php if ($t['is_active']): ?>
                                    <form method="post" class="d-inline">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="deactivate">
                                        <input type="hidden" name="type_id" value="<?= (int) $t['id'] ?>">
                                        <button class="btn btn-outline-danger btn-sm" type="submit" onclick="return confirm('Deactivate this deduction type?')">Deactivate</button>
                                    </form>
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
<section id="tax-rules" class="mt-4">
    <?php if (is_admin()): ?>
        <div class="row g-3">
            <div class="col-lg-5">
                <?php form_section($editTaxRule ? 'Edit Statutory Tax Rule' : 'Add Statutory Tax Rule'); ?>
                    <form method="post">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="save_tax_rule">
                        <?php if ($editTaxRule): ?>
                            <input type="hidden" name="tax_rule_id" value="<?= (int) $editTaxRule['id'] ?>">
                        <?php endif; ?>
                        <?php form_group('Tax Name', form_input('tax_name', $editTaxRule['name'] ?? '', 'text', true, '', 'maxlength="150"'), true); ?>
                        <?php form_group('Tax Code / Type', form_input(
                            'tax_type',
                            $editTaxRule['tax_type'] ?? '',
                            'text',
                            true,
                            'e.g. PAYE or LOCAL_LEVY',
                            'maxlength="30" pattern="[A-Za-z][A-Za-z0-9_]{0,29}" title="Use 1–30 letters, numbers or underscores; start with a letter."'
                        ), true); ?>
                        <div class="form-text mb-2">Rules with the same code form the same tax schedule. Keep PAYE and NSSF codes unchanged to preserve their existing employee settings.</div>
                        <?php form_group('Description', form_textarea('tax_description', $editTaxRule['description'] ?? '', 'Optional rule description')); ?>
                        <div class="row g-2">
                            <div class="col-4"><?php form_group('Tax Level / Band', form_input('tax_level', (string) ($editTaxRule['tax_level'] ?? 1), 'number', true, '', 'min="1" step="1"')); ?></div>
                            <div class="col-4"><?php form_group('Minimum Salary', form_money_input('minimum_taxable_amount', $editTaxRule ? number_format((float) $editTaxRule['minimum_taxable_amount'], 2, '.', '') : '0')); ?></div>
                            <div class="col-4"><?php form_group('Maximum Salary', form_money_input('maximum_taxable_amount', $editTaxRule && $editTaxRule['maximum_taxable_amount'] !== null ? number_format((float) $editTaxRule['maximum_taxable_amount'], 2, '.', '') : '')); ?></div>
                        </div>
                        <?php
                        $taxRateField = $editTaxRule
                            && parse_whole_percentage_rate((string) $editTaxRule['tax_rate']) === null
                            ? ''
                            : (string) ($editTaxRule['tax_rate'] ?? '0');
                        ?>
                        <?php form_group('Tax Rate (%) — whole number only', form_input(
                            'tax_rate',
                            $taxRateField,
                            'number',
                            true,
                            '',
                            'step="1" min="0" max="100" inputmode="numeric"'
                        ), true, 'Decimal rates are rejected; monetary results retain cents.'); ?>
                        <?php if ($editTaxRule && $taxRateField === ''): ?>
                            <div class="form-text text-danger mb-2">This stored rate is not a whole percentage. Enter a valid whole number; the existing value was not rounded.</div>
                        <?php endif; ?>
                        <?php form_group('Fixed Tax Amount (UGX)', form_money_input('fixed_tax_amount', $editTaxRule ? number_format((float) $editTaxRule['fixed_tax_amount'], 2, '.', '') : '0')); ?>
                        <?php form_group('Calculation Base', form_select('calculation_base', [
                            ['value' => 'BASIC_PAY', 'label' => 'Basic Pay', 'selected' => ($editTaxRule['calculation_base'] ?? '') === 'BASIC_PAY'],
                            ['value' => 'GROSS_EARNINGS', 'label' => 'Gross Earnings', 'selected' => ($editTaxRule['calculation_base'] ?? '') === 'GROSS_EARNINGS'],
                            ['value' => 'TAXABLE_EARNINGS', 'label' => 'Taxable Earnings', 'selected' => ($editTaxRule['calculation_base'] ?? '') === 'TAXABLE_EARNINGS'],
                            ['value' => 'GROSS_TAXABLE_EARNINGS', 'label' => 'Gross Taxable Earnings', 'selected' => ($editTaxRule['calculation_base'] ?? 'GROSS_TAXABLE_EARNINGS') === 'GROSS_TAXABLE_EARNINGS'],
                            ['value' => 'OTHER_TAXABLE_EARNINGS', 'label' => 'Other Configured Taxable Earnings', 'selected' => ($editTaxRule['calculation_base'] ?? '') === 'OTHER_TAXABLE_EARNINGS'],
                        ]), true); ?>
                        <div class="row g-2">
                            <div class="col-md-6"><?php form_group('Effective Date', form_input('effective_date', $editTaxRule['effective_date'] ?? today_date(), 'date', true)); ?></div>
                            <div class="col-md-6"><?php form_group('Expiry Date', form_input('expiry_date', $editTaxRule['expiry_date'] ?? '', 'date')); ?></div>
                        </div>
                        <div class="form-check mb-3">
                            <input class="form-check-input" type="checkbox" name="is_active" value="1" id="tax_rule_active"
                                <?= ($editTaxRule['is_active'] ?? 1) ? 'checked' : '' ?>>
                            <label class="form-check-label" for="tax_rule_active">Active</label>
                        </div>
                        <?= btn_submit($editTaxRule ? 'Update Tax Rule' : 'Add Tax Rule', 'primary', '', 'save') ?>
                        <?php if ($editTaxRule): ?>
                            <?= btn('Cancel', '/deductions/types.php#tax-rules', 'outline-secondary', 'sm', 'x-circle') ?>
                        <?php endif; ?>
                    </form>
                <?php card_end(); ?>
            </div>
            <div class="col-lg-7">
    <?php else: ?>
        <div>
    <?php endif; ?>
        <?php card_start('Statutory Tax Rules (' . count($taxRules) . ')', '', true); ?>
            <div class="mb-3 no-print">
                <?= render_report_print_buttons(
                    report_print_href('all', ['section' => 'tax-rules']),
                    report_export_href('csv', ['section' => 'tax-rules'])
                ) ?>
            </div>
            <form method="get" class="row g-2 mb-3 no-print">
                <input type="hidden" name="section" value="tax-rules">
                <div class="col-md-5">
                    <label class="form-label small text-muted mb-1">Search</label>
                    <input type="search" name="tax_q" class="form-control" value="<?= e($taxSearch) ?>" placeholder="Tax name, code or description">
                </div>
                <div class="col-md-3">
                    <label class="form-label small text-muted mb-1">Tax Type</label>
                    <select name="tax_rule_type" class="form-select">
                        <option value="">All</option>
                        <?php foreach ($taxRuleTypes as $type): ?>
                            <option value="<?= e($type['tax_type']) ?>" <?= $taxTypeFilter === $type['tax_type'] ? 'selected' : '' ?>>
                                <?= e($type['tax_type']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small text-muted mb-1">Status</label>
                    <select name="tax_rule_status" class="form-select">
                        <option value="">All</option>
                        <option value="active" <?= $taxStatusFilter === 'active' ? 'selected' : '' ?>>Active</option>
                        <option value="inactive" <?= $taxStatusFilter === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                    </select>
                </div>
                <div class="col-md-2 d-flex align-items-end">
                    <button class="btn btn-outline-secondary w-100" type="submit"><i class="bi bi-search"></i> Filter</button>
                </div>
            </form>
            <?php if (empty($taxRules)): ?>
                <?php empty_state('No statutory tax rules', 'Add a rule or adjust the filters.', 'percent'); ?>
            <?php else: ?>
                <?php table_start(['Tax', 'Type / Band', 'Salary Bracket', 'Rate', 'Base', 'Effective', 'Status', 'Actions']); ?>
                    <?php foreach ($taxRules as $rule): ?>
                        <tr>
                            <td>
                                <div class="fw-semibold"><?= e($rule['name']) ?></div>
                                <?php if (!empty($rule['description'])): ?>
                                    <div class="small text-muted"><?= e(truncate($rule['description'], 70)) ?></div>
                                <?php endif; ?>
                            </td>
                            <td><?= e($rule['tax_type']) ?><div class="small text-muted">Band <?= (int) $rule['tax_level'] ?></div></td>
                            <td class="small"><?= e(money($rule['minimum_taxable_amount'])) ?> — <?= $rule['maximum_taxable_amount'] === null ? 'Unlimited' : e(money($rule['maximum_taxable_amount'])) ?></td>
                            <td>
                                <?= parse_whole_percentage_rate((string) $rule['tax_rate']) === null
                                    ? '<span class="text-danger">Invalid rate</span>'
                                    : e((string) (int) $rule['tax_rate'] . '%') ?>
                                <?php if ((float) $rule['fixed_tax_amount'] > 0): ?>
                                    <div class="small text-muted">+<?= e(money($rule['fixed_tax_amount'])) ?> fixed</div>
                                <?php endif; ?>
                            </td>
                            <td class="small"><?= e(humanize_enum($rule['calculation_base'])) ?></td>
                            <td class="small">
                                <?= e(fmt_date($rule['effective_date'])) ?>
                                <?php if ($rule['expiry_date']): ?><div class="text-muted">to <?= e(fmt_date($rule['expiry_date'])) ?></div><?php endif; ?>
                            </td>
                            <td><?= badge($rule['is_active'] ? 'Active' : 'Inactive', $rule['is_active'] ? 'success' : 'secondary') ?></td>
                            <td class="text-nowrap">
                                <?php if (is_admin()): ?>
                                    <?= btn('Edit', '/deductions/types.php?edit_tax=' . (int) $rule['id'] . '#tax-rules', 'outline-secondary', 'sm', 'pencil') ?>
                                    <form method="post" class="d-inline">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="toggle_tax_rule">
                                        <input type="hidden" name="tax_rule_id" value="<?= (int) $rule['id'] ?>">
                                        <button class="btn btn-outline-<?= $rule['is_active'] ? 'danger' : 'success' ?> btn-sm" type="submit">
                                            <?= $rule['is_active'] ? 'Deactivate' : 'Activate' ?>
                                        </button>
                                    </form>
                                <?php else: ?>
                                    <span class="text-muted small">HR administrator only</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php table_end(); ?>
            <?php endif; ?>
        <?php card_end(); ?>
    <?php if (is_admin()): ?>
            </div>
        </div>
    <?php else: ?>
        </div>
    <?php endif; ?>
</section>
<script>
(() => {
    const percentage = document.getElementById('deduction-default-percentage');
    const statutory = document.getElementById('deduction_statutory');
    const category = document.querySelector('select[name="category"]');
    const method = document.querySelector('select[name="calculation_method"]');
    if (!percentage || !statutory || !category || !method) return;
    const updateRateStep = () => {
        const wholeRate = (statutory.checked || category.value === 'STATUTORY')
            && method.value === 'PERCENTAGE';
        percentage.step = wholeRate ? '1' : '0.01';
        percentage.max = '100';
    };
    statutory.addEventListener('change', updateRateStep);
    category.addEventListener('change', updateRateStep);
    method.addEventListener('change', updateRateStep);
    updateRateStep();
})();
</script>
<?php render_report_auto_print(); ?>
<?php layout_footer(); ?>
