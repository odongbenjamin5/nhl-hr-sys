<?php
/**
 * Create employee action - validates and inserts.
 */
require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../../../includes/auth.php';
require_once __DIR__ . '/../../../includes/audit.php';
require_once __DIR__ . '/../../../includes/functions.php';

start_session();
require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('/employees/create.php');
}
if (!verify_csrf()) {
    redirect_with_error('/employees/create.php', 'Invalid session token. Please try again.');
}

// Collect inputs
$employeeNumber = trim(post('employee_number'));
$firstName      = trim(post('first_name'));
$lastName       = trim(post('last_name'));
$otherNames     = trim(post('other_names', ''));
$gender         = post('gender');
$dob            = post('date_of_birth');
$nationality    = trim(post('nationality', 'Ugandan'));
$nationalId     = trim(post('national_id', ''));
$phone          = trim(post('phone', ''));
$email          = trim(post('email', ''));
$address        = trim(post('residential_address', ''));
$emergencyName  = trim(post('emergency_contact_name', ''));
$emergencyPhone = trim(post('emergency_contact_phone', ''));
$emergencyRel   = trim(post('emergency_contact_relationship', ''));
$departmentId   = (int) post('department_id');
$positionId     = (int) post('position_id');
$gradeIdInput   = trim((string) post('job_grade_id', ''));
$gradeId        = (int) $gradeIdInput;
$employmentDate = post('employment_date');
$contractType   = post('contract_type', 'PERMANENT');
$contractStart  = post('contract_start_date');
$contractEnd    = post('contract_end_date');
$status         = post('employment_status', 'ACTIVE');
$basicSalary    = parse_money(post('basic_salary', '0'));
$bankName       = trim(post('bank_name', ''));
$bankAcctName   = trim(post('bank_account_name', ''));
$bankAcctNo     = trim(post('bank_account_number', ''));
$bankBranch     = trim(post('bank_branch', ''));
$notes          = trim(post('notes', ''));

// Validation
$errors = [];
if ($firstName === '') $errors[] = 'First name is required.';
if ($lastName === '')  $errors[] = 'Last name is required.';
if (!in_array($gender, ['MALE','FEMALE','OTHER'])) $errors[] = 'Valid gender is required.';
if ($employmentDate === '' || !is_valid_date($employmentDate)) $errors[] = 'Valid employment date is required.';
if ($basicSalary < 0) $errors[] = 'Basic salary cannot be negative.';
if ($gradeIdInput !== '' && (!ctype_digit($gradeIdInput) || $gradeId <= 0)) $errors[] = 'Selected job grade is invalid.';
if ($departmentId <= 0) $errors[] = 'Department is required.';
if ($positionId <= 0) $errors[] = 'Position is required.';
if ($email !== '' && !is_valid_email($email)) $errors[] = 'Email format is invalid.';
if ($phone !== '' && !is_valid_phone($phone)) $errors[] = 'Phone format is invalid.';
if ($emergencyPhone !== '' && !is_valid_phone($emergencyPhone)) $errors[] = 'Emergency contact phone format is invalid.';
$position = null;
if ($positionId > 0) {
    $position = db_fetch_one('SELECT department_id, job_grade_id FROM positions WHERE id = ?', [$positionId]);
    if (!$position) {
        $errors[] = 'Selected position does not exist.';
    } elseif ((int) $position['department_id'] !== $departmentId) {
        $errors[] = 'Selected position does not belong to the selected department.';
    }
}

// An explicitly selected grade is authoritative; otherwise use the position's configured grade.
$bandGrade = $gradeId > 0
    ? db_fetch_one("SELECT id, name, min_salary, max_salary FROM job_grades WHERE id = ?", [$gradeId])
    : null;
if ($gradeId > 0 && !$bandGrade) {
    $errors[] = 'Selected job grade does not exist.';
} elseif ($gradeIdInput === '' && !empty($position['job_grade_id'])) {
    $bandGrade = db_fetch_one(
        "SELECT id, name, min_salary, max_salary FROM job_grades WHERE id = ?",
        [(int) $position['job_grade_id']]
    );
    if ($bandGrade) $gradeId = (int) $bandGrade['id'];
}
$salaryBandError = basic_salary_band_error($basicSalary, $bandGrade);
if ($salaryBandError !== null) {
    $errors[] = $salaryBandError;
}

// Uniqueness checks
if ($employeeNumber !== '') {
    $dup = db_fetch_one("SELECT id FROM employees WHERE employee_number = ?", [$employeeNumber]);
    if ($dup) $errors[] = "Employee number '$employeeNumber' is already in use.";
}
if ($nationalId !== '') {
    $dup = db_fetch_one("SELECT id FROM employees WHERE national_id = ?", [$nationalId]);
    if ($dup) $errors[] = "National ID '$nationalId' is already registered.";
}
if ($phone !== '') {
    $dup = db_fetch_one(
        "SELECT id FROM employees WHERE NULLIF(REGEXP_REPLACE(COALESCE(phone, ''), '[^0-9]', ''), '') = ?",
        [normalize_phone($phone)]
    );
    if ($dup) $errors[] = 'This phone number is already registered to another employee.';
}
if ($email !== '') {
    $dup = db_fetch_one(
        "SELECT id FROM employees WHERE NULLIF(LOWER(TRIM(COALESCE(email, ''))), '') = ?",
        [normalize_email($email)]
    );
    if ($dup) $errors[] = 'This email address is already registered to another employee.';
}

if ($errors) {
    redirect_with_error('/employees/create.php', implode(' ', $errors));
}

// Insert
$statusDate = $employmentDate;
try {
    $employeeId = db_transaction(function () use (
        $employeeNumber, $firstName, $lastName, $otherNames, $gender, $dob, $nationality, $nationalId,
        $phone, $email, $address, $photoPath, $emergencyName, $emergencyPhone, $emergencyRel,
        $departmentId, $positionId, $gradeId, $employmentDate, $contractType, $contractStart, $contractEnd,
        $status, $statusDate, $bankName, $bankAcctName, $bankAcctNo, $bankBranch, $basicSalary, $notes
    ): int {
        $employeeNumber = allocate_next_employee_number();
        $photoPath = null;
        if (isset($_FILES['photograph']) && $_FILES['photograph']['error'] === UPLOAD_ERR_OK) {
            $photoPath = save_employee_photo($_FILES['photograph'], $employeeNumber);
        }
        $employeeId = db_insert(
            "INSERT INTO employees
             (employee_number, first_name, last_name, other_names, gender, date_of_birth, nationality, national_id,
              phone, email, residential_address, photograph,
              emergency_contact_name, emergency_contact_phone, emergency_contact_relationship,
              department_id, position_id, job_grade_id, employment_date, contract_type, contract_start_date, contract_end_date,
              employment_status, status_effective_date, bank_name, bank_account_name, bank_account_number, bank_branch,
              basic_salary, notes)
             VALUES
             (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [
                $employeeNumber, $firstName, $lastName, $otherNames, $gender,
                ($dob ?: null), $nationality, ($nationalId ?: null),
                $phone, $email, $address, $photoPath,
                $emergencyName, $emergencyPhone, $emergencyRel,
                $departmentId, $positionId, ($gradeId ?: null),
                $employmentDate, $contractType, ($contractStart ?: null), ($contractEnd ?: null),
                $status, $statusDate,
                $bankName, $bankAcctName, $bankAcctNo, $bankBranch,
                $basicSalary, $notes,
            ]
        );

        db_insert(
            "INSERT INTO salary_history (employee_id, previous_salary, new_salary, effective_date, reason, changed_by_user_id)
             VALUES (?, 0, ?, ?, 'Initial salary on registration', ?)",
            [$employeeId, $basicSalary, $employmentDate, current_user_id()]
        );
        db_insert(
            "INSERT INTO employee_status_history (employee_id, previous_status, new_status, effective_date, changed_by_user_id)
             VALUES (?, NULL, ?, ?, ?)",
            [$employeeId, $status, $statusDate, current_user_id()]
        );

        log_audit('CREATE', 'employee', (string) $employeeId, "Registered employee $employeeNumber ($firstName $lastName)", [
            'employee_number' => $employeeNumber,
            'name' => "$firstName $lastName",
            'department_id' => $departmentId,
            'position_id' => $positionId,
            'basic_salary' => $basicSalary,
        ]);

        return $employeeId;
    });
} catch (Throwable $ex) {
    error_log('Employee creation failed: ' . $ex->getMessage());
    redirect_with_error('/employees/create.php', 'Employee could not be saved. Please review the details and try again.');
}

redirect_with_success("/employees/profile.php?id=$employeeId", "Employee $employeeNumber ($firstName $lastName) registered successfully.");
