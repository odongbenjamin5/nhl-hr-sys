<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/components.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/../../includes/hr_modules.php';

start_session();
require_login();
$id = (int) query('id', 0);
$programme = db_fetch_one(
    'SELECT id, title, category, description, trainer, venue, start_date, end_date,
            duration_hours, objectives, status
     FROM training_programmes WHERE id = ?',
    [$id]
);
if (!$programme) redirect_with_error('/training/index.php', 'Programme not found.');
$participants = db_fetch_all(
    'SELECT eta.id, eta.employee_id, eta.participation_status, eta.training_outcome,
            eta.review_status, eta.created_at, eta.department_name_snapshot,
            eta.position_title_snapshot, eta.employment_status_snapshot,
            COALESCE(eta.training_category_snapshot, tp.category) AS training_category,
            e.employee_number, e.first_name, e.last_name,
            pc.status AS confirmation_status, pc.effective_date AS confirmation_effective_date,
            pc.applied_at AS confirmation_applied_at
     FROM employee_training_assignments eta
     JOIN employees e ON e.id = eta.employee_id
     JOIN training_programmes tp ON tp.id = eta.training_programme_id
     LEFT JOIN probation_confirmations pc ON pc.assignment_id = eta.id
     WHERE eta.training_programme_id = ?
     ORDER BY e.last_name, e.first_name, e.employee_number',
    [$id]
);
$activeCategories = hr_training_categories();
$isActiveCategory = in_array($programme['category'], $activeCategories, true);

layout_header('Training Programme', $programme['title']);
breadcrumb([
    ['label' => 'Training', 'href' => '/training/index.php'],
    ['label' => $programme['title']],
]);
page_header(
    $programme['title'],
    'Programme details and participant outcomes.',
    btn('Back', '/training/index.php', 'outline-secondary', 'sm', 'arrow-left')
);
card_start('Programme Details');
detail_list([
    ['label' => 'Category', 'value' => $programme['category'] ?: '—'],
    ['label' => 'Trainer', 'value' => $programme['trainer'] ?: '—'],
    ['label' => 'Venue', 'value' => $programme['venue'] ?: '—'],
    ['label' => 'Dates', 'value' => fmt_date($programme['start_date']) . ' – ' . fmt_date($programme['end_date'])],
    ['label' => 'Duration', 'value' => $programme['duration_hours'] . ' hours'],
    ['label' => 'Description', 'value' => $programme['description'] ?: '—'],
    ['label' => 'Objectives', 'value' => $programme['objectives'] ?: '—'],
    ['label' => 'Status', 'value' => humanize_enum($programme['status'])],
]);
card_end();
?>
<?php card_start('Edit Programme'); ?>
<form method="post" action="<?= e(app_url('/training/index.php')) ?>">
    <?= csrf_field() ?><input type="hidden" name="action" value="update_programme">
    <input type="hidden" name="id" value="<?= (int) $programme['id'] ?>">
    <div class="row g-3">
        <div class="col-md-6"><label class="form-label">Title</label><input name="title" value="<?= e($programme['title']) ?>" class="form-control" required></div>
        <div class="col-md-3">
            <label class="form-label" for="edit-training-category">Category</label>
            <select id="edit-training-category" name="category" class="form-select" <?= $isActiveCategory ? 'required' : '' ?>>
                <?php if (!$isActiveCategory): ?>
                    <option value="" selected>Keep existing historical category</option>
                <?php endif; ?>
                <?php foreach ($activeCategories as $category): ?>
                    <option value="<?= e($category) ?>" <?= $programme['category'] === $category ? 'selected' : '' ?>><?= e($category) ?></option>
                <?php endforeach; ?>
            </select>
            <?php if (!$isActiveCategory): ?>
                <div class="form-text">Historical category “<?= e($programme['category'] ?: 'not recorded') ?>” is preserved unless you choose a current category.</div>
            <?php endif; ?>
        </div>
        <div class="col-md-3"><label class="form-label">Trainer</label><input name="trainer" value="<?= e($programme['trainer'] ?: '') ?>" class="form-control"></div>
        <div class="col-md-3"><label class="form-label">Venue</label><input name="venue" value="<?= e($programme['venue'] ?: '') ?>" class="form-control"></div>
        <div class="col-md-3"><label class="form-label">Start date</label><input type="date" name="start_date" value="<?= e($programme['start_date'] ?: '') ?>" class="form-control"></div>
        <div class="col-md-3"><label class="form-label">End date</label><input type="date" name="end_date" value="<?= e($programme['end_date'] ?: '') ?>" class="form-control"></div>
        <div class="col-md-3"><label class="form-label">Duration hours</label><input type="number" step=".01" min="0" name="duration_hours" value="<?= e($programme['duration_hours']) ?>" class="form-control"></div>
        <div class="col-12"><label class="form-label">Description</label><textarea name="description" class="form-control"><?= e($programme['description'] ?: '') ?></textarea></div>
        <div class="col-12"><label class="form-label">Objectives</label><textarea name="objectives" class="form-control"><?= e($programme['objectives'] ?: '') ?></textarea></div>
        <div class="col-12"><?= btn_submit('Save Programme', 'primary', '', 'save') ?></div>
    </div>
</form>
<?php card_end(); ?>
<?php card_start('Participants', '', true); ?>
<?php if (!$participants): ?>
    <?php empty_state('No participants', 'Assign employees to this programme.', 'people'); ?>
<?php else: ?>
    <?php table_start(['Employee', 'Category at Assignment', 'Assignment Date', 'Department', 'Position', 'Status at Assignment', 'Participation', 'Outcome', 'Review', 'Probation Confirmation']); ?>
        <?php foreach ($participants as $participant): ?>
            <tr>
                <td><?= e($participant['employee_number'] . ' — ' . $participant['first_name'] . ' ' . $participant['last_name']) ?></td>
                <td><?= e($participant['training_category'] ?: 'Historical category not recorded') ?></td>
                <td><?= e(fmt_date($participant['created_at'])) ?></td>
                <td><?= e($participant['department_name_snapshot'] ?: 'Not recorded') ?></td>
                <td><?= e($participant['position_title_snapshot'] ?: 'Not recorded') ?></td>
                <td><?= e($participant['employment_status_snapshot'] ? humanize_enum($participant['employment_status_snapshot']) : 'Not recorded') ?></td>
                <td><?= e(humanize_enum($participant['participation_status'])) ?></td>
                <td><?= e($participant['training_outcome'] ? humanize_enum($participant['training_outcome']) : '—') ?></td>
                <td>
                    <?= badge(humanize_enum($participant['review_status']), $participant['review_status'] === 'APPROVED' ? 'success' : 'warning') ?>
                    <a class="btn btn-sm btn-outline-primary" href="<?= e(app_url('/training/review.php?id=' . (int) $participant['id'])) ?>">Review</a>
                </td>
                <td>
                    <?php if ($participant['confirmation_status']): ?>
                        <?= e(humanize_enum($participant['confirmation_status'])) ?>
                        <div class="small text-muted"><?= e(fmt_date($participant['confirmation_effective_date'])) ?></div>
                        <?php if ($participant['confirmation_applied_at']): ?><div class="small text-muted">Applied</div><?php endif; ?>
                    <?php else: ?>—<?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
    <?php table_end(); ?>
<?php endif; ?>
<?php card_end(); ?>
<?php layout_footer(); ?>
