<?php

final class AttendanceExcelTest extends DatabaseTestCase
{
    private int $employeeId;
    private string $employeeNumber;

    protected function setUp(): void
    {
        parent::setUp();
        $this->employeeNumber = 'ATT-' . strtoupper(bin2hex(random_bytes(5)));
        $this->employeeId = db_insert(
            "INSERT INTO employees (employee_number, first_name, last_name, gender, employment_status)
             VALUES (?, 'Attendance', 'Fixture', 'OTHER', 'ACTIVE')",
            [$this->employeeNumber]
        );
    }

    public function testAttendanceValidationAcceptsValidRecordAndNightOvernightShift(): void
    {
        $seen = [];
        $result = attendance_validate_row(
            [
                'employee_id' => $this->employeeNumber,
                'attendance_date' => '2026-12-14',
                'check_in' => '22:00',
                'check_out' => '06:00',
                'shift' => 'NIGHT',
                'status' => 'PRESENT',
                'remarks' => '',
            ],
            attendance_employee_map(),
            [],
            $seen
        );

        self::assertTrue($result['is_valid']);
        self::assertSame($this->employeeId, $result['employee_id']);
        self::assertSame('2026-12-14', $result['attendance_date']);
        self::assertSame('22:00:00', $result['check_in']);
        self::assertSame('06:00:00', $result['check_out']);
    }

    public function testAttendanceValidationRejectsUnknownEmployeeAndInvalidDate(): void
    {
        $seen = [];
        $result = attendance_validate_row(
            [
                'employee_id' => 'UNKNOWN-EMPLOYEE',
                'attendance_date' => '2026-99-99',
                'check_in' => '09:00',
                'check_out' => '17:00',
                'shift' => 'DEFAULT',
                'status' => 'PRESENT',
            ],
            attendance_employee_map(),
            [],
            $seen
        );

        self::assertFalse($result['is_valid']);
        self::assertStringContainsString('Employee Code was not found.', implode(' ', $result['errors']));
        self::assertStringContainsString('Attendance date is invalid.', implode(' ', $result['errors']));
    }

    public function testAttendanceValidationRejectsDateBeforeEmploymentDate(): void
    {
        db_execute(
            "UPDATE employees SET employment_date = '2026-12-15' WHERE id = ?",
            [$this->employeeId]
        );
        $seen = [];
        $result = attendance_validate_row(
            [
                'employee_id' => $this->employeeNumber,
                'attendance_date' => '2026-12-14',
                'check_in' => '08:00',
                'check_out' => '17:00',
                'shift' => 'DEFAULT',
                'status' => 'PRESENT',
            ],
            attendance_employee_map(),
            [],
            $seen
        );

        self::assertFalse($result['is_valid']);
        self::assertStringContainsString(
            'Attendance date is before the employee employment date.',
            implode(' ', $result['errors'])
        );
    }

    public function testAttendanceConfirmImportCreatesOneRecordAndSkipsDuplicate(): void
    {
        $importId = db_insert(
            "INSERT INTO attendance_imports
             (original_file_name, stored_file_name, file_hash, template_type,
              period_start, period_end, total_rows, valid_rows, status, uploaded_by_user_id)
             VALUES (?, ?, ?, 'DAILY', '2026-12-14', '2026-12-14', 1, 1, 'PREVIEW', ?)",
            ['attendance.xlsx', 'attendance_test.xlsx', hash('sha256', 'test'), $this->testUserId]
        );
        db_insert(
            "INSERT INTO attendance_import_rows
             (import_id, source_row_number, original_data, employee_id, employee_number,
              attendance_date, shift, check_in, check_out, status, remarks,
              department_name, branch, late_minutes, overtime_minutes, is_valid)
             VALUES (?, 5, ?, ?, ?, '2026-12-14', 'DEFAULT', '08:00:00', '17:00:00',
                     'PRESENT', '', '', '', 0, 0, 1)",
            [$importId, json_encode(['employee_id' => $this->employeeNumber]), $this->employeeId, $this->employeeNumber]
        );

        $summary = attendance_confirm_import($importId, $this->testUserId);

        self::assertSame(1, $summary['imported']);
        self::assertSame(0, $summary['duplicates']);
        self::assertSame(
            1,
            (int) db_fetch_scalar(
                "SELECT COUNT(*) FROM attendance_records
                 WHERE employee_id = ? AND attendance_date = '2026-12-14' AND shift = 'DEFAULT'",
                [$this->employeeId]
            )
        );

        $secondImportId = db_insert(
            "INSERT INTO attendance_imports
             (original_file_name, stored_file_name, file_hash, template_type,
              period_start, period_end, total_rows, valid_rows, status, uploaded_by_user_id)
             VALUES (?, ?, ?, 'DAILY', '2026-12-14', '2026-12-14', 1, 1, 'PREVIEW', ?)",
            ['duplicate.xlsx', 'duplicate_test.xlsx', hash('sha256', 'duplicate'), $this->testUserId]
        );
        db_insert(
            "INSERT INTO attendance_import_rows
             (import_id, source_row_number, original_data, employee_id, employee_number,
              attendance_date, shift, check_in, check_out, status, remarks,
              department_name, branch, late_minutes, overtime_minutes, is_valid)
             VALUES (?, 5, ?, ?, ?, '2026-12-14', 'DEFAULT', '08:00:00', '17:00:00',
                     'PRESENT', '', '', '', 0, 0, 1)",
            [$secondImportId, json_encode(['employee_id' => $this->employeeNumber]), $this->employeeId, $this->employeeNumber]
        );

        $duplicateSummary = attendance_confirm_import($secondImportId, $this->testUserId);

        self::assertSame(0, $duplicateSummary['imported']);
        self::assertSame(1, $duplicateSummary['duplicates']);
        self::assertSame(1, $duplicateSummary['skipped']);
        self::assertSame(
            1,
            (int) db_fetch_scalar(
                "SELECT COUNT(*) FROM attendance_records
                 WHERE employee_id = ? AND attendance_date = '2026-12-14' AND shift = 'DEFAULT'",
                [$this->employeeId]
            )
        );
    }

    public function testPayrollAttendanceSummaryIsAvailableWithoutChangingNetPay(): void
    {
        db_insert(
            "INSERT INTO attendance_records
             (employee_id, attendance_date, shift, check_in, check_out, status,
              late_minutes, overtime_minutes, source, created_by_user_id)
             VALUES (?, '2026-12-14', 'DEFAULT', '08:30:00', '17:00:00',
                     'LATE', 30, 0, 'MANUAL', ?)",
            [$this->employeeId, $this->testUserId]
        );
        $summary = load_employee_attendance_summary($this->employeeId, 12, 2026);

        self::assertSame(1, $summary['total_records']);
        self::assertSame(1, $summary['late_records']);
        self::assertSame(30, $summary['late_minutes']);
        self::assertSame(0, $summary['absent_records']);
    }

    public function testBulkAttendanceUsesDepartmentAndSpecificSelectionsAndSkipsExistingDates(): void
    {
        $departmentCode = 'ATT' . strtoupper(bin2hex(random_bytes(3)));
        $departmentId = db_insert(
            'INSERT INTO departments (name, code) VALUES (?, ?)',
            ['Attendance Department', $departmentCode]
        );
        db_execute('UPDATE employees SET department_id = ? WHERE id = ?', [$departmentId, $this->employeeId]);

        $otherEmployeeNumber = 'ATT-' . strtoupper(bin2hex(random_bytes(5)));
        $otherEmployeeId = db_insert(
            "INSERT INTO employees (employee_number, first_name, last_name, gender, employment_status)
             VALUES (?, 'Specific', 'Selection', 'OTHER', 'ACTIVE')",
            [$otherEmployeeNumber]
        );
        $record = [
            'attendance_date' => '2026-12-15',
            'check_in' => '08:00',
            'check_out' => '17:00',
            'shift' => 'DEFAULT',
            'status' => 'PRESENT',
            'remarks' => 'Bulk test',
            'branch' => 'Main Office',
            'late_minutes' => 0,
            'overtime_minutes' => 0,
        ];

        $summary = attendance_record_bulk(
            [$this->employeeId, $otherEmployeeId],
            [$otherEmployeeId],
            [$departmentId],
            false,
            $record,
            $this->testUserId
        );

        self::assertCount(2, $summary['recorded']);
        self::assertSame([], $summary['skipped']);
        self::assertSame([], $summary['failed']);
        self::assertSame(
            2,
            (int) db_fetch_scalar(
                "SELECT COUNT(*) FROM attendance_records
                 WHERE employee_id IN (?, ?) AND attendance_date = '2026-12-15'",
                [$this->employeeId, $otherEmployeeId]
            )
        );
        self::assertSame(
            'Bulk test',
            db_fetch_scalar(
                "SELECT remarks FROM attendance_records
                 WHERE employee_id = ? AND attendance_date = '2026-12-15'",
                [$otherEmployeeId]
            )
        );

        $duplicateSummary = attendance_record_bulk(
            [$this->employeeId, $otherEmployeeId],
            [$otherEmployeeId],
            [$departmentId],
            false,
            $record,
            $this->testUserId
        );

        self::assertSame([], $duplicateSummary['recorded']);
        self::assertCount(2, $duplicateSummary['skipped']);
        self::assertSame([], $duplicateSummary['failed']);
    }

    public function testBulkAttendanceAcceptsAllEmployeeSelectionAndRejectsInactiveEmployees(): void
    {
        $activeNumber = 'ATT-' . strtoupper(bin2hex(random_bytes(5)));
        $activeId = db_insert(
            "INSERT INTO employees (employee_number, first_name, last_name, gender, employment_status)
             VALUES (?, 'All', 'Selection', 'OTHER', 'ACTIVE')",
            [$activeNumber]
        );
        $inactiveNumber = 'ATT-' . strtoupper(bin2hex(random_bytes(5)));
        $inactiveId = db_insert(
            "INSERT INTO employees (employee_number, first_name, last_name, gender, employment_status)
             VALUES (?, 'Inactive', 'Selection', 'OTHER', 'TERMINATED')",
            [$inactiveNumber]
        );

        $summary = attendance_record_bulk(
            [$this->employeeId, $activeId, $inactiveId],
            [],
            [],
            true,
            [
                'attendance_date' => '2026-12-16',
                'check_in' => '08:00',
                'check_out' => '17:00',
                'shift' => 'DEFAULT',
                'status' => 'PRESENT',
            ],
            $this->testUserId
        );

        self::assertCount(2, $summary['recorded']);
        self::assertSame([], $summary['skipped']);
        self::assertCount(1, $summary['failed']);
        self::assertStringContainsString('not eligible', $summary['failed'][0]['reason']);
    }

    public function testBulkAttendanceRejectsIneligibleEmployeesAndEmployeesOutsideSelectedDepartments(): void
    {
        $inactiveNumber = 'ATT-' . strtoupper(bin2hex(random_bytes(5)));
        $inactiveId = db_insert(
            "INSERT INTO employees (employee_number, first_name, last_name, gender, employment_status)
             VALUES (?, 'Inactive', 'Fixture', 'OTHER', 'TERMINATED')",
            [$inactiveNumber]
        );
        $departmentCode = 'ATT' . strtoupper(bin2hex(random_bytes(3)));
        $departmentId = db_insert(
            'INSERT INTO departments (name, code) VALUES (?, ?)',
            ['Unrelated Department', $departmentCode]
        );
        $outsideNumber = 'ATT-' . strtoupper(bin2hex(random_bytes(5)));
        $outsideDepartmentEmployeeId = db_insert(
            "INSERT INTO employees (employee_number, first_name, last_name, gender, employment_status)
             VALUES (?, 'Outside', 'Department', 'OTHER', 'ACTIVE')",
            [$outsideNumber]
        );
        $summary = attendance_record_bulk(
            [$inactiveId, $outsideDepartmentEmployeeId],
            [],
            [$departmentId],
            false,
            [
                'attendance_date' => '2026-12-15',
                'check_in' => '08:00',
                'check_out' => '17:00',
                'shift' => 'DEFAULT',
                'status' => 'PRESENT',
            ],
            $this->testUserId
        );

        self::assertSame([], $summary['recorded']);
        self::assertSame([], $summary['skipped']);
        self::assertCount(2, $summary['failed']);
        self::assertStringContainsString('not eligible', $summary['failed'][0]['reason']);
        self::assertStringContainsString('not in a selected department', $summary['failed'][1]['reason']);
    }
}
