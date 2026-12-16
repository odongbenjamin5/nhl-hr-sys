<?php

final class AdvanceReconciliationTest extends DatabaseTestCase
{
    private int $employeeId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->employeeId = db_insert(
            "INSERT INTO employees (employee_number, first_name, last_name, gender, basic_salary)
             VALUES (?, 'Advance', 'Fixture', 'OTHER', 1000000)",
            ['ADV-' . strtoupper(bin2hex(random_bytes(5)))]
        );
    }

    public function testFullyRepaidDirectlyBeforePayrollIsNotDeductedAgain(): void
    {
        $advanceId = $this->createAdvance(200000, 200000);
        $reference = 'DIRECT-' . bin2hex(random_bytes(16));
        $repayment = record_direct_advance_repayment(
            $advanceId,
            200000,
            '2026-01-10',
            $this->testUserId,
            $reference
        );

        self::assertSame(200000.0, $repayment['total_repaid']);
        self::assertSame(0.0, $repayment['outstanding_balance']);
        self::assertSame('CLEARED', $repayment['status']);
        self::assertSame([], load_advance_repayments_due($this->employeeId, 1, 2026));

        try {
            record_direct_advance_repayment(
                $advanceId,
                200000,
                '2026-01-10',
                $this->testUserId,
                $reference
            );
            self::fail('A duplicate direct repayment reference must be rejected.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('already been recorded', $exception->getMessage());
        }
    }

    public function testAuthorisedAdvanceCancellationPreservesBalanceAndStopsPayrollRecovery(): void
    {
        $advanceId = $this->createAdvance(100000, 50000);
        record_direct_advance_repayment(
            $advanceId,
            25000,
            '2026-01-10',
            $this->testUserId,
            'DIRECT-' . bin2hex(random_bytes(16))
        );

        $cancelled = cancel_salary_advance(
            $advanceId,
            $this->testUserId,
            'Approved hardship cancellation'
        );

        self::assertSame('CANCELLED', $cancelled['status']);
        self::assertSame(25000.0, $cancelled['total_repaid']);
        self::assertSame(75000.0, $cancelled['outstanding_balance']);
        self::assertSame([], load_advance_repayments_due($this->employeeId, 1, 2026));
        self::assertSame(
            'Approved hardship cancellation',
            db_fetch_scalar('SELECT cancellation_reason FROM salary_advances WHERE id = ?', [$advanceId])
        );
    }

    public function testPartialDirectRepaymentSchedulesOnlyTheRemainingInstallment(): void
    {
        $advanceId = $this->createAdvance(200000, 100000);
        record_direct_advance_repayment(
            $advanceId,
            150000,
            '2026-01-10',
            $this->testUserId,
            'DIRECT-' . bin2hex(random_bytes(16))
        );

        $due = load_advance_repayments_due($this->employeeId, 1, 2026);
        self::assertCount(1, $due);
        self::assertSame(50000.0, $due[0]['amount']);
        self::assertSame(150000.0, $due[0]['previous_repaid']);
        self::assertSame(50000.0, $due[0]['outstanding_before']);

        try {
            record_direct_advance_repayment(
                $advanceId,
                50000.01,
                '2026-01-10',
                $this->testUserId,
                'DIRECT-' . bin2hex(random_bytes(16))
            );
            self::fail('Repayments above the confirmed outstanding amount must be rejected.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('exceeds', $exception->getMessage());
        }
    }

    public function testPayrollRepaymentIsPostedOnceAndCanBeReversed(): void
    {
        $advanceId = $this->createAdvance(300000, 100000);
        $due = load_advance_repayments_due($this->employeeId, 1, 2026);
        $entryId = $this->createPayrollEntry(1);

        apply_advance_repayments_from_payroll(
            $entryId,
            $this->employeeId,
            $this->testUserId,
            100000,
            $due
        );

        $balance = reconcile_salary_advance($advanceId);
        self::assertSame(100000.0, $balance['payroll_repaid']);
        self::assertSame(200000.0, $balance['outstanding_balance']);
        self::assertSame('PARTIALLY_PAID', $balance['status']);

        try {
            apply_advance_repayments_from_payroll(
                $entryId,
                $this->employeeId,
                $this->testUserId,
                100000,
                $due
            );
            self::fail('A payroll repayment reference must not post twice.');
        } catch (PDOException $exception) {
            self::assertSame('23000', $exception->getCode());
        }

        $reversed = reverse_advance_repayments_for_payroll_entry(
            $entryId,
            $this->testUserId,
            'Payroll payment rolled back'
        );
        self::assertSame(1, $reversed['count']);
        self::assertSame(100000.0, $reversed['amount']);

        $balance = reconcile_salary_advance($advanceId);
        self::assertSame(0.0, $balance['payroll_repaid']);
        self::assertSame(300000.0, $balance['outstanding_balance']);
        self::assertSame('ACTIVE', $balance['status']);
        self::assertSame(
            'REVERSED',
            db_fetch_scalar('SELECT status FROM advance_repayments WHERE payroll_entry_id = ?', [$entryId])
        );
    }

    public function testPaidPayrollCancellationVoidsPaymentAndReversesAdvanceRepaymentAtomically(): void
    {
        $advanceId = $this->createAdvance(100000, 100000);
        $due = load_advance_repayments_due($this->employeeId, 1, 2026);
        $entryId = $this->createPayrollEntry(1);
        $periodId = (int) db_fetch_scalar('SELECT payroll_period_id FROM payroll_entries WHERE id = ?', [$entryId]);
        apply_advance_repayments_from_payroll(
            $entryId,
            $this->employeeId,
            $this->testUserId,
            100000,
            $due
        );
        db_execute("UPDATE payroll_periods SET status = 'PAID', total_paid = 900000 WHERE id = ?", [$periodId]);
        db_execute("UPDATE payroll_entries SET status = 'PAID' WHERE id = ?", [$entryId]);
        db_insert(
            "INSERT INTO salary_payments
             (payroll_entry_id, employee_id, payroll_period_id, amount, payment_date, payment_method, reference, recorded_by_user_id)
             VALUES (?, ?, ?, 900000, '2026-01-31', 'BANK_TRANSFER', ?, ?)",
            [$entryId, $this->employeeId, $periodId, 'TEST-PAY-' . $entryId, $this->testUserId]
        );

        try {
            cancel_payroll_period($periodId, $this->testUserId, 'Reversed bank transfer', false);
            self::fail('Paid payroll cancellation must require confirmation of external payment reversal.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('reversed outside NHL-HR', $exception->getMessage());
        }

        $result = cancel_payroll_period($periodId, $this->testUserId, 'Reversed bank transfer', true);
        self::assertSame(['payments' => 1, 'repayments' => 1], $result);
        self::assertSame('CANCELLED', db_fetch_scalar('SELECT status FROM payroll_periods WHERE id = ?', [$periodId]));
        self::assertSame('CANCELLED', db_fetch_scalar('SELECT status FROM payroll_entries WHERE id = ?', [$entryId]));
        self::assertSame('VOIDED', db_fetch_scalar('SELECT status FROM salary_payments WHERE payroll_entry_id = ?', [$entryId]));
        self::assertSame('REVERSED', db_fetch_scalar('SELECT status FROM advance_repayments WHERE payroll_entry_id = ?', [$entryId]));
        self::assertSame(
            100000.0,
            (float) db_fetch_scalar('SELECT outstanding_balance FROM salary_advances WHERE id = ?', [$advanceId])
        );
    }

    public function testUnpaidPayrollCanBeCancelledWithoutCreatingPaymentRows(): void
    {
        $entryId = $this->createPayrollEntry(3);
        $periodId = (int) db_fetch_scalar('SELECT payroll_period_id FROM payroll_entries WHERE id = ?', [$entryId]);

        $result = cancel_payroll_period($periodId, $this->testUserId, 'Incorrect payroll period', false);

        self::assertSame(['payments' => 0, 'repayments' => 0], $result);
        self::assertSame('CANCELLED', db_fetch_scalar('SELECT status FROM payroll_periods WHERE id = ?', [$periodId]));
        self::assertSame(0, (int) db_fetch_scalar('SELECT COUNT(*) FROM salary_payments WHERE payroll_period_id = ?', [$periodId]));
    }

    public function testPayrollInstallmentIsCappedAndFinalRecoveryClearsAdvance(): void
    {
        $advanceId = $this->createAdvance(300000, 200000);
        $firstDue = load_advance_repayments_due($this->employeeId, 1, 2026);
        $firstEntryId = $this->createPayrollEntry(1);
        apply_advance_repayments_from_payroll(
            $firstEntryId,
            $this->employeeId,
            $this->testUserId,
            200000,
            $firstDue
        );

        $secondDue = load_advance_repayments_due($this->employeeId, 2, 2026);
        self::assertCount(1, $secondDue);
        self::assertSame(100000.0, $secondDue[0]['amount']);
        $secondEntryId = $this->createPayrollEntry(2);
        apply_advance_repayments_from_payroll(
            $secondEntryId,
            $this->employeeId,
            $this->testUserId,
            100000,
            $secondDue
        );

        $balance = reconcile_salary_advance($advanceId);
        self::assertSame(300000.0, $balance['payroll_repaid']);
        self::assertSame(0.0, $balance['outstanding_balance']);
        self::assertSame('CLEARED', $balance['status']);
    }

    public function testPayrollSnapshotCannotCollectARepaymentAlreadyMadeDirectly(): void
    {
        $advanceId = $this->createAdvance(200000, 200000);
        $prepared = load_advance_repayments_due($this->employeeId, 1, 2026);
        record_direct_advance_repayment(
            $advanceId,
            100000,
            '2026-01-10',
            $this->testUserId,
            'DIRECT-' . bin2hex(random_bytes(16))
        );

        $entryId = $this->createPayrollEntry(1);
        try {
            apply_advance_repayments_from_payroll(
                $entryId,
                $this->employeeId,
                $this->testUserId,
                200000,
                $prepared
            );
            self::fail('A stale payroll snapshot must not over-recover an advance.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('changed after this payroll was prepared', $exception->getMessage());
        }
        self::assertSame(
            0,
            (int) db_fetch_scalar('SELECT COUNT(*) FROM advance_repayments WHERE payroll_entry_id = ?', [$entryId])
        );
    }

    public function testMultipleAdvancesAreReconciledIndependently(): void
    {
        $firstId = $this->createAdvance(200000, 50000);
        $secondId = $this->createAdvance(80000, 80000);
        $due = load_advance_repayments_due($this->employeeId, 1, 2026);

        self::assertSame([$firstId, $secondId], array_column($due, 'advance_id'));
        self::assertSame([50000.0, 80000.0], array_column($due, 'amount'));
    }

    public function testCalculatingPayrollDoesNotPostAdvanceRepayments(): void
    {
        $advanceId = $this->createAdvance(100000, 50000);
        $due = load_advance_repayments_due($this->employeeId, 1, 2026);

        self::assertCount(1, $due);
        self::assertSame(
            0,
            (int) db_fetch_scalar(
                'SELECT COUNT(*) FROM advance_repayments WHERE salary_advance_id = ?',
                [$advanceId]
            )
        );
        self::assertSame(
            100000.0,
            (float) db_fetch_scalar('SELECT outstanding_balance FROM salary_advances WHERE id = ?', [$advanceId])
        );
    }

    private function createAdvance(float $amount, float $monthlyRepayment): int
    {
        return db_insert(
            "INSERT INTO salary_advances
             (employee_id, amount, date_issued, repayment_amount, repayment_start_date, repayment_periods,
              total_repaid, outstanding_balance, reason, status, issued_by_user_id)
             VALUES (?, ?, '2026-01-01', ?, '2026-01-01', 3, 0, ?, 'Test advance', 'ACTIVE', ?)",
            [$this->employeeId, $amount, $monthlyRepayment, $amount, $this->testUserId]
        );
    }

    private function createPayrollEntry(int $month): int
    {
        $periodId = db_insert(
            "INSERT INTO payroll_periods (month, year, status) VALUES (?, 2026, 'APPROVED')",
            [$month]
        );
        return db_insert(
            "INSERT INTO payroll_entries
             (payroll_period_id, employee_id, advance_deduction, payroll_breakdown, status)
             VALUES (?, ?, 0, '{}', 'APPROVED')",
            [$periodId, $this->employeeId]
        );
    }
}
