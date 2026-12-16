<?php
/**
 * Position register. Codes are allocated per department and remain stable unless
 * the position is moved to another department.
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

$redirect = '/organization/positions.php';
$editId = (int) query('edit', 0);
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
        $position = db_fetch_one('SELECT id, title, is_active FROM positions WHERE id = ?', [$id]);
        if (!$position) $finishError('Position not found.');
        $active = (int) !$position['is_active'];
        db_execute('UPDATE positions SET is_active = ? WHERE id = ?', [$active, $id]);
        log_audit('UPDATE', 'position', (string) $id, "Changed position {$position['title']} status");
        $finishSuccess("Position '{$position['title']}' " . ($active ? 'activated.' : 'deactivated.'), $id);
    }

    $title = trim(post('title'));
    $departmentId = (int) post('department_id');
    $gradeId = (int) post('job_grade_id', 0) ?: null;
    $description = trim(post('description', ''));
    $isActive = post('is_active', '1') === '0' ? 0 : 1;
    if ($title === '' || $departmentId < 1) $finishError('Position title and department are required.');
    $department = db_fetch_one(
        'SELECT id, name, is_active FROM departments WHERE id = ?',
        [$departmentId]
    );
    if (!$department || (!$department['is_active'] && (int) ($id ? db_fetch_scalar('SELECT department_id FROM positions WHERE id = ?', [$id]) : 0) !== $departmentId)) {
        $finishError('Select an active department.');
    }
    if ($gradeId && !db_fetch_one('SELECT id FROM job_grades WHERE id = ?', [$gradeId])) {
        $finishError('Selected job grade was not found.');
    }

    try {
        $code = db_transaction(function () use ($id, $title, $departmentId, $gradeId, $description, $isActive): string {
            if ($id) {
                $position = db_fetch_one('SELECT id, code, department_id FROM positions WHERE id = ? FOR UPDATE', [$id]);
                if (!$position) throw new DomainException('Position not found.');
                $code = (int) $position['department_id'] === $departmentId
                    ? (string) $position['code']
                    : allocate_next_position_code($departmentId);
                if ($code === '') throw new DomainException('Department not found.');
                db_execute(
                    'UPDATE positions SET title = ?, code = ?, department_id = ?, job_grade_id = ?, description = ?, is_active = ? WHERE id = ?',
                    [$title, $code, $departmentId, $gradeId, $description, $isActive, $id]
                );
                return $code;
            }
            $code = allocate_next_position_code($departmentId);
            if ($code === '') throw new DomainException('Department not found.');
            db_insert(
                'INSERT INTO positions (title, code, department_id, job_grade_id, description, is_active) VALUES (?, ?, ?, ?, ?, ?)',
                [$title, $code, $departmentId, $gradeId, $description, $isActive]
            );
            return $code;
        });
        if ($id) {
            log_audit('UPDATE', 'position', (string) $id, "Updated position $code ($title)", ['title' => $title, 'code' => $code, 'department_id' => $departmentId]);
            $finishSuccess("Position '$title' updated.", $id);
        }
        log_audit('CREATE', 'position', null, "Created position $code ($title)", ['title' => $title, 'code' => $code, 'department_id' => $departmentId]);
        $positionId = (int) db_fetch_scalar('SELECT id FROM positions WHERE code = ? AND department_id = ?', [$code, $departmentId]);
        $finishSuccess("Position '$title' created with code $code.", $positionId);
    } catch (Throwable $exception) {
        error_log('Position save failed: ' . $exception->getMessage());
        $finishError($exception instanceof DomainException ? $exception->getMessage() : 'Position could not be saved. Please try again.');
    }
}

$editing = $editId ? db_fetch_one('SELECT * FROM positions WHERE id = ?', [$editId]) : null;
if ($editId && !$editing) redirect_with_error($redirect, 'Position not found.');
$departments = db_fetch_all('SELECT id, name, code, is_active FROM departments ORDER BY name');
$grades = db_fetch_all('SELECT id, name, level FROM job_grades ORDER BY level');

$search = trim((string) query('search', ''));
$filterDepartmentId = (int) query('department_id', 0);
$filterGradeId = (int) query('job_grade_id', 0);
$status = query('status', '');
$format = query('format', '');
$printScope = query('print', '');
if (!in_array($status, ['', 'active', 'inactive'], true)) $status = '';
$where = [];
$params = [];
if ($search !== '') {
    $where[] = '(p.title LIKE ? OR p.code LIKE ? OR p.description LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like);
}
if ($filterDepartmentId > 0) {
    $where[] = 'p.department_id = ?';
    $params[] = $filterDepartmentId;
}
if ($filterGradeId > 0) {
    $where[] = 'p.job_grade_id = ?';
    $params[] = $filterGradeId;
}
if ($status !== '') {
    $where[] = 'p.is_active = ?';
    $params[] = $status === 'active' ? 1 : 0;
}
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$totalRows = (int) db_fetch_scalar("SELECT COUNT(*) FROM positions p$whereSql", $params);
$state = report_page_state($totalRows);
$limit = report_limit_sql($state, $format, $printScope);
$positions = db_fetch_all(
    "SELECT p.*, d.name AS department_name, d.code AS department_code, j.name AS grade_name,
            (SELECT COUNT(*) FROM employees e WHERE e.position_id = p.id) AS employee_count
     FROM positions p
     LEFT JOIN departments d ON d.id = p.department_id
     LEFT JOIN job_grades j ON j.id = p.job_grade_id
     $whereSql
     ORDER BY d.name, p.code$limit",
    $params
);
$summary = db_fetch_one(
    'SELECT COUNT(*) AS total, SUM(is_active = 1) AS active,
            (SELECT COUNT(*) FROM employees WHERE position_id IS NOT NULL) AS assigned_employees,
            (SELECT COUNT(DISTINCT department_id) FROM positions) AS departments
     FROM positions'
);
$nextCodes = [];
foreach ($departments as $department) {
    if ($department['is_active'] || (int) ($editing['department_id'] ?? 0) === (int) $department['id']) {
        $nextCodes[(int) $department['id']] = next_position_code((int) $department['id']);
    }
}
$initialNext = $editing
    ? (string) $editing['code']
    : (string) ($nextCodes[(int) query('department_id', 0)] ?? '');

if (query('ajax', '') === 'list') {
    $respondJson(['ok' => true, 'records' => $positions, 'state' => $state]);
}

if ($format === 'csv') {
    header('Content-Type:text/csv;charset=utf-8');
    header('Content-Disposition:attachment;filename="nhl_position_report_' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['Code', 'Title', 'Department', 'Grade', 'Employees', 'Status'], ',', '"', '\\');
    foreach ($positions as $position) {
        fputcsv($out, [
            csv_safe_text($position['code']), csv_safe_text($position['title']),
            csv_safe_text($position['department_name']), csv_safe_text($position['grade_name']),
            (int) $position['employee_count'], $position['is_active'] ? 'Active' : 'Inactive',
        ], ',', '"', '\\');
    }
    fclose($out);
    exit;
}

layout_header('Positions', $totalRows . ' positions');
render_report_header('Position Register', array_values(report_filters_active([
    'search' => 'Search', 'department_id' => 'Department', 'job_grade_id' => 'Job grade', 'status' => 'Status',
])));
page_header('Positions', 'Manage job titles, department assignments, and grade links.');
?>
<div class="row g-3 mb-4">
    <div class="col"><?php stat_card('Positions', number_format((int) $summary['total']), 'briefcase-fill', 'primary', number_format((int) $summary['active']) . ' active'); ?></div>
    <div class="col"><?php stat_card('Employees Assigned', number_format((int) $summary['assigned_employees']), 'people-fill', 'success', 'Linked to positions'); ?></div>
    <div class="col"><?php stat_card('Departments', number_format((int) $summary['departments']), 'diagram-3', 'info', 'With positions'); ?></div>
</div>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3"><div class="mb-0 no-print"><?= render_report_print_buttons(report_print_href('all'), report_export_href('csv')) ?></div><button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#positionManagementModal"><i class="bi bi-plus-circle me-1"></i>Add Position</button></div>
<div class="alert d-none" id="position-result-message" role="status"></div>
<div class="modal fade" id="positionManagementModal" tabindex="-1" aria-labelledby="positionManagementTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content">
        <div class="modal-header"><div><h5 class="modal-title" id="positionManagementTitle">Add Position</h5><div class="small text-muted">Enter the position details below.</div></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <form method="post" id="positionForm" data-async-form="true"><div class="modal-body"><div class="alert d-none" id="position-message" role="alert"></div><?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id">
            <div class="row g-3">
                <div class="col-md-6"><label class="form-label" for="positionTitle">Position title <span class="text-danger">*</span></label><input class="form-control" id="positionTitle" name="title" maxlength="150" required></div>
                <div class="col-md-6"><label class="form-label" for="positionDepartment">Department <span class="text-danger">*</span></label><select class="form-select" name="department_id" id="positionDepartment" required><option value="">Select a department</option><?php foreach ($departments as $department): ?><option value="<?= (int) $department['id'] ?>"><?= e($department['name'] . ' (' . $department['code'] . ')' . (!$department['is_active'] ? ' · Inactive' : '')) ?></option><?php endforeach; ?></select></div>
                <div class="col-md-6"><label class="form-label" for="positionCode">Position code</label><input class="form-control" id="positionCode" readonly value="<?= e($initialNext) ?>"><div class="form-text">Generated from the selected department.</div></div>
                <div class="col-md-6"><label class="form-label" for="positionGrade">Job grade</label><select class="form-select" name="job_grade_id" id="positionGrade"><option value="">No grade assigned</option><?php foreach ($grades as $grade): ?><option value="<?= (int) $grade['id'] ?>">L<?= (int) $grade['level'] ?> · <?= e($grade['name']) ?></option><?php endforeach; ?></select></div>
                <div class="col-md-8"><label class="form-label" for="positionDescription">Description</label><textarea class="form-control" name="description" id="positionDescription" rows="3"></textarea></div>
                <div class="col-md-4"><label class="form-label" for="positionStatus">Status</label><select class="form-select" name="is_active" id="positionStatus"><option value="1">Active</option><option value="0">Inactive</option></select></div>
            </div>
        </div><div class="modal-footer"><button class="btn btn-outline-secondary" type="button" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" type="submit" id="positionSaveButton"><i class="bi bi-plus-circle me-1"></i>Add Position</button></div></form>
    </div></div>
</div>
<form method="get" class="card card-body shadow-sm mb-3 no-print">
    <div class="row g-2 align-items-end">
        <div class="col-md-3"><label class="form-label small text-muted mb-1" for="positionSearch">Search</label><input type="search" name="search" id="positionSearch" class="form-control" value="<?= e($search) ?>" placeholder="Title, code or description"></div>
        <div class="col-md-3"><label class="form-label small text-muted mb-1" for="positionFilterDepartment">Department</label><select name="department_id" id="positionFilterDepartment" class="form-select"><option value="">All departments</option><?php foreach ($departments as $department): ?><option value="<?= (int) $department['id'] ?>" <?= $filterDepartmentId === (int) $department['id'] ? 'selected' : '' ?>><?= e($department['name']) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1" for="positionFilterGrade">Job grade</label><select name="job_grade_id" id="positionFilterGrade" class="form-select"><option value="">All grades</option><?php foreach ($grades as $grade): ?><option value="<?= (int) $grade['id'] ?>" <?= $filterGradeId === (int) $grade['id'] ? 'selected' : '' ?>>L<?= (int) $grade['level'] ?> · <?= e($grade['name']) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-2"><label class="form-label small text-muted mb-1" for="positionFilterStatus">Status</label><select name="status" id="positionFilterStatus" class="form-select"><option value="">All statuses</option><option value="active" <?= $status === 'active' ? 'selected' : '' ?>>Active</option><option value="inactive" <?= $status === 'inactive' ? 'selected' : '' ?>>Inactive</option></select></div>
        <div class="col-md-1"><label class="form-label small text-muted mb-1" for="positionPerPage">Rows</label><select name="per_page" id="positionPerPage" class="form-select"><?php foreach ([5, 10, 25, 50, 100] as $size): ?><option value="<?= $size ?>" <?= $state['per_page'] === $size ? 'selected' : '' ?>><?= $size ?></option><?php endforeach; ?><option value="all" <?= $state['per_page'] === 0 ? 'selected' : '' ?>>All</option></select></div>
        <div class="col-auto"><button type="submit" class="btn btn-primary">Apply</button> <a href="<?= e(app_url($redirect)) ?>" class="btn btn-outline-secondary">Clear</a></div>
    </div>
</form>
<section class="card shadow-sm">
    <div class="card-header bg-white"><h5 class="mb-0">Positions <span class="text-muted fw-normal" id="positionCount">(<?= (int) $totalRows ?>)</span></h5></div>
    <div class="table-responsive"><table class="table table-hover align-middle mb-0"><thead class="table-light"><tr><th>Code</th><th>Title</th><th>Department</th><th>Grade</th><th>Employees</th><th>Status</th><th class="text-end">Actions</th></tr></thead><tbody id="positionRows">
        <?php foreach ($positions as $position): ?><tr><td><code class="fw-semibold"><?= e($position['code']) ?></code></td><td><div class="fw-semibold"><?= e($position['title']) ?></div><div class="small text-muted"><?= e(truncate((string) $position['description'], 65)) ?></div></td><td><?= e($position['department_name'] ?: '—') ?></td><td><?= e($position['grade_name'] ?: '—') ?></td><td><a href="<?= e(app_url('/employees/index.php?position_id=' . (int) $position['id'])) ?>"><?= (int) $position['employee_count'] ?> employees</a></td><td><?= badge($position['is_active'] ? 'Active' : 'Inactive', $position['is_active'] ? 'success' : 'secondary') ?></td><td class="text-end text-nowrap"><button class="btn btn-outline-primary btn-sm position-edit" type="button" data-record="<?= e(json_encode($position, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)) ?>" aria-label="Edit position"><i class="bi bi-pencil"></i></button> <button class="btn btn-outline-<?= $position['is_active'] ? 'secondary' : 'success' ?> btn-sm position-toggle" type="button" data-id="<?= (int) $position['id'] ?>" data-active="<?= (int) $position['is_active'] ?>" aria-label="Toggle status"><i class="bi bi-<?= $position['is_active'] ? 'pause' : 'play' ?>-circle"></i></button></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <div class="card-footer bg-white d-flex justify-content-between align-items-center gap-2"><span class="small text-muted" id="positionPageInfo"></span><div class="btn-group btn-group-sm"><button type="button" class="btn btn-outline-secondary" id="positionPrev">Previous</button><button type="button" class="btn btn-outline-secondary" id="positionNext">Next</button></div></div>
</section>
<script>
(function () {
    var modalElement=document.getElementById('positionManagementModal'),modal=bootstrap.Modal.getOrCreateInstance(modalElement),form=document.getElementById('positionForm'),rows=document.getElementById('positionRows'),message=document.getElementById('position-message'),pageAlert=document.getElementById('position-result-message');
    var codes=<?= json_encode($nextCodes,JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,page=<?= (int)$state['page'] ?>,totalPages=<?= (int)$state['total_pages'] ?>,timer;
    var initialDepartment=<?= json_encode((string)query('department_id','')) ?>,employeeBase=<?= json_encode(app_url('/employees/index.php?position_id=')) ?>;
    function errorMessage(text){message.textContent=text;message.className='alert alert-danger';}
    function pageMessage(text,ok){pageAlert.textContent=text;pageAlert.className='alert '+(ok?'alert-success':'alert-danger');}
    function esc(v){return String(v==null?'':v).replace(/[&<>"']/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[c];});}
    function render(records){
        rows.replaceChildren();
        records.forEach(function(r){
            var active=Number(r.is_active)===1,tr=document.createElement('tr');
            tr.innerHTML='<td><code class="fw-semibold">'+esc(r.code)+'</code></td><td><div class="fw-semibold">'+esc(r.title)+'</div><div class="small text-muted">'+esc(r.description||'')+'</div></td><td>'+esc(r.department_name||'—')+'</td><td>'+esc(r.grade_name||'—')+'</td><td><a href="'+employeeBase+Number(r.id)+'">'+Number(r.employee_count||0)+' employees</a></td><td><span class="badge text-bg-'+(active?'success':'secondary')+'">'+(active?'Active':'Inactive')+'</span></td><td class="text-end text-nowrap"><button class="btn btn-outline-primary btn-sm position-edit" type="button" data-record="'+esc(JSON.stringify(r))+'" aria-label="Edit position"><i class="bi bi-pencil"></i></button> <button class="btn btn-outline-'+(active?'secondary':'success')+' btn-sm position-toggle" type="button" data-id="'+Number(r.id)+'" data-active="'+Number(r.is_active)+'" aria-label="Toggle status"><i class="bi bi-'+(active?'pause':'play')+'-circle"></i></button></td>';
            rows.appendChild(tr);
        });
        if(!records.length)rows.innerHTML='<tr><td colspan="7" class="text-center text-muted py-4">No positions match these filters.</td></tr>';
    }
    function refresh(){
        var q=new URLSearchParams({ajax:'list',search:document.getElementById('positionSearch').value,department_id:document.getElementById('positionFilterDepartment').value,job_grade_id:document.getElementById('positionFilterGrade').value,status:document.getElementById('positionFilterStatus').value,per_page:document.getElementById('positionPerPage').value,page:String(page)});
        fetch('?'+q.toString(),{headers:{'X-Requested-With':'XMLHttpRequest'}}).then(function(r){if(!r.ok)throw new Error('Positions could not be loaded.');return r.json();}).then(function(d){
            page=Number(d.state.page);totalPages=Number(d.state.total_pages);document.getElementById('positionCount').textContent='('+d.state.total_rows+')';
            document.getElementById('positionPageInfo').textContent=d.state.total_rows?'Page '+page+' of '+totalPages+' · '+d.state.total_rows+' positions':'No positions found';
            render(d.records);document.getElementById('positionPrev').disabled=page<=1;document.getElementById('positionNext').disabled=page>=totalPages;
        }).catch(function(e){pageMessage(e.message,false);});
    }
    function reset(){
        form.reset();form.querySelector('[name="id"]').value='';form.querySelector('[name="action"]').value='save';
        form.elements.department_id.value=initialDepartment||'';document.getElementById('positionCode').value=codes[initialDepartment]||'';
        document.getElementById('positionManagementTitle').textContent='Add Position';document.getElementById('positionSaveButton').innerHTML='<i class="bi bi-plus-circle me-1"></i>Add Position';
    }
    function setRecord(r){
        form.querySelector('[name="id"]').value=r.id;form.querySelector('[name="title"]').value=r.title||'';form.querySelector('[name="department_id"]').value=r.department_id;
        form.querySelector('[name="job_grade_id"]').value=r.job_grade_id||'';form.querySelector('[name="description"]').value=r.description||'';form.querySelector('[name="is_active"]').value=Number(r.is_active)?'1':'0';
        document.getElementById('positionCode').value=r.code||'';document.getElementById('positionManagementTitle').textContent='Edit Position';
        document.getElementById('positionSaveButton').innerHTML='<i class="bi bi-save me-1"></i>Save Position';modal.show();
    }
    document.getElementById('positionDepartment').addEventListener('change',function(){document.getElementById('positionCode').value=codes[this.value]||'';});
    form.addEventListener('submit',function(e){
        e.preventDefault();if(form.dataset.submitting==='true')return;form.dataset.submitting='true';var saveButton=document.getElementById('positionSaveButton');if(saveButton)saveButton.disabled=true;
        fetch(location.pathname,{method:'POST',body:new FormData(form),headers:{'X-Requested-With':'XMLHttpRequest'}})
            .then(function(r){return r.json().then(function(d){if(!r.ok)throw new Error(d.message||'Position could not be saved.');return d;});})
            .then(function(d){modal.hide();reset();page=1;pageMessage(d.message,true);refresh();}).catch(function(err){errorMessage(navigator.onLine?err.message:'Connection lost. No retry was attempted; refresh to confirm whether the save completed.');})
            .finally(function(){form.dataset.submitting='false';if(saveButton)saveButton.disabled=false;});
    });
    document.addEventListener('click',function(e){
        var edit=e.target.closest('.position-edit'),toggle=e.target.closest('.position-toggle');
        if(edit)setRecord(JSON.parse(edit.dataset.record));
        if(toggle&&confirm((Number(toggle.dataset.active)?'Deactivate':'Activate')+' this position?')){
            if(toggle.disabled)return;toggle.disabled=true;
            var body=new FormData(form);body.set('action','toggle');body.set('id',toggle.dataset.id);
            fetch(location.pathname,{method:'POST',body:body,headers:{'X-Requested-With':'XMLHttpRequest'}}).then(function(r){return r.json().then(function(d){if(!r.ok)throw new Error(d.message);return d;});}).then(function(d){pageMessage(d.message,true);refresh();}).catch(function(err){pageMessage(navigator.onLine?err.message:'Connection lost. No retry was attempted; refresh to confirm the status.',false);}).finally(function(){toggle.disabled=false;});
        }
    });
    ['positionSearch','positionFilterDepartment','positionFilterGrade','positionFilterStatus','positionPerPage'].forEach(function(id){var x=document.getElementById(id);x.addEventListener(id==='positionSearch'?'input':'change',function(){clearTimeout(timer);timer=setTimeout(function(){page=1;refresh();},250);});});
    document.getElementById('positionPrev').addEventListener('click',function(){if(page>1){page--;refresh();}});
    document.getElementById('positionNext').addEventListener('click',function(){if(page<totalPages){page++;refresh();}});
    document.querySelector('[data-bs-target="#positionManagementModal"]').addEventListener('click',function(){reset();message.classList.add('d-none');});
    if(<?= $editing?'true':'false' ?>){setRecord(<?= json_encode($editing,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>);}
    refresh();
})();
</script>
<?php render_report_auto_print(); ?>
<?php layout_footer(); ?>
