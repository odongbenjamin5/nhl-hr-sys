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
$assignmentId = (int) query('id', 0);
$back = '/training/review.php?id=' . $assignmentId;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) redirect_with_error($back, 'Invalid session token.');
    $action = post('action', '');
    try {
        db_transaction(function () use ($action, $assignmentId): void {
            $assignment = db_fetch_one(
                'SELECT eta.*, e.employee_number, e.first_name, e.last_name, e.employment_status,
                        tp.title AS programme, tp.category AS programme_category,
                        COALESCE(eta.training_category_snapshot, tp.category) AS training_category
                 FROM employee_training_assignments eta
                 JOIN employees e ON e.id = eta.employee_id
                 JOIN training_programmes tp ON tp.id = eta.training_programme_id
                 WHERE eta.id = ? FOR UPDATE',
                [$assignmentId]
            );
            if (!$assignment) throw new DomainException('Training participant not found.');

            if ($action === 'save_outcome') {
                if ($assignment['review_status'] === 'APPROVED') {
                    throw new DomainException('An approved outcome is finalized. An HR Administrator must return it for review before changes.');
                }
                $outcome = post('training_outcome', '');
                $outcomes = ['SUCCESSFUL_COMPLETION', 'DISTINCTION', 'NEEDS_IMPROVEMENT', 'UNSUCCESSFUL', 'DID_NOT_COMPLETE'];
                if (!in_array($outcome, $outcomes, true)) throw new DomainException('Select a valid training outcome.');
                $participation = post('participation_status', '');
                $participationStatuses = ['REGISTERED', 'ATTENDED', 'COMPLETED', 'NOT_COMPLETED', 'ABSENT'];
                if (!in_array($participation, $participationStatuses, true)
                    || !in_array($participation, ['COMPLETED', 'NOT_COMPLETED', 'ABSENT'], true)) {
                    throw new DomainException('Record attendance/completion before submitting a training outcome.');
                }
                if ($outcome === 'DID_NOT_COMPLETE' && !in_array($participation, ['NOT_COMPLETED', 'ABSENT'], true)) {
                    throw new DomainException('A “Did not complete” outcome requires an incomplete or absent participation status.');
                }
                if ($outcome !== 'DID_NOT_COMPLETE' && $participation !== 'COMPLETED') {
                    throw new DomainException('A completed training outcome requires Completed participation status.');
                }
                $scoreInput = trim((string) post('performance_score', ''));
                $score = null;
                if ($scoreInput !== '') {
                    if (!is_numeric($scoreInput) || !is_finite((float) $scoreInput)
                        || (float) $scoreInput < 0 || (float) $scoreInput > 100) {
                        throw new DomainException('Performance score must be between 0 and 100.');
                    }
                    $score = (float) $scoreInput;
                }
                $previous = $assignment['review_status'];
                $remarks = trim((string) post('management_remarks', ''));
                $strengths = trim((string) post('strengths', ''));
                $improvement = trim((string) post('improvement_areas', ''));
                $followUp = trim((string) post('follow_up_action', ''));
                $assessment = trim((string) post('assessment_result', ''));
                $feedback = trim((string) post('feedback', ''));
                db_execute(
                    "UPDATE employee_training_assignments
                     SET participation_status = ?, assessment_result = ?, training_outcome = ?,
                         performance_score = ?, feedback = ?, management_remarks = ?, strengths = ?,
                         improvement_areas = ?, follow_up_action = ?, review_status = 'PENDING',
                         reviewed_by_user_id = NULL, reviewed_at = NULL
                     WHERE id = ?",
                    [
                        $participation, $assessment ?: null, $outcome, $score, $feedback ?: null,
                        $remarks ?: null, $strengths ?: null, $improvement ?: null, $followUp ?: null,
                        $assignmentId,
                    ]
                );
                hr_training_record_history(
                    $assignmentId,
                    'OUTCOME_SUBMITTED',
                    $previous,
                    'PENDING',
                    json_encode([
                        'outcome' => $outcome,
                        'score' => $score,
                        'participation_status' => $participation,
                        'assessment_result' => $assessment,
                        'remarks' => $remarks,
                        'strengths' => $strengths,
                        'improvement_areas' => $improvement,
                        'follow_up_action' => $followUp,
                    ], JSON_THROW_ON_ERROR)
                );
                log_audit('UPDATE', 'training_assignment', (string) $assignmentId, 'Submitted training outcome for review');
            } elseif ($action === 'review_outcome') {
                require_admin();
                $newStatus = post('decision', '');
                $allowed = ['APPROVED', 'REJECTED', 'RETURNED'];
                if (!in_array($newStatus, $allowed, true)) throw new DomainException('Choose a valid review decision.');
                if ($newStatus !== 'RETURNED' && empty($assignment['training_outcome'])) {
                    throw new DomainException('Submit an outcome before approving or rejecting it.');
                }
                if ($newStatus === 'APPROVED'
                    && (empty($assignment['training_outcome']) || $assignment['review_status'] === 'APPROVED')) {
                    throw new DomainException('Only a submitted outcome can be approved.');
                }
                if ($newStatus !== 'RETURNED' && !in_array($assignment['review_status'], ['PENDING', 'RETURNED'], true)) {
                    throw new DomainException('This outcome is already finalized. Return it for review before making another decision.');
                }
                $comments = trim((string) post('review_comments', ''));
                db_execute(
                    'UPDATE employee_training_assignments
                     SET review_status = ?, reviewed_by_user_id = ?, reviewed_at = NOW()
                     WHERE id = ?',
                    [$newStatus, current_user_id(), $assignmentId]
                );
                hr_training_record_history(
                    $assignmentId,
                    'OUTCOME_' . $newStatus,
                    $assignment['review_status'],
                    $newStatus,
                    $comments ?: null
                );
                log_audit('REVIEW', 'training_assignment', (string) $assignmentId, "Training outcome marked $newStatus");
            } elseif ($action === 'request_confirmation') {
                if ($assignment['training_category'] !== 'Probation Training'
                    || $assignment['employment_status'] !== 'PROBATION'
                    || $assignment['participation_status'] !== 'COMPLETED'
                    || !in_array($assignment['training_outcome'], ['SUCCESSFUL_COMPLETION', 'DISTINCTION'], true)
                    || $assignment['review_status'] !== 'APPROVED') {
                    throw new DomainException('Only a currently probationary employee with an approved successful probation-training outcome may be recommended for confirmation.');
                }
                $effectiveDate = trim((string) post('effective_date', ''));
                if (!is_valid_date($effectiveDate) || $effectiveDate < today_date()) {
                    throw new DomainException('Choose a valid confirmation effective date that is today or later.');
                }
                db_fetch_one('SELECT id FROM employees WHERE id = ? FOR UPDATE', [(int) $assignment['employee_id']]);
                $existing = db_fetch_one(
                    'SELECT id, status FROM probation_confirmations WHERE assignment_id = ? FOR UPDATE',
                    [$assignmentId]
                );
                if ($existing && $existing['status'] !== 'RETURNED') {
                    throw new DomainException('A confirmation decision already exists for this training participant.');
                }
                $otherConfirmation = db_fetch_one(
                    "SELECT pc.id, pc.status FROM probation_confirmations pc
                     JOIN employee_training_assignments eta ON eta.id = pc.assignment_id
                     WHERE eta.employee_id = ? AND pc.assignment_id <> ?
                       AND pc.status IN ('PENDING','APPROVED','RETURNED')
                     LIMIT 1 FOR UPDATE",
                    [(int) $assignment['employee_id'], $assignmentId]
                );
                if ($otherConfirmation) {
                    throw new DomainException('This employee already has another unresolved probation confirmation request.');
                }
                $requestRemarks = trim((string) post('request_remarks', ''));
                if ($existing) {
                    db_execute(
                        "UPDATE probation_confirmations
                         SET status = 'PENDING', effective_date = ?, request_remarks = ?,
                             decision_remarks = NULL, requested_by_user_id = ?,
                             reviewed_by_user_id = NULL, reviewed_at = NULL,
                             applied_at = NULL, application_message = NULL
                         WHERE id = ?",
                        [$effectiveDate, $requestRemarks ?: null, current_user_id(), (int) $existing['id']]
                    );
                } else {
                    db_insert(
                        "INSERT INTO probation_confirmations
                         (assignment_id, status, effective_date, request_remarks, requested_by_user_id)
                         VALUES (?, 'PENDING', ?, ?, ?)",
                        [$assignmentId, $effectiveDate, $requestRemarks ?: null, current_user_id()]
                    );
                }
                hr_training_record_history(
                    $assignmentId,
                    'CONFIRMATION_REQUESTED',
                    $existing['status'] ?? null,
                    'PENDING',
                    json_encode(['effective_date' => $effectiveDate, 'remarks' => $requestRemarks], JSON_THROW_ON_ERROR)
                );
                log_audit('CREATE', 'probation_confirmation', (string) $assignmentId, 'Requested permanent confirmation review');
            } elseif ($action === 'decide_confirmation') {
                require_admin();
                $confirmationId = (int) post('confirmation_id', 0);
                $confirmation = db_fetch_one(
                    'SELECT id, status, effective_date, applied_at
                     FROM probation_confirmations WHERE id = ? AND assignment_id = ? FOR UPDATE',
                    [$confirmationId, $assignmentId]
                );
                if (!$confirmation) throw new DomainException('Probation confirmation request not found.');
                if ($confirmation['applied_at'] !== null) {
                    throw new DomainException('An effective probation confirmation cannot be changed.');
                }
                $newStatus = post('decision', '');
                if (!in_array($newStatus, ['APPROVED', 'REJECTED', 'RETURNED'], true)) {
                    throw new DomainException('Choose a valid confirmation decision.');
                }
                if ($newStatus === 'RETURNED') {
                    if (!in_array($confirmation['status'], ['PENDING', 'REJECTED', 'APPROVED'], true)) {
                        throw new DomainException('This confirmation request cannot be returned in its current state.');
                    }
                } elseif (!in_array($confirmation['status'], ['PENDING', 'RETURNED'], true)) {
                    throw new DomainException('Return this confirmation for review before changing the decision.');
                }
                $comments = trim((string) post('decision_remarks', ''));
                if ($newStatus !== 'APPROVED' && $comments === '') {
                    throw new DomainException('Add remarks for a rejected or returned confirmation.');
                }
                $effectiveDate = trim((string) post('effective_date', $confirmation['effective_date']));
                if ($newStatus === 'APPROVED') {
                    if ($assignment['training_category'] !== 'Probation Training'
                        || $assignment['employment_status'] !== 'PROBATION'
                        || $assignment['participation_status'] !== 'COMPLETED'
                        || !in_array($assignment['training_outcome'], ['SUCCESSFUL_COMPLETION', 'DISTINCTION'], true)
                        || $assignment['review_status'] !== 'APPROVED') {
                        throw new DomainException('The employee must still be on Probation with an approved successful probation-training outcome.');
                    }
                    if (!is_valid_date($effectiveDate) || $effectiveDate < today_date()) {
                        throw new DomainException('Choose a valid confirmation effective date that is today or later.');
                    }
                }
                db_execute(
                    'UPDATE probation_confirmations
                     SET status = ?, effective_date = ?, reviewed_by_user_id = ?, reviewed_at = NOW(),
                         decision_remarks = ?
                     WHERE id = ?',
                    [$newStatus, $effectiveDate, current_user_id(), $comments ?: null, $confirmationId]
                );
                hr_training_record_history(
                    $assignmentId,
                    'CONFIRMATION_' . $newStatus,
                    $confirmation['status'],
                    $newStatus,
                    json_encode([
                        'confirmation_id' => $confirmationId,
                        'effective_date' => $effectiveDate,
                        'remarks' => $comments,
                    ], JSON_THROW_ON_ERROR)
                );
                log_audit('REVIEW', 'probation_confirmation', (string) $confirmationId, "Probation confirmation marked $newStatus");
            } elseif ($action === 'request_award') {
                if ($assignment['review_status'] !== 'APPROVED') {
                    throw new DomainException('An outcome must be approved before requesting an award.');
                }
                $awardType = trim((string) post('award_type', ''));
                $customType = trim((string) post('custom_award_type', ''));
                $allowedAwards = [
                    'Certificate of completion',
                    'Certificate of excellence',
                    'Outstanding performance recognition',
                    'Special achievement award',
                    'Other',
                ];
                if (!in_array($awardType, $allowedAwards, true)) throw new DomainException('Select a valid award type.');
                if ($awardType === 'Other') $awardType = $customType;
                if ($awardType === '' || strlen($awardType) > 120) throw new DomainException('Enter an award name of 120 characters or fewer.');
                $reason = trim((string) post('award_reason', ''));
                $awardDate = trim((string) post('award_date', ''));
                if ($reason === '' || !is_valid_date($awardDate)) {
                    throw new DomainException('Enter an award reason and a valid award date.');
                }
                $amountInput = trim((string) post('monetary_amount', ''));
                $amount = null;
                if ($amountInput !== '') {
                    $amount = parse_money($amountInput);
                    if (!is_finite($amount) || $amount <= 0) {
                        throw new DomainException('Monetary award amount must be a positive valid amount.');
                    }
                }
                $awardId = db_insert(
                    "INSERT INTO training_awards
                     (assignment_id, award_type, description, reason, monetary_amount,
                      award_date, status, requested_by_user_id)
                     VALUES (?, ?, ?, ?, ?, ?, 'PENDING', ?)",
                    [
                        $assignmentId,
                        $awardType,
                        trim((string) post('award_description', '')) ?: null,
                        $reason,
                        $amount,
                        $awardDate,
                        current_user_id(),
                    ]
                );
                hr_training_record_history(
                    $assignmentId,
                    'AWARD_REQUESTED',
                    null,
                    'PENDING',
                    json_encode(['award_id' => $awardId, 'type' => $awardType, 'amount' => $amount], JSON_THROW_ON_ERROR)
                );
                log_audit('CREATE', 'training_award', (string) $awardId, 'Requested training recognition');
            } elseif ($action === 'decide_award') {
                require_admin();
                $awardId = (int) post('award_id', 0);
                $award = db_fetch_one(
                    'SELECT id, status, award_type, monetary_amount FROM training_awards
                     WHERE id = ? AND assignment_id = ? FOR UPDATE',
                    [$awardId, $assignmentId]
                );
                if (!$award) throw new DomainException('Training award request not found.');
                $newStatus = post('decision', '');
                if (!in_array($newStatus, ['APPROVED', 'REJECTED', 'RETURNED'], true)) {
                    throw new DomainException('Choose a valid award decision.');
                }
                if ($newStatus === 'APPROVED' && $assignment['review_status'] !== 'APPROVED') {
                    throw new DomainException('The training outcome must remain approved before the award can be approved.');
                }
                if ($newStatus !== 'RETURNED' && !in_array($award['status'], ['PENDING', 'RETURNED'], true)) {
                    throw new DomainException('This award decision is finalized. Return it for review before another decision.');
                }
                $comments = trim((string) post('review_comments', ''));
                db_execute(
                    'UPDATE training_awards SET status = ?, reviewed_by_user_id = ?, reviewed_at = NOW()
                     WHERE id = ?',
                    [$newStatus, current_user_id(), $awardId]
                );
                hr_training_record_history(
                    $assignmentId,
                    'AWARD_' . $newStatus,
                    $award['status'],
                    $newStatus,
                    json_encode([
                        'award_id' => $awardId,
                        'award_type' => $award['award_type'],
                        'monetary_amount' => $award['monetary_amount'],
                        'comments' => $comments,
                    ], JSON_THROW_ON_ERROR)
                );
                log_audit('REVIEW', 'training_award', (string) $awardId, "Training award marked $newStatus");
            } elseif ($action === 'upload_certificate') {
                $path = hr_upload_file('certificate', 'training', ['pdf', 'jpg', 'jpeg', 'png']);
                if (!$path) throw new DomainException('Choose a certificate file.');
                db_execute('UPDATE employee_training_assignments SET certificate_path = ? WHERE id = ?', [$path, $assignmentId]);
                hr_training_record_history($assignmentId, 'CERTIFICATE_ISSUED', null, null, $path);
                log_audit('UPDATE', 'training_assignment', (string) $assignmentId, 'Uploaded participant certificate');
            } else {
                throw new DomainException('Unknown training review action.');
            }
        });
        if ($action === 'decide_confirmation' && post('decision', '') === 'APPROVED') {
            hr_apply_due_probation_confirmations();
        }
        redirect_with_success($back, 'Training participant record updated.');
    } catch (Throwable $exception) {
        error_log('Training review action failed: ' . $exception->getMessage());
        redirect_with_error(
            $back,
            $exception instanceof DomainException ? $exception->getMessage() : 'Training participant record could not be updated.'
        );
    }
}

$participant = db_fetch_one(
    'SELECT eta.*, e.employee_number, e.first_name, e.last_name, e.employment_status,
            e.contract_type, tp.title AS programme, tp.category AS programme_category,
            COALESCE(eta.training_category_snapshot, tp.category) AS training_category,
            tp.start_date, tp.end_date, tp.id AS programme_id, d.name AS current_department,
            p.title AS current_position
     FROM employee_training_assignments eta
     JOIN employees e ON e.id = eta.employee_id
     JOIN training_programmes tp ON tp.id = eta.training_programme_id
     LEFT JOIN departments d ON d.id = e.department_id
     LEFT JOIN positions p ON p.id = e.position_id
     WHERE eta.id = ?',
    [$assignmentId]
);
if (!$participant) redirect_with_error('/training/index.php', 'Training participant not found.');

$confirmation = db_fetch_one(
    'SELECT pc.*, requester.name AS requested_by_name, reviewer.name AS reviewed_by_name
     FROM probation_confirmations pc
     JOIN users requester ON requester.id = pc.requested_by_user_id
     LEFT JOIN users reviewer ON reviewer.id = pc.reviewed_by_user_id
     WHERE pc.assignment_id = ?',
    [$assignmentId]
);
$confirmationEligible = $participant['training_category'] === 'Probation Training'
    && $participant['employment_status'] === 'PROBATION'
    && $participant['participation_status'] === 'COMPLETED'
    && in_array($participant['training_outcome'], ['SUCCESSFUL_COMPLETION', 'DISTINCTION'], true)
    && $participant['review_status'] === 'APPROVED';
$canRequestConfirmation = $confirmationEligible
    && (!$confirmation || $confirmation['status'] === 'RETURNED');
$awards = db_fetch_all(
    'SELECT ta.*, requester.name AS requested_by, reviewer.name AS reviewed_by
     FROM training_awards ta
     JOIN users requester ON requester.id = ta.requested_by_user_id
     LEFT JOIN users reviewer ON reviewer.id = ta.reviewed_by_user_id
     WHERE ta.assignment_id = ? ORDER BY ta.created_at DESC, ta.id DESC',
    [$assignmentId]
);
$history = db_fetch_all(
    'SELECT h.*, u.name AS changed_by
     FROM training_review_history h
     LEFT JOIN users u ON u.id = h.changed_by_user_id
     WHERE h.assignment_id = ? ORDER BY h.created_at DESC, h.id DESC',
    [$assignmentId]
);
$canEditOutcome = !in_array($participant['review_status'], ['APPROVED', 'REJECTED'], true);
$outcomes = [
    'SUCCESSFUL_COMPLETION' => 'Successfully completed',
    'DISTINCTION' => 'Successfully completed with distinction',
    'NEEDS_IMPROVEMENT' => 'Completed but requires improvement',
    'UNSUCCESSFUL' => 'Unsuccessful',
    'DID_NOT_COMPLETE' => 'Did not complete',
];

layout_header('Training Outcome Review', $participant['programme']);
breadcrumb([
    ['label' => 'Training', 'href' => '/training/index.php'],
    ['label' => $participant['programme'], 'href' => '/training/view.php?id=' . (int) $participant['programme_id']],
    ['label' => 'Participant Review'],
]);
page_header('Participant Outcome Review', 'Record and review training results for this employee.',
    btn('Back to Training', '/training/index.php#training-assignments', 'outline-secondary', 'sm', 'arrow-left'));
?>
<div class="row g-3">
    <div class="col-lg-5">
        <?php card_start('Participant'); ?>
        <?php detail_list([
            ['label' => 'Employee', 'value' => $participant['first_name'] . ' ' . $participant['last_name']],
            ['label' => 'Employee Number', 'value' => $participant['employee_number']],
            ['label' => 'Programme', 'value' => $participant['programme']],
            ['label' => 'Training Category', 'value' => $participant['training_category'] ?: 'Historical category not recorded'],
            ['label' => 'Assignment Date', 'value' => fmt_date($participant['created_at'])],
            ['label' => 'Training Dates', 'value' => fmt_date($participant['start_date']) . ' – ' . fmt_date($participant['end_date'])],
            ['label' => 'Department at Assignment', 'value' => $participant['department_name_snapshot'] ?: 'Not recorded for this historical assignment'],
            ['label' => 'Position at Assignment', 'value' => $participant['position_title_snapshot'] ?: 'Not recorded for this historical assignment'],
            ['label' => 'Employment Status at Assignment', 'value' => $participant['employment_status_snapshot'] ? humanize_enum($participant['employment_status_snapshot']) : 'Not recorded'],
            ['label' => 'Review Status', 'html' => badge(humanize_enum($participant['review_status']), $participant['review_status'] === 'APPROVED' ? 'success' : 'warning')],
        ]); ?>
        <?php card_end(); ?>
    </div>
    <div class="col-lg-7">
        <?php card_start('Training Outcome'); ?>
        <?php if (!$canEditOutcome): ?>
            <div class="alert alert-success">This outcome is finalized. An HR Administrator can return it for review before it is changed.</div>
            <?php detail_list([
                ['label' => 'Participation', 'value' => humanize_enum($participant['participation_status'])],
                ['label' => 'Outcome', 'value' => humanize_enum($participant['training_outcome'] ?: '')],
                ['label' => 'Score', 'value' => $participant['performance_score'] === null ? '—' : number_format((float) $participant['performance_score'], 2)],
                ['label' => 'Assessment Result', 'value' => $participant['assessment_result'] ?: '—'],
            ]); ?>
            <?php if (is_admin()): ?>
                <form method="post" class="mt-3">
                    <?= csrf_field() ?><input type="hidden" name="action" value="review_outcome">
                    <input type="hidden" name="decision" value="RETURNED">
                    <label class="form-label" for="return-outcome-comments">Reason for returning</label>
                    <textarea id="return-outcome-comments" name="review_comments" class="form-control mb-2" required></textarea>
                    <button class="btn btn-warning">Return for Review</button>
                </form>
            <?php endif; ?>
        <?php else: ?>
            <form method="post">
                <?= csrf_field() ?><input type="hidden" name="action" value="save_outcome">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label" for="participation-status">Participation / completion</label>
                        <select id="participation-status" name="participation_status" class="form-select" required>
                            <?php foreach (['REGISTERED', 'ATTENDED', 'COMPLETED', 'NOT_COMPLETED', 'ABSENT'] as $status): ?>
                                <option value="<?= e($status) ?>" <?= $participant['participation_status'] === $status ? 'selected' : '' ?>><?= e(humanize_enum($status)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="training-outcome">Outcome</label>
                        <select id="training-outcome" name="training_outcome" class="form-select" required>
                            <option value="">Select outcome</option>
                            <?php foreach ($outcomes as $value => $label): ?>
                                <option value="<?= e($value) ?>" <?= $participant['training_outcome'] === $value ? 'selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="performance-score">Performance score (0–100)</label>
                        <input id="performance-score" type="number" name="performance_score" class="form-control"
                               min="0" max="100" step="0.01" value="<?= e($participant['performance_score'] ?? '') ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="assessment-result">Assessment result</label>
                        <input id="assessment-result" name="assessment_result" class="form-control"
                               value="<?= e($participant['assessment_result'] ?? '') ?>">
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="management-remarks">Management remarks</label>
                        <textarea id="management-remarks" name="management_remarks" class="form-control" rows="2"><?= e($participant['management_remarks'] ?? '') ?></textarea>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="strengths">Strengths demonstrated</label>
                        <textarea id="strengths" name="strengths" class="form-control" rows="2"><?= e($participant['strengths'] ?? '') ?></textarea>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="improvement-areas">Areas requiring improvement</label>
                        <textarea id="improvement-areas" name="improvement_areas" class="form-control" rows="2"><?= e($participant['improvement_areas'] ?? '') ?></textarea>
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="follow-up-action">Recommended follow-up action</label>
                        <textarea id="follow-up-action" name="follow_up_action" class="form-control" rows="2"><?= e($participant['follow_up_action'] ?? '') ?></textarea>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="feedback">Participant feedback</label>
                        <textarea id="feedback" name="feedback" class="form-control" rows="2"><?= e($participant['feedback'] ?? '') ?></textarea>
                    </div>
                    <div class="col-12"><button class="btn btn-primary">Submit Outcome for Management Review</button></div>
                </div>
            </form>
            <?php if (is_admin() && $participant['training_outcome']): ?>
                <hr>
                <form method="post">
                    <?= csrf_field() ?><input type="hidden" name="action" value="review_outcome">
                    <label class="form-label" for="review-comments">Management decision comments</label>
                    <textarea id="review-comments" name="review_comments" class="form-control mb-2"></textarea>
                    <button name="decision" value="APPROVED" class="btn btn-success">Approve Outcome</button>
                    <button name="decision" value="REJECTED" class="btn btn-outline-danger">Reject Outcome</button>
                    <button name="decision" value="RETURNED" class="btn btn-outline-warning">Return for Review</button>
                </form>
            <?php endif; ?>
        <?php endif; ?>
        <?php card_end(); ?>
    </div>

    <div class="col-12">
        <?php if ($participant['training_category'] === 'Probation Training' || $confirmation): ?>
            <?php card_start('Probation Confirmation'); ?>
            <p class="text-muted">
                Successful training does not change employment automatically. Permanent confirmation requires a separate authorized decision.
            </p>
            <?php if ($confirmation): ?>
                <?php detail_list([
                    ['label' => 'Decision status', 'html' => badge(humanize_enum($confirmation['status']), $confirmation['status'] === 'APPROVED' ? 'success' : 'warning')],
                    ['label' => 'Effective date', 'value' => fmt_date($confirmation['effective_date'])],
                    ['label' => 'Requested by', 'value' => $confirmation['requested_by_name']],
                    ['label' => 'Decision by', 'value' => $confirmation['reviewed_by_name'] ?: 'Awaiting decision'],
                    ['label' => 'Decision date', 'value' => fmt_date($confirmation['reviewed_at'], true)],
                    ['label' => 'Request remarks', 'value' => $confirmation['request_remarks'] ?: '—'],
                    ['label' => 'Decision remarks', 'value' => $confirmation['decision_remarks'] ?: '—'],
                    ['label' => 'Application result', 'value' => $confirmation['application_message'] ?: ($confirmation['applied_at'] ? 'Permanent confirmation applied' : 'Not yet effective')],
                ]); ?>
            <?php endif; ?>
            <?php if ($canRequestConfirmation): ?>
                <form method="post" class="row g-3">
                    <?= csrf_field() ?><input type="hidden" name="action" value="request_confirmation">
                    <div class="col-md-4">
                        <label class="form-label" for="confirmation-effective-date">Proposed effective date</label>
                        <input id="confirmation-effective-date" type="date" name="effective_date" class="form-control"
                               min="<?= e(today_date()) ?>" value="<?= e($confirmation['effective_date'] ?? today_date()) ?>" required>
                    </div>
                    <div class="col-md-8">
                        <label class="form-label" for="confirmation-request-remarks">HR remarks</label>
                        <input id="confirmation-request-remarks" name="request_remarks" class="form-control"
                               value="<?= e($confirmation['request_remarks'] ?? '') ?>">
                    </div>
                    <div class="col-12">
                        <button class="btn btn-outline-primary">Request Permanent Confirmation Approval</button>
                    </div>
                </form>
            <?php elseif (!$confirmation): ?>
                <div class="alert alert-info mb-0">
                    An approved successful outcome for completed Probation Training and the employee's current Probation status are required before requesting confirmation.
                </div>
            <?php elseif (is_admin() && $confirmation['applied_at'] === null): ?>
                <form method="post" class="row g-3 mt-2">
                    <?= csrf_field() ?><input type="hidden" name="action" value="decide_confirmation">
                    <input type="hidden" name="confirmation_id" value="<?= (int) $confirmation['id'] ?>">
                    <div class="col-md-4">
                        <label class="form-label" for="decision-effective-date">Effective date</label>
                        <input id="decision-effective-date" type="date" name="effective_date" class="form-control"
                               value="<?= e($confirmation['effective_date']) ?>">
                    </div>
                    <div class="col-md-8">
                        <label class="form-label" for="confirmation-decision-remarks">Management remarks</label>
                        <input id="confirmation-decision-remarks" name="decision_remarks" class="form-control">
                    </div>
                    <div class="col-12 d-flex flex-wrap gap-2">
                        <?php if (in_array($confirmation['status'], ['PENDING', 'RETURNED'], true)): ?>
                            <button name="decision" value="APPROVED" class="btn btn-success">Approve Confirmation</button>
                            <button name="decision" value="REJECTED" class="btn btn-outline-danger">Reject Confirmation</button>
                        <?php endif; ?>
                        <?php if (in_array($confirmation['status'], ['PENDING', 'REJECTED', 'APPROVED'], true)): ?>
                            <button name="decision" value="RETURNED" class="btn btn-outline-warning">Return for Review</button>
                        <?php endif; ?>
                    </div>
                </form>
            <?php endif; ?>
            <?php card_end(); ?>
        <?php endif; ?>
    </div>

    <div class="col-12">
        <?php card_start('Awards and Recognition'); ?>
        <?php if ($participant['review_status'] === 'APPROVED'): ?>
            <form method="post" class="row g-3 mb-4">
                <?= csrf_field() ?><input type="hidden" name="action" value="request_award">
                <div class="col-md-4">
                    <label class="form-label" for="award-type">Award type</label>
                    <select id="award-type" name="award_type" class="form-select" required>
                        <?php foreach (['Certificate of completion', 'Certificate of excellence', 'Outstanding performance recognition', 'Special achievement award', 'Other'] as $type): ?>
                            <option value="<?= e($type) ?>"><?= e($type) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="custom-award-type">Other award name</label>
                    <input id="custom-award-type" name="custom_award_type" class="form-control" maxlength="120">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="award-date">Award date</label>
                    <input id="award-date" type="date" name="award_date" class="form-control" value="<?= e(today_date()) ?>" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="award-description">Description</label>
                    <textarea id="award-description" name="award_description" class="form-control" rows="2"></textarea>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="award-reason">Reason</label>
                    <textarea id="award-reason" name="award_reason" class="form-control" rows="2" required></textarea>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="monetary-amount">Optional monetary award amount</label>
                    <input id="monetary-amount" name="monetary_amount" class="form-control money-input" inputmode="decimal">
                    <div class="form-text">Approved amounts are recorded for authorization history only; this does not add payment or payroll entries.</div>
                </div>
                <div class="col-12"><button class="btn btn-outline-primary">Request Award Approval</button></div>
            </form>
        <?php else: ?>
            <div class="alert alert-info">An approved training outcome is required before requesting recognition.</div>
        <?php endif; ?>
        <?php if (!$awards): ?>
            <?php empty_state('No award requests', 'Recognition is optional and requires a separate management decision.', 'award'); ?>
        <?php else: ?>
            <?php table_start(['Award', 'Reason', 'Date', 'Amount', 'Status', 'Decision']); ?>
                <?php foreach ($awards as $award): ?>
                    <tr>
                        <td><?= e($award['award_type']) ?><div class="small text-muted"><?= e($award['description'] ?: '') ?></div></td>
                        <td><?= e($award['reason']) ?></td>
                        <td><?= e(fmt_date($award['award_date'])) ?></td>
                        <td><?= $award['monetary_amount'] === null ? '—' : e(money($award['monetary_amount'])) ?></td>
                        <td><?= badge(humanize_enum($award['status']), $award['status'] === 'APPROVED' ? 'success' : 'secondary') ?></td>
                        <td>
                            <?php if (is_admin() && in_array($award['status'], ['PENDING', 'RETURNED', 'REJECTED'], true)): ?>
                                <form method="post" class="d-flex flex-wrap gap-1">
                                    <?= csrf_field() ?>                                                        <input type="hidden" name="action" value="decide_award">
                                    <input type="hidden" name="award_id" value="<?= (int) $award['id'] ?>">
                                    <input name="review_comments" class="form-control form-control-sm" placeholder="Decision note">
                                    <?php if (in_array($award['status'], ['PENDING', 'RETURNED'], true)): ?>
                                        <button name="decision" value="APPROVED" class="btn btn-sm btn-success">Approve</button>
                                        <button name="decision" value="REJECTED" class="btn btn-sm btn-outline-danger">Reject</button>
                                    <?php endif; ?>
                                    <button name="decision" value="RETURNED" class="btn btn-sm btn-outline-warning">Return</button>
                                </form>
                            <?php else: ?>
                                <span class="small text-muted"><?= e($award['reviewed_by'] ?: 'Pending decision') ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php table_end(); ?>
        <?php endif; ?>
        <?php card_end(); ?>
    </div>
    <div class="col-lg-6">
        <?php card_start('Certificates'); ?>
        <?php if ($participant['certificate_path']): ?>
            <a class="btn btn-outline-primary mb-3" href="<?= e(app_url('/training/certificate.php?id=' . $assignmentId)) ?>">
                <i class="bi bi-file-earmark-check"></i> Download Certificate
            </a>
        <?php endif; ?>
        <form method="post" enctype="multipart/form-data">
            <?= csrf_field() ?><input type="hidden" name="action" value="upload_certificate">
            <label for="certificate-file" class="form-label">Issue or replace certificate</label>
            <input id="certificate-file" type="file" name="certificate" class="form-control mb-2" accept=".pdf,.jpg,.jpeg,.png" required>
            <button class="btn btn-outline-primary">Save Certificate</button>
        </form>
        <?php card_end(); ?>
    </div>
    <div class="col-lg-6">
        <?php card_start('Review History', '', true); ?>
        <?php if (!$history): ?>
            <?php empty_state('No review history', 'Outcome and award decisions will be recorded here.', 'clock-history'); ?>
        <?php else: ?>
            <?php table_start(['Date', 'Action', 'Status', 'By', 'Details']); ?>
                <?php foreach ($history as $event): ?>
                    <tr>
                        <td><?= e(fmt_date($event['created_at'], true)) ?></td>
                        <td><?= e(humanize_enum($event['event_type'])) ?></td>
                        <td><?= e(($event['previous_status'] ? humanize_enum($event['previous_status']) . ' → ' : '') . ($event['new_status'] ? humanize_enum($event['new_status']) : '—')) ?></td>
                        <td><?= e($event['changed_by'] ?: 'System') ?></td>
                        <td class="small text-break"><?= e($event['details'] ?: '—') ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php table_end(); ?>
        <?php endif; ?>
        <?php card_end(); ?>
    </div>
</div>
<script>
(function () {
    var type = document.getElementById('award-type');
    var custom = document.getElementById('custom-award-type');
    if (!type || !custom) return;
    function update() {
        custom.required = type.value === 'Other';
        custom.disabled = type.value !== 'Other';
    }
    type.addEventListener('change', update);
    update();
})();
</script>
<?php layout_footer(); ?>
