<?php
require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers/auth.php';
require_once __DIR__ . '/../../app/helpers/access.php';
require_once __DIR__ . '/../../app/helpers/csrf.php';
require_once __DIR__ . '/../../app/middleware/RoleMiddleware.php';
require_once __DIR__ . '/../../app/models/Workflow.php';
require_once __DIR__ . '/../../app/models/VirtualArrangement.php';
require_once __DIR__ . '/../../app/services/WorkflowService.php';
RoleMiddleware::allow('Program Head','Academic Head','HR');
$db=Database::getConnection(); $workflowModel=new Workflow($db); $workflowService=new WorkflowService($db);
$processId=(int)($_GET['id']??0); $process=$workflowModel->getHiringProcessById($processId);
if(!$process){$_SESSION['flash_error']='Hiring process record not found.';header('Location: hiring-process.php');exit;}
requireRecordAccess(canViewProcess($db, $processId));
$error=null;
$successMessage=null;
$programHeads=Phase2Policy::eligible($db,'initial_interview');
$mayAssign=Phase2Policy::can($db,(int)getCurrentUserId(),'manage_panel') || (canManageDepartmentProcess($db,$processId)&&Phase2Policy::can($db,(int)getCurrentUserId(),'initial_interview'));
if($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['form_action']??'')!=='save_virtual_arrangement'){
    verifyCsrfToken($_POST['_csrf_token']??null);
    if(($_POST['form_action']??'')==='assign_interviewer'){
        $result=$workflowService->assignProgramHeadInterviewer($processId,getCurrentUserId()??0,(int)($_POST['interviewer_id']??0));
        if($result['success']){$_SESSION['flash_success']='Designated interviewer saved.';header('Location: program-head-interview.php?id='.$processId);exit;}
    } else {
        require_once __DIR__.'/../../app/models/VirtualArrangement.php';
        $meetingGate=(new VirtualArrangement($db))->get($processId,'program_head_initial_interview');
        $meetingReady=$meetingGate && !empty($meetingGate['scheduled_at']) && $meetingGate['arrangement_status']!=='cancelled' && fhsScheduledActivityTimeAllowed((string)$meetingGate['scheduled_at']);
        if(!$meetingReady){$error='Interview results can only be recorded at or after the scheduled interview time. Save an interview schedule first.';$result=['success'=>false,'message'=>$error];}
        elseif (!is_string($_POST['recommendation'] ?? null) || !is_string($_POST['remarks'] ?? null) || !is_array($_POST['interview_scores'] ?? null) || !is_array($_POST['interview_comments'] ?? [])) {
            $result=['success'=>false,'message'=>'Provide a valid recommendation, remarks and interview ratings.'];
        } else {
            $result=$workflowService->submitProgramHeadInitialInterview($processId,getCurrentUserId()??0,trim($_POST['recommendation']),trim($_POST['remarks']),$_POST['interview_scores'],$_POST['interview_comments'] ?? []);
        }
        if(!empty($result['success'])){$_SESSION['flash_success']='Program Head initial interview recorded.';if(!empty($result['notification_warning']))$_SESSION['flash_warning']=$result['notification_warning'];header('Location: hiring-process.php');exit;}
    }
    $error=$result['message'];
    $process=$workflowModel->getHiringProcessById($processId) ?? $process;
}
$currentInterviewerId=(int)($process['program_head_interviewer_id']??0);
$currentInterviewer=null;
foreach($programHeads as $head){if((int)$head['id']===$currentInterviewerId){$currentInterviewer=$head;break;}}
$isDesignatedInterviewer=Phase2Policy::can($db,(int)getCurrentUserId(),'initial_interview') && $currentInterviewerId>0 && $currentInterviewerId===(int)(getCurrentUserId()??0);
$history=$workflowModel->getWorkflowHistory($processId); $pageTitle='Program Head Initial Interview'; $extraCss=['module5.css', 'workflow-presentation.css', 'virtual-arrangement.css', 'official-evaluations.css','evaluation-rubrics.css', 'workflow-review-tabs.css', 'phase3-applicant-status.css', 'evaluation-decision.css'];
$virtualStage='program_head_initial_interview'; $virtualHandleOnly=true;
include __DIR__.'/../../app/views/components/virtual-arrangement.php';
unset($virtualHandleOnly);
include __DIR__.'/../../app/views/layouts/header.php'; include __DIR__.'/../../app/views/layouts/navbar.php'; include __DIR__.'/../../app/views/layouts/sidebar.php';
$initials=strtoupper(substr($process['first_name']??'A',0,1).substr($process['last_name']??'P',0,1));
?>
<main class="main-content m5-page-wrapper"><div class="container-fluid">
<?php include __DIR__.'/../../app/views/components/applicant-context.php'; ?>
<div class="section-toolbar"><div><h2><?=htmlspecialchars($pageTitle)?></h2><p class="u-ex-e7450540b5">One authorized interviewer is designated. Only that assigned person may record the interview outcome.</p></div><a href="hiring-process.php" class="m5-btn m5-btn-secondary">Back to Workflow Queue</a></div>

<?php if(!empty($_SESSION['flash_success'])): ?><div class="m5-alert m5-alert-success"><?=htmlspecialchars($_SESSION['flash_success']);unset($_SESSION['flash_success']);?></div><?php endif; ?>
<?php if($error):?><div class="m5-alert m5-alert-danger"><?=htmlspecialchars($error)?></div><?php endif;?>
<?php $workflowTabs = ['overview' => 'Overview', 'schedule' => hasRole('HR') ? 'Recruitment Itinerary' : 'Interview Schedule', 'demo' => 'Demo Results', 'interview' => 'Interview Evaluation', 'history' => 'Activity & History']; $workflowErrorTab = !empty($error) ? 'interview' : ''; ?>
<?php $workflowDecisionPageEnabled = $process['current_stage'] === 'program_head_initial_interview'; $workflowTabsRenderPart = 'context'; include __DIR__ . '/../../app/views/components/workflow-review-tabs.php'; unset($workflowTabsRenderPart); ?>
<?php include __DIR__.'/../../app/views/components/workflow-pipeline.php'; ?>
<?php include __DIR__.'/../../app/views/components/phase2-bypass.php'; ?>
<?php $workflowTabsRenderPart = 'tabs'; include __DIR__ . '/../../app/views/components/workflow-review-tabs.php'; unset($workflowTabsRenderPart); ?>
<section class="m5-workflow-panel" id="m5-workflow-panel-overview" data-workflow-panel="overview" role="tabpanel" aria-labelledby="m5-workflow-tab-overview">
<div class="m5-card"><div class="m5-card-header"><div class="d-flex align-items-center gap-3"><div class="u-ex-53fcc3c68c"><?=$initials?></div><div><h3 class="m5-card-title"><?=htmlspecialchars($process['first_name'].' '.$process['last_name'])?></h3><span class="u-ex-000f60d78d">Applicant ID: #APP-<?=str_pad((string)$process['applicant_id'],4,'0',STR_PAD_LEFT)?></span></div></div><span class="m5-badge"><?=htmlspecialchars(statusLabel($process['current_stage']))?></span></div>
<div class="m5-info-grid"><div class="m5-info-item"><span class="m5-info-label">Target Position</span><span class="m5-info-value"><?=htmlspecialchars($process['position_name'])?></span></div><div class="m5-info-item"><span class="m5-info-label">Department</span><span class="m5-info-value"><?=htmlspecialchars($process['department_name'])?></span></div></div>
</div>
</section>

<section class="m5-workflow-panel" id="m5-workflow-panel-schedule" data-workflow-panel="schedule" role="tabpanel" aria-labelledby="m5-workflow-tab-schedule">
<?php if(($process['current_stage']??'')==='program_head_initial_interview'): $virtualStage='program_head_initial_interview'; include __DIR__.'/../../app/views/components/virtual-arrangement.php'; endif; ?>
<?php include __DIR__.'/../../app/views/components/remaining-schedule-panel.php'; ?>
<?php if (($process['current_stage'] ?? '') !== 'program_head_initial_interview'): ?>
<div class="m5-card"><p>The Program Head interview schedule can no longer be changed at this stage. Review the recorded actions in Activity &amp; History.</p></div>
<?php endif; ?>
</section>

<section class="m5-workflow-panel" id="m5-workflow-panel-demo" data-workflow-panel="demo" role="tabpanel" aria-labelledby="m5-workflow-tab-demo">
<?php
$sharedDemoModel = new TeachingDemo($db);
$sharedDemo = $sharedDemoModel->getByProcessId($processId);
$sharedCriterionAverages = $sharedDemo ? $sharedDemoModel->getConsolidatedCriterionScores((int)$sharedDemo['id']) : [];
$sharedRequired=$sharedDemo?Phase2Policy::count($db,(int)$sharedDemo['id']):3;
$sharedSkipped=Phase2Policy::skipped($db,$processId,'teaching_demo');
$sharedEvaluations = $sharedDemo ? $sharedDemoModel->getProgramHeadEvaluations((int)$sharedDemo['id']) : [];
if (!$sharedSkipped && count($sharedEvaluations) >= $sharedRequired):
    $sharedScoreTotal = 0.0;
    foreach ($sharedEvaluations as $sharedEvaluation) { $sharedScoreTotal += (float)$sharedEvaluation['overall_score']; }
?>
<section class="m5-card m5-consolidated-results">
    <div class="m5-card-header"><h3 class="m5-card-title">Consolidated Teaching Demo Results</h3><span class="m5-sub-badge"><?=count($sharedEvaluations)?>/<?=$sharedRequired?> Submitted</span></div>
    <div class="m5-consolidated-summary"><span>Average overall score</span><strong><?=number_format($sharedScoreTotal / count($sharedEvaluations), 2)?> points</strong></div>
    <h4 class="m5-consolidated-heading">Consolidated Rubric Averages</h4>
    <div class="m5-consolidated-grid">
    <?php foreach ($sharedCriterionAverages as $criterionAverage): ?>
        <div class="m5-info-item m5-consolidated-criterion"><span class="m5-info-label"><?=htmlspecialchars($criterionAverage['criterion_name'])?></span><span class="m5-info-value"><?=($criterionAverage['average_score'] === null ? 'N/A' : number_format((float)$criterionAverage['average_score'],2))?> / <?=number_format((float)$criterionAverage['max_score'],2)?></span></div>
    <?php endforeach; ?>
    </div><h4 class="m5-consolidated-heading">Evaluator Results</h4>
    <?php foreach ($sharedEvaluations as $sharedEvaluation): ?>
        <div class="m5-rubric-card m5-consolidated-evaluator"><div class="m5-rubric-header"><span class="m5-rubric-title"><?=htmlspecialchars($sharedEvaluation['evaluator_fname'].' '.$sharedEvaluation['evaluator_lname'])?></span><span class="m5-rubric-max"><?=number_format((float)$sharedEvaluation['overall_score'],2)?> points</span></div><div><strong>Recommendation:</strong> <?=htmlspecialchars(['recommended'=>'Highly Recommended','pending'=>'Conditionally Recommended','not_recommended'=>'Not Recommended'][$sharedEvaluation['recommendation']] ?? ucwords(str_replace('_',' ',$sharedEvaluation['recommendation'])))?></div><?php if(!empty($sharedEvaluation['remarks'])):?><p class="u-ex-f5e27e1e01"><?=htmlspecialchars($sharedEvaluation['remarks'])?></p><?php endif;?></div>
    <?php endforeach; ?>
    <p class="m5-consolidated-note">Individual recommendations are retained separately. No majority-vote or automatic pass/fail rule is applied.</p>
</section>
<?php endif; ?>
<?php if($sharedSkipped): ?><div class="m5-card"><strong>Teaching demonstration bypassed.</strong> No consolidated passing result was generated.</div><?php endif; ?>
<?php if (!$sharedSkipped && count($sharedEvaluations) < $sharedRequired): ?>
<div class="m5-card"><p>Consolidated demonstration results will appear after all assigned evaluators have submitted their independent evaluations.</p></div>
<?php endif; ?>
</section>

<section class="m5-workflow-panel" id="m5-workflow-panel-interview" data-workflow-panel="interview" role="tabpanel" aria-labelledby="m5-workflow-tab-interview">
<?php $toolStage='program_head_initial_interview'; include __DIR__.'/../../app/views/components/phase2-tool-links.php'; ?>
<div class="m5-card m5-interview-action-panel">
<div class="m5-card-header"><h3 class="m5-card-title">Initial Interview Assessment</h3></div>
<?php if($process['current_stage']==='program_head_initial_interview'):?>
<div class="m5-card m5-interviewer-assignment">
    <div class="m5-card-header"><h3 class="m5-card-title">Designated Interviewer</h3><span class="m5-sub-badge"><?= $currentInterviewer ? 'Assigned' : 'Not assigned' ?></span></div>
    <?php if($currentInterviewer): ?><p>Current interviewer: <strong><?=htmlspecialchars($currentInterviewer['first_name'].' '.$currentInterviewer['last_name'])?></strong></p><?php else: ?><p class="u-ex-064028e7a7">Choose an authorized person who is available to conduct this interview. You may reassign them before the interview is submitted.</p><?php endif; ?>
    <?php if($mayAssign): ?><form method="post" class="m5-form"><input type="hidden" name="_csrf_token" value="<?=htmlspecialchars(csrfToken())?>"><input type="hidden" name="form_action" value="assign_interviewer"><div class="m5-form-group"><label class="m5-label" for="interviewer_id">Available interviewer</label><select name="interviewer_id" id="interviewer_id" class="m5-input" required><option value="">Select interviewer</option><?php foreach($programHeads as $head): ?><option value="<?=(int)$head['id']?>" <?=((int)$head['id']===$currentInterviewerId?'selected':'')?>><?=htmlspecialchars($head['first_name'].' '.$head['last_name'])?></option><?php endforeach; ?></select></div><div class="m5-actions"><button class="m5-btn m5-btn-secondary" type="submit"><?= $currentInterviewer ? 'Update Interviewer Assignment' : 'Assign Interviewer' ?></button></div></form><?php endif; ?>
</div>
<?php if($isDesignatedInterviewer): ?><?php $meetingGate=(new VirtualArrangement($db))->get($processId,'program_head_initial_interview'); $meetingReady=$meetingGate && !empty($meetingGate['scheduled_at']) && $meetingGate['arrangement_status']!=='cancelled' && fhsScheduledActivityTimeAllowed((string)$meetingGate['scheduled_at']); if(!$meetingReady): ?><div class="m5-alert m5-alert-secondary">Interview evaluation becomes available at the scheduled interview date and time. Save the arrangement first.</div><?php else: ?><form method="post" class="m5-form" data-validation-after-edit><input type="hidden" name="_csrf_token" value="<?=htmlspecialchars(csrfToken())?>"><?php include __DIR__.'/../../app/views/components/interview-rating.php'; ?>
<?php
$evaluationDecision = [
    'id' => 'ph-interview', 'field' => 'recommendation',
    'title' => 'Interview Recommendation & Remarks', 'label' => 'Interview Recommendation',
    'placeholder' => 'Select recommendation',
    'options' => array_combine(array_keys(WorkflowService::PROGRAM_HEAD_INTERVIEW_RECOMMENDATIONS), array_keys(WorkflowService::PROGRAM_HEAD_INTERVIEW_RECOMMENDATIONS)),
    'remarks_label' => 'Interview Remarks / Reason for Rejection', 'remarks_required' => true,
    'remarks_placeholder' => 'Record interview remarks or the reason for rejection...',
    'outcomes' => [
        'Recommended / Recommended with Reservation' => 'Proceed to Academic Head Interview.',
        'Not Recommended' => 'Reject applicant and send the rejection email.',
    ],
    'submit' => 'Record Initial Interview',
];
include __DIR__ . '/../../app/views/components/evaluation-decision.php';
?>
</form><?php endif; ?><?php else: ?><div class="m5-alert m5-alert-secondary mt-4"><?= $currentInterviewer ? 'The interview form is available only to the designated interviewer, '.$currentInterviewer['first_name'].' '.$currentInterviewer['last_name'].'.' : 'Assign an available authorized interviewer before recording the interview.' ?></div><?php endif;?><?php else:?><div class="m5-alert m5-alert-secondary mt-4">This applicant is no longer at the Program Head Initial Interview stage.</div><?php endif;?></div>
</section>

<section class="m5-workflow-panel" id="m5-workflow-panel-history" data-workflow-panel="history" role="tabpanel" aria-labelledby="m5-workflow-tab-history">
<div class="m5-card m5-interview-history"><div class="m5-card-header"><h3 class="m5-card-title">Workflow History</h3><span class="m5-sub-badge"><?=count($history)?> Actions</span></div><div class="m5-timeline"><?php foreach($history as $act):?><div class="m5-timeline-item"><div class="m5-timeline-dot"></div><div class="m5-tl-header"><strong><?=htmlspecialchars($act['action'])?></strong><span class="m5-tl-date"><?=htmlspecialchars(date('M d, Y · h:i A',strtotime($act['created_at'])))?></span></div><div class="m5-tl-by">By: <strong><?=htmlspecialchars($act['first_name'].' '.$act['last_name'])?></strong></div><?php if(!empty($act['remarks'])):?><div class="m5-tl-remarks"><?=nl2br(htmlspecialchars($act['remarks']))?></div><?php endif;?></div><?php endforeach;?></div></div>
</section>
<?php $workflowTabsRenderPart = 'decision'; include __DIR__ . '/../../app/views/components/workflow-review-tabs.php'; unset($workflowTabsRenderPart); ?>



</div></main>

<script defer src="<?= htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8') ?>/public/assets/js/workflow-review-tabs.js"></script>
<?php include __DIR__.'/../../app/views/layouts/footer.php'; ?>
