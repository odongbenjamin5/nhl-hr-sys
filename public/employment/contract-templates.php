<?php
/**
 * Contract Templates - manage reusable contract document templates.
 *
 * A template is a plain-text contract body with {{placeholders}} that are
 * replaced when generating a contract for a specific employee (see
 * employment/contract-generate.php).
 *
 * Available placeholders:
 *   {{company_name}} {{company_address}} {{company_phone}} {{company_email}} {{company_tin}}
 *   {{employee_name}} {{employee_number}} {{position}} {{position_code}} {{department}}
 *   {{grade}} {{grade_min}} {{grade_max}} {{contract_type}} {{start_date}} {{end_date}}
 *   {{salary_amount}} {{salary_words}} {{today_date}} {{signed_by}}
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

$editId = (int) query('edit', 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verify_csrf()) {
    $do = post('do', 'save');

    if ($do === 'delete') {
        $id = (int) post('id');
        $tpl = db_fetch_one("SELECT * FROM contract_templates WHERE id = ?", [$id]);
        if ($tpl) {
            db_execute("DELETE FROM contract_templates WHERE id = ?", [$id]);
            log_audit('DELETE', 'contract_template', (string)$id, "Deleted contract template '{$tpl['name']}'");
            redirect_with_success('/employment/contract-templates.php', "Template '{$tpl['name']}' deleted.");
        }
        redirect_with_error('/employment/contract-templates.php', 'Template not found.');
    }

    if ($do === 'set_default') {
        $id = (int) post('id');
        $tpl = db_fetch_one("SELECT name FROM contract_templates WHERE id = ?", [$id]);
        if (!$tpl) {
            redirect_with_error('/employment/contract-templates.php', 'Template not found.');
        }
        db_transaction(function () use ($id): void {
            db_execute("UPDATE contract_templates SET is_default = 0");
            db_execute("UPDATE contract_templates SET is_default = 1, is_active = 1 WHERE id = ?", [$id]);
        });
        log_audit('UPDATE', 'contract_template', (string)$id, "Set '{$tpl['name']}' as the default contract template");
        redirect_with_success('/employment/contract-templates.php', "'{$tpl['name']}' is now the default template.");
    }

    // save (create or update)
    $id = (int) post('id');
    $name = trim(post('name'));
    $desc = trim(post('description', ''));
    $body = trim(post('body', ''));
    $isDefault = post('is_default') ? 1 : 0;
    $isActive = post('is_active') ? 1 : 0;
    if ($isDefault) {
        $isActive = 1;
    }

    if ($name === '' || $body === '') {
        $back = $id ? "/employment/contract-templates.php?edit=$id" : '/employment/contract-templates.php';
        redirect_with_error($back, 'Template name and body are required.');
    }
    if (db_fetch_one("SELECT id FROM contract_templates WHERE name = ? AND id != ?", [$name, $id])) {
        $back = $id ? "/employment/contract-templates.php?edit=$id" : '/employment/contract-templates.php';
        redirect_with_error($back, "A template named '$name' already exists.");
    }

    if ($id) {
        db_execute(
            "UPDATE contract_templates SET name = ?, description = ?, body = ?, is_default = ?, is_active = ? WHERE id = ?",
            [$name, $desc, $body, $isDefault, $isActive, $id]
        );
        if ($isDefault) {
            db_execute("UPDATE contract_templates SET is_default = 0 WHERE id != ?", [$id]);
        }
        log_audit('UPDATE', 'contract_template', (string)$id, "Updated contract template '$name'");
        redirect_with_success('/employment/contract-templates.php', "Template '$name' updated.");
    }

    $tplId = db_insert(
        "INSERT INTO contract_templates (name, description, body, is_default, is_active, created_by_user_id)
         VALUES (?, ?, ?, ?, ?, ?)",
        [$name, $desc, $body, $isDefault, $isActive, current_user_id()]
    );
    if ($isDefault) {
        db_execute("UPDATE contract_templates SET is_default = 0 WHERE id != ?", [$tplId]);
    }
    log_audit('CREATE', 'contract_template', (string)$tplId, "Created contract template '$name'");
    redirect_with_success('/employment/contract-templates.php', "Template '$name' created.");
}

$search = trim((string) query('search', ''));
$status = query('status', '');
$format = query('format', '');
$printScope = query('print', '');
if (!in_array($status, ['', 'active', 'inactive'], true)) $status = '';
$where = [];
$params = [];
if ($search !== '') {
    $where[] = '(name LIKE ? OR description LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like);
}
if ($status !== '') { $where[] = 'is_active = ?'; $params[] = $status === 'active' ? 1 : 0; }
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$totalRows = (int) db_fetch_scalar("SELECT COUNT(*) FROM contract_templates$whereSql", $params);
$state = report_page_state($totalRows);
$limit = report_limit_sql($state, $format, $printScope);
$templates = db_fetch_all(
    "SELECT * FROM contract_templates$whereSql ORDER BY is_default DESC, name$limit",
    $params
);

if ($format === 'csv') {
    header('Content-Type:text/csv;charset=utf-8');
    header('Content-Disposition:attachment;filename="nhl_contract_template_report_' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['Name', 'Description', 'Default', 'Status'], ',', '"', '\\');
    foreach ($templates as $t) {
        fputcsv($out, [
            csv_safe_text($t['name']), csv_safe_text($t['description']),
            $t['is_default'] ? 'Default' : 'No', $t['is_active'] ? 'Active' : 'Inactive',
        ], ',', '"', '\\');
    }
    fclose($out);
    exit;
}

$editing = null;
if ($editId > 0) {
    $editing = db_fetch_one("SELECT * FROM contract_templates WHERE id = ?", [$editId]);
    if (!$editing) redirect_with_error('/employment/contract-templates.php', 'Template not found.');
}

$placeholders = [
    '{{company_name}}', '{{company_address}}', '{{company_phone}}', '{{company_email}}', '{{company_tin}}',
    '{{employee_name}}', '{{employee_number}}', '{{position}}', '{{position_code}}', '{{department}}',
    '{{grade}}', '{{grade_min}}', '{{grade_max}}', '{{contract_type}}', '{{start_date}}', '{{end_date}}',
    '{{salary_amount}}', '{{salary_words}}', '{{today_date}}', '{{signed_by}}',
];

layout_header('Contract Templates', $totalRows . ' templates');
render_report_header('Contract Template Register', array_values(report_filters_active([
    'search' => 'Search',
    'status' => 'Status',
])));
page_header('Contract Templates', 'Reusable contract documents — generate a filled contract per employee',
    btn('Generate Contract', '/employment/contract-generate.php', 'primary', 'sm', 'file-earmark-arrow-down-fill')
    . btn('Contract History', '/employment/contracts.php', 'outline-secondary', 'sm', 'clock-history'));
?>
<form method="get" class="card card-body shadow-sm mb-3 no-print">
    <div class="row g-2 align-items-end">
        <div class="col-md-5"><label class="form-label small text-muted mb-1">Search</label><input type="text" name="search" class="form-control" value="<?= e($search) ?>" placeholder="Name or description"></div>
        <div class="col-md-3"><label class="form-label small text-muted mb-1">Status</label><select name="status" class="form-select"><option value="">All</option><option value="active" <?= $status === 'active' ? 'selected' : '' ?>>Active</option><option value="inactive" <?= $status === 'inactive' ? 'selected' : '' ?>>Inactive</option></select></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Rows</label><select name="per_page" class="form-select"><?php foreach ([5, 10, 25, 50, 100] as $size): ?><option value="<?= $size ?>" <?= $state['per_page'] === $size ? 'selected' : '' ?>><?= $size ?></option><?php endforeach; ?><option value="all" <?= $state['per_page'] === 0 ? 'selected' : '' ?>>All</option></select></div>
        <div class="col-auto"><button type="submit" class="btn btn-primary">Apply Filters</button><a href="<?= e(app_url('/employment/contract-templates.php')) ?>" class="btn btn-outline-secondary">Clear</a></div>
    </div>
</form>
<div class="mb-3 no-print"><?= render_report_print_buttons(report_print_href('all'), report_export_href('csv')) ?></div>
<div class="row g-3">
    <div class="col-lg-7">
        <?php
        if ($editing):
            form_section('Edit Template: ' . e($editing['name']));
        else:
            form_section('Add Contract Template');
        endif;
        ?>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="do" value="save">
                <?php if ($editing): ?><input type="hidden" name="id" value="<?= (int)$editing['id'] ?>"><?php endif; ?>
                <div class="row g-2">
                    <div class="col-md-7"><?php form_group('Template Name', form_input('name', $editing['name'] ?? '', 'text', true, 'e.g. Permanent Employment Contract'), true); ?></div>
                    <div class="col-md-5"><?php form_group('Applies To (description)', form_input('description', $editing['description'] ?? '', 'text', false, 'e.g. Contractor, Manager…'), false, 'Informational label only; it does not filter employees or restrict template selection.'); ?></div>
                </div>
                <?php form_group('Contract Body', form_textarea('body', $editing['body'] ?? '', 'Contract text with {{placeholders}}…'), true, 'Use the placeholders listed beside this form — they are replaced with real employee data when generating.'); ?>
                <div class="d-flex gap-3 mb-3 flex-wrap">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="is_default" value="1" id="tpl_default" <?= ($editing['is_default'] ?? 0) ? 'checked' : '' ?>>
                        <label class="form-check-label small" for="tpl_default">Default template</label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="is_active" value="1" id="tpl_active" <?= ($editing ? ((int)$editing['is_active'] === 1) : true) ? 'checked' : '' ?>>
                        <label class="form-check-label small" for="tpl_active">Active</label>
                    </div>
                </div>
                <div class="d-flex gap-2">
                    <?= btn_submit($editing ? 'Save Changes' : 'Create Template', 'primary', '', 'save') ?>
                    <?php if ($editing): ?><?= btn('Cancel', '/employment/contract-templates.php', 'outline-secondary') ?><?php endif; ?>
                </div>
            </form>
        <?php card_end(); ?>
    </div>

    <div class="col-lg-5">
        <?php card_start('Available Placeholders'); ?>
            <p class="small text-muted mb-2">Insert these in the template body — filled automatically when generating a contract.</p>
            <div class="d-flex flex-wrap gap-1">
                <?php foreach ($placeholders as $ph): ?>
                    <code class="small bg-light border rounded px-1"><?= e($ph) ?></code>
                <?php endforeach; ?>
            </div>
        <?php card_end(); ?>
    </div>

    <div class="col-12">
        <?php card_start('Templates (' . $totalRows . ')', '', true); ?>
            <?php if (empty($templates)): ?>
                <?php empty_state('No templates', 'Create your first contract template above.', 'file-earmark-ruled'); ?>
            <?php else: ?>
                <?php table_start(['Name', 'Applies To', 'Preview', 'Default', 'Status', ['label' => 'Actions', 'class' => 'text-end']]); ?>
                    <?php foreach ($templates as $t): ?>
                        <tr>
                            <td class="fw-semibold"><?= e($t['name']) ?></td>
                            <td class="text-muted small"><?= e($t['description'] ?: '—') ?></td>
                            <td class="text-muted small"><?= e(truncate(preg_replace('/\s+/', ' ', strip_tags($t['body'])), 80)) ?></td>
                            <td><?= $t['is_default'] ? badge('Default', 'primary') : '' ?></td>
                            <td><?= badge($t['is_active'] ? 'Active' : 'Inactive', $t['is_active'] ? 'success' : 'secondary') ?></td>
                            <td class="text-end text-nowrap">
                                <?php if (!$t['is_default']): ?>
                                    <form method="post" class="d-inline">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="do" value="set_default">
                                        <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                                        <button type="submit" class="btn btn-outline-primary btn-sm" title="Make default"><i class="bi bi-star"></i></button>
                                    </form>
                                <?php endif; ?>
                                <a href="<?= e(app_url('/employment/contract-templates.php?edit=' . (int) $t['id'])) ?>" class="btn btn-outline-primary btn-sm" title="Edit"><i class="bi bi-pencil"></i></a>
                                <form method="post" class="d-inline" onsubmit="return confirm('Delete template <?= e($t['name']) ?>?');">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="do" value="delete">
                                    <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                                    <button type="submit" class="btn btn-outline-danger btn-sm" title="Delete"><i class="bi bi-trash"></i></button>
                                </form>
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
