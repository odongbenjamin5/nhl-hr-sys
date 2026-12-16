<?php

final class PayrollCalculationTest extends DatabaseTestCase
{
    private int $employeeId;
    private array $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $employeeNumber = 'TEST-' . strtoupper(bin2hex(random_bytes(5)));
        $this->employeeId = db_insert(
            "INSERT INTO employees (employee_number, first_name, last_name, gender, basic_salary)
             VALUES (?, 'Payroll', 'Fixture', 'OTHER', 0)",
            [$employeeNumber]
        );
        $this->employee = db_fetch_one('SELECT * FROM employees WHERE id = ?', [$this->employeeId]);

        db_insert(
            'INSERT INTO salary_history (employee_id, previous_salary, new_salary, effective_date, reason, changed_by_user_id)
             VALUES (?, 0, 1000000, ?, ?, ?)',
            [$this->employeeId, '2026-01-01', 'Test effective salary', $this->testUserId]
        );
        db_insert(
            'INSERT INTO salary_history (employee_id, previous_salary, new_salary, effective_date, reason, changed_by_user_id)
             VALUES (?, 1000000, 1200000, ?, ?, ?)',
            [$this->employeeId, '2027-01-01', 'Future test salary', $this->testUserId]
        );
        db_insert(
            'INSERT INTO employee_status_history (employee_id, previous_status, new_status, effective_date, changed_by_user_id)
             VALUES (?, NULL, ?, ?, ?)',
            [$this->employeeId, 'ACTIVE', '2026-01-01', $this->testUserId]
        );
        db_insert(
            'INSERT INTO employee_status_history (employee_id, previous_status, new_status, effective_date, changed_by_user_id)
             VALUES (?, ?, ?, ?, ?)',
            [$this->employeeId, 'ACTIVE', 'ON_LEAVE', '2027-01-01', $this->testUserId]
        );
    }

    public function testSalaryAndStatusUseTheirEffectiveDates(): void
    {
        self::assertSame('ACTIVE', employee_status_as_of($this->employee, '2026-12-31'));
        self::assertSame('ON_LEAVE', employee_status_as_of($this->employee, '2027-01-01'));
        self::assertSame(1000000.0, employee_salary_as_of($this->employee, '2026-12-31'));
        self::assertSame(1200000.0, employee_salary_as_of($this->employee, '2027-01-01'));
    }

    public function testInactiveEmployeeIsNotEligibleForPayroll(): void
    {
        foreach (['SUSPENDED', 'RESIGNED', 'TERMINATED', 'RETIRED'] as $inactiveStatus) {
            db_insert(
                'INSERT INTO employee_status_history (employee_id, previous_status, new_status, effective_date, changed_by_user_id)
                 VALUES (?, ?, ?, ?, ?)',
                [$this->employeeId, 'ACTIVE', $inactiveStatus, '2026-12-01', $this->testUserId]
            );

            self::assertFalse(is_eligible_for_payroll($this->employee, 12, 2026), "$inactiveStatus employees must not be eligible for payroll.");
        }
    }

    public function testPayrollCalculationCombinesEffectivePayAndDeductions(): void
    {
        $codeSuffix = strtoupper(bin2hex(random_bytes(4)));
        $allowanceTypeId = db_insert(
            'INSERT INTO allowance_types (name, code, default_amount) VALUES (?, ?, ?)',
            ['Test allowance', 'TA' . $codeSuffix, 100000]
        );
        db_insert(
            'INSERT INTO employee_allowances (employee_id, allowance_type_id, amount, effective_date, created_by_user_id)
             VALUES (?, ?, ?, ?, ?)',
            [$this->employeeId, $allowanceTypeId, 100000, '2026-01-01', $this->testUserId]
        );

        $fixedTypeId = db_insert(
            "INSERT INTO deduction_types (name, code, calculation_method, default_amount)
             VALUES (?, ?, 'FIXED', ?)",
            ['Test fixed deduction', 'TF' . $codeSuffix, 20000]
        );
        db_insert(
            'INSERT INTO employee_deductions (employee_id, deduction_type_id, amount, effective_date, created_by_user_id)
             VALUES (?, ?, ?, ?, ?)',
            [$this->employeeId, $fixedTypeId, 20000, '2026-01-01', $this->testUserId]
        );

        $percentageTypeId = db_insert(
            "INSERT INTO deduction_types (name, code, calculation_method, default_percentage)
             VALUES (?, ?, 'PERCENTAGE', ?)",
            ['Test percentage deduction', 'TP' . $codeSuffix, 10]
        );
        db_insert(
            'INSERT INTO employee_deductions (employee_id, deduction_type_id, amount, percentage, effective_date, created_by_user_id)
             VALUES (?, ?, 0, ?, ?, ?)',
            [$this->employeeId, $percentageTypeId, 10, '2026-01-01', $this->testUserId]
        );

        $advanceId = db_insert(
            "INSERT INTO salary_advances
             (employee_id, amount, date_issued, repayment_amount, repayment_start_date, repayment_periods,
              total_repaid, outstanding_balance, reason, status, issued_by_user_id)
             VALUES (?, 100000, '2026-11-01', 50000, '2026-12-01', 2, 0, 100000, 'Test advance', 'ACTIVE', ?)",
            [$this->employeeId, $this->testUserId]
        );
        db_insert(
            "INSERT INTO advance_repayments
             (salary_advance_id, amount, repayment_date, transaction_reference, status, recorded_by_user_id)
             VALUES (?, 70000, '2026-11-15', ?, 'POSTED', ?)",
            [$advanceId, 'TEST-' . strtoupper(bin2hex(random_bytes(12))), $this->testUserId]
        );
        reconcile_salary_advance($advanceId);

        $result = calculate_payroll_entry($this->employee, 12, 2026);

        self::assertSame(1000000.0, $result['basic_salary']);
        self::assertSame(100000.0, $result['total_allowances']);
        self::assertSame(1100000.0, $result['gross_salary']);
        self::assertSame(130000.0, $result['total_deductions']);
        self::assertSame(30000.0, $result['advance_deduction']);
        self::assertSame(940000.0, $result['net_salary']);
    }

    public function testOnlyApprovedDisciplinaryDeductionIsLoadedAndRecalculationDoesNotDuplicateIt(): void
    {
        $deductionTypeId = db_fetch_scalar("SELECT id FROM deduction_types WHERE code = 'DISCIPLINARY'");
        self::assertNotNull($deductionTypeId);
        $approvedActionId = $this->createDisciplinaryAction('MONETARY_DEDUCTION', 'APPROVED');
        $pendingActionId = $this->createDisciplinaryAction('MONETARY_DEDUCTION', 'PENDING');

        foreach ([
            $approvedActionId => 100000,
            $pendingActionId => 50000,
        ] as $actionId => $amount) {
            db_insert(
                'INSERT INTO employee_deductions
                 (employee_id, deduction_type_id, amount, effective_date, end_date, is_active,
                  notes, created_by_user_id, source_disciplinary_action_id)
                 VALUES (?, ?, ?, ?, ?, 0, ?, ?, ?)',
                [
                    $this->employeeId,
                    (int) $deductionTypeId,
                    $amount,
                    '2026-01-01',
                    '2026-01-31',
                    'Disciplinary action #' . $actionId,
                    $this->testUserId,
                    $actionId,
                ]
            );
        }

        $firstCalculation = calculate_payroll_entry($this->employee, 1, 2026);
        $disciplinaryRows = array_values(array_filter(
            $firstCalculation['deductions'],
            static fn(array $deduction): bool => $deduction['code'] === 'DISCIPLINARY'
        ));
        self::assertCount(1, $disciplinaryRows);
        self::assertSame(100000.0, $disciplinaryRows[0]['amount']);
        self::assertSame($approvedActionId, (int) $disciplinaryRows[0]['source_disciplinary_action_id']);
        self::assertSame(100000.0, $firstCalculation['total_deductions']);

        db_execute("UPDATE disciplinary_actions SET status = 'APPLIED' WHERE id = ?", [$approvedActionId]);
        $recalculation = calculate_payroll_entry($this->employee, 1, 2026);
        self::assertCount(1, array_filter(
            $recalculation['deductions'],
            static fn(array $deduction): bool => $deduction['code'] === 'DISCIPLINARY'
        ));
        self::assertSame(100000.0, $recalculation['total_deductions']);

        db_execute("UPDATE disciplinary_actions SET status = 'REVERSED' WHERE id = ?", [$approvedActionId]);
        $afterReversal = calculate_payroll_entry($this->employee, 1, 2026);
        self::assertSame(0.0, $afterReversal['total_deductions']);
    }

    public function testUnpaidSuspensionIsProratedPerMonthAndOverlappingDaysAreCountedOnce(): void
    {
        $firstActionId = $this->createDisciplinaryAction(
            'UNPAID_SUSPENSION',
            'APPROVED',
            ['start_date' => '2026-01-30', 'end_date' => '2026-02-02', 'suspension_days' => 2]
        );
        $this->createDisciplinaryAction(
            'UNPAID_SUSPENSION',
            'APPROVED',
            ['start_date' => '2026-01-30', 'end_date' => '2026-02-02', 'suspension_days' => 2]
        );

        $january = calculate_payroll_entry($this->employee, 1, 2026);
        $february = calculate_payroll_entry($this->employee, 2, 2026);
        $januaryScheduledDays = hr_leave_days('2026-01-01', '2026-01-31');
        $februaryScheduledDays = hr_leave_days('2026-02-01', '2026-02-28');

        self::assertSame(1, $january['unpaid_suspension']['days']);
        self::assertSame(1, $february['unpaid_suspension']['days']);
        self::assertContains($firstActionId, $january['unpaid_suspension']['action_ids']);
        self::assertSame(
            $firstActionId,
            $january['unpaid_suspension']['effects'][0]['action_id']
        );
        self::assertSame(1, $january['unpaid_suspension']['effects'][0]['days']);
        self::assertEqualsWithDelta(
            round(1000000 / $januaryScheduledDays, 2),
            $january['unpaid_suspension']['amount'],
            0.01
        );
        self::assertEqualsWithDelta(
            round(1000000 / $februaryScheduledDays, 2),
            $february['unpaid_suspension']['amount'],
            0.01
        );
        self::assertSame(
            round(1000000 - $january['unpaid_suspension']['amount'], 2),
            $january['basic_salary']
        );
    }

    public function testWarningDoesNotAffectPayrollAndTerminationUsesStatusHistory(): void
    {
        $beforeWarning = calculate_payroll_entry($this->employee, 4, 2026);
        $this->createDisciplinaryAction('WARNING', 'APPROVED', [
            'action_date' => '2026-04-10',
            'warning_level' => 'WRITTEN',
        ]);
        $afterWarning = calculate_payroll_entry($this->employee, 4, 2026);
        foreach (['basic_salary', 'gross_salary', 'total_deductions', 'net_salary'] as $field) {
            self::assertSame($beforeWarning[$field], $afterWarning[$field]);
        }

        $_SESSION['user_id'] = $this->testUserId;
        hr_apply_employee_status_change(
            $this->employeeId,
            'TERMINATED',
            '2026-05-01',
            'Approved disciplinary termination'
        );
        self::assertSame('TERMINATED', employee_status_as_of($this->employee, '2026-05-01'));
        self::assertSame(
            'Approved disciplinary termination',
            db_fetch_scalar('SELECT reason FROM terminations WHERE employee_id = ?', [$this->employeeId])
        );
    }

    public function testEndedAssignmentsRemainEffectiveOnlyThroughTheirEndDate(): void
    {
        $codeSuffix = strtoupper(bin2hex(random_bytes(4)));
        $allowanceTypeId = db_insert(
            'INSERT INTO allowance_types (name, code) VALUES (?, ?)',
            ['Ended allowance', 'EA' . $codeSuffix]
        );
        $allowanceId = db_insert(
            'INSERT INTO employee_allowances
             (employee_id, allowance_type_id, amount, effective_date, created_by_user_id)
             VALUES (?, ?, 50000, ?, ?)',
            [$this->employeeId, $allowanceTypeId, '2026-01-01', $this->testUserId]
        );
        db_execute(
            'UPDATE employee_allowances SET is_active = 0, end_date = ? WHERE id = ?',
            ['2026-12-31', $allowanceId]
        );

        $deductionTypeId = db_insert(
            "INSERT INTO deduction_types (name, code, calculation_method, default_amount)
             VALUES (?, ?, 'FIXED', 0)",
            ['Ended deduction', 'ED' . $codeSuffix]
        );
        $deductionId = db_insert(
            'INSERT INTO employee_deductions
             (employee_id, deduction_type_id, amount, effective_date, created_by_user_id)
             VALUES (?, ?, 10000, ?, ?)',
            [$this->employeeId, $deductionTypeId, '2026-01-01', $this->testUserId]
        );
        db_execute(
            'UPDATE employee_deductions SET is_active = 0, end_date = ? WHERE id = ?',
            ['2026-12-31', $deductionId]
        );

        self::assertCount(1, load_employee_allowances($this->employeeId, '2026-12-31'));
        self::assertCount(0, load_employee_allowances($this->employeeId, '2027-01-01'));
        self::assertCount(1, load_employee_deductions($this->employeeId, '2026-12-31'));
        self::assertCount(0, load_employee_deductions($this->employeeId, '2027-01-01'));
    }

    public function testConfiguredTaxRulesUseTaxableAllowancesAndSeparateEmployerNssf(): void
    {
        $codeSuffix = strtoupper(bin2hex(random_bytes(4)));
        $taxableTypeId = db_insert(
            'INSERT INTO allowance_types (name, code, is_taxable, default_amount) VALUES (?, ?, 1, 100000)',
            ['Taxable test allowance', 'TAX' . $codeSuffix]
        );
        $nonTaxableTypeId = db_insert(
            'INSERT INTO allowance_types (name, code, is_taxable, default_amount) VALUES (?, ?, 0, 50000)',
            ['Non-taxable test allowance', 'NTAX' . $codeSuffix]
        );
        db_insert(
            'INSERT INTO employee_allowances (employee_id, allowance_type_id, amount, effective_date, created_by_user_id)
             VALUES (?, ?, 100000, ?, ?)',
            [$this->employeeId, $taxableTypeId, '2026-01-01', $this->testUserId]
        );
        db_insert(
            'INSERT INTO employee_allowances (employee_id, allowance_type_id, amount, effective_date, created_by_user_id)
             VALUES (?, ?, 50000, ?, ?)',
            [$this->employeeId, $nonTaxableTypeId, '2026-01-01', $this->testUserId]
        );

        db_insert(
            "INSERT INTO salary_tax_rules
             (name, tax_type, tax_level, minimum_taxable_amount, tax_rate,
              calculation_base, effective_date, is_active)
             VALUES ('Test PAYE', 'PAYE', 1, 0, 10, 'BASIC_PAY', '2026-01-01', 1)",
            []
        );
        db_insert(
            "INSERT INTO salary_tax_rules
             (name, tax_type, tax_level, minimum_taxable_amount, tax_rate,
              calculation_base, effective_date, is_active)
             VALUES ('Test Employee NSSF', 'NSSF_EMPLOYEE', 1, 0, 5, 'GROSS_EARNINGS', '2026-01-01', 1)",
            []
        );
        db_insert(
            "INSERT INTO salary_tax_rules
             (name, tax_type, tax_level, minimum_taxable_amount, tax_rate,
              calculation_base, effective_date, is_active)
             VALUES ('Test Employer NSSF', 'NSSF_EMPLOYER', 1, 0, 10, 'GROSS_EARNINGS', '2026-01-01', 1)",
            []
        );
        db_insert(
            "INSERT INTO employee_payroll_settings
             (employee_id, paye_applicable, nssf_applicable, effective_date, changed_by_user_id)
             VALUES (?, 1, 1, '2026-01-01', ?)",
            [$this->employeeId, $this->testUserId]
        );

        $result = calculate_payroll_entry($this->employee, 12, 2026);

        self::assertSame(100000.0, $result['taxable_allowances']);
        self::assertSame(50000.0, $result['non_taxable_allowances']);
        self::assertSame(1150000.0, $result['gross_salary']);
        self::assertSame(1100000.0, $result['taxable_earnings']);
        self::assertSame(100000.0, $result['paye']);
        self::assertSame(57500.0, $result['employee_nssf']);
        self::assertSame(115000.0, $result['employer_nssf']);
        self::assertSame(157500.0, $result['total_deductions']);
        self::assertSame(992500.0, $result['net_salary']);
    }

    public function testPayeAndNssfCanBeEnabledOrDisabledIndependently(): void
    {
        foreach (
            [
                ['month' => 1, 'paye' => 1, 'nssf' => 1, 'expectedPaye' => 100000.0, 'expectedNssf' => 50000.0],
                ['month' => 4, 'paye' => 1, 'nssf' => 0, 'expectedPaye' => 100000.0, 'expectedNssf' => 0.0],
                ['month' => 7, 'paye' => 0, 'nssf' => 1, 'expectedPaye' => 0.0, 'expectedNssf' => 50000.0],
                ['month' => 10, 'paye' => 0, 'nssf' => 0, 'expectedPaye' => 0.0, 'expectedNssf' => 0.0],
            ] as $case
        ) {
            db_insert(
                "INSERT INTO employee_payroll_settings
                 (employee_id, paye_applicable, nssf_applicable, effective_date, changed_by_user_id)
                 VALUES (?, ?, ?, ?, ?)",
                [
                    $this->employeeId,
                    $case['paye'],
                    $case['nssf'],
                    sprintf('2026-%02d-01', $case['month']),
                    $this->testUserId,
                ]
            );
        }
        db_insert(
            "INSERT INTO salary_tax_rules
             (name, tax_type, tax_level, minimum_taxable_amount, tax_rate,
              calculation_base, effective_date, is_active)
             VALUES ('PAYE Test', 'PAYE', 1, 0, 10, 'BASIC_PAY', '2026-01-01', 1)",
            []
        );
        db_insert(
            "INSERT INTO salary_tax_rules
             (name, tax_type, tax_level, minimum_taxable_amount, tax_rate,
              calculation_base, effective_date, is_active)
             VALUES ('NSSF Test', 'NSSF_EMPLOYEE', 1, 0, 5, 'GROSS_EARNINGS', '2026-01-01', 1)",
            []
        );

        foreach (
            [
                ['month' => 1, 'paye' => 100000.0, 'nssf' => 50000.0],
                ['month' => 4, 'paye' => 100000.0, 'nssf' => 0.0],
                ['month' => 7, 'paye' => 0.0, 'nssf' => 50000.0],
                ['month' => 10, 'paye' => 0.0, 'nssf' => 0.0],
            ] as $case
        ) {
            $result = calculate_payroll_entry($this->employee, $case['month'], 2026);
            self::assertSame($case['paye'], $result['paye']);
            self::assertSame($case['nssf'], $result['employee_nssf']);
        }
    }

    public function testConfiguredTaxBracketUsesLevelMinimumAndFixedTax(): void
    {
        db_insert(
            "INSERT INTO salary_tax_rules
             (name, tax_type, tax_level, minimum_taxable_amount, maximum_taxable_amount,
              tax_rate, fixed_tax_amount, calculation_base, effective_date, is_active)
             VALUES ('Level 1', 'PAYE', 1, 0, 500000, 10, 0, 'BASIC_PAY', '2026-01-01', 1)",
            []
        );
        db_insert(
            "INSERT INTO salary_tax_rules
             (name, tax_type, tax_level, minimum_taxable_amount, maximum_taxable_amount,
              tax_rate, fixed_tax_amount, calculation_base, effective_date, is_active)
             VALUES ('Level 2', 'PAYE', 2, 500000, 1000000, 20, 50000, 'BASIC_PAY', '2026-01-01', 1)",
            []
        );

        $result = calculate_configured_tax('PAYE', 1000000, 1000000, 1000000, '2026-12-31');

        self::assertSame(150000.0, $result['amount']);
        self::assertSame(2, (int) $result['rule']['tax_level']);
    }

    public function testOptionalCustomStatutoryTaxHonorsThresholdAvoidsDuplicateDeductionAndPreservesSavedSnapshot(): void
    {
        $taxType = 'LOCAL_LEVY_X';
        $taxRuleId = db_insert(
            "INSERT INTO salary_tax_rules
             (name, description, tax_type, tax_level, minimum_taxable_amount,
              tax_rate, calculation_base, effective_date, is_active)
             VALUES ('Local Levy', 'Optional local levy', ?, 1, 1000001, 10, 'BASIC_PAY', '2026-01-01', 1)",
            [$taxType]
        );
        $deductionTypeId = db_insert(
            "INSERT INTO deduction_types
             (name, code, category, is_statutory, calculation_method, default_percentage)
             VALUES ('Local Levy', ?, 'STATUTORY', 1, 'PERCENTAGE', 5)",
            [$taxType]
        );
        db_insert(
            "INSERT INTO employee_deductions
             (employee_id, deduction_type_id, amount, percentage, effective_date, created_by_user_id)
             VALUES (?, ?, 0, 5, '2026-01-01', ?)",
            [$this->employeeId, $deductionTypeId, $this->testUserId]
        );
        db_insert(
            "INSERT INTO employee_payroll_settings
             (employee_id, paye_applicable, nssf_applicable, tax_applicability, effective_date, changed_by_user_id)
             VALUES (?, 0, 0, ?, '2026-01-01', ?)",
            [$this->employeeId, json_encode([$taxType => true]), $this->testUserId]
        );

        $belowThreshold = calculate_payroll_entry($this->employee, 12, 2026);
        self::assertSame(0.0, $belowThreshold['other_statutory_tax_total']);
        self::assertSame(0.0, $belowThreshold['total_deductions']);

        db_execute(
            'UPDATE salary_tax_rules SET minimum_taxable_amount = 900000 WHERE id = ?',
            [$taxRuleId]
        );
        $calculated = calculate_payroll_entry($this->employee, 12, 2026);
        self::assertSame(10000.0, $calculated['other_statutory_tax_total']);
        self::assertSame(10000.0, $calculated['total_deductions']);
        self::assertSame(990000.0, $calculated['net_salary']);
        $taxRows = array_values(array_filter(
            $calculated['deductions'],
            static fn(array $deduction): bool => ($deduction['source'] ?? '') === 'tax_rule'
                && ($deduction['code'] ?? '') === $taxType
        ));
        self::assertCount(1, $taxRows);
        self::assertSame(10, $taxRows[0]['applied_percentage']);

        $periodId = db_insert(
            "INSERT INTO payroll_periods (month, year, status, prepared_by_user_id)
             VALUES (12, 2026, 'APPROVED', ?)",
            [$this->testUserId]
        );
        $savedBreakdown = json_encode(
            ['statutory_taxes' => $calculated['statutory_taxes']],
            JSON_THROW_ON_ERROR
        );
        $savedSnapshot = json_decode($savedBreakdown, true, 512, JSON_THROW_ON_ERROR);
        db_insert(
            "INSERT INTO payroll_entries
             (payroll_period_id, employee_id, payroll_breakdown, deduction_breakdown)
             VALUES (?, ?, ?, ?)",
            [$periodId, $this->employeeId, $savedBreakdown, json_encode($calculated['deductions'])]
        );

        db_execute('UPDATE salary_tax_rules SET tax_rate = 20 WHERE id = ?', [$taxRuleId]);
        $storedSnapshot = json_decode(
            (string) db_fetch_scalar(
                'SELECT payroll_breakdown FROM payroll_entries WHERE payroll_period_id = ?',
                [$periodId]
            ),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $sortSnapshot = static function (array $snapshot) use (&$sortSnapshot): array {
            foreach ($snapshot as $key => $value) {
                if (is_array($value)) $snapshot[$key] = $sortSnapshot($value);
            }
            ksort($snapshot);
            return $snapshot;
        };
        self::assertSame($sortSnapshot($savedSnapshot), $sortSnapshot($storedSnapshot));
        self::assertSame(
            20000.0,
            calculate_payroll_entry($this->employee, 12, 2026)['other_statutory_tax_total']
        );

        db_insert(
            "INSERT INTO employee_payroll_settings
             (employee_id, paye_applicable, nssf_applicable, tax_applicability, effective_date, changed_by_user_id)
             VALUES (?, 0, 0, ?, '2026-12-01', ?)",
            [$this->employeeId, json_encode([$taxType => false]), $this->testUserId]
        );
        $exempt = calculate_payroll_entry($this->employee, 12, 2026);
        self::assertSame(0.0, $exempt['other_statutory_tax_total']);
        self::assertSame(0.0, $exempt['total_deductions']);
    }

    public function testPayrollSettingsChangesDoNotAlterPastPayrollCalculations(): void
    {
        db_insert(
            "INSERT INTO employee_payroll_settings
             (employee_id, paye_applicable, nssf_applicable, effective_date, changed_by_user_id)
             VALUES (?, 1, 1, '2026-01-01', ?)",
            [$this->employeeId, $this->testUserId]
        );
        db_insert(
            "INSERT INTO employee_payroll_settings
             (employee_id, paye_applicable, nssf_applicable, effective_date, changed_by_user_id)
             VALUES (?, 0, 0, '2027-01-01', ?)",
            [$this->employeeId, $this->testUserId]
        );
        db_insert(
            "INSERT INTO salary_tax_rules
             (name, tax_type, tax_level, minimum_taxable_amount, tax_rate,
              calculation_base, effective_date, is_active)
             VALUES ('Historical PAYE', 'PAYE', 1, 0, 10, 'BASIC_PAY', '2026-01-01', 1)",
            []
        );
        db_insert(
            "INSERT INTO salary_tax_rules
             (name, tax_type, tax_level, minimum_taxable_amount, tax_rate,
              calculation_base, effective_date, is_active)
             VALUES ('Historical NSSF', 'NSSF_EMPLOYEE', 1, 0, 5, 'GROSS_EARNINGS', '2026-01-01', 1)",
            []
        );

        $past = calculate_payroll_entry($this->employee, 12, 2026);
        $current = calculate_payroll_entry($this->employee, 1, 2027);

        self::assertSame(100000.0, $past['paye']);
        self::assertSame(50000.0, $past['employee_nssf']);
        self::assertSame(0.0, $current['paye']);
        self::assertSame(0.0, $current['employee_nssf']);
    }

    private function createDisciplinaryAction(string $type, string $status, array $overrides = []): int
    {
        $suffix = strtoupper(bin2hex(random_bytes(4)));
        $categoryId = db_insert(
            'INSERT INTO disciplinary_categories (name) VALUES (?)',
            ['Test category ' . $suffix]
        );
        $caseId = db_insert(
            'INSERT INTO disciplinary_cases
             (case_reference, employee_id, incident_date, reported_date, category_id,
              incident_description, created_by_user_id)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [
                'TEST-' . $suffix,
                $this->employeeId,
                '2026-01-01',
                '2026-01-01',
                $categoryId,
                'Test incident',
                $this->testUserId,
            ]
        );

        $data = array_merge([
            'action_date' => '2026-01-01',
            'effective_date' => null,
            'start_date' => null,
            'end_date' => null,
            'suspension_days' => null,
            'warning_level' => null,
            'amount' => $type === 'MONETARY_DEDUCTION' ? 100000 : null,
            'payroll_month' => $type === 'MONETARY_DEDUCTION' ? '2026-01-01' : null,
        ], $overrides);

        return db_insert(
            'INSERT INTO disciplinary_actions
             (case_id, employee_id, action_type, reason, action_date, effective_date,
              start_date, end_date, suspension_days, warning_level, amount, payroll_month,
              status, approved_by_user_id, created_by_user_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $caseId,
                $this->employeeId,
                $type,
                'Test disciplinary action',
                $data['action_date'],
                $data['effective_date'],
                $data['start_date'],
                $data['end_date'],
                $data['suspension_days'],
                $data['warning_level'],
                $data['amount'],
                $data['payroll_month'],
                $status,
                $status === 'PENDING' ? null : $this->testUserId,
                $this->testUserId,
            ]
        );
    }
}
