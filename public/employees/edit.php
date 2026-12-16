<?php
/**
 * Edit Employee - reuse the create form pattern, pre-filled (Bootstrap 5).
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

$id = (int) query('id', 0);
if ($id <= 0) redirect_with_error('/employees/index.php', 'Employee not found.');

$emp = db_fetch_one("SELECT * FROM employees WHERE id = ?", [$id]);
if (!$emp) redirect_with_error('/employees/index.php', 'Employee not found.');

$departments = db_fetch_all("SELECT id, name FROM departments WHERE is_active = 1 ORDER BY name");
$positions   = db_fetch_all(
    "SELECT p.id, p.title, p.department_id, j.name AS grade_name, j.min_salary, j.max_salary
     FROM positions p LEFT JOIN job_grades j ON j.id = p.job_grade_id
     WHERE p.is_active = 1 ORDER BY p.title"
);
$grades      = db_fetch_all("SELECT id, name, min_salary, max_salary FROM job_grades ORDER BY level");

layout_header("Edit: {$emp['first_name']} {$emp['last_name']}", $emp['employee_number']);

breadcrumb([['label' => 'Employees', 'href' => '/employees/index.php'], ['label' => $emp['employee_number'], 'href' => "/employees/profile.php?id=$id"], ['label' => 'Edit']]);
page_header('Edit Employee', '', btn('Cancel', "/employees/profile.php?id=$id", 'outline-secondary', 'sm', 'arrow-left'));
?>

<form method="post" action="<?= e(app_url('/actions/employee/update.php')) ?>" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <input type="hidden" name="id" value="<?= (int)$id ?>">

    <?php form_section('Personal Details'); ?>
    <div class="row g-3">
        <div class="col-md-3"><?php form_group('Employee Number', form_input('employee_number', $emp['employee_number'], 'text', false, '', 'readonly')); ?></div>
        <div class="col-md-3"><?php form_group('First Name', form_input('first_name', $emp['first_name'], 'text', true), true); ?></div>
        <div class="col-md-3"><?php form_group('Last Name', form_input('last_name', $emp['last_name'], 'text', true), true); ?></div>
        <div class="col-md-3"><?php form_group('Other Names', form_input('other_names', $emp['other_names'])); ?></div>
        <div class="col-md-3">
            <?php
            $genderOpts = [];
            foreach (['MALE','FEMALE','OTHER'] as $g) $genderOpts[] = ['value' => $g, 'label' => humanize_enum($g), 'selected' => $emp['gender'] === $g];
            form_group('Gender', form_select('gender', $genderOpts));
            ?>
        </div>
        <div class="col-md-3"><?php form_group('Date of Birth', form_input('date_of_birth', $emp['date_of_birth'], 'date')); ?></div>
        <div class="col-md-3"><?php form_group('Nationality', form_input('nationality', $emp['nationality'])); ?></div>
        <div class="col-md-3"><?php form_group('National ID', form_input('national_id', $emp['national_id'])); ?></div>
    </div>
    <?php card_end(); ?>

    <?php form_section('Contact Details'); ?>
    <div class="row g-3">
        <div class="col-md-4"><?php form_group('Phone', form_input('phone', $emp['phone'], 'tel')); ?></div>
        <div class="col-md-4"><?php form_group('Email', form_input('email', $emp['email'], 'email')); ?></div>
        <div class="col-md-4"><?php form_group('Residential Address', form_input('residential_address', $emp['residential_address'])); ?></div>
        <div class="col-md-4"><?php form_group('Emergency Contact Name', form_input('emergency_contact_name', $emp['emergency_contact_name'])); ?></div>
        <div class="col-md-4"><?php form_group('Emergency Phone', form_input('emergency_contact_phone', $emp['emergency_contact_phone'], 'tel')); ?></div>
        <div class="col-md-4"><?php form_group('Relationship', form_input('emergency_contact_relationship', $emp['emergency_contact_relationship'])); ?></div>
    </div>
    <?php card_end(); ?>

    <?php form_section('Photograph'); ?>
    <div class="row g-3 align-items-center">
        <div class="col-md-6">
            <label class="form-label small fw-semibold">Replace Photo (optional)</label>
            <input type="file" name="photograph" class="form-control" accept="image/jpeg,image/png,image/webp,image/gif">
            <?php if ($emp['photograph']): ?><div class="form-text">Current: <a href="<?= e(private_file_url($emp['photograph'])) ?>" target="_blank">view photo</a></div><?php endif; ?>
        </div>
    </div>
    <?php card_end(); ?>

    <?php form_section('Employment'); ?>
    <div class="row g-3">
        <div class="col-md-3">
            <?php
            $deptOpts = [['value' => '', 'label' => '—']];
            foreach ($departments as $d) $deptOpts[] = ['value' => $d['id'], 'label' => $d['name'], 'selected' => (int)$emp['department_id'] === (int)$d['id']];
            form_group('Department', form_select('department_id', $deptOpts));
            ?>
        </div>
        <div class="col-md-3">
            <?php
            $posOpts = [['value' => '', 'label' => '—']];
            foreach ($positions as $p) $posOpts[] = [
                'value' => $p['id'],
                'label' => $p['title'],
                'selected' => (int)$emp['position_id'] === (int)$p['id'],
                'data' => 'data-dept="' . $p['department_id'] . '" data-grade="' . e($p['grade_name'] ?? '') .
                    '" data-min="' . e($p['min_salary'] ?? '') . '" data-max="' . e($p['max_salary'] ?? '') . '"',
            ];
            form_group('Position', form_select('position_id', $posOpts));
            ?>
        </div>
        <div class="col-md-3">
            <?php
            $gradeOpts = [['value' => '', 'label' => '—']];
            foreach ($grades as $g) $gradeOpts[] = [
                'value' => $g['id'],
                'label' => $g['name'],
                'selected' => (int)$emp['job_grade_id'] === (int)$g['id'],
                'data' => 'data-min="' . e($g['min_salary']) . '" data-max="' . e($g['max_salary']) . '"',
            ];
            form_group('Job Grade', form_select('job_grade_id', $gradeOpts));
            ?>
        </div>
        <div class="col-md-3"><?php form_group('Employment Date', form_input('employment_date', $emp['employment_date'], 'date')); ?></div>
        <div class="col-md-3">
            <?php
            $ctOpts = [];
            foreach (['PERMANENT','CONTRACT','PROBATION','INTERN','CONSULTANT'] as $c) $ctOpts[] = ['value' => $c, 'label' => humanize_enum($c), 'selected' => $emp['contract_type'] === $c];
            form_group('Contract Type', form_select('contract_type', $ctOpts));
            ?>
        </div>
        <div class="col-md-3"><?php form_group('Contract Start', form_input('contract_start_date', $emp['contract_start_date'], 'date')); ?></div>
        <div class="col-md-3"><?php form_group('Contract End', form_input('contract_end_date', $emp['contract_end_date'], 'date')); ?></div>
        <div class="col-12">
            <div class="alert alert-info py-2 mb-0 small">
                Employment status is managed through the employee profile so status changes are recorded with their effective date and history.
                Current status: <strong><?= e(humanize_enum($emp['employment_status'])) ?></strong>.
            </div>
        </div>
    </div>
    <?php card_end(); ?>

    <?php form_section('Salary & Bank'); ?>
    <div class="row g-3">
        <div class="col-md-3"><?php form_group('Basic Salary (UGX)', form_money_input('basic_salary', number_format((float)$emp['basic_salary'], 0, '.', ','))); ?></div>
        <div class="col-md-3"><?php form_group('Bank Name', form_input('bank_name', $emp['bank_name'])); ?></div>
        <div class="col-md-3"><?php form_group('Account Name', form_input('bank_account_name', $emp['bank_account_name'])); ?></div>
        <div class="col-md-3"><?php form_group('Account Number', form_input('bank_account_number', $emp['bank_account_number'])); ?></div>
        <div class="col-12"><div class="form-text" id="band-hint"></div></div>
    </div>
    <?php card_end(); ?>

    <?php form_section('Notes'); ?>
    <div class="mb-0"><?php form_group('', form_textarea('notes', $emp['notes'])); ?></div>
    <?php card_end(); ?>

    <div class="d-flex justify-content-end gap-2 mt-3">
        <a href="<?= e(app_url('/employees/profile.php?id=' . (int) $id)) ?>" class="btn btn-outline-secondary">Cancel</a>
        <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg"></i> Save Changes</button>
    </div>
</form>

<script>
document.querySelector('select[name="department_id"]').addEventListener('change', function() {
    var deptId = this.value;
    document.querySelectorAll('select[name="position_id"] option').forEach(function(opt) {
        if (!opt.value) { opt.style.display = ''; return; }
        opt.style.display = (!deptId || opt.dataset.dept === deptId) ? '' : 'none';
    });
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
    var gradeName = gradeOpt ? gradeOpt.text : (opt.dataset.grade || 'Position grade');
    hint.textContent = 'Band for ' + gradeName + ': ' +
        Number(opt.dataset.min).toLocaleString('en-US') + ' – ' + Number(opt.dataset.max).toLocaleString('en-US') + ' UGX. The salary must be within this range.';
}
if (gradeSel) gradeSel.addEventListener('change', updateBandHint);
document.querySelector('select[name="position_id"]').addEventListener('change', updateBandHint);
updateBandHint();
</script>
<?php layout_footer(); ?>
