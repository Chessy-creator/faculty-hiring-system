<?php
// Independent forms share the existing authorized status endpoint.
require_once __DIR__.'/../../helpers/csrf.php';
$decisionId = (int)$process['id'];
$decisionStage = $process['current_stage'];
$decisionFlash = $_SESSION['applicant_decision_error'][$decisionId] ?? null;
unset($_SESSION['applicant_decision_error'][$decisionId]);
$decisionEsc = static fn($value)=>htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<section class="m5-workflow-panel" id="m5-workflow-panel-applicant-decision" data-workflow-panel="applicant-decision" role="tabpanel" aria-labelledby="m5-workflow-tab-applicant-decision">
    <div class="m5-card phase3-status-card">
        <div class="m5-card-header"><div><h3 class="m5-card-title">Applicant Decision</h3><div class="workflow-section-subtitle">Manage the applicant's continuation in the hiring process.</div></div><span class="m5-badge">Attempt <?= (int)$process['attempt_number'] ?></span></div>
    <?php foreach ($workflowDecisionModes as $decisionMode):
        if($decisionMode==='resume'){include __DIR__.'/resumption-invitation-panel.php';continue;}
        $formFlash = is_array($decisionFlash) && ($decisionFlash['mode'] ?? '') === $decisionMode && ($decisionFlash['stage'] ?? '') === $decisionStage ? $decisionFlash : [];
        $decisionTitle = match($decisionMode) {'reject'=>'Reject Applicant','dormant'=>'Mark Dormant','reactivate'=>'Reactivate Applicant'};
        $decisionLabel = match($decisionMode) {'reject'=>'Reason for Rejection','dormant'=>'Reason for Dormancy','reactivate'=>'Reason for Reactivation'};
        $decisionDescription = match($decisionMode) {
            'reject'=>$decisionStage === 'hr_processing'
                ? 'End the current hiring attempt without requiring completion of the Faculty Examination. Outstanding activities will be cancelled. The justification is an internal record.'
                : 'End the current hiring attempt without requiring completion of the current hiring activity. Outstanding activities will be cancelled. The justification is an internal record.',
            'dormant'=>'Suspend the current hiring attempt without rejecting the applicant. Outstanding appointments will be cancelled. Completed evaluations and documents remain valid.',
            'reactivate'=>'Move this applicant to Pending Resumption. HR will re-invite the applicant and arrange only the remaining activities. Completed evaluations remain valid.',
        };
        $reasonId = 'phase3-decision-reason-'.$decisionMode;
    ?>
    <div class="phase3-decision-action">
        <h4 class="phase3-decision-heading"><?= $decisionEsc($decisionTitle) ?></h4>
        <p class="phase3-decision-description"><?= $decisionEsc($decisionDescription) ?></p>
        <?php if (!empty($formFlash['message'])): ?><div class="m5-alert m5-alert-danger" role="alert"><?= $decisionEsc($formFlash['message']) ?></div><?php endif; ?>
        <form method="post" class="m5-form" action="applicant-status.php?id=<?= $decisionId ?>&amp;mode=<?= $decisionEsc($decisionMode) ?>">
            <input type="hidden" name="_csrf_token" value="<?= $decisionEsc(csrfToken()) ?>">
            <input type="hidden" name="expected_stage" value="<?= $decisionEsc($decisionStage) ?>">
            <div class="m5-form-group"><label class="m5-label" for="<?= $decisionEsc($reasonId) ?>"><?= $decisionEsc($decisionLabel) ?> *</label><textarea class="m5-input" id="<?= $decisionEsc($reasonId) ?>" name="reason" required maxlength="4000" rows="5" placeholder="Enter a factual justification for this action."><?= $decisionEsc($formFlash['reason'] ?? '') ?></textarea><small>Required. Saved with your account and the date in the workflow history. Do not include unrelated or unverified personal allegations.</small></div>
            <label class="phase3-confirm"><input type="checkbox" name="confirm" value="1" required> I confirm this action for this applicant.</label>
            <div class="m5-actions"><button type="submit" class="m5-btn <?= $decisionMode==='reject'?'phase3-reject-btn':'m5-btn-primary' ?>"><?= $decisionEsc($decisionTitle) ?></button></div>
        </form>
    </div>
    <?php endforeach; ?>
    </div>
</section>
