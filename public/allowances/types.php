<?php
/**
 * Allowance type management - create, edit and deactivate.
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

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verify_csrf()) {
    $action = post('action', 'create');
    $typeId = (int) post('type_id', 0);
    $back = '/allowances/types.php';

    if ($action === 'deactivate') {
        try {
            db_transaction(function () use ($typeId): void {
                $type = db_fetch_one('SELECT id, name FROM allowance_types WHERE id = ? FOR UPDATE', [$typeId]);
                if (!$type) throw new DomainException('Allowance type not found.');
                db_execute('UPDATE allowance_types SET is_active = 0 WHERE id = ?', [$typeId]);
                log_audit('DEACTIVATE', 'allowance_type', (string) $typeId, "Deactivated allowance type {$type['name']}");
            });
            redirect_with_success($back, 'Allowance type deactivated.');
        } catch (Throwable $ex) {
            error_log('Allowance type deactivation failed: ' . $ex->getMessage());
            redirect_with_error($back, 'Allowance type could not be deactivated.');
        }
    }

    $name = trim(post('name', ''));
    $default = parse_money(post('default_amount', '0'));
    $taxable = post('is_taxable') ? 1 : 0;
    $isActive = post('is_active') ? 1 : 0;
    $desc = trim(post('description', ''));
    if (!$name || $default < 0) {
        redirect_with_error($back, 'Enter a valid allowance name and default amount.');
    }

    try {
        db_transaction(function () use (
            $action,
            $typeId,
            $name,
            $desc,
            $taxable,
            $default,
            $isActive
        ): void {
            $duplicate = db_fetch_scalar(
                'SELECT id FROM allowance_types WHERE name = ?' . ($action === 'update' ? ' AND id <> ?' : ''),
                $action === 'update' ? [$name, $typeId] : [$name]
            );
            if ($duplicate !== null) throw new DomainException('An allowance type with that name already exists.');

            if ($action === 'update') {
                $type = db_fetch_one('SELECT id FROM allowance_types WHERE id = ? FOR UPDATE', [$typeId]);
                if (!$type) throw new DomainException('Allowance type not found.');
                db_execute(
                    "UPDATE allowance_types
                     SET name = ?, description = ?, is_taxable = ?, default_amount = ?, is_active = ?
                     WHERE id = ?",
                    [$name, $desc, $taxable, $default, $isActive, $typeId]
                );
                log_audit('UPDATE', 'allowance_type', (string) $typeId, "Updated allowance type $name");
            } else {
                $code = allocate_named_code('allowance', $name);
                $id = db_insert(
                    "INSERT INTO allowance_types
                     (name, code, description, is_taxable, default_amount, is_active)
                     VALUES (?, ?, ?, ?, ?, ?)",
                    [$name, $code, $desc, $taxable, $default, $isActive]
                );
                log_audit('CREATE', 'allowance_type', (string) $id, "Created allowance type $code ($name)");
            }
        });
        redirect_with_success($back, $action === 'update' ? 'Allowance type updated.' : 'Allowance type created.');
    } catch (Throwable $ex) {
        error_log('Allowance type save failed: ' . $ex->getMessage());
        redirect_with_error($back, $ex instanceof DomainException ? $ex->getMessage() : 'Allowance type could not be saved.');
    }
}

$editId = (int) query('edit', 0);
$editType = $editId > 0 ? db_fetch_one('SELECT * FROM allowance_types WHERE id = ?', [$editId]) : null;
$search = trim((string) query('search', ''));
$status = query('status', '');
$format = query('format', '');
$printScope = query('print', '');
if (!in_array($status, ['', 'active', 'inactive'], true)) $status = '';
$where = [];
$params = [];
if ($search !== '') {
    $where[] = '(at.name LIKE ? OR at.code LIKE ? OR at.description LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like);
}
if ($status !== '') {
    $where[] = 'at.is_active = ?';
    $params[] = $status === 'active' ? 1 : 0;
}
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$totalRows = (int) db_fetch_scalar("SELECT COUNT(*) FROM allowance_types at$whereSql", $params);
$state = report_page_state($totalRows);
$limit = report_limit_sql($state, $format, $printScope);
$types = db_fetch_all(
    "SELECT at.*, (SELECT COUNT(*) FROM employee_allowances ea WHERE ea.allowance_type_id = at.id) AS assignment_count
     FROM allowance_types at$whereSql ORDER BY at.name$limit",
    $params
);

if ($format === 'csv') {
    header('Content-Type:text/csv;charset=utf-8');
    header('Content-Disposition:attachment;filename="nhl_allowance_type_report_' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['Code', 'Name', 'Default Amount', 'Taxable', 'Status', 'Assignments'], ',', '"', '\\');
    foreach ($types as $t) {
        fputcsv($out, [
            csv_safe_text($t['code']), csv_safe_text($t['name']), $t['default_amount'],
            $t['is_taxable'] ? 'Taxable' : 'Non-taxable',
            $t['is_active'] ? 'Active' : 'Inactive', (int) $t['assignment_count'],
        ], ',', '"', '\\');
    }
    fclose($out);
    exit;
}

layout_header('Allowance Types', $totalRows . ' types');
render_report_header('Allowance Type Register', array_values(report_filters_active([
    'search' => 'Search',
    'status' => 'Status',
])));
page_header('Allowance Types', 'Reusable allowance categories and taxable classification',
    btn('Assign to Employees', '/allowances/employee-allowances.php', 'primary', 'sm', 'cash-stack'));
?>
<form method="get" class="card card-body shadow-sm mb-3 no-print">
    <div class="row g-2 align-items-end">
        <div class="col-md-5"><label class="form-label small text-muted mb-1">Search</label><input type="text" name="search" class="form-control" value="<?= e($search) ?>" placeholder="Name, code or description"></div>
        <div class="col-md-3"><label class="form-label small text-muted mb-1">Status</label><select name="status" class="form-select"><option value="">All</option><option value="active" <?= $status === 'active' ? 'selected' : '' ?>>Active</option><option value="inactive" <?= $status === 'inactive' ? 'selected' : '' ?>>Inactive</option></select></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Rows</label><select name="per_page" class="form-select"><?php foreach ([5, 10, 25, 50, 100] as $size): ?><option value="<?= $size ?>" <?= $state['per_page'] === $size ? 'selected' : '' ?>><?= $size ?></option><?php endforeach; ?><option value="all" <?= $state['per_page'] === 0 ? 'selected' : '' ?>>All</option></select></div>
        <div class="col-auto"><button type="submit" class="btn btn-primary">Apply Filters</button><a href="<?= e(app_url('/allowances/types.php')) ?>" class="btn btn-outline-secondary">Clear</a></div>
    </div>
</form>
<div class="mb-3 no-print"><?= render_report_print_buttons(report_print_href('all'), report_export_href('csv')) ?></div>
<div class="row g-3">
    <div class="col-lg-5">
        <?php form_section($editType ? 'Edit Allowance Type' : 'Add Allowance Type'); ?>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="<?= $editType ? 'update' : 'create' ?>">
                <?php if ($editType): ?><input type="hidden" name="type_id" value="<?= (int) $editType['id'] ?>"><?php endif; ?>
                <?php form_group('Name', form_input('name', $editType['name'] ?? '', 'text', true), true); ?>
                <?php form_group('Default Amount (UGX)', form_money_input('default_amount', $editType ? number_format((float) $editType['default_amount'], 2, '.', '') : '0')); ?>
                <div class="form-check mb-2">
                    <input class="form-check-input" type="checkbox" name="is_taxable" value="1" id="is_taxable"
                           <?= ($editType['is_taxable'] ?? 0) ? 'checked' : '' ?>>
                    <label class="form-check-label" for="is_taxable">Taxable allowance</label>
                </div>
                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" name="is_active" value="1" id="allowance_active"
                           <?= ($editType['is_active'] ?? 1) ? 'checked' : '' ?>>
                    <label class="form-check-label" for="allowance_active">Active</label>
                </div>
                <?php form_group('Description', form_textarea('description', $editType['description'] ?? '')); ?>
                <?= btn_submit($editType ? 'Update Allowance Type' : 'Add Allowance Type', 'primary', '', 'save') ?>
            </form>
        <?php card_end(); ?>
    </div>
    <div class="col-lg-7">
        <?php card_start('Allowance Types (' . $totalRows . ')', '', true); ?>
            <?php if (empty($types)): ?>
                <?php empty_state('No allowance types', 'Add your first allowance type.', 'plus-circle'); ?>
            <?php else: ?>
                <?php table_start(['Code', 'Name', 'Default', 'Taxable', 'Status', 'Assigned', 'Actions']); ?>
                    <?php foreach ($types as $t): ?>
                        <tr>
                            <td><code class="fw-semibold"><?= e($t['code']) ?></code></td>
                            <td>
                                <?= e($t['name']) ?>
                                <div class="text-muted small"><?= e(truncate($t['description'], 50)) ?></div>
                            </td>
                            <td><?= e(money($t['default_amount'])) ?></td>
                            <td><?= badge($t['is_taxable'] ? 'YES' : 'NO', $t['is_taxable'] ? 'info' : 'secondary') ?></td>
                            <td><?= badge($t['is_active'] ? 'Active' : 'Inactive', $t['is_active'] ? 'success' : 'secondary') ?></td>
                            <td class="fw-semibold"><?= (int) $t['assignment_count'] ?></td>
                            <td class="text-nowrap">
                                <?= btn('Edit', '/allowances/types.php?edit=' . (int) $t['id'], 'outline-secondary', 'sm', 'pencil') ?>
                                <?php if ($t['is_active']): ?>
                                    <form method="post" class="d-inline">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="deactivate">
                                        <input type="hidden" name="type_id" value="<?= (int) $t['id'] ?>">
                                        <button class="btn btn-outline-danger btn-sm" type="submit" onclick="return confirm('Deactivate this allowance type?')">Deactivate</button>
                                    </form>
                                <?php endif; ?>
                            </td>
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
