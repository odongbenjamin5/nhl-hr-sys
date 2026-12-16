<?php
/**
 * Company Details settings.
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
    $name = trim(post('name'));
    $legalName = trim(post('legal_name', ''));
    $address = trim(post('address', ''));
    $phone = trim(post('phone', ''));
    $email = trim(post('email', ''));
    $website = trim(post('website', ''));
    $tin = trim(post('tin_number', ''));
    $nssf = trim(post('nssf_registration_number', ''));
    $currency = trim(post('currency_code', 'UGX'));

    db_execute(
        "UPDATE company SET name = ?, legal_name = ?, address = ?, phone = ?, email = ?, website = ?, tin_number = ?, nssf_registration_number = ?, currency_code = ? WHERE id = ?",
        [$name, $legalName, $address, $phone, $email, $website, $tin, $nssf, $currency, $company['id']]
    );
    log_audit('UPDATE', 'company', (string)$company['id'], 'Updated company details');
    redirect_with_success('/settings/company.php', 'Company details updated.');
}

layout_header('Company Details');
breadcrumb([['label' => 'Settings', 'href' => '/settings/company.php'], ['label' => 'Company']]);
page_header('Company Details', 'Configure organisation details used across the system');
?>
<?php form_section('Company Information'); ?>
    <form method="post">
        <?= csrf_field() ?>
        <div class="row g-2">
            <div class="col-md-6"><?php form_group('Name', form_input('name', $company['name'], 'text', true), true); ?></div>
            <div class="col-md-6"><?php form_group('Legal Name', form_input('legal_name', $company['legal_name'], 'text')); ?></div>
            <div class="col-12"><?php form_group('Address', form_input('address', $company['address'], 'text')); ?></div>
            <div class="col-md-4"><?php form_group('Phone', form_input('phone', $company['phone'], 'text')); ?></div>
            <div class="col-md-4"><?php form_group('Email', form_input('email', $company['email'], 'email')); ?></div>
            <div class="col-md-4"><?php form_group('Website', form_input('website', $company['website'], 'text')); ?></div>
            <div class="col-md-4"><?php form_group('TIN Number', form_input('tin_number', $company['tin_number'], 'text')); ?></div>
            <div class="col-md-4"><?php form_group('NSSF Registration', form_input('nssf_registration_number', $company['nssf_registration_number'], 'text')); ?></div>
            <div class="col-md-4"><?php form_group('Currency Code', form_input('currency_code', $company['currency_code'], 'text')); ?></div>
        </div>
        <?= btn_submit('Save Company Details', 'primary', '', 'save') ?>
    </form>
<?php card_end(); ?>
<?php layout_footer(); ?>
