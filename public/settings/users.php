<?php
/**
 * User Accounts - manage HR users (the only login accounts).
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
require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verify_csrf()) {
    $name = trim(post('name'));
    $email = strtolower(trim(post('email')));
    $password = post('password');
    $role = post('role', 'HR_OFFICER');

    if (!$name || !$email || !$password) redirect_with_error('/settings/users.php', 'Name, email and password are required.');
    if (!is_valid_email($email)) redirect_with_error('/settings/users.php', 'Invalid email.');
    if (db_fetch_one("SELECT id FROM users WHERE email = ?", [$email])) redirect_with_error('/settings/users.php', 'Email already registered.');
    if (!in_array($role, ['HR_ADMIN','HR_OFFICER'])) redirect_with_error('/settings/users.php', 'Invalid role.');

    $hash = password_hash($password, PASSWORD_BCRYPT);
    $newId = db_insert(
        "INSERT INTO users (name, email, password_hash, role, is_active) VALUES (?, ?, ?, ?, 1)",
        [$name, $email, $hash, $role]
    );
    log_audit('CREATE', 'user', (string)$newId, "Created HR user $email ($role)", ['email' => $email, 'role' => $role]);
    redirect_with_success('/settings/users.php', "HR user '$name' created.");
}

$search = trim((string) query('search', ''));
$role = query('role', '');
$status = query('status', '');
$format = query('format', '');
$printScope = query('print', '');
if (!in_array($role, ['', 'HR_ADMIN', 'HR_OFFICER'], true)) $role = '';
if (!in_array($status, ['', 'active', 'inactive'], true)) $status = '';
$where = [];
$params = [];
if ($search !== '') {
    $where[] = '(name LIKE ? OR email LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like);
}
if ($role !== '') { $where[] = 'role = ?'; $params[] = $role; }
if ($status !== '') { $where[] = 'is_active = ?'; $params[] = $status === 'active' ? 1 : 0; }
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$totalRows = (int) db_fetch_scalar("SELECT COUNT(*) FROM users$whereSql", $params);
$state = report_page_state($totalRows);
$limit = report_limit_sql($state, $format, $printScope);
$users = db_fetch_all(
    "SELECT id, name, email, role, is_active, last_login_at, created_at FROM users$whereSql ORDER BY name$limit",
    $params
);

if ($format === 'csv') {
    header('Content-Type:text/csv;charset=utf-8');
    header('Content-Disposition:attachment;filename="nhl_user_report_' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['Name', 'Email', 'Role', 'Last Login', 'Status'], ',', '"', '\\');
    foreach ($users as $u) {
        fputcsv($out, [
            csv_safe_text($u['name']), csv_safe_text($u['email']), csv_safe_text($u['role']),
            $u['last_login_at'], $u['is_active'] ? 'Active' : 'Disabled',
        ], ',', '"', '\\');
    }
    fclose($out);
    exit;
}

$roleOptions = [
    ['value' => 'HR_OFFICER', 'label' => 'HR Officer', 'selected' => true],
    ['value' => 'HR_ADMIN', 'label' => 'HR Administrator'],
];

layout_header('HR User Accounts', $totalRows . ' HR users');
render_report_header('HR User Register', array_values(report_filters_active([
    'search' => 'Search',
    'role' => 'Role',
    'status' => 'Status',
])));
breadcrumb([['label' => 'Settings', 'href' => '/settings/company.php'], ['label' => 'Users']]);
page_header('HR User Accounts', 'Manage HR personnel with system access');
?>
<form method="get" class="card card-body shadow-sm mb-3 no-print">
    <div class="row g-2 align-items-end">
        <div class="col-md-4"><label class="form-label small text-muted mb-1">Search</label><input type="text" name="search" class="form-control" value="<?= e($search) ?>" placeholder="Name or email"></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Role</label><select name="role" class="form-select"><option value="">All</option><option value="HR_ADMIN" <?= $role === 'HR_ADMIN' ? 'selected' : '' ?>>HR Administrator</option><option value="HR_OFFICER" <?= $role === 'HR_OFFICER' ? 'selected' : '' ?>>HR Officer</option></select></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Status</label><select name="status" class="form-select"><option value="">All</option><option value="active" <?= $status === 'active' ? 'selected' : '' ?>>Active</option><option value="inactive" <?= $status === 'inactive' ? 'selected' : '' ?>>Disabled</option></select></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Rows</label><select name="per_page" class="form-select"><?php foreach ([5, 10, 25, 50, 100] as $size): ?><option value="<?= $size ?>" <?= $state['per_page'] === $size ? 'selected' : '' ?>><?= $size ?></option><?php endforeach; ?><option value="all" <?= $state['per_page'] === 0 ? 'selected' : '' ?>>All</option></select></div>
        <div class="col-auto"><button type="submit" class="btn btn-primary">Apply Filters</button><a href="<?= e(app_url('/settings/users.php')) ?>" class="btn btn-outline-secondary">Clear</a></div>
    </div>
</form>
<div class="mb-3 no-print"><?= render_report_print_buttons(report_print_href('all'), report_export_href('csv')) ?></div>
<div class="alert alert-info d-flex align-items-center py-2 mb-3">
    <i class="bi bi-info-circle-fill me-2"></i>
    <div class="small"><strong>HR-only logins.</strong> Only HR personnel can log in to this system. Employees do not have accounts.</div>
</div>

<div class="row g-3">
    <div class="col-lg-5">
        <?php form_section('Add HR User'); ?>
            <form method="post">
                <?= csrf_field() ?>
                <?php form_group('Name', form_input('name', '', 'text', true), true); ?>
                <?php form_group('Email', form_input('email', '', 'email', true), true); ?>
                <?php form_group('Password', form_input('password', '', 'text', true), true, 'Use a strong password. Will be hashed with bcrypt.'); ?>
                <?php form_group('Role', form_select('role', $roleOptions)); ?>
                <?= btn_submit('Add User', 'primary', '', 'person-plus') ?>
            </form>
        <?php card_end(); ?>
    </div>

    <div class="col-lg-7">
        <?php card_start('HR Users (' . $totalRows . ')', '', true); ?>
            <?php if (empty($users)): ?>
                <?php empty_state('No HR users', 'Add your first HR user.', 'people'); ?>
            <?php else: ?>
                <?php table_start(['Name', 'Email', 'Role', 'Last Login', 'Status']); ?>
                    <?php foreach ($users as $u): ?>
                        <tr>
                            <td class="fw-semibold"><?= e($u['name']) ?></td>
                            <td><code class="small"><?= e($u['email']) ?></code></td>
                            <td><?= badge(humanize_enum($u['role']), $u['role'] === 'HR_ADMIN' ? 'primary' : 'secondary') ?></td>
                            <td class="text-muted small"><?= e(fmt_date($u['last_login_at'], true)) ?></td>
                            <td><?= badge($u['is_active'] ? 'Active' : 'Disabled', $u['is_active'] ? 'success' : 'secondary') ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php table_end(); ?>
                <?php if ($printScope !== 'all') render_report_pagination($state); ?>
            <?php endif; ?>
        <?php card_end(); ?>
    </div>
</div>
<?php render_report_auto_print(); ?>
<?php layout_footer(); ?>
