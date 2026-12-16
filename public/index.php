<?php
/**
 * Root entry point.
 *
 * - GET /  : if logged in → dashboard; if not → login form.
 * - POST / : process login credentials. On success → render dashboard
 *            directly (no redirect, so no cookie lost through proxy).
 *            On failure → redirect with a one-time login error.
 *
 * Successful logins render the dashboard directly so a reverse proxy /
 * preview gateway cannot lose the new session cookie during a redirect.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/functions.php';

start_session();

// Handle login form submission (POST to /)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !is_logged_in()) {
    clear_login_flash();
    $emailInput = $_POST['email'] ?? null;
    $passwordInput = $_POST['password'] ?? null;
    $email = is_string($emailInput) ? trim($emailInput) : '';
    $password = is_string($passwordInput) ? $passwordInput : '';
    if ($email === '' || $password === '' || !is_valid_email($email) || !attempt_login($email, $password)) {
        set_login_error_flash('Invalid email or password. Only HR accounts can log in.');
        redirect('/');
    }
}

// Handle logout query param (fallback)
if (isset($_GET['logout'])) {
    logout();
}

// If still not logged in, render the login form (covers both GET and failed POST)
if (!is_logged_in()) {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    $company = db_fetch_one("SELECT name FROM company LIMIT 1");
    $companyName = $company ? $company['name'] : APP_SHORT_NAME;
    $loginFlash = consume_login_flash();
    $errorMessage = $loginFlash['message'] ?? '';
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>HR Login — <?= e($companyName) ?></title>
    <link rel="stylesheet" href="<?= ASSETS_URL ?>/vendor/bootstrap/css/bootstrap.min.css">
    <link rel="stylesheet" href="<?= ASSETS_URL ?>/vendor/bootstrap-icons/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="<?= ASSETS_URL ?>/css/app.css">
</head>
<body class="login-page">
    <div class="login-card">
        <div class="login-logo"><?= e($companyName) ?></div>
        <div class="login-subtitle">HR &amp; Payroll Management System</div>

        <?php if ($errorMessage): ?>
            <div id="login-error" class="alert alert-danger d-flex align-items-center py-2 mb-3">
                <i class="bi bi-exclamation-triangle-fill me-2"></i>
                <div class="small"><?= e($errorMessage) ?></div>
            </div>
        <?php endif; ?>

        <form method="post" action="">
            <div class="mb-3">
                <label for="email" class="form-label small fw-semibold text-uppercase">HR Email</label>
                <div class="input-group">
                    <span class="input-group-text bg-light"><i class="bi bi-envelope-fill"></i></span>
                    <input type="email" class="form-control" id="email" name="email" placeholder="you@nhl.co.ug" required autofocus>
                </div>
            </div>
            <div class="mb-3">
                <label for="password" class="form-label small fw-semibold text-uppercase">Password</label>
                <div class="input-group">
                    <span class="input-group-text bg-light"><i class="bi bi-lock-fill"></i></span>
                    <input type="password" class="form-control" id="password" name="password" placeholder="••••••••" required>
                </div>
            </div>
            <button type="submit" class="btn btn-primary w-100 py-2 fw-semibold">
                <i class="bi bi-box-arrow-in-right"></i> Sign in to HR Console
            </button>
        </form>

        <div class="alert alert-light border-start border-3 border-warning mt-3 py-2 small">
            <strong>Authorised HR personnel only.</strong><br>
            Employees do not have system accounts.
        </div>
    </div>
    <script>
    window.addEventListener('pageshow', function(event) {
        if (event.persisted) {
            var oldLoginError = document.getElementById('login-error');
            if (oldLoginError) oldLoginError.remove();
        }
    });
    </script>
</body>
</html>
    <?php
    exit;
}

// ---- Authenticated: render the dashboard ----
require_once __DIR__ . '/../includes/payroll.php';
require_once __DIR__ . '/../includes/layout.php';

// ---------------------------------------------------------------
// Compute all KPIs
// ---------------------------------------------------------------
$byStatus = db_fetch_all(
    "SELECT employment_status AS status, COUNT(*) AS count
     FROM employees
     GROUP BY employment_status
     ORDER BY count DESC"
);
$employeeCounts = [];
foreach ($byStatus as $statusRow) {
    $employeeCounts[(string) ($statusRow['status'] ?? '')] = (int) $statusRow['count'];
}
$totalEmployees = array_sum($employeeCounts);
$activeEmployees = $employeeCounts['ACTIVE'] ?? 0;
$probationEmployees = $employeeCounts['PROBATION'] ?? 0;
$onLeaveEmployees = $employeeCounts['ON_LEAVE'] ?? 0;
$suspendedEmployees = $employeeCounts['SUSPENDED'] ?? 0;
$inactiveEmployees = $totalEmployees - $activeEmployees - $probationEmployees - $suspendedEmployees - $onLeaveEmployees;


// Total gross (basic + active allowances, all ACTIVE/PROBATION/ON_LEAVE)
$totalGross = (float) db_fetch_scalar(
    "SELECT COALESCE(SUM(e.basic_salary), 0)
     FROM employees e
     WHERE e.employment_status IN ('ACTIVE','PROBATION','ON_LEAVE')"
);

// Contracts expiring within 30 days
$contractsExpiring = db_fetch_all(
    "SELECT e.id, e.employee_number, e.first_name, e.last_name, e.contract_end_date,
            d.name AS department_name, p.title AS position_title
     FROM employees e
     LEFT JOIN departments d ON d.id = e.department_id
     LEFT JOIN positions p ON p.id = e.position_id
     WHERE e.contract_end_date IS NOT NULL
       AND e.contract_end_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY)
       AND e.employment_status IN ('ACTIVE','PROBATION','ON_LEAVE')
     ORDER BY e.contract_end_date ASC
     LIMIT 10"
);

// Recent hires (last 5)
$recentHires = db_fetch_all(
    "SELECT e.id, e.employee_number, e.first_name, e.last_name, e.employment_date, e.employment_status,
            d.name AS department_name, p.title AS position_title
     FROM employees e
     LEFT JOIN departments d ON d.id = e.department_id
     LEFT JOIN positions p ON p.id = e.position_id
     ORDER BY e.employment_date DESC, e.id DESC
     LIMIT 5"
);

// Employees by department (for bar chart)
$byDepartment = db_fetch_all(
    "SELECT d.name AS dept_name, COUNT(e.id) AS count
     FROM departments d
     LEFT JOIN employees e ON e.department_id = d.id
     GROUP BY d.id, d.name
     ORDER BY count DESC"
);

// Current monthly payroll totals
$currentMonth = (int) date('n');
$currentYear  = (int) date('Y');
$currentPayroll = db_fetch_one(
    "SELECT *,
            (month = ? AND year = ?) AS is_current_period
     FROM payroll_periods
     ORDER BY is_current_period DESC, year DESC, month DESC
     LIMIT 1",
    [$currentMonth, $currentYear]
);
$currentPayrollId = (int) ($currentPayroll['id'] ?? 0);
$payrollSummary = db_fetch_one(
    "SELECT
         (SELECT COALESCE(SUM(total_deductions + advance_deduction), 0)
          FROM payroll_entries WHERE payroll_period_id = ?) AS total_deductions,
         (SELECT COALESCE(SUM(net_salary), 0)
          FROM payroll_entries WHERE payroll_period_id = ?) AS total_net,
         (SELECT COALESCE(SUM(amount), 0)
          FROM salary_payments WHERE payroll_period_id = ? AND status = 'POSTED') AS total_paid",
    [$currentPayrollId, $currentPayrollId, $currentPayrollId]
);
$totalDeductions = (float) ($payrollSummary['total_deductions'] ?? 0);
$totalNet = (float) ($payrollSummary['total_net'] ?? 0);
$totalPaid = (float) ($payrollSummary['total_paid'] ?? 0);
$unpaidSalaries = $totalNet - $totalPaid;

// Outstanding salary advances
$outstandingAdvances = (float) db_fetch_scalar(
    "SELECT COALESCE(SUM(GREATEST(sa.amount - COALESCE(repaid.total_repaid, 0), 0)), 0)
     FROM salary_advances sa
     LEFT JOIN (
         SELECT salary_advance_id, SUM(amount) AS total_repaid
         FROM advance_repayments WHERE status = 'POSTED'
         GROUP BY salary_advance_id
     ) repaid ON repaid.salary_advance_id = sa.id
     WHERE sa.status IN ('ACTIVE', 'PARTIALLY_PAID')"
);

// Status color map
$statusColors = [
    'ACTIVE'    => '#16a34a',
    'PROBATION' => '#0284c7',
    'ON_LEAVE'  => '#d97706',
    'SUSPENDED' => '#dc2626',
    'RESIGNED'  => '#64748b',
    'TERMINATED'=> '#7f1d1d',
    'RETIRED'   => '#94a3b8',
];

layout_header('Dashboard', 'Welcome back, ' . e(current_user_name()) . '. Here is your HR overview.');
?>

<?php
$pageActions = btn('Add Employee', '/employees/create.php', 'primary', 'sm', 'person-plus-fill')
    . btn('Bulk Import', '/employees/bulk-import.php', 'outline-secondary', 'sm', 'cloud-upload-fill')
    . btn('Prepare Payroll', '/payroll/prepare.php', 'success', 'sm', 'gear-fill');
page_header('Dashboard', '', $pageActions);
?>

<!-- KPI stat cards: headcounts pack up to 6-across; money cards get their own
     responsive grid so large amounts always have room (see app.css .stat-value) -->
<div class="row row-cols-2 row-cols-md-3 row-cols-xxl-6 g-3 mb-2">
    <div class="col"><?php stat_card('Total Employees', num($totalEmployees), 'people-fill', 'primary', num($activeEmployees) . ' active · ' . num($probationEmployees) . ' probation'); ?></div>
    <div class="col"><?php stat_card('Active', num($activeEmployees), 'check-circle-fill', 'success', 'Currently in service'); ?></div>
    <div class="col"><?php stat_card('On Probation', num($probationEmployees), 'hourglass-split', 'info', 'Under review'); ?></div>
    <div class="col"><?php stat_card('On Leave / Suspended', num($onLeaveEmployees + $suspendedEmployees), 'pause-circle-fill', 'warning', num($onLeaveEmployees) . ' leave · ' . num($suspendedEmployees) . ' suspended'); ?></div>
    <div class="col"><?php stat_card('Inactive', num($inactiveEmployees), 'x-circle-fill', 'danger', 'Resigned / Terminated / Retired'); ?></div>
    <div class="col"><?php stat_card('Contracts Expiring (30d)', num(count($contractsExpiring)), 'calendar-x-fill', 'info', 'Review for renewal'); ?></div>
</div>

<div class="row row-cols-1 row-cols-sm-2 row-cols-lg-3 g-3 mb-3">
    <div class="col"><?php stat_card('Total Gross (Monthly)', money($totalGross), 'currency-exchange', 'primary', 'All eligible employees'); ?></div>
    <div class="col"><?php stat_card('Total Deductions', money($totalDeductions), 'dash-circle-fill', 'warning', e($currentPayroll ? period_label((int)$currentPayroll['month'], (int)$currentPayroll['year']) : '—')); ?></div>
    <div class="col"><?php stat_card('Total Net Pay', money($totalNet), 'cash-coin', 'success', e($currentPayroll ? period_label((int)$currentPayroll['month'], (int)$currentPayroll['year']) : '—')); ?></div>
    <div class="col"><?php stat_card('Unpaid Salaries', money(max(0, $unpaidSalaries)), 'exclamation-circle-fill', 'danger', 'Net − Paid'); ?></div>
    <div class="col"><?php stat_card('Outstanding Advances', money($outstandingAdvances), 'arrow-left-right', 'info', 'Active loans &amp; advances'); ?></div>
    <div class="col">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body d-flex align-items-center">
                <div class="flex-shrink-0 me-3">
                    <div class="rounded-3 d-flex align-items-center justify-content-center bg-secondary-subtle text-secondary" style="width:44px;height:44px;">
                        <i class="bi bi-calendar-check fs-4"></i>
                    </div>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <div class="text-uppercase small text-muted fw-semibold stat-label" style="letter-spacing:0.5px;">Current Payroll</div>
                    <div class="fw-bold lh-sm mt-1">
                        <?php if ($currentPayroll): ?>
                            <?= payroll_status_badge($currentPayroll['status']) ?>
                        <?php else: ?>
                            <span class="text-muted">Not started</span>
                        <?php endif; ?>
                    </div>
                    <div class="small text-muted mt-1"><?= e($currentPayroll ? period_label((int)$currentPayroll['month'], (int)$currentPayroll['year']) : 'No payroll period yet') ?></div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Charts row -->
<div class="row g-3 mb-3">
    <div class="col-lg-6">
        <?php card_start('Employees by Department'); ?>
            <?php if (empty($byDepartment)): ?>
                <?php empty_state('No data', 'Departments will appear here once created', 'diagram-3'); ?>
            <?php else: ?>
                <?php $maxCount = max(array_column($byDepartment, 'count')) ?: 1; ?>
                <?php foreach ($byDepartment as $row): ?>
                    <div class="mb-2">
                        <div class="d-flex justify-content-between small mb-1">
                            <span><?= e($row['dept_name']) ?></span>
                            <strong><?= num((int)$row['count']) ?></strong>
                        </div>
                        <div class="progress" style="height:8px;">
                            <div class="progress-bar bg-primary" style="width: <?= (int) round(($row['count'] / $maxCount) * 100) ?>%"></div>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        <?php card_end(); ?>
    </div>
    <div class="col-lg-6">
        <?php card_start('Employees by Status'); ?>
            <?php if (empty($byStatus)): ?>
                <?php empty_state('No data', 'Employee statuses will appear here', 'pie-chart-fill'); ?>
            <?php else: ?>
                <?php
                $total = array_sum(array_column($byStatus, 'count')) ?: 1;
                $pieStart = 0;
                $bsColors = [
                    'ACTIVE'    => 'success',
                    'PROBATION' => 'info',
                    'ON_LEAVE'  => 'warning',
                    'SUSPENDED' => 'danger',
                    'RESIGNED'  => 'secondary',
                    'TERMINATED'=> 'danger',
                    'RETIRED'   => 'secondary',
                ];
                $hexColors = [
                    'success' => '#198754', 'info' => '#0dcaf0', 'warning' => '#ffc107',
                    'danger' => '#dc3545', 'secondary' => '#6c757d',
                ];
                ?>
                <div class="d-flex align-items-center gap-3 flex-wrap">
                    <svg width="160" height="160" viewBox="0 0 42 42" style="flex-shrink:0;">
                        <circle cx="21" cy="21" r="15.9" fill="white" stroke="#f1f5f9" stroke-width="6"/>
                        <?php foreach ($byStatus as $row):
                            $pct = ($row['count'] / $total) * 100;
                            $color = $hexColors[$bsColors[$row['status']] ?? 'secondary'] ?? '#6c757d';
                            $pieDash = $pct;
                            $pieGap = 100 - $pct;
                        ?>
                            <circle cx="21" cy="21" r="15.9" fill="transparent"
                                stroke="<?= e($color) ?>"
                                stroke-width="6"
                                stroke-dasharray="<?= e($pieDash) ?> <?= e($pieGap) ?>"
                                stroke-dashoffset="<?= e(25 - $pieStart / 100 * 100) ?>"
                                transform="rotate(-90 21 21)"/>
                            <?php $pieStart += $pct; ?>
                        <?php endforeach; ?>
                    </svg>
                    <div class="flex-grow-1" style="min-width:160px;">
                        <?php foreach ($byStatus as $row): ?>
                            <div class="d-flex align-items-center gap-2 mb-1 small">
                                <span class="rounded-2" style="width:12px;height:12px;background: <?= e($hexColors[$bsColors[$row['status']] ?? 'secondary'] ?? '#6c757d') ?>;"></span>
                                <span class="flex-grow-1"><?= e(humanize_enum($row['status'])) ?></span>
                                <strong><?= num((int)$row['count']) ?></strong>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>
        <?php card_end(); ?>
    </div>
</div>

<!-- Recent hires + contracts expiring -->
<div class="row g-3 mb-3">
    <div class="col-lg-6">
        <?php card_start('Recent Hires', btn('View all', '/employees/index.php', 'outline-secondary', 'sm'), true); ?>
            <?php if (empty($recentHires)): ?>
                <?php empty_state('No hires yet', 'Add your first employee', 'person-plus'); ?>
            <?php else: ?>
                <?php table_start(['Employee', 'Department', 'Hired', 'Status']); ?>
                    <?php foreach ($recentHires as $e): ?>
                        <tr>
                            <td>
                                <a href="<?= e(app_url('/employees/profile.php?id=' . (int) $e['id'])) ?>" class="text-decoration-none d-flex align-items-center gap-2">
                                    <?= emp_photo(null, initials($e['first_name'] . ' ' . $e['last_name'])) ?>
                                    <div>
                                        <div class="fw-semibold"><?= e($e['first_name'] . ' ' . $e['last_name']) ?></div>
                                        <div class="text-muted small"><?= e($e['employee_number']) ?></div>
                                    </div>
                                </a>
                            </td>
                            <td><?= e($e['department_name'] ?: '—') ?></td>
                            <td class="text-muted small"><?= e(fmt_date($e['employment_date'])) ?></td>
                            <td><?= status_badge($e['employment_status']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php table_end(); ?>
            <?php endif; ?>
        <?php card_end(); ?>
    </div>
    <div class="col-lg-6">
        <?php card_start('Contracts Expiring (Next 30 Days)', '', true); ?>
            <?php if (empty($contractsExpiring)): ?>
                <?php empty_state('No contracts expiring soon', 'All contracts are in good standing', 'check-circle'); ?>
            <?php else: ?>
                <?php table_start(['Employee', 'End Date', 'Days Left']); ?>
                    <?php foreach ($contractsExpiring as $e):
                        $daysLeft = (int) ((strtotime($e['contract_end_date']) - time()) / 86400);
                    ?>
                        <tr>
                            <td>
                                <a href="<?= e(app_url('/employees/profile.php?id=' . (int) $e['id'])) ?>" class="text-decoration-none">
                                    <div class="fw-semibold"><?= e($e['first_name'] . ' ' . $e['last_name']) ?></div>
                                    <div class="text-muted small"><?= e($e['employee_number']) ?> · <?= e($e['position_title'] ?: '—') ?></div>
                                </a>
                            </td>
                            <td class="text-muted small"><?= e(fmt_date($e['contract_end_date'])) ?></td>
                            <td><?= badge($daysLeft . 'd', $daysLeft <= 7 ? 'danger' : 'warning') ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php table_end(); ?>
            <?php endif; ?>
        <?php card_end(); ?>
    </div>
</div>

<!-- Quick actions -->
<?php
card_start('Quick Actions');
echo '<div class="d-flex flex-wrap gap-2">';
echo btn('Add Employee', '/employees/create.php', 'primary', '', 'person-plus-fill');
echo btn('Bulk Import', '/employees/bulk-import.php', 'outline-secondary', '', 'cloud-upload-fill');
echo btn('Prepare Payroll', '/payroll/prepare.php', 'success', '', 'gear-fill');
echo btn('Generate Payslips', '/payslips/generate.php', 'outline-secondary', '', 'printer-fill');
echo btn('New Advance', '/advances/new.php', 'outline-secondary', '', 'plus-circle');
echo btn('View Reports', '/reports/employees.php', 'outline-secondary', '', 'file-bar-graph-fill');
echo '</div>';
card_end();
?>

<?php layout_footer(); ?>
