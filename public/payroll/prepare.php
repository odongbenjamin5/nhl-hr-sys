<?php
/**
 * Prepare Payroll - select month/year, calculate, save as DRAFT or PREPARED.
 *
 * Eligibility:
 *   - employment_status in {ACTIVE, PROBATION, ON_LEAVE}
 *   - basic_salary > 0
 *   - employed on or before the last day of the period
 *   - not terminated before the start of the period
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/payroll.php';
require_once __DIR__ . '/../../includes/components.php';
require_once __DIR__ . '/../../includes/layout.php';

start_session();
require_login();

// Handle prepare action
if ($_SERVER['REQUEST_METHOD'] === 'POST' && verify_csrf()) {
    $month = (int) post('month');
    $year  = (int) post('year');
    $action = post('action', 'draft'); // draft | prepare
    if ($month < 1 || $month > 12 || $year < 2020) redirect_with_error('/payroll/prepare.php', 'Invalid month/year.');

    // Check for existing period
    $existing = db_fetch_one("SELECT id, status FROM payroll_periods WHERE month = ? AND year = ?", [$month, $year]);
    $recalculating = $action === 'recalculate';
    if ($recalculating) {
        require_admin();
        if (!$existing || !in_array($existing['status'], ['PREPARED', 'APPROVED'], true)) {
            redirect_with_error('/payroll/monthly.php', 'Only a prepared or approved payroll can be recalculated.');
        }
    } elseif ($existing && in_array($existing['status'], ['PREPARED','APPROVED','PAID','CLOSED','CANCELLED'])) {
        redirect_with_error('/payroll/monthly.php', "Payroll for " . period_label($month, $year) . " is already {$existing['status']}.");
    }

    $status = $recalculating || $action === 'prepare' ? 'PREPARED' : 'DRAFT';

    db_begin_transaction();
    try {
        if ($existing) {
            $periodId = (int) $existing['id'];
            // Clear previous entries (if DRAFT)
            db_execute("DELETE FROM payroll_entries WHERE payroll_period_id = ?", [$periodId]);
        } else {
            $periodId = db_insert(
                "INSERT INTO payroll_periods (month, year, status, prepared_by_user_id, prepared_at) VALUES (?, ?, ?, ?, NOW())",
                [$month, $year, $status, current_user_id()]
            );
        }

        $periodStartDate = sprintf('%04d-%02d-01', $year, $month);
        $eligibleEmployees = db_fetch_all(
            "SELECT e.*, d.name AS department_name, p.title AS position_title
             FROM employees e
             LEFT JOIN departments d ON d.id = e.department_id
             LEFT JOIN positions p ON p.id = e.position_id
             WHERE e.employment_status IN ('ACTIVE','PROBATION','ON_LEAVE')
                OR e.status_effective_date >= ?
                OR e.termination_date >= ?",
            [$periodStartDate, $periodStartDate]
        );
        $totalGross = 0; $totalDeductions = 0; $totalNet = 0; $count = 0;

        foreach ($eligibleEmployees as $emp) {
            if (!is_eligible_for_payroll($emp, $month, $year)) continue;
            $calc = calculate_payroll_entry($emp, $month, $year);
            $allowanceBreakdown = json_encode(array_map(fn($a) => [
                'name' => $a['name'],
                'amount' => (float) $a['amount'],
                'is_taxable' => (bool) $a['is_taxable'],
            ], $calc['allowances']), JSON_UNESCAPED_UNICODE);
            $deductionBreakdown = json_encode(array_map(fn($d) => [
                'name' => $d['name'],
                'code' => $d['code'] ?? null,
                'amount' => (float) $d['amount'],
                'calculation_method' => $d['calculation_method'] ?? 'FIXED',
                'applied_percentage' => $d['applied_percentage'] ?? 0,
                'is_statutory' => !empty($d['is_statutory']),
                'source' => !empty($d['source_disciplinary_action_id'])
                    ? 'disciplinary'
                    : ($d['source'] ?? 'assignment'),
                'source_reference' => !empty($d['source_disciplinary_action_id'])
                    ? 'disciplinary_action:' . (int) $d['source_disciplinary_action_id']
                    : null,
            ], $calc['deductions']), JSON_UNESCAPED_UNICODE);
            $payrollBreakdown = json_encode([
                'basic_salary' => $calc['basic_salary'],
                'contractual_basic_salary' => $calc['contractual_basic_salary'],
                'unpaid_suspension' => $calc['unpaid_suspension'],
                'taxable_allowances' => $calc['taxable_allowances'],
                'non_taxable_allowances' => $calc['non_taxable_allowances'],
                'gross_salary' => $calc['gross_salary'],
                'taxable_earnings' => $calc['taxable_earnings'],
                'paye' => $calc['paye'],
                'employee_nssf' => $calc['employee_nssf'],
                'employer_nssf' => $calc['employer_nssf'],
                'paye_applicable' => $calc['paye_applicable'],
                'nssf_applicable' => $calc['nssf_applicable'],
                'statutory_taxes' => $calc['statutory_taxes'],
                'employment_status' => $calc['employment_status'],
                'attendance' => $calc['attendance_summary'],
                'advance_deduction' => $calc['advance_deduction'],
                'advance_breakdown' => $calc['advance_breakdown'],
                'other_deductions' => round(
                    $calc['total_deductions'] - $calc['paye'] - $calc['employee_nssf']
                        - $calc['other_statutory_tax_total'],
                    2
                ),
                'net_salary' => $calc['net_salary'],
            ], JSON_UNESCAPED_UNICODE);

            db_insert(
                "INSERT INTO payroll_entries
                 (payroll_period_id, employee_id, employee_number_snapshot, employee_name_snapshot, department_name_snapshot, position_title_snapshot,
                  basic_salary, total_allowances, taxable_allowances, non_taxable_allowances,
                  taxable_earnings, paye, employee_nssf, employer_nssf,
                  total_deductions, advance_deduction, gross_salary, net_salary,
                  allowance_breakdown, deduction_breakdown, payroll_breakdown, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [
                    $periodId, $calc['employee_id'], $emp['employee_number'],
                    trim($emp['first_name'] . ' ' . $emp['last_name'] . ($emp['other_names'] ? ' ' . $emp['other_names'] : '')),
                    $emp['department_name'], $emp['position_title'],
                    $calc['basic_salary'], $calc['total_allowances'],
                    $calc['taxable_allowances'], $calc['non_taxable_allowances'],
                    $calc['taxable_earnings'], $calc['paye'], $calc['employee_nssf'],
                    $calc['employer_nssf'], $calc['total_deductions'],
                    $calc['advance_deduction'], $calc['gross_salary'], $calc['net_salary'],
                    $allowanceBreakdown, $deductionBreakdown, $payrollBreakdown, 'PENDING'
                ]
            );
            $totalGross += $calc['gross_salary'];
            $totalDeductions += $calc['total_deductions'] + $calc['advance_deduction'];
            $totalNet += $calc['net_salary'];
            $count++;
        }

        $periodEndDate = sprintf('%04d-%02d-%02d', $year, $month, (int) date('t', mktime(0, 0, 0, $month, 1, $year)));
        $appliedActions = db_fetch_all(
            "SELECT id FROM disciplinary_actions
             WHERE status = 'APPROVED'
               AND ((action_type = 'MONETARY_DEDUCTION' AND payroll_month = ?)
                    OR (action_type = 'UNPAID_SUSPENSION' AND start_date <= ? AND end_date >= ?))
               AND EXISTS (
                   SELECT 1 FROM payroll_entries pe
                   WHERE pe.payroll_period_id = ? AND pe.employee_id = disciplinary_actions.employee_id
               )
             FOR UPDATE",
            [$periodStartDate, $periodEndDate, $periodStartDate, $periodId]
        );
        foreach ($appliedActions as $disciplinaryAction) {
            $disciplinaryActionId = (int) $disciplinaryAction['id'];
            db_insert(
                "INSERT INTO disciplinary_action_history
                 (disciplinary_action_id, previous_status, new_status, changed_by_user_id, comments)
                 VALUES (?, 'APPROVED', 'APPLIED', ?, ?)",
                [$disciplinaryActionId, current_user_id(), 'Included in payroll for ' . period_label($month, $year)]
            );
            db_execute(
                "UPDATE disciplinary_actions SET status = 'APPLIED' WHERE id = ? AND status = 'APPROVED'",
                [$disciplinaryActionId]
            );
        }

        // Update totals
        if ($status === 'PREPARED') {
            db_execute(
                "UPDATE payroll_periods
                 SET status = 'PREPARED', prepared_by_user_id = ?, prepared_at = NOW(),
                     approved_by_user_id = NULL, approved_at = NULL,
                     total_gross = ?, total_deductions = ?, total_net = ?
                 WHERE id = ?",
                [current_user_id(), round($totalGross, 2), round($totalDeductions, 2), round($totalNet, 2), $periodId]
            );
        } else {
            db_execute(
                "UPDATE payroll_periods SET status = 'DRAFT', total_gross = ?, total_deductions = ?, total_net = ? WHERE id = ?",
                [round($totalGross, 2), round($totalDeductions, 2), round($totalNet, 2), $periodId]
            );
        }

        log_audit($recalculating ? 'RECALCULATE' : 'PREPARE', 'payroll_period', (string)$periodId, "Prepared payroll for " . period_label($month, $year) . " — $count entries", [
            'month' => $month, 'year' => $year, 'count' => $count, 'gross' => $totalGross, 'net' => $totalNet
        ]);
        db_commit();
        redirect_with_success("/payroll/view.php?id=$periodId", "Payroll prepared for " . period_label($month, $year) . ". $count employees, total net " . money($totalNet) . ".");
    } catch (Throwable $ex) {
        db_roll_back();
        redirect_with_error('/payroll/prepare.php', 'Payroll preparation failed: ' . $ex->getMessage());
    }
}

// Default month/year = current
$defaultMonth = (int) date('n');
$defaultYear = (int) date('Y');

// Preview calculation for selected month/year (GET)
$previewMonth = (int) query('month', $defaultMonth);
$previewYear  = (int) query('year', $defaultYear);
$previewEntries = [];
$previewTotal = ['gross' => 0, 'deductions' => 0, 'net' => 0, 'count' => 0];

if (query('preview', '') === '1') {
    $periodStartDate = sprintf('%04d-%02d-01', $previewYear, $previewMonth);
    $eligibleEmployees = db_fetch_all(
        "SELECT e.*, d.name AS department_name, p.title AS position_title
         FROM employees e
         LEFT JOIN departments d ON d.id = e.department_id
         LEFT JOIN positions p ON p.id = e.position_id
         WHERE e.employment_status IN ('ACTIVE','PROBATION','ON_LEAVE')
            OR e.status_effective_date >= ?
            OR e.termination_date >= ?",
        [$periodStartDate, $periodStartDate]
    );
    foreach ($eligibleEmployees as $emp) {
        if (!is_eligible_for_payroll($emp, $previewMonth, $previewYear)) continue;
        $calc = calculate_payroll_entry($emp, $previewMonth, $previewYear);
        $calc['employee_number'] = $emp['employee_number'];
        $calc['employee_name'] = trim($emp['first_name'] . ' ' . $emp['last_name'] . ($emp['other_names'] ? ' ' . $emp['other_names'] : ''));
        $calc['department_name'] = $emp['department_name'] ?: '—';
        $previewEntries[] = $calc;
        $previewTotal['gross'] += $calc['gross_salary'];
        $previewTotal['deductions'] += $calc['total_deductions'] + $calc['advance_deduction'];
        $previewTotal['net'] += $calc['net_salary'];
        $previewTotal['count']++;
    }
}

$monthOptions = [];
for ($m = 1; $m <= 12; $m++) {
    $monthOptions[] = ['value' => $m, 'label' => month_name($m), 'selected' => $previewMonth === $m];
}
$yearOptions = [];
for ($y = 2024; $y <= (int) date('Y') + 1; $y++) {
    $yearOptions[] = ['value' => $y, 'label' => (string)$y, 'selected' => $previewYear === $y];
}

layout_header('Prepare Payroll', 'Calculate and prepare a monthly payroll');
breadcrumb([['label' => 'Payroll', 'href' => '/payroll/monthly.php'], ['label' => 'Prepare']]);
page_header('Prepare Payroll', 'Calculate and prepare a monthly payroll');
?>

<?php form_section('Step 1: Select Period'); ?>
    <form method="get">
        <div class="row g-2">
            <div class="col-md-3"><?php form_group('Month', form_select('month', $monthOptions)); ?></div>
            <div class="col-md-3"><?php form_group('Year', form_select('year', $yearOptions)); ?></div>
        </div>
        <button type="submit" name="preview" value="1" class="btn btn-secondary"><i class="bi bi-eye-fill"></i> Preview Eligible Employees</button>
    </form>
<?php card_end(); ?>

<?php if (query('preview', '') === '1'): ?>
    <?php
    card_start('Preview: ' . e(period_label($previewMonth, $previewYear)) . ' — ' . count($previewEntries) . ' eligible employees', '', true);
    if (empty($previewEntries)):
        empty_state('No eligible employees', 'No employees qualify for this period.', 'inbox');
    else:
        table_start(['Employee', 'Dept', 'Basic', 'Allowances', 'Gross', 'Deductions', 'Advance', 'Net']);
        foreach ($previewEntries as $e): ?>
            <tr>
                <td>
                    <div class="fw-semibold"><?= e($e['employee_name']) ?></div>
                    <div class="text-muted small"><code><?= e($e['employee_number']) ?></code></div>
                </td>
                <td class="text-muted small"><?= e($e['department_name']) ?></td>
                <td><?= e(money($e['basic_salary'])) ?></td>
                <td class="text-success"><?= e(money($e['total_allowances'])) ?></td>
                <td class="fw-semibold"><?= e(money($e['gross_salary'])) ?></td>
                <td class="text-danger"><?= e(money($e['total_deductions'])) ?></td>
                <td class="text-danger"><?= $e['advance_deduction'] > 0 ? e(money($e['advance_deduction'])) : '—' ?></td>
                <td class="fw-semibold text-success"><?= e(money($e['net_salary'])) ?></td>
            </tr>
            <?php
        endforeach;
        $footer = '<tr class="fw-bold border-top">'
            . '<td colspan="2">TOTALS (' . (int)$previewTotal['count'] . ' employees)</td>'
            . '<td>' . e(money(array_sum(array_column($previewEntries, 'basic_salary')))) . '</td>'
            . '<td class="text-success">' . e(money(array_sum(array_column($previewEntries, 'total_allowances')))) . '</td>'
            . '<td>' . e(money($previewTotal['gross'])) . '</td>'
            . '<td class="text-danger">' . e(money(array_sum(array_column($previewEntries, 'total_deductions')))) . '</td>'
            . '<td class="text-danger">' . e(money(array_sum(array_column($previewEntries, 'advance_deduction')))) . '</td>'
            . '<td class="text-success">' . e(money($previewTotal['net'])) . '</td>'
            . '</tr>';
        table_end($footer);
    endif;
    card_end();
    ?>

    <?php if (!empty($previewEntries)): ?>
        <?php form_section('Step 2: Save Payroll'); ?>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="month" value="<?= $previewMonth ?>">
                <input type="hidden" name="year" value="<?= $previewYear ?>">
                <p class="mb-3">Review the preview above. You can save as a draft to revisit later, or prepare the payroll now for approval.</p>
                <div class="btn-group">
                    <button type="submit" name="action" value="draft" class="btn btn-outline-secondary"><i class="bi bi-save"></i> Save as Draft</button>
                    <button type="submit" name="action" value="prepare" class="btn btn-success"><i class="bi bi-check2-circle"></i> Prepare for Approval</button>
                </div>
            </form>
        <?php card_end(); ?>
    <?php endif; ?>
<?php endif; ?>

<?php layout_footer(); ?>
