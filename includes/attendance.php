<?php
/**
 * Attendance helpers for validation, Excel templates, imports and exports.
 *
 * Procedural PHP. The application database helpers remain the single source
 * of database access.
 */

require_once __DIR__ . '/../vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

function attendance_statuses(): array
{
    return ['PRESENT', 'ABSENT', 'LATE', 'HALF_DAY', 'ON_LEAVE', 'HOLIDAY', 'OVERTIME'];
}

function attendance_shifts(): array
{
    return ['DEFAULT', 'DAY', 'NIGHT'];
}

function attendance_normalize_header(string $header): string
{
    $header = strtolower(trim($header));
    $header = preg_replace('/[^a-z0-9]+/', '_', $header) ?? '';
    return trim($header, '_');
}

function attendance_header_key(string $header): string
{
    return match (attendance_normalize_header($header)) {
        'employee_id', 'employee_number', 'employee_code', 'employee_code_no',
        'employee_no', 'emp_id', 'emp_code' => 'employee_id',
        'employee_name', 'name' => 'employee_name',
        'department', 'department_name' => 'department',
        'date', 'attendance_date' => 'attendance_date',
        'check_in', 'checkin', 'time_in' => 'check_in',
        'check_out', 'checkout', 'time_out' => 'check_out',
        'shift' => 'shift',
        'status', 'attendance_status' => 'status',
        'remarks', 'remark', 'notes' => 'remarks',
        'branch', 'work_location' => 'branch',
        'late_minutes' => 'late_minutes',
        'overtime_minutes' => 'overtime_minutes',
        default => attendance_normalize_header($header),
    };
}

function attendance_parse_date(mixed $value): ?string
{
    if ($value instanceof DateTimeInterface) {
        return $value->format('Y-m-d');
    }
    if (is_numeric($value)) {
        try {
            return \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject((float) $value)
                ->format('Y-m-d');
        } catch (Throwable) {
            return null;
        }
    }
    $text = trim((string) $value);
    if ($text === '') return null;
    foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'm/d/Y'] as $format) {
        $date = DateTimeImmutable::createFromFormat('!' . $format, $text);
        $errors = DateTimeImmutable::getLastErrors();
        if ($date && (!$errors || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
            return $date->format('Y-m-d');
        }
    }
    return null;
}

function attendance_parse_time(mixed $value): ?string
{
    if ($value instanceof DateTimeInterface) {
        return $value->format('H:i:s');
    }
    if (is_numeric($value)) {
        $seconds = (int) round(((float) $value) * 86400);
        if ($seconds < 0 || $seconds >= 86400) return null;
        return gmdate('H:i:s', $seconds);
    }
    $text = trim((string) $value);
    if ($text === '') return null;
    if (preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $text, $match)) {
        $hour = (int) $match[1];
        $minute = (int) $match[2];
        $second = (int) ($match[3] ?? 0);
        if ($hour > 23 || $minute > 59 || $second > 59) return null;
        return sprintf('%02d:%02d:%02d', $hour, $minute, $second);
    }
    return null;
}

function attendance_excel_safe_text(mixed $value): string
{
    $text = (string) ($value ?? '');
    if ($text !== '' && str_contains("=+-@", $text[0])) {
        return "'" . $text;
    }
    return $text;
}

function attendance_employee_map(): array
{
    $rows = db_fetch_all(
        "SELECT e.id, e.employee_number, e.first_name, e.last_name, e.other_names,
        e.employment_status, e.employment_date, e.department_id,
        d.name AS department_name
         FROM employees e
         LEFT JOIN departments d ON d.id = e.department_id
         ORDER BY e.employee_number"
    );
    $map = [];
    foreach ($rows as $row) {
        $key = strtoupper(trim((string) $row['employee_number']));
        $map[$key] = $row;
    }
    return $map;
}

function attendance_existing_key_map(?string $startDate = null, ?string $endDate = null): array
{
    $sql = "SELECT employee_id, attendance_date, shift FROM attendance_records";
    $params = [];
    if ($startDate !== null && $endDate !== null) {
        $sql .= " WHERE attendance_date BETWEEN ? AND ?";
        $params = [$startDate, $endDate];
    }
    $map = [];
    foreach (db_fetch_all($sql, $params) as $row) {
        $map[(int) $row['employee_id'] . '|' . $row['attendance_date'] . '|' . strtoupper($row['shift'])] = true;
    }
    return $map;
}

function attendance_validate_row(
    array $row,
    array $employeeMap,
    array $existingKeys,
    array &$seenKeys
): array {
    $errors = [];
    $employeeNumber = strtoupper(trim((string) ($row['employee_id'] ?? '')));
    $employee = $employeeMap[$employeeNumber] ?? null;
    $employeeId = $employee ? (int) $employee['id'] : null;

    if ($employeeNumber === '') {
        $errors[] = 'Employee Code is required.';
    } elseif (!$employee) {
        $errors[] = 'Employee Code was not found.';
    } elseif (!in_array($employee['employment_status'], ['ACTIVE', 'PROBATION', 'ON_LEAVE'], true)) {
        $errors[] = 'Employee is not eligible for attendance recording.';
    }

    $date = attendance_parse_date($row['attendance_date'] ?? null);
    if ($date === null) {
        $errors[] = 'Attendance date is invalid.';
    } elseif ($employee && !empty($employee['employment_date']) && $date < $employee['employment_date']) {
        $errors[] = 'Attendance date is before the employee employment date.';
    }

    $status = strtoupper(trim((string) ($row['status'] ?? '')));
    if (!in_array($status, attendance_statuses(), true)) {
        $errors[] = 'Attendance status is invalid.';
    }

    $shift = strtoupper(trim((string) ($row['shift'] ?? 'DEFAULT')));
    if ($shift === '') $shift = 'DEFAULT';
    if (!in_array($shift, attendance_shifts(), true)) {
        $errors[] = 'Shift is invalid.';
    }

    $checkIn = attendance_parse_time($row['check_in'] ?? null);
    $checkOut = attendance_parse_time($row['check_out'] ?? null);
    if (($row['check_in'] ?? '') !== '' && $checkIn === null) {
        $errors[] = 'Check-in time is invalid.';
    }
    if (($row['check_out'] ?? '') !== '' && $checkOut === null) {
        $errors[] = 'Check-out time is invalid.';
    }

    $requiresTimes = in_array($status, ['PRESENT', 'LATE', 'HALF_DAY', 'OVERTIME'], true);
    if ($requiresTimes && $checkIn === null) $errors[] = 'Check-in is required for this status.';
    if ($requiresTimes && $checkOut === null) $errors[] = 'Check-out is required for this status.';
    if ($checkIn !== null && $checkOut !== null && $checkOut < $checkIn && $shift !== 'NIGHT') {
        $errors[] = 'Check-out cannot be earlier than check-in unless Shift is NIGHT.';
    }

    $name = trim((string) ($row['employee_name'] ?? ''));
    if ($employee && $name !== '') {
        $expected = trim($employee['first_name'] . ' ' . $employee['last_name'] . ' ' . ($employee['other_names'] ?? ''));
        $normalizedExpected = preg_replace('/\s+/', ' ', strtolower($expected)) ?? '';
        $normalizedProvided = preg_replace('/\s+/', ' ', strtolower($name)) ?? '';
        if ($normalizedExpected !== $normalizedProvided) {
            $errors[] = 'Employee name does not match the system employee record.';
        }
    }

    $department = trim((string) ($row['department'] ?? ''));
    if ($employee && $department !== '') {
        $expectedDepartment = trim((string) ($employee['department_name'] ?? ''));
        if (strcasecmp($department, $expectedDepartment) !== 0) {
            $errors[] = 'Department does not match the system employee record.';
        }
    }

    $parseMinutes = static function (mixed $value, string $label) use (&$errors): int {
        if ($value === null) return 0;
        if (!is_scalar($value)) {
            $errors[] = "$label must be a non-negative whole number.";
            return 0;
        }
        $text = trim((string) $value);
        if ($text === '') return 0;
        if (!is_numeric($text) || (float) $text < 0 || floor((float) $text) !== (float) $text) {
            $errors[] = "$label must be a non-negative whole number.";
            return 0;
        }
        return (int) $text;
    };
    $lateMinutes = $parseMinutes($row['late_minutes'] ?? 0, 'Late minutes');
    $overtimeMinutes = $parseMinutes($row['overtime_minutes'] ?? 0, 'Overtime minutes');
    $remarks = trim((string) ($row['remarks'] ?? ''));
    $branch = trim((string) ($row['branch'] ?? ''));
    if (strlen($remarks) > 255) $errors[] = 'Remarks cannot exceed 255 characters.';
    if (strlen($branch) > 120) $errors[] = 'Branch cannot exceed 120 characters.';

    $isDuplicate = false;
    if ($employeeId && $date) {
        $key = $employeeId . '|' . $date . '|' . $shift;
        if (isset($existingKeys[$key]) || isset($seenKeys[$key])) {
            $isDuplicate = true;
            $errors[] = 'An attendance record already exists for this employee, date and shift.';
        }
        $seenKeys[$key] = true;
    }

    return [
        'employee_id' => $employeeId,
        'employee_number' => $employeeNumber,
        'attendance_date' => $date,
        'shift' => $shift,
        'check_in' => $checkIn,
        'check_out' => $checkOut,
        'status' => $status,
        'remarks' => $remarks,
        'department_name' => $department,
        'branch' => $branch,
        'late_minutes' => max(0, $lateMinutes),
        'overtime_minutes' => max(0, $overtimeMinutes),
        'errors' => $errors,
        'is_valid' => empty($errors),
        'is_duplicate' => $isDuplicate,
    ];
}

/**
 * Record one attendance form submission for a validated employee selection.
 *
 * @return array{recorded:array,skipped:array,failed:array}
 */
function attendance_record_bulk(
    array $employeeIds,
    array $specificEmployeeIds,
    array $departmentIds,
    bool $allEmployees,
    array $attendance,
    int $userId
): array {
    $result = ['recorded' => [], 'skipped' => [], 'failed' => []];
    $failSelection = static function (string $selection, string $reason) use (&$result): void {
        $result['failed'][] = [
            'employee_number' => '',
            'employee_name' => $selection,
            'reason' => $reason,
        ];
    };
    $normalizeIds = static function (array $values, string $label) use ($failSelection): array {
        $ids = [];
        foreach ($values as $value) {
            $text = is_scalar($value) ? trim((string) $value) : '';
            if ($text === '' || !ctype_digit($text) || (int) $text < 1) {
                $failSelection($label, 'Invalid selection identifier.');
                continue;
            }
            $ids[] = (int) $text;
        }
        return array_values(array_unique($ids));
    };

    $selectedIds = $normalizeIds($employeeIds, 'Employee selection');
    $specificIds = array_fill_keys($normalizeIds($specificEmployeeIds, 'Specific employee selection'), true);
    $requestedDepartmentIds = $normalizeIds($departmentIds, 'Department selection');
    $activeDepartments = array_fill_keys(
        array_map(
            static fn(array $department): int => (int) $department['id'],
            db_fetch_all('SELECT id FROM departments WHERE is_active = 1')
        ),
        true
    );
    $validDepartmentIds = [];
    foreach ($requestedDepartmentIds as $departmentId) {
        if (!isset($activeDepartments[$departmentId])) {
            $failSelection('Department #' . $departmentId, 'Department is no longer active or does not exist.');
            continue;
        }
        $validDepartmentIds[$departmentId] = true;
    }

    $employeeById = [];
    foreach (attendance_employee_map() as $employee) {
        $employeeById[(int) $employee['id']] = $employee;
    }

    $candidates = [];
    foreach ($selectedIds as $employeeId) {
        $employee = $employeeById[$employeeId] ?? null;
        if (!$employee) {
            $failSelection('Employee #' . $employeeId, 'Employee does not exist.');
            continue;
        }
        if (!in_array($employee['employment_status'], ['ACTIVE', 'PROBATION', 'ON_LEAVE'], true)) {
            $failSelection(
                trim($employee['first_name'] . ' ' . $employee['last_name']),
                'Employee is not eligible for attendance recording.'
            );
            continue;
        }
        $inSelectedDepartment = !empty($employee['department_id'])
            && isset($validDepartmentIds[(int) $employee['department_id']]);
        if (!$allEmployees && !$inSelectedDepartment && !isset($specificIds[$employeeId])) {
            $failSelection(
                trim($employee['first_name'] . ' ' . $employee['last_name']),
                'Employee is not in a selected department; select the employee individually.'
            );
            continue;
        }
        $candidates[$employeeId] = $employee;
    }

    if (!$candidates) {
        if (!$result['failed'] && !$result['skipped']) {
            $failSelection('Employee selection', 'Select one or more eligible employees.');
        }
        return $result;
    }
    ksort($candidates, SORT_NUMERIC);
    $selectedDepartmentIds = array_keys($validDepartmentIds);

    $recordSelectedEmployees = function () use (
        $candidates,
        $attendance,
        $userId,
        $result,
        $selectedDepartmentIds,
        $specificIds,
        $allEmployees
    ): array {
        $validDepartmentIds = [];
        if ($selectedDepartmentIds) {
            $departmentPlaceholders = implode(',', array_fill(0, count($selectedDepartmentIds), '?'));
            $lockedDepartments = db_fetch_all(
                "SELECT id FROM departments
                 WHERE id IN ($departmentPlaceholders) AND is_active = 1
                 ORDER BY id FOR UPDATE",
                $selectedDepartmentIds
            );
            foreach ($lockedDepartments as $department) {
                $validDepartmentIds[(int) $department['id']] = true;
            }
            foreach ($selectedDepartmentIds as $departmentId) {
                if (!isset($validDepartmentIds[$departmentId])) {
                    $result['failed'][] = [
                        'employee_number' => '',
                        'employee_name' => 'Department #' . $departmentId,
                        'reason' => 'Department became inactive before attendance was saved.',
                    ];
                }
            }
        }

        $ids = array_keys($candidates);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        db_fetch_all(
            "SELECT id FROM employees WHERE id IN ($placeholders) ORDER BY id FOR UPDATE",
            $ids
        );
        $freshEmployees = [];
        $freshEmployeeMap = [];
        foreach (attendance_employee_map() as $employee) {
            $freshEmployees[(int) $employee['id']] = $employee;
            $freshEmployeeMap[strtoupper(trim((string) $employee['employee_number']))] = $employee;
        }
        $seenKeys = [];

        foreach ($candidates as $employeeId => $previousEmployee) {
            $employee = $freshEmployees[$employeeId] ?? null;
            $employeeName = $employee
                ? trim($employee['first_name'] . ' ' . $employee['last_name'] . ' ' . ($employee['other_names'] ?? ''))
                : trim($previousEmployee['first_name'] . ' ' . $previousEmployee['last_name']);
            $employeeNumber = $employee['employee_number'] ?? $previousEmployee['employee_number'];
            if (!$employee || !in_array($employee['employment_status'], ['ACTIVE', 'PROBATION', 'ON_LEAVE'], true)) {
                $result['failed'][] = [
                    'employee_number' => $employeeNumber,
                    'employee_name' => $employeeName,
                    'reason' => 'Employee is no longer eligible for attendance recording.',
                ];
                continue;
            }
            $inSelectedDepartment = !empty($employee['department_id'])
                && isset($validDepartmentIds[(int) $employee['department_id']]);
            if (!$allEmployees && !$inSelectedDepartment && !isset($specificIds[$employeeId])) {
                $result['failed'][] = [
                    'employee_number' => $employeeNumber,
                    'employee_name' => $employeeName,
                    'reason' => 'Employee department changed; select the employee individually or update the department selection.',
                ];
                continue;
            }

            $row = $attendance;
            $row['employee_id'] = $employeeNumber;
            $validated = attendance_validate_row($row, $freshEmployeeMap, [], $seenKeys);
            if (!$validated['is_valid']) {
                $result['failed'][] = [
                    'employee_number' => $employeeNumber,
                    'employee_name' => $employeeName,
                    'reason' => implode(' ', $validated['errors']),
                ];
                continue;
            }

            $existingForDate = db_fetch_scalar(
                'SELECT id FROM attendance_records
                 WHERE employee_id = ? AND attendance_date = ?
                 LIMIT 1 FOR UPDATE',
                [$employeeId, $validated['attendance_date']]
            );
            if ($existingForDate !== null) {
                $result['skipped'][] = [
                    'employee_number' => $employeeNumber,
                    'employee_name' => $employeeName,
                    'reason' => 'Attendance already exists for this employee and date.',
                ];
                continue;
            }

            try {
                $recordId = db_insert(
                    "INSERT INTO attendance_records
                     (employee_id, attendance_date, shift, check_in, check_out, status,
                      late_minutes, overtime_minutes, branch, remarks, source, created_by_user_id)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'MANUAL', ?)",
                    [
                        $employeeId,
                        $validated['attendance_date'],
                        $validated['shift'],
                        $validated['check_in'],
                        $validated['check_out'],
                        $validated['status'],
                        $validated['late_minutes'],
                        $validated['overtime_minutes'],
                        $validated['branch'],
                        $validated['remarks'],
                        $userId,
                    ]
                );
            } catch (PDOException $exception) {
                $sqlState = $exception->errorInfo[0] ?? (string) $exception->getCode();
                $driverCode = (int) ($exception->errorInfo[1] ?? 0);
                if ($sqlState === '23000' && $driverCode === 1062) {
                    $result['skipped'][] = [
                        'employee_number' => $employeeNumber,
                        'employee_name' => $employeeName,
                        'reason' => 'A concurrent attendance record already exists for this employee and date.',
                    ];
                    continue;
                }
                error_log('Bulk attendance insert failed for employee ' . $employeeNumber . ': ' . $exception->getMessage());
                $result['failed'][] = [
                    'employee_number' => $employeeNumber,
                    'employee_name' => $employeeName,
                    'reason' => 'The database could not save this attendance record.',
                ];
                continue;
            }

            log_audit(
                'CREATE',
                'attendance_record',
                (string) $recordId,
                'Bulk manual attendance record created',
                [
                    'employee_id' => $employeeId,
                    'date' => $validated['attendance_date'],
                    'shift' => $validated['shift'],
                    'status' => $validated['status'],
                ]
            );
            $result['recorded'][] = [
                'employee_number' => $employeeNumber,
                'employee_name' => $employeeName,
                'reason' => 'Attendance recorded.',
            ];
        }

        return $result;
    };

    return db()->inTransaction()
        ? $recordSelectedEmployees()
        : db_transaction($recordSelectedEmployees);
}

function attendance_read_xlsx(string $path): array
{
    $reader = IOFactory::createReader('Xlsx');
    $reader->setReadDataOnly(true);
    $spreadsheet = $reader->load($path);
    $sheet = $spreadsheet->getActiveSheet();
    $matrix = $sheet->toArray(null, true, true, false);
    $spreadsheet->disconnectWorksheets();

    $headerRow = null;
    $headers = [];
    foreach ($matrix as $index => $row) {
        $keys = array_map('attendance_header_key', array_map('strval', $row));
        if (in_array('employee_id', $keys, true) && in_array('attendance_date', $keys, true)
            && in_array('status', $keys, true)) {
            $headerRow = $index;
            $headers = $keys;
            break;
        }
    }
    if ($headerRow === null) {
        throw new RuntimeException('The Excel file does not contain the required attendance header row.');
    }

    $rows = [];
    foreach ($matrix as $index => $row) {
        if ($index <= $headerRow) continue;
        if (count(array_filter($row, static fn($value) => trim((string) $value) !== '')) === 0) continue;
        $mapped = [];
        foreach ($headers as $column => $key) {
            $mapped[$key] = $row[$column] ?? '';
        }
        $mapped['_line_no'] = $index + 1;
        $rows[] = $mapped;
    }
    if (!$rows) throw new RuntimeException('The Excel attendance sheet contains no data rows.');
    return ['headers' => $headers, 'rows' => $rows];
}

function attendance_save_upload(array $file): array
{
    if (!isset($file['tmp_name'], $file['name']) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Please choose a valid Excel file to upload.');
    }
    if (($file['size'] ?? 0) > 10 * 1024 * 1024) {
        throw new RuntimeException('The Excel file exceeds the 10 MB upload limit.');
    }
    $extension = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
    if ($extension !== 'xlsx') {
        throw new RuntimeException('Only .xlsx Excel files are accepted.');
    }
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = $finfo ? finfo_file($finfo, $file['tmp_name']) : false;
    if ($finfo) finfo_close($finfo);
    $allowedMimes = [
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/zip',
    ];
    if (!in_array($mime, $allowedMimes, true)) {
        throw new RuntimeException('The uploaded file is not a valid Excel workbook.');
    }

    $directory = ROOT_PATH . '/storage/uploads/attendance-imports';
    if (!is_dir($directory) && !mkdir($directory, 0750, true)) {
        throw new RuntimeException('Unable to prepare the secure upload directory.');
    }
    $storedName = 'attendance_' . date('Ymd_His') . '_' . bin2hex(random_bytes(8)) . '.xlsx';
    $destination = $directory . '/' . $storedName;
    if (!move_uploaded_file($file['tmp_name'], $destination)) {
        throw new RuntimeException('The uploaded file could not be stored safely.');
    }
    $hash = hash_file('sha256', $destination);
    if (!$hash) {
        @unlink($destination);
        throw new RuntimeException('The uploaded file could not be hashed.');
    }
    return [
        'stored_name' => $storedName,
        'path' => $destination,
        'hash' => $hash,
        'original_name' => basename((string) $file['name']),
    ];
}

function attendance_store_preview(
    array $upload,
    string $templateType,
    ?int $departmentId,
    ?string $periodStart,
    ?string $periodEnd,
    int $userId
): int {
    $parsed = attendance_read_xlsx($upload['path']);
    $employeeMap = attendance_employee_map();
    $existingKeys = attendance_existing_key_map($periodStart, $periodEnd);
    $seenKeys = [];
    $validated = [];

    foreach ($parsed['rows'] as $row) {
        $validated[] = attendance_validate_row($row, $employeeMap, $existingKeys, $seenKeys);
    }

    $validRows = count(array_filter($validated, fn($row) => $row['is_valid']));
    $duplicateRows = count(array_filter($validated, fn($row) => $row['is_duplicate']));
    $invalidRows = count($validated) - $validRows - $duplicateRows;

    return db_transaction(function () use (
        $upload,
        $templateType,
        $departmentId,
        $periodStart,
        $periodEnd,
        $userId,
        $parsed,
        $validated,
        $validRows,
        $duplicateRows,
        $invalidRows
    ): int {
        $importId = db_insert(
            "INSERT INTO attendance_imports
             (original_file_name, stored_file_name, file_hash, template_type, department_id,
              period_start, period_end, total_rows, valid_rows, invalid_rows, duplicate_rows,
              status, uploaded_by_user_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'PREVIEW', ?)",
            [
                $upload['original_name'], $upload['stored_name'], $upload['hash'], $templateType,
                $departmentId, $periodStart, $periodEnd, count($validated), $validRows,
                $invalidRows, $duplicateRows, $userId,
            ]
        );
        foreach ($parsed['rows'] as $index => $row) {
            $result = $validated[$index];
            db_insert(
                "INSERT INTO attendance_import_rows
                 (import_id, source_row_number, original_data, employee_id, employee_number,
                  attendance_date, shift, check_in, check_out, status, remarks,
                  department_name, branch, late_minutes, overtime_minutes,
                  is_valid, is_duplicate, errors)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [
                    $importId,
                    (int) ($row['_line_no'] ?? $index + 2),
                    json_encode($row, JSON_UNESCAPED_UNICODE),
                    $result['employee_id'],
                    $result['employee_number'],
                    $result['attendance_date'],
                    $result['shift'],
                    $result['check_in'],
                    $result['check_out'],
                    $result['status'],
                    $result['remarks'],
                    $result['department_name'],
                    $result['branch'],
                    $result['late_minutes'],
                    $result['overtime_minutes'],
                    $result['is_valid'] ? 1 : 0,
                    $result['is_duplicate'] ? 1 : 0,
                    json_encode($result['errors'], JSON_UNESCAPED_UNICODE),
                ]
            );
        }
        log_audit(
            'PREVIEW',
            'attendance_import',
            (string) $importId,
            'Attendance Excel preview created',
            [
                'file' => $upload['original_name'],
                'total' => count($validated),
                'valid' => $validRows,
                'invalid' => $invalidRows,
                'duplicates' => $duplicateRows,
            ]
        );
        return $importId;
    });
}

function attendance_confirm_import(int $importId, int $userId): array
{
    $operation = function () use ($importId, $userId): array {
        $import = db_fetch_one(
            "SELECT * FROM attendance_imports WHERE id = ? AND status = 'PREVIEW' FOR UPDATE",
            [$importId]
        );
        if (!$import) throw new DomainException('The attendance import preview was not found or has already been processed.');

        $rows = db_fetch_all(
            "SELECT * FROM attendance_import_rows
             WHERE import_id = ? AND is_valid = 1 AND is_duplicate = 0
             ORDER BY source_row_number FOR UPDATE",
            [$importId]
        );
        $imported = 0;
        $skipped = 0;
        $duplicate = 0;

        foreach ($rows as $row) {
            $existing = db_fetch_one(
                "SELECT id FROM attendance_records
                 WHERE employee_id = ? AND attendance_date = ? AND shift = ? FOR UPDATE",
                [$row['employee_id'], $row['attendance_date'], $row['shift']]
            );
            if ($existing) {
                $duplicate++;
                db_execute(
                    "UPDATE attendance_import_rows
                     SET is_duplicate = 1, is_valid = 0,
                         errors = JSON_ARRAY('An attendance record already exists for this employee, date and shift.')
                     WHERE id = ?",
                    [$row['id']]
                );
                continue;
            }

            $recordId = db_insert(
                "INSERT INTO attendance_records
                 (employee_id, attendance_date, shift, check_in, check_out, status,
                  late_minutes, overtime_minutes, branch, remarks, source,
                  created_by_user_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'EXCEL', ?)",
                [
                    $row['employee_id'],
                    $row['attendance_date'],
                    $row['shift'],
                    $row['check_in'],
                    $row['check_out'],
                    $row['status'],
                    (int) $row['late_minutes'],
                    (int) $row['overtime_minutes'],
                    $row['branch'],
                    $row['remarks'],
                    $userId,
                ]
            );
            $imported++;
            db_execute(
                "UPDATE attendance_import_rows
                 SET imported = 1, attendance_record_id = ? WHERE id = ?",
                [$recordId, $row['id']]
            );
        }

        $invalidRows = (int) db_fetch_scalar(
            "SELECT COUNT(*) FROM attendance_import_rows WHERE import_id = ? AND is_valid = 0 AND is_duplicate = 0",
            [$importId]
        );
        $duplicateRows = (int) db_fetch_scalar(
            "SELECT COUNT(*) FROM attendance_import_rows WHERE import_id = ? AND is_duplicate = 1",
            [$importId]
        );
        $skipped += $invalidRows + $duplicateRows;

        db_execute(
            "UPDATE attendance_imports
             SET status = 'IMPORTED', invalid_rows = ?, duplicate_rows = ?,
                 imported_rows = ?, skipped_rows = ?, completed_at = NOW()
             WHERE id = ?",
            [$invalidRows, $duplicateRows, $imported, $skipped, $importId]
        );
        log_audit(
            'IMPORT',
            'attendance_import',
            (string) $importId,
            'Attendance Excel import completed',
            ['imported' => $imported, 'skipped' => $skipped, 'duplicates' => $duplicateRows]
        );
        return [
            'imported' => $imported,
            'skipped' => $skipped,
            'invalid' => $invalidRows,
            'duplicates' => $duplicateRows,
        ];
    };
    return db()->inTransaction() ? $operation() : db_transaction($operation);
}

function attendance_template_workbook(string $type, string $startDate, ?string $endDate, ?int $departmentId): Spreadsheet
{
    if ($type === 'DEPARTMENT' && $departmentId === null) {
        throw new InvalidArgumentException('A department is required for a department-based attendance template.');
    }
    $start = attendance_parse_date($startDate);
    if ($start === null) throw new InvalidArgumentException('A valid template start date is required.');
    $end = $endDate ? attendance_parse_date($endDate) : $start;
    if ($end === null || $end < $start) throw new InvalidArgumentException('The template date range is invalid.');

    if ($type === 'DAILY') $end = $start;
    if ($type === 'WEEKLY') $end = date('Y-m-d', strtotime($start . ' +6 days'));
    if ($type === 'MONTHLY') {
        $start = date('Y-m-01', strtotime($start));
        $end = date('Y-m-t', strtotime($start));
    }

    $employeesSql = "SELECT e.employee_number, e.first_name, e.last_name, e.other_names,
                            d.name AS department_name
                     FROM employees e
                     LEFT JOIN departments d ON d.id = e.department_id
                     WHERE e.employment_status IN ('ACTIVE','PROBATION','ON_LEAVE')";
    $params = [];
    if ($departmentId) {
        $employeesSql .= " AND e.department_id = ?";
        $params[] = $departmentId;
    }
    $employeesSql .= " ORDER BY e.employee_number";
    $employees = db_fetch_all($employeesSql, $params);

    $spreadsheet = new Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('Attendance');
    $sheet->setCellValue('A1', 'NHL HR Attendance Template');
    $sheet->mergeCells('A1:L1');
    $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(16);
    $sheet->setCellValue('A2', 'Use Employee Code as the primary reference. Do not edit protected identity columns.');
    $sheet->mergeCells('A2:L2');
    $sheet->setCellValue('A3', 'Dates: yyyy-mm-dd; times: hh:mm. Status dropdown values are listed on the Instructions sheet.');
    $sheet->mergeCells('A3:L3');

    $headers = [
        'Employee Code', 'Employee Name', 'Department', 'Date', 'Check In', 'Check Out',
        'Shift', 'Status', 'Remarks', 'Branch', 'Late Minutes', 'Overtime Minutes',
    ];
    foreach ($headers as $column => $header) {
        $sheet->setCellValue([$column + 1, 4], $header);
    }
    $sheet->getStyle('A4:L4')->getFont()->setBold(true);
    $sheet->getStyle('A4:L4')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('D9EAF7');

    $rowNumber = 5;
    $period = new DatePeriod(
        new DateTimeImmutable($start),
        new DateInterval('P1D'),
        (new DateTimeImmutable($end))->modify('+1 day')
    );
    foreach ($employees as $employee) {
        foreach ($period as $date) {
            $sheet->setCellValue("A$rowNumber", attendance_excel_safe_text($employee['employee_number']));
            $sheet->setCellValue("B$rowNumber", attendance_excel_safe_text(trim($employee['first_name'] . ' ' . $employee['last_name'] . ' ' . ($employee['other_names'] ?? ''))));
            $sheet->setCellValue("C$rowNumber", attendance_excel_safe_text($employee['department_name'] ?? ''));
            $sheet->setCellValue("D$rowNumber", $date->format('Y-m-d'));
            $sheet->setCellValue("G$rowNumber", 'DEFAULT');
            $sheet->getStyle("D$rowNumber")->getNumberFormat()->setFormatCode('yyyy-mm-dd');
            $sheet->getStyle("E$rowNumber:F$rowNumber")->getNumberFormat()->setFormatCode('hh:mm');
            $rowNumber++;
        }
    }

    $sheet->freezePane('A5');
    $sheet->setAutoFilter("A4:L" . max(4, $rowNumber - 1));
    foreach (range('A', 'L') as $column) {
        $sheet->getColumnDimension($column)->setWidth(18);
    }
    $sheet->getColumnDimension('B')->setWidth(28);
    $sheet->getColumnDimension('I')->setWidth(32);

    $statusValidation = new DataValidation();
    $statusValidation->setType(DataValidation::TYPE_LIST);
    $statusValidation->setErrorStyle(DataValidation::STYLE_STOP);
    $statusValidation->setAllowBlank(true);
    $statusValidation->setFormula1("'Lists'!\$A\$1:\$A\$7");
    $sheet->setDataValidation("H5:H" . max(5, $rowNumber), $statusValidation);

    $shiftValidation = new DataValidation();
    $shiftValidation->setType(DataValidation::TYPE_LIST);
    $shiftValidation->setAllowBlank(false);
    $shiftValidation->setFormula1("'Lists'!\$B\$1:\$B\$3");
    $sheet->setDataValidation("G5:G" . max(5, $rowNumber), $shiftValidation);

    foreach (['A', 'B', 'C'] as $column) {
        $sheet->getStyle($column . '5:' . $column . max(5, $rowNumber - 1))->getProtection()->setLocked(true);
    }
    foreach (['D', 'E', 'F', 'G', 'H', 'I', 'J', 'K', 'L'] as $column) {
        $sheet->getStyle($column . '5:' . $column . max(5, $rowNumber - 1))->getProtection()->setLocked(false);
    }
    $sheet->getProtection()->setSheet(true);
    $sheet->getProtection()->setPassword('nhlhr');

    $lists = $spreadsheet->createSheet();
    $lists->setTitle('Lists');
    foreach (attendance_statuses() as $index => $status) {
        $lists->setCellValue([1, $index + 1], $status);
    }
    foreach (attendance_shifts() as $index => $shift) {
        $lists->setCellValue([2, $index + 1], $shift);
    }
    $lists->setSheetState(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet::SHEETSTATE_HIDDEN);

    $instructions = $spreadsheet->createSheet();
    $instructions->setTitle('Instructions');
    $instructions->setCellValue('A1', 'Attendance Excel Import Instructions');
    $instructions->getStyle('A1')->getFont()->setBold(true)->setSize(16);
    $instructions->fromArray([
        ['Employee Code', 'Use the protected Employee Code. Do not replace it with an internal database ID.'],
        ['Date', 'Use yyyy-mm-dd.'],
        ['Check In / Check Out', 'Use hh:mm. Check-out may be earlier only for NIGHT shift.'],
        ['Status', 'Use one of: PRESENT, ABSENT, LATE, HALF_DAY, ON_LEAVE, HOLIDAY, OVERTIME.'],
        ['Shift', 'Use DEFAULT, DAY or NIGHT.'],
        ['Duplicate protection', 'Existing employee/date/shift records are skipped and never overwritten.'],
        ['Approval', 'Approved or locked payroll-related attendance cannot be corrected through Excel import.'],
    ], null, 'A3');
    $instructions->getColumnDimension('A')->setWidth(24);
    $instructions->getColumnDimension('B')->setWidth(90);
    $instructions->getStyle('A3:B9')->getAlignment()->setWrapText(true);
    $spreadsheet->setActiveSheetIndex(0);
    return $spreadsheet;
}

function attendance_export_workbook(array $records): Spreadsheet
{
    $spreadsheet = new Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('Attendance');
    $sheet->setCellValue('A1', 'NHL HR Attendance Report');
    $sheet->mergeCells('A1:N1');
    $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(16);
    $sheet->setCellValue('A2', 'Generated: ' . date('Y-m-d H:i'));
    $sheet->mergeCells('A2:N2');

    $headers = [
        'Employee Code', 'Employee Name', 'Department', 'Branch', 'Date', 'Check In',
        'Check Out', 'Shift', 'Status', 'Late Minutes', 'Overtime Minutes',
        'Remarks', 'Source', 'Locked',
    ];
    foreach ($headers as $column => $header) {
        $sheet->setCellValue([$column + 1, 4], $header);
    }
    $sheet->getStyle('A4:N4')->getFont()->setBold(true);
    $sheet->getStyle('A4:N4')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('D9EAF7');

    $rowNumber = 5;
    foreach ($records as $record) {
        $values = [
            attendance_excel_safe_text($record['employee_number']),
            attendance_excel_safe_text($record['first_name'] . ' ' . $record['last_name']),
            attendance_excel_safe_text($record['department_name'] ?? ''),
            attendance_excel_safe_text($record['branch'] ?? ''),
            $record['attendance_date'],
            $record['check_in'],
            $record['check_out'],
            attendance_excel_safe_text($record['shift']),
            attendance_excel_safe_text($record['status']),
            (int) $record['late_minutes'],
            (int) $record['overtime_minutes'],
            attendance_excel_safe_text($record['remarks'] ?? ''),
            attendance_excel_safe_text($record['source']),
            (int) $record['is_locked'] ? 'YES' : 'NO',
        ];
        foreach ($values as $column => $value) {
            $sheet->setCellValue([$column + 1, $rowNumber], $value);
        }
        $sheet->getStyle("E$rowNumber")->getNumberFormat()->setFormatCode('yyyy-mm-dd');
        $sheet->getStyle("F$rowNumber:G$rowNumber")->getNumberFormat()->setFormatCode('hh:mm');
        $rowNumber++;
    }
    $sheet->setAutoFilter("A4:N" . max(4, $rowNumber - 1));
    $sheet->freezePane('A5');
    foreach (range('A', 'N') as $column) {
        $sheet->getColumnDimension($column)->setWidth(18);
    }
    $sheet->getColumnDimension('B')->setWidth(28);
    $sheet->getColumnDimension('L')->setWidth(32);
    $sheet->getStyle("A4:N" . max(4, $rowNumber - 1))->getAlignment()->setVertical(Alignment::VERTICAL_TOP);

    $summary = $spreadsheet->createSheet();
    $summary->setTitle('Summary');
    $summary->setCellValue('A1', 'Attendance Export Summary');
    $summary->getStyle('A1')->getFont()->setBold(true)->setSize(16);
    $summary->setCellValue('A3', 'Total records');
    $summary->setCellValue('B3', count($records));
    $summary->setCellValue('A4', 'Absent records');
    $summary->setCellValue('B4', count(array_filter($records, fn($r) => $r['status'] === 'ABSENT')));
    $summary->setCellValue('A5', 'Late records');
    $summary->setCellValue('B5', count(array_filter($records, fn($r) => $r['status'] === 'LATE' || (int) $r['late_minutes'] > 0)));
    $summary->setCellValue('A6', 'Overtime records');
    $summary->setCellValue('B6', count(array_filter($records, fn($r) => $r['status'] === 'OVERTIME' || (int) $r['overtime_minutes'] > 0)));
    $summary->setCellValue('A7', 'Late minutes');
    $summary->setCellValue('B7', array_sum(array_map(fn($r) => (int) $r['late_minutes'], $records)));
    $summary->setCellValue('A8', 'Overtime minutes');
    $summary->setCellValue('B8', array_sum(array_map(fn($r) => (int) $r['overtime_minutes'], $records)));
    $summary->getColumnDimension('A')->setWidth(24);
    $summary->getColumnDimension('B')->setWidth(18);
    $spreadsheet->setActiveSheetIndex(0);
    return $spreadsheet;
}

function attendance_error_report_workbook(array $rows): Spreadsheet
{
    $spreadsheet = new Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('Validation Errors');
    $sheet->setCellValue('A1', 'Attendance Import Validation Report');
    $sheet->mergeCells('A1:J1');
    $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(16);
    $headers = ['Row', 'Employee Code', 'Date', 'Check In', 'Check Out', 'Shift', 'Status', 'Department', 'Validation Errors', 'Original Row'];
    foreach ($headers as $column => $header) {
        $sheet->setCellValue([$column + 1, 4], $header);
    }
    $sheet->getStyle('A4:J4')->getFont()->setBold(true);
    $sheet->getStyle('A4:J4')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FCE4D6');

    $rowNumber = 5;
    foreach ($rows as $row) {
        $original = json_decode($row['original_data'] ?: '{}', true) ?: [];
        $errors = json_decode($row['errors'] ?: '[]', true) ?: [];
        $values = [
            (int) $row['source_row_number'],
            attendance_excel_safe_text($row['employee_number'] ?? ''),
            $row['attendance_date'] ?? '',
            $row['check_in'] ?? '',
            $row['check_out'] ?? '',
            attendance_excel_safe_text($row['shift'] ?? ''),
            attendance_excel_safe_text($row['status'] ?? ''),
            attendance_excel_safe_text($row['department_name'] ?? ''),
            implode('; ', $errors),
            attendance_excel_safe_text(json_encode($original, JSON_UNESCAPED_UNICODE)),
        ];
        foreach ($values as $column => $value) {
            $sheet->setCellValue([$column + 1, $rowNumber], $value);
        }
        $rowNumber++;
    }
    foreach (range('A', 'J') as $column) {
        $sheet->getColumnDimension($column)->setWidth(18);
    }
    $sheet->getColumnDimension('I')->setWidth(55);
    $sheet->getColumnDimension('J')->setWidth(70);
    $sheet->getStyle("A4:J" . max(4, $rowNumber - 1))->getAlignment()->setWrapText(true);
    return $spreadsheet;
}

function attendance_download_workbook(Spreadsheet $spreadsheet, string $filename): void
{
    $safeName = preg_replace('/[^a-zA-Z0-9_-]+/', '_', $filename) ?? 'attendance.xlsx';
    if (!str_ends_with($safeName, '.xlsx')) $safeName .= '.xlsx';
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $safeName . '"');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    $writer = new Xlsx($spreadsheet);
    $writer->save('php://output');
    $spreadsheet->disconnectWorksheets();
    exit;
}
