<?php
/**
 * Payroll Settings.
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

$company = db_fetch_one("SELECT * FROM company LIMIT 1");

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verify_csrf()) {
    $cycleDay = (int) post('payroll_cycle_day', 25);
    $fym = (int) post('fiscal_year_start_month', 1);
    db_execute("UPDATE company SET payroll_cycle_day = ?, fiscal_year_start_month = ? WHERE id = ?", [$cycleDay, $fym, $company['id']]);
    log_audit('UPDATE', 'payroll_settings', null, 'Updated payroll settings');
    redirect_with_success('/settings/payroll.php', 'Payroll settings updated.');
}

$monthOptions = [];
for ($m = 1; $m <= 12; $m++) {
    $monthOptions[] = ['value' => $m, 'label' => month_name($m), 'selected' => (int)$company['fiscal_year_start_month'] === $m];
}

layout_header('Payroll Settings');
breadcrumb([['label' => 'Settings', 'href' => '/settings/company.php'], ['label' => 'Payroll']]);
page_header(
    'Payroll Settings',
    'Configure payroll cycle and statutory references',
    btn('Manage Statutory Taxes', '/deductions/types.php#tax-rules', 'primary', 'sm', 'percent')
);
?>
<?php form_section('Payroll Cycle'); ?>
    <form method="post">
        <?= csrf_field() ?>
        <div class="row g-2">
            <div class="col-md-4">
                <?php form_group('Payroll Cycle Day (of month)', form_input('payroll_cycle_day', (string)(int)$company['payroll_cycle_day'], 'number', false, '', 'min="1" max="28"'), false, 'The day of the month when payroll is normally processed (1-28).'); ?>
            </div>
            <div class="col-md-4">
                <?php form_group('Fiscal Year Start Month', form_select('fiscal_year_start_month', $monthOptions)); ?>
            </div>
            <div class="col-md-4">
                <?php form_group('Currency', form_input('currency_code', $company['currency_code'], 'text', false, '', 'readonly')); ?>
            </div>
        </div>
        <?= btn_submit('Save Payroll Settings', 'primary', '', 'save') ?>
    </form>
<?php card_end(); ?>

<?php
card_start('Configured Salary Tax Rules');
echo '<p class="text-muted small mb-3">PAYE, NSSF and other configured statutory rules are managed under Deductions and applied by effective period.</p>';
$statutory = db_fetch_all(
    "SELECT name, tax_type, tax_level, minimum_taxable_amount, maximum_taxable_amount,
            tax_rate, fixed_tax_amount, calculation_base, effective_date, expiry_date
     FROM salary_tax_rules
     WHERE is_active = 1
     ORDER BY tax_type, tax_level, effective_date"
);
if (empty($statutory)):
    empty_state('No salary tax rules', 'Configure statutory rules under Deductions.', 'percent');
else:
    table_start(['Name', 'Tax Type', 'Level', 'Bracket', 'Rate', 'Base', 'Effective']);
    foreach ($statutory as $d): ?>
        <tr>
            <td class="fw-semibold"><?= e($d['name']) ?></td>
            <td><?= e(humanize_enum($d['tax_type'])) ?></td>
            <td><?= (int) $d['tax_level'] ?></td>
            <td class="small"><?= e(money($d['minimum_taxable_amount'])) ?> — <?= $d['maximum_taxable_amount'] === null ? 'Unlimited' : e(money($d['maximum_taxable_amount'])) ?></td>
            <td><?= parse_whole_percentage_rate((string) $d['tax_rate']) === null
                ? '<span class="text-danger">Invalid rate</span>'
                : e((string) (int) $d['tax_rate'] . '%') ?><?= (float) $d['fixed_tax_amount'] > 0 ? '<div class="small text-muted">+' . e(money($d['fixed_tax_amount'])) . ' fixed</div>' : '' ?></td>
            <td class="small"><?= e(humanize_enum($d['calculation_base'])) ?></td>
            <td class="small"><?= e(fmt_date($d['effective_date'])) ?></td>
        </tr>
        <?php
    endforeach;
    table_end();
endif;
card_end();
layout_footer();
