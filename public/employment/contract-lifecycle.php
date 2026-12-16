<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/components.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/../../includes/contract_documents.php';

start_session();
require_login();

$renewId = (int) query('renew', 0);
$terminateId = (int) query('terminate', 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verify_csrf()) {
    $action = post('action', '');
    try {
        if ($action === 'renew') {
            $sourceId = (int) post('contract_id', 0);
            $type = post('contract_type', 'PERMANENT');
            $start = post('start_date', '');
            $end = post('end_date', '') ?: null;
            $signedBy = trim(post('signed_by', ''));
            $notes = trim(post('notes', ''));
            if (!in_array($type, ['PERMANENT','CONTRACT','PROBATION','INTERN','CONSULTANT'], true)
                || !is_valid_date($start) || ($end && (!is_valid_date($end) || $end < $start))
                || ($type === 'CONTRACT' && !$end)) {
                throw new DomainException('Enter a valid renewal type and date range.');
            }
            $source = db_fetch_one("SELECT c.*,e.employee_number,e.contract_type AS employee_contract_type FROM contracts c JOIN employees e ON e.id=c.employee_id WHERE c.id=? AND c.status='ACTIVE'", [$sourceId]);
            if (!$source) throw new DomainException('Only an active contract can be renewed.');
            $docPath = null;
            if (isset($_FILES['document']) && $_FILES['document']['error'] === UPLOAD_ERR_OK) $docPath = save_document($_FILES['document'], 'contract_' . $source['employee_number']);
            db_transaction(function () use ($source, $type, $start, $end, $signedBy, $notes, $docPath, $sourceId): void {
                db_execute("UPDATE contracts SET status='RENEWED', renewal_date=? WHERE id=?", [today_date(), $sourceId]);
                db_insert("INSERT INTO contracts (employee_id,contract_type,start_date,end_date,status,parent_contract_id,renewal_date,document_path,signed_by,notes,created_by_user_id,approved_by_user_id) VALUES (?,?,?,?, 'ACTIVE',?,?,?,?,?,?,?)",
                    [$source['employee_id'],$type,$start,$end,$sourceId,today_date(),$docPath,$signedBy,$notes,current_user_id(),current_user_id()]);
                db_execute("UPDATE employees SET contract_type=?,contract_start_date=?,contract_end_date=?,updated_at=NOW() WHERE id=?", [$type,$start,$end,$source['employee_id']]);
                log_audit('CREATE','contract',(string)$sourceId,"Renewed contract for {$source['employee_number']}",['previous_contract_id'=>$sourceId]);
            });
            redirect_with_success('/employment/contracts.php', 'Contract renewed as a new historical record.');
        }
        if ($action === 'terminate') {
            $contractId = (int) post('contract_id', 0);
            $date = post('termination_date', today_date());
            $reason = trim(post('termination_reason', ''));
            $remarks = trim(post('termination_remarks', ''));
            if (!is_valid_date($date) || $reason === '') throw new DomainException('Enter a termination date and reason.');
            $contract = db_fetch_one("SELECT c.*,e.employee_number FROM contracts c JOIN employees e ON e.id=c.employee_id WHERE c.id=? AND c.status='ACTIVE'", [$contractId]);
            if (!$contract) throw new DomainException('Only an active contract can be terminated.');
            db_transaction(function () use ($contractId, $date, $reason, $remarks, $contract): void {
                db_execute("UPDATE contracts SET status='TERMINATED',termination_date=?,termination_reason=?,termination_remarks=?,approved_by_user_id=? WHERE id=?", [$date,$reason,$remarks,current_user_id(),$contractId]);
                log_audit('UPDATE','contract',(string)$contractId,"Terminated contract for {$contract['employee_number']}",['reason'=>$reason]);
            });
            redirect_with_success('/employment/contracts.php', 'Contract terminated; the employee employment record was preserved.');
        }
        throw new DomainException('Unknown contract lifecycle action.');
    } catch (Throwable $exception) {
        error_log('Contract lifecycle action failed: ' . $exception->getMessage());
        redirect_with_error('/employment/contract-lifecycle.php', $exception instanceof DomainException ? $exception->getMessage() : 'Contract lifecycle action failed.');
    }
}

$renewContract = $renewId ? db_fetch_one("SELECT c.*,e.employee_number,e.first_name,e.last_name FROM contracts c JOIN employees e ON e.id=c.employee_id WHERE c.id=? AND c.status='ACTIVE'", [$renewId]) : null;
$terminateContract = $terminateId ? db_fetch_one("SELECT c.*,e.employee_number,e.first_name,e.last_name FROM contracts c JOIN employees e ON e.id=c.employee_id WHERE c.id=? AND c.status='ACTIVE'", [$terminateId]) : null;
$activeContracts = db_fetch_all("SELECT c.id,c.employee_id,c.contract_type,c.start_date,c.end_date,e.employee_number,e.first_name,e.last_name FROM contracts c JOIN employees e ON e.id=c.employee_id WHERE c.status='ACTIVE' ORDER BY e.employee_number,c.start_date DESC");
$typeOptions = array_map(static fn(string $type): array => ['value'=>$type,'label'=>humanize_enum($type)], ['PERMANENT','CONTRACT','PROBATION','INTERN','CONSULTANT']);

layout_header('Contract Lifecycle', 'Renew active contracts or record contract termination without overwriting history');
breadcrumb([['label'=>'Employment','href'=>'/employment/contracts.php'],['label'=>'Contract Lifecycle']]);
page_header('Contract Lifecycle', 'Renewals create a new record. Terminations preserve the employee record.');
?>
<div class="row g-3">
    <div class="col-lg-6">
        <?php form_section('Renew Contract'); ?>
        <form method="post" enctype="multipart/form-data">
            <?= csrf_field() ?><input type="hidden" name="action" value="renew">
            <?php form_group('Existing active contract', form_select('contract_id', array_map(static fn(array $c): array => ['value'=>$c['id'],'label'=>$c['employee_number'].' — '.$c['first_name'].' '.$c['last_name'].' ('.fmt_date($c['start_date']).')','selected'=>(int)$c['id']===$renewId], $activeContracts), 'Select contract', false), true); ?>
            <div class="row g-2"><div class="col-md-6"><?php form_group('New type', form_select('contract_type', $typeOptions, 'Select type'), true); ?></div><div class="col-md-3"><?php form_group('Start', form_input('start_date', '', 'date', true), true); ?></div><div class="col-md-3"><?php form_group('End', form_input('end_date', '', 'date'), false); ?></div></div>
            <?php form_group('Approved / signed by', form_input('signed_by', current_user_name(), 'text')); ?>
            <?php form_group('New document', '<input type="file" class="form-control" name="document" accept=".pdf,.doc,.docx">'); ?>
            <?php form_group('Terms and notes', form_textarea('notes', '')); ?>
            <?= btn_submit('Create Renewal', 'primary', '', 'arrow-repeat') ?>
        </form>
        <?php card_end(); ?>
    </div>
    <div class="col-lg-6">
        <?php form_section('Terminate Contract'); ?>
        <form method="post">
            <?= csrf_field() ?><input type="hidden" name="action" value="terminate">
            <?php form_group('Existing active contract', form_select('contract_id', array_map(static fn(array $c): array => ['value'=>$c['id'],'label'=>$c['employee_number'].' — '.$c['first_name'].' '.$c['last_name'].' ('.fmt_date($c['start_date']).')','selected'=>(int)$c['id']===$terminateId], $activeContracts), 'Select contract', false), true); ?>
            <?php form_group('Termination date', form_input('termination_date', today_date(), 'date', true), true); ?>
            <?php form_group('Reason', form_input('termination_reason', '', 'text', true), true); ?>
            <?php form_group('Remarks', form_textarea('termination_remarks', '')); ?>
            <div class="alert alert-warning small">This changes only the contract status. It does not terminate the employee record.</div>
            <?= btn_submit('Terminate Contract', 'danger', '', 'x-circle') ?>
        </form>
        <?php card_end(); ?>
    </div>
</div>
<?php layout_footer(); ?>
