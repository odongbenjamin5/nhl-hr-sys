<?php
/**
 * Shared helpers for leave, disciplinary, training and document management.
 *
 * Procedural PHP. Database access uses the existing shared PDO helpers.
 */

function hr_valid_date_range(string $startDate, string $endDate): bool
{
    return is_valid_date($startDate)
        && is_valid_date($endDate)
        && $endDate >= $startDate;
}

function hr_working_days(): array
{
    $company = db_fetch_one("SELECT working_days FROM company LIMIT 1");
    $working = $company['working_days'] ?? '1,2,3,4,5';
    $days = array_map('intval', array_filter(explode(',', $working), 'strlen'));
    return $days ?: [1, 2, 3, 4, 5];
}

function hr_apply_employee_status_change(
    int $employeeId,
    string $newStatus,
    string $effectiveDate,
    ?string $reason = null,
    ?int $changedByUserId = null
): void {
    $employee = db_fetch_one(
        'SELECT employee_number, first_name, last_name, employment_status
         FROM employees WHERE id = ? FOR UPDATE',
        [$employeeId]
    );
    if (!$employee) throw new DomainException('Employee not found.');

    db_insert(
        'INSERT INTO employee_status_history
         (employee_id, previous_status, new_status, effective_date, changed_by_user_id)
         VALUES (?, ?, ?, ?, ?)',
        [$employeeId, $employee['employment_status'], $newStatus, $effectiveDate, $changedByUserId ?? current_user_id()]
    );
    db_execute(
        "UPDATE employees SET employment_status = ?, status_effective_date = ?,
         termination_date = IF(? IN ('RESIGNED','TERMINATED','RETIRED'), ?, NULL), updated_at = NOW()
         WHERE id = ?",
        [$newStatus, $effectiveDate, $newStatus, $effectiveDate, $employeeId]
    );

    if (in_array($newStatus, ['RESIGNED', 'TERMINATED', 'RETIRED'], true)
        && db_fetch_scalar(
            'SELECT COUNT(*) FROM terminations WHERE employee_id = ? AND effective_date = ?',
            [$employeeId, $effectiveDate]
        ) == 0) {
        $type = match ($newStatus) {
            'RESIGNED' => 'RESIGNATION',
            'TERMINATED' => 'DISMISSAL',
            'RETIRED' => 'RETIREMENT',
        };
        db_insert(
            'INSERT INTO terminations
             (employee_id, termination_type, effective_date, reason, recorded_by_user_id)
             VALUES (?, ?, ?, ?, ?)',
            [$employeeId, $type, $effectiveDate, $reason ?: "Status changed to $newStatus", $changedByUserId ?? current_user_id()]
        );
    }

    log_audit(
        'UPDATE',
        'employee',
        (string) $employeeId,
        "Changed status of {$employee['employee_number']} ({$employee['first_name']} {$employee['last_name']}) from {$employee['employment_status']} to $newStatus",
        ['from' => $employee['employment_status'], 'to' => $newStatus, 'effective' => $effectiveDate]
    );
}

function hr_leave_days(string $startDate, string $endDate): float
{
    if (!hr_valid_date_range($startDate, $endDate)) return 0;
    $workingDays = hr_working_days();
    $holidayRows = db_fetch_all(
        "SELECT holiday_date FROM public_holidays
         WHERE is_active = 1 AND holiday_date BETWEEN ? AND ?",
        [$startDate, $endDate]
    );
    $holidays = array_column($holidayRows, 'holiday_date');
    $days = 0.0;
    $cursor = new DateTimeImmutable($startDate);
    $end = new DateTimeImmutable($endDate);
    while ($cursor <= $end) {
        $date = $cursor->format('Y-m-d');
        $isoDay = (int) $cursor->format('N');
        if (in_array($isoDay, $workingDays, true) && !in_array($date, $holidays, true)) {
            $days += 1;
        }
        $cursor = $cursor->modify('+1 day');
    }
    return $days;
}

function hr_leave_days_by_year(string $startDate, string $endDate): array
{
    if (!hr_valid_date_range($startDate, $endDate)) return [];

    $start = new DateTimeImmutable($startDate);
    $end = new DateTimeImmutable($endDate);
    $daysByYear = [];
    while ($start <= $end) {
        $yearEnd = new DateTimeImmutable($start->format('Y') . '-12-31');
        $segmentEnd = $yearEnd < $end ? $yearEnd : $end;
        $days = hr_leave_days($start->format('Y-m-d'), $segmentEnd->format('Y-m-d'));
        if ($days > 0) $daysByYear[(int) $start->format('Y')] = $days;
        $start = $segmentEnd->modify('+1 day');
    }

    return $daysByYear;
}

function hr_leave_balance(int $employeeId, int $leaveTypeId, int $year): ?array
{
    return db_fetch_one(
        "SELECT * FROM leave_balances
         WHERE employee_id = ? AND leave_type_id = ? AND balance_year = ? FOR UPDATE",
        [$employeeId, $leaveTypeId, $year]
    );
}

function hr_leave_balance_upsert(
    int $employeeId,
    int $leaveTypeId,
    int $year,
    float $entitled,
    float $accrued,
    float $previous,
    float $carried,
    float $taken,
    int $userId
): void {
    foreach ([$entitled, $accrued, $previous, $carried, $taken] as $days) {
        if (!is_finite($days) || $days < 0) {
            throw new DomainException('Leave balance values must be valid non-negative numbers.');
        }
    }
    $remaining = $entitled + $accrued + $previous + $carried - $taken;
    if ($remaining < 0) {
        throw new DomainException('Days taken cannot exceed the available leave entitlement.');
    }
    db_execute(
        "INSERT INTO leave_balances
         (employee_id, leave_type_id, balance_year, entitled_days, accrued_days,
          previous_balance, carried_forward, days_taken, remaining_days, updated_by_user_id)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
             entitled_days = VALUES(entitled_days),
             accrued_days = VALUES(accrued_days),
             previous_balance = VALUES(previous_balance),
             carried_forward = VALUES(carried_forward),
             days_taken = VALUES(days_taken),
             remaining_days = VALUES(remaining_days),
             updated_by_user_id = VALUES(updated_by_user_id)",
        [
            $employeeId,
            $leaveTypeId,
            $year,
            $entitled,
            $accrued,
            $previous,
            $carried,
            $taken,
            $remaining,
            $userId,
        ]
    );
}

function hr_leave_taken(int $employeeId, int $leaveTypeId, int $year): float
{
    $start = sprintf('%04d-01-01', $year);
    $end = sprintf('%04d-12-31', $year);
    $records = db_fetch_all(
        "SELECT start_date, end_date
         FROM leave_records
         WHERE employee_id = ? AND leave_type_id = ?
           AND status = 'APPROVED'
           AND start_date <= ? AND end_date >= ?",
        [$employeeId, $leaveTypeId, $start, $end]
    );
    $taken = 0.0;
    foreach ($records as $record) {
        $segmentStart = max($start, $record['start_date']);
        $segmentEnd = min($end, $record['end_date']);
        $taken += hr_leave_days($segmentStart, $segmentEnd);
    }
    return $taken;
}

function hr_case_reference(): string
{
    if (!db()->inTransaction()) {
        throw new LogicException('Disciplinary case references must be allocated inside a transaction.');
    }

    $year = date('Y');
    $entityKey = 'disciplinary_case:' . $year;
    $lastUsed = (int) db_fetch_scalar(
        "SELECT COALESCE(MAX(CAST(SUBSTRING_INDEX(case_reference, '-', -1) AS UNSIGNED)), 0)
         FROM disciplinary_cases WHERE case_reference LIKE ?",
        ["DISC-$year-%"]
    );
    $sequence = db_fetch_one(
        'SELECT `last_value` FROM code_sequences WHERE entity_key = ? FOR UPDATE',
        [$entityKey]
    );
    if (!$sequence) {
        db_insert(
            "INSERT INTO code_sequences (entity_key, `last_value`) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE `last_value` = GREATEST(`last_value`, VALUES(`last_value`))",
            [$entityKey, $lastUsed]
        );
        $sequence = db_fetch_one(
            'SELECT `last_value` FROM code_sequences WHERE entity_key = ? FOR UPDATE',
            [$entityKey]
        );
    } elseif ((int) $sequence['last_value'] < $lastUsed) {
        db_execute(
            'UPDATE code_sequences SET `last_value` = ? WHERE entity_key = ?',
            [$lastUsed, $entityKey]
        );
        $sequence['last_value'] = $lastUsed;
    }

    $next = (int) $sequence['last_value'] + 1;
    db_execute(
        'UPDATE code_sequences SET `last_value` = ? WHERE entity_key = ?',
        [$next, $entityKey]
    );
    return sprintf('DISC-%s-%04d', $year, $next);
}

function hr_delete_stored_file(?string $relativePath): void
{
    if (!$relativePath) return;
    $root = realpath(UPLOAD_PATH);
    if ($root === false) return;
    $path = realpath($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath));
    $prefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    if ($path !== false && str_starts_with($path, $prefix) && is_file($path)) {
        @unlink($path);
    }
}

function hr_export_excel(array $headers, array $rows, string $title, string $filename): void
{
    require_once __DIR__ . '/../vendor/autoload.php';
    $spreadsheet = new PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('Report');
    $sheet->setCellValue('A1', $title);
    $sheet->mergeCells('A1:' . \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(count($headers)) . '1');
    $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(16);
    $sheet->setCellValue('A2', 'Generated: ' . date('Y-m-d H:i'));
    foreach ($headers as $column => $header) {
        $sheet->setCellValue([$column + 1, 4], $header);
    }
    $sheet->getStyle('A4:' . \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(count($headers)) . '4')
        ->getFont()->setBold(true);
    $rowNumber = 5;
    foreach ($rows as $row) {
        foreach ($row as $column => $value) {
            $text = (string) ($value ?? '');
            if ($text !== '' && str_contains('=+-@', $text[0])) $text = "'" . $text;
            $sheet->setCellValue([$column + 1, $rowNumber], $text);
        }
        $rowNumber++;
    }
    foreach (range(1, count($headers)) as $column) {
        $sheet->getColumnDimension(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($column))->setWidth(18);
    }
    $sheet->freezePane('A5');
    $safeName = preg_replace('/[^a-zA-Z0-9_-]+/', '_', $filename) ?? 'report';
    if (!str_ends_with($safeName, '.xlsx')) $safeName .= '.xlsx';
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $safeName . '"');
    $writer = new PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
    $writer->save('php://output');
    $spreadsheet->disconnectWorksheets();
    exit;
}

function hr_upload_file(
    string $inputName,
    string $subdirectory,
    array $allowedExtensions,
    int $maxBytes = 10485760
): ?string {
    if (!isset($_FILES[$inputName]) || !is_array($_FILES[$inputName])) return null;
    $file = $_FILES[$inputName];
    $uploadError = (int) ($file['error'] ?? -1);
    if ($uploadError === UPLOAD_ERR_NO_FILE) return null;
    if ($uploadError !== UPLOAD_ERR_OK) {
        throw new DomainException('The upload could not be read.');
    }
    $size = (int) ($file['size'] ?? 0);
    if ($size <= 0 || $size > $maxBytes) {
        throw new DomainException('The uploaded file is empty or exceeds the size limit.');
    }
    $tmp = (string) ($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        throw new DomainException('The uploaded file is invalid.');
    }
    $extension = strtolower((string) pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
    if (!in_array($extension, $allowedExtensions, true)) {
        throw new DomainException('The uploaded file type is not permitted.');
    }
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = $finfo ? finfo_file($finfo, $tmp) : false;
    if ($finfo) finfo_close($finfo);
    $allowedMime = [
        'pdf' => ['application/pdf'],
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
        'webp' => ['image/webp'],
        'doc' => ['application/msword'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
        'xls' => ['application/vnd.ms-excel'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
    ];
    if (!is_string($mime) || !in_array($mime, $allowedMime[$extension] ?? [], true)) {
        throw new DomainException('The uploaded file content is not permitted.');
    }
    $targetDirectory = rtrim(UPLOAD_PATH, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
        . preg_replace('/[^a-z0-9_-]+/i', '-', $subdirectory) . DIRECTORY_SEPARATOR;
    if (!is_dir($targetDirectory) && !mkdir($targetDirectory, 0750, true) && !is_dir($targetDirectory)) {
        throw new RuntimeException('Upload directory could not be created.');
    }
    $safeName = bin2hex(random_bytes(16)) . '.' . $extension;
    $target = $targetDirectory . $safeName;
    if (!move_uploaded_file($tmp, $target)) {
        throw new RuntimeException('The uploaded file could not be saved.');
    }
    return preg_replace('/[^a-z0-9_-]+/i', '-', $subdirectory) . '/' . $safeName;
}

function hr_secure_file_path(?string $relativePath): ?string
{
    if (!$relativePath) return null;
    $root = realpath(UPLOAD_PATH);
    if ($root === false) return null;
    $path = realpath($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath));
    $prefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    if ($path === false || !str_starts_with($path, $prefix) || !is_file($path)) return null;
    return $path;
}

function hr_file_mime(?string $relativePath): ?string
{
    $path = hr_secure_file_path($relativePath);
    if (!$path) return null;
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = $finfo ? finfo_file($finfo, $path) : false;
    if ($finfo) finfo_close($finfo);
    return is_string($mime) ? $mime : null;
}

function hr_require_disciplinary_access(): void
{
    require_login();
    if (!is_admin()) {
        http_response_code(403);
        die('Access denied. HR Administrator role required for confidential disciplinary records.');
    }
}

function hr_normalize_text(mixed $value): string
{
    return trim((string) ($value ?? ''));
}

function hr_training_eligible_statuses(): array
{
    $column = db_fetch_one("SHOW COLUMNS FROM employees LIKE 'employment_status'");
    $type = (string) ($column['Type'] ?? '');
    preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'/", $type, $matches);
    $configured = array_map(
        static fn(string $value): string => stripcslashes($value),
        $matches[1] ?? []
    );
    return array_values(array_intersect($configured, ['ACTIVE', 'PROBATION', 'ON_LEAVE']));
}

function hr_training_categories(): array
{
    return ['Probation Training', 'Basic Training'];
}

function hr_training_statuses_for_category(string $category): array
{
    $eligibleStatuses = hr_training_eligible_statuses();
    if ($category === 'Probation Training') {
        return in_array('PROBATION', $eligibleStatuses, true) ? ['PROBATION'] : [];
    }
    if ($category === 'Basic Training') {
        return $eligibleStatuses;
    }
    throw new DomainException('Select a valid training category.');
}

function hr_training_normalize_ids(array $values, string $label): array
{
    $ids = [];
    foreach ($values as $value) {
        if (filter_var($value, FILTER_VALIDATE_INT) === false || (int) $value <= 0) {
            throw new DomainException("One or more $label selections are invalid.");
        }
        $ids[(int) $value] = (int) $value;
    }
    return array_values($ids);
}

function hr_training_eligible_employees(?array $allowedStatuses = null): array
{
    $eligibleStatuses = hr_training_eligible_statuses();
    if ($allowedStatuses !== null) {
        $eligibleStatuses = array_values(array_intersect($eligibleStatuses, $allowedStatuses));
    }
    if (!$eligibleStatuses) return [];
    $placeholders = implode(',', array_fill(0, count($eligibleStatuses), '?'));
    return db_fetch_all(
        "SELECT e.id, e.employee_number, e.first_name, e.last_name, e.department_id,
                e.employment_status, d.name AS department_name, p.title AS position_title
         FROM employees e
         LEFT JOIN departments d ON d.id = e.department_id
         LEFT JOIN positions p ON p.id = e.position_id
         WHERE e.employment_status IN ($placeholders)
         ORDER BY e.last_name, e.first_name, e.employee_number"
            . (db()->inTransaction() ? ' FOR UPDATE' : ''),
        $eligibleStatuses
    );
}

function hr_training_resolve_participants(
    bool $selectAll,
    array $departmentValues,
    array $statusValues,
    array $employeeValues,
    array $excludedValues,
    string $category = 'Basic Training'
): array {
    $departmentIds = hr_training_normalize_ids($departmentValues, 'department');
    $employeeIds = hr_training_normalize_ids($employeeValues, 'employee');
    $excludedIds = hr_training_normalize_ids($excludedValues, 'excluded employee');
    $eligibleStatuses = hr_training_statuses_for_category($category);
    $statuses = [];
    foreach ($statusValues as $status) {
        if (!is_string($status)) {
            throw new DomainException('One or more employment status selections are invalid.');
        }
        $statuses[] = $status;
    }
    $statuses = array_values(array_unique($statuses));

    foreach ($statuses as $status) {
        if (!in_array($status, $eligibleStatuses, true)) {
            throw new DomainException('One or more employment status selections are invalid or not eligible for training.');
        }
    }

    if ($departmentIds) {
        $placeholders = implode(',', array_fill(0, count($departmentIds), '?'));
        $activeDepartments = db_fetch_all(
            "SELECT id FROM departments WHERE is_active = 1 AND id IN ($placeholders)",
            $departmentIds
        );
        if (count($activeDepartments) !== count($departmentIds)) {
            throw new DomainException('One or more selected departments are inactive or no longer available.');
        }
    }

    if (!$eligibleStatuses) return [];
    $employees = hr_training_eligible_employees($eligibleStatuses);
    $byId = [];
    foreach ($employees as $employee) {
        $byId[(int) $employee['id']] = $employee;
    }

    foreach ($employeeIds as $employeeId) {
        if (!isset($byId[$employeeId])) {
            throw new DomainException("Selected employee #$employeeId is unavailable or not eligible for training.");
        }
    }
    foreach ($excludedIds as $employeeId) {
        if (!isset($byId[$employeeId])) {
            throw new DomainException("Excluded employee #$employeeId is unavailable or not eligible for training.");
        }
    }

    $selected = [];
    $departmentLookup = array_fill_keys($departmentIds, true);
    $statusLookup = array_fill_keys($statuses, true);
    $employeeLookup = array_fill_keys($employeeIds, true);
    foreach ($employees as $employee) {
        $employeeId = (int) $employee['id'];
        $matchesDepartment = isset($departmentLookup[(int) $employee['department_id']]);
        $matchesStatus = isset($statusLookup[$employee['employment_status']]);
        if ($selectAll || $matchesDepartment || $matchesStatus || isset($employeeLookup[$employeeId])) {
            $selected[$employeeId] = $employee;
        }
    }

    foreach ($excludedIds as $employeeId) {
        unset($selected[$employeeId]);
    }
    return array_values($selected);
}

function hr_training_record_history(
    int $assignmentId,
    string $eventType,
    ?string $previousStatus,
    ?string $newStatus,
    ?string $details = null,
    ?int $changedByUserId = null
): void {
    $changedByUserId = $changedByUserId ?? (current_user_id() ?: null);
    db_insert(
        'INSERT INTO training_review_history
         (assignment_id, event_type, previous_status, new_status, details, changed_by_user_id)
         VALUES (?, ?, ?, ?, ?, ?)',
        [$assignmentId, $eventType, $previousStatus, $newStatus, $details, $changedByUserId]
    );
}

function hr_apply_due_probation_confirmations(): int
{
    if (!db_fetch_scalar(
        "SELECT id FROM probation_confirmations
         WHERE status = 'APPROVED' AND applied_at IS NULL AND effective_date <= CURDATE()
         LIMIT 1"
    )) {
        return 0;
    }

    require_once __DIR__ . '/audit.php';
    $applyDueConfirmations = static function (): int {
        $confirmations = db_fetch_all(
            "SELECT pc.id, pc.assignment_id, pc.effective_date, pc.reviewed_by_user_id,
                    eta.employee_id, eta.participation_status, eta.training_outcome, eta.review_status,
                    COALESCE(NULLIF(eta.training_category_snapshot, ''), tp.category) AS training_category,
                    e.employee_number, e.first_name, e.last_name, e.employment_status, e.contract_type
             FROM probation_confirmations pc
             JOIN employee_training_assignments eta ON eta.id = pc.assignment_id
             JOIN training_programmes tp ON tp.id = eta.training_programme_id
             JOIN employees e ON e.id = eta.employee_id
             WHERE pc.status = 'APPROVED' AND pc.applied_at IS NULL
               AND pc.effective_date <= CURDATE()
             ORDER BY pc.effective_date, pc.id
             FOR UPDATE"
        );
        $applied = 0;
        foreach ($confirmations as $confirmation) {
            $assignmentId = (int) $confirmation['assignment_id'];
            $employeeId = (int) $confirmation['employee_id'];
            $approvedByUserId = (int) $confirmation['reviewed_by_user_id'];
            $effectiveDate = (string) $confirmation['effective_date'];
            $eligibleOutcome = in_array(
                $confirmation['training_outcome'],
                ['SUCCESSFUL_COMPLETION', 'DISTINCTION'],
                true
            );
            $canApply = $confirmation['training_category'] === 'Probation Training'
                && $confirmation['participation_status'] === 'COMPLETED'
                && $eligibleOutcome
                && $confirmation['review_status'] === 'APPROVED'
                && $confirmation['employment_status'] === 'PROBATION'
                && $approvedByUserId > 0;

            if (!$canApply) {
                $reason = $approvedByUserId <= 0
                    ? 'Confirmation has no authorized reviewer; no status change was applied.'
                    : ($confirmation['employment_status'] !== 'PROBATION'
                    ? 'Employee status is no longer Probation; no status change was applied.'
                    : 'Approved probation training outcome is no longer eligible for confirmation.');
                db_execute(
                    'UPDATE probation_confirmations
                     SET applied_at = NOW(), application_message = ?
                     WHERE id = ? AND applied_at IS NULL',
                    [$reason, (int) $confirmation['id']]
                );
                hr_training_record_history(
                    $assignmentId,
                    'CONFIRMATION_NOT_APPLIED',
                    'APPROVED',
                    'APPROVED',
                    json_encode(['reason' => $reason, 'effective_date' => $effectiveDate], JSON_THROW_ON_ERROR),
                    $approvedByUserId > 0 ? $approvedByUserId : null
                );
                continue;
            }

            $statusReason = "Probation confirmation approved for training assignment #$assignmentId";
            hr_apply_employee_status_change(
                $employeeId,
                'ACTIVE',
                $effectiveDate,
                $statusReason,
                $approvedByUserId
            );

            db_execute(
                "UPDATE contracts SET end_date = DATE_SUB(?, INTERVAL 1 DAY)
                 WHERE employee_id = ? AND contract_type = 'PROBATION'
                   AND start_date < ? AND (end_date IS NULL OR end_date >= ?)",
                [$effectiveDate, $employeeId, $effectiveDate, $effectiveDate]
            );
            db_execute(
                "UPDATE employees
                 SET contract_type = 'PERMANENT', contract_start_date = ?, contract_end_date = NULL,
                     updated_at = NOW()
                 WHERE id = ?",
                [$effectiveDate, $employeeId]
            );
            if (!db_fetch_scalar(
                "SELECT id FROM contracts
                 WHERE employee_id = ? AND contract_type = 'PERMANENT' AND start_date = ?
                 LIMIT 1",
                [$employeeId, $effectiveDate]
            )) {
                db_insert(
                    "INSERT INTO contracts
                     (employee_id, contract_type, start_date, notes, created_by_user_id)
                     VALUES (?, 'PERMANENT', ?, ?, ?)",
                    [
                        $employeeId,
                        $effectiveDate,
                        "Approved probation confirmation from training assignment #$assignmentId",
                        $approvedByUserId,
                    ]
                );
            }
            db_execute(
                'UPDATE probation_confirmations
                 SET applied_at = NOW(), application_message = NULL
                 WHERE id = ? AND applied_at IS NULL',
                [(int) $confirmation['id']]
            );
            hr_training_record_history(
                $assignmentId,
                'CONFIRMATION_EFFECTIVE',
                'PROBATION',
                'ACTIVE',
                json_encode([
                    'confirmation_id' => (int) $confirmation['id'],
                    'effective_date' => $effectiveDate,
                    'contract_type' => 'PERMANENT',
                ], JSON_THROW_ON_ERROR),
                $approvedByUserId
            );
            log_audit(
                'UPDATE',
                'employee',
                (string) $employeeId,
                "Applied approved probation confirmation for {$confirmation['employee_number']} effective $effectiveDate",
                ['assignment_id' => $assignmentId, 'confirmation_id' => (int) $confirmation['id']]
            );
            $applied++;
        }
        return $applied;
    };
    return db()->inTransaction() ? $applyDueConfirmations() : db_transaction($applyDueConfirmations);
}
