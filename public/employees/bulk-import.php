<?php
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
/**
 * Bulk Employee Import page.
 *
 * Workflow:
 *   1. HR downloads an Excel/CSV template.
 *   2. HR uploads a completed file.
 *   3. The system parses, validates, and shows a preview (with errors highlighted).
 *   4. HR confirms the import.
 *   5. The system registers valid employees and reports a summary.
 *
 * Validation:
 *   - Duplicate employee numbers (in file or in DB)
 *   - Duplicate National IDs (in file or in DB)
 *   - Missing required fields (first_name, last_name, gender, employment_date, job_grade_name, basic_salary)
 *   - Invalid department and position values (missing valid names are created on confirmation)
 *   - Invalid dates / numbers
 *
 * The editable preview and original rows are stored in the session so HR can correct and
 * revalidate any row before confirming, without re-uploading the file.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/../../includes/employee_import.php';
require_once __DIR__ . '/../../vendor/autoload.php';

start_session();
require_login();

$action = query('action', '');

function bulk_header_aliases(): array
{
    return [
        'employee number' => 'employee_number',
        'employee_number' => 'employee_number',
        'employee code' => 'employee_number',
        'employee_code' => 'employee_number',
        'employee first name' => 'first_name',
        'first name' => 'first_name',
        'first_name' => 'first_name',
        'employee last name' => 'last_name',
        'last name' => 'last_name',
        'last_name' => 'last_name',
        'other names' => 'other_names',
        'other_names' => 'other_names',
        'gender' => 'gender',
        'date of birth' => 'date_of_birth',
        'date_of_birth' => 'date_of_birth',
        'nationality' => 'nationality',
        'national id' => 'national_id',
        'national_id' => 'national_id',
        'phone number' => 'phone',
        'phone' => 'phone',
        'email address' => 'email',
        'email' => 'email',
        'residential address' => 'residential_address',
        'address' => 'residential_address',
        'residential_address' => 'residential_address',
        'emergency contact name' => 'emergency_contact_name',
        'emergency contact phone' => 'emergency_contact_phone',
        'emergency_contact_phone' => 'emergency_contact_phone',
        'relationship' => 'emergency_contact_relationship',
        'department' => 'department_name',
        'department name' => 'department_name',
        'department_name' => 'department_name',
        'department code' => 'department_code',
        'department_code' => 'department_code',
        'position' => 'position_name',
        'position name' => 'position_name',
        'position_name' => 'position_name',
        'position code' => 'position_code',
        'position_code' => 'position_code',
        'job grade' => 'job_grade_name',
        'job grade name' => 'job_grade_name',
        'job_grade' => 'job_grade_name',
        'job_grade_name' => 'job_grade_name',
        'employment date' => 'employment_date',
        'employment_date' => 'employment_date',
        'employment type' => 'contract_type',
        'contract type' => 'contract_type',
        'contract_type' => 'contract_type',
        'contract start date' => 'contract_start_date',
        'contract_start_date' => 'contract_start_date',
        'contract end date' => 'contract_end_date',
        'contract_end_date' => 'contract_end_date',
        'employment status' => 'employment_status',
        'employment_status' => 'employment_status',
        'basic salary' => 'basic_salary',
        'basic_salary' => 'basic_salary',
        'bank name' => 'bank_name',
        'bank_name' => 'bank_name',
        'bank account name' => 'bank_account_name',
        'bank_account_name' => 'bank_account_name',
        'bank account number' => 'bank_account_number',
        'bank_account_number' => 'bank_account_number',
    ];
}

function bulk_normalize_header(string $header): string
{
    $aliases = bulk_header_aliases();
    $key = strtolower(trim(preg_replace('/\s+/', ' ', $header)));
    return $aliases[$key] ?? $key;
}

function bulk_row_is_blank(array $values): bool
{
    foreach ($values as $value) {
        if (is_scalar($value) && trim((string) $value) !== '') return false;
    }
    return true;
}

$grades = db_fetch_all("SELECT id, name, min_salary, max_salary FROM job_grades ORDER BY level");
$gradeByName = [];
foreach ($grades as $grade) {
    $gradeByName[strtolower(trim($grade['name']))] = $grade;
}

// ---------------------------------------------------------------
// Action: download_template
// ---------------------------------------------------------------
if ($action === 'download_template') {
    $headers = bulk_import_template_headers();
    $format = strtolower(query('format', 'csv'));
    if ($format === 'xlsx') {
        $spreadsheet = bulk_build_import_template($headers, $grades);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="nhl_employee_import_template.xlsx"');
        (new Xlsx($spreadsheet))->save('php://output');
        $spreadsheet->disconnectWorksheets();
        exit;
    }

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="nhl_employee_import_template.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, $headers, ',', '"', '\\');
    fclose($out);
    exit;
}

if ($action === 'download_grade_bands') {
    $grades = db_fetch_all("SELECT name, min_salary, max_salary FROM job_grades ORDER BY level");
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="nhl_job_grade_salary_bands.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['Job Grade', 'Minimum Basic Salary (UGX)', 'Maximum Basic Salary (UGX)'], ',', '"', '\\');
    foreach ($grades as $grade) {
        fputcsv($out, [
            csv_safe_text($grade['name']),
            $grade['min_salary'],
            $grade['max_salary'],
        ], ',', '"', '\\');
    }
    fclose($out);
    exit;
}

// ---------------------------------------------------------------
// Action: download_errors
// ---------------------------------------------------------------
if ($action === 'download_errors') {
    $preview = $_SESSION['bulk_import_preview'] ?? null;
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="nhl_employee_import_errors.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['Excel Row', 'Employee Number', 'Name', 'Department', 'Position', 'Job Grade', 'Basic Salary', 'Permitted Salary Range', 'Errors'], ',', '"', '\\');
    if ($preview) {
        foreach ($preview['invalid_rows'] ?? [] as $row) {
            fputcsv($out, [
                $row['_line_no'] ?? '',
                $row['employee_number'] ?? '',
                trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? '')),
                $row['department_name'] ?? $row['department_code'] ?? '',
                $row['position_name'] ?? $row['position_code'] ?? '',
                $row['job_grade_name'] ?? '',
                $row['basic_salary'] ?? '',
                $row['_salary_band'] ?? '',
                implode(' | ', $row['_errors'] ?? []),
            ], ',', '"', '\\');
        }
    }
    fclose($out);
    exit;
}

// ---------------------------------------------------------------
// Action: upload or edit a preview row (parse/validate, store preview in session)
// ---------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($action, ['upload', 'update_row'], true)) {
    if (!verify_csrf()) redirect_with_error('/employees/bulk-import.php', 'Invalid session token.');

    $rows = [];
    $headers = [];
    $origName = '';
    $fileHash = '';

    if ($action === 'upload') {
        if (!isset($_FILES['import_file']) || $_FILES['import_file']['error'] !== UPLOAD_ERR_OK) {
            redirect_with_error('/employees/bulk-import.php', 'Please choose a file to upload.');
        }

        $file = $_FILES['import_file'];
        $tmpPath = $file['tmp_name'];
        $origName = $file['name'];
        $extension = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        if (!in_array($extension, ['csv', 'xlsx', 'xls'], true)) {
            redirect_with_error('/employees/bulk-import.php', 'Please upload a CSV or Excel (.xlsx/.xls) file.');
        }

        $fileHash = hash_file('sha256', $tmpPath);
        if (!$fileHash) redirect_with_error('/employees/bulk-import.php', 'The uploaded file could not be read.');

        try {
            if ($extension === 'csv') {
                $handle = fopen($tmpPath, 'r');
                if (!$handle) throw new RuntimeException('Could not open the uploaded CSV file.');
                $bom = fread($handle, 3);
                if ($bom !== chr(0xEF) . chr(0xBB) . chr(0xBF)) rewind($handle);
                $rawHeaders = fgetcsv($handle, 0, ',', '"', '\\');
                if (!$rawHeaders) throw new RuntimeException('The file appears to be empty.');
                foreach ($rawHeaders as $header) $headers[] = bulk_normalize_header((string) $header);
                $line = 1;
                while (($data = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
                    $line++;
                    if (bulk_row_is_blank($data)) continue;
                    if (count($data) > count($headers)) throw new RuntimeException("Row $line contains more values than the header.");
                    $row = array_combine($headers, array_pad($data, count($headers), ''));
                    $row['_line_no'] = $line;
                    $rows[] = $row;
                }
                fclose($handle);
            } else {
                $spreadsheet = IOFactory::load($tmpPath);
                $sheet = $spreadsheet->getSheetByName('Employee Import') ?? $spreadsheet->getActiveSheet();
                $isNhlTemplate = $sheet->getTitle() === 'Employee Import';
                $sheetRows = $sheet->toArray(null, true, true, false);
                $spreadsheet->disconnectWorksheets();
                if (count($sheetRows) < 1) throw new RuntimeException('The Excel file appears to be empty.');
                foreach ($sheetRows[0] as $header) $headers[] = bulk_normalize_header((string) $header);
                if ($isNhlTemplate) {
                    $lastImportHeader = array_search('bank_account_number', $headers, true);
                    if ($lastImportHeader === false) {
                        throw new RuntimeException('The employee import worksheet is missing its expected columns.');
                    }
                    $headers = array_slice($headers, 0, $lastImportHeader + 1);
                }
                for ($i = 1; $i < count($sheetRows); $i++) {
                    $data = array_slice($sheetRows[$i], 0, count($headers));
                    if (bulk_row_is_blank($data)) continue;
                    $row = array_combine($headers, array_pad($data, count($headers), ''));
                    $row['_line_no'] = $i + 1;
                    $rows[] = $row;
                }
            }
        } catch (Throwable $ex) {
            redirect_with_error('/employees/bulk-import.php', 'The uploaded file could not be read. Please use the downloaded template.');
        }
    } else {
        $preview = $_SESSION['bulk_import_preview'] ?? null;
        if (!$preview || !isset($preview['rows'], $preview['headers'])) {
            redirect_with_error('/employees/bulk-import.php', 'Your preview is no longer available for editing. Please upload the file again.');
        }

        $requestedLine = $_POST['line'] ?? null;
        $lineNo = is_scalar($requestedLine) ? filter_var((string) $requestedLine, FILTER_VALIDATE_INT) : false;
        if ($lineNo === false || $lineNo < 2) {
            redirect_with_error('/employees/bulk-import.php?action=preview', 'Select a valid row to edit.');
        }
        $rowIndex = null;
        foreach ($preview['rows'] as $index => $row) {
            if ((int) ($row['_line_no'] ?? 0) === $lineNo) {
                $rowIndex = $index;
                break;
            }
        }
        if ($rowIndex === null) {
            redirect_with_error('/employees/bulk-import.php?action=preview', 'That row is no longer available in the preview.');
        }

        $submittedFields = $_POST['fields'] ?? null;
        $editableFields = [
            'employee_number', 'first_name', 'last_name', 'other_names', 'gender', 'date_of_birth',
            'nationality', 'national_id', 'phone', 'email', 'residential_address',
            'emergency_contact_name', 'emergency_contact_phone', 'emergency_contact_relationship',
            'department_name', 'position_name', 'employment_date', 'contract_type',
            'contract_start_date', 'contract_end_date', 'employment_status', 'basic_salary',
            'job_grade_name',
            'bank_name', 'bank_account_name', 'bank_account_number',
        ];
        if (!is_array($submittedFields)) {
            redirect_with_error('/employees/bulk-import.php?action=edit_row&line=' . $lineNo, 'The row changes were not received. Please try again.');
        }
        foreach ($editableFields as $field) {
            if (!array_key_exists($field, $submittedFields) || !is_scalar($submittedFields[$field])) {
                redirect_with_error('/employees/bulk-import.php?action=edit_row&line=' . $lineNo, 'The row edit form was incomplete. Please review the fields and try again.');
            }
            $preview['rows'][$rowIndex][$field] = trim((string) $submittedFields[$field]);
        }
        $preview['rows'][$rowIndex]['department_code'] = '';
        $preview['rows'][$rowIndex]['position_code'] = '';
        $rows = $preview['rows'];
        $headers = array_values(array_unique(array_merge($preview['headers'], ['department_name', 'position_name'])));
        $origName = (string) $preview['file_name'];
        $fileHash = (string) $preview['file_hash'];
    }

    if (in_array('', $headers, true) || count(array_unique($headers)) !== count($headers)) {
        redirect_with_error('/employees/bulk-import.php', 'The template header is missing a column name or contains a duplicate column.');
    }

    $required = ['first_name', 'last_name', 'gender', 'employment_date', 'basic_salary', 'job_grade_name'];
    $missing = array_diff($required, $headers);
    if (!in_array('department_name', $headers, true) && !in_array('department_code', $headers, true)) {
        $missing[] = 'Department';
    }
    if (!in_array('position_name', $headers, true) && !in_array('position_code', $headers, true)) {
        $missing[] = 'Position';
    }
    if ($missing) {
        redirect_with_error('/employees/bulk-import.php', 'The template is missing required fields: ' . implode(', ', $missing));
    }
    if (empty($rows)) redirect_with_error('/employees/bulk-import.php', 'No employee rows were found in the file.');

    $departments = db_fetch_all("SELECT id, name, code FROM departments");
    $deptByName = [];
    $deptByCode = [];
    foreach ($departments as $department) {
        $deptByName[bulk_department_name_key((string) $department['name'])] = $department;
        $deptByCode[strtolower(trim($department['code']))] = $department;
    }
    $positions = db_fetch_all(
        "SELECT p.id, p.title, p.code, p.department_id, p.job_grade_id,
                j.name AS grade_name, j.min_salary, j.max_salary
         FROM positions p LEFT JOIN job_grades j ON j.id = p.job_grade_id"
    );
    $posByName = [];
    $posByCode = [];
    foreach ($positions as $position) {
        $posByName[bulk_position_title_key((string) $position['title'])][] = $position;
        $posByCode[strtolower(trim($position['code']))] = $position;
    }

    $existingEmpNos = [];
    foreach (db_fetch_all("SELECT employee_number FROM employees") as $row) {
        $existingEmpNos[strtoupper(trim($row['employee_number']))] = true;
    }
    $existingNins = [];
    foreach (db_fetch_all("SELECT national_id FROM employees WHERE national_id IS NOT NULL AND national_id != ''") as $row) {
        $existingNins[strtoupper(trim($row['national_id']))] = true;
    }
    $existingPhones = [];
    foreach (db_fetch_all("SELECT phone FROM employees WHERE phone IS NOT NULL AND phone != ''") as $row) {
        $normalized = normalize_phone((string) $row['phone']);
        if ($normalized !== '') $existingPhones[$normalized] = true;
    }
    $existingEmails = [];
    foreach (db_fetch_all("SELECT email FROM employees WHERE email IS NOT NULL AND email != ''") as $row) {
        $normalized = normalize_email((string) $row['email']);
        if ($normalized !== '') $existingEmails[$normalized] = true;
    }

    $seenEmpNos = [];
    $seenNins = [];
    $seenPhones = [];
    $seenEmails = [];
    $validRows = [];
    $invalidRows = [];
    $hasFileHashColumn = (int) db_fetch_scalar(
        "SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'bulk_import_logs' AND column_name = 'file_hash'"
    ) > 0;
    $existingImport = $hasFileHashColumn
        ? db_fetch_scalar(
            "SELECT COUNT(*) FROM bulk_import_logs WHERE file_hash = ? AND successful_rows > 0",
            [$fileHash]
        )
        : 0;

    foreach ($rows as $i => $row) {
        $lineNo = (int) ($row['_line_no'] ?? ($i + 2));
        $errors = [];
        $empNo = strtoupper(trim($row['employee_number'] ?? ''));
        if ($empNo === '') {
            $empNo = 'AUTO-GENERATE';
            $row['employee_number'] = '';
        } else {
            if (isset($existingEmpNos[$empNo])) $errors[] = "The employee number '$empNo' is already in use.";
            if (isset($seenEmpNos[$empNo])) $errors[] = "The employee number '$empNo' appears more than once in this file.";
        }
        $seenEmpNos[$empNo] = true;

        if (trim($row['first_name'] ?? '') === '') $errors[] = 'Employee first name is required.';
        if (trim($row['last_name'] ?? '') === '') $errors[] = 'Employee last name is required.';
        $gender = strtoupper(trim($row['gender'] ?? ''));
        $genderAliases = ['M' => 'MALE', 'MALE' => 'MALE', 'F' => 'FEMALE', 'FEMALE' => 'FEMALE', 'OTHER' => 'OTHER'];
        $gender = $genderAliases[$gender] ?? '';
        if ($gender === '') $errors[] = 'Gender must be Male, Female or Other.';

        $dob = parse_import_date(trim($row['date_of_birth'] ?? ''));
        if (trim($row['date_of_birth'] ?? '') !== '' && !$dob) {
            $errors[] = 'Date of birth is invalid. Use DD/MM/YYYY.';
        } elseif ($dob && $dob >= today_date()) {
            $errors[] = 'Date of birth must be in the past.';
        }

        $nin = strtoupper(trim($row['national_id'] ?? ''));
        if ($nin !== '') {
            if (isset($existingNins[$nin])) $errors[] = 'This National ID is already registered to another employee.';
            if (isset($seenNins[$nin])) $errors[] = 'This National ID appears more than once in this file.';
            $seenNins[$nin] = true;
        }

        $phone = trim($row['phone'] ?? '');
        $phoneNormalized = normalize_phone($phone);
        if ($phone !== '' && !is_valid_phone($phone)) $errors[] = 'Phone number format is invalid.';
        if ($phoneNormalized !== '' && isset($existingPhones[$phoneNormalized])) $errors[] = 'This phone number is already registered to another employee.';
        if ($phoneNormalized !== '' && isset($seenPhones[$phoneNormalized])) $errors[] = 'This phone number appears more than once in this file.';
        if ($phoneNormalized !== '') $seenPhones[$phoneNormalized] = true;

        $email = strtolower(trim($row['email'] ?? ''));
        $emailNormalized = normalize_email($email);
        if ($email !== '' && !is_valid_email($email)) $errors[] = 'Email address format is invalid.';
        if ($emailNormalized !== '' && isset($existingEmails[$emailNormalized])) $errors[] = 'This email address is already registered to another employee.';
        if ($emailNormalized !== '' && isset($seenEmails[$emailNormalized])) $errors[] = 'This email address appears more than once in this file.';
        if ($emailNormalized !== '') $seenEmails[$emailNormalized] = true;

        $emergencyPhone = trim($row['emergency_contact_phone'] ?? '');
        if ($emergencyPhone !== '' && !is_valid_phone($emergencyPhone)) {
            $errors[] = 'Emergency contact phone number format is invalid.';
        }

        $departmentName = bulk_normalize_department_name((string) ($row['department_name'] ?? ''));
        $departmentCode = trim($row['department_code'] ?? '');
        $departmentByName = $departmentName !== ''
            ? ($deptByName[bulk_department_name_key($departmentName)] ?? null)
            : null;
        $departmentByCode = $departmentCode !== ''
            ? ($deptByCode[strtolower($departmentCode)] ?? null)
            : null;
        $department = null;
        $departmentNeedsCreate = false;
        if ($departmentName !== '') {
            if (!bulk_department_name_is_valid($departmentName)) {
                $errors[] = 'Department name must be valid and no longer than 120 characters.';
            } elseif ($departmentByName) {
                $department = $departmentByName;
                if ($departmentByCode && (int) $departmentByCode['id'] !== (int) $department['id']) {
                    $errors[] = "Department name '$departmentName' does not match department code '$departmentCode'.";
                }
            } elseif ($departmentByCode) {
                $errors[] = "Department name '$departmentName' does not match department code '$departmentCode'.";
            } else {
                $departmentNeedsCreate = true;
            }
        } elseif ($departmentCode !== '') {
            $department = $departmentByCode;
            if (!$department) {
                $errors[] = "Department code '$departmentCode' was not found; a department name is required to create it.";
            }
        } else {
            $errors[] = 'Department is required.';
        }

        $positionName = bulk_normalize_position_title((string) ($row['position_name'] ?? ''));
        $positionCode = trim($row['position_code'] ?? '');
        $position = null;
        $positionNeedsCreate = false;
        $positionByCode = $positionCode !== '' ? ($posByCode[strtolower($positionCode)] ?? null) : null;
        if ($positionByCode && $department && !$departmentNeedsCreate
            && (int) $positionByCode['department_id'] === (int) $department['id']) {
            $position = $positionByCode;
        } elseif ($positionName === '') {
            $errors[] = $positionCode !== ''
                ? "Position code '$positionCode' could not be matched to the selected department; a position name is required to create it."
                : 'Position is required.';
        } elseif (!bulk_position_title_is_valid($positionName)) {
            $errors[] = 'Position name must be valid and no longer than 150 characters.';
        } elseif ($departmentNeedsCreate) {
            $positionNeedsCreate = true;
        } elseif ($department) {
            foreach ($posByName[bulk_position_title_key($positionName)] ?? [] as $candidate) {
                if ((int) $candidate['department_id'] === (int) $department['id']) {
                    $position = $candidate;
                    break;
                }
            }
            $positionNeedsCreate = $position === null;
        }

        $employmentDate = parse_import_date(trim($row['employment_date'] ?? ''));
        if (!$employmentDate) $errors[] = 'Employment date is invalid. Use DD/MM/YYYY.';
        if ($dob && $employmentDate && $dob >= $employmentDate) $errors[] = 'Date of birth must be before the employment date.';

        $contractStart = parse_import_date(trim($row['contract_start_date'] ?? ''));
        if (trim($row['contract_start_date'] ?? '') !== '' && !$contractStart) $errors[] = 'Contract start date is invalid.';
        $contractEnd = parse_import_date(trim($row['contract_end_date'] ?? ''));
        if (trim($row['contract_end_date'] ?? '') !== '' && !$contractEnd) $errors[] = 'Contract end date is invalid.';
        if ($contractStart && $contractEnd && $contractEnd < $contractStart) $errors[] = 'Contract end date cannot be before its start date.';

        $contractAliases = [
            'PERMANENT' => 'PERMANENT', 'CONTRACT' => 'CONTRACT', 'FIXED-TERM CONTRACT' => 'CONTRACT',
            'PROBATION' => 'PROBATION', 'INTERN' => 'INTERN', 'CONSULTANT' => 'CONSULTANT',
        ];
        $contractType = $contractAliases[strtoupper(trim($row['contract_type'] ?? 'PERMANENT'))] ?? '';
        if ($contractType === '') $errors[] = 'Employment type is invalid.';

        $statusAliases = [
            'ACTIVE' => 'ACTIVE', 'PROBATION' => 'PROBATION', 'ON LEAVE' => 'ON_LEAVE',
            'SUSPENDED' => 'SUSPENDED', 'RESIGNED' => 'RESIGNED', 'TERMINATED' => 'TERMINATED', 'RETIRED' => 'RETIRED',
        ];
        $employmentStatus = $statusAliases[strtoupper(str_replace(['-', '_'], ' ', trim($row['employment_status'] ?? 'ACTIVE')))] ?? '';
        if ($employmentStatus === '') $errors[] = 'Employment status is invalid.';

        $salaryInput = trim($row['basic_salary'] ?? '');
        $salaryValid = is_valid_import_money($salaryInput);
        if (!$salaryValid) $errors[] = 'Basic salary must be a valid amount with no more than two decimal places.';
        $salary = parse_money($salaryInput);
        if ($salary < 0) $errors[] = 'Basic salary cannot be negative.';
        if ($salary > 999999999999.99) $errors[] = 'Basic salary is too large.';
        $gradeInput = trim($row['job_grade_name'] ?? '');
        $grade = $gradeByName[strtolower($gradeInput)] ?? null;
        $employeeName = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? '')) ?: '(name missing)';
        if ($gradeInput === '') {
            $errors[] = "Excel row $lineNo — employee $employeeName, job grade is missing, entered salary " .
                bulk_salary_display($salary) . '; permitted salary range unavailable until a configured grade is selected.';
        } elseif (!$grade) {
            $errors[] = "Excel row $lineNo — employee $employeeName, job grade '$gradeInput' is not configured, entered salary " .
                bulk_salary_display($salary) . '; permitted salary range unavailable because the grade is not configured.';
        } elseif ($salaryValid && $salary >= 0) {
            $salaryBandError = basic_salary_band_error($salary, $grade);
            if ($salaryBandError !== null) {
                $errors[] = "Excel row $lineNo — employee $employeeName, job grade {$grade['name']}, entered salary " .
                    bulk_salary_display($salary) . '; permitted salary range: ' . bulk_salary_band_display($grade) . '.';
            }
        }

        $row['_line_no'] = $lineNo;
        $row['_errors'] = $errors;
        $row['_generated_number'] = $empNo === 'AUTO-GENERATE';
        $row['date_of_birth'] = $dob ?: '';
        $row['employment_date'] = $employmentDate ?: '';
        $row['contract_start_date'] = $contractStart ?: '';
        $row['contract_end_date'] = $contractEnd ?: '';
        $row['gender'] = $gender;
        $row['contract_type'] = $contractType ?: strtoupper(trim($row['contract_type'] ?? 'PERMANENT'));
        $row['employment_status'] = $employmentStatus ?: strtoupper(trim($row['employment_status'] ?? 'ACTIVE'));
        $row['basic_salary'] = $salary;
        $row['job_grade_name'] = $grade['name'] ?? $gradeInput;
        $row['_salary_band'] = $grade ? grade_range_label($grade) : 'Unavailable (job grade not configured)';
        $row['department_name'] = $department['name'] ?? $departmentName;
        $row['department_code'] = $department['code'] ?? '';
        $row['position_name'] = $position['title'] ?? $positionName;
        $row['position_code'] = $position['code'] ?? '';
        $row['_department_needs_create'] = $departmentNeedsCreate;
        $row['_position_needs_create'] = $positionNeedsCreate;

        if ($errors) $invalidRows[] = $row;
        else $validRows[] = $row;
    }

    if ((int) $existingImport > 0) {
        $_SESSION['bulk_import_reupload_warning'] = 'This file was already imported successfully. Please verify that you intend to use it again.';
    } else {
        unset($_SESSION['bulk_import_reupload_warning']);
    }

    $_SESSION['bulk_import_preview'] = [
        'file_name' => $origName,
        'file_hash' => $fileHash,
        'headers' => $headers,
        'rows' => $rows,
        'valid_rows' => $validRows,
        'invalid_rows' => $invalidRows,
        'total_rows' => count($rows),
        'uploaded_at' => now_datetime(),
        'mode' => 'create_only',
    ];
    redirect('/employees/bulk-import.php?action=preview');
}

// ---------------------------------------------------------------
// Action: confirm (insert valid rows)
// ---------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'confirm') {
    if (!verify_csrf()) redirect_with_error('/employees/bulk-import.php', 'Invalid session token.');
    $preview = $_SESSION['bulk_import_preview'] ?? null;
    if (!$preview || empty($preview['valid_rows'])) {
        redirect_with_error('/employees/bulk-import.php', 'No valid rows to import. Please upload a file first.');
    }

    $userId = current_user_id();
    $successCount = 0;
    $invalidRows = $preview['invalid_rows'] ?? [];
    $failCount = count($invalidRows);
    $newDepartmentCount = 0;
    $createdDepartmentIds = [];
    $reusedDepartmentIds = [];
    $newPositionCount = 0;
    $createdPositionIds = [];
    $reusedPositionIds = [];
    $errors = [];
    foreach ($invalidRows as $invalidRow) {
        $lineNo = (int) ($invalidRow['_line_no'] ?? 0);
        $reasons = $invalidRow['_errors'] ?? [];
        $reason = $reasons ? implode(' | ', $reasons) : 'Validation failed.';
        $reason = preg_replace(
            '/^(?:Excel )?row\s+' . preg_quote((string) $lineNo, '/') . '\s*(?:—|:)\s*/i',
            '',
            $reason
        ) ?? $reason;
        $errors[] = "Row $lineNo: $reason";
    }
    $fileHash = (string) ($preview['file_hash'] ?? '');

    $hasFileHashColumn = (int) db_fetch_scalar(
        "SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'bulk_import_logs' AND column_name = 'file_hash'"
    ) > 0;
    if ($fileHash !== '' && $hasFileHashColumn) {
        $alreadyImported = (int) db_fetch_scalar(
            "SELECT COUNT(*) FROM bulk_import_logs WHERE file_hash = ? AND successful_rows > 0",
            [$fileHash]
        );
        if ($alreadyImported > 0) {
            redirect_with_error(
                '/employees/bulk-import.php',
                'This file was already imported successfully. Upload a corrected file or use an employee update workflow.'
            );
        }
    }

    $pdo = db();
    db_begin_transaction();
    try {
        foreach ($preview['valid_rows'] as $row) {
            $pdo->exec('SAVEPOINT employee_import_row');
            try {
                $departmentCreatedInRow = false;
                $positionCreatedInRow = false;
                $empNo = !empty($row['_generated_number'])
                    ? allocate_next_employee_number()
                    : strtoupper(trim($row['employee_number']));

                $deptCode = trim($row['department_code'] ?? '');
                $posCode  = trim($row['position_code'] ?? '');
                $departmentName = bulk_normalize_department_name((string) ($row['department_name'] ?? ''));
                $deptRow = null;
                if ($departmentName !== '') {
                    if (!bulk_department_name_is_valid($departmentName)) {
                        throw new DomainException("Row {$row['_line_no']}: Department name is required or invalid.");
                    }
                    $deptRow = db_fetch_one(
                        'SELECT id, name, code FROM departments WHERE LOWER(TRIM(name)) = LOWER(?) FOR UPDATE',
                        [$departmentName]
                    );
                    if (!$deptRow) {
                        bulk_lock_department_name($departmentName);
                        $deptRow = db_fetch_one(
                            'SELECT id, name, code FROM departments WHERE LOWER(TRIM(name)) = LOWER(?) FOR UPDATE',
                            [$departmentName]
                        );
                    }
                    $departmentByCode = $deptCode !== ''
                        ? db_fetch_one('SELECT id, name, code FROM departments WHERE code = ? FOR UPDATE', [$deptCode])
                        : null;
                    if ($departmentByCode && $deptRow
                        && (int) $departmentByCode['id'] !== (int) $deptRow['id']) {
                        throw new DomainException("Row {$row['_line_no']}: Department name and code refer to different departments.");
                    }
                    if ($departmentByCode && !$deptRow) {
                        throw new DomainException("Row {$row['_line_no']}: Department name does not match the supplied department code.");
                    }
                    if (!$deptRow) {
                        $generatedDepartmentCode = allocate_named_code('department', $departmentName);
                        $departmentId = db_insert(
                            'INSERT INTO departments (name, code, description) VALUES (?, ?, NULL)',
                            [$departmentName, $generatedDepartmentCode]
                        );
                        $deptRow = [
                            'id' => $departmentId,
                            'name' => $departmentName,
                            'code' => $generatedDepartmentCode,
                        ];
                        $departmentCreatedInRow = true;
                        log_audit(
                            'CREATE',
                            'department',
                            (string) $departmentId,
                            "Bulk-imported department $generatedDepartmentCode ($departmentName)",
                            ['name' => $departmentName, 'code' => $generatedDepartmentCode]
                        );
                    }
                } elseif ($deptCode !== '') {
                    $deptRow = db_fetch_one(
                        'SELECT id, name, code FROM departments WHERE code = ? FOR UPDATE',
                        [$deptCode]
                    );
                }
                if (!$deptRow) {
                    throw new DomainException("Row {$row['_line_no']}: Department no longer exists.");
                }
                $deptId = (int) $deptRow['id'];

                $positionName = bulk_normalize_position_title((string) ($row['position_name'] ?? ''));
                $positionByCode = $posCode !== ''
                    ? db_fetch_one(
                        'SELECT p.id, p.department_id, p.job_grade_id, j.name AS grade_name, j.min_salary, j.max_salary
                         FROM positions p LEFT JOIN job_grades j ON j.id = p.job_grade_id
                         WHERE p.code = ? FOR UPDATE',
                        [$posCode]
                    )
                    : null;
                $posRow = $positionByCode && (int) $positionByCode['department_id'] === $deptId
                    ? $positionByCode
                    : null;
                if (!$posRow) {
                    if (!bulk_position_title_is_valid($positionName)) {
                        throw new DomainException("Row {$row['_line_no']}: Position name is required or invalid for the selected department.");
                    }
                    $departmentPositions = db_fetch_all(
                        'SELECT p.id, p.title, p.department_id, p.job_grade_id,
                                j.name AS grade_name, j.min_salary, j.max_salary
                         FROM positions p LEFT JOIN job_grades j ON j.id = p.job_grade_id
                         WHERE p.department_id = ? FOR UPDATE',
                        [$deptId]
                    );
                    foreach ($departmentPositions as $candidate) {
                        if (bulk_position_title_key((string) $candidate['title']) === bulk_position_title_key($positionName)) {
                            $posRow = $candidate;
                            break;
                        }
                    }
                }
                if (!$posRow) {
                    $positionCode = allocate_next_position_code($deptId);
                    if ($positionCode === '') {
                        throw new DomainException("Row {$row['_line_no']}: Position code could not be generated for the selected department.");
                    }
                    $positionId = db_insert(
                        'INSERT INTO positions (title, code, department_id, job_grade_id, description) VALUES (?, ?, ?, NULL, NULL)',
                        [$positionName, $positionCode, $deptId]
                    );
                    $posRow = [
                        'id' => $positionId,
                        'department_id' => $deptId,
                        'job_grade_id' => null,
                    ];
                    $positionCreatedInRow = true;
                    log_audit(
                        'CREATE',
                        'position',
                        (string) $positionId,
                        "Bulk-imported position $positionCode ($positionName)",
                        ['title' => $positionName, 'code' => $positionCode, 'department_id' => $deptId]
                    );
                }
                $posId = $posRow ? (int)$posRow['id'] : null;
                $gradeRow = db_fetch_one(
                    'SELECT id, name, min_salary, max_salary FROM job_grades WHERE LOWER(name) = LOWER(?) FOR UPDATE',
                    [trim($row['job_grade_name'])]
                );
                $employeeName = trim($row['first_name'] . ' ' . $row['last_name']);
                if (!$gradeRow) {
                    throw new DomainException("Excel row {$row['_line_no']} — employee $employeeName, job grade {$row['job_grade_name']}, entered salary " .
                        bulk_salary_display((float) $row['basic_salary']) . '; permitted salary range unavailable because the job grade is no longer configured.');
                }
                $gradeId = (int) $gradeRow['id'];
                if ($posRow && (!$deptId || (int) $posRow['department_id'] !== $deptId)) {
                    throw new DomainException("Row {$row['_line_no']}: Position no longer belongs to the selected department.");
                }
                $salaryBandError = basic_salary_band_error((float) $row['basic_salary'], $gradeRow);
                if ($salaryBandError !== null) {
                    throw new DomainException("Excel row {$row['_line_no']} — employee $employeeName, job grade {$gradeRow['name']}, entered salary " .
                        bulk_salary_display((float) $row['basic_salary']) . '; permitted salary range: ' . bulk_salary_band_display($gradeRow) . '.');
                }

                if (db_fetch_scalar("SELECT COUNT(*) FROM employees WHERE employee_number = ?", [$empNo]) > 0) {
                    throw new DomainException("Row {$row['_line_no']}: Employee number $empNo is already in use.");
                }
                $phoneNormalized = normalize_phone(trim($row['phone'] ?? ''));
                $emailNormalized = normalize_email(trim($row['email'] ?? ''));
                if ($phoneNormalized !== '') {
                    $phoneOwner = db_fetch_one(
                        "SELECT employee_number FROM employees
                         WHERE REGEXP_REPLACE(COALESCE(phone, ''), '[^0-9]', '') = ?",
                        [$phoneNormalized]
                    );
                    if ($phoneOwner) throw new DomainException("Row {$row['_line_no']}: This phone number is already registered.");
                }
                if ($emailNormalized !== '') {
                    $emailOwner = db_fetch_one(
                        "SELECT employee_number FROM employees WHERE LOWER(TRIM(COALESCE(email, ''))) = ?",
                        [$emailNormalized]
                    );
                    if ($emailOwner) throw new DomainException("Row {$row['_line_no']}: This email address is already registered.");
                }

                $empId = db_insert(
                    "INSERT INTO employees
                     (employee_number, first_name, last_name, other_names, gender, date_of_birth, nationality, national_id,
                      phone, email, residential_address,
                      emergency_contact_name, emergency_contact_phone, emergency_contact_relationship,
                      department_id, position_id, job_grade_id, employment_date, contract_type, contract_start_date, contract_end_date,
                      employment_status, status_effective_date, bank_name, bank_account_name, bank_account_number, basic_salary)
                     VALUES
                     (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                    [
                        $empNo, trim($row['first_name']), trim($row['last_name']), trim($row['other_names'] ?? ''),
                        strtoupper(trim($row['gender'])),
                        trim($row['date_of_birth']) ?: null,
                        trim($row['nationality'] ?? 'Ugandan'),
                        trim($row['national_id']) ?: null,
                        trim($row['phone'] ?? ''), trim($row['email'] ?? ''), trim($row['residential_address'] ?? ''),
                        trim($row['emergency_contact_name'] ?? ''), trim($row['emergency_contact_phone'] ?? ''), trim($row['emergency_contact_relationship'] ?? ''),
                        $deptId, $posId, $gradeId,
                        trim($row['employment_date']),
                        strtoupper(trim($row['contract_type'] ?? 'PERMANENT')),
                        trim($row['contract_start_date'] ?? '') ?: null,
                        trim($row['contract_end_date'] ?? '') ?: null,
                        strtoupper(trim($row['employment_status'] ?? 'ACTIVE')),
                        trim($row['employment_date']),
                        trim($row['bank_name'] ?? ''), trim($row['bank_account_name'] ?? ''), trim($row['bank_account_number'] ?? ''),
                        (float) $row['basic_salary'],
                    ]
                );

                // First salary history
                db_insert(
                    "INSERT INTO salary_history (employee_id, previous_salary, new_salary, effective_date, reason, changed_by_user_id)
                     VALUES (?, 0, ?, ?, 'Bulk import initial salary', ?)",
                    [$empId, (float)$row['basic_salary'], trim($row['employment_date']), $userId]
                );
                db_insert(
                    "INSERT INTO employee_status_history (employee_id, previous_status, new_status, effective_date, changed_by_user_id)
                     VALUES (?, NULL, ?, ?, ?)",
                    [
                        $empId,
                        strtoupper(trim($row['employment_status'] ?? 'ACTIVE')),
                        trim($row['employment_date']),
                        $userId,
                    ]
                );

                log_audit('CREATE', 'employee', (string)$empId, "Bulk-imported employee $empNo", [
                    'import_file' => $preview['file_name'],
                    'employee_number' => $empNo,
                ]);

                $pdo->exec('RELEASE SAVEPOINT employee_import_row');
                if ($departmentCreatedInRow) {
                    $createdDepartmentIds[$deptId] = true;
                    $newDepartmentCount++;
                } elseif (!isset($createdDepartmentIds[$deptId])) {
                    $reusedDepartmentIds[$deptId] = true;
                }
                if ($positionCreatedInRow) {
                    $createdPositionIds[$posId] = true;
                    $newPositionCount++;
                } elseif ($posId !== null && !isset($createdPositionIds[$posId])) {
                    $reusedPositionIds[$posId] = true;
                }
                $successCount++;
            } catch (Throwable $ex) {
                $pdo->exec('ROLLBACK TO SAVEPOINT employee_import_row');
                $pdo->exec('RELEASE SAVEPOINT employee_import_row');
                $failCount++;
                $lineNo = (int) $row['_line_no'];
                $reason = preg_replace(
                    '/^(?:Excel )?row\s+' . preg_quote((string) $lineNo, '/') . '\s*(?:—|:)\s*/i',
                    '',
                    $ex->getMessage()
                ) ?? $ex->getMessage();
                $errors[] = "Row $lineNo: $reason";
            }
        }

        if ($hasFileHashColumn) {
            db_insert(
                "INSERT INTO bulk_import_logs
                 (import_type, file_name, total_rows, successful_rows, failed_rows, errors, file_hash, uploaded_by_user_id)
                 VALUES ('EMPLOYEE', ?, ?, ?, ?, ?, ?, ?)",
                [
                    $preview['file_name'],
                    $preview['total_rows'],
                    $successCount,
                    $failCount,
                    $errors ? json_encode($errors, JSON_UNESCAPED_UNICODE) : null,
                    $fileHash ?: null,
                    $userId,
                ]
            );
        } else {
            db_insert(
                "INSERT INTO bulk_import_logs (import_type, file_name, total_rows, successful_rows, failed_rows, errors, uploaded_by_user_id)
                 VALUES ('EMPLOYEE', ?, ?, ?, ?, ?, ?)",
                [
                    $preview['file_name'],
                    $preview['total_rows'],
                    $successCount,
                    $failCount,
                    $errors ? json_encode($errors, JSON_UNESCAPED_UNICODE) : null,
                    $userId,
                ]
            );
        }
        db_commit();
    } catch (Throwable $ex) {
        db_roll_back();
        error_log('Bulk employee import failed: ' . $ex->getMessage());
        redirect_with_error('/employees/bulk-import.php', 'Import failed. No employee changes were saved.');
    }

    unset($_SESSION['bulk_import_preview']);
    if ($errors) {
        set_flash('warning', implode(' | ', $errors));
    }
    redirect_with_success(
        '/employees/index.php',
        "Bulk import complete: $successCount employees imported; $newDepartmentCount new departments created; "
        . count($reusedDepartmentIds) . " existing departments reused; $newPositionCount new positions created; "
        . count($reusedPositionIds) . " existing positions reused; $failCount employee rows failed."
    );
}

// ---------------------------------------------------------------
// Render page
// ---------------------------------------------------------------
$preview = $_SESSION['bulk_import_preview'] ?? null;
$editingRow = null;
$editingPreviewRow = null;
$editValues = [];

if ($action === 'edit_row') {
    if (!$preview || empty($preview['rows'])) {
        redirect_with_error('/employees/bulk-import.php', 'Your preview is no longer available for editing. Please upload the file again.');
    }
    $requestedLine = query('line', null);
    $editingLine = is_scalar($requestedLine) ? filter_var((string) $requestedLine, FILTER_VALIDATE_INT) : false;
    if ($editingLine === false || $editingLine < 2) {
        redirect_with_error('/employees/bulk-import.php?action=preview', 'Select a valid row to edit.');
    }
    foreach ($preview['rows'] as $row) {
        if ((int) ($row['_line_no'] ?? 0) === $editingLine) {
            $editingRow = $row;
            break;
        }
    }
    if ($editingRow === null) {
        redirect_with_error('/employees/bulk-import.php?action=preview', 'That row is no longer available in the preview.');
    }
    foreach (array_merge($preview['valid_rows'] ?? [], $preview['invalid_rows'] ?? []) as $row) {
        if ((int) ($row['_line_no'] ?? 0) === $editingLine) {
            $editingPreviewRow = $row;
            break;
        }
    }

    $editValues = $editingRow;
    if ($editingPreviewRow !== null) {
        foreach ([
            'gender', 'date_of_birth', 'employment_date', 'contract_start_date', 'contract_end_date',
            'contract_type', 'employment_status', 'department_name', 'position_name', 'job_grade_name',
        ] as $field) {
            if (($editingPreviewRow[$field] ?? '') !== '') {
                $editValues[$field] = $editingPreviewRow[$field];
            }
        }
    }
}

$maxPreviewLine = 0;
foreach ($preview['rows'] ?? [] as $row) {
    $maxPreviewLine = max($maxPreviewLine, (int) ($row['_line_no'] ?? 0));
}

layout_header('Bulk Import Employees', 'Upload many employees at once');
?>
<div class="page-header">
    <div>
        <div class="page-title">Bulk Import Employees</div>
        <div class="page-subtitle">Upload an Excel/CSV file to register multiple employees.</div>
    </div>
    <a href="<?= e(app_url('/employees/index.php')) ?>" class="btn btn-secondary">← Back to list</a>
</div>

<?php if ($action === 'edit_row' && $editingRow !== null): ?>
    <?php
    $editorFields = [
        ['key' => 'employee_number', 'label' => 'Employee number', 'hint' => 'Leave blank to generate automatically.'],
        ['key' => 'first_name', 'label' => 'Employee first name'],
        ['key' => 'last_name', 'label' => 'Employee last name'],
        ['key' => 'other_names', 'label' => 'Other names'],
        ['key' => 'gender', 'label' => 'Gender', 'type' => 'select', 'options' => ['MALE' => 'Male', 'FEMALE' => 'Female', 'OTHER' => 'Other']],
        ['key' => 'date_of_birth', 'label' => 'Date of birth', 'hint' => 'Use DD/MM/YYYY or YYYY-MM-DD.'],
        ['key' => 'nationality', 'label' => 'Nationality'],
        ['key' => 'national_id', 'label' => 'National ID'],
        ['key' => 'phone', 'label' => 'Phone number'],
        ['key' => 'email', 'label' => 'Email address'],
        ['key' => 'residential_address', 'label' => 'Residential address', 'type' => 'textarea'],
        ['key' => 'emergency_contact_name', 'label' => 'Emergency contact name'],
        ['key' => 'emergency_contact_phone', 'label' => 'Emergency contact phone'],
        ['key' => 'emergency_contact_relationship', 'label' => 'Relationship'],
        ['key' => 'department_name', 'label' => 'Department', 'hint' => 'Enter the name of an existing department.'],
        ['key' => 'position_name', 'label' => 'Position', 'hint' => 'Enter a position name; missing positions are created in the selected department.'],
        ['key' => 'job_grade_name', 'label' => 'Job grade', 'type' => 'select', 'options' => array_column($grades, 'name', 'name'), 'hint' => 'Choose an existing configured job grade. Basic salary must be within its configured band.'],
        ['key' => 'employment_date', 'label' => 'Employment date', 'hint' => 'Use DD/MM/YYYY or YYYY-MM-DD.'],
        ['key' => 'contract_type', 'label' => 'Employment type', 'type' => 'select', 'options' => [
            'PERMANENT' => 'Permanent', 'CONTRACT' => 'Contract', 'PROBATION' => 'Probation',
            'INTERN' => 'Intern', 'CONSULTANT' => 'Consultant',
        ]],
        ['key' => 'contract_start_date', 'label' => 'Contract start date', 'hint' => 'Optional. Use DD/MM/YYYY or YYYY-MM-DD.'],
        ['key' => 'contract_end_date', 'label' => 'Contract end date', 'hint' => 'Optional. Use DD/MM/YYYY or YYYY-MM-DD.'],
        ['key' => 'employment_status', 'label' => 'Employment status', 'type' => 'select', 'options' => [
            'ACTIVE' => 'Active', 'PROBATION' => 'Probation', 'ON LEAVE' => 'On leave',
            'SUSPENDED' => 'Suspended', 'RESIGNED' => 'Resigned', 'TERMINATED' => 'Terminated', 'RETIRED' => 'Retired',
        ]],
        ['key' => 'basic_salary', 'label' => 'Basic salary'],
        ['key' => 'bank_name', 'label' => 'Bank name'],
        ['key' => 'bank_account_name', 'label' => 'Bank account name'],
        ['key' => 'bank_account_number', 'label' => 'Bank account number'],
    ];
    ?>
    <div class="card">
        <div class="card-header"><div class="card-title">Edit row <?= (int) $editingLine ?> — <?= e($preview['file_name']) ?></div></div>
        <div class="card-body">
            <div class="flash flash-info" style="margin-bottom:16px;">
                Changes are saved to this preview only. The row will be revalidated; no employee data is written until you confirm the import.
            </div>
            <?php if (!empty($editingPreviewRow['_errors'])): ?>
                <div class="flash flash-warning" style="margin-bottom:16px;">
                    <strong>Current validation issues:</strong>
                    <ul style="margin:8px 0 0;padding-left:20px;">
                        <?php foreach ($editingPreviewRow['_errors'] as $error): ?><li><?= e($error) ?></li><?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>
            <form method="post" action="<?= e(app_url('/employees/bulk-import.php?action=update_row')) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="line" value="<?= (int) $editingLine ?>">
                <div class="row">
                    <?php foreach ($editorFields as $field):
                        $key = $field['key'];
                        $value = (string) ($editValues[$key] ?? '');
                        $inputId = 'import_edit_' . $key;
                    ?>
                        <div class="col-md-6 form-group">
                            <label for="<?= e($inputId) ?>"><?= e($field['label']) ?></label>
                            <?php if (($field['type'] ?? '') === 'textarea'): ?>
                                <textarea class="form-control" id="<?= e($inputId) ?>" name="fields[<?= e($key) ?>]" rows="2"><?= e($value) ?></textarea>
                            <?php elseif (($field['type'] ?? '') === 'select'): ?>
                                <select class="form-control" id="<?= e($inputId) ?>" name="fields[<?= e($key) ?>]">
                                    <option value="">Select <?= e(strtolower($field['label'])) ?></option>
                                    <?php if ($value !== '' && !array_key_exists($value, $field['options'])): ?>
                                        <option value="<?= e($value) ?>" selected>Current value: <?= e($value) ?></option>
                                    <?php endif; ?>
                                    <?php foreach ($field['options'] as $optionValue => $optionLabel): ?>
                                        <option value="<?= e($optionValue) ?>" <?= $value === $optionValue ? 'selected' : '' ?>><?= e($optionLabel) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            <?php else: ?>
                                <input class="form-control" id="<?= e($inputId) ?>" type="text" name="fields[<?= e($key) ?>]" value="<?= e($value) ?>">
                            <?php endif; ?>
                            <?php if (!empty($field['hint'])): ?><div class="hint"><?= e($field['hint']) ?></div><?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
                <button type="submit" class="btn btn-primary">Save Changes &amp; Revalidate</button>
                <a href="<?= e(app_url('/employees/bulk-import.php?action=preview')) ?>" class="btn btn-secondary">Cancel</a>
            </form>
        </div>
    </div>
<?php elseif ($action === 'preview' && $preview): ?>
    <div class="card">
        <div class="card-header">
            <div class="card-title">Preview: <?= e($preview['file_name']) ?></div>
            <form method="get" action="<?= e(app_url('/employees/bulk-import.php')) ?>" style="display:inline;">
                <button type="submit" class="btn btn-secondary btn-sm">Cancel &amp; Re-upload</button>
            </form>
        </div>
        <div class="card-body">
            <?php if (!empty($_SESSION['bulk_import_reupload_warning'])): ?>
                <div class="flash flash-warning" style="margin-bottom:16px;">
                    <?= e($_SESSION['bulk_import_reupload_warning']) ?>
                </div>
            <?php endif; ?>
            <div class="flash flash-info" style="margin-bottom:16px;">
                This import will only create new employee records. Edit any row to correct its values; changes are revalidated and stay in the preview until you confirm.
            </div>
            <?php if ($maxPreviewLine >= 2): ?>
                <form method="get" action="<?= e(app_url('/employees/bulk-import.php')) ?>" class="d-flex flex-wrap align-items-end gap-2" style="margin-bottom:16px;">
                    <input type="hidden" name="action" value="edit_row">
                    <div class="form-group" style="margin-bottom:0;">
                        <label for="import_edit_line">Edit a row by file line number</label>
                        <input class="form-control" id="import_edit_line" type="number" name="line" min="2" max="<?= $maxPreviewLine ?>" required>
                    </div>
                    <button type="submit" class="btn btn-outline-primary">Open Row Editor</button>
                </form>
            <?php endif; ?>
            <div class="stat-grid" style="margin-bottom: 16px;">
                <div class="stat-card">
                    <div class="stat-icon blue">∑</div>
                    <div class="stat-info">
                        <div class="stat-label">Total Rows</div>
                        <div class="stat-value"><?= num($preview['total_rows']) ?></div>
                    </div>
                </div>
                <div class="stat-card">
                    <div class="stat-icon green">✓</div>
                    <div class="stat-info">
                        <div class="stat-label">Valid Rows</div>
                        <div class="stat-value"><?= num(count($preview['valid_rows'])) ?></div>
                    </div>
                </div>
                <div class="stat-card">
                    <div class="stat-icon red">×</div>
                    <div class="stat-info">
                        <div class="stat-label">Invalid Rows</div>
                        <div class="stat-value"><?= num(count($preview['invalid_rows'])) ?></div>
                    </div>
                </div>
            </div>

            <?php if (!empty($preview['invalid_rows'])): ?>
                <h3 style="margin-bottom: 8px; color: var(--danger);">Errors Found (<?= count($preview['invalid_rows']) ?> rows)</h3>
                <div class="table-wrap" style="margin-bottom: 20px;">
                    <table class="data-table">
                        <thead><tr><th>Line</th><th>Employee #</th><th>Name</th><th>Errors</th><th>Action</th></tr></thead>
                        <tbody>
                            <?php foreach ($preview['invalid_rows'] as $row): ?>
                                <tr>
                                    <td><?= (int)$row['_line_no'] ?></td>
                                    <td class="mono"><?= e($row['employee_number']) ?></td>
                                    <td><?= e(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? '')) ?></td>
                                    <td class="text-danger text-sm"><?= e(implode(' • ', $row['_errors'])) ?></td>
                                    <td><a class="btn btn-outline-primary btn-sm" href="<?= e(app_url('/employees/bulk-import.php?action=edit_row&line=' . (int) $row['_line_no'])) ?>">Edit row <?= (int) $row['_line_no'] ?></a></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="flash flash-warning" style="margin-bottom: 16px;">
                    Invalid rows are <strong>excluded until corrected</strong>. Edit a row here and save to run validation again, or download the report for reference.
                    <a class="btn btn-secondary btn-sm" href="<?= e(app_url('/employees/bulk-import.php?action=download_errors')) ?>">Download error report</a>
                </div>
            <?php endif; ?>

            <?php if (!empty($preview['valid_rows'])): ?>
                <h3 style="margin-bottom: 8px; color: var(--success);">Valid Rows Ready to Import (<?= count($preview['valid_rows']) ?>)</h3>
                <div class="table-wrap" style="margin-bottom: 20px;">
                    <table class="data-table">
                        <thead><tr><th>Line</th><th>Emp #</th><th>Name</th><th>Dept</th><th>Position</th><th>Job Grade</th><th>Status</th><th>Basic Salary</th><th>Action</th></tr></thead>
                        <tbody>
                            <?php foreach (array_slice($preview['valid_rows'], 0, 50) as $row): ?>
                                <tr>
                                    <td><?= (int)$row['_line_no'] ?></td>
                                    <td class="mono"><?= e($row['employee_number']) ?></td>
                                    <td><?= e($row['first_name'] . ' ' . $row['last_name']) ?></td>
                                    <td>
                                        <?= e($row['department_name'] ?? $row['department_code'] ?? '—') ?>
                                        <?= !empty($row['_department_needs_create']) ? '<span class="text-muted">(new on confirm)</span>' : '' ?>
                                    </td>
                                    <td>
                                        <?= e($row['position_name'] ?? $row['position_code'] ?? '—') ?>
                                        <?= !empty($row['_position_needs_create']) ? '<span class="text-muted">(new on confirm)</span>' : '' ?>
                                    </td>
                                    <td><?= e($row['job_grade_name'] ?? '—') ?></td>
                                    <td><?= e(humanize_enum($row['employment_status'] ?? 'ACTIVE')) ?></td>
                                    <td class="strong"><?= e(bulk_salary_display($row['basic_salary'])) ?></td>
                                    <td><a class="btn btn-outline-primary btn-sm" href="<?= e(app_url('/employees/bulk-import.php?action=edit_row&line=' . (int) $row['_line_no'])) ?>">Edit row <?= (int) $row['_line_no'] ?></a></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    <?php if (count($preview['valid_rows']) > 50): ?>
                        <div class="pagination"><div>Showing first 50 of <?= count($preview['valid_rows']) ?> valid rows.</div></div>
                    <?php endif; ?>
                </div>
                <form method="post" action="<?= e(app_url('/employees/bulk-import.php?action=confirm')) ?>" style="display:inline;">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-success btn-lg">Confirm Import (<?= count($preview['valid_rows']) ?> employees)</button>
                    <a href="<?= e(app_url('/employees/bulk-import.php')) ?>" class="btn btn-secondary">Cancel</a>
                </form>
            <?php else: ?>
                <div class="flash flash-error">No valid rows to import. Edit a row above and save changes to revalidate it.</div>
            <?php endif; ?>
        </div>
    </div>
<?php else: ?>
    <div class="card">
        <div class="card-header"><div class="card-title">Step 1: Download Template</div></div>
        <div class="card-body">
            <p style="margin-bottom: 12px;">Download an Excel or CSV template, fill it with employee information, then upload it below. Use department and position names, not database identifiers. New valid departments and positions are created on confirmation.</p>
            <a href="<?= e(app_url('/employees/bulk-import.php?action=download_template&format=xlsx')) ?>" class="btn btn-primary">Download Excel Template</a>
            <a href="<?= e(app_url('/employees/bulk-import.php?action=download_template&format=csv')) ?>" class="btn btn-outline-primary">Download CSV Template</a>
            <a href="<?= e(app_url('/employees/bulk-import.php?action=download_grade_bands')) ?>" class="btn btn-outline-secondary">Download Salary Bands (CSV)</a>
            <p class="form-text mt-2">Excel shows configured salary bands beside the employee columns and on the Job Grade Salary Bands worksheet, with grade and salary validation. The CSV salary-band download lists the same current configured ranges.</p>
            <?php if ($grades): ?>
                <div class="table-wrap mt-3">
                    <table class="data-table">
                        <thead><tr><th>Job Grade</th><th>Minimum Basic Salary</th><th>Maximum Basic Salary</th></tr></thead>
                        <tbody><?php foreach ($grades as $grade): ?>
                            <tr><td><?= e($grade['name']) ?></td><td><?= e(bulk_salary_display($grade['min_salary'])) ?></td><td><?= e(bulk_salary_display($grade['max_salary'])) ?></td></tr>
                        <?php endforeach; ?></tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="card">
        <div class="card-header"><div class="card-title">Step 2: Upload Completed File</div></div>
        <div class="card-body">
            <form method="post" action="<?= e(app_url('/employees/bulk-import.php?action=upload')) ?>" enctype="multipart/form-data">
                <?= csrf_field() ?>
                <div class="form-group">
                    <label>Choose Excel or CSV file</label>
                    <input type="file" name="import_file" accept=".csv,.xlsx,.xls,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required>
                    <div class="hint">Maximum file size: <?= ini_get('upload_max_filesize') ?>. CSV, XLSX and XLS are supported.</div>
                </div>
                <button type="submit" class="btn btn-primary">Upload &amp; Preview</button>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-header"><div class="card-title">Validation Rules</div></div>
        <div class="card-body">
            <ul style="line-height: 1.8; padding-left: 20px;">
                <li><strong>Duplicate employee numbers</strong> are detected (both within the file and against existing records).</li>
                <li><strong>Duplicate National IDs</strong> are detected (both within the file and against existing records).</li>
                <li><strong>Duplicate phone numbers and email addresses</strong> are detected before saving.</li>
                <li>Enter a valid <strong>department name</strong> and position name. Missing departments and positions are created on confirmation; database codes are optional.</li>
                <li>Select the configured <strong>job grade</strong>. Basic salary must be within that grade's displayed minimum and maximum.</li>
                <li><strong>Required fields:</strong> employee first name, last name, gender, department, position, employment date and basic salary.</li>
                <li><strong>Job grade is required</strong> and must match a configured grade. Out-of-band salaries are rejected; there is no exception override in this workflow.</li>
                <li><strong>Dates</strong> may use DD/MM/YYYY or YYYY-MM-DD.</li>
                <li><strong>Employee number</strong> may be left blank — the system generates it automatically.</li>
                <li>Invalid rows are <strong>highlighted</strong> in the preview and skipped during import.</li>
            </ul>
        </div>
    </div>

    <div class="card">
        <div class="card-header"><div class="card-title">Recent Imports</div></div>
        <div class="card-body no-pad">
            <?php
            $recentImports = db_fetch_all(
                "SELECT bil.*, u.name AS uploaded_by
                 FROM bulk_import_logs bil LEFT JOIN users u ON u.id = bil.uploaded_by_user_id
                 WHERE bil.import_type = 'EMPLOYEE'
                 ORDER BY bil.created_at DESC LIMIT 5"
            );
            if (empty($recentImports)):
                empty_state('No imports yet', 'Your import history will appear here.', '⇪');
            else:
            ?>
                <table class="data-table">
                    <thead><tr><th>Date</th><th>File</th><th>Total</th><th>Success</th><th>Failed</th><th>By</th></tr></thead>
                    <tbody>
                        <?php foreach ($recentImports as $imp): ?>
                            <tr>
                                <td><?= e(fmt_date($imp['created_at'], true)) ?></td>
                                <td><?= e($imp['file_name']) ?></td>
                                <td><?= (int)$imp['total_rows'] ?></td>
                                <td class="text-success strong"><?= (int)$imp['successful_rows'] ?></td>
                                <td class="<?= (int)$imp['failed_rows'] > 0 ? 'text-danger strong' : '' ?>"><?= (int)$imp['failed_rows'] ?></td>
                                <td class="text-muted"><?= e($imp['uploaded_by']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<?php layout_footer(); ?>
