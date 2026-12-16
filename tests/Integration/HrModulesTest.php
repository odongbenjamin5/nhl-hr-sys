<?php

require_once __DIR__ . '/../../includes/hr_modules.php';

final class HrModulesTest extends DatabaseTestCase
{
    private function employeeId(): int
    {
        return (int) db_insert(
            "INSERT INTO employees (employee_number, first_name, last_name, gender, employment_date)
             VALUES (?, ?, ?, 'OTHER', CURDATE())",
            ['HR-' . substr(bin2hex(random_bytes(5)), 0, 10), 'Module', 'Employee']
        );
    }

    private function probationConfirmation(
        string $category = 'Probation Training',
        string $outcome = 'SUCCESSFUL_COMPLETION',
        string $confirmationStatus = 'APPROVED',
        ?string $effectiveDate = null
    ): array {
        $employeeId = $this->employeeId();
        db_execute(
            "UPDATE employees SET employment_status = 'PROBATION', contract_type = 'PROBATION',
             contract_start_date = DATE_SUB(CURDATE(), INTERVAL 30 DAY), contract_end_date = NULL WHERE id = ?",
            [$employeeId]
        );
        db_insert(
            "INSERT INTO employee_status_history
             (employee_id, previous_status, new_status, effective_date, changed_by_user_id)
             VALUES (?, 'ACTIVE', 'PROBATION', DATE_SUB(CURDATE(), INTERVAL 30 DAY), ?)",
            [$employeeId, $this->testUserId]
        );
        db_insert(
            "INSERT INTO contracts (employee_id, contract_type, start_date, created_by_user_id)
             VALUES (?, 'PROBATION', DATE_SUB(CURDATE(), INTERVAL 30 DAY), ?)",
            [$employeeId, $this->testUserId]
        );
        $programmeId = (int) db_insert(
            'INSERT INTO training_programmes (title, category, created_by_user_id) VALUES (?, ?, ?)',
            ['Confirmation ' . bin2hex(random_bytes(4)), $category, $this->testUserId]
        );
        $assignmentId = (int) db_insert(
            "INSERT INTO employee_training_assignments
             (training_programme_id, employee_id, participation_status, training_outcome,
              review_status, training_category_snapshot, assigned_by_user_id)
             VALUES (?, ?, 'COMPLETED', ?, 'APPROVED', ?, ?)",
            [$programmeId, $employeeId, $outcome, $category, $this->testUserId]
        );
        $confirmationId = (int) db_insert(
            "INSERT INTO probation_confirmations
             (assignment_id, status, effective_date, requested_by_user_id, reviewed_by_user_id, reviewed_at)
             VALUES (?, ?, ?, ?, ?, NOW())",
            [
                $assignmentId,
                $confirmationStatus,
                $effectiveDate ?? (string) db_fetch_scalar('SELECT CURDATE()'),
                $this->testUserId,
                $confirmationStatus === 'APPROVED' ? $this->testUserId : null,
            ]
        );

        return [
            'employee_id' => $employeeId,
            'assignment_id' => $assignmentId,
            'confirmation_id' => $confirmationId,
        ];
    }

    public function testLeaveTypeApplicationAndBalancePersist(): void
    {
        $employeeId = $this->employeeId();
        $typeId = (int) db_insert(
            "INSERT INTO leave_types (name, annual_entitlement, is_paid, accrual_method)
             VALUES (?, 20, 1, 'ANNUAL')",
            ['Test Leave ' . bin2hex(random_bytes(4))]
        );
        db_insert(
            "INSERT INTO leave_balances
             (employee_id, leave_type_id, balance_year, entitled_days, remaining_days, updated_by_user_id)
             VALUES (?, ?, YEAR(CURDATE()), 20, 20, ?)",
            [$employeeId, $typeId, $this->testUserId]
        );
        $recordId = (int) db_insert(
            "INSERT INTO leave_records
             (employee_id, leave_type_id, start_date, end_date, days_requested, reason,
              application_date, status, created_by_user_id)
             VALUES (?, ?, CURDATE(), DATE_ADD(CURDATE(), INTERVAL 1 DAY), 2, 'Test',
              CURDATE(), 'PENDING', ?)",
            [$employeeId, $typeId, $this->testUserId]
        );

        self::assertSame(1, (int) db_fetch_scalar(
            'SELECT COUNT(*) FROM leave_records WHERE id = ? AND status = ?',
            [$recordId, 'PENDING']
        ));
        self::assertSame(20.0, (float) db_fetch_scalar(
            'SELECT remaining_days FROM leave_balances WHERE employee_id = ? AND leave_type_id = ?',
            [$employeeId, $typeId]
        ));
    }

    public function testLeaveDayCalculationExcludesConfiguredHolidaysAndAllocatesAcrossYears(): void
    {
        db_insert(
            "INSERT INTO public_holidays (holiday_date, name, created_by_user_id)
             VALUES ('2026-01-07', 'Test Holiday', ?)",
            [$this->testUserId]
        );

        self::assertSame(4.0, hr_leave_days('2026-01-05', '2026-01-09'));
        self::assertSame(
            [2026 => 2.0, 2027 => 3.0],
            hr_leave_days_by_year('2026-12-30', '2027-01-05')
        );
    }

    public function testLeaveBalanceRejectsNegativeAndOverdrawnValues(): void
    {
        $this->expectException(DomainException::class);
        hr_leave_balance_upsert(1, 1, 2026, 10, 0, 0, 0, 11, $this->testUserId);
    }

    public function testDisciplinaryCaseAndHistoryPersist(): void
    {
        $employeeId = $this->employeeId();
        $categoryId = (int) db_insert(
            'INSERT INTO disciplinary_categories (name) VALUES (?)',
            ['Test Category ' . bin2hex(random_bytes(4))]
        );
        $reference = hr_case_reference();
        $nextReference = hr_case_reference();
        self::assertMatchesRegularExpression('/^DISC-\d{4}-\d{4}$/', $reference);
        self::assertNotSame($reference, $nextReference);
        $caseId = (int) db_insert(
            "INSERT INTO disciplinary_cases
             (case_reference, employee_id, incident_date, reported_date, category_id,
              incident_description, status, created_by_user_id)
             VALUES (?, ?, CURDATE(), CURDATE(), ?, 'Test incident', 'REPORTED', ?)",
            [$reference, $employeeId, $categoryId, $this->testUserId]
        );
        db_insert(
            "INSERT INTO disciplinary_case_status_history
             (case_id, previous_status, new_status, changed_by_user_id)
             VALUES (?, NULL, 'REPORTED', ?)",
            [$caseId, $this->testUserId]
        );

        self::assertSame(1, (int) db_fetch_scalar(
            'SELECT COUNT(*) FROM disciplinary_case_status_history WHERE case_id = ?',
            [$caseId]
        ));
    }

    public function testTrainingProgrammeAndUniqueAssignmentPersist(): void
    {
        $employeeId = $this->employeeId();
        $programmeId = (int) db_insert(
            "INSERT INTO training_programmes
             (title, status, created_by_user_id)
             VALUES (?, 'PLANNED', ?)",
            ['Test Programme ' . bin2hex(random_bytes(4)), $this->testUserId]
        );
        db_insert(
            "INSERT INTO employee_training_assignments
             (training_programme_id, employee_id, assigned_by_user_id)
             VALUES (?, ?, ?)",
            [$programmeId, $employeeId, $this->testUserId]
        );

        self::assertSame(1, (int) db_fetch_scalar(
            'SELECT COUNT(*) FROM employee_training_assignments
             WHERE training_programme_id = ? AND employee_id = ?',
            [$programmeId, $employeeId]
        ));
    }

    public function testTrainingParticipantSelectionCombinesSourcesAndExclusions(): void
    {
        self::assertSame(['Probation Training', 'Basic Training'], hr_training_categories());
        $departmentOne = (int) db_fetch_scalar("SELECT id FROM departments WHERE code = 'TST'");
        $departmentTwo = (int) db_insert(
            'INSERT INTO departments (name, code) VALUES (?, ?)',
            ['Training Selection ' . bin2hex(random_bytes(3)), 'TR' . strtoupper(bin2hex(random_bytes(2)))]
        );
        $insertEmployee = static function (string $status, int $departmentId): int {
            return (int) db_insert(
                'INSERT INTO employees
                 (employee_number, first_name, last_name, gender, department_id, employment_status)
                 VALUES (?, ?, ?, ?, ?, ?)',
                [
                    'TRN-' . strtoupper(bin2hex(random_bytes(4))),
                    'Selection',
                    $status,
                    'OTHER',
                    $departmentId,
                    $status,
                ]
            );
        };
        $active = $insertEmployee('ACTIVE', $departmentOne);
        $probation = $insertEmployee('PROBATION', $departmentTwo);
        $leave = $insertEmployee('ON_LEAVE', $departmentOne);
        $suspended = $insertEmployee('SUSPENDED', $departmentTwo);

        self::assertContains('ACTIVE', hr_training_eligible_statuses());
        self::assertContains('PROBATION', hr_training_eligible_statuses());
        self::assertNotContains('SUSPENDED', hr_training_eligible_statuses());

        $participants = hr_training_resolve_participants(
            false,
            [$departmentOne, $departmentTwo],
            ['PROBATION'],
            [$active],
            [$leave]
        );
        $ids = array_map(static fn(array $employee): int => (int) $employee['id'], $participants);
        sort($ids);
        $expected = [$active, $probation];
        sort($expected);
        self::assertSame($expected, $ids);
        self::assertCount(count(array_unique($ids)), $ids);

        try {
            hr_training_resolve_participants(false, [], [], [$suspended], []);
            self::fail('Ineligible employees must not be selectable.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('not eligible', $exception->getMessage());
        }

        $probationOnly = hr_training_resolve_participants(
            true,
            [],
            [],
            [],
            [],
            'Probation Training'
        );
        $probationOnlyIds = array_map(static fn(array $employee): int => (int) $employee['id'], $probationOnly);
        self::assertContains($probation, $probationOnlyIds);
        self::assertNotContains($active, $probationOnlyIds);
        self::assertNotContains($leave, $probationOnlyIds);

        try {
            hr_training_resolve_participants(
                false,
                [],
                [],
                [$active],
                [],
                'Probation Training'
            );
            self::fail('A non-probation employee must not be selectable for Probation Training.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('not eligible', $exception->getMessage());
        }
    }

    public function testApprovedFutureProbationConfirmationAppliesOnlyWhenDueAndPreservesHistory(): void
    {
        $tomorrow = (string) db_fetch_scalar('SELECT DATE_ADD(CURDATE(), INTERVAL 1 DAY)');
        $records = $this->probationConfirmation('Probation Training', 'SUCCESSFUL_COMPLETION', 'APPROVED', $tomorrow);

        self::assertSame(0, hr_apply_due_probation_confirmations());
        self::assertSame('PROBATION', db_fetch_scalar(
            'SELECT employment_status FROM employees WHERE id = ?',
            [$records['employee_id']]
        ));
        self::assertSame('PROBATION', db_fetch_scalar(
            'SELECT contract_type FROM employees WHERE id = ?',
            [$records['employee_id']]
        ));

        db_execute(
            'UPDATE probation_confirmations SET effective_date = CURDATE() WHERE id = ?',
            [$records['confirmation_id']]
        );
        self::assertSame(1, hr_apply_due_probation_confirmations());
        self::assertSame('ACTIVE', db_fetch_scalar(
            'SELECT employment_status FROM employees WHERE id = ?',
            [$records['employee_id']]
        ));
        self::assertSame('PERMANENT', db_fetch_scalar(
            'SELECT contract_type FROM employees WHERE id = ?',
            [$records['employee_id']]
        ));
        self::assertSame(1, (int) db_fetch_scalar(
            "SELECT COUNT(*) FROM employee_status_history
             WHERE employee_id = ? AND previous_status = 'PROBATION' AND new_status = 'ACTIVE'",
            [$records['employee_id']]
        ));
        self::assertSame(1, (int) db_fetch_scalar(
            "SELECT COUNT(*) FROM contracts
             WHERE employee_id = ? AND contract_type = 'PERMANENT' AND start_date = CURDATE()",
            [$records['employee_id']]
        ));
        self::assertSame(1, (int) db_fetch_scalar(
            "SELECT COUNT(*) FROM probation_confirmations
             WHERE id = ? AND applied_at IS NOT NULL AND application_message IS NULL",
            [$records['confirmation_id']]
        ));
        self::assertSame(0, hr_apply_due_probation_confirmations());
        self::assertSame(2, (int) db_fetch_scalar(
            'SELECT COUNT(*) FROM employee_status_history WHERE employee_id = ?',
            [$records['employee_id']]
        ));
    }

    public function testFailedBasicAndRejectedProbationConfirmationsDoNotChangeEmployeeStatus(): void
    {
        $failed = $this->probationConfirmation('Probation Training', 'UNSUCCESSFUL');
        $basic = $this->probationConfirmation('Basic Training', 'SUCCESSFUL_COMPLETION');
        $rejected = $this->probationConfirmation(
            'Probation Training',
            'SUCCESSFUL_COMPLETION',
            'REJECTED'
        );
        $missingReviewer = $this->probationConfirmation();
        db_execute(
            'UPDATE probation_confirmations SET reviewed_by_user_id = NULL WHERE id = ?',
            [$missingReviewer['confirmation_id']]
        );

        self::assertSame(0, hr_apply_due_probation_confirmations());
        foreach ([$failed, $basic, $rejected, $missingReviewer] as $records) {
            self::assertSame('PROBATION', db_fetch_scalar(
                'SELECT employment_status FROM employees WHERE id = ?',
                [$records['employee_id']]
            ));
            self::assertSame('PROBATION', db_fetch_scalar(
                'SELECT contract_type FROM employees WHERE id = ?',
                [$records['employee_id']]
            ));
        }
        self::assertNotEmpty(db_fetch_scalar(
            'SELECT application_message FROM probation_confirmations WHERE id = ?',
            [$failed['confirmation_id']]
        ));
        self::assertNotEmpty(db_fetch_scalar(
            'SELECT application_message FROM probation_confirmations WHERE id = ?',
            [$basic['confirmation_id']]
        ));
        self::assertNotEmpty(db_fetch_scalar(
            'SELECT application_message FROM probation_confirmations WHERE id = ?',
            [$missingReviewer['confirmation_id']]
        ));
        self::assertNull(db_fetch_scalar(
            'SELECT applied_at FROM probation_confirmations WHERE id = ?',
            [$rejected['confirmation_id']]
        ));
    }

    public function testTrainingOutcomeAwardAndHistoryAreStoredWithoutPaymentSideEffects(): void
    {
        $employeeId = $this->employeeId();
        $programmeId = (int) db_insert(
            'INSERT INTO training_programmes (title, created_by_user_id) VALUES (?, ?)',
            ['Outcome programme ' . bin2hex(random_bytes(4)), $this->testUserId]
        );
        $assignmentId = (int) db_insert(
            "INSERT INTO employee_training_assignments
             (training_programme_id, employee_id, participation_status, training_outcome,
              performance_score, review_status, assigned_by_user_id)
             VALUES (?, ?, 'COMPLETED', 'DISTINCTION', 95.50, 'APPROVED', ?)",
            [$programmeId, $employeeId, $this->testUserId]
        );
        $awardId = (int) db_insert(
            "INSERT INTO training_awards
             (assignment_id, award_type, reason, monetary_amount, award_date, status,
              requested_by_user_id, reviewed_by_user_id, reviewed_at)
             VALUES (?, 'Special achievement award', 'Excellent result', 250000,
                     CURDATE(), 'APPROVED', ?, ?, NOW())",
            [$assignmentId, $this->testUserId, $this->testUserId]
        );
        db_insert(
            'INSERT INTO training_review_history
             (assignment_id, event_type, previous_status, new_status, details, changed_by_user_id)
             VALUES (?, ?, ?, ?, ?, ?)',
            [$assignmentId, 'AWARD_APPROVED', 'PENDING', 'APPROVED', 'Approved test award', $this->testUserId]
        );

        self::assertSame('APPROVED', db_fetch_scalar('SELECT status FROM training_awards WHERE id = ?', [$awardId]));
        self::assertSame('DISTINCTION', db_fetch_scalar(
            'SELECT training_outcome FROM employee_training_assignments WHERE id = ?',
            [$assignmentId]
        ));
        self::assertSame(0, (int) db_fetch_scalar(
            'SELECT COUNT(*) FROM employee_allowances WHERE employee_id = ?',
            [$employeeId]
        ));
        self::assertSame(1, (int) db_fetch_scalar(
            "SELECT COUNT(*) FROM training_review_history
             WHERE assignment_id = ? AND event_type = 'AWARD_APPROVED'",
            [$assignmentId]
        ));
    }

    public function testEmployeeDocumentAndExpiryMetadataPersist(): void
    {
        $employeeId = $this->employeeId();
        $categoryId = (int) db_insert(
            'INSERT INTO employee_document_categories (name) VALUES (?)',
            ['Test Document ' . bin2hex(random_bytes(4))]
        );
        $documentId = (int) db_insert(
            "INSERT INTO employee_documents
             (employee_id, category_id, title, file_path, original_file_name,
              upload_date, uploaded_by_user_id, expiry_date, status)
             VALUES (?, ?, 'Test Document', 'documents/test.pdf', 'test.pdf',
              CURDATE(), ?, DATE_ADD(CURDATE(), INTERVAL 30 DAY), 'ACTIVE')",
            [$employeeId, $categoryId, $this->testUserId]
        );

        self::assertSame(1, (int) db_fetch_scalar(
            'SELECT COUNT(*) FROM employee_documents WHERE id = ? AND status = ?',
            [$documentId, 'ACTIVE']
        ));
    }

    public function testSalaryBandChangesDoNotRewriteEmployeeSalaryOrSalaryHistory(): void
    {
        $gradeId = (int) db_insert(
            'INSERT INTO job_grades (name, level, min_salary, max_salary) VALUES (?, ?, ?, ?)',
            ['History Grade ' . bin2hex(random_bytes(4)), 90, 1000, 2000]
        );
        $employeeId = (int) db_insert(
            "INSERT INTO employees
             (employee_number, first_name, last_name, gender, job_grade_id, basic_salary)
             VALUES (?, 'History', 'Fixture', 'OTHER', ?, 1500)",
            ['HIST-' . substr(bin2hex(random_bytes(5)), 0, 10), $gradeId]
        );
        $historyId = (int) db_insert(
            "INSERT INTO salary_history
             (employee_id, previous_salary, new_salary, effective_date, reason, changed_by_user_id)
             VALUES (?, 0, 1500, '2026-01-15', 'Initial salary', ?)",
            [$employeeId, $this->testUserId]
        );

        db_execute('UPDATE job_grades SET min_salary = 1600, max_salary = 2400 WHERE id = ?', [$gradeId]);

        self::assertSame(1500.0, (float) db_fetch_scalar(
            'SELECT basic_salary FROM employees WHERE id = ?',
            [$employeeId]
        ));
        self::assertSame('2026-01-15', db_fetch_scalar(
            'SELECT effective_date FROM salary_history WHERE id = ?',
            [$historyId]
        ));
        self::assertSame(1500.0, (float) db_fetch_scalar(
            'SELECT new_salary FROM salary_history WHERE id = ?',
            [$historyId]
        ));
    }
}
