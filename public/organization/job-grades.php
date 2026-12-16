<?php
/**
 * Job grade register and salary band management.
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

$redirect = '/organization/job-grades.php';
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
    if ($action === 'delete') {
        $grade = db_fetch_one('SELECT id, name FROM job_grades WHERE id = ?', [$id]);
        if (!$grade) $finishError('Grade not found.');
        $positionCount = (int) db_fetch_scalar('SELECT COUNT(*) FROM positions WHERE job_grade_id = ?', [$id]);
        $employeeCount = (int) db_fetch_scalar('SELECT COUNT(*) FROM employees WHERE job_grade_id = ?', [$id]);
        if ($positionCount || $employeeCount) {
            $finishError("Grade '{$grade['name']}' is assigned to $positionCount position(s) and $employeeCount employee(s). Reassign them before deleting this grade.");
        }
        db_execute('DELETE FROM job_grades WHERE id = ?', [$id]);
        log_audit('DELETE', 'job_grade', (string) $id, "Deleted unused grade {$grade['name']}");
        $finishSuccess("Grade '{$grade['name']}' deleted.", $id);
    }

    $name = trim(post('name'));
    $level = (int) post('level');
    $minimum = parse_money(post('min_salary', '0'));
    $maximum = parse_money(post('max_salary', '0'));
    $description = trim(post('description', ''));
    $errors = [];
    if ($name === '') $errors[] = 'Grade name is required.';
    if ($level <= 0) $errors[] = 'Level must be a positive number.';
    if ($minimum < 0 || $maximum < 0) $errors[] = 'Salary band values cannot be negative.';
    if ($maximum > 0 && $minimum > $maximum) $errors[] = 'Minimum salary cannot be higher than maximum salary.';
    if (db_fetch_one('SELECT id FROM job_grades WHERE name = ? AND id != ?', [$name, $id])) {
        $errors[] = "Grade '$name' already exists.";
    }
    $duplicateLevel = db_fetch_one('SELECT id, name FROM job_grades WHERE level = ? AND id != ?', [$level, $id]);
    if ($duplicateLevel) $errors[] = "Level $level is already used by '{$duplicateLevel['name']}'.";
    if ($errors) $finishError(implode(' ', $errors));

    if ($id) {
        $existing = db_fetch_one('SELECT id FROM job_grades WHERE id = ?', [$id]);
        if (!$existing) $finishError('Grade not found.');
        db_execute(
            'UPDATE job_grades SET name = ?, level = ?, min_salary = ?, max_salary = ?, description = ? WHERE id = ?',
            [$name, $level, $minimum, $maximum, $description, $id]
        );
        log_audit('UPDATE', 'job_grade', (string) $id, "Updated grade $name (L$level, band " . money($minimum) . ' – ' . money($maximum) . ')');
        $finishSuccess("Grade '$name' updated.", $id);
    }
    db_insert(
        'INSERT INTO job_grades (name, level, min_salary, max_salary, description) VALUES (?, ?, ?, ?, ?)',
        [$name, $level, $minimum, $maximum, $description]
    );
    log_audit('CREATE', 'job_grade', null, "Created grade $name (L$level, band " . money($minimum) . ' – ' . money($maximum) . ')');
    $gradeId = (int) db_fetch_scalar('SELECT id FROM job_grades WHERE name = ?', [$name]);
    $finishSuccess("Grade '$name' created.", $gradeId);
}

$search = trim((string) query('search', ''));
$format = query('format', '');
$printScope = query('print', '');
$where = [];
$params = [];
if ($search !== '') {
    $where[] = '(g.name LIKE ? OR g.description LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like);
}
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$totalRows = (int) db_fetch_scalar("SELECT COUNT(*) FROM job_grades g$whereSql", $params);
$state = report_page_state($totalRows);
$limit = report_limit_sql($state, $format, $printScope);
$grades = db_fetch_all(
    "SELECT g.*,
            (SELECT COUNT(*) FROM positions p WHERE p.job_grade_id = g.id) AS position_count,
            (SELECT COUNT(*) FROM employees e WHERE e.job_grade_id = g.id) AS employee_count,
            (SELECT MIN(e.basic_salary) FROM employees e WHERE e.job_grade_id = g.id) AS lowest_paid,
            (SELECT MAX(e.basic_salary) FROM employees e WHERE e.job_grade_id = g.id) AS highest_paid
     FROM job_grades g$whereSql ORDER BY g.level$limit",
    $params
);
$summary = db_fetch_one(
    'SELECT COUNT(*) AS total,
            (SELECT COUNT(*) FROM positions) AS position_count,
            (SELECT COUNT(*) FROM employees WHERE job_grade_id IS NOT NULL) AS employee_count,
            (SELECT COALESCE(SUM(basic_salary), 0) FROM employees WHERE job_grade_id IS NOT NULL) AS payroll_total
     FROM job_grades'
);
$editing = $editId ? db_fetch_one('SELECT * FROM job_grades WHERE id = ?', [$editId]) : null;
if ($editId && !$editing) redirect_with_error($redirect, 'Grade not found.');

if (query('ajax', '') === 'list') {
    $respondJson(['ok' => true, 'records' => $grades, 'state' => $state]);
}

if ($format === 'csv') {
    header('Content-Type:text/csv;charset=utf-8');
    header('Content-Disposition:attachment;filename="nhl_job_grade_report_' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['Level', 'Name', 'Minimum Salary', 'Maximum Salary', 'Positions', 'Employees'], ',', '"', '\\');
    foreach ($grades as $grade) {
        fputcsv($out, [
            (int) $grade['level'], csv_safe_text($grade['name']), $grade['min_salary'], $grade['max_salary'],
            (int) $grade['position_count'], (int) $grade['employee_count'],
        ], ',', '"', '\\');
    }
    fclose($out);
    exit;
}

layout_header('Job Grades', $totalRows . ' grades');
render_report_header('Job Grade Register', array_values(report_filters_active(['search' => 'Search'])));
page_header(
    'Job Grades',
    'Manage grade levels and salary bands used to validate salary changes.',
    btn('Manage Positions', '/organization/positions.php', 'outline-secondary', 'sm', 'briefcase-fill')
);
?>
<div class="row g-3 mb-4">
    <div class="col"><?php stat_card('Job Grades', number_format((int) $summary['total']), 'list-stars', 'primary', 'Defined levels'); ?></div>
    <div class="col"><?php stat_card('Positions', number_format((int) $summary['position_count']), 'briefcase-fill', 'info', 'Assigned to grades'); ?></div>
    <div class="col"><?php stat_card('Employees', number_format((int) $summary['employee_count']), 'people-fill', 'success', 'Direct grade assignments'); ?></div>
    <div class="col"><?php stat_card('Assigned Payroll', money($summary['payroll_total']), 'cash-stack', 'warning', 'Current basic salaries'); ?></div>
</div>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3"><div class="mb-0 no-print"><?= render_report_print_buttons(report_print_href('all'), report_export_href('csv')) ?></div><button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#jobGradeManagementModal"><i class="bi bi-plus-circle me-1"></i>Add Job Grade</button></div>
<div class="alert d-none" id="jobGrade-result-message" role="status"></div>
<div class="alert alert-info py-2">Job grades in the current database do not have a status or code field. Grades with employee or position assignments cannot be deleted.</div>
<div class="modal fade" id="jobGradeManagementModal" tabindex="-1" aria-labelledby="jobGradeManagementTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content">
        <div class="modal-header"><div><h5 class="modal-title" id="jobGradeManagementTitle">Add Job Grade</h5><div class="small text-muted">Enter the grade level and salary band below.</div></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <form method="post" id="jobGradeForm" data-async-form="true"><div class="modal-body"><div class="alert d-none" id="jobGrade-message" role="alert"></div><?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id">
            <div class="row g-3">
                <div class="col-md-8"><label class="form-label" for="gradeName">Grade name <span class="text-danger">*</span></label><input class="form-control" name="name" id="gradeName" maxlength="60" required></div>
                <div class="col-md-4"><label class="form-label" for="gradeLevel">Level <span class="text-danger">*</span></label><input class="form-control" name="level" id="gradeLevel" type="number" min="1" required></div>
                <div class="col-md-6"><label class="form-label" for="gradeMinimum">Minimum salary (UGX)</label><input class="form-control" name="min_salary" id="gradeMinimum" inputmode="decimal" placeholder="e.g. 2,000,000"></div>
                <div class="col-md-6"><label class="form-label" for="gradeMaximum">Maximum salary (UGX)</label><input class="form-control" name="max_salary" id="gradeMaximum" inputmode="decimal" placeholder="e.g. 4,000,000"></div>
                <div class="col-12"><label class="form-label" for="gradeDescription">Description</label><textarea class="form-control" name="description" id="gradeDescription" rows="3"></textarea></div>
            </div>
        </div><div class="modal-footer"><button class="btn btn-outline-secondary" type="button" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" type="submit" id="gradeSaveButton"><i class="bi bi-plus-circle me-1"></i>Add Job Grade</button></div></form>
    </div></div>
</div>
<form method="get" class="card card-body shadow-sm mb-3 no-print"><div class="row g-2 align-items-end">
    <div class="col-md-6"><label class="form-label small text-muted mb-1" for="gradeSearch">Search</label><input type="search" name="search" id="gradeSearch" class="form-control" value="<?= e($search) ?>" placeholder="Name or description"></div>
    <div class="col-md-2"><label class="form-label small text-muted mb-1" for="gradePerPage">Rows</label><select name="per_page" id="gradePerPage" class="form-select"><?php foreach ([5, 10, 25, 50, 100] as $size): ?><option value="<?= $size ?>" <?= $state['per_page'] === $size ? 'selected' : '' ?>><?= $size ?></option><?php endforeach; ?><option value="all" <?= $state['per_page'] === 0 ? 'selected' : '' ?>>All</option></select></div>
    <div class="col-auto"><button type="submit" class="btn btn-primary">Apply Filters</button> <a href="<?= e(app_url($redirect)) ?>" class="btn btn-outline-secondary">Clear</a></div>
</div></form>
<section class="card shadow-sm"><div class="card-header bg-white"><h5 class="mb-0">Job Grades <span class="text-muted fw-normal" id="gradeCount">(<?= (int) $totalRows ?>)</span></h5></div>
    <div class="table-responsive"><table class="table table-hover align-middle mb-0"><thead class="table-light"><tr><th>Level</th><th>Name</th><th>Salary band</th><th>Positions</th><th>Employees</th><th class="text-end">Actions</th></tr></thead><tbody id="gradeRows">
        <?php foreach ($grades as $grade):
            $hasAssignments=(int)$grade['position_count']>0||(int)$grade['employee_count']>0;
            $lowest=$grade['lowest_paid']!==null?(float)$grade['lowest_paid']:null;$highest=$grade['highest_paid']!==null?(float)$grade['highest_paid']:null;
            $outOfBand=($lowest!==null&&$lowest<(float)$grade['min_salary'])||($highest!==null&&$highest>(float)$grade['max_salary']);
        ?><tr><td class="fw-semibold">L<?= (int)$grade['level'] ?></td><td><div class="fw-semibold"><?= e($grade['name']) ?><?php if($outOfBand): ?> <span class="ms-1"><?= badge('Out of band','warning') ?></span><?php endif; ?></div><div class="small text-muted"><?= e(truncate((string)$grade['description'],70)) ?></div></td><td class="text-muted"><?= e(money($grade['min_salary'])) ?>–<?= e(money($grade['max_salary'])) ?></td><td><?= (int)$grade['position_count'] ?></td><td><?= (int)$grade['employee_count'] ?><?php if($lowest!==null&&$highest!==null): ?><div class="small text-muted"><?= e(money($lowest)) ?>–<?= e(money($highest)) ?> salary range</div><?php endif; ?></td><td class="text-end text-nowrap"><button class="btn btn-outline-primary btn-sm grade-edit" type="button" data-record="<?= e(json_encode($grade,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)) ?>" aria-label="Edit grade"><i class="bi bi-pencil"></i></button> <button class="btn btn-outline-danger btn-sm grade-delete" type="button" data-id="<?= (int)$grade['id'] ?>" data-name="<?= e($grade['name']) ?>" <?= $hasAssignments?'disabled title="Grade is assigned"':'title="Delete unused grade"' ?>><i class="bi bi-trash"></i></button></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <div class="card-footer bg-white d-flex justify-content-between align-items-center gap-2"><span class="small text-muted" id="gradePageInfo"></span><div class="btn-group btn-group-sm"><button type="button" class="btn btn-outline-secondary" id="gradePrev">Previous</button><button type="button" class="btn btn-outline-secondary" id="gradeNext">Next</button></div></div>
</section>
<script>
(function () {
    var modalElement=document.getElementById('jobGradeManagementModal'),modal=bootstrap.Modal.getOrCreateInstance(modalElement),form=document.getElementById('jobGradeForm'),rows=document.getElementById('gradeRows'),message=document.getElementById('jobGrade-message'),pageAlert=document.getElementById('jobGrade-result-message');
    var page=<?= (int)$state['page'] ?>,totalPages=<?= (int)$state['total_pages'] ?>,timer;
    function errorMessage(text){message.textContent=text;message.className='alert alert-danger';}
    function pageMessage(text,ok){pageAlert.textContent=text;pageAlert.className='alert '+(ok?'alert-success':'alert-danger');}
    function esc(v){return String(v==null?'':v).replace(/[&<>"']/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[c];});}
    function money(v){return Number(v||0).toLocaleString(undefined,{maximumFractionDigits:0})+' UGX';}
    function render(records){
        rows.replaceChildren();
        records.forEach(function(r){
            var positions=Number(r.position_count||0),employees=Number(r.employee_count||0),assigned=positions>0||employees>0;
            var low=r.lowest_paid===null?null:Number(r.lowest_paid),high=r.highest_paid===null?null:Number(r.highest_paid),min=Number(r.min_salary||0),max=Number(r.max_salary||0);
            var outside=(low!==null&&low<min)||(high!==null&&high>max),tr=document.createElement('tr');
            tr.innerHTML='<td class="fw-semibold">L'+Number(r.level)+'</td><td><div class="fw-semibold">'+esc(r.name)+(outside?' <span class="badge text-bg-warning ms-1">Out of band</span>':'')+'</div><div class="small text-muted">'+esc(r.description||'')+'</div></td><td class="text-muted">'+money(min)+'–'+money(max)+'</td><td>'+positions+'</td><td>'+employees+(low!==null&&high!==null?'<div class="small text-muted">'+money(low)+'–'+money(high)+' salary range</div>':'')+'</td><td class="text-end text-nowrap"><button class="btn btn-outline-primary btn-sm grade-edit" type="button" data-record="'+esc(JSON.stringify(r))+'" aria-label="Edit grade"><i class="bi bi-pencil"></i></button> <button class="btn btn-outline-danger btn-sm grade-delete" type="button" data-id="'+Number(r.id)+'" data-name="'+esc(r.name)+'" '+(assigned?'disabled title="Grade is assigned"':'title="Delete unused grade"')+'><i class="bi bi-trash"></i></button></td>';
            rows.appendChild(tr);
        });
        if(!records.length)rows.innerHTML='<tr><td colspan="6" class="text-center text-muted py-4">No grades match this search.</td></tr>';
    }
    function refresh(){
        var q=new URLSearchParams({ajax:'list',search:document.getElementById('gradeSearch').value,per_page:document.getElementById('gradePerPage').value,page:String(page)});
        fetch('?'+q.toString(),{headers:{'X-Requested-With':'XMLHttpRequest'}}).then(function(r){if(!r.ok)throw new Error('Job grades could not be loaded.');return r.json();}).then(function(d){
            page=Number(d.state.page);totalPages=Number(d.state.total_pages);document.getElementById('gradeCount').textContent='('+d.state.total_rows+')';
            document.getElementById('gradePageInfo').textContent=d.state.total_rows?'Page '+page+' of '+totalPages+' · '+d.state.total_rows+' grades':'No grades found';
            render(d.records);document.getElementById('gradePrev').disabled=page<=1;document.getElementById('gradeNext').disabled=page>=totalPages;
        }).catch(function(e){pageMessage(e.message,false);});
    }
    function reset(){
        form.reset();form.querySelector('[name="id"]').value='';form.querySelector('[name="action"]').value='save';
        document.getElementById('jobGradeManagementTitle').textContent='Add Job Grade';document.getElementById('gradeSaveButton').innerHTML='<i class="bi bi-plus-circle me-1"></i>Add Job Grade';
    }
    function setRecord(r){
        form.querySelector('[name="id"]').value=r.id;form.querySelector('[name="name"]').value=r.name||'';form.querySelector('[name="level"]').value=r.level||'';
        form.querySelector('[name="min_salary"]').value=Number(r.min_salary||0).toLocaleString(undefined,{maximumFractionDigits:0});form.querySelector('[name="max_salary"]').value=Number(r.max_salary||0).toLocaleString(undefined,{maximumFractionDigits:0});form.querySelector('[name="description"]').value=r.description||'';
        document.getElementById('jobGradeManagementTitle').textContent='Edit Job Grade';document.getElementById('gradeSaveButton').innerHTML='<i class="bi bi-save me-1"></i>Save Job Grade';modal.show();
    }
    form.addEventListener('submit',function(e){
        e.preventDefault();if(form.dataset.submitting==='true')return;form.dataset.submitting='true';var saveButton=document.getElementById('gradeSaveButton');if(saveButton)saveButton.disabled=true;
        fetch(location.pathname,{method:'POST',body:new FormData(form),headers:{'X-Requested-With':'XMLHttpRequest'}})
            .then(function(r){return r.json().then(function(d){if(!r.ok)throw new Error(d.message||'Job grade could not be saved.');return d;});})
            .then(function(d){modal.hide();reset();page=1;pageMessage(d.message,true);refresh();}).catch(function(err){errorMessage(navigator.onLine?err.message:'Connection lost. No retry was attempted; refresh to confirm whether the save completed.');})
            .finally(function(){form.dataset.submitting='false';if(saveButton)saveButton.disabled=false;});
    });
    document.addEventListener('click',function(e){
        var edit=e.target.closest('.grade-edit'),del=e.target.closest('.grade-delete');
        if(edit)setRecord(JSON.parse(edit.dataset.record));
        if(del&&!del.disabled&&confirm('Delete unused grade "'+del.dataset.name+'"?')){
            var body=new FormData(form);body.set('action','delete');body.set('id',del.dataset.id);
            fetch(location.pathname,{method:'POST',body:body,headers:{'X-Requested-With':'XMLHttpRequest'}}).then(function(r){return r.json().then(function(d){if(!r.ok)throw new Error(d.message);return d;});}).then(function(d){pageMessage(d.message,true);refresh();}).catch(function(err){pageMessage(err.message,false);});
        }
    });
    document.getElementById('gradeSearch').addEventListener('input',function(){clearTimeout(timer);timer=setTimeout(function(){page=1;refresh();},250);});
    document.getElementById('gradePerPage').addEventListener('change',function(){page=1;refresh();});
    document.getElementById('gradePrev').addEventListener('click',function(){if(page>1){page--;refresh();}});
    document.getElementById('gradeNext').addEventListener('click',function(){if(page<totalPages){page++;refresh();}});
    document.querySelector('[data-bs-target="#jobGradeManagementModal"]').addEventListener('click',function(){reset();message.classList.add('d-none');});
    if(<?= $editing?'true':'false' ?>)setRecord(<?= json_encode($editing,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>);
    refresh();
})();
</script>
<?php render_report_auto_print(); ?>
<?php layout_footer(); ?>
