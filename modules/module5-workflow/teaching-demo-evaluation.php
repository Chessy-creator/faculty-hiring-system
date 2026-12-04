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
require_once __DIR__ . '/../../app/services/DemoTeachingRubric.php';

RoleMiddleware::allow('Program Head','Academic Head','HR','Seasoned Faculty');
$db = Database::getConnection(); 
$workflowModel = new Workflow($db); 
$demoModel = new TeachingDemo($db); 
$workflowService = new WorkflowService($db);
$processId = (int)($_GET['id'] ?? 0); 
$process = $workflowModel->getHiringProcessById($processId);
if (!$process) {
    $_SESSION['flash_error'] = 'Hiring process record not found.';
    header('Location: hiring-process.php');
    exit;
}
requireRecordAccess(canViewProcess($db, $processId));
$demo = $demoModel->getByProcessId($processId); 
$criteria = $demoModel->getActiveCriteria($demo ? (int)$demo['id'] : null);
$criterionGroups = DemoTeachingRubric::grouped($criteria);
$programHeads = $demo ? Phase2Policy::members($db,(int)$demo['id']) : [];
$guestSlots = $demo ? GuestDemoPanel::slots($db,(int)$demo['id']) : [];
$uid=(int)getCurrentUserId();
$canEvaluate=$demo && Phase2Policy::assigned($db,(int)$demo['id'],$uid);
$canManagePanel=Phase2Policy::can($db,$uid,'manage_panel');
$evaluations = $demo ? $demoModel->getProgramHeadEvaluations((int)$demo['id']) : [];
$evaluationByUser = [];
foreach ($evaluations as $evaluation) { if($evaluation['evaluator_id']!==null) $evaluationByUser[(int)$evaluation['evaluator_id']] = $evaluation; }
$requiredEvaluations = $demo ? Phase2Policy::count($db,(int)$demo['id']) : 3;
$submittedEvaluations = count($evaluations);
$myEvaluation = $demo ? $demoModel->getEvaluation((int)$demo['id'], getCurrentUserId() ?? 0) : null;
// Display the rescheduling handler's result after returning to this panel page.
$error = $_SESSION['flash_error'] ?? null;
$successMessage = $_SESSION['flash_success'] ?? null;
unset($_SESSION['flash_error'], $_SESSION['flash_success']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken($_POST['_csrf_token'] ?? null);
    if (($_POST['form_action']??'')==='panel') {
        $result=$workflowService->configureDemoPanel($processId,$uid,(array)($_POST['members']??[]),(string)($_POST['reason']??''),(filter_var($_POST['guest_count']??0,FILTER_VALIDATE_INT)!==false ? (int)($_POST['guest_count']??0) : -1),($_POST['renew_guest_link']??'')==='1');
    } else $result = $workflowService->submitTeachingDemoEvaluation($processId, getCurrentUserId() ?? 0, $_POST['scores'] ?? [], trim($_POST['recommendation'] ?? ''), trim($_POST['remarks'] ?? ''), '');
    if ($result['success']) {
        $_SESSION['flash_success'] = $result['message'] ?? (($_POST['form_action']??'')==='panel' ? 'Evaluator panel saved successfully.' : 'Teaching demo evaluation recorded successfully.');
        header('Location: '.(($_POST['form_action']??'')==='panel' ? 'teaching-demo-evaluation.php?id='.$processId.'&panel=1' : 'hiring-process.php'));
        exit;
    }
    $error = $result['message'];
}

$scheduleBlock = ($demo && $process['current_stage'] === 'teaching_demo' && $demo['status'] === 'scheduled' && !$myEvaluation && $canEvaluate)
    ? $workflowService->demoScheduleBlockReason($processId, $demo['scheduled_at'] ?? null) : null;
$history = hasRole('Seasoned Faculty')?[]:$workflowModel->getWorkflowHistory($processId);
$pageTitle = 'Teaching Demo Evaluation';
$extraCss = ['module5.css', 'workflow-presentation.css', 'virtual-arrangement.css', 'workflow-review-tabs.css', 'phase3-applicant-status.css', 'demo-teaching-form.css','evaluation-rubrics.css','guest-demo.css','evaluation-decision.css'];

include __DIR__ . '/../../app/views/layouts/header.php';
include __DIR__ . '/../../app/views/layouts/navbar.php';
include __DIR__ . '/../../app/views/layouts/sidebar.php';

$initials = strtoupper(substr($process['first_name'] ?? 'A', 0, 1) . substr($process['last_name'] ?? 'P', 0, 1));
?>

<main class="main-content m5-page-wrapper">
<div class="container-fluid">
    <?php include __DIR__ . '/../../app/views/components/applicant-context.php'; ?>

    <div class="section-toolbar">
        <div>
            <h2><?= htmlspecialchars($pageTitle) ?></h2>
            <p class="u-ex-2f6dec7fc3">Score candidate demonstration performance across institutional rubric criteria and record panel recommendations.</p>
        </div>
        <a href="hiring-process.php" class="m5-btn m5-btn-secondary">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <line x1="19" y1="12" x2="5" y2="12"></line>
                <polyline points="12 19 5 12 12 5"></polyline>
            </svg>
            Back to Workflow Queue
        </a>
    </div>

    

    <?php if (!empty($successMessage)): ?>
        <div class="m5-alert m5-alert-success" role="status">
            <?= htmlspecialchars($successMessage, ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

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

<?php $workflowTabs = ['overview' => 'Overview', 'schedule' => 'Recruitment Itinerary', 'evaluation' => 'Evaluation', 'panel' => 'Panel Progress', 'history' => 'Activity & History']; if(hasRole('Seasoned Faculty'))unset($workflowTabs['history']); $workflowErrorTab = !empty($error) ? 'evaluation' : ''; ?>
<?php $workflowDecisionPageEnabled = in_array($process['current_stage'], ['teaching_demo','program_head_review'], true); $workflowTabsRenderPart = 'context'; include __DIR__ . '/../../app/views/components/workflow-review-tabs.php'; unset($workflowTabsRenderPart); ?>
<?php if (!hasRole('Seasoned Faculty')) include __DIR__ . '/../../app/views/components/workflow-pipeline.php'; ?>
<?php include __DIR__.'/../../app/views/components/phase2-bypass.php'; ?>
<?php if($demo && $canManagePanel && $process['current_stage']==='teaching_demo') include __DIR__.'/../../app/views/components/phase2-panel.php'; ?>
<?php $workflowTabsRenderPart = 'tabs'; include __DIR__ . '/../../app/views/components/workflow-review-tabs.php'; unset($workflowTabsRenderPart); ?>
<section class="m5-workflow-panel" id="m5-workflow-panel-overview" data-workflow-panel="overview" role="tabpanel" aria-labelledby="m5-workflow-tab-overview">
<div class="m5-card">
    <div class="m5-card-header"><h3 class="m5-card-title">Teaching Demonstration Summary</h3></div>
    <div class="m5-info-grid">
        <div class="m5-info-item"><span class="m5-info-label">Position</span><span class="m5-info-value"><?= htmlspecialchars($process['position_name']) ?></span></div>
        <div class="m5-info-item"><span class="m5-info-label">Scheduled Session</span><span class="m5-info-value"><?= $demo && !empty($demo['scheduled_at']) ? htmlspecialchars(date('M d, Y · h:i A', strtotime($demo['scheduled_at']))) : 'Not scheduled' ?></span></div>
        <div class="m5-info-item"><span class="m5-info-label">Demonstration Topic</span><span class="m5-info-value"><?= htmlspecialchars(($demo['subject_name'] ?? '') ?: 'Applicant-selected topic within the subject area') ?></span></div>
        <div class="m5-info-item"><span class="m5-info-label">Panel Progress</span><span class="m5-info-value"><?= min($submittedEvaluations, $requiredEvaluations) ?> / <?= $requiredEvaluations ?> submitted</span></div>
    </div>
</div>
</section>

<section class="m5-workflow-panel" id="m5-workflow-panel-schedule" data-workflow-panel="schedule" role="tabpanel" aria-labelledby="m5-workflow-tab-schedule">
<?php if (($process['current_stage']??'')==='teaching_demo' && !hasRole('Seasoned Faculty')): $virtualStage='teaching_demo'; include __DIR__.'/../../app/views/components/virtual-arrangement.php'; endif; ?>
<?php if(hasRole('Seasoned Faculty')): ?><div class="m5-card">Scheduled session: <?=htmlspecialchars((string)($demo['scheduled_at']??'Pending'))?></div><?php endif; ?>
<?php if (($process['current_stage'] ?? '') !== 'teaching_demo'): ?>
<div class="m5-card"><p>The Teaching demonstration schedule can no longer be changed at this stage. Review the recorded actions in Activity &amp; History.</p></div>
<?php endif; ?>
</section>

<section class="m5-workflow-panel" id="m5-workflow-panel-evaluation" data-workflow-panel="evaluation" role="tabpanel" aria-labelledby="m5-workflow-tab-evaluation">
<?php $toolStage='teaching_demo'; include __DIR__.'/../../app/views/components/phase2-tool-links.php'; ?>
<div class="m5-card">
    <div class="m5-card-header"><div><h3 class="m5-card-title">Individual Demo Teaching Evaluation</h3><p class="m5-demo-form-intro">Complete the official paper-form criteria using an electronic rating matrix.</p></div><span class="m5-badge"><?= htmlspecialchars(statusLabel($process['current_stage'])) ?></span></div>
    <?php if ($demo && ($process['current_stage'] !== 'teaching_demo' || $demo['status'] !== 'scheduled' || $myEvaluation || !$canEvaluate || $scheduleBlock !== null)): ?>
        <div class="m5-demo-info-card">Scheduled session: <?= htmlspecialchars(date('M d, Y · h:i A', strtotime($demo['scheduled_at']))) ?> &middot; <?= htmlspecialchars($demo['subject_name'] ?: 'Applicant-selected topic') ?></div>
    <?php endif; ?>

            <!-- Evaluation Rubric Form -->
            <?php if ($process['current_stage'] === 'teaching_demo' && $demo && $demo['status'] === 'scheduled' && !$myEvaluation && $canEvaluate && $scheduleBlock === null): ?>
                <?php include __DIR__.'/../../app/views/components/teaching-demo-form.php'; ?>
            <?php else: ?>
                <div class="m5-alert m5-alert-secondary mt-4">
                    <?php if ($myEvaluation): ?>Your individual evaluation has already been submitted. It cannot be submitted a second time. The shared demo remains open until all required evaluators have submitted.<?php elseif ($scheduleBlock !== null): ?><?= htmlspecialchars($scheduleBlock, ENT_QUOTES, 'UTF-8') ?><?php else: ?>Scoring is unavailable until this demo is scheduled and you are an authorized assigned evaluator.<?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
</section>

<section class="m5-workflow-panel" id="m5-workflow-panel-panel" data-workflow-panel="panel" role="tabpanel" aria-labelledby="m5-workflow-tab-panel">
<div class="m5-card">
            <div class="m5-card-header">
                <h3 class="m5-card-title">Evaluation Panel Progress</h3>
                <span class="m5-sub-badge"><?= min($submittedEvaluations, $requiredEvaluations) ?>/<?= $requiredEvaluations ?> Submitted</span>
            </div>
            <p class="u-ex-139a422745">Each assigned evaluator submits one independent assessment. The stage advances when the required panel submissions are complete.</p>
            <?php foreach ($programHeads as $head): $headId = (int)$head['id']; $headEvaluation = $evaluationByUser[$headId] ?? null; ?>
                <div class="m5-info-item u-ex-fdf33f2304">
                    <span class="m5-info-label"><?= htmlspecialchars($head['first_name'] . ' ' . $head['last_name']) ?></span>
                    <span class="m5-info-value"><?= $headEvaluation ? 'Evaluation submitted' : 'Pending evaluation' ?><?= $headId === (int)(getCurrentUserId() ?? 0) ? ' (you)' : '' ?></span>
                </div>
            <?php endforeach; ?>
            <?php foreach($guestSlots as $index=>$guest): ?>
                <div class="m5-info-item u-ex-fdf33f2304">
                    <span class="m5-info-label"><?=htmlspecialchars($guest['guest_evaluator_name'] ?: 'Guest Evaluator '.($index+1))?></span>
                    <span class="m5-info-value"><?=$guest['evaluation_id']?'Evaluation submitted':($guest['is_expired']?'Pending — link expired':'Pending evaluation')?></span>
                </div>
            <?php endforeach; ?>
            <?php if (!Phase2Policy::skipped($db,$processId,'teaching_demo') && $submittedEvaluations >= $requiredEvaluations):
                $scoreTotal = 0.0; $recommendations = []; foreach ($evaluations as $ev) { $scoreTotal += (float)$ev['overall_score']; $recommendations[] = $ev['recommendation']; }
                $averageScore = $submittedEvaluations ? $scoreTotal / $submittedEvaluations : 0;
                $criterionAverages = $demoModel->getConsolidatedCriterionScores((int)$demo['id']);
            ?>
                <div class="m5-alert m5-alert-success mt-3">
                    <strong>Consolidated overall score:</strong> <?= number_format($averageScore, 2) ?> average / 100 across the recorded individual evaluations.
                </div>
                <h4 class="u-ex-1b0f4999d2">Consolidated Rubric Averages</h4>
                <?php foreach ($criterionAverages as $criterionAverage): ?>
                    <div class="m5-info-item u-ex-fdf33f2304"><span class="m5-info-label"><?= htmlspecialchars($criterionAverage['criterion_name']) ?></span><span class="m5-info-value"><?= ($criterionAverage['average_score'] === null ? 'N/A' : number_format((float)$criterionAverage['average_score'], 2)) ?> / <?= number_format((float)$criterionAverage['max_score'], 2) ?></span></div>
                <?php endforeach; ?>
                <?php foreach ($evaluations as $ev): ?>
                    <div class="m5-rubric-card">
                        <div class="m5-rubric-header"><span class="m5-rubric-title"><?= htmlspecialchars($ev['evaluator_fname'] . ' ' . $ev['evaluator_lname']) ?></span><span class="m5-rubric-max">Score: <?= number_format((float)$ev['overall_score'], 2) ?> / 100</span></div>
                        <div><strong>Recommendation:</strong> <?= htmlspecialchars(['recommended' => 'Highly Recommended', 'pending' => 'Conditionally Recommended', 'not_recommended' => 'Not Recommended'][$ev['recommendation']] ?? ucwords(str_replace('_', ' ', $ev['recommendation']))) ?></div>
                        <?php if (!empty($ev['remarks'])): ?><p class="u-ex-f5e27e1e01"><?= htmlspecialchars($ev['remarks']) ?></p><?php endif; ?>
                    </div>
                <?php endforeach; ?>
                <p class="u-ex-c3694aa4ee">Individual recommendations remain separate. The system does not apply a majority-vote or automatic pass/fail rule.</p>
            <?php endif; ?>
        </div>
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
                    <?php foreach (hasRole('Seasoned Faculty')?[]:$history as $act): ?>
                        <div class="m5-timeline-item">
                            <div class="m5-timeline-dot"></div>
                            <div class="m5-tl-header">
                                <strong><?= htmlspecialchars(ucwords(strtolower(str_replace('_', ' ', $act['action'])))) ?></strong>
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

<script defer src="<?= htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8') ?>/public/assets/js/official-demo-progress.js"></script>
<script defer src="<?=htmlspecialchars(BASE_URL,ENT_QUOTES)?>/public/assets/js/guest-demo.js"></script>

<script defer src="<?= htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8') ?>/public/assets/js/workflow-review-tabs.js"></script>
<?php include __DIR__ . '/../../app/views/layouts/footer.php'; ?>

