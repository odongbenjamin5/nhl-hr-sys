<?php
require_once __DIR__.'/../../config/config.php';
require_once __DIR__.'/../../config/database.php';
require_once __DIR__.'/../../includes/auth.php';
require_once __DIR__.'/../../includes/audit.php';
require_once __DIR__.'/../../includes/functions.php';
require_once __DIR__.'/../../includes/components.php';
require_once __DIR__.'/../../includes/layout.php';
require_once __DIR__.'/../../includes/reporting.php';
require_once __DIR__.'/../../includes/hr_modules.php';
start_session(); hr_require_disciplinary_access();

$uploadedEvidencePath = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && verify_csrf()) {
    $action = (string) post('action', '');
    try {
        db_transaction(function () use ($action, &$uploadedEvidencePath): void {
            $userId = current_user_id();

            if (in_array($action, ['create_category', 'update_category'], true)) {
                $name = trim((string) post('name', ''));
                $description = trim((string) post('description', ''));
                if ($name === '') throw new DomainException('Category name is required.');

                if ($action === 'create_category') {
                    $categoryId = db_insert(
                        'INSERT INTO disciplinary_categories (name, description) VALUES (?, ?)',
                        [$name, $description ?: null]
                    );
                    log_audit('CREATE', 'disciplinary_category', (string) $categoryId, "Created category $name");
                } else {
                    $categoryId = (int) post('id', 0);
                    if (!db_fetch_one('SELECT id FROM disciplinary_categories WHERE id = ? FOR UPDATE', [$categoryId])) {
                        throw new DomainException('Category not found.');
                    }
                    db_execute(
                        'UPDATE disciplinary_categories SET name = ?, description = ? WHERE id = ?',
                        [$name, $description ?: null, $categoryId]
                    );
                    log_audit('UPDATE', 'disciplinary_category', (string) $categoryId, "Updated category $name");
                }
            } elseif (in_array($action, ['create_status', 'update_status'], true)) {
                $statusCode = strtoupper(trim((string) post('status_code', '')));
                $label = trim((string) post('label', ''));
                $sortOrderInput = trim((string) post('sort_order', '0'));
                if ($label === '' || !ctype_digit($sortOrderInput)
                    || !preg_match('/^[A-Z][A-Z0-9_]{1,39}$/', $statusCode)) {
                    throw new DomainException('Enter a valid status code, label and order.');
                }
                $sortOrder = (int) $sortOrderInput;

                if ($action === 'create_status') {
                    db_insert(
                        'INSERT INTO disciplinary_case_statuses (status_code, label, sort_order) VALUES (?, ?, ?)',
                        [$statusCode, $label, $sortOrder]
                    );
                    log_audit('CREATE', 'disciplinary_case_status', $statusCode, "Created status $label");
                } else {
                    if (!db_fetch_one(
                        'SELECT status_code FROM disciplinary_case_statuses WHERE status_code = ? FOR UPDATE',
                        [$statusCode]
                    )) {
                        throw new DomainException('Case status not found.');
                    }
                    db_execute(
                        'UPDATE disciplinary_case_statuses SET label = ?, sort_order = ? WHERE status_code = ?',
                        [$label, $sortOrder, $statusCode]
                    );
                    log_audit('UPDATE', 'disciplinary_case_status', $statusCode, "Updated status $label");
                }
            } elseif (in_array($action, ['toggle_status', 'delete_status'], true)) {
                $statusCode = strtoupper(trim((string) post('status_code', '')));
                $status = db_fetch_one(
                    'SELECT status_code, label, is_active FROM disciplinary_case_statuses WHERE status_code = ? FOR UPDATE',
                    [$statusCode]
                );
                if (!$status) throw new DomainException('Case status not found.');

                if ($action === 'toggle_status') {
                    if ($statusCode === 'REPORTED' && (int) $status['is_active'] === 1) {
                        throw new DomainException('The initial Reported status must remain active.');
                    }
                    db_execute(
                        'UPDATE disciplinary_case_statuses SET is_active = 1 - is_active WHERE status_code = ?',
                        [$statusCode]
                    );
                    log_audit('UPDATE', 'disciplinary_case_status', $statusCode, 'Changed case status active state');
                } else {
                    $usedByCases = db_fetch_scalar(
                        'SELECT COUNT(*) FROM disciplinary_cases WHERE status = ?',
                        [$statusCode]
                    );
                    $usedByHistory = db_fetch_scalar(
                        'SELECT COUNT(*) FROM disciplinary_case_status_history WHERE previous_status = ? OR new_status = ?',
                        [$statusCode, $statusCode]
                    );
                    if ($statusCode === 'REPORTED' || $usedByCases || $usedByHistory) {
                        throw new DomainException('This status is required or appears in case history and cannot be deleted.');
                    }
                    db_execute('DELETE FROM disciplinary_case_statuses WHERE status_code = ?', [$statusCode]);
                    log_audit('DELETE', 'disciplinary_case_status', $statusCode, "Deleted status {$status['label']}");
                }
            } elseif (in_array($action, ['toggle_category', 'delete_category'], true)) {
                $categoryId = (int) post('id', 0);
                $category = db_fetch_one(
                    'SELECT id, name FROM disciplinary_categories WHERE id = ? FOR UPDATE',
                    [$categoryId]
                );
                if (!$category) throw new DomainException('Category not found.');

                if ($action === 'toggle_category') {
                    db_execute('UPDATE disciplinary_categories SET is_active = 1 - is_active WHERE id = ?', [$categoryId]);
                    log_audit('UPDATE', 'disciplinary_category', (string) $categoryId, 'Changed category active status');
                } else {
                    if (db_fetch_scalar('SELECT COUNT(*) FROM disciplinary_cases WHERE category_id = ?', [$categoryId])) {
                        throw new DomainException('Category is in use.');
                    }
                    db_execute('DELETE FROM disciplinary_categories WHERE id = ?', [$categoryId]);
                    log_audit('DELETE', 'disciplinary_category', (string) $categoryId, "Deleted category {$category['name']}");
                }
            } elseif (in_array($action, ['create_case', 'update_case'], true)) {
                $employeeId = (int) post('employee_id', 0);
                $categoryId = (int) post('category_id', 0);
                $incidentDate = trim((string) post('incident_date', ''));
                $reportedDate = trim((string) post('reported_date', ''));
                $hearingDate = trim((string) post('hearing_date', ''));
                $description = trim((string) post('incident_description', ''));
                if ($employeeId <= 0 || $categoryId <= 0 || !is_valid_date($incidentDate)
                    || !is_valid_date($reportedDate) || $reportedDate < $incidentDate
                    || $hearingDate !== '' && !is_valid_date($hearingDate) || $description === '') {
                    throw new DomainException('Enter valid case details and dates.');
                }

                $caseId = (int) post('id', 0);
                $existingCase = null;
                if ($action === 'update_case') {
                    $existingCase = db_fetch_one(
                        'SELECT id, employee_id, category_id FROM disciplinary_cases WHERE id = ? FOR UPDATE',
                        [$caseId]
                    );
                    if (!$existingCase) throw new DomainException('Case not found.');
                }

                $employee = db_fetch_one(
                    "SELECT id, department_id FROM employees
                     WHERE id = ? AND employment_status IN ('ACTIVE', 'PROBATION', 'ON_LEAVE', 'SUSPENDED')",
                    [$employeeId]
                );
                if (!$employee) throw new DomainException('Select an employee eligible for a disciplinary case.');

                $category = db_fetch_one(
                    'SELECT id FROM disciplinary_categories WHERE id = ? AND (is_active = 1 OR id = ?)',
                    [$categoryId, (int) ($existingCase['category_id'] ?? 0)]
                );
                if (!$category) throw new DomainException('Select an active case category.');

                if ($existingCase && (int) $existingCase['employee_id'] !== $employeeId
                    && db_fetch_scalar('SELECT COUNT(*) FROM disciplinary_actions WHERE case_id = ?', [$caseId])) {
                    throw new DomainException('The employee cannot be changed after actions are attached to this case.');
                }

                $values = [
                    $employeeId,
                    $employee['department_id'],
                    $incidentDate,
                    $reportedDate,
                    $categoryId,
                    $description,
                    trim((string) post('reported_by', '')) ?: null,
                    trim((string) post('investigation_details', '')) ?: null,
                    trim((string) post('employee_response', '')) ?: null,
                    $hearingDate ?: null,
                    trim((string) post('hearing_outcome', '')) ?: null,
                    trim((string) post('resolution', '')) ?: null,
                ];

                if ($action === 'create_case') {
                    $reference = hr_case_reference();
                    $newCaseId = db_insert(
                        "INSERT INTO disciplinary_cases
                         (case_reference, employee_id, department_id, incident_date, reported_date,
                          category_id, incident_description, reported_by, investigation_details,
                          employee_response, hearing_date, hearing_outcome, resolution, status, created_by_user_id)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'REPORTED', ?)",
                        [...[$reference], ...$values, $userId]
                    );
                    db_insert(
                        'INSERT INTO disciplinary_case_status_history
                         (case_id, previous_status, new_status, changed_by_user_id, comments)
                         VALUES (?, NULL, ?, ?, ?)',
                        [$newCaseId, 'REPORTED', $userId, 'Case opened']
                    );
                    log_audit('CREATE', 'disciplinary_case', (string) $newCaseId, "Opened case $reference");
                } else {
                    db_execute(
                        'UPDATE disciplinary_cases
                         SET employee_id = ?, department_id = ?, incident_date = ?, reported_date = ?,
                             category_id = ?, incident_description = ?, reported_by = ?,
                             investigation_details = ?, employee_response = ?, hearing_date = ?,
                             hearing_outcome = ?, resolution = ?, updated_by_user_id = ?
                         WHERE id = ?',
                        [...$values, $userId, $caseId]
                    );
                    log_audit('UPDATE', 'disciplinary_case', (string) $caseId, 'Updated case details');
                }
            } elseif ($action === 'change_status') {
                $caseId = (int) post('id', 0);
                $status = (string) post('status', '');
                if (!db_fetch_one(
                    'SELECT status_code FROM disciplinary_case_statuses WHERE status_code = ? AND is_active = 1',
                    [$status]
                )) {
                    throw new DomainException('Select an active case status.');
                }
                $case = db_fetch_one(
                    'SELECT case_reference, status FROM disciplinary_cases WHERE id = ? FOR UPDATE',
                    [$caseId]
                );
                if (!$case) throw new DomainException('Case not found.');
                if ($case['status'] === $status) throw new DomainException('The case already has that status.');
                $comments = trim((string) post('comments', '')) ?: null;
                db_execute(
                    'UPDATE disciplinary_cases SET status = ?, updated_by_user_id = ? WHERE id = ?',
                    [$status, $userId, $caseId]
                );
                db_insert(
                    'INSERT INTO disciplinary_case_status_history
                     (case_id, previous_status, new_status, changed_by_user_id, comments)
                     VALUES (?, ?, ?, ?, ?)',
                    [$caseId, $case['status'], $status, $userId, $comments]
                );
                log_audit('UPDATE', 'disciplinary_case', (string) $caseId, "Changed case status to $status");
            } elseif ($action === 'upload_evidence') {
                $caseId = (int) post('id', 0);
                if (!db_fetch_one('SELECT id FROM disciplinary_cases WHERE id = ? FOR UPDATE', [$caseId])) {
                    throw new DomainException('Case not found.');
                }
                $uploadedEvidencePath = hr_upload_file('evidence', 'disciplinary', ['pdf', 'jpg', 'jpeg', 'png', 'doc', 'docx']);
                if (!$uploadedEvidencePath) throw new DomainException('Evidence file is required.');
                $name = (string) ($_FILES['evidence']['name'] ?? '');
                $mime = hr_file_mime($uploadedEvidencePath) ?: 'application/octet-stream';
                $size = (int) ($_FILES['evidence']['size'] ?? 0);
                $attachmentId = db_insert(
                    'INSERT INTO disciplinary_case_attachments
                     (case_id, original_file_name, file_path, mime_type, file_size, uploaded_by_user_id)
                     VALUES (?, ?, ?, ?, ?, ?)',
                    [$caseId, $name, $uploadedEvidencePath, $mime, $size, $userId]
                );
                log_audit('CREATE', 'disciplinary_case_attachment', (string) $attachmentId, 'Uploaded case evidence');
            } else {
                throw new DomainException('Unknown action.');
            }
        });
        redirect_with_success('/disciplinary/index.php', 'Disciplinary record updated.');
    } catch (Throwable $exception) {
        if ($uploadedEvidencePath) hr_delete_stored_file($uploadedEvidencePath);
        error_log('Disciplinary action failed: ' . $exception->getMessage());
        redirect_with_error(
            '/disciplinary/index.php',
            $exception instanceof DomainException
                ? $exception->getMessage()
                : 'Disciplinary action could not be completed.'
        );
    }
}

$categories=db_fetch_all("SELECT c.*, (SELECT COUNT(*) FROM disciplinary_cases dc WHERE dc.category_id=c.id) AS usage_count FROM disciplinary_categories c ORDER BY c.name");
$statuses=db_fetch_all("SELECT s.*,
    (SELECT COUNT(*) FROM disciplinary_cases dc WHERE dc.status=s.status_code) AS usage_count,
    (SELECT COUNT(*) FROM disciplinary_case_status_history h WHERE h.previous_status=s.status_code OR h.new_status=s.status_code) AS history_count
    FROM disciplinary_case_statuses s ORDER BY s.sort_order,s.label");
$statusLabels=[];
foreach($statuses as$statusRow){$statusLabels[$statusRow['status_code']]=$statusRow['label'];}
$employees=db_fetch_all("SELECT id,employee_number,first_name,last_name FROM employees WHERE employment_status IN ('ACTIVE','PROBATION','ON_LEAVE','SUSPENDED') ORDER BY first_name,last_name");
$cases=db_fetch_all("SELECT dc.*,e.employee_number,e.first_name,e.last_name,c.name AS category FROM disciplinary_cases dc JOIN employees e ON e.id=dc.employee_id JOIN disciplinary_categories c ON c.id=dc.category_id ORDER BY dc.created_at DESC LIMIT 100");
layout_header('Disciplinary Management','Confidential HR records');breadcrumb([['label'=>'Disciplinary Management','href'=>'/disciplinary/index.php']]);page_header('Disciplinary Management','Confidential case and category management',btn('Reports','/disciplinary/reports.php','outline-primary','sm','file-bar-graph-fill'));
?><ul class="nav nav-tabs mb-3"><li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#disc-cases">Cases</button></li><li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#disc-cats">Categories</button></li><li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#disc-statuses">Case Statuses</button></li></ul><div class="tab-content">
<div class="tab-pane fade show active" id="disc-cases">
<?php card_start('Open Case'); ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="create_case"><div class="row g-3"><div class="col-md-4"><select name="employee_id" class="form-select" required><option value="">Employee</option><?php foreach($employees as $e): ?><option value="<?= $e['id'] ?>"><?= e($e['employee_number'].' '.$e['first_name'].' '.$e['last_name']) ?></option><?php endforeach; ?></select></div><div class="col-md-4"><select name="category_id" class="form-select" required><option value="">Category</option><?php foreach($categories as $c): if($c['is_active']): ?><option value="<?= $c['id'] ?>"><?= e($c['name']) ?></option><?php endif; endforeach; ?></select></div><div class="col-md-2"><input type="date" name="incident_date" class="form-control" required></div><div class="col-md-2"><input type="date" name="reported_date" class="form-control" value="<?= today_date() ?>" required></div><div class="col-12"><textarea name="incident_description" class="form-control" required placeholder="Incident description"></textarea></div><div class="col-md-6"><input name="reported_by" class="form-control" placeholder="Reported by"></div><div class="col-md-6"><textarea name="investigation_details" class="form-control" placeholder="Investigation details"></textarea></div><div class="col-md-6"><textarea name="employee_response" class="form-control" placeholder="Employee response"></textarea></div><div class="col-md-3"><input type="date" name="hearing_date" class="form-control"></div><div class="col-md-3"><textarea name="hearing_outcome" class="form-control" placeholder="Hearing outcome"></textarea></div><div class="col-md-6"><textarea name="resolution" class="form-control" placeholder="Resolution"></textarea></div><div class="col-12"><?= btn_submit('Open Case','primary','','plus-circle') ?></div></div></form><?php card_end(); ?>
<?php card_start('Cases','',true); if(!$cases) { empty_state('No disciplinary cases','Open the first case.','shield-exclamation'); } else { table_start(['Reference','Employee','Category','Incident','Status','Actions']); foreach($cases as $c): ?><tr><td><code><?= e($c['case_reference']) ?></code></td><td><?= e($c['employee_number'].' '.$c['first_name'].' '.$c['last_name']) ?></td><td><?= e($c['category']) ?></td><td><?= fmt_date($c['incident_date']) ?></td><td><?= badge($statusLabels[$c['status']] ?? humanize_enum($c['status']),$c['status']==='CLOSED'?'success':'secondary') ?></td><td><a class="btn btn-sm btn-outline-primary" href="<?= app_url('/disciplinary/view.php?id='.$c['id']) ?>">View</a><form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="change_status"><input type="hidden" name="id" value="<?= $c['id'] ?>"><select name="status" class="form-select form-select-sm d-inline-block w-auto" required><option value="">Change status...</option><?php foreach($statuses as$s):if($s['is_active']&&$s['status_code']!==$c['status']):?><option value="<?= e($s['status_code']) ?>"><?= e($s['label']) ?></option><?php endif;endforeach;?></select><button class="btn btn-sm btn-outline-secondary">Update</button></form></td></tr><?php endforeach; table_end(); } card_end(); ?>
</div>
<div class="tab-pane fade" id="disc-cats"><?php card_start('Create Category'); ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="create_category"><div class="row g-2"><div class="col-md-4"><input name="name" class="form-control" required placeholder="Category name"></div><div class="col-md-6"><input name="description" class="form-control" placeholder="Description"></div><div class="col-md-2"><?= btn_submit('Create','primary','','plus-circle') ?></div></div></form><?php card_end(); ?><?php card_start('Categories','',true);table_start(['Name','Description','Status','Actions']);foreach($categories as$c):?><tr><td><?= e($c['name']) ?></td><td><?= e($c['description'] ?: '—') ?></td><td><?= badge($c['is_active']?'Active':'Inactive',$c['is_active']?'success':'secondary') ?></td><td><form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="update_category"><input type="hidden" name="id" value="<?= $c['id'] ?>"><input name="name" value="<?= e($c['name']) ?>" class="form-control form-control-sm d-inline-block w-auto" required><input name="description" value="<?= e($c['description'] ?: '') ?>" class="form-control form-control-sm d-inline-block w-auto"><button class="btn btn-sm btn-outline-primary">Edit</button></form><form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="toggle_category"><input type="hidden" name="id" value="<?= $c['id'] ?>"><button class="btn btn-sm btn-outline-secondary"><?= $c['is_active']?'Deactivate':'Activate' ?></button></form><?php if(!$c['usage_count']): ?><form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="delete_category"><input type="hidden" name="id" value="<?= $c['id'] ?>"><button class="btn btn-sm btn-outline-danger" onclick="return confirm('Delete category?')">Delete</button></form><?php endif; ?></td></tr><?php endforeach;table_end();card_end(); ?></div>
<div class="tab-pane fade" id="disc-statuses">
<?php card_start('Create Case Status'); ?>
<form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="create_status">
<div class="row g-2"><div class="col-md-4"><input name="status_code" class="form-control" maxlength="40" required placeholder="STATUS_CODE"></div><div class="col-md-5"><input name="label" class="form-control" maxlength="80" required placeholder="Display label"></div><div class="col-md-1"><input name="sort_order" type="number" min="0" value="80" class="form-control" aria-label="Order"></div><div class="col-md-2"><?= btn_submit('Create','primary','','plus-circle') ?></div></div>
</form><?php card_end(); ?>
<?php card_start('Case Statuses','',true); table_start(['Code','Label','Order','Status','Actions']); foreach($statuses as$s): ?>
<tr><td><code><?= e($s['status_code']) ?></code></td><td><form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="update_status"><input type="hidden" name="status_code" value="<?= e($s['status_code']) ?>"><input name="label" value="<?= e($s['label']) ?>" class="form-control form-control-sm d-inline-block w-auto" maxlength="80" required><input name="sort_order" type="number" min="0" value="<?= (int)$s['sort_order'] ?>" class="form-control form-control-sm d-inline-block w-auto" aria-label="Order"><button class="btn btn-sm btn-outline-primary">Edit</button></form></td><td><?= (int)$s['sort_order'] ?></td><td><?= badge($s['is_active']?'Active':'Inactive',$s['is_active']?'success':'secondary') ?></td><td><form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="toggle_status"><input type="hidden" name="status_code" value="<?= e($s['status_code']) ?>"><button class="btn btn-sm btn-outline-secondary" <?= $s['status_code']==='REPORTED'&&$s['is_active']?'disabled':'' ?>><?= $s['is_active']?'Deactivate':'Activate' ?></button></form><?php if($s['status_code']!=='REPORTED'&&!$s['usage_count']&&!$s['history_count']): ?><form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="delete_status"><input type="hidden" name="status_code" value="<?= e($s['status_code']) ?>"><button class="btn btn-sm btn-outline-danger" onclick="return confirm('Delete this unused status?')">Delete</button></form><?php endif; ?></td></tr>
<?php endforeach; table_end(); card_end(); ?>
</div>
</div><?php layout_footer(); ?>
