<?php

final class DatabaseSchemaTest extends DatabaseTestCase
{
    public function testDatabaseAndMigrationsAreTestScopedAndPresent(): void
    {
        self::assertStringEndsWith('_test', DB_NAME);
        self::assertSame(
            1,
            (int) db_fetch_scalar(
                'SELECT COUNT(*) FROM schema_migrations WHERE version = ?',
                ['028_create_attendance_management']
            )
        );
        self::assertSame(
            1,
            (int) db_fetch_scalar(
                'SELECT COUNT(*) FROM schema_migrations WHERE version = ?',
                ['029_create_hr_management_modules']
            )
        );
        self::assertSame(
            1,
            (int) db_fetch_scalar(
                'SELECT COUNT(*) FROM schema_migrations WHERE version = ?',
                ['031_configurable_disciplinary_case_statuses']
            )
        );
        self::assertSame(
            1,
            (int) db_fetch_scalar(
                'SELECT COUNT(*) FROM schema_migrations WHERE version = ?',
                ['032_consolidate_salary_tax_rules']
            )
        );
        self::assertSame(
            1,
            (int) db_fetch_scalar(
                'SELECT COUNT(*) FROM schema_migrations WHERE version = ?',
                ['033_unique_salary_tax_rule_bands']
            )
        );
        self::assertSame(
            1,
            (int) db_fetch_scalar(
                'SELECT COUNT(*) FROM schema_migrations WHERE version = ?',
                ['034_add_hr_profile_photos']
            )
        );
        self::assertSame(
            1,
            (int) db_fetch_scalar(
                'SELECT COUNT(*) FROM schema_migrations WHERE version = ?',
                ['035_training_outcomes_and_awards']
            )
        );
        self::assertSame(
            1,
            (int) db_fetch_scalar(
                'SELECT COUNT(*) FROM schema_migrations WHERE version = ?',
                ['036_probation_training_confirmations']
            )
        );
        self::assertSame(
            1,
            (int) db_fetch_scalar(
                'SELECT COUNT(*) FROM schema_migrations WHERE version = ?',
                ['041_advance_reconciliation']
            )
        );
        self::assertSame(
            1,
            (int) db_fetch_scalar(
                'SELECT COUNT(*) FROM schema_migrations WHERE version = ?',
                ['043_create_user_preferences']
            )
        );
        self::assertContains('profile_photo_path', array_column(db_fetch_all('SHOW COLUMNS FROM users'), 'Field'));
        self::assertContains('preference_key', array_column(db_fetch_all('SHOW COLUMNS FROM user_preferences'), 'Field'));
        self::assertContains(
            'PRIMARY',
            array_column(db_fetch_all('SHOW INDEX FROM user_preferences'), 'Key_name')
        );
        self::assertSame(
            1,
            (int) db_fetch_scalar(
                'SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS
                 WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = ?',
                ['fk_user_preferences_user']
            )
        );
        $companyColumns = array_column(db_fetch_all('SHOW COLUMNS FROM company'), 'Field');
        self::assertContains('working_days', $companyColumns);
        self::assertContains('document_expiry_warning_days', $companyColumns);
        self::assertSame(
            1,
            (int) db_fetch_scalar(
                "SELECT COUNT(*) FROM information_schema.tables
                 WHERE table_schema = DATABASE() AND table_name = 'contract_templates'"
            )
        );
    }

    public function testFinancialIdempotencyIndexesExist(): void
    {
        $paymentIndexes = db_fetch_all('SHOW INDEX FROM salary_payments');
        $repaymentIndexes = db_fetch_all('SHOW INDEX FROM advance_repayments');

        self::assertContains(
            'uq_salary_payments_payroll_entry',
            array_column($paymentIndexes, 'Key_name')
        );
        self::assertContains(
            'uq_advance_repayments_payroll_entry',
            array_column($repaymentIndexes, 'Key_name')
        );
        self::assertContains(
            'uq_advance_repayments_reference',
            array_column($repaymentIndexes, 'Key_name')
        );
        $repaymentColumns = array_column(db_fetch_all('SHOW COLUMNS FROM advance_repayments'), 'Field');
        self::assertContains('transaction_reference', $repaymentColumns);
        self::assertContains('reversed_at', $repaymentColumns);
        $advanceStatus = db_fetch_one("SHOW COLUMNS FROM salary_advances LIKE 'status'");
        self::assertStringContainsString('PARTIALLY_PAID', $advanceStatus['Type']);
        $advanceColumns = array_column(db_fetch_all('SHOW COLUMNS FROM salary_advances'), 'Field');
        self::assertContains('cancelled_by_user_id', $advanceColumns);
        self::assertContains('cancellation_reason', $advanceColumns);
        $periodStatus = db_fetch_one("SHOW COLUMNS FROM payroll_periods LIKE 'status'");
        self::assertStringContainsString('CANCELLED', $periodStatus['Type']);
        $paymentColumns = array_column(db_fetch_all('SHOW COLUMNS FROM salary_payments'), 'Field');
        self::assertContains('status', $paymentColumns);
        self::assertContains('voided_at', $paymentColumns);
    }

    public function testPayrollTaxConfigurationSchemaExists(): void
    {
        self::assertSame(
            1,
            (int) db_fetch_scalar(
                "SELECT COUNT(*) FROM information_schema.tables
                 WHERE table_schema = DATABASE() AND table_name = 'salary_tax_rules'"
            )
        );
        self::assertSame(
            1,
            (int) db_fetch_scalar(
                "SELECT COUNT(*) FROM information_schema.tables
                 WHERE table_schema = DATABASE() AND table_name = 'employee_payroll_settings'"
            )
        );
        $entryColumns = array_column(db_fetch_all('SHOW COLUMNS FROM payroll_entries'), 'Field');
        $taxRuleColumns = array_column(db_fetch_all('SHOW COLUMNS FROM salary_tax_rules'), 'Field');
        $settingsColumns = array_column(db_fetch_all('SHOW COLUMNS FROM employee_payroll_settings'), 'Field');
        $taxRateColumn = db_fetch_one("SHOW COLUMNS FROM salary_tax_rules LIKE 'tax_rate'");
        self::assertContains('taxable_allowances', $entryColumns);
        self::assertContains('taxable_earnings', $entryColumns);
        self::assertContains('paye', $entryColumns);
        self::assertContains('employee_nssf', $entryColumns);
        self::assertContains('employer_nssf', $entryColumns);
        self::assertContains('description', $taxRuleColumns);
        self::assertContains('tax_applicability', $settingsColumns);
        self::assertStringContainsString('tinyint', strtolower((string) $taxRateColumn['Type']));
        self::assertContains(
            'uq_salary_tax_rule_band',
            array_column(db_fetch_all('SHOW INDEX FROM salary_tax_rules'), 'Key_name')
        );
    }

    public function testSalaryTaxBandIdentityIsUnique(): void
    {
        $taxType = 'TEST_' . strtoupper(bin2hex(random_bytes(5)));
        $rule = [
            'name' => 'Unique tax band test',
            'tax_type' => $taxType,
            'tax_level' => 1,
            'minimum_taxable_amount' => 0,
            'tax_rate' => 5,
            'calculation_base' => 'BASIC_PAY',
            'effective_date' => '2026-01-01',
            'is_active' => 1,
        ];
        db_insert(
            "INSERT INTO salary_tax_rules
             (name, tax_type, tax_level, minimum_taxable_amount, tax_rate,
              calculation_base, effective_date, is_active)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
            array_values($rule)
        );

        $this->expectException(PDOException::class);
        db_insert(
            "INSERT INTO salary_tax_rules
             (name, tax_type, tax_level, minimum_taxable_amount, tax_rate,
              calculation_base, effective_date, is_active)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
            array_values($rule)
        );
    }

    public function testAttendanceManagementSchemaExists(): void
    {
        foreach (['attendance_records', 'attendance_imports', 'attendance_import_rows'] as $table) {
            self::assertSame(
                1,
                (int) db_fetch_scalar(
                    "SELECT COUNT(*) FROM information_schema.tables
                     WHERE table_schema = DATABASE() AND table_name = ?",
                    [$table]
                )
            );
        }

        $recordColumns = array_column(db_fetch_all('SHOW COLUMNS FROM attendance_records'), 'Field');
        self::assertContains('employee_id', $recordColumns);
        self::assertContains('attendance_date', $recordColumns);
        self::assertContains('shift', $recordColumns);
        self::assertContains('status', $recordColumns);
        self::assertContains('source', $recordColumns);
    }

    public function testTrainingOutcomeAndAwardSchemaExists(): void
    {
        $assignmentColumns = array_column(db_fetch_all('SHOW COLUMNS FROM employee_training_assignments'), 'Field');
        foreach ([
            'department_name_snapshot',
            'position_title_snapshot',
            'employment_status_snapshot',
            'training_outcome',
            'performance_score',
            'management_remarks',
            'strengths',
            'improvement_areas',
            'follow_up_action',
            'review_status',
            'reviewed_by_user_id',
        ] as $column) {
            self::assertContains($column, $assignmentColumns);
        }
        foreach (['training_awards', 'training_review_history'] as $table) {
            self::assertSame(
                1,
                (int) db_fetch_scalar(
                    'SELECT COUNT(*) FROM information_schema.tables
                     WHERE table_schema = DATABASE() AND table_name = ?',
                    [$table]
                )
            );
        }
    }

    public function testProbationConfirmationSchemaPreservesTrainingCategoryHistory(): void
    {
        $assignmentColumns = array_column(db_fetch_all('SHOW COLUMNS FROM employee_training_assignments'), 'Field');
        self::assertContains('training_category_snapshot', $assignmentColumns);
        self::assertSame(
            1,
            (int) db_fetch_scalar(
                "SELECT COUNT(*) FROM information_schema.tables
                 WHERE table_schema = DATABASE() AND table_name = 'probation_confirmations'"
            )
        );
        $confirmationColumns = array_column(db_fetch_all('SHOW COLUMNS FROM probation_confirmations'), 'Field');
        foreach ([
            'assignment_id',
            'status',
            'effective_date',
            'requested_by_user_id',
            'reviewed_by_user_id',
            'reviewed_at',
            'applied_at',
            'application_message',
        ] as $column) {
            self::assertContains($column, $confirmationColumns);
        }
        self::assertContains(
            'uq_probation_confirmations_assignment',
            array_column(db_fetch_all('SHOW INDEX FROM probation_confirmations'), 'Key_name')
        );
    }

    public function testDisciplinaryCaseStatusesAreConfigurable(): void
    {
        self::assertSame(
            1,
            (int) db_fetch_scalar(
                "SELECT COUNT(*) FROM information_schema.tables
                 WHERE table_schema = DATABASE() AND table_name = 'disciplinary_case_statuses'"
            )
        );
        self::assertGreaterThanOrEqual(
            7,
            (int) db_fetch_scalar('SELECT COUNT(*) FROM disciplinary_case_statuses WHERE is_active = 1')
        );
        $statusColumn = db_fetch_one("SHOW COLUMNS FROM disciplinary_cases LIKE 'status'");
        self::assertStringContainsString('varchar', strtolower((string) ($statusColumn['Type'] ?? '')));
    }

    public function testAssignmentAndEmployeeHistoryConstraintsExist(): void
    {
        $allowanceIndexes = array_column(db_fetch_all('SHOW INDEX FROM employee_allowances'), 'Key_name');
        $deductionIndexes = array_column(db_fetch_all('SHOW INDEX FROM employee_deductions'), 'Key_name');

        self::assertContains('uq_employee_allowances_active_type', $allowanceIndexes);
        self::assertContains('uq_employee_deductions_active_type', $deductionIndexes);
        self::assertSame(
            'RESTRICT',
            db_fetch_scalar(
                'SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS
                 WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = ?',
                ['fk_salary_history_emp_restrict']
            )
        );

        $schema = file_get_contents(dirname(__DIR__, 2) . '/database/schema.sql');
        self::assertIsString($schema);
        self::assertDoesNotMatchRegularExpression('/^\s*DROP\s+TABLE/im', $schema);
        self::assertStringNotContainsString('FOREIGN_KEY_CHECKS = 0', $schema);
    }

    public function testCodeSequencesAndIdentityUniquenessExist(): void
    {
        self::assertSame(
            1,
            (int) db_fetch_scalar(
                "SELECT COUNT(*) FROM information_schema.tables
                 WHERE table_schema = DATABASE() AND table_name = 'code_sequences'"
            )
        );
        $employeeIndexes = array_column(db_fetch_all('SHOW INDEX FROM employees'), 'Key_name');
        self::assertContains('uq_employees_phone_normalized', $employeeIndexes);
        self::assertContains('uq_employees_email_normalized', $employeeIndexes);

        $employeeNumber = 'ID-' . strtoupper(bin2hex(random_bytes(5)));
        db_insert(
            "INSERT INTO employees (employee_number, first_name, last_name, gender, phone, email)
             VALUES (?, 'Identity', 'Fixture', 'OTHER', '+256701111111', 'identity@example.test')",
            [$employeeNumber]
        );
        $this->expectException(PDOException::class);
        db_insert(
            "INSERT INTO employees (employee_number, first_name, last_name, gender, phone)
             VALUES (?, 'Duplicate', 'Fixture', 'OTHER', '256 701 111 111')",
            ['ID-' . strtoupper(bin2hex(random_bytes(5)))]
        );
    }

    public function testActiveAllowanceAssignmentIsUniqueButEndedAssignmentsRemainHistorical(): void
    {
        $employeeId = db_insert(
            "INSERT INTO employees (employee_number, first_name, last_name, gender) VALUES (?, 'Allowance', 'Fixture', 'OTHER')",
            ['ASG-' . strtoupper(bin2hex(random_bytes(4)))]
        );
        $typeId = db_insert(
            'INSERT INTO allowance_types (name, code) VALUES (?, ?)',
            ['Assignment test allowance', 'AA' . strtoupper(bin2hex(random_bytes(3)))]
        );

        for ($i = 0; $i < 2; $i++) {
            db_insert(
                'INSERT INTO employee_allowances
                 (employee_id, allowance_type_id, amount, effective_date, is_active, created_by_user_id)
                 VALUES (?, ?, 100, ?, 0, ?)',
                [$employeeId, $typeId, '2026-01-01', $this->testUserId]
            );
        }
        db_insert(
            'INSERT INTO employee_allowances
             (employee_id, allowance_type_id, amount, effective_date, is_active, created_by_user_id)
             VALUES (?, ?, 100, ?, 1, ?)',
            [$employeeId, $typeId, '2026-01-01', $this->testUserId]
        );

        $this->expectException(PDOException::class);
        db_insert(
            'INSERT INTO employee_allowances
             (employee_id, allowance_type_id, amount, effective_date, is_active, created_by_user_id)
             VALUES (?, ?, 200, ?, 1, ?)',
            [$employeeId, $typeId, '2026-02-01', $this->testUserId]
        );
    }

    public function testActiveDeductionAssignmentIsUnique(): void
    {
        $employeeId = db_insert(
            "INSERT INTO employees (employee_number, first_name, last_name, gender) VALUES (?, 'Deduction', 'Fixture', 'OTHER')",
            ['ASG-' . strtoupper(bin2hex(random_bytes(4)))]
        );
        $typeId = db_insert(
            'INSERT INTO deduction_types (name, code) VALUES (?, ?)',
            ['Assignment test deduction', 'AD' . strtoupper(bin2hex(random_bytes(3)))]
        );
        db_insert(
            'INSERT INTO employee_deductions
             (employee_id, deduction_type_id, amount, effective_date, created_by_user_id)
             VALUES (?, ?, 100, ?, ?)',
            [$employeeId, $typeId, '2026-01-01', $this->testUserId]
        );

        $this->expectException(PDOException::class);
        db_insert(
            'INSERT INTO employee_deductions
             (employee_id, deduction_type_id, amount, effective_date, created_by_user_id)
             VALUES (?, ?, 200, ?, ?)',
            [$employeeId, $typeId, '2026-02-01', $this->testUserId]
        );
    }
}
