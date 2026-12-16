<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/components.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/../../includes/hr_modules.php';

start_session();
require_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) redirect_with_error('/training/assign.php', 'Invalid session token.');
    try {
        $result = db_transaction(function (): array {
            $programmeId = (int) post('training_programme_id', 0);
            $programme = db_fetch_one(
                "SELECT id, title, status, category FROM training_programmes WHERE id = ? FOR UPDATE",
                [$programmeId]
            );
            if (!$programme
                || in_array($programme['status'], ['CANCELLED', 'ARCHIVED'], true)
                || !in_array($programme['category'], hr_training_categories(), true)) {
                throw new DomainException('Select an available training programme.');
            }

            $departmentIds = post('department_ids', []);
            $statuses = post('employment_statuses', []);
            $employeeIds = post('employee_ids', []);
            $excludedIds = post('excluded_employee_ids', []);
            foreach ([$departmentIds, $statuses, $employeeIds, $excludedIds] as $values) {
                if (!is_array($values)) throw new DomainException('Invalid participant selection.');
            }
            $participants = hr_training_resolve_participants(
                post('select_all', '') === '1',
                $departmentIds,
                $statuses,
                $employeeIds,
                $excludedIds,
                $programme['category']
            );
            if (!$participants) throw new DomainException('Select at least one eligible employee.');

            $added = 0;
            $skipped = [];
            foreach ($participants as $employee) {
                $exists = db_fetch_scalar(
                    'SELECT id FROM employee_training_assignments
                     WHERE training_programme_id = ? AND employee_id = ?',
                    [$programmeId, (int) $employee['id']]
                );
                if ($exists !== null) {
                    $skipped[] = $employee['employee_number'];
                    continue;
                }
                db_insert(
                    'INSERT INTO employee_training_assignments
                     (training_programme_id, employee_id, department_name_snapshot,
                      position_title_snapshot, employment_status_snapshot, training_category_snapshot,
                      assigned_by_user_id)
                     VALUES (?, ?, ?, ?, ?, ?, ?)',
                    [
                        $programmeId,
                        (int) $employee['id'],
                        $employee['department_name'],
                        $employee['position_title'],
                        $employee['employment_status'],
                        $programme['category'],
                        current_user_id(),
                    ]
                );
                $added++;
            }
            if ($added === 0) {
                throw new DomainException('Every selected employee is already assigned to this programme.');
            }
            log_audit(
                'ASSIGN',
                'training_programme',
                (string) $programmeId,
                "Assigned $added employee(s) to {$programme['title']}",
                ['added' => $added, 'already_assigned' => $skipped]
            );
            return ['added' => $added, 'skipped' => $skipped, 'title' => $programme['title']];
        });
        $message = $result['added'] . ' employee(s) assigned to “' . $result['title'] . '”.';
        if ($result['skipped']) {
            $message .= ' Already assigned and skipped: ' . implode(', ', $result['skipped']) . '.';
        }
        redirect_with_success('/training/index.php#training-assignments', $message);
    } catch (Throwable $exception) {
        error_log('Training participant assignment failed: ' . $exception->getMessage());
        redirect_with_error(
            '/training/assign.php',
            $exception instanceof DomainException ? $exception->getMessage() : 'No participant assignments were saved.'
        );
    }
}

$programmes = db_fetch_all(
    "SELECT id, title, status, category FROM training_programmes
     WHERE status NOT IN ('CANCELLED','ARCHIVED') AND category IN (?, ?)
     ORDER BY start_date DESC, id DESC",
    hr_training_categories()
);
$departments = db_fetch_all('SELECT id, name FROM departments WHERE is_active = 1 ORDER BY name');
$statuses = hr_training_eligible_statuses();
$employees = hr_training_eligible_employees();

layout_header('Assign Training', 'Review and combine employee selection criteria before assigning.');
breadcrumb([['label' => 'Training', 'href' => '/training/index.php'], ['label' => 'Assign Employees']]);
page_header('Assign Training Participants', 'Selection criteria combine; employees are only assigned once.',
    btn('Back to Training', '/training/index.php', 'outline-secondary', 'sm', 'arrow-left'));
?>
<form method="post" class="row g-3">
    <?= csrf_field() ?>
    <div class="col-12">
        <?php card_start('Training Programme'); ?>
        <label for="training-programme" class="form-label">Programme</label>
        <select id="training-programme" name="training_programme_id" class="form-select" required>
            <option value="">Select a programme</option>
            <?php foreach ($programmes as $programme): ?>
                <option value="<?= (int) $programme['id'] ?>" data-category="<?= e($programme['category']) ?>">
                    <?= e($programme['title'] . ' — ' . $programme['category']) ?>
                </option>
            <?php endforeach; ?>
        </select>
        <?php card_end(); ?>
    </div>
    <div class="col-12">
        <?php card_start('Select Participants'); ?>
        <div class="form-check form-switch mb-3">
            <input id="select-all-employees" class="form-check-input" type="checkbox" name="select_all" value="1">
            <label class="form-check-label fw-semibold" for="select-all-employees">All eligible employees</label>
            <div id="selection-help" class="form-text">Choose a programme to see its eligible employees.</div>
        </div>
        <div class="row g-3">
            <div class="col-lg-4">
                <label for="department-search" class="form-label">Departments</label>
                <input id="department-search" class="form-control mb-2" type="search" placeholder="Search departments">
                <div class="border rounded p-2" style="max-height:220px;overflow:auto" id="department-list">
                    <?php foreach ($departments as $department): ?>
                        <div class="form-check department-option py-1" data-search="<?= e(strtolower($department['name'])) ?>">
                            <input class="form-check-input selection-source department-source" type="checkbox"
                                   name="department_ids[]" value="<?= (int) $department['id'] ?>"
                                   id="training-department-<?= (int) $department['id'] ?>">
                            <label class="form-check-label" for="training-department-<?= (int) $department['id'] ?>">
                                <?= e($department['name']) ?>
                            </label>
                        </div>
                    <?php endforeach; ?>
                    <?php if (!$departments): ?><div class="text-muted small">No active departments.</div><?php endif; ?>
                </div>
                <div class="small text-muted mt-2" id="department-summary">No departments selected</div>
            </div>
            <div class="col-lg-3">
                <span class="form-label d-block">Employment status</span>
                <div class="border rounded p-2" style="max-height:220px;overflow:auto">
                    <?php foreach ($statuses as $status): ?>
                        <div class="form-check py-1 status-option" data-status="<?= e($status) ?>">
                            <input class="form-check-input selection-source status-source" type="checkbox"
                                   name="employment_statuses[]" value="<?= e($status) ?>"
                                   id="training-status-<?= e(strtolower($status)) ?>">
                            <label class="form-check-label" for="training-status-<?= e(strtolower($status)) ?>">
                                <?= e(humanize_enum($status)) ?>
                            </label>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div class="form-text">Statuses are read from the employee employment-status configuration.</div>
            </div>
            <div class="col-lg-5">
                <label for="employee-search" class="form-label">Search employees</label>
                <input id="employee-search" class="form-control mb-2" type="search" placeholder="Name or employee number">
                <div class="d-flex gap-2 mb-2">
                    <button id="select-visible" type="button" class="btn btn-sm btn-outline-primary">Select visible</button>
                    <button id="clear-selection" type="button" class="btn btn-sm btn-outline-secondary">Clear selection</button>
                </div>
                <div class="border rounded p-2" style="max-height:280px;overflow:auto" id="employee-list">
                    <?php foreach ($employees as $employee): ?>
                        <?php $fullName = $employee['first_name'] . ' ' . $employee['last_name']; ?>
                        <div class="form-check employee-option py-1"
                             data-id="<?= (int) $employee['id'] ?>"
                             data-department="<?= (int) $employee['department_id'] ?>"
                             data-status="<?= e($employee['employment_status']) ?>"
                             data-search="<?= e(strtolower($employee['employee_number'] . ' ' . $fullName . ' ' . ($employee['department_name'] ?? ''))) ?>">
                            <input class="form-check-input employee-choice" type="checkbox"
                                   id="training-employee-<?= (int) $employee['id'] ?>">
                            <label class="form-check-label small" for="training-employee-<?= (int) $employee['id'] ?>">
                                <?= e($employee['employee_number'] . ' — ' . $fullName) ?>
                                <span class="text-muted">
                                    (<?= e($employee['department_name'] ?: 'No department') ?> · <?= e(humanize_enum($employee['employment_status'])) ?>)
                                </span>
                            </label>
                        </div>
                    <?php endforeach; ?>
                    <?php if (!$employees): ?><div class="text-muted small">No eligible employees found.</div><?php endif; ?>
                </div>
            </div>
        </div>
        <div class="alert alert-primary mt-3 mb-0" aria-live="polite">
            <strong><span id="selected-count">0</span> participants selected</strong>
            <div id="selected-summary" class="small mt-1">Choose employees, departments or statuses.</div>
        </div>
        <div id="participant-hidden-inputs"></div>
        <?php card_end(); ?>
    </div>
    <div class="col-12">
        <button type="submit" class="btn btn-primary"><i class="bi bi-person-plus"></i> Assign Participants</button>
    </div>
</form>
<script>
(function () {
    var all = document.getElementById('select-all-employees');
    var programmeSelect = document.getElementById('training-programme');
    var selectionHelp = document.getElementById('selection-help');
    var departmentSearch = document.getElementById('department-search');
    var employeeSearch = document.getElementById('employee-search');
    var departmentRows = Array.from(document.querySelectorAll('.department-option'));
    var statusRows = Array.from(document.querySelectorAll('.status-option'));
    var employeeRows = Array.from(document.querySelectorAll('.employee-option'));
    var eligibleStatusSummary = <?= json_encode(array_map('humanize_enum', $statuses), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>.join(', ');
    var manual = new Set();
    var excluded = new Set();
    var hidden = document.getElementById('participant-hidden-inputs');
    var count = document.getElementById('selected-count');
    var summary = document.getElementById('selected-summary');
    var departmentSummary = document.getElementById('department-summary');

    function selectedDepartments() {
        return Array.from(document.querySelectorAll('.department-source:checked'));
    }
    function selectedStatuses() {
        return Array.from(document.querySelectorAll('.status-source:checked'));
    }
    function probationOnly() {
        var option = programmeSelect.options[programmeSelect.selectedIndex];
        return option && option.dataset.category === 'Probation Training';
    }
    function hasAutomaticSource(row) {
        var departmentIds = selectedDepartments().map(function (item) { return item.value; });
        var statuses = selectedStatuses().map(function (item) { return item.value; });
        return all.checked || departmentIds.indexOf(row.dataset.department) !== -1
            || statuses.indexOf(row.dataset.status) !== -1;
    }
    function addHidden(name, value) {
        var input = document.createElement('input');
        input.type = 'hidden';
        input.name = name;
        input.value = value;
        hidden.appendChild(input);
    }
    function refresh() {
        var selected = [];
        var currentCategoryIsProbation = probationOnly();
        selectionHelp.textContent = currentCategoryIsProbation
            ? 'Only employees whose current database status is Probation are eligible.'
            : (programmeSelect.value
                ? 'Includes employees with an eligible current status: ' + eligibleStatusSummary + '.'
                : 'Choose a programme to see its eligible employees.');
        var employeeSearchTerm = employeeSearch.value.trim().toLocaleLowerCase();
        statusRows.forEach(function (row) {
            row.hidden = currentCategoryIsProbation && row.dataset.status !== 'PROBATION';
        });
        employeeRows.forEach(function (row) {
            var id = row.dataset.id;
            var eligible = !currentCategoryIsProbation || row.dataset.status === 'PROBATION';
            var checkbox = row.querySelector('.employee-choice');
            checkbox.disabled = !eligible;
            row.hidden = !eligible || (employeeSearchTerm !== '' && row.dataset.search.indexOf(employeeSearchTerm) === -1);
            if (!eligible) {
                manual.delete(id);
                excluded.delete(id);
                checkbox.checked = false;
                return;
            }
            var source = hasAutomaticSource(row);
            var isSelected = manual.has(id) || (source && !excluded.has(id));
            checkbox.checked = isSelected;
            if (isSelected) selected.push(row);
        });

        hidden.textContent = '';
        manual.forEach(function (id) { addHidden('employee_ids[]', id); });
        excluded.forEach(function (id) { addHidden('excluded_employee_ids[]', id); });

        var names = selected.slice(0, 8).map(function (row) {
            return row.querySelector('label').childNodes[0].textContent.trim();
        });
        if (selected.length > names.length) names.push('and ' + (selected.length - names.length) + ' more');
        count.textContent = String(selected.length);
        summary.textContent = names.length ? names.join(', ') : 'Choose employees, departments or statuses.';
        var selectedDepartmentNames = selectedDepartments().map(function (item) {
            return item.nextElementSibling.textContent.trim();
        });
        departmentSummary.textContent = selectedDepartmentNames.length
            ? selectedDepartmentNames.join(', ') + ' (' + selected.length + ' total participants)'
            : 'No departments selected';
    }

    document.querySelectorAll('.selection-source').forEach(function (source) {
        source.addEventListener('change', refresh);
    });
    all.addEventListener('change', refresh);
    programmeSelect.addEventListener('change', function () {
        all.checked = false;
        document.querySelectorAll('.selection-source').forEach(function (source) { source.checked = false; });
        manual.clear();
        excluded.clear();
        refresh();
    });
    employeeRows.forEach(function (row) {
        row.querySelector('.employee-choice').addEventListener('change', function () {
            var id = row.dataset.id;
            if (this.checked) {
                manual.add(id);
                excluded.delete(id);
            } else {
                manual.delete(id);
                if (hasAutomaticSource(row)) excluded.add(id);
                else excluded.delete(id);
            }
            refresh();
        });
    });
    departmentSearch.addEventListener('input', function () {
        var term = this.value.trim().toLocaleLowerCase();
        departmentRows.forEach(function (row) {
            row.hidden = term !== '' && row.dataset.search.indexOf(term) === -1;
        });
    });
    employeeSearch.addEventListener('input', function () {
        refresh();
    });
    document.getElementById('select-visible').addEventListener('click', function () {
        employeeRows.forEach(function (row) {
            if (!row.hidden) {
                manual.add(row.dataset.id);
                excluded.delete(row.dataset.id);
            }
        });
        refresh();
    });
    document.getElementById('clear-selection').addEventListener('click', function () {
        all.checked = false;
        document.querySelectorAll('.selection-source').forEach(function (source) { source.checked = false; });
        manual.clear();
        excluded.clear();
        refresh();
    });
    refresh();
})();
</script>
<?php layout_footer(); ?>
