<?php
require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers/auth.php';
require_once __DIR__ . '/../../app/helpers/access.php';
require_once __DIR__ . '/../../app/helpers/csrf.php';
require_once __DIR__ . '/../../app/middleware/RoleMiddleware.php';
require_once __DIR__ . '/../../app/models/Workflow.php';
require_once __DIR__ . '/../../app/models/TeachingDemo.php';
require_once __DIR__ . '/../../app/services/WorkflowService.php';
require_once __DIR__ . '/../../app/services/HRExamService.php';
require_once __DIR__ . '/../../app/services/HRExamNotificationService.php';
require_once __DIR__ . '/../../app/services/InvitationActionService.php';

RoleMiddleware::allow('HR','Program Head','Academic Head');
$db = Database::getConnection();
$isHR=hasRole('HR');
$workflowModel = new Workflow($db);
$workflowService = new WorkflowService($db);
$processId = (int)($_GET['id'] ?? 0);
$process = $workflowModel->getHiringProcessById($processId);
if (!$process) { 
    $_SESSION['flash_error'] = 'Hiring process record not found.'; 
    header('Location: hiring-process.php'); 
    exit; 
}
requireRecordAccess(canViewProcess($db, $processId));
$examEvaluatorId=ExamEvaluatorPolicy::activeId($db,$processId);
$canEvaluate=hasRole('Program Head') && $examEvaluatorId>0 && $examEvaluatorId===(int)getCurrentUserId();
$evaluatorName=ExamEvaluatorPolicy::name($db,$examEvaluatorId);
$isAH=hasRole('Academic Head');
$documents = $workflowModel->getDocumentSummaryByApplicantId((int)$process['applicant_id']);
$assessment = $workflowModel->getLatestAssessmentByApplicationId((int)$process['application_id']);
$examService = new HRExamService($db);
$examNotification = new HRExamNotificationService($db);
$confirmationStmt=$db->prepare("SELECT status,confirmed_at FROM recruitment_invitation_confirmations WHERE hiring_process_id=? ORDER BY id DESC LIMIT 1");$confirmationStmt->execute([$processId]);$invitationConfirmation=$confirmationStmt->fetch(PDO::FETCH_ASSOC)?:null;
$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken($_POST['_csrf_token'] ?? null);
    try {
        $action = (string)($_POST['form_action'] ?? '');
        $uid = (int)(getCurrentUserId() ?? 0);
        if (in_array($action,['result','proceed','hr_exam_propose','hr_exam_resend','hr_exam_send_prepared'],true)) {if(!$canEvaluate)throw new RuntimeException('Only the assigned examination Program Head may evaluate or reschedule this examination.');}
        elseif ($action==='assign_exam_evaluator') {if(!$isAH)throw new RuntimeException('Academic Head permission required.');}
        elseif (!$isHR) throw new RuntimeException('Only HR may manage examination scheduling or notice recovery.');
        if ($action==='assign_exam_evaluator') {
            $value=$_POST['evaluator_id']??'';
            if(!is_string($value)||($value!=='default'&&(!ctype_digit($value)||(int)$value<=0)))throw new RuntimeException('Choose a valid evaluator.');
            ExamEvaluatorPolicy::save($db,$processId,$uid,$value==='default'?null:(int)$value);
            $_SESSION['flash_success']='Examination evaluator saved for this applicant. Existing schedule retained.';
            header('Location: hr-review.php?id='.$processId.'#workflow-exam',true,303);exit;
        }
        elseif (in_array($action,['hr_exam_propose','hr_exam_resend','hr_exam_send_prepared'],true)) {
            $_SESSION['flash_success'] = (new InvitationActionService())->actForWorkflow($action,$processId,$uid,$_POST);
        }
        elseif ($action === 'schedule') { if ($invitationConfirmation && $invitationConfirmation['status']==='confirmed') throw new RuntimeException('Use the centralized itinerary for confirmed invitations.'); if (!$invitationConfirmation || $invitationConfirmation['status']!=='confirmed') throw new RuntimeException('Initial scheduling is finalized through an accepted invitation in Communications.'); $examService->schedule($processId,$uid,$_POST); }
        elseif ($action === 'result') {
            $feedback = $examService->result($processId,$uid,$_POST,$_FILES['evidence'] ?? null);
            $_SESSION[$feedback['warning'] ? 'flash_warning' : 'flash_success'] = $feedback['message'];
        }
        elseif ($action === 'retry_exam_notification') {
            $_SESSION['flash_success'] = $examNotification->sendPending($processId,$uid);
        }
        elseif ($action === 'proceed') {
            $result = $examService->proceed($processId,$uid,trim((string)($_POST['remarks']??'')));
            if (!$result['success']) throw new RuntimeException($result['message']);
        }
        else throw new RuntimeException('Invalid action.');
        if ($action !== 'result' && $action !== 'retry_exam_notification' && !str_starts_with($action,'hr_exam_')) {
            $_SESSION['flash_success'] = $action === 'proceed' ? 'Previously recorded examination result finalized. No new applicant email was issued.' : 'HR action saved.';
        }
        header('Location: hr-review.php?id='.$processId.(str_starts_with($action,'hr_exam_')?'#workflow-schedule':''));exit;
    } catch (Throwable $e) {$error=$e->getMessage();}
}
$exam = $examService->exam($processId);
$canAssignExam=$isAH && $process['current_stage']==='hr_processing' && $process['application_status']==='active' && $exam && $exam['approved_at'] && $exam['result']===null;
$examSetting=$canAssignExam?ExamEvaluatorPolicy::setting($db,$processId):null;
$examConflicts=($isAH||$isHR||$canEvaluate)?(new RecruitmentAvailabilityService($db))->examEvaluatorConflicts($processId):[];
$examMailIntent = ($exam && $exam['result'] === 'failed') ? $examNotification->intent($processId) : null;
$examMail = $examMailIntent !== null ? $examNotification->outgoing($processId) : null;
$examMailRecoverable = $examMailIntent !== null && $examNotification->canRecover($processId);
$evidence = $examService->evidence($processId);
$recordedEvaluator='';if($exam && !empty($exam['evaluator_id'])){$q=$db->prepare("SELECT CONCAT_WS(' ',first_name,last_name) FROM users WHERE id=?");$q->execute([(int)$exam['evaluator_id']]);$recordedEvaluator=(string)$q->fetchColumn();}
$rescheduleStmt=$db->prepare('SELECT r.*,u.first_name,u.last_name FROM phase5_demo_reschedules r JOIN users u ON u.id=r.updated_by WHERE r.hiring_process_id=? ORDER BY r.id DESC');$rescheduleStmt->execute([$processId]);$demoReschedules=$rescheduleStmt->fetchAll(PDO::FETCH_ASSOC);

$history = $workflowModel->getWorkflowHistory($processId);
$pageTitle = $isHR ? 'Screening & Recruitment Scheduling' : 'Faculty Examination';
$extraCss = ['module5.css', 'workflow-presentation.css', 'workflow-review-tabs.css', 'phase3-applicant-status.css', 'hr-exam-reschedule.css', 'virtual-arrangement.css', 'faculty-examination.css'];

include __DIR__ . '/../../app/views/layouts/header.php';
include __DIR__ . '/../../app/views/layouts/navbar.php';
include __DIR__ . '/../../app/views/layouts/sidebar.php';

$initials = strtoupper(substr($process['first_name'] ?? 'A', 0, 1) . substr($process['last_name'] ?? 'P', 0, 1));
?>

<main class="main-content m5-page-wrapper">
<div class="container-fluid">
    <?php include __DIR__ . '/../../app/views/components/applicant-context.php'; ?>
    <?php include __DIR__ . '/../../app/views/components/alerts.php'; ?>


    <div class="section-toolbar">
        <div>
            <h2><?= htmlspecialchars($pageTitle) ?></h2>
            <p class="u-ex-2f6dec7fc3"><?= $isHR ? 'Manage applicant screening and recruitment scheduling. The assigned Program Head records examination results.' : 'Monitor the examination and record results if you are the assigned evaluator.' ?></p>
        </div>
        <a href="hiring-process.php" class="m5-btn m5-btn-secondary">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <line x1="19" y1="12" x2="5" y2="12"></line>
                <polyline points="12 19 5 12 12 5"></polyline>
            </svg>
            Back to Workflow Queue
        </a>
    </div>

    

    <?php if (!empty($error)): ?>
        <div class="m5-alert m5-alert-danger">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="12" cy="12" r="10"></circle>
                <line x1="12" y1="8" x2="12" y2="12"></line>
                <line x1="12" y1="16" x2="12.01" y2="16"></line>
            </svg>
            <?= htmlspecialchars($error) ?>
        </div>
    <?php endif; ?>

<?php $workflowTabs = ['overview' => 'Overview', 'schedule' => 'Recruitment Itinerary', 'exam' => 'Faculty Examination', 'history' => 'Activity & History']; $workflowDefaultTab = $isHR?'schedule':'exam'; $workflowErrorTab = !empty($error) ? (str_starts_with((string)($_POST['form_action']??''),'hr_exam_')?'schedule':'exam') : ''; ?>
<?php $workflowDecisionPageEnabled = $process['current_stage'] === 'hr_processing'; $workflowTabsRenderPart = 'context'; include __DIR__ . '/../../app/views/components/workflow-review-tabs.php'; unset($workflowTabsRenderPart); ?>
<?php include __DIR__ . '/../../app/views/components/workflow-pipeline.php'; ?>
<?php $workflowTabsRenderPart = 'tabs'; include __DIR__ . '/../../app/views/components/workflow-review-tabs.php'; unset($workflowTabsRenderPart); ?>
<section class="m5-workflow-panel" id="m5-workflow-panel-overview" data-workflow-panel="overview" role="tabpanel" aria-labelledby="m5-workflow-tab-overview">
        <div class="m5-card">
            <div class="m5-card-header">
                <div class="d-flex align-items-center gap-3">
                    <div class="u-ex-7ed122d9b7">
                        <?= $initials ?>
                    </div>
                    <div>
                        <h3 class="m5-card-title"><?= htmlspecialchars($process['first_name'] . ' ' . $process['last_name']) ?></h3>
                        <span class="u-ex-3388a8d530">Applicant ID: #APP-<?= str_pad((string)$process['applicant_id'], 4, '0', STR_PAD_LEFT) ?></span>
                    </div>
                </div>
                <span class="m5-badge"><?= htmlspecialchars(statusLabel($process['current_stage'])) ?></span>
            </div>

            <!-- Detailed Info Grid -->
            <div class="m5-info-grid">
                <div class="m5-info-item">
                    <span class="m5-info-label">Target Position</span>
                    <span class="m5-info-value"><?= htmlspecialchars($process['position_name']) ?></span>
                </div>
                <div class="m5-info-item">
                    <span class="m5-info-label">Academic Department</span>
                    <span class="m5-info-value"><?= htmlspecialchars($process['department_name']) ?></span>
                </div>
                <div class="m5-info-item">
                    <span class="m5-info-label">Document Compliance</span>
                    <span class="m5-info-value">
                        <?php 
                        $verified = (int)$documents['verified_documents'];
                        $total = (int)$documents['total_documents'];
                        ?>
                        <span class="<?= $verified > 0 && $verified === $total ? 'ex-color-green' : 'ex-color-dark' ?>">
                            <?= $verified ?> verified
                        </span>
                        <span class="u-ex-fb9384643b"> / <?= $total ?> total</span>
                    </span>
                </div>
                <div class="m5-info-item">
                    <span class="m5-info-label">MAQ Comparison</span>
                    <span class="m5-info-value">
                        <?php if ($assessment): ?>
                            <span class="<?= (int)$assessment['matched_count'] === (int)$assessment['required_count'] ? 'ex-color-green' : 'ex-color-amber' ?>">
                                <?= (int)$assessment['matched_count'] ?> / <?= (int)$assessment['required_count'] ?> matched
                            </span>
                            <?php if ((int)$assessment['matched_count'] !== (int)$assessment['required_count']): ?>
                                <small class="u-ex-064028e7a7">&bull; <?= max(0, (int)$assessment['required_count'] - (int)$assessment['matched_count']) ?> missing</small>
                            <?php endif; ?>
                        <?php else: ?>
                            <span class="u-ex-fb9384643b">Not assessed</span>
                        <?php endif; ?>
                    </span>
                </div>
            </div>
        </div>
</section>

<section class="m5-workflow-panel" id="m5-workflow-panel-schedule" data-workflow-panel="schedule" role="tabpanel" aria-labelledby="m5-workflow-tab-schedule">
<?php include __DIR__ . '/../../app/views/components/recruitment-itinerary.php'; ?>
</section>

<section class="m5-workflow-panel" id="m5-workflow-panel-exam" data-workflow-panel="exam" role="tabpanel" aria-labelledby="m5-workflow-tab-exam">
<?php include __DIR__ . '/../../app/views/components/faculty-examination.php'; ?>
</section>

<section class="m5-workflow-panel" id="m5-workflow-panel-history" data-workflow-panel="history" role="tabpanel" aria-labelledby="m5-workflow-tab-history">
<div class="m5-card">
            <div class="m5-card-header">
                <h3 class="m5-card-title">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="12" cy="12" r="10"></circle>
                        <polyline points="12 6 12 12 16 14"></polyline>
                    </svg>
                    Workflow History
                </h3>
                <span class="m5-sub-badge"><?= count($history) ?> <?= count($history) === 1 ? 'Action' : 'Actions' ?></span>
            </div>

            <?php if (empty($history)): ?>
                <div class="m5-history-empty">
                    <div class="m5-history-empty-icon">
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="12" cy="12" r="10"></circle>
                            <polyline points="12 6 12 12 16 14"></polyline>
                        </svg>
                    </div>
                    <div class="u-ex-c3531913c1">No History Recorded Yet</div>
                    <div class="u-ex-a19b3e9def">
                        Actions and endorsements taken during the hiring workflow will appear here in chronological order.
                    </div>
                </div>
            <?php else: ?>
                <div class="m5-timeline">
                    <?php foreach ($history as $act): ?>
                        <div class="m5-timeline-item">
                            <div class="m5-timeline-dot"></div>
                            <div class="m5-tl-header">
                                <strong><?= htmlspecialchars($act['action']) ?></strong>
                                <span class="m5-tl-date"><?= htmlspecialchars(date('M d, Y · h:i A', strtotime($act['created_at']))) ?></span>
                            </div>
                            <div class="m5-tl-by">
                                By: <strong><?= htmlspecialchars($act['first_name'] . ' ' . $act['last_name']) ?></strong>
                            </div>
                            <?php if (!empty($act['remarks'])): ?>
                                <div class="m5-tl-remarks">
                                    <?= nl2br(htmlspecialchars($act['remarks'])) ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
</section>
<?php $workflowTabsRenderPart = 'decision'; include __DIR__ . '/../../app/views/components/workflow-review-tabs.php'; unset($workflowTabsRenderPart); ?>



</div>
</main>

<script defer src="<?= htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8') ?>/public/assets/js/workflow-review-tabs.js"></script>
<script src="<?= BASE_URL ?>/public/assets/js/phase3-reason.js" defer></script>
<script src="<?= BASE_URL ?>/public/assets/js/faculty-examination.js?v=1" defer></script>
<?php include __DIR__ . '/../../app/views/layouts/footer.php'; ?>
