<?php
/**
 * Advance Repayments - record manual repayments against an advance.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/components.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/../../includes/reporting.php';
require_once __DIR__ . '/../../includes/advances.php';

start_session();
require_login();

$advanceId = (int) query('advance_id', 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verify_csrf()) {
    $action = post('action', 'repay');
    $advanceId = (int) post('advance_id');
    if ($action === 'cancel') {
        require_admin();
        $reason = trim((string) post('cancellation_reason', ''));
        if (!$advanceId || strlen($reason) < 10) {
            redirect_with_error('/advances/history.php', 'Select an advance and enter an authorised cancellation reason.');
        }

        try {
            db_transaction(function () use ($advanceId, $reason): void {
                cancel_salary_advance($advanceId, current_user_id(), $reason);
            });
        } catch (DomainException $exception) {
            redirect_with_error("/advances/repayments.php?advance_id=$advanceId", $exception->getMessage());
        } catch (Throwable $exception) {
            error_log('Advance cancellation failed: ' . $exception->getMessage());
            redirect_with_error("/advances/repayments.php?advance_id=$advanceId", 'Advance could not be cancelled.');
        }
        redirect_with_success("/advances/repayments.php?advance_id=$advanceId", 'Advance cancelled with the authorised reason.');
    }

    $amount = parse_money(post('amount', '0'));
    $repaymentDate = post('repayment_date') ?: today_date();
    $requestToken = (string) post('request_token', '');

    if (!$advanceId || $amount <= 0 || !is_valid_date($repaymentDate)
        || !preg_match('/^[a-f0-9]{32}$/', $requestToken)) {
        redirect_with_error('/advances/repayments.php', 'Advance, positive amount, valid repayment date, and transaction token are required.');
    }

    try {
        db_transaction(function () use ($advanceId, $amount, $repaymentDate, $requestToken): void {
            record_direct_advance_repayment(
                $advanceId,
                $amount,
                $repaymentDate,
                current_user_id(),
                'DIRECT-' . $requestToken
            );
            log_audit('CREATE', 'advance_repayment', (string) $advanceId, "Recorded repayment of " . money($amount));
        });
    } catch (DomainException $ex) {
        redirect_with_error("/advances/repayments.php?advance_id=$advanceId", $ex->getMessage());
    } catch (Throwable $ex) {
        error_log('Advance repayment failed: ' . $ex->getMessage());
        redirect_with_error("/advances/repayments.php?advance_id=$advanceId", 'Repayment could not be recorded. Please try again.');
    }
    redirect_with_success("/advances/repayments.php?advance_id=$advanceId", 'Repayment recorded.');
}

// If no advance selected, list all active advances
if (!$advanceId) {
    $search = trim((string) query('search', ''));
    $format = query('format', '');
    $printScope = query('print', '');
    $where = ["sa.status IN ('ACTIVE', 'PARTIALLY_PAID')"];
    $params = [];
    if ($search !== '') {
        $where[] = '(e.employee_number LIKE ? OR e.first_name LIKE ? OR e.last_name LIKE ?)';
        $like = '%' . $search . '%';
        array_push($params, $like, $like, $like);
    }
    $whereSql = ' WHERE ' . implode(' AND ', $where);
    $totalRows = (int) db_fetch_scalar(
        "SELECT COUNT(*) FROM salary_advances sa JOIN employees e ON e.id = sa.employee_id$whereSql",
        $params
    );
    $state = report_page_state($totalRows);
    $limit = report_limit_sql($state, $format, $printScope);
    $advances = db_fetch_all(
        "SELECT sa.*, e.employee_number, e.first_name, e.last_name, uc.name AS cancelled_by_name,
                COALESCE(repaid.total_repaid, 0) AS total_repaid,
                GREATEST(sa.amount - COALESCE(repaid.total_repaid, 0), 0) AS outstanding_balance
         FROM salary_advances sa JOIN employees e ON e.id = sa.employee_id
         LEFT JOIN users uc ON uc.id = sa.cancelled_by_user_id
         LEFT JOIN (
             SELECT salary_advance_id, SUM(amount) AS total_repaid
             FROM advance_repayments WHERE status = 'POSTED'
             GROUP BY salary_advance_id
         ) repaid ON repaid.salary_advance_id = sa.id
         $whereSql
         ORDER BY sa.date_issued DESC$limit",
        $params
    );
    layout_header('Advance Repayments', 'Choose an advance to record a repayment');
    render_report_header('Active Advance Register', array_values(report_filters_active(['search' => 'Search'])));
    page_header('Advance Repayments', 'Select an active advance to record a manual repayment.',
        btn('View All Advances', '/advances/history.php', 'outline-secondary', 'sm', 'clock-history'));
    ?>
    <form method="get" class="card card-body shadow-sm mb-3 no-print">
        <div class="row g-2 align-items-end">
            <div class="col-md-6"><label class="form-label small text-muted mb-1">Search</label><input type="text" name="search" class="form-control" value="<?= e($search) ?>" placeholder="Employee or number"></div>
            <div class="col-md-2"><label class="form-label small text-muted mb-1">Rows</label><select name="per_page" class="form-select"><?php foreach ([5, 10, 25, 50, 100] as $size): ?><option value="<?= $size ?>" <?= $state['per_page'] === $size ? 'selected' : '' ?>><?= $size ?></option><?php endforeach; ?><option value="all" <?= $state['per_page'] === 0 ? 'selected' : '' ?>>All</option></select></div>
            <div class="col-auto"><button type="submit" class="btn btn-primary">Apply Filters</button><a href="<?= e(app_url('/advances/repayments.php')) ?>" class="btn btn-outline-secondary">Clear</a></div>
        </div>
    </form>
    <div class="mb-3 no-print"><?= render_report_print_buttons(report_print_href('all'), '') ?></div>
    <?php
    card_start('', '', true);
    if (empty($advances)):
        empty_state('No active advances', 'All advances are fully repaid.', 'check-circle');
    else:
        table_start(['Employee', 'Issued', 'Outstanding', 'Monthly', ['label' => 'Actions', 'class' => 'text-end']]);
        foreach ($advances as $a): ?>
            <tr>
                <td>
                    <a href="<?= e(app_url('/employees/profile.php?id=' . (int) $a['employee_id'])) ?>" class="text-decoration-none">
                        <div class="fw-semibold"><?= e($a['first_name'] . ' ' . $a['last_name']) ?></div>
                        <div class="text-muted small"><code><?= e($a['employee_number']) ?></code></div>
                    </a>
                </td>
                <td class="text-muted small"><?= e(fmt_date($a['date_issued'])) ?></td>
                <td class="text-danger fw-semibold"><?= e(money($a['outstanding_balance'])) ?></td>
                <td><?= e(money($a['repayment_amount'])) ?></td>
                <td class="text-end">
                    <a href="<?= e(app_url('/advances/repayments.php?advance_id=' . (int) $a['id'])) ?>" class="btn btn-outline-secondary btn-sm"><i class="bi bi-cash-coin"></i> Record Repayment</a>
                </td>
            </tr>
            <?php
        endforeach;
        table_end();
        if ($printScope !== 'all') render_report_pagination($state);
    endif;
    card_end();
    render_report_auto_print();
    layout_footer();
    exit;
}

// Show detail + form for selected advance
$adv = db_fetch_one(
    "SELECT sa.*, e.employee_number, e.first_name, e.last_name,
            COALESCE(repaid.total_repaid, 0) AS total_repaid,
            GREATEST(sa.amount - COALESCE(repaid.total_repaid, 0), 0) AS outstanding_balance
     FROM salary_advances sa JOIN employees e ON e.id = sa.employee_id
     LEFT JOIN (
         SELECT salary_advance_id, SUM(amount) AS total_repaid
         FROM advance_repayments WHERE status = 'POSTED'
         GROUP BY salary_advance_id
     ) repaid ON repaid.salary_advance_id = sa.id
     WHERE sa.id = ?",
    [$advanceId]
);
if (!$adv) redirect_with_error('/advances/history.php', 'Advance not found.');

$format = query('format', '');
$printScope = query('print', '');
$totalRows = (int) db_fetch_scalar(
    "SELECT COUNT(*) FROM advance_repayments WHERE salary_advance_id = ?",
    [$advanceId]
);
$state = report_page_state($totalRows);
$limit = report_limit_sql($state, $format, $printScope);
$repayments = db_fetch_all(
    "SELECT ar.*, u.name AS recorded_by_name, pp.month AS payroll_month, pp.year AS payroll_year
     FROM advance_repayments ar
     LEFT JOIN users u ON u.id = ar.recorded_by_user_id
     LEFT JOIN payroll_entries pe ON pe.id = ar.payroll_entry_id
     LEFT JOIN payroll_periods pp ON pp.id = pe.payroll_period_id
     WHERE ar.salary_advance_id = ?
     ORDER BY ar.repayment_date DESC, ar.id DESC$limit",
    [$advanceId]
);

layout_header('Advance Repayments', $adv['employee_number'] . ' — outstanding ' . money($adv['outstanding_balance']));
render_report_header('Advance Repayment History', []);
breadcrumb([
    ['label' => 'Advances', 'href' => '/advances/history.php'],
    ['label' => $adv['employee_number']],
]);
page_header('Advance Repayments', '',
    btn('Back', '/advances/history.php', 'outline-secondary', 'sm', 'arrow-left'));
$requestToken = bin2hex(random_bytes(16));
?>
<form method="get" class="card card-body shadow-sm mb-3 no-print">
    <input type="hidden" name="advance_id" value="<?= (int) $advanceId ?>">
    <div class="row g-2 align-items-end">
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Rows</label><select name="per_page" class="form-select"><?php foreach ([5, 10, 25, 50, 100] as $size): ?><option value="<?= $size ?>" <?= $state['per_page'] === $size ? 'selected' : '' ?>><?= $size ?></option><?php endforeach; ?><option value="all" <?= $state['per_page'] === 0 ? 'selected' : '' ?>>All</option></select></div>
        <div class="col-auto"><button type="submit" class="btn btn-primary">Apply</button></div>
    </div>
</form>
<div class="mb-3 no-print"><?= render_report_print_buttons(report_print_href('all'), '') ?></div>

<?php card_start('Advance Details'); ?>
<?php
detail_list([
    ['label' => 'Employee', 'value' => $adv['first_name'] . ' ' . $adv['last_name']],
    ['label' => 'Employee Number', 'html' => '<code>' . e($adv['employee_number']) . '</code>'],
    ['label' => 'Amount Issued', 'value' => money($adv['amount'])],
    ['label' => 'Date Issued', 'value' => fmt_date($adv['date_issued'])],
    ['label' => 'Monthly Repayment', 'value' => money($adv['repayment_amount'])],
    ['label' => 'Total Repaid', 'html' => '<span class="text-success">' . e(money($adv['total_repaid'])) . '</span>'],
    ['label' => 'Outstanding Balance', 'html' => '<span class="text-danger fw-bold">' . e(money($adv['outstanding_balance'])) . '</span>'],
    ['label' => 'Status', 'html' => badge(
        humanize_enum($adv['status']),
        in_array($adv['status'], ['ACTIVE', 'PARTIALLY_PAID'], true) ? 'warning' : ($adv['status'] === 'CLEARED' ? 'success' : 'secondary')
    )],
    ...($adv['status'] === 'CANCELLED' ? [
        ['label' => 'Cancellation Reason', 'value' => $adv['cancellation_reason'] ?: '—'],
        ['label' => 'Cancelled By', 'value' => $adv['cancelled_by_name'] ?: '—'],
        ['label' => 'Cancelled At', 'value' => fmt_date($adv['cancelled_at'], true)],
    ] : []),
]);
?>
<?php card_end(); ?>

<?php if (in_array($adv['status'], ['ACTIVE', 'PARTIALLY_PAID'], true) && (float)$adv['outstanding_balance'] > 0): ?>
    <?php form_section('Record Manual Repayment'); ?>
        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="advance_id" value="<?= (int)$adv['id'] ?>">
            <input type="hidden" name="request_token" value="<?= e($requestToken) ?>">
            <div class="row g-2">
                <div class="col-md-6"><?php form_group('Amount (UGX)', form_input('amount', number_format((float)$adv['repayment_amount'], 0, '.', ','), 'text', true), true, 'Outstanding: ' . money($adv['outstanding_balance'])); ?></div>
                <div class="col-md-6"><?php form_group('Repayment Date', form_input('repayment_date', today_date(), 'date')); ?></div>
            </div>
            <?= btn_submit('Record Repayment', 'primary', '', 'cash-coin') ?>
        </form>
    <?php card_end(); ?>
<?php endif; ?>

<?php if (in_array($adv['status'], ['ACTIVE', 'PARTIALLY_PAID'], true)
    && (current_user()['role'] ?? '') === 'HR_ADMIN'): ?>
    <form method="post" class="card card-body border-danger mb-3"
          onsubmit="return confirm('Cancel this advance and stop all future repayments? This action requires an authorised reason.');">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="cancel">
        <input type="hidden" name="advance_id" value="<?= (int) $adv['id'] ?>">
        <label class="form-label fw-semibold text-danger" for="advance-cancellation-reason">Cancel Advance</label>
        <p class="small text-muted">The outstanding amount remains in the audit history and will no longer be recovered through payroll.</p>
        <textarea class="form-control mb-2" id="advance-cancellation-reason" name="cancellation_reason"
                  rows="2" minlength="10" maxlength="255" required></textarea>
        <div><button type="submit" class="btn btn-outline-danger">Cancel Advance</button></div>
    </form>
<?php endif; ?>

<?php
card_start('Repayment History', '', true);
if (empty($repayments)):
    empty_state('No repayments recorded', 'Manual or payroll-deducted repayments will appear here.', 'arrow-repeat');
else:
    table_start(['Date', 'Amount', 'Method', 'Payroll Period', 'Transaction Reference', 'Status', 'Recorded By']);
    foreach ($repayments as $r): ?>
        <tr>
            <td class="text-muted small"><?= e(fmt_date($r['repayment_date'])) ?></td>
            <td class="fw-semibold"><?= e(money($r['amount'])) ?></td>
            <td><?= $r['payroll_entry_id'] === null ? 'Direct' : 'Payroll' ?></td>
            <td><?= $r['payroll_month'] ? e(period_label((int) $r['payroll_month'], (int) $r['payroll_year'])) : '—' ?></td>
            <td><code><?= e($r['transaction_reference']) ?></code></td>
            <td><?= badge(humanize_enum($r['status']), $r['status'] === 'POSTED' ? 'success' : 'secondary') ?></td>
            <td class="text-muted small"><?= e($r['recorded_by_name'] ?: '—') ?></td>
        </tr>
        <?php
    endforeach;
    table_end();
    if ($printScope !== 'all') render_report_pagination($state);
endif;
card_end();
render_report_auto_print();
layout_footer();
