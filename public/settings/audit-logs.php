<?php
/**
 * Audit Logs - searchable log of every action.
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

$search = trim(query('search', ''));
$action = query('action', '');
$entity = query('entity', '');
$startDate = trim(query('start_date',''));
$endDate = trim(query('end_date',''));
$format = query('format','');
$printScope = query('print','');
if (($startDate && !is_valid_date($startDate)) || ($endDate && !is_valid_date($endDate)) ||
    ($startDate && $endDate && $endDate < $startDate)) redirect_with_error('/settings/audit-logs.php','Enter a valid inclusive date range.');

$where = []; $params = [];
if ($search !== '') {
    $where[] = "(user_name LIKE ? OR description LIKE ? OR entity LIKE ? OR entity_id LIKE ?)";
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like);
}
if ($action !== '') { $where[] = "action = ?"; $params[] = $action; }
if ($entity !== '') { $where[] = "entity = ?"; $params[] = $entity; }
if ($startDate !== '') { $where[] = "DATE(created_at) >= ?"; $params[] = $startDate; }
if ($endDate !== '') { $where[] = "DATE(created_at) <= ?"; $params[] = $endDate; }
$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

$total = (int) db_fetch_scalar("SELECT COUNT(*) FROM audit_logs $whereSql", $params);
$state = report_page_state($total);
$limit = report_limit_sql($state, $format, $printScope);

$logs = db_fetch_all(
    "SELECT * FROM audit_logs $whereSql ORDER BY created_at DESC, id DESC$limit",
    $params
);
if ($format === 'csv') {
    header('Content-Type:text/csv;charset=utf-8');
    header('Content-Disposition:attachment;filename="nhl_audit_report_'.date('Ymd').'.csv"');
    $out=fopen('php://output','w');fprintf($out,chr(0xEF).chr(0xBB).chr(0xBF));
    fputcsv($out,['Timestamp','User','Action','Entity','Entity ID','Description','IP Address'],',','"','\\');
    foreach($logs as$l) fputcsv($out,[ $l['created_at'],csv_safe_text($l['user_name']),csv_safe_text($l['action']),csv_safe_text($l['entity']),csv_safe_text($l['entity_id']),csv_safe_text($l['description']),csv_safe_text($l['ip_address'])],',','"','\\');
    fclose($out);exit;
}

$actions = db_fetch_all("SELECT DISTINCT action FROM audit_logs ORDER BY action");
$entities = db_fetch_all("SELECT DISTINCT entity FROM audit_logs ORDER BY entity");

$actionOptions = array_map(fn($a) => [
    'value' => $a['action'], 'label' => $a['action'], 'selected' => $action === $a['action'],
], $actions);
$entityOptions = array_map(fn($en) => [
    'value' => $en['entity'], 'label' => $en['entity'], 'selected' => $entity === $en['entity'],
], $entities);

$actColors = [
    'CREATE' => 'success',
    'UPDATE' => 'primary',
    'DELETE' => 'danger',
    'ASSIGN' => 'info',
    'PREPARE' => 'warning',
    'APPROVE' => 'warning',
    'PAY' => 'success',
    'LOGIN' => 'secondary',
    'LOGOUT' => 'secondary',
];

layout_header('Audit Logs', $total . ' entries');
render_report_header('Administrative Activity Report', array_values(report_filters_active(['search'=>'Search','action'=>'Action','entity'=>'Module','start_date'=>'From','end_date'=>'Through'])));
breadcrumb([['label' => 'Settings', 'href' => '/settings/company.php'], ['label' => 'Audit Logs']]);
page_header('Audit Logs', 'Searchable trail of every action recorded in the system');
?>
<div class="d-flex gap-2 mb-3 no-print">
    <?= render_report_print_buttons(report_print_href('all'), report_export_href('csv')) ?>
</div>

<form method="get" class="card card-body shadow-sm mb-3">
    <div class="row g-2 align-items-end">
        <div class="col-md-5">
            <label class="form-label small text-muted mb-1">Search</label>
            <input type="text" name="search" class="form-control" placeholder="Search user, description, entity..." value="<?= e($search) ?>">
        </div>
        <div class="col-md-2">
            <label class="form-label small text-muted mb-1">Action</label>
            <?= form_select('action', $actionOptions, 'All actions') ?>
        </div>
        <div class="col-md-2">
            <label class="form-label small text-muted mb-1">Entity</label>
            <?= form_select('entity', $entityOptions, 'All entities') ?>
        </div>
        <div class="col-md-2">
            <label class="form-label small text-muted mb-1">From</label>
            <input type="date" name="start_date" class="form-control" value="<?= e($startDate) ?>">
        </div>
        <div class="col-md-2">
            <label class="form-label small text-muted mb-1">Through</label>
            <input type="date" name="end_date" class="form-control" value="<?= e($endDate) ?>">
        </div>
        <div class="col-md-1">
            <label class="form-label small text-muted mb-1">Rows</label>
            <select name="per_page" class="form-select">
                <?php foreach ([5, 10, 25, 50, 100] as $size): ?>
                    <option value="<?= $size ?>" <?= $state['per_page'] === $size ? 'selected' : '' ?>><?= $size ?></option>
                <?php endforeach; ?>
                <option value="all" <?= $state['per_page'] === 0 ? 'selected' : '' ?>>All</option>
            </select>
        </div>
        <div class="col-auto">
            <button type="submit" class="btn btn-primary"><i class="bi bi-funnel-fill"></i> Filter</button>
            <a href="<?= e(app_url('/settings/audit-logs.php')) ?>" class="btn btn-outline-secondary"><i class="bi bi-arrow-counterclockwise"></i></a>
        </div>
    </div>
</form>

<?php
card_start('', '', true);
if (empty($logs)):
    empty_state('No logs found', 'Adjust filters or perform an action.', 'shield-check');
else:
    table_start(['Timestamp', 'User', 'Action', 'Entity', 'Description', 'IP']);
    foreach ($logs as $l): ?>
        <tr>
            <td class="text-muted small text-nowrap"><?= e(fmt_date($l['created_at'], true)) ?></td>
            <td class="fw-semibold"><?= e($l['user_name'] ?: '—') ?></td>
            <td><?= badge($l['action'], $actColors[$l['action']] ?? 'secondary') ?></td>
            <td class="small"><code><?= e($l['entity']) ?> <?= $l['entity_id'] ? '#' . e($l['entity_id']) : '' ?></code></td>
            <td><?= e(truncate($l['description'], 100)) ?></td>
            <td class="text-muted small"><code><?= e($l['ip_address']) ?></code></td>
        </tr>
        <?php
    endforeach;
    table_end();
    ?>
    <?php if ($printScope !== 'all') render_report_pagination($state); ?>
    <?php
endif;
card_end();
layout_footer();
