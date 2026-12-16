<?php

/**
 * Return confirmed repayment totals for an advance.
 *
 * @return array{total_repaid: float, direct_repaid: float, payroll_repaid: float}
 */
function advance_repayment_totals(int $advanceId): array
{
    $totals = db_fetch_one(
        "SELECT COALESCE(SUM(amount), 0) AS total_repaid,
                COALESCE(SUM(CASE WHEN payroll_entry_id IS NULL THEN amount ELSE 0 END), 0) AS direct_repaid,
                COALESCE(SUM(CASE WHEN payroll_entry_id IS NOT NULL THEN amount ELSE 0 END), 0) AS payroll_repaid
         FROM advance_repayments
         WHERE salary_advance_id = ? AND status = 'POSTED'",
        [$advanceId]
    );

    return [
        'total_repaid' => round((float) $totals['total_repaid'], 2),
        'direct_repaid' => round((float) $totals['direct_repaid'], 2),
        'payroll_repaid' => round((float) $totals['payroll_repaid'], 2),
    ];
}

/**
 * Recalculate cached totals and status from posted repayment transactions.
 *
 * The caller must hold the surrounding database transaction when this is used
 * to post or reverse a repayment.
 *
 * @return array{total_repaid: float, direct_repaid: float, payroll_repaid: float, outstanding_balance: float, status: string}
 */
function reconcile_salary_advance(int $advanceId): array
{
    $advance = db_fetch_one('SELECT * FROM salary_advances WHERE id = ? FOR UPDATE', [$advanceId]);
    if (!$advance) {
        throw new DomainException('Advance not found.');
    }

    $totals = advance_repayment_totals($advanceId);
    $principal = round((float) $advance['amount'], 2);
    if ($totals['total_repaid'] > $principal + 0.009) {
        throw new LogicException('Confirmed repayments exceed the original advance amount.');
    }

    $outstanding = round(max(0, $principal - $totals['total_repaid']), 2);
    $status = $advance['status'];
    if (!in_array($status, ['WRITTEN_OFF', 'CANCELLED'], true)) {
        $status = $outstanding <= 0
            ? 'CLEARED'
            : ($totals['total_repaid'] > 0 ? 'PARTIALLY_PAID' : 'ACTIVE');
    }

    db_execute(
        'UPDATE salary_advances SET total_repaid = ?, outstanding_balance = ?, status = ? WHERE id = ?',
        [$totals['total_repaid'], $outstanding, $status, $advanceId]
    );

    return $totals + [
        'outstanding_balance' => $outstanding,
        'status' => $status,
    ];
}

/**
 * Record a direct repayment once, using the form's idempotency reference.
 */
function record_direct_advance_repayment(
    int $advanceId,
    float $amount,
    string $repaymentDate,
    int $userId,
    string $transactionReference
): array {
    if ($amount <= 0 || !is_valid_date($repaymentDate) || $userId <= 0 || $transactionReference === '') {
        throw new DomainException('A positive repayment, valid date, and transaction reference are required.');
    }

    if (db_fetch_one('SELECT id FROM advance_repayments WHERE transaction_reference = ?', [$transactionReference])) {
        throw new DomainException('This repayment has already been recorded.');
    }

    $advance = db_fetch_one('SELECT * FROM salary_advances WHERE id = ? FOR UPDATE', [$advanceId]);
    if (!$advance || !in_array($advance['status'], ['ACTIVE', 'PARTIALLY_PAID'], true)) {
        throw new DomainException('This advance is not available for repayment.');
    }
    $totals = advance_repayment_totals($advanceId);
    $outstanding = round((float) $advance['amount'] - $totals['total_repaid'], 2);
    $amount = round($amount, 2);
    if ($outstanding <= 0 || $amount > $outstanding + 0.009) {
        throw new DomainException('Repayment exceeds the confirmed outstanding balance (' . money(max(0, $outstanding)) . ').');
    }

    try {
        $repaymentId = db_insert(
            "INSERT INTO advance_repayments
             (salary_advance_id, amount, repayment_date, transaction_reference, status, recorded_by_user_id)
             VALUES (?, ?, ?, ?, 'POSTED', ?)",
            [$advanceId, $amount, $repaymentDate, $transactionReference, $userId]
        );
    } catch (PDOException $exception) {
        if ($exception->getCode() === '23000' && (int) ($exception->errorInfo[1] ?? 0) === 1062) {
            throw new DomainException('This repayment has already been recorded.');
        }
        throw $exception;
    }
    $balance = reconcile_salary_advance($advanceId);
    return ['id' => $repaymentId] + $balance;
}

/**
 * Cancel an open advance with an authorised reason.
 *
 * The caller must wrap the operation in a database transaction.
 *
 * @return array{total_repaid: float, outstanding_balance: float, status: string}
 */
function cancel_salary_advance(int $advanceId, int $userId, string $reason): array
{
    $reason = trim($reason);
    if ($advanceId <= 0 || $userId <= 0 || strlen($reason) < 10) {
        throw new DomainException('An advance, authorised user, and cancellation reason are required.');
    }

    $advance = db_fetch_one('SELECT * FROM salary_advances WHERE id = ? FOR UPDATE', [$advanceId]);
    if (!$advance || !in_array($advance['status'], ['ACTIVE', 'PARTIALLY_PAID'], true)) {
        throw new DomainException('Only an active advance can be cancelled.');
    }

    $totals = advance_repayment_totals($advanceId);
    $outstanding = round((float) $advance['amount'] - $totals['total_repaid'], 2);
    if ($outstanding <= 0) {
        throw new DomainException('This advance is already fully repaid.');
    }
    if ($totals['total_repaid'] > (float) $advance['amount'] + 0.009) {
        throw new LogicException('Confirmed repayments exceed the original advance amount.');
    }

    $updated = db_execute(
        "UPDATE salary_advances
         SET total_repaid = ?, outstanding_balance = ?, status = 'CANCELLED',
             cancelled_at = NOW(), cancelled_by_user_id = ?, cancellation_reason = ?
         WHERE id = ? AND status IN ('ACTIVE', 'PARTIALLY_PAID')",
        [$totals['total_repaid'], $outstanding, $userId, substr($reason, 0, 255), $advanceId]
    );
    if ($updated !== 1) {
        throw new RuntimeException('Advance status changed while it was being cancelled.');
    }

    log_audit('CANCEL', 'salary_advance', (string) $advanceId, 'Cancelled advance: ' . substr($reason, 0, 200));
    return [
        'total_repaid' => $totals['total_repaid'],
        'outstanding_balance' => $outstanding,
        'status' => 'CANCELLED',
    ];
}

/**
 * Reverse all posted advance repayments for one payroll entry.
 *
 * Keep the original transactions for audit history and only reverse payroll
 * linked repayments; a caller must perform this in the payroll rollback
 * transaction.
 *
 * @return array{count: int, amount: float}
 */
function reverse_advance_repayments_for_payroll_entry(
    int $payrollEntryId,
    int $userId,
    string $reason
): array {
    $reason = trim($reason);
    if ($payrollEntryId <= 0 || $userId <= 0 || $reason === '') {
        throw new DomainException('A payroll entry, authorised user, and reversal reason are required.');
    }

    $advanceIds = db_fetch_all(
        "SELECT DISTINCT salary_advance_id
         FROM advance_repayments
         WHERE payroll_entry_id = ? AND status = 'POSTED'
         ORDER BY salary_advance_id",
        [$payrollEntryId]
    );
    if (!$advanceIds) {
        return ['count' => 0, 'amount' => 0.0];
    }

    $count = 0;
    $amount = 0.0;
    foreach ($advanceIds as $row) {
        $advanceId = (int) $row['salary_advance_id'];
        db_fetch_one('SELECT id FROM salary_advances WHERE id = ? FOR UPDATE', [$advanceId]);
        $repayments = db_fetch_all(
            "SELECT id, amount FROM advance_repayments
             WHERE payroll_entry_id = ? AND salary_advance_id = ? AND status = 'POSTED'
             FOR UPDATE",
            [$payrollEntryId, $advanceId]
        );
        foreach ($repayments as $repayment) {
            $updated = db_execute(
                "UPDATE advance_repayments
                 SET status = 'REVERSED', reversed_at = NOW(), reversed_by_user_id = ?, reversal_reason = ?
                 WHERE id = ? AND status = 'POSTED'",
                [$userId, substr($reason, 0, 255), $repayment['id']]
            );
            if ($updated !== 1) {
                throw new RuntimeException('An advance repayment changed while it was being reversed.');
            }
            $count++;
            $amount += (float) $repayment['amount'];
        }
        reconcile_salary_advance($advanceId);
    }

    return ['count' => $count, 'amount' => round($amount, 2)];
}
