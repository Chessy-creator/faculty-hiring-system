<?php
require_once __DIR__.'/../../app/config/app.php';
require_once __DIR__.'/../../app/config/database.php';
require_once __DIR__.'/../../app/helpers/auth.php';
require_once __DIR__.'/../../app/helpers/access.php';
require_once __DIR__.'/../../app/helpers/applicant_decision.php';
require_once __DIR__.'/../../app/helpers/remaining_schedule.php';
require_once __DIR__.'/../../app/helpers/csrf.php';
require_once __DIR__.'/../../app/models/Workflow.php';
require_once __DIR__.'/../../app/services/WorkflowService.php';
require_once __DIR__.'/../../app/services/RecruitmentResumptionService.php';
require_once __DIR__.'/../../app/services/CommunicationCenter.php';
checkRole(['HR','Program Head','Academic Head','School Administrator']);
$db=Database::getConnection();
$id=(int)($_GET['id']??0);
$process=(new Workflow($db))->getHiringProcessById($id);
requireRecordAccess($process && canViewProcess($db,$id));
$stage=$process['current_stage'];
$allowedModes=applicantDecisionModes($db,$process);
$mode=$_GET['mode'] ?? ($allowedModes[0] ?? null);
requireRecordAccess(is_string($mode) && in_array($mode,$allowedModes,true));
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && applicantDecisionPage($process) !== 'applicant-status.php') {
    header('Location: '.applicantDecisionUrl($process));exit;
}
$reason='';$error=null;
if ($_SERVER['REQUEST_METHOD']==='POST') {
    verifyCsrfToken($_POST['_csrf_token']??null);
    if($mode==='resume'){
        try{
            if(!hasRole('HR')||$stage!=='pending_resumption'||($_POST['expected_stage']??'')!==$stage)throw new RuntimeException('This applicant is no longer awaiting resumption.');
            $center=new CommunicationCenter();
            if(($_POST['resume_action']??'')==='send_prepared'){
                $latest=RecruitmentResumptionService::latest($db,$id);
                if(!$latest||$latest['communication_state']!=='prepared')throw new RuntimeException('No prepared resumption invitation is available.');
                $communication=(int)$latest['communication_id'];
            }else $communication=$center->prepareResumption($id,(int)getCurrentUserId(),$_POST);
            $center->approveAndSend($communication,(int)getCurrentUserId());
            $_SESSION['flash_success']='Re-invitation accepted by Microsoft Graph. Awaiting applicant confirmation.';
        }catch(Throwable $e){$_SESSION['flash_error']=$e instanceof RuntimeException?$e->getMessage():'Unable to process the re-invitation. Check outgoing history.';error_log('Resumption invitation: '.$e->getMessage());}
        header('Location: '.applicantDecisionUrl($process));exit;
    }
    $reason=is_string($_POST['reason']??null)?trim($_POST['reason']):'';
    if (($_POST['confirm']??'')!=='1') $error='Confirm the requested action.';
    elseif (($_POST['expected_stage']??'')!==$stage) $error='The applicant stage changed. Return to the workflow and review it again.';
    else {
        $service=new WorkflowService($db);
        $result=$mode==='reactivate'?$service->reactivateDormantApplicant($id,(int)getCurrentUserId(),$reason):$service->closeApplicantAttempt($id,(int)getCurrentUserId(),$stage,$mode,$reason);
        if ($result['success']) {
            $_SESSION['flash_success']=match($mode){'reject'=>'Applicant rejected. The hiring attempt has ended.','dormant'=>'Applicant marked dormant. Earlier evaluations and documents are retained.','reactivate'=>'Applicant moved to Pending Resumption. Arrange a new invitation for the remaining activities.'};
            if (!empty($result['notification_warning'])) $_SESSION['flash_warning']=$result['notification_warning'];
            header('Location: '.($mode==='reactivate'?'applicant-status.php?id='.(int)$result['process_id'].'#workflow-applicant-decision':'hiring-process.php?stage='.($mode==='reject'?'denied':'dormant')));exit;
        }
        $error=$result['message'];
    }
}
// Return validation failures to the same applicant and decision tab, retaining the text.
if ($error !== null) {
    $_SESSION['applicant_decision_error'][$id]=['mode'=>$mode,'stage'=>$stage,'message'=>$error,'reason'=>substr($reason,0,4000)];
    header('Location: '.applicantDecisionUrl($process));exit;
}
$pageTitle='Applicant Workflow';
$extraCss=['module5.css','workflow-presentation.css','workflow-review-tabs.css','phase3-applicant-status.css','virtual-arrangement.css'];
$history=(new Workflow($db))->getWorkflowHistory($id);
$h=static fn($value)=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
include __DIR__.'/../../app/views/layouts/header.php';
include __DIR__.'/../../app/views/layouts/navbar.php';
include __DIR__.'/../../app/views/layouts/sidebar.php';
?>
<main class="main-content m5-page-wrapper"><div class="container-fluid">
    <div class="section-toolbar"><div><h2>Applicant Workflow</h2><p>Review this hiring attempt and manage its status.</p></div><a class="m5-btn m5-btn-secondary" href="hiring-process.php?stage=<?= $h($stage) ?>">Back to Workflow Queue</a></div>
    <?php include __DIR__.'/../../app/views/components/alerts.php'; ?>
    <?php $workflowDecisionPageEnabled=true; $workflowDefaultTab=$stage==='pending_resumption'?'applicant-decision':'overview'; $workflowTabs=['overview'=>'Overview']; if (remainingScheduleVisible($process)) $workflowTabs['schedule']='Recruitment Itinerary'; $workflowTabs['history']='Activity & History'; $workflowTabsRenderPart='context'; include __DIR__.'/../../app/views/components/workflow-review-tabs.php'; unset($workflowTabsRenderPart); ?>
    <?php include __DIR__.'/../../app/views/components/workflow-pipeline.php'; ?>
    <?php $workflowTabsRenderPart='tabs'; include __DIR__.'/../../app/views/components/workflow-review-tabs.php'; unset($workflowTabsRenderPart); ?>
    <section class="m5-workflow-panel" id="m5-workflow-panel-overview" data-workflow-panel="overview" role="tabpanel" aria-labelledby="m5-workflow-tab-overview">
        <div class="m5-card"><div class="m5-card-header"><h3 class="m5-card-title">Hiring Attempt Overview</h3><span class="m5-badge">Attempt <?= (int)$process['attempt_number'] ?></span></div>
            <div class="m5-info-grid"><div class="m5-info-item"><span class="m5-info-label">Applicant</span><span class="m5-info-value"><?= $h(trim($process['first_name'].' '.$process['last_name'])) ?></span></div><div class="m5-info-item"><span class="m5-info-label">Position</span><span class="m5-info-value"><?= $h($process['position_name']) ?></span></div><div class="m5-info-item"><span class="m5-info-label">Department</span><span class="m5-info-value"><?= $h($process['department_name']) ?></span></div><div class="m5-info-item"><span class="m5-info-label">Application Status</span><span class="m5-info-value"><?= $h(statusLabel($process['application_status'])) ?></span></div></div>
            <div class="m5-actions"><a class="m5-btn m5-btn-secondary" href="<?= $h(BASE_URL) ?>/modules/module2-profile/applicant-view.php?id=<?= (int)$process['applicant_id'] ?>">View Applicant Profile</a><a class="m5-btn m5-btn-secondary" href="export-dossier.php?id=<?= $id ?>" target="_blank" rel="noopener">View Dossier</a></div>
        </div>
    </section>
    <?php if (remainingScheduleVisible($process)): ?>
    <section class="m5-workflow-panel" id="m5-workflow-panel-schedule" data-workflow-panel="schedule" role="tabpanel" aria-labelledby="m5-workflow-tab-schedule">
        <?php $remainingScheduleShowOverview=true; include __DIR__.'/../../app/views/components/remaining-schedule-panel.php'; unset($remainingScheduleShowOverview); ?>
    </section>
    <?php endif; ?>
    <section class="m5-workflow-panel" id="m5-workflow-panel-history" data-workflow-panel="history" role="tabpanel" aria-labelledby="m5-workflow-tab-history">
        <div class="m5-card"><div class="m5-card-header"><h3 class="m5-card-title">Workflow History</h3></div><div class="m5-timeline">
            <?php if (!$history): ?><p>No workflow actions recorded.</p><?php endif; ?>
            <?php foreach ($history as $act): ?><div class="m5-timeline-item"><div class="m5-timeline-dot"></div><div class="m5-tl-header"><strong><?= $h(ucwords(strtolower(str_replace('_',' ',$act['action'])))) ?></strong><span class="m5-tl-date"><?= $h(date('M d, Y · h:i A',strtotime($act['created_at']))) ?></span></div><div class="m5-tl-by">By: <strong><?= $h($act['first_name'].' '.$act['last_name']) ?></strong></div><?php if (!empty($act['remarks'])): ?><div class="m5-tl-remarks"><?= nl2br($h($act['remarks'])) ?></div><?php endif; ?></div><?php endforeach; ?>
        </div></div>
    </section>
    <?php $workflowTabsRenderPart='decision'; include __DIR__.'/../../app/views/components/workflow-review-tabs.php'; unset($workflowTabsRenderPart); ?>
</div></main>
<script defer src="<?= $h(BASE_URL) ?>/public/assets/js/workflow-review-tabs.js"></script>
<?php include __DIR__.'/../../app/views/layouts/footer.php'; ?>
