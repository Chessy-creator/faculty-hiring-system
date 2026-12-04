<?php
require_once __DIR__ . '/../../app/config/app.php'; require_once __DIR__ . '/../../app/config/database.php'; require_once __DIR__ . '/../../app/helpers/auth.php';
require_once __DIR__ . '/../../app/helpers/access.php'; require_once __DIR__ . '/../../app/helpers/csrf.php'; require_once __DIR__ . '/../../app/middleware/RoleMiddleware.php'; require_once __DIR__ . '/../../app/models/Workflow.php';
require_once __DIR__ . '/../../app/models/VirtualArrangement.php'; require_once __DIR__ . '/../../app/services/WorkflowService.php';
RoleMiddleware::allow('Academic Head'); $db=Database::getConnection(); $workflowModel=new Workflow($db); $workflowService=new WorkflowService($db);
$processId=(int)($_GET['id']??0); $process=$workflowModel->getHiringProcessById($processId); if(!$process){$_SESSION['flash_error']='Hiring process record not found.';header('Location: hiring-process.php');exit;}
requireRecordAccess(canViewProcess($db, $processId));
$error=null; if($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['form_action']??'')!=='save_virtual_arrangement'){verifyCsrfToken($_POST['_csrf_token']??null);$meetingGate=(new VirtualArrangement($db))->get($processId,'academic_head_interview');$meetingReady=$meetingGate && !empty($meetingGate['scheduled_at']) && $meetingGate['arrangement_status']!=='cancelled' && fhsScheduledActivityTimeAllowed((string)$meetingGate['scheduled_at']);$result=$meetingReady ? $workflowService->submitAcademicHeadInterview($processId,getCurrentUserId()??0,trim($_POST['recommendation']??''),trim($_POST['remarks']??''), '', $_POST['interview_scores'] ?? [], $_POST['interview_comments'] ?? []) : ['success'=>false,'message'=>'Interview results can only be recorded at or after the scheduled interview time. Save an interview schedule first.'];if($result['success']){$_SESSION['flash_success']=!empty($result['not_recommended'])?'Academic Head did not recommend this applicant. The case was closed and HR was notified.':'Academic Head interview recorded and endorsed to School Administration.';if(!empty($result['notification_warning']))$_SESSION['flash_warning']=$result['notification_warning'];header('Location: hiring-process.php');exit;}$error=$result['message'];}
$history=$workflowModel->getWorkflowHistory($processId); $pageTitle='Academic Head Interview'; $extraCss=['module5.css','workflow-presentation.css', 'virtual-arrangement.css', 'official-evaluations.css','evaluation-rubrics.css', 'workflow-review-tabs.css', 'phase3-applicant-status.css', 'evaluation-decision.css']; $virtualStage='academic_head_interview'; $virtualHandleOnly=true;
include __DIR__.'/../../app/views/components/virtual-arrangement.php';
unset($virtualHandleOnly);
include __DIR__.'/../../app/views/layouts/header.php'; include __DIR__.'/../../app/views/layouts/navbar.php'; include __DIR__.'/../../app/views/layouts/sidebar.php'; $initials=strtoupper(substr($process['first_name']??'A',0,1).substr($process['last_name']??'P',0,1));
?>
<main class="main-content m5-page-wrapper"><div class="container-fluid"><?php include __DIR__.'/../../app/views/components/applicant-context.php'; ?>
<div class="section-toolbar"><div><h2><?=htmlspecialchars($pageTitle)?></h2><p class="u-ex-e7450540b5">Academic Head conducts the interview and records the institutional evaluation before School Administration.</p></div><a href="hiring-process.php" class="m5-btn m5-btn-secondary">Back to Workflow Queue</a></div>
<?php if(!empty($_SESSION['flash_success'])): ?><div class="m5-alert m5-alert-success"><?=htmlspecialchars($_SESSION['flash_success']);unset($_SESSION['flash_success']);?></div><?php endif; ?>
<?php if($error):?><div class="m5-alert m5-alert-danger"><?=htmlspecialchars($error)?></div><?php endif;?><?php $workflowTabs = ['overview' => 'Overview', 'schedule' => 'Interview Schedule', 'interview' => 'Interview Evaluation', 'history' => 'Activity & History']; $workflowErrorTab = !empty($error) ? 'interview' : ''; ?>
<?php $workflowDecisionPageEnabled = in_array($process['current_stage'], ['academic_head_interview','academic_head_review'], true); $workflowTabsRenderPart = 'context'; include __DIR__ . '/../../app/views/components/workflow-review-tabs.php'; unset($workflowTabsRenderPart); ?>
<?php include __DIR__.'/../../app/views/components/workflow-pipeline.php'; ?>
<?php $workflowTabsRenderPart = 'tabs'; include __DIR__ . '/../../app/views/components/workflow-review-tabs.php'; unset($workflowTabsRenderPart); ?>
<section class="m5-workflow-panel" id="m5-workflow-panel-overview" data-workflow-panel="overview" role="tabpanel" aria-labelledby="m5-workflow-tab-overview">
<div class="m5-card"><div class="m5-card-header"><div class="d-flex align-items-center gap-3"><div class="u-ex-53fcc3c68c"><?=$initials?></div><div><h3 class="m5-card-title"><?=htmlspecialchars($process['first_name'].' '.$process['last_name'])?></h3><span class="u-ex-000f60d78d">Applicant ID: #APP-<?=str_pad((string)$process['applicant_id'],4,'0',STR_PAD_LEFT)?></span></div></div><span class="m5-badge"><?=htmlspecialchars(statusLabel($process['current_stage']))?></span></div><div class="m5-info-grid"><div class="m5-info-item"><span class="m5-info-label">Target Position</span><span class="m5-info-value"><?=htmlspecialchars($process['position_name'])?></span></div><div class="m5-info-item"><span class="m5-info-label">Department</span><span class="m5-info-value"><?=htmlspecialchars($process['department_name'])?></span></div></div></div>
</section>

<section class="m5-workflow-panel" id="m5-workflow-panel-schedule" data-workflow-panel="schedule" role="tabpanel" aria-labelledby="m5-workflow-tab-schedule">
<?php if(($process['current_stage']??'')==='academic_head_interview'): $virtualStage='academic_head_interview'; include __DIR__.'/../../app/views/components/virtual-arrangement.php'; endif; ?>
<?php if (($process['current_stage'] ?? '') !== 'academic_head_interview'): ?>
<div class="m5-card"><p>The Academic Head interview schedule can no longer be changed at this stage. Review the recorded actions in Activity &amp; History.</p></div>
<?php endif; ?>
</section>

<section class="m5-workflow-panel" id="m5-workflow-panel-interview" data-workflow-panel="interview" role="tabpanel" aria-labelledby="m5-workflow-tab-interview">
<?php $toolStage='academic_head_interview'; include __DIR__.'/../../app/views/components/phase2-tool-links.php'; ?>
<div class="m5-card"><div class="m5-card-header"><h3 class="m5-card-title">Academic Head Interview Evaluation</h3></div>
<?php if($process['current_stage']==='academic_head_interview'):?><?php $meetingGate=(new VirtualArrangement($db))->get($processId,'academic_head_interview'); $meetingReady=$meetingGate && !empty($meetingGate['scheduled_at']) && $meetingGate['arrangement_status']!=='cancelled' && fhsScheduledActivityTimeAllowed((string)$meetingGate['scheduled_at']); if(!$meetingReady): ?><div class="m5-alert m5-alert-secondary">Interview evaluation becomes available at the scheduled interview date and time. Save the arrangement first.</div><?php else: ?><form method="post" class="m5-form" data-validation-after-edit><input type="hidden" name="_csrf_token" value="<?=htmlspecialchars(csrfToken())?>"><?php include __DIR__.'/../../app/views/components/interview-rating.php'; ?><?php
$evaluationDecision = [
    'id' => 'ah-interview', 'field' => 'recommendation',
    'title' => 'Interview Recommendation & Remarks', 'label' => 'Interview Recommendation',
    'placeholder' => 'Select recommendation',
    'options' => [
        'Recommended for School Administration Interview' => 'Recommended for School Administration Interview',
        'Recommended with Reservation' => 'Recommended with Reservation',
        'Not Recommended' => 'Not Recommended',
    ],
    'remarks_label' => 'Interview Remarks / Reason for Rejection', 'remarks_required' => true,
    'remarks_placeholder' => 'Record interview remarks or the reason for rejection...',
    'outcomes' => [
        'Recommended / Recommended with Reservation' => 'Proceed to School Administration Interview.',
        'Not Recommended' => 'Reject applicant and send the rejection email.',
    ],
    'submit' => 'Complete Academic Head Interview',
];
include __DIR__ . '/../../app/views/components/evaluation-decision.php';
?>
</form><?php endif; ?><?php else:?><div class="m5-alert m5-alert-secondary mt-4">This applicant is no longer at the Academic Head Interview stage.</div><?php endif;?>
</div>
</section>

<section class="m5-workflow-panel" id="m5-workflow-panel-history" data-workflow-panel="history" role="tabpanel" aria-labelledby="m5-workflow-tab-history">
<div class="m5-card"><div class="m5-card-header"><h3 class="m5-card-title">Workflow History</h3><span class="m5-sub-badge"><?=count($history)?> Actions</span></div><div class="m5-timeline"><?php foreach($history as $act):?><div class="m5-timeline-item"><div class="m5-timeline-dot"></div><div class="m5-tl-header"><strong><?=htmlspecialchars($act['action'])?></strong><span class="m5-tl-date"><?=htmlspecialchars(date('M d, Y · h:i A',strtotime($act['created_at'])))?></span></div><div class="m5-tl-by">By: <strong><?=htmlspecialchars($act['first_name'].' '.$act['last_name'])?></strong></div><?php if(!empty($act['remarks'])):?><div class="m5-tl-remarks"><?=nl2br(htmlspecialchars($act['remarks']))?></div><?php endif;?></div><?php endforeach;?></div></div>
</section>

<?php $workflowTabsRenderPart = 'decision'; include __DIR__ . '/../../app/views/components/workflow-review-tabs.php'; unset($workflowTabsRenderPart); ?>
</div></main>
<script defer src="<?= htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8') ?>/public/assets/js/workflow-review-tabs.js"></script>
<?php include __DIR__.'/../../app/views/layouts/footer.php'; ?>
