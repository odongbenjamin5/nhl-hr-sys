<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/hr_modules.php';

start_session();
hr_require_disciplinary_access();

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_csrf()) {
    redirect('/disciplinary/index.php');
}

$action = (string) post('action', '');
$caseId = (int) post('case_id', 0);
$actionId = (int) post('disciplinary_action_id', 0);
$redirectUrl = '/disciplinary/view.php?id=' . $caseId;

function disciplinary_action_history(
    int $actionId,
    ?string $previousStatus,
    string $newStatus,
    string $comments
): void {
    db_insert(
        'INSERT INTO disciplinary_action_history
         (disciplinary_action_id, previous_status, new_status, changed_by_user_id, comments)
         VALUES (?, ?, ?, ?, ?)',
        [$actionId, $previousStatus, $newStatus, current_user_id(), $comments ?: null]
    );
}

try {
    if ($action === 'create') {
        $type = (string) post('action_type', '');
        $reason = trim((string) post('reason', ''));
        if (!in_array($type, ['TERMINATION', 'UNPAID_SUSPENSION', 'WARNING', 'MONETARY_DEDUCTION'], true)
            || $reason === '') {
            throw new DomainException('Select one of the four action types and provide a reason.');
        }

        $case = db_fetch_one(
            'SELECT id, employee_id FROM disciplinary_cases WHERE id = ?',
            [$caseId]
        );
        if (!$case) throw new DomainException('Disciplinary case not found.');

        $effectiveDate = null;
        $startDate = null;
        $endDate = null;
        $suspensionDays = null;
        $warningLevel = null;
        $amount = null;
        $payrollMonth = null;
        $actionDate = trim((string) post('action_date', ''));

        if ($type === 'TERMINATION') {
            $effectiveDate = trim((string) post('effective_date', ''));
            if (!is_valid_date($effectiveDate)) throw new DomainException('Enter a valid termination date.');
            $actionDate = $effectiveDate;
        } elseif ($type === 'UNPAID_SUSPENSION') {
            $startDate = trim((string) post('start_date', ''));
            $endDate = trim((string) post('end_date', ''));
            if (!hr_valid_date_range($startDate, $endDate)) {
                throw new DomainException('Enter a valid suspension start and end date.');
            }
            $suspensionDays = (int) hr_leave_days($startDate, $endDate);
            if ($suspensionDays < 1) {
                throw new DomainException('The suspension period contains no scheduled working days.');
            }
            $actionDate = $startDate;
        } elseif ($type === 'WARNING') {
            $warningLevel = trim((string) post('warning_level', ''));
            if (!is_valid_date($actionDate) || $warningLevel === '') {
                throw new DomainException('Enter the warning issue date and warning type or level.');
            }
        } else {
            $amountInput = post('amount', '0');
            if (!is_scalar($amountInput)) throw new DomainException('Enter a valid deduction amount.');
            $amountInput = trim((string) $amountInput);
            $normalizedAmount = str_replace([',', ' '], '', $amountInput);
            if (!preg_match('/^\d+(?:\.\d{1,2})?$/', $normalizedAmount)) {
                throw new DomainException('Enter a valid deduction amount.');
            }
            $amount = parse_money($normalizedAmount);
            $monthInput = trim((string) post('payroll_month', ''));
            if (!is_valid_date($actionDate) || $amount <= 0 || $amount > 999999999999.99
                || !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $monthInput)) {
                throw new DomainException('Enter a valid deduction amount, date and payroll month.');
            }
            $payrollMonth = $monthInput . '-01';
            $effectiveDate = $payrollMonth;
        }

        if (!is_valid_date($actionDate)) throw new DomainException('Enter a valid action date.');

        $newActionId = db_transaction(function () use (
            $caseId,
            $type,
            $reason,
            $actionDate,
            $effectiveDate,
            $startDate,
            $endDate,
            $suspensionDays,
            $warningLevel,
            $amount,
            $payrollMonth
        ): int {
            $lockedCase = db_fetch_one(
                'SELECT id, employee_id FROM disciplinary_cases WHERE id = ? FOR UPDATE',
                [$caseId]
            );
            if (!$lockedCase) throw new DomainException('Disciplinary case not found.');
            $id = db_insert(
                'INSERT INTO disciplinary_actions
                 (case_id, employee_id, action_type, reason, action_date, effective_date,
                  start_date, end_date, suspension_days, warning_level, amount, payroll_month,
                  status, created_by_user_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'PENDING\', ?)',
                [
                    $caseId,
                    (int) $lockedCase['employee_id'],
                    $type,
                    $reason,
                    $actionDate,
                    $effectiveDate,
                    $startDate,
                    $endDate,
                    $suspensionDays,
                    $warningLevel ?: null,
                    $amount,
                    $payrollMonth,
                    current_user_id(),
                ]
            );
            disciplinary_action_history($id, null, 'PENDING', 'Action submitted for approval.');
            log_audit('CREATE', 'disciplinary_action', (string) $id, "Created $type action for case #$caseId");
            return $id;
        });
        redirect_with_success(
            '/disciplinary/view.php?id=' . $caseId,
            'Disciplinary action #' . $newActionId . ' submitted for approval.'
        );
    }

    $actionId = (int) post('disciplinary_action_id', 0);
    $actionRecord = db_fetch_one(
        'SELECT * FROM disciplinary_actions WHERE id = ?',
        [$actionId]
    );
    if (!$actionRecord) throw new DomainException('Disciplinary action not found.');
    $caseId = (int) $actionRecord['case_id'];
    $redirectUrl = '/disciplinary/view.php?id=' . $caseId;

    if ($action === 'approve') {
        db_transaction(function () use ($actionId): void {
            $lockedAction = db_fetch_one(
                'SELECT * FROM disciplinary_actions WHERE id = ? FOR UPDATE',
                [$actionId]
            );
            if (!$lockedAction || $lockedAction['status'] !== 'PENDING') {
                throw new DomainException('Only a pending disciplinary action can be approved.');
            }

            if ($lockedAction['action_type'] === 'TERMINATION') {
                $currentStatus = db_fetch_scalar(
                    'SELECT employment_status FROM employees WHERE id = ? FOR UPDATE',
                    [(int) $lockedAction['employee_id']]
                );
                if (in_array($currentStatus, ['RESIGNED', 'TERMINATED', 'RETIRED'], true)) {
                    throw new DomainException('The employee already has a terminal employment status.');
                }
                hr_apply_employee_status_change(
                    (int) $lockedAction['employee_id'],
                    'TERMINATED',
                    $lockedAction['effective_date'],
                    $lockedAction['reason']
                );
            } elseif ($lockedAction['action_type'] === 'UNPAID_SUSPENSION') {
                $overlap = db_fetch_scalar(
                    "SELECT id FROM disciplinary_actions
                     WHERE employee_id = ? AND action_type = 'UNPAID_SUSPENSION'
                       AND status IN ('APPROVED', 'APPLIED') AND id <> ?
                       AND start_date <= ? AND end_date >= ?
                     LIMIT 1 FOR UPDATE",
                    [
                        (int) $lockedAction['employee_id'],
                        $actionId,
                        $lockedAction['end_date'],
                        $lockedAction['start_date'],
                    ]
                );
                if ($overlap !== null) {
                    throw new DomainException('This suspension overlaps another approved suspension for the employee.');
                }
                $days = (int) hr_leave_days($lockedAction['start_date'], $lockedAction['end_date']);
                if ($days < 1) throw new DomainException('The suspension period has no scheduled working days.');
                db_execute(
                    'UPDATE disciplinary_actions SET suspension_days = ? WHERE id = ?',
                    [$days, $actionId]
                );
            } elseif ($lockedAction['action_type'] === 'MONETARY_DEDUCTION') {
                $month = (int) date('n', strtotime($lockedAction['payroll_month']));
                $year = (int) date('Y', strtotime($lockedAction['payroll_month']));
                $period = db_fetch_one(
                    'SELECT status FROM payroll_periods WHERE month = ? AND year = ? FOR UPDATE',
                    [$month, $year]
                );
                if ($period && in_array($period['status'], ['PREPARED', 'APPROVED', 'PAID', 'CLOSED'], true)) {
                    throw new DomainException('The selected payroll month is already prepared or finalized.');
                }

                $deductionTypeId = db_fetch_scalar(
                    "SELECT id FROM deduction_types
                     WHERE code = 'DISCIPLINARY' AND is_active = 1
                       AND calculation_method = 'FIXED' AND category = 'OTHER'
                     FOR UPDATE"
                );
                if ($deductionTypeId === null) {
                    throw new RuntimeException('The configured disciplinary deduction type is missing or invalid. Check database migration 030.');
                }
                $existingAssignment = db_fetch_scalar(
                    'SELECT id FROM employee_deductions
                     WHERE source_disciplinary_action_id = ? FOR UPDATE',
                    [$actionId]
                );
                if ($existingAssignment === null) {
                    $periodStart = $lockedAction['payroll_month'];
                    $periodEnd = date('Y-m-t', strtotime($periodStart));
                    db_insert(
                        'INSERT INTO employee_deductions
                         (employee_id, deduction_type_id, amount, percentage, effective_date, end_date,
                          is_active, notes, created_by_user_id, source_disciplinary_action_id)
                         VALUES (?, ?, ?, 0, ?, ?, 0, ?, ?, ?)',
                        [
                            (int) $lockedAction['employee_id'],
                            (int) $deductionTypeId,
                            (float) $lockedAction['amount'],
                            $periodStart,
                            $periodEnd,
                            'Disciplinary action #' . $actionId,
                            current_user_id(),
                            $actionId,
                        ]
                    );
                }
            }

            db_execute(
                "UPDATE disciplinary_actions
                 SET status = 'APPROVED', approved_by_user_id = ?, approved_at = NOW()
                 WHERE id = ? AND status = 'PENDING'",
                [current_user_id(), $actionId]
            );
            disciplinary_action_history($actionId, 'PENDING', 'APPROVED', 'Approved by authorized HR administrator.');
            log_audit('APPROVE', 'disciplinary_action', (string) $actionId, 'Approved disciplinary action.');
        });
        redirect_with_success($redirectUrl, 'Disciplinary action approved.');
    }

    if ($action === 'cancel') {
        db_transaction(function () use ($actionId): void {
            $lockedAction = db_fetch_one(
                'SELECT * FROM disciplinary_actions WHERE id = ? FOR UPDATE',
                [$actionId]
            );
            if (!$lockedAction || !in_array($lockedAction['status'], ['PENDING', 'APPROVED', 'APPLIED'], true)) {
                throw new DomainException('This disciplinary action can no longer be cancelled or reversed.');
            }
            if ($lockedAction['action_type'] === 'TERMINATION' && $lockedAction['status'] !== 'PENDING') {
                throw new DomainException('An approved termination cannot be cancelled here; use the employee status workflow.');
            }

            $newStatus = $lockedAction['status'] === 'APPLIED' ? 'REVERSED' : 'CANCELLED';
            if ($lockedAction['status'] === 'APPLIED') {
                $periods = [];
                if ($lockedAction['action_type'] === 'MONETARY_DEDUCTION') {
                    $periods[] = $lockedAction['payroll_month'];
                } elseif ($lockedAction['action_type'] === 'UNPAID_SUSPENSION') {
                    $cursor = new DateTimeImmutable($lockedAction['start_date']);
                    $end = new DateTimeImmutable($lockedAction['end_date']);
                    while ($cursor <= $end) {
                        $periods[$cursor->format('Y-m')] = true;
                        $cursor = $cursor->modify('first day of next month');
                    }
                    $periods = array_keys($periods);
                }
                foreach ($periods as $periodDate) {
                    $period = db_fetch_one(
                        'SELECT status FROM payroll_periods WHERE month = ? AND year = ? FOR UPDATE',
                        [(int) date('n', strtotime($periodDate)), (int) date('Y', strtotime($periodDate))]
                    );
                    if ($period && in_array($period['status'], ['PREPARED', 'APPROVED', 'PAID', 'CLOSED'], true)) {
                        throw new DomainException('A finalized payroll period already includes this action; it cannot be reversed here.');
                    }
                }
            }

            if ($lockedAction['action_type'] === 'MONETARY_DEDUCTION') {
                $periodStart = $lockedAction['payroll_month'];
                $periodBefore = date('Y-m-d', strtotime($periodStart . ' -1 day'));
                db_execute(
                    'UPDATE employee_deductions
                     SET is_active = 0, end_date = ?
                     WHERE source_disciplinary_action_id = ?',
                    [$periodBefore, $actionId]
                );
            }
            db_execute(
                'UPDATE disciplinary_actions SET status = ? WHERE id = ?',
                [$newStatus, $actionId]
            );
            disciplinary_action_history(
                $actionId,
                $lockedAction['status'],
                $newStatus,
                trim((string) post('comments', '')) ?: 'Cancelled by authorized HR administrator.'
            );
            log_audit('CANCEL', 'disciplinary_action', (string) $actionId, "$newStatus disciplinary action.");
        });
        redirect_with_success(
            $redirectUrl,
            $actionRecord['status'] === 'APPLIED'
                ? 'Action reversed. Recalculate the open draft payroll period to remove its effect.'
                : 'Disciplinary action cancelled.'
        );
    }

    throw new DomainException('Unknown disciplinary action request.');
} catch (Throwable $exception) {
    error_log('Disciplinary action workflow failed: ' . $exception->getMessage());
    redirect_with_error(
        $redirectUrl,
        $exception instanceof DomainException
            ? $exception->getMessage()
            : 'The disciplinary action could not be completed.'
    );
}
