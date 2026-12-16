<?php
/**
 * NHL HR System - Seed Script
 *
 * Run once after schema.sql to populate:
 *   - Default HR admin user
 *   - Company record
 *   - Departments, positions, job grades
 *   - Allowance types, deduction types
 *   - Demo employees
 *   - Sample salary advances
 *   - One prepared+approved payroll period for the previous month
 *
 * Usage:
 *   php database/seed.php
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/audit.php';

// Bootstrap the session so audit logging doesn't complain
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

echo "Seeding NHL HR database...\n";

// ---------------------------------------------------------------------
// 1. HR admin user
// ---------------------------------------------------------------------
$existing = db_fetch_one("SELECT id FROM users WHERE email = ?", [DEFAULT_HR_EMAIL]);
if ($existing) {
    echo "  - HR admin user already exists (id={$existing['id']})\n";
    $adminId = (int) $existing['id'];
} else {
    $initialAdminPassword = getenv('NHL_INITIAL_ADMIN_PASSWORD');
    if (!is_string($initialAdminPassword) || strlen($initialAdminPassword) < 16) {
        throw new RuntimeException(
            'Set NHL_INITIAL_ADMIN_PASSWORD to a unique password of at least 16 characters before creating the initial HR administrator.'
        );
    }
    $hash = password_hash($initialAdminPassword, PASSWORD_BCRYPT);
    $adminId = db_insert(
        "INSERT INTO users (name, email, password_hash, role, is_active) VALUES (?, ?, ?, 'HR_ADMIN', 1)",
        [DEFAULT_HR_NAME, DEFAULT_HR_EMAIL, $hash]
    );
    echo "  - Created HR admin user: " . DEFAULT_HR_EMAIL . "\n";
}
$_SESSION['user_id'] = $adminId;
$_SESSION['user_name'] = DEFAULT_HR_NAME;
$_SESSION['user_email'] = DEFAULT_HR_EMAIL;
$_SESSION['user_role'] = 'HR_ADMIN';

// ---------------------------------------------------------------------
// 2. Company
// ---------------------------------------------------------------------
$company = db_fetch_one("SELECT id FROM company LIMIT 1");
if (!$company) {
    db_insert(
        "INSERT INTO company (name, legal_name, address, phone, email, website, tin_number, nssf_registration_number)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
        [
            'NHL',
            'NHL Limited',
            'Plot 12, Industrial Area, Kampala, Uganda',
            '+256 414 555 100',
            'info@nhl.co.ug',
            'https://www.nhl.co.ug',
            'TIN-1004555000',
            'NSSF-EMP-555100',
        ]
    );
    echo "  - Created company record\n";
} else {
    echo "  - Company record already exists\n";
}

// ---------------------------------------------------------------------
// 3. Job grades
// ---------------------------------------------------------------------
$grades = [
    ['Entry Level', 1, 500000, 1000000, 'Entry-level staff'],
    ['Junior', 2, 1000000, 2000000, 'Junior professional'],
    ['Mid Level', 3, 2000000, 4000000, 'Mid-career professional'],
    ['Senior', 4, 4000000, 7000000, 'Senior professional'],
    ['Management', 5, 7000000, 12000000, 'Department management'],
    ['Executive', 6, 12000000, 25000000, 'Executive leadership'],
];
foreach ($grades as $g) {
    if (!db_fetch_one("SELECT id FROM job_grades WHERE name = ?", [$g[0]])) {
        db_insert(
            "INSERT INTO job_grades (name, level, min_salary, max_salary, description) VALUES (?, ?, ?, ?, ?)",
            $g
        );
    }
}
echo "  - Job grades seeded\n";

// ---------------------------------------------------------------------
// 4. Departments
// ---------------------------------------------------------------------
$departments = [
    ['Operations', 'OPS', 'Day-to-day field operations'],
    ['Finance', 'FIN', 'Finance, accounting and payroll'],
    ['Human Resources', 'HR', 'People management'],
    ['Sales & Marketing', 'SAL', 'Revenue generation'],
    ['Information Technology', 'IT', 'Technology and systems'],
    ['Administration', 'ADM', 'General administration'],
];
foreach ($departments as $d) {
    if (!db_fetch_one("SELECT id FROM departments WHERE code = ?", [$d[1]])) {
        db_insert(
            "INSERT INTO departments (name, code, description) VALUES (?, ?, ?)",
            $d
        );
    }
}
echo "  - Departments seeded\n";

// Helper: get IDs by code/name
function grade_id(string $name): int {
    return (int) db_fetch_scalar("SELECT id FROM job_grades WHERE name = ?", [$name]);
}
function dept_id(string $code): int {
    return (int) db_fetch_scalar("SELECT id FROM departments WHERE code = ?", [$code]);
}

// ---------------------------------------------------------------------
// 5. Positions
// ---------------------------------------------------------------------
$positions = [
    ['Operations Officer', 'OPS-001', 'OPS', 'Entry Level'],
    ['Senior Operations Officer', 'OPS-002', 'OPS', 'Junior'],
    ['Operations Manager', 'OPS-003', 'OPS', 'Management'],
    ['Finance Officer', 'FIN-001', 'FIN', 'Junior'],
    ['Senior Accountant', 'FIN-002', 'FIN', 'Mid Level'],
    ['Finance Manager', 'FIN-003', 'FIN', 'Management'],
    ['HR Officer', 'HR-001', 'HR', 'Junior'],
    ['HR Manager', 'HR-002', 'HR', 'Management'],
    ['Sales Representative', 'SAL-001', 'SAL', 'Entry Level'],
    ['Sales Manager', 'SAL-002', 'SAL', 'Management'],
    ['IT Support Officer', 'IT-001', 'IT', 'Entry Level'],
    ['IT Manager', 'IT-002', 'IT', 'Management'],
    ['Admin Assistant', 'ADM-001', 'ADM', 'Entry Level'],
    ['Admin Manager', 'ADM-002', 'ADM', 'Management'],
    ['Chief Executive Officer', 'EXEC-001', 'ADM', 'Executive'],
];
foreach ($positions as $p) {
    [$title, $code, $deptCode, $gradeName] = $p;
    if (!db_fetch_one("SELECT id FROM positions WHERE code = ?", [$code])) {
        db_insert(
            "INSERT INTO positions (title, code, department_id, job_grade_id, description) VALUES (?, ?, ?, ?, ?)",
            [$title, $code, dept_id($deptCode), grade_id($gradeName), $title . ' position']
        );
    }
}
echo "  - Positions seeded\n";

// ---------------------------------------------------------------------
// 6. Allowance types
// ---------------------------------------------------------------------
$allowanceTypes = [
    ['Transport', 'TRP', 'Monthly transport allowance', 0, 150000],
    ['Housing', 'HSE', 'Monthly housing allowance', 0, 300000],
    ['Medical', 'MED', 'Medical allowance', 0, 100000],
    ['Lunch', 'LUN', 'Lunch allowance', 0, 80000],
    ['Airtime', 'AIR', 'Communication airtime', 0, 50000],
    ['Responsibility', 'RSP', 'Responsibility allowance for managers', 0, 500000],
];
foreach ($allowanceTypes as $a) {
    if (!db_fetch_one("SELECT id FROM allowance_types WHERE code = ?", [$a[1]])) {
        db_insert(
            "INSERT INTO allowance_types (name, code, description, is_taxable, default_amount) VALUES (?, ?, ?, ?, ?)",
            $a
        );
    }
}
echo "  - Allowance types seeded\n";

// ---------------------------------------------------------------------
// 7. Deduction types
// ---------------------------------------------------------------------
$deductionTypes = [
    ['PAYE', 'PAYE', 'Pay As You Earn tax (statutory)', 1, 'PERCENTAGE', 0, 10.00],
    ['NSSF Employee', 'NSSF-EMP', 'NSSF 5% employee contribution (statutory)', 1, 'PERCENTAGE', 0, 5.00],
    ['Loan Repayment', 'LOAN', 'Loan recovery', 0, 'FIXED', 100000, 0],
    ['Salary Advance Recovery', 'ADV-REC', 'Recovery of salary advance', 0, 'FIXED', 0, 0],
    ['Absence Deduction', 'ABS', 'Deduction for unauthorised absence', 0, 'FIXED', 0, 0],
    ['Welfare Contribution', 'WEL', 'Staff welfare fund contribution', 0, 'FIXED', 20000, 0],
];
foreach ($deductionTypes as $d) {
    if (!db_fetch_one("SELECT id FROM deduction_types WHERE code = ?", [$d[1]])) {
        db_insert(
            "INSERT INTO deduction_types (name, code, description, is_statutory, calculation_method, default_amount, default_percentage) VALUES (?, ?, ?, ?, ?, ?, ?)",
            $d
        );
    }
}
echo "  - Deduction types seeded\n";

// Seed the central tax-rule configuration used by payroll calculations.
$taxRuleDefaults = [
    ['PAYE', 'PAYE', 10.00, 'GROSS_TAXABLE_EARNINGS'],
    ['NSSF-EMP', 'NSSF_EMPLOYEE', 5.00, 'GROSS_EARNINGS'],
];
foreach ($taxRuleDefaults as [$code, $taxType, $rate, $calculationBase]) {
    if (db_fetch_scalar("SELECT COUNT(*) FROM salary_tax_rules WHERE tax_type = ?", [$taxType]) > 0) continue;
    $deduction = db_fetch_one("SELECT name FROM deduction_types WHERE code = ?", [$code]);
    if (!$deduction) continue;
    db_insert(
        "INSERT INTO salary_tax_rules
         (name, tax_type, tax_level, minimum_taxable_amount, tax_rate,
          calculation_base, effective_date, is_active)
         VALUES (?, ?, 1, 0, ?, ?, '2020-01-01', 1)",
        [$deduction['name'], $taxType, $rate, $calculationBase]
    );
}
if (db_fetch_scalar("SELECT COUNT(*) FROM salary_tax_rules WHERE tax_type = 'NSSF_EMPLOYER'") == 0) {
    db_insert(
        "INSERT INTO salary_tax_rules
         (name, tax_type, tax_level, minimum_taxable_amount, tax_rate,
          calculation_base, effective_date, is_active)
         VALUES ('Employer NSSF', 'NSSF_EMPLOYER', 1, 0, 10.00,
                 'GROSS_EARNINGS', '2020-01-01', 1)",
        []
    );
}
echo "  - Central tax rules seeded\n";

// ---------------------------------------------------------------------
// 8. Demo employees (varied)
// ---------------------------------------------------------------------
function position_id(string $code): int {
    return (int) db_fetch_scalar("SELECT id FROM positions WHERE code = ?", [$code]);
}
function allowance_type_id(string $code): int {
    return (int) db_fetch_scalar("SELECT id FROM allowance_types WHERE code = ?", [$code]);
}
function deduction_type_id(string $code): int {
    return (int) db_fetch_scalar("SELECT id FROM deduction_types WHERE code = ?", [$code]);
}

$employees = [
    // [firstName, lastName, otherNames, gender, dob, nationalId, phone, email, deptCode, posCode, contractType, employmentDate, contractStart, contractEnd, status, statusDate, basicSalary, bankName, bankAcct]
    ['James', 'Okello', 'Peter', 'MALE', '1988-04-12', 'CM9087654321', '+256772100001', 'james.okello@nhl.co.ug', 'OPS', 'OPS-003', 'PERMANENT', '2018-03-01', '2018-03-01', null, 'ACTIVE', '2018-03-01', 4500000, 'Stanbic Bank Uganda', '5012 4578 9012'],
    ['Sarah', 'Nakato', 'Mary', 'FEMALE', '1990-07-22', 'CF7123456789', '+256772100002', 'sarah.nakato@nhl.co.ug', 'FIN', 'FIN-003', 'PERMANENT', '2017-09-15', '2017-09-15', null, 'ACTIVE', '2017-09-15', 5200000, 'Centenary Bank', '2025 1144 7788'],
    ['David', 'Mukasa', 'John', 'MALE', '1985-12-03', 'CM5512876900', '+256772100003', 'david.mukasa@nhl.co.ug', 'HR', 'HR-002', 'PERMANENT', '2019-01-10', '2019-01-10', null, 'ACTIVE', '2019-01-10', 4800000, 'Stanbic Bank Uganda', '5012 0099 4455'],
    ['Grace', 'Auma', 'Patricia', 'FEMALE', '1992-02-18', 'CF9087123456', '+256772100004', 'grace.auma@nhl.co.ug', 'SAL', 'SAL-002', 'PERMANENT', '2020-06-01', '2020-06-01', null, 'ACTIVE', '2020-06-01', 4200000, 'Equity Bank Uganda', '9911 2200 5566'],
    ['Emmanuel', 'Tumusiime', 'Robert', 'MALE', '1991-11-30', 'CM4477889900', '+256772100005', 'emmanuel.tumusiime@nhl.co.ug', 'IT', 'IT-002', 'PERMANENT', '2021-02-15', '2021-02-15', null, 'ACTIVE', '2021-02-15', 5000000, 'Stanbic Bank Uganda', '5012 6655 8899'],
    ['Ruth', 'Nakimuli', 'Esther', 'FEMALE', '1995-05-08', 'CF2200998877', '+256772100006', 'ruth.nakimuli@nhl.co.ug', 'ADM', 'ADM-002', 'PERMANENT', '2019-08-20', '2019-08-20', null, 'ACTIVE', '2019-08-20', 3800000, 'Centenary Bank', '2025 7766 1122'],
    ['Patrick', 'Otieno', 'Steve', 'MALE', '1993-09-25', 'CM8811223344', '+256772100007', 'patrick.otieno@nhl.co.ug', 'OPS', 'OPS-002', 'PERMANENT', '2020-11-01', '2020-11-01', null, 'ACTIVE', '2020-11-01', 1800000, 'Equity Bank Uganda', '9911 9988 3344'],
    ['Janet', 'Akello', 'Beatrice', 'FEMALE', '1996-03-14', 'CF5566778899', '+256772100008', 'janet.akello@nhl.co.ug', 'FIN', 'FIN-001', 'PERMANENT', '2022-04-01', '2022-04-01', null, 'ACTIVE', '2022-04-01', 1500000, 'Centenary Bank', '2025 0099 4411'],
    ['Michael', 'Byaruhanga', 'Alex', 'MALE', '1989-08-19', 'CM1100223344', '+256772100009', 'michael.byaruhanga@nhl.co.ug', 'HR', 'HR-001', 'PROBATION', '2024-09-01', '2024-09-01', '2025-03-01', 'PROBATION', '2024-09-01', 1300000, 'Stanbic Bank Uganda', '5012 7788 5599'],
    ['Catherine', 'Nabirye', 'Joan', 'FEMALE', '1994-01-27', 'CF3344556677', '+256772100010', 'catherine.nabirye@nhl.co.ug', 'SAL', 'SAL-001', 'CONTRACT', '2023-05-15', '2023-05-15', '2025-05-14', 'ACTIVE', '2023-05-15', 1200000, 'Equity Bank Uganda', '9911 1100 7755'],
    ['Brian', 'Ssemujju', 'Henry', 'MALE', '1997-06-11', 'CM9900112233', '+256772100011', 'brian.semujju@nhl.co.ug', 'IT', 'IT-001', 'PERMANENT', '2022-07-01', '2022-07-01', null, 'ACTIVE', '2022-07-01', 1400000, 'Stanbic Bank Uganda', '5012 4400 9988'],
    ['Lois', 'Namusoke', 'Doreen', 'FEMALE', '1998-10-02', 'CF6677889900', '+256772100012', 'lois.namusoke@nhl.co.ug', 'ADM', 'ADM-001', 'PERMANENT', '2023-02-01', '2023-02-01', null, 'ACTIVE', '2023-02-01', 900000, 'Centenary Bank', '2025 2200 9933'],
    ['Samuel', 'Kato', 'Paul', 'MALE', '1987-12-08', 'CM7788990011', '+256772100013', 'samuel.kato@nhl.co.ug', 'OPS', 'OPS-001', 'PERMANENT', '2021-08-10', '2021-08-10', null, 'ON_LEAVE', '2025-11-01', 1100000, 'Equity Bank Uganda', '9911 5566 7799'],
    ['Agnes', 'Akankunda', 'Lillian', 'FEMALE', '1992-04-19', 'CF2200114455', '+256772100014', 'agnes.akankunda@nhl.co.ug', 'FIN', 'FIN-002', 'PERMANENT', '2018-11-12', '2018-11-12', null, 'ACTIVE', '2018-11-12', 2800000, 'Stanbic Bank Uganda', '5012 1199 5577'],
    ['Joseph', 'Opio', 'Mark', 'MALE', '1983-07-30', 'CM6655443322', '+256772100015', 'joseph.opio@nhl.co.ug', 'OPS', 'OPS-001', 'CONTRACT', '2022-01-15', '2022-01-15', '2024-12-31', 'SUSPENDED', '2025-10-01', 1200000, 'Centenary Bank', '2025 8800 4400'],
    ['Esther', 'Nabaggala', 'Grace', 'FEMALE', '1980-09-05', 'CF9988776655', '+256772100016', 'esther.nabaggala@nhl.co.ug', 'HR', 'HR-001', 'PERMANENT', '2015-04-01', '2015-04-01', null, 'RETIRED', '2025-09-30', 1300000, 'Stanbic Bank Uganda', '5012 0022 5588'],
    ['Paul', 'Ssekandi', 'Timothy', 'MALE', '1986-02-22', 'CM4455667788', '+256772100017', 'paul.sekandi@nhl.co.ug', 'SAL', 'SAL-001', 'PERMANENT', '2020-10-01', '2020-10-01', null, 'ACTIVE', '2020-10-01', 1300000, 'Equity Bank Uganda', '9911 6600 9922'],
    ['Diana', 'Atuhaire', 'Bernadette', 'FEMALE', '1993-12-14', 'CF1100993344', '+256772100018', 'diana.atuhaire@nhl.co.ug', 'IT', 'IT-001', 'PERMANENT', '2021-06-01', '2021-06-01', null, 'ACTIVE', '2021-06-01', 1500000, 'Stanbic Bank Uganda', '5012 9900 4477'],
    ['Robert', 'Mwesigwa', 'Daniel', 'MALE', '1982-05-19', 'CM5566001122', '+256772100019', 'robert.mwesigwa@nhl.co.ug', 'ADM', 'EXEC-001', 'PERMANENT', '2014-01-01', '2014-01-01', null, 'ACTIVE', '2014-01-01', 15000000, 'Stanbic Bank Uganda', '5012 7777 9999'],
    ['Faith', 'Kemigisha', 'Joan', 'FEMALE', '1999-08-08', 'CF7788223344', '+256772100020', 'faith.kemigisha@nhl.co.ug', 'OPS', 'OPS-001', 'INTERN', '2024-09-01', '2024-09-01', '2025-02-28', 'RESIGNED', '2025-08-15', 500000, 'Centenary Bank', '2025 5500 8811'],
];

$insertedEmployees = [];
$counter = 1;
foreach ($employees as $emp) {
    [$firstName, $lastName, $otherNames, $gender, $dob, $nationalId, $phone, $email,
     $deptCode, $posCode, $contractType, $empDate, $cStart, $cEnd, $status, $statusDate, $salary, $bank, $acct] = $emp;
    $empNo = 'NHL-' . str_pad((string) $counter, 3, '0', STR_PAD_LEFT);
    // Skip if already exists by employee number
    if (db_fetch_one("SELECT id FROM employees WHERE employee_number = ?", [$empNo])) {
        $insertedEmployees[] = (int) db_fetch_scalar("SELECT id FROM employees WHERE employee_number = ?", [$empNo]);
        $counter++;
        continue;
    }
    $deptId = dept_id($deptCode);
    $posId = position_id($posCode);
    // Determine grade from position
    $gradeId = (int) db_fetch_scalar("SELECT job_grade_id FROM positions WHERE code = ?", [$posCode]);
    $employeeId = db_insert(
        "INSERT INTO employees
         (employee_number, first_name, last_name, other_names, gender, date_of_birth, nationality, national_id,
          phone, email, residential_address, photograph,
          emergency_contact_name, emergency_contact_phone, emergency_contact_relationship,
          department_id, position_id, job_grade_id, employment_date, contract_type, contract_start_date, contract_end_date,
          employment_status, status_effective_date, bank_name, bank_account_name, bank_account_number, basic_salary)
         VALUES
         (?, ?, ?, ?, ?, ?, 'Ugandan', ?, ?, ?, ?, NULL, ?, ?, ?,
          ?, ?, ?, ?, ?, ?, ?,
          ?, ?, ?, ?, ?, ?)",
        [
            $empNo, $firstName, $lastName, $otherNames, $gender, $dob, $nationalId,
            $phone, $email, 'Kampala, Uganda',
            $firstName . ' ' . $lastName, $phone, 'Next of Kin',
            $deptId, $posId, $gradeId ?: null, $empDate, $contractType, $cStart, $cEnd,
            $status, $statusDate, $bank, $firstName . ' ' . $lastName, $acct, $salary
        ]
    );
    db_insert(
        "INSERT INTO salary_history (employee_id, previous_salary, new_salary, effective_date, reason, changed_by_user_id)
         VALUES (?, 0, ?, ?, 'Initial salary in seed data', ?)",
        [$employeeId, $salary, $empDate, $adminId]
    );
    db_insert(
        "INSERT INTO employee_status_history (employee_id, previous_status, new_status, effective_date, changed_by_user_id)
         VALUES (?, NULL, ?, ?, ?)",
        [$employeeId, $status, $statusDate, $adminId]
    );
    $insertedEmployees[] = $employeeId;
    $counter++;
}
echo "  - " . count($insertedEmployees) . " employees seeded\n";

// ---------------------------------------------------------------------
// 9. Assign common allowances + deductions to all ACTIVE/PROBATION/ON_LEAVE
// ---------------------------------------------------------------------
$activeEmployees = db_fetch_all(
    "SELECT id, basic_salary FROM employees WHERE employment_status IN ('ACTIVE','PROBATION','ON_LEAVE')"
);

$transport = allowance_type_id('TRP');
$housing = allowance_type_id('HSE');
$lunch = allowance_type_id('LUN');
$medical = allowance_type_id('MED');
$welfare = deduction_type_id('WEL');
$paye = deduction_type_id('PAYE');
$nssf = deduction_type_id('NSSF-EMP');

foreach ($activeEmployees as $e) {
    // Skip if already assigned
    if (db_fetch_scalar("SELECT COUNT(*) FROM employee_allowances WHERE employee_id = ?", [$e['id']]) > 0) continue;

    db_insert(
        "INSERT INTO employee_allowances (employee_id, allowance_type_id, amount, effective_date, is_active, created_by_user_id)
         VALUES (?, ?, ?, ?, 1, ?)",
        [$e['id'], $transport, 150000, today_date(), $adminId]
    );
    db_insert(
        "INSERT INTO employee_allowances (employee_id, allowance_type_id, amount, effective_date, is_active, created_by_user_id)
         VALUES (?, ?, ?, ?, 1, ?)",
        [$e['id'], $housing, 300000, today_date(), $adminId]
    );
    db_insert(
        "INSERT INTO employee_allowances (employee_id, allowance_type_id, amount, effective_date, is_active, created_by_user_id)
         VALUES (?, ?, ?, ?, 1, ?)",
        [$e['id'], $lunch, 80000, today_date(), $adminId]
    );
    db_insert(
        "INSERT INTO employee_allowances (employee_id, allowance_type_id, amount, effective_date, is_active, created_by_user_id)
         VALUES (?, ?, ?, ?, 1, ?)",
        [$e['id'], $medical, 100000, today_date(), $adminId]
    );

    // PAYE and NSSF as percentage deductions
    if (db_fetch_scalar("SELECT COUNT(*) FROM employee_deductions WHERE employee_id = ?", [$e['id']]) == 0) {
        db_insert(
            "INSERT INTO employee_deductions (employee_id, deduction_type_id, amount, percentage, effective_date, is_active, created_by_user_id)
             VALUES (?, ?, 0, 10.00, ?, 1, ?)",
            [$e['id'], $paye, today_date(), $adminId]
        );
        db_insert(
            "INSERT INTO employee_deductions (employee_id, deduction_type_id, amount, percentage, effective_date, is_active, created_by_user_id)
             VALUES (?, ?, 0, 5.00, ?, 1, ?)",
            [$e['id'], $nssf, today_date(), $adminId]
        );
        db_insert(
            "INSERT INTO employee_deductions (employee_id, deduction_type_id, amount, percentage, effective_date, is_active, created_by_user_id)
             VALUES (?, ?, 20000, 0, ?, 1, ?)",
            [$e['id'], $welfare, today_date(), $adminId]
        );
    }
}
echo "  - Allowances & deductions assigned to active employees\n";

// ---------------------------------------------------------------------
// 10. A couple of salary advances
// ---------------------------------------------------------------------
require_once __DIR__ . '/../includes/payroll.php';
$advanceSeed = [
    ['NHL-004', 2000000, '2025-10-15', 200000, '2025-11-01', 10, 'School fees'],
    ['NHL-007', 1000000, '2025-09-01', 250000, '2025-10-01', 4, 'Medical emergency'],
    ['NHL-009', 500000, '2025-11-05', 250000, '2025-12-01', 2, 'Rent advance'],
];
foreach ($advanceSeed as $a) {
    [$empNo, $amount, $dateIssued, $repayment, $repStart, $periods, $reason] = $a;
    $empId = (int) db_fetch_scalar("SELECT id FROM employees WHERE employee_number = ?", [$empNo]);
    if (!$empId) continue;
    if (db_fetch_scalar("SELECT COUNT(*) FROM salary_advances WHERE employee_id = ? AND amount = ?", [$empId, $amount]) > 0) continue;
    $outstanding = $amount; // not yet repaid
    db_insert(
        "INSERT INTO salary_advances (employee_id, amount, date_issued, repayment_amount, repayment_start_date, repayment_periods, total_repaid, outstanding_balance, reason, status, issued_by_user_id)
         VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?, 'ACTIVE', ?)",
        [$empId, $amount, $dateIssued, $repayment, $repStart, $periods, $outstanding, $reason, $adminId]
    );
}
echo "  - Salary advances seeded\n";

// ---------------------------------------------------------------------
// 11. One prepared+approved payroll period for the previous month
// ---------------------------------------------------------------------
$now = time();
// Use October 2025 if today is in 2026, otherwise previous month from today
if ((int) date('Y') >= 2026) {
    $ppYear = 2025;
    $ppMonth = 10;
} else {
    $ppYear = (int) date('Y', strtotime('first day of previous month'));
    $ppMonth = (int) date('n', strtotime('first day of previous month'));
}
$existingPP = db_fetch_one("SELECT id FROM payroll_periods WHERE month = ? AND year = ?", [$ppMonth, $ppYear]);
if (!$existingPP) {
    // Create the period
    $periodId = db_insert(
        "INSERT INTO payroll_periods (month, year, status, prepared_by_user_id, approved_by_user_id, prepared_at, approved_at)
         VALUES (?, ?, 'APPROVED', ?, ?, NOW(), NOW())",
        [$ppMonth, $ppYear, $adminId, $adminId]
    );

    // Load eligible employees and calculate their entries
    require_once __DIR__ . '/../includes/payroll.php';
    $allActive = db_fetch_all(
        "SELECT e.*, d.name AS department_name, p.title AS position_title
         FROM employees e
         LEFT JOIN departments d ON d.id = e.department_id
         LEFT JOIN positions p ON p.id = e.position_id
         WHERE e.employment_status IN ('ACTIVE','PROBATION','ON_LEAVE')"
    );
    $totalGross = 0; $totalDeductions = 0; $totalNet = 0;
    foreach ($allActive as $emp) {
        if (!is_eligible_for_payroll($emp, $ppMonth, $ppYear)) continue;
        $calc = calculate_payroll_entry($emp, $ppMonth, $ppYear);
        $allowanceBreakdown = json_encode(array_map(fn($a) => [
            'name' => $a['name'],
            'amount' => $a['amount'],
            'is_taxable' => (bool) $a['is_taxable'],
        ], $calc['allowances']), JSON_UNESCAPED_UNICODE);
        $deductionBreakdown = json_encode(array_map(fn($d) => [
            'name' => $d['name'],
            'code' => $d['code'] ?? null,
            'amount' => $d['amount'],
            'source' => $d['source'] ?? 'assignment',
        ], $calc['deductions']), JSON_UNESCAPED_UNICODE);
        $payrollBreakdown = json_encode([
            'basic_salary' => $calc['basic_salary'],
            'taxable_allowances' => $calc['taxable_allowances'],
            'non_taxable_allowances' => $calc['non_taxable_allowances'],
            'gross_salary' => $calc['gross_salary'],
            'taxable_earnings' => $calc['taxable_earnings'],
            'paye' => $calc['paye'],
            'employee_nssf' => $calc['employee_nssf'],
            'employer_nssf' => $calc['employer_nssf'],
            'paye_applicable' => $calc['paye_applicable'],
            'nssf_applicable' => $calc['nssf_applicable'],
            'statutory_taxes' => $calc['statutory_taxes'],
            'employment_status' => $calc['employment_status'],
            'attendance' => $calc['attendance_summary'],
            'other_deductions' => round(
                $calc['total_deductions'] - $calc['paye'] - $calc['employee_nssf']
                    - $calc['other_statutory_tax_total'],
                2
            ),
            'net_salary' => $calc['net_salary'],
        ], JSON_UNESCAPED_UNICODE);
        db_insert(
            "INSERT INTO payroll_entries
             (payroll_period_id, employee_id, employee_number_snapshot, employee_name_snapshot, department_name_snapshot, position_title_snapshot,
              basic_salary, total_allowances, taxable_allowances, non_taxable_allowances,
              taxable_earnings, paye, employee_nssf, employer_nssf,
              total_deductions, advance_deduction, gross_salary, net_salary,
              allowance_breakdown, deduction_breakdown, payroll_breakdown, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'APPROVED')",
            [
                $periodId, $calc['employee_id'], $emp['employee_number'],
                trim($emp['first_name'] . ' ' . $emp['last_name'] . ($emp['other_names'] ? ' ' . $emp['other_names'] : '')),
                $emp['department_name'], $emp['position_title'],
                $calc['basic_salary'], $calc['total_allowances'],
                $calc['taxable_allowances'], $calc['non_taxable_allowances'],
                $calc['taxable_earnings'], $calc['paye'], $calc['employee_nssf'],
                $calc['employer_nssf'], $calc['total_deductions'],
                $calc['advance_deduction'], $calc['gross_salary'], $calc['net_salary'],
                $allowanceBreakdown, $deductionBreakdown, $payrollBreakdown,
            ]
        );
        $totalGross += $calc['gross_salary'];
        $totalDeductions += $calc['total_deductions'] + $calc['advance_deduction'];
        $totalNet += $calc['net_salary'];
    }
    db_execute(
        "UPDATE payroll_periods SET total_gross = ?, total_deductions = ?, total_net = ? WHERE id = ?",
        [round($totalGross, 2), round($totalDeductions, 2), round($totalNet, 2), $periodId]
    );
    echo "  - Seeded payroll period: " . period_label($ppMonth, $ppYear) . " (APPROVED)\n";
} else {
    echo "  - Payroll period " . period_label($ppMonth, $ppYear) . " already exists\n";
}

// ---------------------------------------------------------------------
// Done
// ---------------------------------------------------------------------
echo "\nSeed complete.\n";
echo "Use the configured HR administrator email and the password supplied out-of-band.\n";
