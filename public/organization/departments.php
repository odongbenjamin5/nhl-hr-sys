<?php
/**
 * Department register and management.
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
$redirect = '/organization/departments.php';
$isAjax = strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
$respondJson = static function (array $payload, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    exit;
};
$finishError = static function (string $message) use ($isAjax, $respondJson, $redirect): never {
    if ($isAjax) $respondJson(['ok' => false, 'message' => $message], 422);
    redirect_with_error($redirect, $message);
};
$finishSuccess = static function (string $message, int $id = 0) use ($isAjax, $respondJson, $redirect): never {
    if ($isAjax) $respondJson(['ok' => true, 'message' => $message, 'id' => $id]);
    redirect_with_success($redirect . '?manage=1', $message);
};

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !verify_csrf()) {
    $finishError('Your session token has expired. Please refresh the page and try again.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = post('action', 'save');
    $id = (int) post('id', 0);
    if ($action === 'toggle') {
        $department = db_fetch_one('SELECT id, name, is_active FROM departments WHERE id = ?', [$id]);
        if (!$department) $finishError('Department not found.');
        $active = (int) !$department['is_active'];
        db_execute('UPDATE departments SET is_active = ? WHERE id = ?', [$active, $id]);
        log_audit('UPDATE', 'department', (string) $id, "Changed department {$department['name']} status");
        $finishSuccess("Department '{$department['name']}' " . ($active ? 'activated.' : 'deactivated.'), $id);
    }

    $name = trim(post('name'));
    $description = trim(post('description', ''));
    $headId = (int) post('head_employee_id', 0) ?: null;
    $isActive = post('is_active', '1') === '0' ? 0 : 1;
    if ($name === '') $finishError('Department name is required.');
    if (db_fetch_one('SELECT id FROM departments WHERE name = ? AND id != ?', [$name, $id])) {
        $finishError("A department named '$name' already exists.");
    }
    if ($headId && !db_fetch_one('SELECT id FROM employees WHERE id = ?', [$headId])) {
        $finishError('Selected department head was not found.');
    }

    try {
        if ($id) {
            $department = db_fetch_one('SELECT id, name FROM departments WHERE id = ?', [$id]);
            if (!$department) $finishError('Department not found.');
            db_execute(
                'UPDATE departments SET name = ?, description = ?, head_employee_id = ?, is_active = ? WHERE id = ?',
                [$name, $description, $headId, $isActive, $id]
            );
            log_audit('UPDATE', 'department', (string) $id, "Updated department {$department['name']} to $name");
            $finishSuccess("Department '$name' updated.", $id);
        }

        $code = db_transaction(function () use ($name, $description, $headId, $isActive): string {
            if (db_fetch_one('SELECT id FROM departments WHERE name = ?', [$name])) {
                throw new DomainException('A department with that name already exists.');
            }
            $code = allocate_named_code('department', $name);
            db_insert(
                'INSERT INTO departments (name, code, description, head_employee_id, is_active) VALUES (?, ?, ?, ?, ?)',
                [$name, $code, $description, $headId, $isActive]
            );
            return $code;
        });
        log_audit('CREATE', 'department', null, "Created department $code ($name)", ['name' => $name, 'code' => $code]);
        $departmentId = (int) db_fetch_scalar('SELECT id FROM departments WHERE code = ?', [$code]);
        $finishSuccess("Department '$name' created.", $departmentId);
    } catch (Throwable $exception) {
        error_log('Department save failed: ' . $exception->getMessage());
        $finishError($exception instanceof DomainException ? $exception->getMessage() : 'Department could not be saved.');
    }
}

$search = trim((string) query('search', ''));
$status = query('status', '');
$format = query('format', '');
$printScope = query('print', '');
if (!in_array($status, ['', 'active', 'inactive'], true)) $status = '';
$where = [];
$params = [];
if ($search !== '') {
    $where[] = '(d.name LIKE ? OR d.code LIKE ? OR d.description LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like);
}
if ($status !== '') {
    $where[] = 'd.is_active = ?';
    $params[] = $status === 'active' ? 1 : 0;
}
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$totalRows = (int) db_fetch_scalar("SELECT COUNT(*) FROM departments d$whereSql", $params);
$state = report_page_state($totalRows);
$limit = report_limit_sql($state, $format, $printScope);
$departments = db_fetch_all(
    "SELECT d.*,
            COUNT(DISTINCT e.id) AS employee_count,
            COUNT(DISTINCT p.id) AS position_count,
            (SELECT CONCAT(e2.first_name, ' ', e2.last_name) FROM employees e2 WHERE e2.id = d.head_employee_id) AS head_name
     FROM departments d
     LEFT JOIN employees e ON e.department_id = d.id
     LEFT JOIN positions p ON p.department_id = d.id
     $whereSql
     GROUP BY d.id
     ORDER BY d.name$limit",
    $params
);
$summary = db_fetch_one(
    'SELECT COUNT(*) AS total, SUM(is_active = 1) AS active,
            (SELECT COUNT(*) FROM employees WHERE department_id IS NOT NULL) AS assigned_employees,
            (SELECT COUNT(*) FROM positions) AS positions
     FROM departments'
);
$employees = db_fetch_all(
    "SELECT e.id, e.employee_number, e.first_name, e.last_name, d.name AS department_name
     FROM employees e LEFT JOIN departments d ON d.id = e.department_id
     ORDER BY e.last_name, e.first_name"
);
$editing = $editId ? db_fetch_one('SELECT * FROM departments WHERE id = ?', [$editId]) : null;
if ($editId && !$editing) redirect_with_error($redirect, 'Department not found.');

if (query('ajax', '') === 'list') {
    $respondJson([
        'ok' => true,
        'records' => $departments,
        'state' => $state,
        'summary' => $summary,
    ]);
}

if ($format === 'csv') {
    header('Content-Type:text/csv;charset=utf-8');
    header('Content-Disposition:attachment;filename="nhl_department_report_' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['Code', 'Name', 'Head', 'Positions', 'Employees', 'Status'], ',', '"', '\\');
    foreach ($departments as $department) {
        fputcsv($out, [
            csv_safe_text($department['code']), csv_safe_text($department['name']),
            csv_safe_text($department['head_name']), (int) $department['position_count'],
            (int) $department['employee_count'], $department['is_active'] ? 'Active' : 'Inactive',
        ], ',', '"', '\\');
    }
    fclose($out);
    exit;
}

layout_header('Departments', $totalRows . ' departments');
render_report_header('Department Register', array_values(report_filters_active(['search' => 'Search', 'status' => 'Status'])));
page_header('Departments', 'Manage organisational units, department heads, and linked positions.');
?>
<div class="row g-3 mb-4">
    <div class="col"><?php stat_card('Departments', number_format((int) $summary['total']), 'diagram-3', 'primary', number_format((int) $summary['active']) . ' active'); ?></div>
    <div class="col"><?php stat_card('Employees Assigned', number_format((int) $summary['assigned_employees']), 'people-fill', 'success', 'Across departments'); ?></div>
    <div class="col"><?php stat_card('Positions', number_format((int) $summary['positions']), 'briefcase-fill', 'info', 'Across all departments'); ?></div>
</div>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div class="mb-0 no-print"><?= render_report_print_buttons(report_print_href('all'), report_export_href('csv')) ?></div>
    <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#departmentManagementModal"><i class="bi bi-plus-circle me-1"></i>Add Department</button>
</div>
<div class="alert d-none" id="department-result-message" role="status"></div>
<div class="modal fade" id="departmentManagementModal" tabindex="-1" aria-labelledby="departmentManagementTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content">
        <div class="modal-header"><div><h5 class="modal-title" id="departmentManagementTitle">Add Department</h5><div class="small text-muted">Enter the department details below.</div></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <form method="post" id="departmentForm" data-async-form="true">
            <div class="modal-body">
                <div class="alert d-none" id="department-message" role="alert"></div>
                <?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="">
                <div class="row g-3">
                    <div class="col-md-6"><label class="form-label" for="departmentName">Department name <span class="text-danger">*</span></label><input class="form-control" id="departmentName" name="name" required maxlength="120" placeholder="e.g. Operations"></div>
                    <div class="col-md-6"><label class="form-label" for="departmentCode">Department code</label><input class="form-control" id="departmentCode" readonly value="Generated automatically"></div>
                    <div class="col-md-6"><label class="form-label" for="departmentHead">Department head</label><select class="form-select" id="departmentHead" name="head_employee_id"><option value="">No department head</option><?php foreach ($employees as $employee): ?><option value="<?= (int) $employee['id'] ?>"><?= e($employee['first_name'] . ' ' . $employee['last_name'] . ' · ' . $employee['employee_number']) ?></option><?php endforeach; ?></select></div>
                    <div class="col-md-6"><label class="form-label" for="departmentStatus">Status</label><select class="form-select" id="departmentStatus" name="is_active"><option value="1">Active</option><option value="0">Inactive</option></select></div>
                    <div class="col-12"><label class="form-label" for="departmentDescription">Description</label><textarea class="form-control" id="departmentDescription" name="description" rows="3"></textarea></div>
                </div>
            </div>
            <div class="modal-footer"><button class="btn btn-outline-secondary" type="button" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" type="submit" id="departmentSaveButton"><i class="bi bi-plus-circle me-1"></i>Add Department</button></div>
        </form>
    </div></div>
</div>
<form method="get" class="card card-body shadow-sm mb-3 no-print">
    <div class="row g-2 align-items-end">
        <div class="col-md-5"><label class="form-label small text-muted mb-1" for="departmentSearch">Search</label><input type="search" name="search" id="departmentSearch" class="form-control" value="<?= e($search) ?>" placeholder="Name, code or description"></div>
        <div class="col-md-3"><label class="form-label small text-muted mb-1" for="departmentFilterStatus">Status</label><select name="status" id="departmentFilterStatus" class="form-select"><option value="">All statuses</option><option value="active" <?= $status === 'active' ? 'selected' : '' ?>>Active</option><option value="inactive" <?= $status === 'inactive' ? 'selected' : '' ?>>Inactive</option></select></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1" for="departmentPerPage">Rows</label><select name="per_page" id="departmentPerPage" class="form-select"><?php foreach ([5, 10, 25, 50, 100] as $size): ?><option value="<?= $size ?>" <?= $state['per_page'] === $size ? 'selected' : '' ?>><?= $size ?></option><?php endforeach; ?><option value="all" <?= $state['per_page'] === 0 ? 'selected' : '' ?>>All</option></select></div>
        <div class="col-auto"><button type="submit" class="btn btn-primary">Apply</button> <a href="<?= e(app_url($redirect)) ?>" class="btn btn-outline-secondary">Clear</a></div>
    </div>
</form>
<section class="card shadow-sm">
    <div class="card-header bg-white"><h5 class="mb-0">Departments <span class="text-muted fw-normal" id="departmentCount">(<?= (int) $totalRows ?>)</span></h5></div>
    <div class="table-responsive"><table class="table table-hover align-middle mb-0"><thead class="table-light"><tr><th>Code</th><th>Department</th><th>Head</th><th>Positions</th><th>Employees</th><th>Status</th><th class="text-end">Actions</th></tr></thead><tbody id="departmentRows">
        <?php foreach ($departments as $department): ?>
        <tr><td><code class="fw-semibold"><?= e($department['code']) ?></code></td><td><div class="fw-semibold"><?= e($department['name']) ?></div><div class="small text-muted"><?= e(truncate((string) $department['description'], 75)) ?></div></td><td><?php if ($department['head_employee_id']): ?><a href="<?= e(app_url('/employees/profile.php?id=' . (int) $department['head_employee_id'])) ?>"><?= e($department['head_name'] ?: 'View employee') ?></a><?php else: ?>—<?php endif; ?></td><td><a href="<?= e(app_url('/organization/positions.php?department_id=' . (int) $department['id'])) ?>"><?= (int) $department['position_count'] ?> positions</a></td><td><a href="<?= e(app_url('/employees/index.php?department_id=' . (int) $department['id'])) ?>"><?= (int) $department['employee_count'] ?> employees</a></td><td><?= badge($department['is_active'] ? 'Active' : 'Inactive', $department['is_active'] ? 'success' : 'secondary') ?></td><td class="text-end text-nowrap"><button class="btn btn-outline-primary btn-sm department-edit" type="button" data-record="<?= e(json_encode($department, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)) ?>" aria-label="Edit <?= e($department['name']) ?>"><i class="bi bi-pencil"></i></button> <button class="btn btn-outline-<?= $department['is_active'] ? 'secondary' : 'success' ?> btn-sm department-toggle" type="button" data-id="<?= (int) $department['id'] ?>" data-active="<?= (int) $department['is_active'] ?>" aria-label="Toggle <?= e($department['name']) ?> status"><i class="bi bi-<?= $department['is_active'] ? 'pause' : 'play' ?>-circle"></i></button></td></tr>
        <?php endforeach; ?>
    </tbody></table></div>
    <div class="card-footer bg-white d-flex justify-content-between align-items-center gap-2"><span class="small text-muted" id="departmentPageInfo"></span><div class="btn-group btn-group-sm"><button type="button" class="btn btn-outline-secondary" id="departmentPrev">Previous</button><button type="button" class="btn btn-outline-secondary" id="departmentNext">Next</button></div></div>
</section>
<script>
(function () {
    var modalElement=document.getElementById('departmentManagementModal'), modal=bootstrap.Modal.getOrCreateInstance(modalElement);
    var form=document.getElementById('departmentForm'), rows=document.getElementById('departmentRows'), message=document.getElementById('department-message');
    var pageAlert=document.getElementById('department-result-message'), page=<?= (int) $state['page'] ?>, totalPages=<?= (int) $state['total_pages'] ?>, timer;
    var profileBase=<?= json_encode(app_url('/employees/profile.php?id=')) ?>, employeeBase=<?= json_encode(app_url('/employees/index.php?department_id=')) ?>, positionBase=<?= json_encode(app_url('/organization/positions.php?department_id=')) ?>;
    function showMessage(text,ok){message.textContent=text;message.className='alert '+(ok?'alert-success':'alert-danger');}
    function showPageMessage(text){pageAlert.textContent=text;pageAlert.className='alert alert-success';}
    function esc(v){return String(v==null?'':v).replace(/[&<>"']/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[c];});}
    function render(records){
        rows.replaceChildren();
        records.forEach(function(d){
            var active=Number(d.is_active)===1,tr=document.createElement('tr'),record=esc(JSON.stringify(d));
            tr.innerHTML='<td><code class="fw-semibold">'+esc(d.code)+'</code></td><td><div class="fw-semibold">'+esc(d.name)+'</div><div class="small text-muted">'+esc(d.description||'')+'</div></td><td>'+(d.head_employee_id?'<a href="'+profileBase+Number(d.head_employee_id)+'">'+esc(d.head_name||'View employee')+'</a>':'—')+'</td><td><a href="'+positionBase+Number(d.id)+'">'+Number(d.position_count||0)+' positions</a></td><td><a href="'+employeeBase+Number(d.id)+'">'+Number(d.employee_count||0)+' employees</a></td><td><span class="badge text-bg-'+(active?'success':'secondary')+'">'+(active?'Active':'Inactive')+'</span></td><td class="text-end text-nowrap"><button class="btn btn-outline-primary btn-sm department-edit" type="button" data-record="'+record+'" aria-label="Edit department"><i class="bi bi-pencil"></i></button> <button class="btn btn-outline-'+(active?'secondary':'success')+' btn-sm department-toggle" type="button" data-id="'+Number(d.id)+'" data-active="'+Number(d.is_active)+'" aria-label="Toggle status"><i class="bi bi-'+(active?'pause':'play')+'-circle"></i></button></td>';
            rows.appendChild(tr);
        });
        if(!records.length)rows.innerHTML='<tr><td colspan="7" class="text-center text-muted py-4">No departments match these filters.</td></tr>';
    }
    function refreshList(){
        var q=new URLSearchParams({ajax:'list',search:document.getElementById('departmentSearch').value,status:document.getElementById('departmentFilterStatus').value,per_page:document.getElementById('departmentPerPage').value,page:String(page)});
        fetch('?'+q.toString(),{headers:{'X-Requested-With':'XMLHttpRequest'}}).then(function(r){if(!r.ok)throw new Error('Department list could not be loaded.');return r.json();}).then(function(d){
            page=Number(d.state.page);totalPages=Number(d.state.total_pages);document.getElementById('departmentCount').textContent='('+d.state.total_rows+')';
            document.getElementById('departmentPageInfo').textContent=d.state.total_rows?'Page '+page+' of '+totalPages+' · '+d.state.total_rows+' departments':'No departments found';
            render(d.records);document.getElementById('departmentPrev').disabled=page<=1;document.getElementById('departmentNext').disabled=page>=totalPages;
        }).catch(function(e){pageAlert.textContent=e.message;pageAlert.className='alert alert-danger';});
    }
    function resetForm(){
        form.reset();form.querySelector('[name="id"]').value='';form.querySelector('[name="action"]').value='save';
        document.getElementById('departmentCode').value='Generated automatically';document.getElementById('departmentManagementTitle').textContent='Add Department';
        document.getElementById('departmentSaveButton').innerHTML='<i class="bi bi-plus-circle me-1"></i>Add Department';
    }
    function setRecord(d){
        form.querySelector('[name="id"]').value=d.id;form.querySelector('[name="name"]').value=d.name||'';form.querySelector('[name="head_employee_id"]').value=d.head_employee_id||'';
        form.querySelector('[name="description"]').value=d.description||'';form.querySelector('[name="is_active"]').value=Number(d.is_active)?'1':'0';
        document.getElementById('departmentCode').value=d.code||'';document.getElementById('departmentManagementTitle').textContent='Edit Department';
        document.getElementById('departmentSaveButton').innerHTML='<i class="bi bi-save me-1"></i>Save Department';modal.show();
    }
    form.addEventListener('submit', function (event) {
        event.preventDefault();
        if (form.dataset.submitting === 'true') return;
        form.dataset.submitting = 'true';
        var saveButton = document.getElementById('departmentSaveButton');
        if (saveButton) saveButton.disabled = true;
        fetch(location.pathname, {method:'POST', body:new FormData(form), headers:{'X-Requested-With':'XMLHttpRequest'}})
            .then(function (response) { return response.json().then(function (data) { if (!response.ok) throw new Error(data.message || 'Department could not be saved.'); return data; }); })
            .then(function (data) { modal.hide(); resetForm(); page=1; showPageMessage(data.message); refreshList(); })
            .catch(function (error) { showMessage(navigator.onLine ? error.message : 'Connection lost. No retry was attempted; refresh to confirm whether the save completed.', false); })
            .finally(function () { form.dataset.submitting = 'false'; if (saveButton) saveButton.disabled = false; });
    });
    document.addEventListener('click',function(event){
        var editButton=event.target.closest('.department-edit'),toggleButton=event.target.closest('.department-toggle');
        if(editButton)setRecord(JSON.parse(editButton.dataset.record));
        if (toggleButton) {
            if (!confirm((Number(toggleButton.dataset.active) ? 'Deactivate' : 'Activate') + ' this department?')) return;
            if (toggleButton.disabled) return;
            toggleButton.disabled = true;
            var body = new FormData(form);
            body.set('action', 'toggle');
            body.set('id', toggleButton.dataset.id);
            fetch(location.pathname, {method:'POST', body:body, headers:{'X-Requested-With':'XMLHttpRequest'}})
                .then(function (response) { return response.json().then(function (data) { if (!response.ok) throw new Error(data.message); return data; }); })
                .then(function (data) { showPageMessage(data.message); refreshList(); })
                .catch(function (error) { pageAlert.textContent=navigator.onLine?error.message:'Connection lost. No retry was attempted; refresh to confirm the status.';pageAlert.className='alert alert-danger'; })
                .finally(function () { toggleButton.disabled = false; });
        }
    });
    ['departmentSearch','departmentFilterStatus','departmentPerPage'].forEach(function (id) {
        var control = document.getElementById(id);
        control.addEventListener(id === 'departmentSearch' ? 'input' : 'change', function () {
            clearTimeout(timer);
            timer = setTimeout(function () { page = 1; refreshList(); }, 250);
        });
    });
    document.getElementById('departmentPrev').addEventListener('click', function () { if (page > 1) { page--; refreshList(); } });
    document.getElementById('departmentNext').addEventListener('click', function () { if (page < totalPages) { page++; refreshList(); } });
    document.querySelector('[data-bs-target="#departmentManagementModal"]').addEventListener('click', function () {
        resetForm();message.classList.add('d-none');
    });
    if(<?= $editing?'true':'false' ?>){setRecord(<?= json_encode($editing,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>);}
    refreshList();
})();
</script>
<?php render_report_auto_print(); ?>
<?php layout_footer(); ?>
