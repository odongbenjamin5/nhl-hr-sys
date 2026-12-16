<?php
/**
 * Generate Payslips - select a payroll period and view/print/download payslips.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/components.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/../../includes/reporting.php';

start_session();
require_login();

$periodId = (int) query('period_id', 0);
$periodMonth = (int) query('month', 0);
$periodYear = (int) query('year', 0);
$periodStatus = query('period_status', '');
$entrySearch = trim((string) query('search', ''));
$entryDeptId = (int) query('department_id', 0);
$entryStatus = query('status', '');
$format = query('format', '');
$printScope = query('print', '');
if (!in_array($periodStatus, ['', 'APPROVED', 'PAID', 'CLOSED'], true)) $periodStatus = '';
if (!in_array($entryStatus, ['', 'PENDING', 'APPROVED', 'PAID'], true)) $entryStatus = '';

$periodWhere = ["pp.status IN ('APPROVED','PAID','CLOSED')"];
$periodParams = [];
if ($periodMonth >= 1 && $periodMonth <= 12) { $periodWhere[] = 'pp.month = ?'; $periodParams[] = $periodMonth; }
if ($periodYear >= 2020) { $periodWhere[] = 'pp.year = ?'; $periodParams[] = $periodYear; }
if ($periodStatus !== '') { $periodWhere[] = 'pp.status = ?'; $periodParams[] = $periodStatus; }
$periodWhereSql = ' WHERE ' . implode(' AND ', $periodWhere);
$periodTotal = (int) db_fetch_scalar("SELECT COUNT(*) FROM payroll_periods pp$periodWhereSql", $periodParams);
$periodState = report_page_state($periodTotal);
$periodLimit = report_limit_sql($periodState, $format, $printScope);
$periods = db_fetch_all(
    "SELECT pp.*, (SELECT COUNT(*) FROM payroll_entries pe WHERE pe.payroll_period_id = pp.id) AS entry_count
     FROM payroll_periods pp
     $periodWhereSql
     ORDER BY pp.year DESC, pp.month DESC$periodLimit",
    $periodParams
);

if ($periodId) {
    $period = db_fetch_one("SELECT * FROM payroll_periods WHERE id = ?", [$periodId]);
    if (!$period) redirect_with_error('/payslips/generate.php', 'Period not found.');
    $entryWhere = ['pe.payroll_period_id = ?'];
    $entryParams = [$periodId];
    if ($entrySearch !== '') {
        $entryWhere[] = '(COALESCE(pe.employee_number_snapshot,e.employee_number) LIKE ?
                          OR COALESCE(pe.employee_name_snapshot,e.first_name) LIKE ?)';
        $like = '%' . $entrySearch . '%';
        array_push($entryParams, $like, $like);
    }
    if ($entryDeptId > 0) { $entryWhere[] = 'e.department_id = ?'; $entryParams[] = $entryDeptId; }
    if ($entryStatus !== '') { $entryWhere[] = 'pe.status = ?'; $entryParams[] = $entryStatus; }
    $entryWhereSql = ' WHERE ' . implode(' AND ', $entryWhere);
    $entryTotal = (int) db_fetch_scalar(
        "SELECT COUNT(*) FROM payroll_entries pe JOIN employees e ON e.id = pe.employee_id$entryWhereSql",
        $entryParams
    );
    $entryState = report_page_state($entryTotal);
    $entryLimit = report_limit_sql($entryState, $format, $printScope);
    $entries = db_fetch_all(
        "SELECT pe.*,
                COALESCE(pe.employee_number_snapshot, e.employee_number) AS employee_number,
                COALESCE(pe.employee_name_snapshot, TRIM(CONCAT_WS(' ', e.first_name, e.last_name, NULLIF(e.other_names, '')))) AS employee_name,
                COALESCE(pe.department_name_snapshot, d.name) AS department_name,
                COALESCE(pe.position_title_snapshot, p.title) AS position_title,
                e.gender, e.department_id, e.position_id,
                e.bank_name, e.bank_account_number, e.bank_account_name
         FROM payroll_entries pe
         JOIN employees e ON e.id = pe.employee_id
         LEFT JOIN departments d ON d.id = e.department_id
         LEFT JOIN positions p ON p.id = e.position_id
         $entryWhereSql
         ORDER BY COALESCE(pe.employee_number_snapshot, e.employee_number)$entryLimit",
        $entryParams
    );
}

$departments = db_fetch_all("SELECT id, name FROM departments WHERE is_active = 1 ORDER BY name");

layout_header('Generate Payslips', 'Print or download payslips for a payroll period');
render_report_header('Payslip Register', array_values(report_filters_active([
    'month' => 'Payroll month',
    'year' => 'Payroll year',
    'period_status' => 'Period status',
    'search' => 'Employee search',
    'department_id' => 'Department',
    'status' => 'Payment status',
])));
page_header('Generate Payslips', 'Choose a payroll period to generate payslips');
?>
<form method="get" class="card card-body shadow-sm mb-3 no-print">
    <?php if ($periodId): ?><input type="hidden" name="period_id" value="<?= (int) $periodId ?>"><?php endif; ?>
    <div class="row g-2 align-items-end">
        <?php if (!$periodId): ?>
            <div class="col-md-2"><label class="form-label small text-muted mb-1">Month</label><select name="month" class="form-select"><option value="">All</option><?php for ($m=1;$m<=12;$m++): ?><option value="<?= $m ?>" <?= $periodMonth === $m ? 'selected' : '' ?>><?= e(month_name($m)) ?></option><?php endfor; ?></select></div>
            <div class="col-md-2"><label class="form-label small text-muted mb-1">Year</label><input type="number" name="year" class="form-control" value="<?= $periodYear ?: '' ?>" min="2020"></div>
            <div class="col-md-2"><label class="form-label small text-muted mb-1">Status</label><select name="period_status" class="form-select"><option value="">All</option><?php foreach (['APPROVED','PAID','CLOSED'] as $s): ?><option value="<?= $s ?>" <?= $periodStatus === $s ? 'selected' : '' ?>><?= e(humanize_enum($s)) ?></option><?php endforeach; ?></select></div>
        <?php else: ?>
            <div class="col-md-3"><label class="form-label small text-muted mb-1">Search</label><input type="text" name="search" class="form-control" value="<?= e($entrySearch) ?>" placeholder="Employee or number"></div>
            <div class="col-md-2"><label class="form-label small text-muted mb-1">Department</label><select name="department_id" class="form-select"><option value="">All</option><?php foreach ($departments as $d): ?><option value="<?= (int) $d['id'] ?>" <?= $entryDeptId === (int) $d['id'] ? 'selected' : '' ?>><?= e($d['name']) ?></option><?php endforeach; ?></select></div>
            <div class="col-md-2"><label class="form-label small text-muted mb-1">Payment Status</label><select name="status" class="form-select"><option value="">All</option><?php foreach (['PENDING','APPROVED','PAID'] as $s): ?><option value="<?= $s ?>" <?= $entryStatus === $s ? 'selected' : '' ?>><?= e(humanize_enum($s)) ?></option><?php endforeach; ?></select></div>
        <?php endif; ?>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Rows</label><select name="per_page" class="form-select"><?php foreach ([5, 10, 25, 50, 100] as $size): ?><option value="<?= $size ?>" <?= ($periodId ? $entryState['per_page'] : $periodState['per_page']) === $size ? 'selected' : '' ?>><?= $size ?></option><?php endforeach; ?><option value="all" <?= ($periodId ? $entryState['per_page'] : $periodState['per_page']) === 0 ? 'selected' : '' ?>>All</option></select></div>
        <div class="col-auto"><button type="submit" class="btn btn-primary">Apply Filters</button><a href="<?= e(app_url('/payslips/generate.php' . ($periodId ? '?period_id=' . (int) $periodId : ''))) ?>" class="btn btn-outline-secondary">Clear</a></div>
    </div>
</form>
<div class="mb-3 no-print"><?= render_report_print_buttons(report_print_href('all'), '') ?></div>

<?php if (!$periodId): ?>
    <?php card_start('Select a Payroll Period', '', true); ?>
        <?php if (empty($periods)): ?>
            <?php empty_state('No approved payroll periods', 'Prepare and approve a payroll first.', 'printer'); ?>
        <?php else: ?>
            <?php table_start(['Period', 'Employees', 'Net Total', 'Status', ['label' => 'Actions', 'class' => 'text-end']]); ?>
                <?php foreach ($periods as $p): ?>
                    <tr>
                        <td class="fw-semibold"><?= e(period_label((int)$p['month'], (int)$p['year'])) ?></td>
                        <td><?= (int)$p['entry_count'] ?></td>
                        <td class="fw-semibold"><?= e(money($p['total_net'])) ?></td>
                        <td><?= payroll_status_badge($p['status']) ?></td>
                        <td class="text-end">
                            <a href="<?= e(app_url('/payslips/generate.php?period_id=' . (int) $p['id'])) ?>" class="btn btn-primary btn-sm"><i class="bi bi-printer-fill"></i> Generate</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php table_end(); ?>
            <?php if ($printScope !== 'all') render_report_pagination($periodState); ?>
        <?php endif; ?>
    <?php card_end(); ?>
<?php else: ?>
    <?php
    breadcrumb([
        ['label' => 'Payslips', 'href' => '/payslips/generate.php'],
        ['label' => period_label((int)$period['month'], (int)$period['year'])],
    ]);
    $periodActions = '';
    if (!empty($entries)) {
        $periodActions .= btn(
            'Salary and Signature Sheet',
            '/payslips/view.php?period_id=' . (int) $periodId . '&type=salary',
            'outline-primary',
            'sm',
            'printer'
        );
        $periodActions .= btn(
            'Employee Position and Payment Acknowledgement Sheet',
            '/payslips/view.php?period_id=' . (int) $periodId . '&type=position',
            'outline-primary',
            'sm',
            'printer'
        );
    }
    $periodActions .= btn('Choose Another Period', '/payslips/generate.php', 'outline-secondary', 'sm', 'arrow-left');
    page_header(
        'Payslips for ' . period_label((int)$period['month'], (int)$period['year']),
        count($entries) . ' employees',
        $periodActions
    );
    ?>
    <?php
    card_start('Payslips for ' . e(period_label((int)$period['month'], (int)$period['year'])), '<span class="text-muted small">' . count($entries) . ' employees</span>', true);
    if (empty($entries)):
        empty_state('No payslips', 'This payroll period has no entries.', 'inbox');
    else:
        table_start(['Employee', 'Payment Status', ['label' => 'Print sheet', 'class' => 'text-end']]);
        foreach ($entries as $pe): ?>
            <tr>
                <td>
                    <div class="fw-semibold"><?= e($pe['employee_name']) ?></div>
                    <div class="text-muted small"><code><?= e($pe['employee_number']) ?></code></div>
                </td>
                <td><?= badge(humanize_enum($pe['status']), $pe['status'] === 'PAID' ? 'success' : 'warning') ?></td>
                <td class="text-end">
                    <a href="<?= e(app_url('/payslips/view.php?entry_id=' . (int) $pe['id'])) ?>" class="btn btn-outline-secondary btn-sm" target="_blank" rel="noopener"><i class="bi bi-eye"></i> View / Print</a>
                </td>
            </tr>
            <?php
        endforeach;
        table_end();
        if ($printScope !== 'all') render_report_pagination($entryState);
    endif;
    card_end();
    ?>
<?php endif; ?>
<?php render_report_auto_print(); ?>
<?php layout_footer(); ?>
