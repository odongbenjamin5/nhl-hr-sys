<?php
/**
 * Promotions & Demotions.
 *
 * Every movement is classified by JOB GRADE LEVEL:
 *   - new grade level higher  -> PROMOTION (emphasised, green)
 *   - new grade level lower   -> DEMOTION  (emphasised, red)
 *   - same level              -> LATERAL   (neutral)
 *
 * The classification is computed server-side (authoritative) and shown
 * live in the form while selecting the new position. The employee's
 * grade is updated to the new position's grade, and the new salary is
 * validated against the new grade's salary band.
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

// ---------------------------------------------------------------------
// POST: record the movement
// ---------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && verify_csrf()) {
    $empId = (int) post('employee_id');
    $newPosId = (int) post('new_position_id') ?: null;
    $newDeptId = (int) post('new_department_id') ?: null;
    $newSalary = parse_money(post('new_salary', '0'));
    $effectiveDate = post('effective_date') ?: today_date();
    $reason = trim(post('reason', ''));

    if (!$empId) redirect_with_error('/employment/promotions.php', 'Employee required.');
    $emp = db_fetch_one("SELECT * FROM employees WHERE id = ?", [$empId]);
    if (!$emp) redirect_with_error('/employment/promotions.php', 'Employee not found.');

    $prevSalary = (float) $emp['basic_salary'];
    if ($newSalary <= 0) $newSalary = $prevSalary; // blank = salary unchanged

    // Resolve grades (old: employee's current position/grade, new: chosen position's grade)
    $oldGrade = employee_grade($emp);
    $oldLevel = $oldGrade ? (int) $oldGrade['level'] : null;

    $newPos = null;
    $newGrade = null;
    if ($newPosId) {
        $newPos = db_fetch_one("SELECT * FROM positions WHERE id = ?", [$newPosId]);
        if (!$newPos) {
            redirect_with_error('/employment/promotions.php', 'Selected position does not exist.');
        }
        if ($newPos && (int) $newPos['job_grade_id'] > 0) {
            $newGrade = db_fetch_one("SELECT * FROM job_grades WHERE id = ?", [(int) $newPos['job_grade_id']]);
        }
    }
    if (!$newGrade) $newGrade = $oldGrade;
    $newLevel = $newGrade ? (int) $newGrade['level'] : null;

    // Authoritative classification by grade level
    if ($oldLevel !== null && $newLevel !== null && $newLevel > $oldLevel) {
        $movementType = 'PROMOTION';
    } elseif ($oldLevel !== null && $newLevel !== null && $newLevel < $oldLevel) {
        $movementType = 'DEMOTION';
    } else {
        $movementType = 'LATERAL';
    }

    // Salary must be within the NEW grade's band
    $salaryBandError = basic_salary_band_error($newSalary, $newGrade);
    if ($salaryBandError !== null) {
        redirect_with_error('/employment/promotions.php',
            str_replace('Basic salary', 'New salary', $salaryBandError) . ' Salary adjustments must stay within the set grade range.');
    }

    // Department: keep current if not changed
    if (!$newDeptId) $newDeptId = (int) $emp['department_id'] ?: null;

    $label = $movementType === 'PROMOTION' ? 'Promotion' : ($movementType === 'DEMOTION' ? 'Demotion' : 'Lateral move');
    db_begin_transaction();
    try {
        db_insert(
            "INSERT INTO promotions (employee_id, previous_position_id, new_position_id, previous_department_id, new_department_id, previous_salary, new_salary, movement_type, effective_date, reason, recorded_by_user_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [$empId, (int)$emp['position_id'] ?: null, $newPosId, (int)$emp['department_id'] ?: null, $newDeptId, $prevSalary, $newSalary, $movementType, $effectiveDate, $reason, current_user_id()]
        );
        db_execute(
            "UPDATE employees SET position_id = ?, department_id = ?, job_grade_id = ?, basic_salary = ?, updated_at = NOW() WHERE id = ?",
            [$newPosId, $newDeptId, $newGrade ? (int) $newGrade['id'] : ((int) $emp['job_grade_id'] ?: null), $newSalary, $empId]
        );
        if (abs($prevSalary - $newSalary) > 0.005) {
            db_insert(
                "INSERT INTO salary_history (employee_id, previous_salary, new_salary, effective_date, reason, changed_by_user_id)
                 VALUES (?, ?, ?, ?, ?, ?)",
                [$empId, $prevSalary, $newSalary, $effectiveDate, $reason ?: (ucwords(strtolower($movementType)) . ' salary change'), current_user_id()]
            );
        }
        log_audit('CREATE', 'promotion', null,
            "Recorded $label for {$emp['employee_number']} (L" . ($oldLevel ?? '?') . " to L" . ($newLevel ?? '?') . ", salary $prevSalary to $newSalary)",
            ['movement_type' => $movementType, 'old_level' => $oldLevel, 'new_level' => $newLevel, 'from' => $prevSalary, 'to' => $newSalary]);
        db_commit();
    } catch (Throwable $ex) {
        db_roll_back();
        error_log('Employee movement failed: ' . $ex->getMessage());
        redirect_with_error('/employment/promotions.php', 'Could not record the movement. No changes were saved.');
    }

    redirect_with_success("/employees/profile.php?id=$empId", "$label recorded for {$emp['first_name']} {$emp['last_name']}.");
}

// ---------------------------------------------------------------------
// Data
// ---------------------------------------------------------------------
$employees = db_fetch_all(
    "SELECT e.id, e.employee_number, e.first_name, e.last_name, e.basic_salary,
            e.position_id, e.department_id, e.job_grade_id,
            j.level AS grade_level, j.name AS grade_name, j.min_salary AS grade_min, j.max_salary AS grade_max,
            p.title AS position_title
     FROM employees e
     LEFT JOIN job_grades j ON j.id = e.job_grade_id
     LEFT JOIN positions p ON p.id = e.position_id
     WHERE e.employment_status IN ('ACTIVE','PROBATION','ON_LEAVE','SUSPENDED')
     ORDER BY e.employee_number"
);

// Positions with grade info for classification + band validation
$positions = db_fetch_all(
    "SELECT p.id, p.title, p.department_id, j.level AS grade_level, j.name AS grade_name,
            j.min_salary AS grade_min, j.max_salary AS grade_max
     FROM positions p
     LEFT JOIN job_grades j ON j.id = p.job_grade_id
     WHERE p.is_active = 1
     ORDER BY p.title"
);
$departments = db_fetch_all("SELECT id, name FROM departments WHERE is_active = 1 ORDER BY name");

$search = trim((string) query('search', ''));
$movementType = query('movement_type', '');
$startDate = trim((string) query('start_date', ''));
$endDate = trim((string) query('end_date', ''));
$format = query('format', '');
$printScope = query('print', '');
if (!in_array($movementType, ['', 'PROMOTION', 'DEMOTION', 'LATERAL'], true)) $movementType = '';
if (($startDate && !is_valid_date($startDate)) || ($endDate && !is_valid_date($endDate))
    || ($startDate && $endDate && $endDate < $startDate)) {
    redirect_with_error('/employment/promotions.php', 'Enter a valid movement date range.');
}
$where = [];
$params = [];
if ($search !== '') {
    $where[] = '(e.employee_number LIKE ? OR e.first_name LIKE ? OR e.last_name LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like);
}
if ($movementType !== '') { $where[] = 'pr.movement_type = ?'; $params[] = $movementType; }
if ($startDate !== '') { $where[] = 'pr.effective_date >= ?'; $params[] = $startDate; }
if ($endDate !== '') { $where[] = 'pr.effective_date <= ?'; $params[] = $endDate; }
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$totalRows = (int) db_fetch_scalar(
    "SELECT COUNT(*) FROM promotions pr JOIN employees e ON e.id = pr.employee_id$whereSql",
    $params
);
$state = report_page_state($totalRows);
$limit = report_limit_sql($state, $format, $printScope);
$promotions = db_fetch_all(
    "SELECT pr.*, e.employee_number, e.first_name, e.last_name,
            p1.title AS prev_pos, p2.title AS new_pos,
            j1.name AS prev_grade, j2.name AS new_grade
     FROM promotions pr
     JOIN employees e ON e.id = pr.employee_id
     LEFT JOIN positions p1 ON p1.id = pr.previous_position_id
     LEFT JOIN positions p2 ON p2.id = pr.new_position_id
     LEFT JOIN job_grades j1 ON j1.id = p1.job_grade_id
     LEFT JOIN job_grades j2 ON j2.id = p2.job_grade_id
     $whereSql
     ORDER BY pr.effective_date DESC, pr.id DESC$limit",
    $params
);

if ($format === 'csv') {
    header('Content-Type:text/csv;charset=utf-8');
    header('Content-Disposition:attachment;filename="nhl_promotion_report_' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['Date', 'Type', 'Employee #', 'Employee', 'Previous Position', 'New Position', 'Previous Salary', 'New Salary', 'Reason'], ',', '"', '\\');
    foreach ($promotions as $p) {
        fputcsv($out, [
            $p['effective_date'], csv_safe_text($p['movement_type']), csv_safe_text($p['employee_number']),
            csv_safe_text($p['first_name'] . ' ' . $p['last_name']), csv_safe_text($p['prev_pos']),
            csv_safe_text($p['new_pos']), $p['previous_salary'], $p['new_salary'], csv_safe_text($p['reason']),
        ], ',', '"', '\\');
    }
    fclose($out);
    exit;
}

$empOptions = array_map(fn($e) => [
    'value' => $e['id'],
    'label' => $e['employee_number'] . ' — ' . $e['first_name'] . ' ' . $e['last_name'] . ' (L' . ($e['grade_level'] ?? '?') . ' ' . ($e['grade_name'] ?? 'no grade') . ')',
    'data'  => 'data-level="' . e($e['grade_level'] ?? '') . '" data-grade="' . e($e['grade_name'] ?? '') . '" data-salary="' . e($e['basic_salary']) . '"',
], $employees);

$deptOptions = array_map(fn($d) => ['value' => $d['id'], 'label' => $d['name']], $departments);
$posOptions = array_map(fn($p) => [
    'value' => $p['id'],
    'label' => $p['title'] . ($p['grade_name'] ? ' — L' . (int)$p['grade_level'] . ' ' . $p['grade_name'] : ''),
    'data'  => 'data-level="' . e($p['grade_level'] ?? '') . '" data-min="' . e($p['grade_min'] ?? '') . '" data-max="' . e($p['grade_max'] ?? '') . '"',
], $positions);

layout_header('Promotions & Demotions', $totalRows . ' recorded');
render_report_header('Promotion and Demotion Report', array_values(report_filters_active([
    'search' => 'Search',
    'movement_type' => 'Movement type',
    'start_date' => 'Effective from',
    'end_date' => 'Effective through',
])));
page_header('Promotions & Demotions', 'A move to a higher grade is a PROMOTION — a move to a lower grade is a DEMOTION');
?>
<form method="get" class="card card-body shadow-sm mb-3 no-print">
    <div class="row g-2 align-items-end">
        <div class="col-md-3"><label class="form-label small text-muted mb-1">Search</label><input type="text" name="search" class="form-control" value="<?= e($search) ?>" placeholder="Employee or number"></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Movement</label><select name="movement_type" class="form-select"><option value="">All</option><?php foreach (['PROMOTION','DEMOTION','LATERAL'] as $t): ?><option value="<?= $t ?>" <?= $movementType === $t ? 'selected' : '' ?>><?= e(humanize_enum($t)) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Effective From</label><input type="date" name="start_date" class="form-control" value="<?= e($startDate) ?>"></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Effective Through</label><input type="date" name="end_date" class="form-control" value="<?= e($endDate) ?>"></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1">Rows</label><select name="per_page" class="form-select"><?php foreach ([5, 10, 25, 50, 100] as $size): ?><option value="<?= $size ?>" <?= $state['per_page'] === $size ? 'selected' : '' ?>><?= $size ?></option><?php endforeach; ?><option value="all" <?= $state['per_page'] === 0 ? 'selected' : '' ?>>All</option></select></div>
        <div class="col-auto"><button type="submit" class="btn btn-primary">Apply Filters</button><a href="<?= e(app_url('/employment/promotions.php')) ?>" class="btn btn-outline-secondary">Clear</a></div>
    </div>
</form>
<div class="mb-3 no-print"><?= render_report_print_buttons(report_print_href('all'), report_export_href('csv')) ?></div>
<div class="row g-3">
    <div class="col-lg-5">
        <?php form_section('Record Movement'); ?>
            <form method="post">
                <?= csrf_field() ?>
                <?php form_group('Employee', form_select('employee_id', $empOptions, 'Select…'), true); ?>
                <div class="row g-2">
                    <div class="col-6"><?php form_group('New Department', form_select('new_department_id', $deptOptions, 'Keep current')); ?></div>
                    <div class="col-6"><?php form_group('New Position', form_select('new_position_id', $posOptions, '—')); ?></div>
                </div>
                <div id="movement-banner" class="alert alert-secondary py-2 px-3 small d-none" role="alert">
                    <i class="bi bi-info-circle"></i> Select the employee and the new position to see the movement type.
                </div>
                <div class="row g-2">
                    <div class="col-7"><?php form_group('New Salary (UGX)', form_money_input('new_salary', '', false, 'Blank = keep current', 'id="salary"'), false, 'Must be within the new grade\'s band.'); ?></div>
                    <div class="col-5"><?php form_group('Effective Date', form_input('effective_date', today_date(), 'date')); ?></div>
                </div>
                <div class="form-text mb-2" id="band-hint"></div>
                <?php form_group('Reason', form_input('reason', '', 'text', false, 'e.g. Annual performance review, restructuring')); ?>
                <?= btn_submit('Record Movement', 'primary', '', 'arrow-up-circle') ?>
            </form>
        <?php card_end(); ?>
    </div>

    <div class="col-lg-7">
        <?php card_start('Movement History (' . $totalRows . ')', '', true); ?>
            <?php if (empty($promotions)): ?>
                <?php empty_state('No movements recorded', 'Promotions and demotions will appear here.', 'arrow-up-circle'); ?>
            <?php else: ?>
                <?php table_start(['Date', 'Type', 'Employee', 'Position Change', 'Grade', 'Salary Change']); ?>
                    <?php foreach ($promotions as $p):
                        $diff = (float)$p['new_salary'] - (float)$p['previous_salary'];
                    ?>
                        <tr>
                            <td class="text-muted small"><?= e(fmt_date($p['effective_date'])) ?></td>
                            <td><?= movement_badge($p['movement_type'] ?? 'LATERAL') ?></td>
                            <td><a href="<?= e(app_url('/employees/profile.php?id=' . (int) $p['employee_id'])) ?>" class="text-decoration-none fw-semibold"><?= e($p['first_name'] . ' ' . $p['last_name']) ?></a></td>
                            <td class="small"><?= e($p['prev_pos'] ?: '—') ?> <i class="bi bi-arrow-right mx-1 text-muted"></i> <?= e($p['new_pos'] ?: '—') ?></td>
                            <td class="small text-muted"><?= e($p['prev_grade'] ?: '—') ?> → <?= e($p['new_grade'] ?: '—') ?></td>
                            <td class="small fw-semibold <?= $diff > 0 ? 'text-success' : ($diff < 0 ? 'text-danger' : 'text-muted') ?>">
                                <?= e(money($p['previous_salary'])) ?> <i class="bi bi-arrow-right mx-1 text-muted"></i> <?= e(money($p['new_salary'])) ?>
                                <?php if ($diff != 0): ?><span class="<?= $diff > 0 ? 'text-success' : 'text-danger' ?>">(<?= ($diff > 0 ? '+' : '') . money($diff) ?>)</span><?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php table_end(); ?>
                <?php if ($printScope !== 'all') render_report_pagination($state); ?>
            <?php endif; ?>
        <?php card_end(); ?>
    </div>
    <?php render_report_auto_print(); ?>
</div>
<script>
var empSel = document.querySelector('select[name="employee_id"]');
var posSel = document.querySelector('select[name="new_position_id"]');
var banner = document.getElementById('movement-banner');
var bandHint = document.getElementById('band-hint');
var salaryEl = document.getElementById('salary');

function selectedData(sel) {
    if (!sel || !sel.value) return null;
    return sel.options[sel.selectedIndex].dataset || {};
}
function classify() {
    var emp = selectedData(empSel), pos = selectedData(posSel);
    var oldLevel = emp && emp.level ? parseInt(emp.level, 10) : null;
    var newLevel = pos && pos.level ? parseInt(pos.level, 10) : null;
    // Salary prefilled from current salary
    if (emp && emp.salary && salaryEl && !salaryEl.value) salaryEl.value = Number(emp.salary).toLocaleString('en-US');
    // Band hint
    if (pos && pos.min !== undefined && pos.min !== '' && pos.max !== undefined && pos.max !== '') {
        bandHint.textContent = 'Grade band: ' + Number(pos.min).toLocaleString('en-US') + ' – ' + Number(pos.max).toLocaleString('en-US') + ' UGX';
    } else if (emp && emp.min !== undefined && emp.min !== '' && emp.max !== undefined && emp.max !== '') {
        bandHint.textContent = 'Current grade band: ' + Number(emp.min).toLocaleString('en-US') + ' – ' + Number(emp.max).toLocaleString('en-US') + ' UGX';
    } else {
        bandHint.textContent = 'No configured job grade band is available. The movement cannot be saved until a grade is assigned.';
    }
    // Movement banner
    if (!banner) return;
    if (oldLevel === null || newLevel === null) {
        banner.className = 'alert alert-secondary py-2 px-3 small';
        banner.textContent = 'Select the employee and the new position to see the movement type.';
        return;
    }
    if (newLevel > oldLevel) {
        banner.className = 'alert alert-success py-2 px-3 fw-semibold';
        banner.textContent = 'PROMOTION — moves UP from Level ' + oldLevel + ' to Level ' + newLevel + (emp.grade ? ' (' + emp.grade + ')' : '');
    } else if (newLevel < oldLevel) {
        banner.className = 'alert alert-danger py-2 px-3 fw-semibold';
        banner.textContent = 'DEMOTION — moves DOWN from Level ' + oldLevel + ' to Level ' + newLevel + (emp.grade ? ' (' + emp.grade + ')' : '');
    } else {
        banner.className = 'alert alert-light border py-2 px-3 small';
        banner.textContent = 'LATERAL — same grade level (' + newLevel + '). Salary/position may still change.';
    }
}
if (empSel) empSel.addEventListener('change', function() {
    if (salaryEl) salaryEl.value = '';
    classify();
});
if (posSel) posSel.addEventListener('change', classify);
classify();
</script>
<?php layout_footer(); ?>
