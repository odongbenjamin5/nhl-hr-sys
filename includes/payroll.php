<?php
/**
 * Payroll calculation helpers.
 *
 * Pure procedural functions. Each one returns a structured array so callers
 * can render a payslip or summary table.
 *
 * Eligibility rule:
 *   - Employee must have employment_status in {ACTIVE, PROBATION, ON_LEAVE}
 *   - Employee must have been employed on or before the last day of the period
 *   - Employee must have a basic_salary > 0
 */
require_once __DIR__ . '/hr_modules.php';
require_once __DIR__ . '/advances.php';

/**
 * Is an employee eligible for payroll in the given month/year?
 */
function is_eligible_for_payroll(array $employee, int $month, int $year): bool
{
    $eligibleStatuses = ['ACTIVE', 'PROBATION', 'ON_LEAVE'];
    // Eligibility is evaluated at the start of the period to avoid applying
    // a mid-period status change to a full month's payroll.
    $lastDayOfMonth = (int) date('t', mktime(0, 0, 0, $month, 1, $year));
    $periodEndDate = sprintf('%04d-%02d-%02d', $year, $month, $lastDayOfMonth);
    $periodStartDate = sprintf('%04d-%02d-01', $year, $month);
    if (!in_array(employee_status_as_of($employee, $periodStartDate), $eligibleStatuses, true)) return false;
    if (employee_salary_as_of($employee, $periodEndDate) <= 0) return false;

    if (!empty($employee['employment_date']) && $employee['employment_date'] > $periodEndDate) {
        return false;
    }
    if (!empty($employee['termination_date']) && $employee['termination_date'] < $periodStartDate) {
        return false;
    }
    return true;
}

/**
 * Resolve employment status from the latest status event effective by a date.
 */
function employee_status_as_of(array $employee, string $asOfDate): string
{
    $employeeId = (int) ($employee['id'] ?? 0);
    if ($employeeId > 0) {
        $status = db_fetch_scalar(
            "SELECT new_status FROM employee_status_history
             WHERE employee_id = ? AND effective_date <= ?
             ORDER BY effective_date DESC, id DESC
             LIMIT 1",
            [$employeeId, $asOfDate]
        );
        if ($status !== null) return (string) $status;
    }

    $effectiveDate = $employee['status_effective_date'] ?? null;
    if ($effectiveDate && $effectiveDate > $asOfDate) return 'ACTIVE';
    return (string) ($employee['employment_status'] ?? 'ACTIVE');
}

/**
 * Resolve the employee's salary from the latest effective salary history row.
 */
function employee_salary_as_of(array $employee, string $asOfDate): float
{
    $employeeId = (int) ($employee['id'] ?? 0);
    if ($employeeId > 0) {
        $salary = db_fetch_scalar(
            "SELECT new_salary FROM salary_history
             WHERE employee_id = ? AND effective_date <= ?
             ORDER BY effective_date DESC, id DESC
             LIMIT 1",
            [$employeeId, $asOfDate]
        );
        if ($salary !== null) return (float) $salary;
    }

    return (float) ($employee['basic_salary'] ?? 0);
}

/**
 * Load active allowances for an employee that apply on a given date.
 * Returns [["allowance_type_id" => ..., "name" => ..., "amount" => ...], ...].
 */
function load_employee_allowances(int $employeeId, string $asOfDate): array
{
    return db_fetch_all(
        "SELECT ea.id, ea.allowance_type_id, at.name, at.code, at.is_taxable, ea.amount
         FROM employee_allowances ea
         JOIN allowance_types at ON at.id = ea.allowance_type_id
         WHERE ea.employee_id = ?
           AND ea.effective_date <= ?
           AND (ea.end_date IS NULL OR ea.end_date >= ?)
           AND (ea.is_active = 1 OR ea.end_date IS NOT NULL)
         ORDER BY at.name",
        [$employeeId, $asOfDate, $asOfDate]
    );
}

/**
 * Resolve an employee's independent PAYE and NSSF settings for a payroll date.
 */
function load_employee_payroll_settings(int $employeeId, string $asOfDate): array
{
    $settings = db_fetch_one(
        "SELECT paye_applicable, nssf_applicable, tax_applicability
         FROM employee_payroll_settings
         WHERE employee_id = ? AND effective_date <= ?
         ORDER BY effective_date DESC, id DESC
         LIMIT 1",
        [$employeeId, $asOfDate]
    );
    return [
        'paye_applicable' => $settings ? (bool) $settings['paye_applicable'] : true,
        'nssf_applicable' => $settings ? (bool) $settings['nssf_applicable'] : true,
        'tax_applicability' => $settings && !empty($settings['tax_applicability'])
            ? json_decode((string) $settings['tax_applicability'], true, 512, JSON_THROW_ON_ERROR)
            : [],
    ];
}

/**
 * Load configured statutory tax types other than PAYE and NSSF.
 */
function load_other_salary_tax_types(string $asOfDate): array
{
    return db_fetch_all(
        "SELECT tax_type, MIN(name) AS name
         FROM salary_tax_rules
         WHERE is_active = 1
           AND tax_type NOT IN ('PAYE', 'NSSF_EMPLOYEE', 'NSSF_EMPLOYER')
           AND effective_date <= ?
           AND (expiry_date IS NULL OR expiry_date >= ?)
         GROUP BY tax_type
         ORDER BY tax_type",
        [$asOfDate, $asOfDate]
    );
}

/**
 * Resolve a configured tax rule for a tax type and taxable base.
 *
 * @return array{amount: float, rule: array|null}
 */
function calculate_configured_tax(string $taxType, float $basicPay, float $grossEarnings, float $taxableEarnings, string $asOfDate): array
{
    $rules = db_fetch_all(
        "SELECT *
         FROM salary_tax_rules
         WHERE tax_type = ? AND is_active = 1
           AND effective_date <= ?
           AND (expiry_date IS NULL OR expiry_date >= ?)
         ORDER BY tax_level ASC, minimum_taxable_amount ASC, id ASC",
        [$taxType, $asOfDate, $asOfDate]
    );

    foreach ($rules as $rule) {
        $base = payroll_tax_calculation_base(
            (string) $rule['calculation_base'],
            $basicPay,
            $grossEarnings,
            $taxableEarnings
        );
        $minimum = (float) $rule['minimum_taxable_amount'];
        $maximum = $rule['maximum_taxable_amount'] === null
            ? null
            : (float) $rule['maximum_taxable_amount'];
        if ($base < $minimum || ($maximum !== null && $base > $maximum)) continue;

        $amount = (float) $rule['fixed_tax_amount'];
        $rate = (float) $rule['tax_rate'];
        if ($rate > 0) {
            $amount += ($base - $minimum) * $rate / 100;
        }
        return [
            'amount' => round(max($amount, 0), 2),
            'rule' => $rule,
            'calculation_base' => $base,
        ];
    }

    return ['amount' => 0.0, 'rule' => null, 'calculation_base' => 0.0];
}

/**
 * Resolve the configured calculation base to a numeric payroll value.
 */
function payroll_tax_calculation_base(string $base, float $basicPay, float $grossEarnings, float $taxableEarnings): float
{
    switch ($base) {
        case 'BASIC_PAY':
            return $basicPay;
        case 'GROSS_EARNINGS':
            return $grossEarnings;
        case 'TAXABLE_EARNINGS':
        case 'GROSS_TAXABLE_EARNINGS':
        case 'OTHER_TAXABLE_EARNINGS':
            return $taxableEarnings;
        default:
            throw new DomainException("Unsupported payroll calculation base: $base");
    }
}

/**
 * Resolve a deduction percentage base using the deduction type's configured base.
 */
function payroll_deduction_calculation_base(string $base, float $basicPay, float $grossEarnings, float $taxableEarnings): float
{
    switch ($base) {
        case 'BASIC_PAY':
            return $basicPay;
        case 'GROSS_EARNINGS':
            return $grossEarnings;
        case 'TAXABLE_EARNINGS':
        case 'GROSS_TAXABLE_EARNINGS':
        case 'OTHER_TAXABLE_EARNINGS':
            return $taxableEarnings;
        default:
            throw new DomainException("Unsupported deduction calculation base: $base");
    }
}

/**
 * Load active deductions for an employee that apply on a given date.
 * Returns [["deduction_type_id" => ..., "name" => ..., "amount" => ...], ...].
 *
 * PERCENTAGE deductions are computed against the gross (basic + allowances).
 */
function load_employee_deductions(
    int $employeeId,
    string $asOfDate,
    float $grossForPercentage = 0,
    float $basicForPercentage = 0,
    float $taxableForPercentage = 0
): array
{
    $rows = db_fetch_all(
        "SELECT ed.id, ed.deduction_type_id, ed.source_disciplinary_action_id,
                dt.name, dt.code, dt.calculation_method,
                ed.amount, ed.percentage, dt.default_percentage, dt.calculation_base,
                dt.category, dt.is_mandatory, dt.is_statutory
         FROM employee_deductions ed
         JOIN deduction_types dt ON dt.id = ed.deduction_type_id
         WHERE ed.employee_id = ?
           AND ed.effective_date <= ?
           AND (ed.end_date IS NULL OR ed.end_date >= ?)
           AND (ed.is_active = 1 OR ed.end_date IS NOT NULL)
           AND dt.code NOT IN ('PAYE', 'NSSF-EMP')
           AND NOT (
               dt.is_statutory = 1
               AND dt.calculation_method = 'PERCENTAGE'
               AND EXISTS (
                   SELECT 1 FROM salary_tax_rules str
                   WHERE str.tax_type = dt.code
                      OR str.tax_type = REPLACE(dt.code, '-', '_')
                      OR UPPER(str.name) = UPPER(dt.name)
               )
           )
           AND (ed.source_disciplinary_action_id IS NULL OR EXISTS (
               SELECT 1 FROM disciplinary_actions da
               WHERE da.id = ed.source_disciplinary_action_id
                 AND da.status IN ('APPROVED', 'APPLIED')
           ))
         ORDER BY dt.is_statutory DESC, dt.name",
        [$employeeId, $asOfDate, $asOfDate]
    );
    foreach ($rows as &$row) {
        if ($row['calculation_method'] === 'PERCENTAGE') {
            $pct = (float) ($row['percentage'] > 0 ? $row['percentage'] : $row['default_percentage']);
            $base = payroll_deduction_calculation_base(
                (string) ($row['calculation_base'] ?: 'GROSS_EARNINGS'),
                $basicForPercentage,
                $grossForPercentage,
                $taxableForPercentage
            );
            $row['amount'] = round($base * $pct / 100, 2);
            $row['applied_percentage'] = $pct;
        } else {
            $row['applied_percentage'] = 0;
        }
        $row['is_statutory'] = (bool) $row['is_statutory'];
        $row['amount'] = (float) $row['amount'];
    }
    unset($row);
    return $rows;
}

/**
 * Load attendance totals for a payroll period without changing payroll
 * deductions. Attendance policy is intentionally not inferred here.
 */
function load_employee_attendance_summary(int $employeeId, int $month, int $year): array
{
    $lastDay = (int) date('t', mktime(0, 0, 0, $month, 1, $year));
    $startDate = sprintf('%04d-%02d-01', $year, $month);
    $endDate = sprintf('%04d-%02d-%02d', $year, $month, $lastDay);
    $summary = db_fetch_one(
        "SELECT
             COUNT(*) AS total_records,
             SUM(status = 'PRESENT') AS present_records,
             SUM(status = 'ABSENT') AS absent_records,
             SUM(status = 'LATE') AS late_records,
             SUM(status = 'HALF_DAY') AS half_day_records,
             SUM(status = 'ON_LEAVE') AS leave_records,
             SUM(status = 'HOLIDAY') AS holiday_records,
             SUM(status = 'OVERTIME') AS overtime_records,
             COALESCE(SUM(late_minutes), 0) AS late_minutes,
             COALESCE(SUM(overtime_minutes), 0) AS overtime_minutes
         FROM attendance_records
         WHERE employee_id = ? AND attendance_date BETWEEN ? AND ?",
        [$employeeId, $startDate, $endDate]
    );

    return [
        'total_records' => (int) ($summary['total_records'] ?? 0),
        'present_records' => (int) ($summary['present_records'] ?? 0),
        'absent_records' => (int) ($summary['absent_records'] ?? 0),
        'late_records' => (int) ($summary['late_records'] ?? 0),
        'half_day_records' => (int) ($summary['half_day_records'] ?? 0),
        'leave_records' => (int) ($summary['leave_records'] ?? 0),
        'holiday_records' => (int) ($summary['holiday_records'] ?? 0),
        'overtime_records' => (int) ($summary['overtime_records'] ?? 0),
        'late_minutes' => (int) ($summary['late_minutes'] ?? 0),
        'overtime_minutes' => (int) ($summary['overtime_minutes'] ?? 0),
    ];
}

/**
 * Calculate unpaid suspension workdays for one payroll month.
 *
 * Overlapping suspension ranges are counted once as a safeguard against
 * duplicate payroll reductions.
 *
 * @return array{days:int, scheduled_days:float, action_ids:int[], action_days:array<int,int>}
 */
function load_employee_unpaid_suspension(int $employeeId, int $month, int $year): array
{
    $periodStart = sprintf('%04d-%02d-01', $year, $month);
    $periodEnd = sprintf('%04d-%02d-%02d', $year, $month, (int) date('t', mktime(0, 0, 0, $month, 1, $year)));
    $scheduledDays = hr_leave_days($periodStart, $periodEnd);
    if ($scheduledDays <= 0) {
        return ['days' => 0, 'scheduled_days' => 0.0, 'action_ids' => [], 'action_days' => []];
    }

    $actions = db_fetch_all(
        "SELECT id, start_date, end_date
         FROM disciplinary_actions
         WHERE employee_id = ?
           AND action_type = 'UNPAID_SUSPENSION'
           AND status IN ('APPROVED', 'APPLIED')
           AND start_date <= ? AND end_date >= ?
         ORDER BY start_date, id",
        [$employeeId, $periodEnd, $periodStart]
    );
    if (!$actions) {
        return ['days' => 0, 'scheduled_days' => $scheduledDays, 'action_ids' => [], 'action_days' => []];
    }

    $workingDays = hr_working_days();
    $holidayRows = db_fetch_all(
        'SELECT holiday_date FROM public_holidays
         WHERE is_active = 1 AND holiday_date BETWEEN ? AND ?',
        [$periodStart, $periodEnd]
    );
    $holidays = array_fill_keys(array_column($holidayRows, 'holiday_date'), true);
    $suspendedDates = [];
    $actionDays = [];
    foreach ($actions as $action) {
        $rangeStart = max($periodStart, $action['start_date']);
        $rangeEnd = min($periodEnd, $action['end_date']);
        $cursor = new DateTimeImmutable($rangeStart);
        $end = new DateTimeImmutable($rangeEnd);
        $actionDays[(int) $action['id']] = 0;
        while ($cursor <= $end) {
            $date = $cursor->format('Y-m-d');
            if (in_array((int) $cursor->format('N'), $workingDays, true)
                && !isset($holidays[$date])
                && !isset($suspendedDates[$date])) {
                $suspendedDates[$date] = true;
                $actionDays[(int) $action['id']]++;
            }
            $cursor = $cursor->modify('+1 day');
        }
    }
    $actionDays = array_filter($actionDays, static fn(int $days): bool => $days > 0);

    return [
        'days' => count($suspendedDates),
        'scheduled_days' => $scheduledDays,
        'action_ids' => array_map('intval', array_keys($actionDays)),
        'action_days' => $actionDays,
    ];
}

/**
 * Compute the monthly advance repayment due for an employee.
 * Returns repayment snapshots with original, confirmed, outstanding, and
 * scheduled amounts for the payroll breakdown.
 */
function load_advance_repayments_due(int $employeeId, int $month, int $year): array
{
    $lastDay = (int) date('t', mktime(0, 0, 0, $month, 1, $year));
    $periodEnd = sprintf('%04d-%02d-%02d', $year, $month, $lastDay);
    $sql = "SELECT sa.id, sa.amount AS original_amount, sa.repayment_amount,
                   sa.repayment_start_date, sa.repayment_periods,
                   COALESCE((
                       SELECT SUM(ar.amount)
                       FROM advance_repayments ar
                       WHERE ar.salary_advance_id = sa.id AND ar.status = 'POSTED'
                   ), 0) AS total_repaid
            FROM salary_advances sa
            WHERE sa.employee_id = ?
              AND sa.status IN ('ACTIVE', 'PARTIALLY_PAID')
              AND sa.repayment_start_date <= ?";
    $advances = db_fetch_all($sql, [$employeeId, $periodEnd]);
    $due = [];
    foreach ($advances as $adv) {
        $repayment = (float) $adv['repayment_amount'];
        $totalRepaid = round((float) $adv['total_repaid'], 2);
        $outstanding = round(max(0, (float) $adv['original_amount'] - $totalRepaid), 2);
        $apply = min($repayment, $outstanding);
        if ($apply <= 0) continue;
        $due[] = [
            'advance_id' => (int) $adv['id'],
            'original_amount' => round((float) $adv['original_amount'], 2),
            'previous_repaid' => $totalRepaid,
            'outstanding_before' => $outstanding,
            'amount' => round($apply, 2),
            'outstanding_after' => round(max(0, $outstanding - $apply), 2),
        ];
    }
    return $due;
}

/**
 * Calculate the complete payroll entry for one employee for one month.
 *
 * @return array<string, mixed>
 */
function calculate_payroll_entry(array $employee, int $month, int $year): array
{
    $asOf = sprintf('%04d-%02d-15', $year, $month); // mid-month reference date
    $contractualBasic = employee_salary_as_of($employee, $asOf);
    $unpaidSuspension = load_employee_unpaid_suspension((int) $employee['id'], $month, $year);
    $unpaidSuspensionAmount = $unpaidSuspension['scheduled_days'] > 0
        ? round($contractualBasic * $unpaidSuspension['days'] / $unpaidSuspension['scheduled_days'], 2)
        : 0.0;
    $unpaidSuspensionAmount = min($contractualBasic, $unpaidSuspensionAmount);
    $suspensionEffects = [];
    foreach ($unpaidSuspension['action_days'] as $actionId => $days) {
        $suspensionEffects[] = [
            'action_id' => (int) $actionId,
            'days' => (int) $days,
            'amount' => $unpaidSuspension['scheduled_days'] > 0
                ? round($contractualBasic * $days / $unpaidSuspension['scheduled_days'], 2)
                : 0.0,
        ];
    }
    $basic = round(max(0, $contractualBasic - $unpaidSuspensionAmount), 2);

    $allowances = load_employee_allowances((int) $employee['id'], $asOf);
    $totalAllowances = 0.0;
    $taxableAllowances = 0.0;
    $nonTaxableAllowances = 0.0;
    foreach ($allowances as $a) {
        $amount = (float) $a['amount'];
        $totalAllowances += $amount;
        if ((bool) $a['is_taxable']) {
            $taxableAllowances += $amount;
        } else {
            $nonTaxableAllowances += $amount;
        }
    }
    $gross = $basic + $totalAllowances;
    $taxableEarnings = $basic + $taxableAllowances;

    $settings = load_employee_payroll_settings((int) $employee['id'], $asOf);
    $payeResult = $settings['paye_applicable']
        ? calculate_configured_tax('PAYE', $basic, $gross, $taxableEarnings, $asOf)
        : ['amount' => 0.0, 'rule' => null, 'calculation_base' => 0.0];
    $employeeNssfResult = $settings['nssf_applicable']
        ? calculate_configured_tax('NSSF_EMPLOYEE', $basic, $gross, $taxableEarnings, $asOf)
        : ['amount' => 0.0, 'rule' => null, 'calculation_base' => 0.0];
    $employerNssfResult = calculate_configured_tax(
        'NSSF_EMPLOYER',
        $basic,
        $gross,
        $taxableEarnings,
        $asOf
    );
    $otherStatutoryTaxes = [];
    foreach (load_other_salary_tax_types($asOf) as $taxType) {
        $type = (string) $taxType['tax_type'];
        $enabled = !empty($settings['tax_applicability'][$type]);
        $result = $enabled
            ? calculate_configured_tax($type, $basic, $gross, $taxableEarnings, $asOf)
            : ['amount' => 0.0, 'rule' => null, 'calculation_base' => 0.0];
        $otherStatutoryTaxes[$type] = [
            'name' => $result['rule']['name'] ?? $taxType['name'],
            'enabled' => $enabled,
            'applied' => $enabled && $result['rule'] !== null,
            'amount' => (float) $result['amount'],
            'rate' => $result['rule'] ? (int) $result['rule']['tax_rate'] : 0,
            'calculation_base' => $result['rule']
                ? (string) $result['rule']['calculation_base']
                : '',
            'tax_rule_id' => $result['rule'] ? (int) $result['rule']['id'] : null,
        ];
    }

    $deductions = load_employee_deductions(
        (int) $employee['id'],
        $asOf,
        $gross,
        $basic,
        $taxableEarnings
    );
    if ($payeResult['amount'] > 0 || $payeResult['rule']) {
        $deductions[] = payroll_tax_deduction_row(
            'PAYE',
            'PAYE',
            $payeResult,
            $settings['paye_applicable']
        );
    }
    if ($employeeNssfResult['amount'] > 0 || $employeeNssfResult['rule']) {
        $deductions[] = payroll_tax_deduction_row(
            'NSSF-EMP',
            'Employee NSSF',
            $employeeNssfResult,
            $settings['nssf_applicable']
        );
    }
    foreach ($otherStatutoryTaxes as $taxType => $tax) {
        if (!$tax['applied']) continue;
        $result = [
            'amount' => $tax['amount'],
            'rule' => [
                'id' => $tax['tax_rule_id'],
                'name' => $tax['name'],
                'tax_rate' => $tax['rate'],
                'calculation_base' => $tax['calculation_base'],
            ],
        ];
        $deductions[] = payroll_tax_deduction_row($taxType, $tax['name'], $result, true);
    }

    $totalDeductions = 0.0;
    foreach ($deductions as $d) {
        $totalDeductions += (float) $d['amount'];
    }

    $advanceDue = load_advance_repayments_due((int) $employee['id'], $month, $year);
    $advanceDeduction = 0.0;
    foreach ($advanceDue as $a) {
        $advanceDeduction += (float) $a['amount'];
    }
    $otherStatutoryTaxTotal = array_sum(array_column($otherStatutoryTaxes, 'amount'));

    $net = $gross - $totalDeductions - $advanceDeduction;
    $attendanceSummary = load_employee_attendance_summary((int) $employee['id'], $month, $year);

    return [
        'employee_id' => (int) $employee['id'],
        'employment_status' => employee_status_as_of($employee, $asOf),
        'contractual_basic_salary' => round($contractualBasic, 2),
        'unpaid_suspension' => [
            'days' => $unpaidSuspension['days'],
            'scheduled_days' => $unpaidSuspension['scheduled_days'],
            'amount' => round($unpaidSuspensionAmount, 2),
            'action_ids' => $unpaidSuspension['action_ids'],
            'effects' => $suspensionEffects,
        ],
        'basic_salary' => round($basic, 2),
        'allowances' => $allowances,
        'total_allowances' => round($totalAllowances, 2),
        'taxable_allowances' => round($taxableAllowances, 2),
        'non_taxable_allowances' => round($nonTaxableAllowances, 2),
        'gross_salary' => round($gross, 2),
        'taxable_earnings' => round($taxableEarnings, 2),
        'paye' => round((float) $payeResult['amount'], 2),
        'employee_nssf' => round((float) $employeeNssfResult['amount'], 2),
        'employer_nssf' => round((float) $employerNssfResult['amount'], 2),
        'statutory_taxes' => $otherStatutoryTaxes,
        'other_statutory_tax_total' => round($otherStatutoryTaxTotal, 2),
        'paye_applicable' => $settings['paye_applicable'],
        'nssf_applicable' => $settings['nssf_applicable'],
        'deductions' => $deductions,
        'total_deductions' => round($totalDeductions, 2),
        'advance_deduction' => round($advanceDeduction, 2),
        'advance_breakdown' => $advanceDue,
        'attendance_summary' => $attendanceSummary,
        'net_salary' => round($net, 2),
    ];
}

/**
 * Convert a configured tax result into the payroll deduction breakdown shape.
 */
function payroll_tax_deduction_row(string $code, string $name, array $result, bool $applicable): array
{
    $rule = $result['rule'];
    return [
        'deduction_type_id' => null,
        'name' => $name,
        'code' => $code,
        'calculation_method' => 'PERCENTAGE',
        'is_statutory' => true,
        'amount' => $applicable ? (float) $result['amount'] : 0.0,
        'applied_percentage' => $rule ? (int) $rule['tax_rate'] : 0,
        'calculation_base' => $rule ? (string) $rule['calculation_base'] : '',
        'tax_rule_id' => $rule ? (int) $rule['id'] : null,
        'source' => 'tax_rule',
    ];
}

/**
 * Apply the advances included in a payroll calculation after it is paid.
 */
function apply_advance_repayments_from_payroll(
    int $payrollEntryId,
    int $employeeId,
    int $userId,
    float $payrollDeduction,
    array $plannedRepayments
): void
{
    if (!$plannedRepayments && $payrollDeduction > 0) {
        throw new DomainException(
            'This payroll does not contain the advance repayment details needed for safe posting. Regenerate it before payment.'
        );
    }

    $plannedTotal = round(array_sum(array_map(
        static fn(array $repayment): float => (float) ($repayment['amount'] ?? 0),
        $plannedRepayments
    )), 2);
    if (abs($plannedTotal - round($payrollDeduction, 2)) > 0.009) {
        throw new DomainException(
            'Advance repayments changed after this payroll was prepared. Regenerate the payroll before paying it.'
        );
    }

    foreach ($plannedRepayments as $repayment) {
        $advanceId = (int) ($repayment['advance_id'] ?? 0);
        $amount = round((float) ($repayment['amount'] ?? 0), 2);
        if ($advanceId <= 0 || $amount <= 0) {
            throw new DomainException('The prepared payroll contains an invalid advance repayment.');
        }
        $advance = db_fetch_one('SELECT * FROM salary_advances WHERE id = ? FOR UPDATE', [$advanceId]);
        if (!$advance || (int) $advance['employee_id'] !== $employeeId
            || !in_array($advance['status'], ['ACTIVE', 'PARTIALLY_PAID'], true)) {
            throw new DomainException('An advance in this payroll is no longer available for repayment.');
        }
        $confirmed = advance_repayment_totals($advanceId);
        $outstanding = round(max(0, (float) $advance['amount'] - $confirmed['total_repaid']), 2);
        if ($amount > $outstanding + 0.009) {
            throw new DomainException(
                'An advance balance changed after this payroll was prepared. Regenerate the payroll before paying it.'
            );
        }

        $reference = 'PAY-' . $payrollEntryId . '-' . $advanceId;
        db_insert(
            "INSERT INTO advance_repayments
             (salary_advance_id, amount, repayment_date, transaction_reference, status, payroll_entry_id, recorded_by_user_id)
             VALUES (?, ?, ?, ?, 'POSTED', ?, ?)",
            [$advanceId, $amount, today_date(), $reference, $payrollEntryId, $userId]
        );
        reconcile_salary_advance($advanceId);
    }
}

/**
 * Cancel a payroll inside the caller's transaction.
 *
 * A paid period may only be reversed after an administrator confirms that its
 * salary disbursements were reversed outside this application.
 *
 * @return array{payments: int, repayments: int}
 */
function cancel_payroll_period(int $periodId, int $userId, string $reason, bool $externalReversalConfirmed): array
{
    $reason = trim($reason);
    if ($periodId <= 0 || $userId <= 0 || strlen($reason) < 10) {
        throw new DomainException('A payroll period, authorised user, and cancellation reason are required.');
    }

    $period = db_fetch_one('SELECT * FROM payroll_periods WHERE id = ? FOR UPDATE', [$periodId]);
    if (!$period) {
        throw new DomainException('Payroll period not found.');
    }
    if (!in_array($period['status'], ['DRAFT', 'PREPARED', 'APPROVED', 'PAID'], true)) {
        throw new DomainException('This payroll period cannot be cancelled from its current status.');
    }

    $paidPayroll = $period['status'] === 'PAID';
    if ($paidPayroll && !$externalReversalConfirmed) {
        throw new DomainException('Confirm that every salary disbursement was reversed outside NHL-HR.');
    }

    $entries = db_fetch_all(
        'SELECT id, status FROM payroll_entries WHERE payroll_period_id = ? ORDER BY id FOR UPDATE',
        [$periodId]
    );
    if (!$entries && $paidPayroll) {
        throw new DomainException('Payroll period has no entries to reverse.');
    }
    foreach ($entries as $entry) {
        if (($paidPayroll && $entry['status'] !== 'PAID')
            || (!$paidPayroll && !in_array($entry['status'], ['PENDING', 'APPROVED'], true))) {
            throw new DomainException('Payroll entry statuses do not match the period status.');
        }
    }

    $payments = db_fetch_all(
        "SELECT id, payroll_entry_id, status FROM salary_payments
         WHERE payroll_period_id = ? ORDER BY id FOR UPDATE",
        [$periodId]
    );
    if (($paidPayroll && count($payments) !== count($entries))
        || (!$paidPayroll && count($payments) !== 0)) {
        throw new DomainException('The salary-payment register does not match the payroll entries.');
    }
    foreach ($payments as $payment) {
        if ($payment['status'] !== 'POSTED') {
            throw new DomainException('A salary payment has already been voided.');
        }
    }

    $advanceReversals = 0;
    foreach ($entries as $entry) {
        $reversed = reverse_advance_repayments_for_payroll_entry(
            (int) $entry['id'],
            $userId,
            $reason
        );
        $advanceReversals += $reversed['count'];
    }

    $voidedPayments = 0;
    if ($paidPayroll) {
        $voidedPayments = db_execute(
            "UPDATE salary_payments
             SET status = 'VOIDED', voided_at = NOW(), voided_by_user_id = ?, void_reason = ?
             WHERE payroll_period_id = ? AND status = 'POSTED'",
            [$userId, substr($reason, 0, 255), $periodId]
        );
        if ($voidedPayments !== count($payments)) {
            throw new RuntimeException('Salary-payment records changed during cancellation.');
        }
    }

    $cancelledEntries = db_execute(
        "UPDATE payroll_entries SET status = 'CANCELLED'
         WHERE payroll_period_id = ? AND status IN ('PENDING', 'APPROVED', 'PAID')",
        [$periodId]
    );
    if ($cancelledEntries !== count($entries)) {
        throw new RuntimeException('Payroll entries changed during cancellation.');
    }
    $updated = db_execute(
        "UPDATE payroll_periods
         SET status = 'CANCELLED', total_paid = 0, cancelled_at = NOW(),
             cancelled_by_user_id = ?, cancellation_reason = ?
         WHERE id = ? AND status = ?",
        [$userId, substr($reason, 0, 255), $periodId, $period['status']]
    );
    if ($updated !== 1) {
        throw new RuntimeException('Payroll period changed during cancellation.');
    }

    log_audit(
        'CANCEL',
        'payroll_period',
        (string) $periodId,
        'Cancelled payroll: ' . substr($reason, 0, 220),
        ['advance_repayments_reversed' => $advanceReversals, 'salary_payments_voided' => $voidedPayments]
    );
    return ['payments' => $voidedPayments, 'repayments' => $advanceReversals];
}
