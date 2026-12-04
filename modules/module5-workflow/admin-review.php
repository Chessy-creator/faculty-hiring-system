<?php
require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers/auth.php';
require_once __DIR__ . '/../../app/helpers/access.php';
require_once __DIR__ . '/../../app/helpers/csrf.php';
require_once __DIR__ . '/../../app/middleware/RoleMiddleware.php';
require_once __DIR__ . '/../../app/models/Workflow.php';
require_once __DIR__ . '/../../app/models/VirtualArrangement.php';
require_once __DIR__ . '/../../app/models/TeachingDemo.php';
require_once __DIR__ . '/../../app/services/WorkflowService.php';
require_once __DIR__ . '/../../app/services/ExceptionalManualEvaluationGate.php';

RoleMiddleware::allow('School Administrator');
$db = Database::getConnection(); 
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
$assessment = $workflowModel->getLatestAssessmentByApplicationId((int)$process['application_id']); 
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form_action'] ?? '') !== 'save_virtual_arrangement') {
    verifyCsrfToken($_POST['_csrf_token'] ?? null);
    $decision = trim($_POST['decision'] ?? '');
    $meetingGate=(new VirtualArrangement($db))->get($processId,'school_administration_interview');
    $meetingReady=ExceptionalManualEvaluationGate::available($db,$processId,$meetingGate);
    $result = $meetingReady ? $workflowService->submitAdminFinalDecision($processId, getCurrentUserId() ?? 0, $decision, trim($_POST['remarks'] ?? ''), '', $_POST['interview_scores'] ?? [], $_POST['interview_comments'] ?? []) : ['success'=>false,'message'=>'Interview results can only be recorded at or after the scheduled interview time. Save an interview schedule first.'];
    if ($result['success']) {
        $_SESSION['flash_success'] = $decision === 'approved' ? 'Applicant approved and converted to active faculty.' : ($decision === 'pull' ? 'Applicant placed on PULL/reserved status.' : 'Applicant denied.');
        if (!empty($result['notification_warning'])) $_SESSION['flash_warning'] = $result['notification_warning'];
        header('Location: hiring-process.php');
        exit;
    }
    $error = $result['message'];
}

$vacancyMatch = null;
if (($process['current_stage'] ?? '') === 'school_administration_interview') {
    $vacancyQuery = $db->prepare('SELECT position_id, vacancy_id FROM applications WHERE id = ? LIMIT 1');
    $vacancyQuery->execute([(int)$process['application_id']]);
    $linkedApplication = $vacancyQuery->fetch(PDO::FETCH_ASSOC);
    if ($linkedApplication) {
        $choices = VacancyAutoAssignmentService::availableForPosition($db, (int)$linkedApplication['position_id']);
        $vacancyMatch = VacancyAutoAssignmentService::assess($choices,
            !empty($linkedApplication['vacancy_id']) ? (int)$linkedApplication['vacancy_id'] : null);
    }
}
$history = $workflowModel->getWorkflowHistory($processId);
$pageTitle = 'School Administration Interview & Final Decision';
$extraCss = ['module5.css', 'workflow-presentation.css', 'virtual-arrangement.css', 'official-evaluations.css','evaluation-rubrics.css', 'workflow-review-tabs.css', 'phase3-applicant-status.css', 'evaluation-decision.css'];

$virtualStage='school_administration_interview'; $virtualHandleOnly=true;
include __DIR__.'/../../app/views/components/virtual-arrangement.php';
unset($virtualHandleOnly);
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
            <p class="u-ex-2f6dec7fc3">Conduct the School Administration interview and record the final hiring decision.</p>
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

    <?php $workflowTabs = ['overview' => 'Overview', 'schedule' => 'Interview Schedule', 'decision' => 'Final Evaluation & Decision', 'history' => 'Activity & History']; $workflowErrorTab = !empty($error) ? 'decision' : ''; ?>
<?php $workflowDecisionPageEnabled = in_array($process['current_stage'], ['school_administration_interview','admin_review'], true); $workflowTabsRenderPart = 'context'; include __DIR__ . '/../../app/views/components/workflow-review-tabs.php'; unset($workflowTabsRenderPart); ?>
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
                <div class="m5-info-item">
                    <span class="m5-info-label">Authorization Stage</span>
                    <span class="m5-info-value u-ex-8be10f85d8">
                        <?= htmlspecialchars(statusLabel($process['current_stage'])) ?>
                    </span>
                </div>
            </div>
        </div>
</section>

<section class="m5-workflow-panel" id="m5-workflow-panel-schedule" data-workflow-panel="schedule" role="tabpanel" aria-labelledby="m5-workflow-tab-schedule">
<?php if(($process['current_stage']??'')==='school_administration_interview'): $virtualStage='school_administration_interview'; include __DIR__.'/../../app/views/components/virtual-arrangement.php'; endif; ?>
<?php if (($process['current_stage'] ?? '') !== 'school_administration_interview'): ?>
<div class="m5-card"><p>The School Administration interview schedule can no longer be changed at this stage. Review the recorded actions in Activity &amp; History.</p></div>
<?php endif; ?>
</section>

<section class="m5-workflow-panel" id="m5-workflow-panel-decision" data-workflow-panel="decision" role="tabpanel" aria-labelledby="m5-workflow-tab-decision">
<?php $toolStage='school_administration_interview'; include __DIR__.'/../../app/views/components/phase2-tool-links.php'; ?>
<div class="m5-card"><div class="m5-card-header"><h3 class="m5-card-title">School Administration Interview &amp; Final Decision</h3></div>
<?php if ($vacancyMatch === 'selection_required' || $vacancyMatch === 'invalid'): ?>
    <div class="m5-alert m5-alert-secondary">
        <?php if ($vacancyMatch === 'selection_required'): ?>
            More than one unfilled vacancy matches this applicant's position. HR must select the correct staffing vacancy before final hiring approval.
        <?php else: ?>
            The previously linked vacancy has no remaining available slots or is no longer valid. HR must correct the vacancy link before final hiring approval.
        <?php endif; ?>
        <a href="<?= BASE_URL ?>/modules/module2-profile/applicant-view.php?id=<?= (int)$process['applicant_id'] ?>">Open applicant profile</a>
    </div>
<?php elseif ($vacancyMatch === 'automatic'): ?>
    <div class="m5-alert m5-alert-secondary">One unfilled staffing vacancy matches this position. Approval will automatically link it and record subject coverage.</div>
<?php endif; ?>

            <!-- Final Decision Form -->
            <?php if ($process['current_stage'] === 'school_administration_interview'): ?>
                <?php $meetingGate=(new VirtualArrangement($db))->get($processId,'school_administration_interview'); $meetingReady=ExceptionalManualEvaluationGate::available($db,$processId,$meetingGate); if(!$meetingReady): ?><div class="m5-alert m5-alert-secondary">Interview evaluation becomes available at the scheduled interview date and time. Save the arrangement first.</div><?php else: ?>
                <?php if (ExceptionalManualEvaluationGate::manualTestingException($db,$processId,$meetingGate)): ?>
                    <div class="m5-alert m5-alert-secondary">Developer testing mode: this exceptional manual registration has no School Administration interview itinerary. The evaluation is temporarily available without a scheduled time. Normal scheduling requirements resume when testing mode expires.</div>
                <?php endif; ?>
                <form method="post" class="m5-form" data-validation-after-edit>
                    <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">

                    <?php include __DIR__.'/../../app/views/components/interview-rating.php'; ?><?php
$evaluationDecision = [
    'id' => 'sa-interview', 'field' => 'decision',
    'title' => 'Final Hiring Decision & Remarks', 'label' => 'Final Hiring Decision',
    'placeholder' => 'Select final decision',
    'options' => [
        'approved' => 'Approve & Hire',
        'pull' => 'PULL / Reserve Applicant',
        'denied' => 'Deny Application',
    ],
    'remarks_label' => 'Interview / Final Decision Remarks / Reason for Rejection', 'remarks_required' => true,
    'remarks_placeholder' => 'Record final decision remarks or the reason for rejection...',
    'outcomes' => [
        'Approve & Hire' => 'Approve the application and create an active faculty record.',
        'PULL / Reserve Applicant' => 'Place the applicant on reserved status.',
        'Deny Application' => 'Reject applicant and send the rejection email.',
    ],
    'submit' => 'Record Final Decision',
];
include __DIR__ . '/../../app/views/components/evaluation-decision.php';
?>
                </form><?php endif; ?>
            <?php else: ?>
                <div class="m5-alert m5-alert-secondary mt-4">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="12" cy="12" r="10"></circle>
                        <line x1="12" y1="16" x2="12" y2="12"></line>
                        <line x1="12" y1="8" x2="12.01" y2="8"></line>
                    </svg>
                    Final decision is unavailable because the applicant is not currently at the School Administration Interview stage.
                </div>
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
                    Complete Workflow Audit Trail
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
<?php include __DIR__ . '/../../app/views/layouts/footer.php'; ?>
