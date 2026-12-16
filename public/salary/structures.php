<?php
/**
 * Salary Structures - per-employee current basic salary, aligned with job grades.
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

$search = trim((string) query('search', ''));
$deptId = (int) query('department_id', 0);
$positionId = (int) query('position_id', 0);
$status = query('status', '');
$format = query('format', '');
$printScope = query('print', '');
if (!in_array($status, ['', 'ACTIVE', 'PROBATION', 'ON_LEAVE', 'SUSPENDED', 'RESIGNED', 'TERMINATED', 'RETIRED'], true)) $status = '';
$where = [];
$params = [];
if ($search !== '') {
    $where[] = '(e.employee_number LIKE ? OR e.first_name LIKE ? OR e.last_name LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like);
}
if ($deptId > 0) { $where[] = 'e.department_id = ?'; $params[] = $deptId; }
if ($positionId > 0) { $where[] = 'e.position_id = ?'; $params[] = $positionId; }
if ($status !== '') { $where[] = 'e.employment_status = ?'; $params[] = $status; }
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$totalRows = (int) db_fetch_scalar(
    "SELECT COUNT(*) FROM employees e$whereSql",
    $params
);
$state = report_page_state($totalRows);
$limit = report_limit_sql($state, $format, $printScope);

$rows = db_fetch_all(
    "SELECT e.id, e.employee_number, e.first_name, e.last_name, e.basic_salary, e.employment_status,
            d.name AS department_name, p.title AS position_title, j.name AS grade_name,
            j.min_salary AS grade_min, j.max_salary AS grade_max
     FROM employees e
     LEFT JOIN departments d ON d.id = e.department_id
     LEFT JOIN positions p ON p.id = e.position_id
     LEFT JOIN job_grades j ON j.id = e.job_grade_id
     $whereSql
     ORDER BY e.employee_number$limit",
    $params
);

if ($format === 'csv') {
    header('Content-Type:text/csv;charset=utf-8');
    header('Content-Disposition:attachment;filename="nhl_salary_structure_report_' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['Employee #', 'Name', 'Department', 'Position', 'Grade', 'Basic Salary', 'Status'], ',', '"', '\\');
    foreach ($rows as $r) {
        fputcsv($out, [
            csv_safe_text($r['employee_number']), csv_safe_text($r['first_name'] . ' ' . $r['last_name']),
            csv_safe_text($r['department_name']), csv_safe_text($r['position_title']),
            csv_safe_text($r['grade_name']), $r['basic_salary'], csv_safe_text($r['employment_status']),
        ], ',', '"', '\\');
    }
    fclose($out);
    exit;
}

$departments = db_fetch_all("SELECT id, name FROM departments WHERE is_active = 1 ORDER BY name");
$positions = db_fetch_all("SELECT id, title FROM positions WHERE is_active = 1 ORDER BY title");

layout_header('Salary Structures', $totalRows . ' employees');
render_report_header('Salary Structure Report', array_values(report_filters_active([
    'search' => 'Search',
    'department_id' => 'Department',
    'position_id' => 'Position',
    'status' => 'Employment status',
])));
page_header('Salary Structures', 'Current basic salaries aligned with job grade bands',
    btn('Salary Adjustment', '/salary/adjustments.php', 'primary', 'sm', 'graph-up-arrow'));

?>
<form method="get" class="card card-body shadow-sm mb-3 no-print">
    <div class="row g-2 align-items-end">
        <div class="col-md-3"><label class="form-label small text-muted mb-1">Search</label><input type="text" name="search" class="form-control" value="<?= e($search) ?>" placeholder="Name or employee number"></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Department</label><select name="department_id" class="form-select"><option value="">All</option><?php foreach ($departments as $d): ?><option value="<?= (int) $d['id'] ?>" <?= $deptId === (int) $d['id'] ? 'selected' : '' ?>><?= e($d['name']) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Position</label><select name="position_id" class="form-select"><option value="">All</option><?php foreach ($positions as $p): ?><option value="<?= (int) $p['id'] ?>" <?= $positionId === (int) $p['id'] ? 'selected' : '' ?>><?= e($p['title']) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Status</label><select name="status" class="form-select"><option value="">All</option><?php foreach (['ACTIVE','PROBATION','ON_LEAVE','SUSPENDED','RESIGNED','TERMINATED','RETIRED'] as $s): ?><option value="<?= $s ?>" <?= $status === $s ? 'selected' : '' ?>><?= e(humanize_enum($s)) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Rows</label><select name="per_page" class="form-select"><?php foreach ([5, 10, 25, 50, 100] as $size): ?><option value="<?= $size ?>" <?= $state['per_page'] === $size ? 'selected' : '' ?>><?= $size ?></option><?php endforeach; ?><option value="all" <?= $state['per_page'] === 0 ? 'selected' : '' ?>>All</option></select></div>
        <div class="col-auto"><button type="submit" class="btn btn-primary">Apply Filters</button><a href="<?= e(app_url('/salary/structures.php')) ?>" class="btn btn-outline-secondary">Clear</a></div>
    </div>
</form>
<div class="mb-3 no-print"><?= render_report_print_buttons(report_print_href('all'), report_export_href('csv')) ?></div>

<?php
card_start('', '', true);
if (empty($rows)):
    empty_state('No employees', 'Salary structures will appear here once employees are added.', 'currency-exchange');
else:
    table_start(['Employee', 'Department', 'Position', 'Grade', 'Basic Salary', 'Grade Range', 'Status', ['label' => 'Actions', 'class' => 'text-end']]);
    foreach ($rows as $r):
        $inRange = true;
        if ($r['grade_min'] !== null && (float)$r['basic_salary'] < (float)$r['grade_min']) $inRange = false;
        if ($r['grade_max'] !== null && (float)$r['basic_salary'] > (float)$r['grade_max']) $inRange = false;
        ?>
        <tr>
            <td>
                <a href="<?= e(app_url('/employees/profile.php?id=' . (int) $r['id'])) ?>" class="text-decoration-none">
                    <div class="fw-semibold"><?= e($r['first_name'] . ' ' . $r['last_name']) ?></div>
                    <div class="text-muted small"><code><?= e($r['employee_number']) ?></code></div>
                </a>
            </td>
            <td><?= e($r['department_name'] ?: '—') ?></td>
            <td><?= e($r['position_title'] ?: '—') ?></td>
            <td><?= e($r['grade_name'] ?: '—') ?></td>
            <td class="fw-semibold"><?= e(money($r['basic_salary'])) ?></td>
            <td class="text-muted small">
                <?php if ($r['grade_min'] !== null): ?>
                    <?= e(money($r['grade_min'])) ?> – <?= e(money($r['grade_max'])) ?>
                    <?php if (!$inRange): ?>
                        <span class="ms-1"><?= badge('Out of range', 'warning') ?></span>
                    <?php endif; ?>
                <?php else: ?>—<?php endif; ?>
            </td>
            <td><?= status_badge($r['employment_status']) ?></td>
            <td class="text-end">
                <a href="<?= e(app_url('/salary/adjustments.php?employee_id=' . (int) $r['id'])) ?>" class="btn btn-outline-secondary btn-sm"><i class="bi bi-pencil-square"></i> Adjust</a>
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
