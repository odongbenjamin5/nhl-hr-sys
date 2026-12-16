<?php
/**
 * Add Employee - full multi-section form (Bootstrap 5).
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

$departments = db_fetch_all("SELECT id, name FROM departments WHERE is_active = 1 ORDER BY name");
$positions   = db_fetch_all(
    "SELECT p.id, p.title, p.department_id, j.name AS grade_name, j.min_salary, j.max_salary
     FROM positions p LEFT JOIN job_grades j ON j.id = p.job_grade_id
     WHERE p.is_active = 1 ORDER BY p.title"
);
$grades      = db_fetch_all("SELECT id, name, min_salary, max_salary FROM job_grades ORDER BY level");
$nextEmpNo   = next_employee_number();

layout_header('Add Employee', 'Register a new staff profile');

breadcrumb([['label' => 'Employees', 'href' => '/employees/index.php'], ['label' => 'Add Employee']]);
page_header('Add Employee', 'All fields marked * are required.', btn('Back', '/employees/index.php', 'outline-secondary', 'sm', 'arrow-left'));
?>

<form method="post" action="<?= e(app_url('/actions/employee/create.php')) ?>" enctype="multipart/form-data">
    <?= csrf_field() ?>

    <?php
    form_section('Personal Details', '');
    ?>
    <div class="row g-3">
        <div class="col-md-3"><?php form_group('Employee Number', form_input('employee_number', $nextEmpNo, 'text', false, '', 'readonly'), false, 'Auto-generated.'); ?></div>
        <div class="col-md-3"><?php form_group('First Name', form_input('first_name', '', 'text', true), true); ?></div>
        <div class="col-md-3"><?php form_group('Last Name', form_input('last_name', '', 'text', true), true); ?></div>
        <div class="col-md-3"><?php form_group('Other Names', form_input('other_names')); ?></div>
        <div class="col-md-3">
            <?php
            form_group('Gender', form_select('gender', [
                ['value' => '', 'label' => 'Select…'],
                ['value' => 'MALE', 'label' => 'Male'],
                ['value' => 'FEMALE', 'label' => 'Female'],
                ['value' => 'OTHER', 'label' => 'Other'],
            ]), true);
            ?>
        </div>
        <div class="col-md-3"><?php form_group('Date of Birth', form_input('date_of_birth', '', 'date')); ?></div>
        <div class="col-md-3"><?php form_group('Nationality', form_input('nationality', 'Ugandan')); ?></div>
        <div class="col-md-3"><?php form_group('National ID (NIN)', form_input('national_id'), false, 'Must be unique.'); ?></div>
    </div>
    <?php card_end(); ?>

    <?php form_section('Contact Details', ''); ?>
    <div class="row g-3">
        <div class="col-md-4"><?php form_group('Phone', form_input('phone', '', 'tel', false, '+256 7XX XXX XXX')); ?></div>
        <div class="col-md-4"><?php form_group('Email', form_input('email', '', 'email')); ?></div>
        <div class="col-md-4"><?php form_group('Residential Address', form_input('residential_address')); ?></div>
    </div>
    <?php card_end(); ?>

    <?php form_section('Photograph', ''); ?>
    <div class="row g-3">
        <div class="col-md-6"><?php form_group('Profile Photo', '<input type="file" name="photograph" class="form-control" accept="image/jpeg,image/png,image/webp,image/gif">', false, 'JPG, PNG, WebP or GIF.'); ?></div>
    </div>
    <?php card_end(); ?>

    <?php form_section('Emergency Contact', ''); ?>
    <div class="row g-3">
        <div class="col-md-4"><?php form_group('Next of Kin Name', form_input('emergency_contact_name')); ?></div>
        <div class="col-md-4"><?php form_group('Emergency Phone', form_input('emergency_contact_phone', '', 'tel')); ?></div>
        <div class="col-md-4"><?php form_group('Relationship', form_input('emergency_contact_relationship', '', 'text', false, 'e.g. Spouse, Parent')); ?></div>
    </div>
    <?php card_end(); ?>

    <?php form_section('Employment', ''); ?>
    <div class="row g-3">
        <div class="col-md-3">
            <?php
            $deptOpts = [['value' => '', 'label' => 'Select department…']];
            foreach ($departments as $d) $deptOpts[] = ['value' => $d['id'], 'label' => $d['name']];
            form_group('Department', form_select('department_id', $deptOpts), true);
            ?>
        </div>
        <div class="col-md-3">
            <?php
            $posOpts = [['value' => '', 'label' => 'Select position…']];
            foreach ($positions as $p) $posOpts[] = [
                'value' => $p['id'],
                'label' => $p['title'],
                'data' => 'data-dept="' . $p['department_id'] . '" data-grade="' . e($p['grade_name'] ?? '') .
                    '" data-min="' . e($p['min_salary'] ?? '') . '" data-max="' . e($p['max_salary'] ?? '') . '"',
            ];
            form_group('Position', form_select('position_id', $posOpts), true);
            ?>
        </div>
        <div class="col-md-3">
            <?php
            $gradeOpts = [['value' => '', 'label' => 'Select grade…']];
            foreach ($grades as $g) $gradeOpts[] = [
                'value' => $g['id'],
                'label' => $g['name'] . ' (' . money($g['min_salary']) . ' – ' . money($g['max_salary']) . ')',
                'data' => 'data-min="' . e($g['min_salary']) . '" data-max="' . e($g['max_salary']) . '"',
            ];
            form_group('Job Grade', form_select('job_grade_id', $gradeOpts));
            ?>
        </div>
        <div class="col-md-3"><?php form_group('Employment Date', form_input('employment_date', today_date(), 'date', true), true); ?></div>
        <div class="col-md-3">
            <?php
            form_group('Contract Type', form_select('contract_type', [
                ['value' => 'PERMANENT', 'label' => 'Permanent'],
                ['value' => 'CONTRACT', 'label' => 'Fixed-term Contract'],
                ['value' => 'PROBATION', 'label' => 'Probation'],
                ['value' => 'INTERN', 'label' => 'Intern'],
                ['value' => 'CONSULTANT', 'label' => 'Consultant'],
            ]), true);
            ?>
        </div>
        <div class="col-md-3"><?php form_group('Contract Start', form_input('contract_start_date', today_date(), 'date')); ?></div>
        <div class="col-md-3"><?php form_group('Contract End', form_input('contract_end_date', '', 'date'), false, 'Leave blank for permanent.'); ?></div>
        <div class="col-md-3">
            <?php
            form_group('Employment Status', form_select('employment_status', [
                ['value' => 'ACTIVE', 'label' => 'Active'],
                ['value' => 'PROBATION', 'label' => 'Probation'],
                ['value' => 'ON_LEAVE', 'label' => 'On Leave'],
                ['value' => 'SUSPENDED', 'label' => 'Suspended'],
                ['value' => 'RESIGNED', 'label' => 'Resigned'],
                ['value' => 'TERMINATED', 'label' => 'Terminated'],
                ['value' => 'RETIRED', 'label' => 'Retired'],
            ]), true);
            ?>
        </div>
    </div>
    <?php card_end(); ?>

    <?php form_section('Salary & Bank', ''); ?>
    <div class="row g-3">
        <div class="col-md-3"><?php form_group('Basic Salary (UGX)', form_money_input('basic_salary', '0', true, 'e.g. 1,500,000'), true); ?></div>
        <div class="col-md-3"><?php form_group('Bank Name', form_input('bank_name')); ?></div>
        <div class="col-md-3"><?php form_group('Account Name', form_input('bank_account_name')); ?></div>
        <div class="col-md-3"><?php form_group('Account Number', form_input('bank_account_number')); ?></div>
        <div class="col-12"><div class="form-text" id="band-hint"></div></div>
    </div>
    <?php card_end(); ?>

    <?php form_section('Notes', ''); ?>
    <div class="mb-0"><?php form_group('', form_textarea('notes', '', 'Any additional information about this employee…')); ?></div>
    <?php card_end(); ?>

    <div class="d-flex justify-content-end gap-2 mt-3">
        <a href="<?= e(app_url('/employees/index.php')) ?>" class="btn btn-outline-secondary">Cancel</a>
        <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg"></i> Save Employee</button>
    </div>
</form>

<script>
document.querySelector('select[name="department_id"]').addEventListener('change', function() {
    var deptId = this.value;
    document.querySelectorAll('select[name="position_id"] option').forEach(function(opt) {
        if (!opt.value) { opt.style.display = ''; return; }
        opt.style.display = (!deptId || opt.dataset.dept === deptId) ? '' : 'none';
    });
    document.querySelector('select[name="position_id"]').value = '';
    updateBandHint();
});
// Grade band hint for the salary being entered
var gradeSel = document.querySelector('select[name="job_grade_id"]');
function updateBandHint() {
    var hint = document.getElementById('band-hint');
    if (!hint) return;
    var gradeOpt = gradeSel && gradeSel.value ? gradeSel.selectedOptions[0] : null;
    var positionSel = document.querySelector('select[name="position_id"]');
    var positionOpt = positionSel && positionSel.value ? positionSel.selectedOptions[0] : null;
    var opt = gradeOpt || positionOpt;
    if (!opt || opt.dataset.min === '' || opt.dataset.max === '') { hint.textContent = ''; return; }
    var gradeName = gradeOpt ? gradeSel.options[gradeSel.selectedIndex].text.split(' (')[0] : (opt.dataset.grade || 'Position grade');
    hint.textContent = 'Band for ' + gradeName + ': ' +
        Number(opt.dataset.min).toLocaleString('en-US') + ' – ' + Number(opt.dataset.max).toLocaleString('en-US') + ' UGX. The salary must be within this range.';
}
if (gradeSel) gradeSel.addEventListener('change', updateBandHint);
document.querySelector('select[name="position_id"]').addEventListener('change', updateBandHint);
updateBandHint();
</script>

<?php layout_footer(); ?>
