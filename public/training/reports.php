<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/components.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/../../includes/reporting.php';
require_once __DIR__ . '/../../includes/hr_modules.php';

start_session();
require_login();
$search = trim((string) query('search', ''));
$programmeStatus = trim((string) query('status', ''));
$programmeId = (int) query('programme_id', 0);
$category = trim((string) query('category', ''));
$department = trim((string) query('department', ''));
$employmentStatus = trim((string) query('employment_status', ''));
$outcome = trim((string) query('outcome', ''));
$reviewStatus = trim((string) query('review_status', ''));
$awardStatus = trim((string) query('award_status', ''));
$format = trim((string) query('format', ''));
$printScope = trim((string) query('print', ''));

$outcomes = ['SUCCESSFUL_COMPLETION', 'DISTINCTION', 'NEEDS_IMPROVEMENT', 'UNSUCCESSFUL', 'DID_NOT_COMPLETE'];
$reviewStatuses = ['PENDING', 'APPROVED', 'REJECTED', 'RETURNED'];
$awardStatuses = ['PENDING', 'APPROVED', 'REJECTED', 'RETURNED'];
$eligibleStatuses = hr_training_eligible_statuses();
$activeCategories = hr_training_categories();
$storedCategories = db_fetch_all(
    "SELECT category FROM training_programmes WHERE category IS NOT NULL AND category <> ''
     UNION
     SELECT training_category_snapshot AS category FROM employee_training_assignments
     WHERE training_category_snapshot IS NOT NULL AND training_category_snapshot <> ''
     ORDER BY category"
);
$reportCategories = array_values(array_unique(array_merge(
    $activeCategories,
    array_column($storedCategories, 'category')
)));
$category = in_array($category, $reportCategories, true) ? $category : '';
$trainingCategorySql = 'COALESCE(eta.training_category_snapshot, tp.category)';
$programmeStatuses = ['PLANNED', 'ONGOING', 'COMPLETED', 'CANCELLED', 'ARCHIVED'];
$programmeStatus = in_array($programmeStatus, $programmeStatuses, true) ? $programmeStatus : '';
$where = [];
$params = [];
if ($programmeStatus !== '') {
    $where[] = 'tp.status = ?';
    $params[] = $programmeStatus;
}
if ($programmeId > 0) {
    $where[] = 'tp.id = ?';
    $params[] = $programmeId;
}
if ($category !== '') {
    $where[] = $trainingCategorySql . ' = ?';
    $params[] = $category;
}
if ($department !== '') {
    $where[] = 'eta.department_name_snapshot = ?';
    $params[] = $department;
}
if ($employmentStatus !== '' && in_array($employmentStatus, $eligibleStatuses, true)) {
    $where[] = 'eta.employment_status_snapshot = ?';
    $params[] = $employmentStatus;
}
if ($outcome !== '' && in_array($outcome, $outcomes, true)) {
    $where[] = 'eta.training_outcome = ?';
    $params[] = $outcome;
}
if ($reviewStatus !== '' && in_array($reviewStatus, $reviewStatuses, true)) {
    $where[] = 'eta.review_status = ?';
    $params[] = $reviewStatus;
}
if ($awardStatus !== '' && in_array($awardStatus, $awardStatuses, true)) {
    $where[] = 'EXISTS (SELECT 1 FROM training_awards ta WHERE ta.assignment_id = eta.id AND ta.status = ?)';
    $params[] = $awardStatus;
}
if ($search !== '') {
    $where[] = '(tp.title LIKE ? OR ' . $trainingCategorySql . ' LIKE ?
                 OR e.employee_number LIKE ? OR e.first_name LIKE ? OR e.last_name LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like, $like);
}
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$baseFrom = ' FROM employee_training_assignments eta
              JOIN employees e ON e.id = eta.employee_id
              JOIN training_programmes tp ON tp.id = eta.training_programme_id';
$total = (int) db_fetch_scalar('SELECT COUNT(*)' . $baseFrom . $whereSql, $params);
$state = report_page_state($total);
$limit = report_limit_sql($state, $format, $printScope);
$rows = db_fetch_all(
    'SELECT eta.id, eta.created_at, eta.department_name_snapshot, eta.employment_status_snapshot,
            eta.participation_status, eta.training_outcome, eta.performance_score, eta.review_status,
            e.employee_number, e.first_name, e.last_name, tp.title AS programme,
            ' . $trainingCategorySql . ' AS training_category,
            tp.start_date, tp.end_date,
            pc.status AS confirmation_status, pc.effective_date AS confirmation_effective_date,
            pc.applied_at AS confirmation_applied_at, pc.application_message,
            (SELECT COUNT(*) FROM training_awards ta WHERE ta.assignment_id = eta.id AND ta.status = "APPROVED") AS approved_awards
     ' . $baseFrom . $whereSql . ' ORDER BY tp.start_date DESC, e.last_name, e.first_name, eta.id DESC' . $limit,
    $params
);
$confirmationStats = db_fetch_one(
    "SELECT
        SUM($trainingCategorySql = ?) AS probation_participants,
        SUM($trainingCategorySql = ? AND eta.participation_status = 'COMPLETED'
            AND (eta.training_outcome IS NULL OR eta.review_status IN ('PENDING','RETURNED'))) AS probation_awaiting_review,
        SUM($trainingCategorySql = ? AND eta.review_status = 'APPROVED'
            AND eta.training_outcome IN ('SUCCESSFUL_COMPLETION','DISTINCTION')) AS probation_successful,
        SUM($trainingCategorySql = ? AND pc.status IN ('PENDING','RETURNED')) AS confirmation_pending,
        SUM($trainingCategorySql = ? AND pc.status = 'APPROVED' AND pc.applied_at IS NOT NULL
            AND pc.application_message IS NULL AND e.employment_status = 'ACTIVE'
            AND e.contract_type = 'PERMANENT') AS confirmed_permanent,
        SUM($trainingCategorySql = ? AND (eta.training_outcome IN ('UNSUCCESSFUL','DID_NOT_COMPLETE')
            OR eta.participation_status IN ('NOT_COMPLETED','ABSENT'))) AS probation_failed_incomplete,
        SUM($trainingCategorySql = ? AND eta.training_outcome IS NOT NULL) AS basic_evaluated
     $baseFrom
     LEFT JOIN probation_confirmations pc ON pc.assignment_id = eta.id
     $whereSql",
    [
        ...array_fill(0, 6, 'Probation Training'),
        'Basic Training',
        ...$params,
    ]
) ?: [];
$summary = db_fetch_one(
    "SELECT COUNT(*) AS participants,
            SUM(eta.participation_status = 'COMPLETED') AS completed,
            SUM(eta.participation_status IN ('NOT_COMPLETED','ABSENT')) AS incomplete,
            SUM(eta.training_outcome IN ('SUCCESSFUL_COMPLETION','DISTINCTION')) AS passed_or_excelled,
            SUM(eta.training_outcome = 'NEEDS_IMPROVEMENT') AS needs_follow_up,
            SUM(eta.review_status = 'PENDING') AS pending_reviews,
            SUM((SELECT COUNT(*) FROM training_awards ta
                 WHERE ta.assignment_id = eta.id AND ta.status = 'APPROVED') > 0) AS participants_with_awards
     $baseFrom $whereSql",
    $params
) ?: [];
$byDepartment = db_fetch_all(
    "SELECT COALESCE(NULLIF(eta.department_name_snapshot, ''), 'Not recorded') AS label, COUNT(*) AS total
     $baseFrom $whereSql GROUP BY label ORDER BY total DESC, label",
    $params
);
$byCategory = db_fetch_all(
    "SELECT COALESCE(NULLIF($trainingCategorySql, ''), 'Historical category not recorded') AS label,
            COUNT(*) AS total
     $baseFrom $whereSql GROUP BY label ORDER BY total DESC, label",
    $params
);
$byStatus = db_fetch_all(
    "SELECT COALESCE(NULLIF(eta.employment_status_snapshot, ''), 'Not recorded') AS label, COUNT(*) AS total
     $baseFrom $whereSql GROUP BY label ORDER BY total DESC, label",
    $params
);
$programmes = db_fetch_all('SELECT id, title FROM training_programmes ORDER BY title');
$programmeTotal = (int) db_fetch_scalar('SELECT COUNT(*) FROM training_programmes');
$departments = db_fetch_all(
    "SELECT DISTINCT department_name_snapshot AS name FROM employee_training_assignments
     WHERE department_name_snapshot IS NOT NULL AND department_name_snapshot <> ''
     ORDER BY department_name_snapshot"
);

if ($format === 'xlsx') {
    $export = [];
    foreach ($rows as $row) {
        $export[] = [
            csv_safe_text($row['employee_number']),
            csv_safe_text($row['first_name'] . ' ' . $row['last_name']),
            csv_safe_text($row['programme']),
            csv_safe_text($row['training_category'] ?: 'Historical category not recorded'),
            csv_safe_text($row['department_name_snapshot'] ?: 'Not recorded'),
            csv_safe_text($row['employment_status_snapshot'] ?: 'Not recorded'),
            $row['start_date'],
            $row['end_date'],
            $row['participation_status'],
            $row['training_outcome'],
            $row['performance_score'],
            $row['review_status'],
            (int) $row['approved_awards'],
        ];
    }
    hr_export_excel(
        ['Employee #', 'Employee', 'Programme', 'Training Category', 'Department at Assignment', 'Status at Assignment',
            'Start', 'End', 'Participation', 'Outcome', 'Score', 'Review', 'Approved Awards'],
        $export,
        'Training Participant Report',
        'training_participant_report'
    );
}

$activeFilters = report_filters_active([
    'search' => 'Employee / programme',
    'status' => 'Programme status',
    'programme_id' => 'Programme',
    'category' => 'Training category',
    'department' => 'Department at assignment',
    'employment_status' => 'Status at assignment',
    'outcome' => 'Outcome',
    'review_status' => 'Review status',
    'award_status' => 'Award status',
]);
layout_header('Training Reports', 'Participants, outcomes, reviews and recognition');
render_report_header('Training Participant Report', array_values($activeFilters));
page_header('Training Reports', 'Participant history and outcome evaluation.',
    btn('Back', '/training/index.php', 'outline-secondary', 'sm', 'arrow-left'));
?>
<form method="get" class="card card-body shadow-sm mb-3 no-print">
    <div class="row g-2 align-items-end">
        <div class="col-md-4">
            <label class="form-label small">Search</label>
            <input name="search" class="form-control" value="<?= e($search) ?>" placeholder="Employee number, name or programme">
        </div>
        <div class="col-md-4">
            <label class="form-label small">Programme</label>
            <select name="programme_id" class="form-select"><option value="">All programmes</option>
                <?php foreach ($programmes as $item): ?><option value="<?= (int) $item['id'] ?>" <?= $programmeId === (int) $item['id'] ? 'selected' : '' ?>><?= e($item['title']) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-3">
            <label class="form-label small">Training category</label>
            <select name="category" class="form-select"><option value="">All categories</option>
                <?php foreach ($reportCategories as $item): ?>
                    <option value="<?= e($item) ?>" <?= $category === $item ? 'selected' : '' ?>>
                        <?= e(in_array($item, $activeCategories, true) ? $item : 'Historical: ' . $item) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-3">
            <label class="form-label small">Programme status</label>
            <select name="status" class="form-select"><option value="">All statuses</option>
                <?php foreach ($programmeStatuses as $item): ?><option value="<?= e($item) ?>" <?= $programmeStatus === $item ? 'selected' : '' ?>><?= e(humanize_enum($item)) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-4">
            <label class="form-label small">Department at assignment</label>
            <select name="department" class="form-select"><option value="">All departments</option>
                <?php foreach ($departments as $item): ?><option value="<?= e($item['name']) ?>" <?= $department === $item['name'] ? 'selected' : '' ?>><?= e($item['name']) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-3">
            <label class="form-label small">Status at assignment</label>
            <select name="employment_status" class="form-select"><option value="">All</option>
                <?php foreach ($eligibleStatuses as $item): ?><option value="<?= e($item) ?>" <?= $employmentStatus === $item ? 'selected' : '' ?>><?= e(humanize_enum($item)) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-3">
            <label class="form-label small">Outcome</label>
            <select name="outcome" class="form-select"><option value="">All outcomes</option>
                <?php foreach ($outcomes as $item): ?><option value="<?= e($item) ?>" <?= $outcome === $item ? 'selected' : '' ?>><?= e(humanize_enum($item)) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2">
            <label class="form-label small">Review</label>
            <select name="review_status" class="form-select"><option value="">All</option>
                <?php foreach ($reviewStatuses as $item): ?><option value="<?= e($item) ?>" <?= $reviewStatus === $item ? 'selected' : '' ?>><?= e(humanize_enum($item)) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2">
            <label class="form-label small">Award</label>
            <select name="award_status" class="form-select"><option value="">Any</option>
                <?php foreach ($awardStatuses as $item): ?><option value="<?= e($item) ?>" <?= $awardStatus === $item ? 'selected' : '' ?>><?= e(humanize_enum($item)) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2">
            <label class="form-label small">Rows</label>
            <select name="per_page" class="form-select">
                <?php foreach ([5, 10, 25, 50, 100] as $size): ?><option value="<?= $size ?>" <?= $state['per_page'] === $size ? 'selected' : '' ?>><?= $size ?></option><?php endforeach; ?>
                <option value="all" <?= $state['per_page'] === 0 ? 'selected' : '' ?>>All</option>
            </select>
        </div>
        <div class="col-12"><button class="btn btn-primary">Apply Filters</button> <a class="btn btn-outline-secondary" href="<?= e(report_clear_preferences_href()) ?>">Clear</a></div>
    </div>
</form>
<div class="mb-3 no-print"><?= render_report_print_buttons(report_print_href('all'), report_export_href('xlsx')) ?></div>
<div class="row g-3 mb-3">
    <?php foreach ([
        ['Training Programmes', $programmeTotal],
        ['Participants', $summary['participants'] ?? 0],
        ['Completed', $summary['completed'] ?? 0],
        ['Incomplete', $summary['incomplete'] ?? 0],
        ['Passed / Excelled', $summary['passed_or_excelled'] ?? 0],
        ['Needs Follow-up', $summary['needs_follow_up'] ?? 0],
        ['Pending Reviews', $summary['pending_reviews'] ?? 0],
        ['Awarded Participants', $summary['participants_with_awards'] ?? 0],
    ] as [$label, $value]): ?>
        <div class="col-6 col-md-3 col-xl">
            <div class="card h-100"><div class="card-body py-3"><div class="text-muted small"><?= e($label) ?></div><div class="fs-4 fw-semibold"><?= (int) $value ?></div></div></div>
        </div>
    <?php endforeach; ?>
</div>
<div class="row g-3 mb-3">
    <?php foreach ([
        ['Probation Participants', $confirmationStats['probation_participants'] ?? 0],
        ['Awaiting Probation Review', $confirmationStats['probation_awaiting_review'] ?? 0],
        ['Successful Probation Completion', $confirmationStats['probation_successful'] ?? 0],
        ['Awaiting Confirmation Approval', $confirmationStats['confirmation_pending'] ?? 0],
        ['Confirmed Permanent', $confirmationStats['confirmed_permanent'] ?? 0],
        ['Failed / Incomplete Probation', $confirmationStats['probation_failed_incomplete'] ?? 0],
        ['Basic Training Evaluated', $confirmationStats['basic_evaluated'] ?? 0],
    ] as [$label, $value]): ?>
        <div class="col-6 col-md-3 col-xl">
            <div class="card h-100"><div class="card-body py-3"><div class="text-muted small"><?= e($label) ?></div><div class="fs-4 fw-semibold"><?= (int) $value ?></div></div></div>
        </div>
    <?php endforeach; ?>
</div>
<div class="row g-3">
    <div class="col-lg-4">
        <?php card_start('Participants by Training Category', '', true); ?>
        <?php table_start(['Training Category', 'Participants']); ?>
            <?php foreach ($byCategory as $row): ?><tr><td><?= e($row['label']) ?></td><td><?= (int) $row['total'] ?></td></tr><?php endforeach; ?>
        <?php table_end(); ?>
        <?php card_end(); ?>
    </div>
    <div class="col-lg-4">
        <?php card_start('Participants by Department', '', true); ?>
        <?php table_start(['Department at Assignment', 'Participants']); ?>
            <?php foreach ($byDepartment as $row): ?><tr><td><?= e($row['label']) ?></td><td><?= (int) $row['total'] ?></td></tr><?php endforeach; ?>
        <?php table_end(); ?>
        <?php card_end(); ?>
    </div>
    <div class="col-lg-4">
        <?php card_start('Participants by Employment Status', '', true); ?>
        <?php table_start(['Status at Assignment', 'Participants']); ?>
            <?php foreach ($byStatus as $row): ?><tr><td><?= e(humanize_enum($row['label'])) ?></td><td><?= (int) $row['total'] ?></td></tr><?php endforeach; ?>
        <?php table_end(); ?>
        <?php card_end(); ?>
    </div>
</div>
<?php card_start('Participant Report', '', true); ?>
<?php if (!$rows): ?>
    <?php empty_state('No participants found', 'Try changing or clearing the selected filters.', 'mortarboard'); ?>
<?php else: ?>
    <?php table_start(['Employee', 'Programme', 'Category', 'Department / Status at Assignment', 'Dates', 'Participation', 'Outcome / Score', 'Review', 'Confirmation', 'Awards', '']); ?>
        <?php foreach ($rows as $row): ?>
            <tr>
                <td><?= e($row['employee_number'] . ' — ' . $row['first_name'] . ' ' . $row['last_name']) ?></td>
                <td><?= e($row['programme']) ?></td>
                <td><?= e($row['training_category'] ?: 'Historical category not recorded') ?></td>
                <td><?= e(($row['department_name_snapshot'] ?: 'Not recorded') . ' / ' . ($row['employment_status_snapshot'] ? humanize_enum($row['employment_status_snapshot']) : 'Not recorded')) ?></td>
                <td><?= e(fmt_date($row['start_date'])) ?> – <?= e(fmt_date($row['end_date'])) ?></td>
                <td><?= e(humanize_enum($row['participation_status'])) ?></td>
                <td><?= e($row['training_outcome'] ? humanize_enum($row['training_outcome']) : '—') ?><?= $row['performance_score'] === null ? '' : ' / ' . e(number_format((float) $row['performance_score'], 2)) ?></td>
                <td><?= e(humanize_enum($row['review_status'])) ?></td>
                <td>
                    <?php if ($row['confirmation_status']): ?>
                        <?= e(humanize_enum($row['confirmation_status'])) ?>
                        <div class="small text-muted"><?= e(fmt_date($row['confirmation_effective_date'])) ?></div>
                        <?php if ($row['application_message']): ?><div class="small text-danger"><?= e($row['application_message']) ?></div>
                        <?php elseif ($row['confirmation_applied_at']): ?><div class="small text-muted">Applied</div><?php endif; ?>
                    <?php else: ?>—<?php endif; ?>
                </td>
                <td><?= (int) $row['approved_awards'] ?></td>
                <td><a class="btn btn-sm btn-outline-primary" href="<?= e(app_url('/training/review.php?id=' . (int) $row['id'])) ?>">Review</a></td>
            </tr>
        <?php endforeach; ?>
    <?php table_end(); ?>
<?php endif; ?>
<?php if ($printScope !== 'all') render_report_pagination($state); ?>
<?php card_end(); ?>
<?php render_report_auto_print(); layout_footer(); ?>
