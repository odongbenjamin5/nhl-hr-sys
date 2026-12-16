<?php
/**
 * Update employee action.
 */
require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../../../includes/auth.php';
require_once __DIR__ . '/../../../includes/audit.php';
require_once __DIR__ . '/../../../includes/functions.php';

start_session();
require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_csrf()) {
    redirect('/employees/index.php');
}

$id = (int) post('id');
if (!$id) redirect_with_error('/employees/index.php', 'Employee not found.');

$emp = db_fetch_one("SELECT * FROM employees WHERE id = ?", [$id]);
if (!$emp) redirect_with_error('/employees/index.php', 'Employee not found.');

$firstName      = trim(post('first_name'));
$lastName       = trim(post('last_name'));
$otherNames     = trim(post('other_names', ''));
$gender         = post('gender', $emp['gender']);
$dob            = post('date_of_birth') ?: null;
$nationality    = trim(post('nationality', 'Ugandan'));
$nationalId     = trim(post('national_id', ''));
$phone          = trim(post('phone', ''));
$email          = trim(post('email', ''));
$address        = trim(post('residential_address', ''));
$emergencyName  = trim(post('emergency_contact_name', ''));
$emergencyPhone = trim(post('emergency_contact_phone', ''));
$emergencyRel   = trim(post('emergency_contact_relationship', ''));
$departmentId   = (int) post('department_id') ?: null;
$positionId     = (int) post('position_id') ?: null;
$gradeIdInput   = trim((string) post('job_grade_id', ''));
$gradeId        = $gradeIdInput === '' ? null : (int) $gradeIdInput;
$employmentDate = post('employment_date') ?: null;
$contractType   = post('contract_type', 'PERMANENT');
$contractStart  = post('contract_start_date') ?: null;
$contractEnd    = post('contract_end_date') ?: null;
$basicSalary    = parse_money(post('basic_salary', '0'));
$bankName       = trim(post('bank_name', ''));
$bankAcctName   = trim(post('bank_account_name', ''));
$bankAcctNo     = trim(post('bank_account_number', ''));
$bankBranch     = trim(post('bank_branch', ''));
$notes          = trim(post('notes', ''));

// Uniqueness checks (excluding self)
if ($nationalId !== '') {
    $dup = db_fetch_one("SELECT id FROM employees WHERE national_id = ? AND id != ?", [$nationalId, $id]);
    if ($dup) redirect_with_error("/employees/edit.php?id=$id", "National ID '$nationalId' is already in use.");
}
if ($email !== '' && !is_valid_email($email)) {
    redirect_with_error("/employees/edit.php?id=$id", 'Email format is invalid.');
}
if ($phone !== '') {
    $dup = db_fetch_one(
        "SELECT id FROM employees WHERE NULLIF(REGEXP_REPLACE(COALESCE(phone, ''), '[^0-9]', ''), '') = ? AND id != ?",
        [normalize_phone($phone), $id]
    );
    if ($dup) redirect_with_error("/employees/edit.php?id=$id", 'This phone number is already registered to another employee.');
}
if ($email !== '') {
    $dup = db_fetch_one(
        "SELECT id FROM employees WHERE NULLIF(LOWER(TRIM(COALESCE(email, ''))), '') = ? AND id != ?",
        [normalize_email($email), $id]
    );
    if ($dup) redirect_with_error("/employees/edit.php?id=$id", 'This email address is already registered to another employee.');
}
if ($phone !== '' && !is_valid_phone($phone)) {
    redirect_with_error("/employees/edit.php?id=$id", 'Phone format is invalid.');
}
if ($emergencyPhone !== '' && !is_valid_phone($emergencyPhone)) {
    redirect_with_error("/employees/edit.php?id=$id", 'Emergency contact phone format is invalid.');
}
$position = null;
if ($gradeIdInput !== '' && (!ctype_digit($gradeIdInput) || $gradeId <= 0)) {
    redirect_with_error("/employees/edit.php?id=$id", 'Selected job grade is invalid.');
}
if ($positionId !== null) {
    $position = db_fetch_one('SELECT department_id, job_grade_id FROM positions WHERE id = ?', [$positionId]);
    if (!$position || $departmentId === null || (int) $position['department_id'] !== $departmentId) {
        redirect_with_error("/employees/edit.php?id=$id", 'Selected position must belong to the selected department.');
    }
}

$bandGrade = $gradeId > 0
    ? db_fetch_one("SELECT id, name, min_salary, max_salary FROM job_grades WHERE id = ?", [$gradeId])
    : null;
if ($gradeId > 0 && !$bandGrade) {
    redirect_with_error("/employees/edit.php?id=$id", 'Selected job grade does not exist.');
}
if ($gradeId <= 0 && !empty($position['job_grade_id'])) {
    $bandGrade = db_fetch_one(
        "SELECT id, name, min_salary, max_salary FROM job_grades WHERE id = ?",
        [(int) $position['job_grade_id']]
    );
    if ($bandGrade) $gradeId = (int) $bandGrade['id'];
}
$currentGrade = employee_grade($emp);
$salaryWillChange = abs((float) $emp['basic_salary'] - $basicSalary) > 0.005;
$gradeWillChange = (int) ($currentGrade['id'] ?? 0) !== (int) $gradeId;
if ($salaryWillChange || $gradeWillChange) {
    $salaryBandError = basic_salary_band_error($basicSalary, $bandGrade);
    if ($salaryBandError !== null) {
        redirect_with_error("/employees/edit.php?id=$id", $salaryBandError);
    }
}

// Photo upload
$photoPath = $emp['photograph'];
if (isset($_FILES['photograph']) && $_FILES['photograph']['error'] === UPLOAD_ERR_OK) {
    $newPhoto = save_employee_photo($_FILES['photograph'], $emp['employee_number']);
    if ($newPhoto) $photoPath = $newPhoto;
}

// Detect salary change
$salaryChanged = false;
$prevSalary = (float) $emp['basic_salary'];
if (abs($prevSalary - $basicSalary) > 0.005) {
    $salaryChanged = true;
}

try {
    db_transaction(function () use (
        $firstName, $lastName, $otherNames, $gender, $dob, $nationality, $nationalId, $phone, $email,
        $address, $photoPath, $emergencyName, $emergencyPhone, $emergencyRel, $departmentId, $positionId,
        $gradeId, $employmentDate, $contractType, $contractStart, $contractEnd, $bankName,
        $bankAcctName, $bankAcctNo, $bankBranch, $basicSalary, $notes, $id, $salaryChanged, $prevSalary, $emp
    ): void {
        db_execute(
            "UPDATE employees SET
             first_name = ?, last_name = ?, other_names = ?, gender = ?, date_of_birth = ?, nationality = ?, national_id = ?,
             phone = ?, email = ?, residential_address = ?, photograph = ?,
             emergency_contact_name = ?, emergency_contact_phone = ?, emergency_contact_relationship = ?,
             department_id = ?, position_id = ?, job_grade_id = ?, employment_date = ?, contract_type = ?,
             contract_start_date = ?, contract_end_date = ?,
             bank_name = ?, bank_account_name = ?, bank_account_number = ?, bank_branch = ?,
             basic_salary = ?, notes = ?, updated_at = NOW()
             WHERE id = ?",
            [
                $firstName, $lastName, $otherNames, $gender, $dob, $nationality, ($nationalId ?: null),
                $phone, $email, $address, $photoPath,
                $emergencyName, $emergencyPhone, $emergencyRel,
                $departmentId, $positionId, $gradeId, $employmentDate, $contractType,
                $contractStart, $contractEnd,
                $bankName, $bankAcctName, $bankAcctNo, $bankBranch,
                $basicSalary, $notes,
                $id
            ]
        );

        if ($salaryChanged) {
            db_insert(
                "INSERT INTO salary_history (employee_id, previous_salary, new_salary, effective_date, reason, changed_by_user_id)
                 VALUES (?, ?, ?, ?, 'Manual salary adjustment via edit', ?)",
                [$id, $prevSalary, $basicSalary, today_date(), current_user_id()]
            );
        }

        log_audit('UPDATE', 'employee', (string) $id, "Updated employee {$emp['employee_number']}", [
            'employee_number' => $emp['employee_number'],
            'salary_changed' => $salaryChanged,
            'previous_salary' => $prevSalary,
            'new_salary' => $basicSalary,
        ]);
    });
} catch (Throwable $ex) {
    error_log('Employee update failed: ' . $ex->getMessage());
    redirect_with_error("/employees/edit.php?id=$id", 'Employee could not be updated. Please try again.');
}

redirect_with_success("/employees/profile.php?id=$id", 'Employee profile updated.');
