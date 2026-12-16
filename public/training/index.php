<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/components.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/../../includes/reporting.php';
require_once __DIR__ . '/../../includes/hr_modules.php';

start_session();
require_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) redirect_with_error('/training/index.php', 'Invalid session token.');
    $action = post('action', '');
    try {
        db_transaction(function () use ($action): void {
            $userId = current_user_id();
            if ($action === 'create_programme' || $action === 'update_programme') {
                $title = trim((string) post('title', ''));
                $category = trim((string) post('category', ''));
                $categories = hr_training_categories();
                if (($action === 'create_programme' && !in_array($category, $categories, true))
                    || ($category !== '' && !in_array($category, $categories, true))) {
                    throw new DomainException('Select a valid training category.');
                }
                $start = trim((string) post('start_date', '')) ?: null;
                $end = trim((string) post('end_date', '')) ?: null;
                if ($title === '' || ($start && !is_valid_date($start)) || ($end && !is_valid_date($end))
                    || ($start && $end && $end < $start)) {
                    throw new DomainException('Enter a title and valid programme dates.');
                }
                $duration = (float) post('duration_hours', 0);
                if (!is_finite($duration) || $duration < 0) {
                    throw new DomainException('Duration must be a valid non-negative amount.');
                }
                $values = [
                    $title,
                    $category !== '' ? $category : null,
                    trim((string) post('description', '')) ?: null,
                    trim((string) post('trainer', '')) ?: null,
                    trim((string) post('venue', '')) ?: null,
                    $start,
                    $end,
                    $duration,
                    trim((string) post('objectives', '')) ?: null,
                ];
                if ($action === 'create_programme') {
                    $id = db_insert(
                        "INSERT INTO training_programmes
                         (title, category, description, trainer, venue, start_date, end_date,
                          duration_hours, objectives, status, created_by_user_id)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'PLANNED', ?)",
                        [...$values, $userId]
                    );
                    log_audit('CREATE', 'training_programme', (string) $id, "Created training programme $title");
                } else {
                    $id = (int) post('id', 0);
                    if (!db_fetch_scalar('SELECT id FROM training_programmes WHERE id = ? FOR UPDATE', [$id])) {
                        throw new DomainException('Training programme not found.');
                    }
                    db_execute(
                        'UPDATE training_programmes
                         SET title=?, category=COALESCE(?, category), description=?, trainer=?, venue=?,
                             start_date=?, end_date=?, duration_hours=?, objectives=?,
                             updated_by_user_id=? WHERE id=?',
                        [...$values, $userId, $id]
                    );
                    log_audit('UPDATE', 'training_programme', (string) $id, "Updated training programme $title");
                }
            } elseif (in_array($action, ['cancel_programme', 'complete_programme', 'archive_programme'], true)) {
                $id = (int) post('id', 0);
                $status = $action === 'cancel_programme' ? 'CANCELLED'
                    : ($action === 'complete_programme' ? 'COMPLETED' : 'ARCHIVED');
                if (db_execute(
                    'UPDATE training_programmes SET status = ?, updated_by_user_id = ? WHERE id = ?',
                    [$status, $userId, $id]
                ) !== 1) {
                    throw new DomainException('Training programme not found.');
                }
                log_audit('UPDATE', 'training_programme', (string) $id, "Set training programme status to $status");
            } elseif ($action === 'delete_programme') {
                $id = (int) post('id', 0);
                if (db_fetch_scalar('SELECT COUNT(*) FROM employee_training_assignments WHERE training_programme_id = ?', [$id])) {
                    throw new DomainException('A programme with participants cannot be deleted.');
                }
                db_execute('DELETE FROM training_programmes WHERE id = ?', [$id]);
                log_audit('DELETE', 'training_programme', (string) $id, 'Deleted unused training programme');
            } elseif ($action === 'remove_assignment') {
                $id = (int) post('id', 0);
                if (db_fetch_scalar('SELECT certificate_path FROM employee_training_assignments WHERE id = ?', [$id])) {
                    throw new DomainException('A participant with an issued certificate cannot be removed.');
                }
                if (db_fetch_scalar('SELECT id FROM training_review_history WHERE assignment_id = ? LIMIT 1', [$id])
                    || db_fetch_scalar('SELECT id FROM training_awards WHERE assignment_id = ? LIMIT 1', [$id])) {
                    throw new DomainException('This participant has review history or award records and cannot be removed.');
                }
                db_execute('DELETE FROM employee_training_assignments WHERE id = ?', [$id]);
            } else {
                throw new DomainException('Unknown training action.');
            }
        });
        redirect_with_success('/training/index.php', 'Training record updated.');
    } catch (Throwable $exception) {
        error_log('Training action failed: ' . $exception->getMessage());
        redirect_with_error(
            '/training/index.php',
            $exception instanceof DomainException ? $exception->getMessage() : 'Training action could not be completed.'
        );
    }
}

$programmes = db_fetch_all(
    'SELECT tp.id, tp.title, tp.category, tp.start_date, tp.end_date, tp.status,
            (SELECT COUNT(*) FROM employee_training_assignments eta
             WHERE eta.training_programme_id = tp.id) AS assignment_count
     FROM training_programmes tp ORDER BY tp.start_date DESC, tp.id DESC'
);
$assignments = db_fetch_all(
    'SELECT eta.id, eta.employee_id, eta.training_programme_id, eta.participation_status,
            eta.training_outcome, eta.review_status, eta.created_at,
            COALESCE(eta.training_category_snapshot, tp.category) AS training_category,
            eta.department_name_snapshot, eta.employment_status_snapshot,
            e.employee_number, e.first_name, e.last_name, tp.title AS programme,
            EXISTS(SELECT 1 FROM training_review_history h WHERE h.assignment_id = eta.id) AS has_review_history,
            EXISTS(SELECT 1 FROM training_awards a WHERE a.assignment_id = eta.id) AS has_awards,
            eta.certificate_path
     FROM employee_training_assignments eta
     JOIN employees e ON e.id = eta.employee_id
     JOIN training_programmes tp ON tp.id = eta.training_programme_id
     ORDER BY eta.created_at DESC, eta.id DESC LIMIT 100'
);

layout_header('Employee Training', 'Training programmes, participants and outcomes');
breadcrumb([['label' => 'Training', 'href' => '/training/index.php']]);
page_header(
    'Employee Training',
    'Manage programmes, assignments, participant outcomes and recognition.',
    btn('Reports', '/training/reports.php', 'outline-primary', 'sm', 'file-bar-graph-fill')
        . ' ' . btn('Assign Employees', '/training/assign.php', 'primary', 'sm', 'person-plus')
);
?>
<ul class="nav nav-tabs mb-3">
    <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#training-programmes">Programmes</button></li>
    <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#training-assignments">Participants</button></li>
</ul>
<div class="tab-content">
    <div class="tab-pane fade show active" id="training-programmes">
        <?php card_start('Create Programme'); ?>
        <form method="post">
            <?= csrf_field() ?><input type="hidden" name="action" value="create_programme">
            <div class="row g-3">
                <div class="col-md-6"><label class="form-label">Programme title</label><input name="title" class="form-control" required maxlength="180"></div>
                <div class="col-md-3">
                    <label class="form-label" for="training-category">Category</label>
                    <select id="training-category" name="category" class="form-select" required>
                        <option value="">Select category</option>
                        <?php foreach (hr_training_categories() as $category): ?>
                            <option value="<?= e($category) ?>"><?= e($category) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3"><label class="form-label">Trainer</label><input name="trainer" class="form-control"></div>
                <div class="col-md-3"><label class="form-label">Venue</label><input name="venue" class="form-control"></div>
                <div class="col-md-3"><label class="form-label">Start date</label><input type="date" name="start_date" class="form-control"></div>
                <div class="col-md-3"><label class="form-label">End date</label><input type="date" name="end_date" class="form-control"></div>
                <div class="col-md-3"><label class="form-label">Duration hours</label><input type="number" step=".01" min="0" name="duration_hours" class="form-control" value="0"></div>
                <div class="col-12"><label class="form-label">Description</label><textarea name="description" class="form-control"></textarea></div>
                <div class="col-12"><label class="form-label">Objectives</label><textarea name="objectives" class="form-control"></textarea></div>
                <div class="col-12"><?= btn_submit('Create Programme', 'primary', '', 'plus-circle') ?></div>
            </div>
        </form>
        <?php card_end(); ?>
        <?php card_start('Programmes', '', true); ?>
        <?php if (!$programmes): ?>
            <?php empty_state('No programmes', 'Create a training programme to begin.', 'mortarboard'); ?>
        <?php else: ?>
            <?php table_start(['Programme', 'Category', 'Dates', 'Status', 'Participants', 'Actions']); ?>
                <?php foreach ($programmes as $programme): ?>
                    <tr>
                        <td><?= e($programme['title']) ?></td>
                        <td><?= e($programme['category'] ?: 'Historical category not recorded') ?></td>
                        <td><?= e(fmt_date($programme['start_date'])) ?> – <?= e(fmt_date($programme['end_date'])) ?></td>
                        <td><?= badge(humanize_enum($programme['status']), $programme['status'] === 'COMPLETED' ? 'success' : 'secondary') ?></td>
                        <td><?= (int) $programme['assignment_count'] ?></td>
                        <td class="text-nowrap">
                            <a class="btn btn-sm btn-outline-primary" href="<?= e(app_url('/training/view.php?id=' . (int) $programme['id'])) ?>">View</a>
                            <?php if ($programme['status'] === 'PLANNED'): ?>
                                <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="complete_programme"><input type="hidden" name="id" value="<?= (int) $programme['id'] ?>"><button class="btn btn-sm btn-success">Complete</button></form>
                                <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="cancel_programme"><input type="hidden" name="id" value="<?= (int) $programme['id'] ?>"><button class="btn btn-sm btn-outline-danger">Cancel</button></form>
                            <?php elseif (in_array($programme['status'], ['COMPLETED', 'CANCELLED'], true)): ?>
                                <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="archive_programme"><input type="hidden" name="id" value="<?= (int) $programme['id'] ?>"><button class="btn btn-sm btn-outline-secondary">Archive</button></form>
                            <?php endif; ?>
                            <?php if (!$programme['assignment_count']): ?>
                                <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="delete_programme"><input type="hidden" name="id" value="<?= (int) $programme['id'] ?>"><button class="btn btn-sm btn-outline-danger" onclick="return confirm('Delete programme?')">Delete</button></form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php table_end(); ?>
        <?php endif; ?>
        <?php card_end(); ?>
    </div>
    <div class="tab-pane fade" id="training-assignments">
        <div class="mb-3">
            <a class="btn btn-primary" href="<?= e(app_url('/training/assign.php')) ?>"><i class="bi bi-person-plus"></i> Assign Participants</a>
        </div>
        <?php card_start('Recent Participants', 'Last 100 assigned employees', true); ?>
        <?php if (!$assignments): ?>
            <?php empty_state('No participants', 'Assign employees to a training programme.', 'people'); ?>
        <?php else: ?>
            <?php table_start(['Employee', 'Programme', 'Category at Assignment', 'Assignment Date', 'Department at Assignment', 'Participation', 'Outcome Review', '']); ?>
                <?php foreach ($assignments as $assignment): ?>
                    <tr>
                        <td><?= e($assignment['employee_number'] . ' — ' . $assignment['first_name'] . ' ' . $assignment['last_name']) ?></td>
                        <td><?= e($assignment['programme']) ?></td>
                        <td><?= e($assignment['training_category'] ?: 'Historical category not recorded') ?></td>
                        <td><?= e(fmt_date($assignment['created_at'])) ?></td>
                        <td><?= e($assignment['department_name_snapshot'] ?: 'Not recorded') ?></td>
                        <td><?= e(humanize_enum($assignment['participation_status'])) ?></td>
                        <td><?= badge(humanize_enum($assignment['review_status']), $assignment['review_status'] === 'APPROVED' ? 'success' : 'warning') ?>
                            <?php if ($assignment['training_outcome']): ?><div class="small"><?= e(humanize_enum($assignment['training_outcome'])) ?></div><?php endif; ?>
                        </td>
                        <td class="text-nowrap">
                            <a class="btn btn-sm btn-outline-primary" href="<?= e(app_url('/training/review.php?id=' . (int) $assignment['id'])) ?>">Review</a>
                            <?php if (!$assignment['has_review_history'] && !$assignment['has_awards'] && !$assignment['certificate_path']): ?>
                                <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="remove_assignment"><input type="hidden" name="id" value="<?= (int) $assignment['id'] ?>"><button class="btn btn-sm btn-outline-danger" onclick="return confirm('Remove this participant?')">Remove</button></form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php table_end(); ?>
        <?php endif; ?>
        <?php card_end(); ?>
    </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
    if (window.location.hash === '#training-assignments') {
        var participantsTab = document.querySelector('[data-bs-target="#training-assignments"]');
        if (participantsTab && window.bootstrap) bootstrap.Tab.getOrCreateInstance(participantsTab).show();
    }
});
</script>
<?php layout_footer(); ?>
