<?php
require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers/auth.php';
require_once __DIR__ . '/../../app/helpers/csrf.php';
require_once __DIR__ . '/../../app/helpers/access.php';
require_once __DIR__ . '/../../app/helpers/applicant_decision.php';
require_once __DIR__ . '/../../app/services/WorkflowOutcomeNotificationService.php';
require_once __DIR__ . '/../../app/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../../app/models/Workflow.php';
require_once __DIR__ . '/../../app/helpers/workflow_status.php';

AuthMiddleware::check();
checkRole(['HR','Program Head','Academic Head','School Administrator','Seasoned Faculty']);

$db = Database::getConnection();
$outcomeNotifications = new WorkflowOutcomeNotificationService($db);
// Only controlled notification recovery is allowed here; never repeat the final decision.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form_action'] ?? '') === 'retry_workflow_outcome') {
    verifyCsrfToken($_POST['_csrf_token'] ?? null);
    if (!hasRole('HR','Program Head','Academic Head','School Administrator')) { http_response_code(403); exit('Access denied.'); }
    $retryId = (int)($_POST['process_id'] ?? 0);
    try {
        if ($retryId < 1) throw new RuntimeException('Invalid hiring process.');
        if (!hasRole('HR')) {
            $intent = $outcomeNotifications->intent($retryId);
            $permitted = $intent && ($intent['outcome'] === 'direct_denied' || (hasRole('Academic Head') && $intent['outcome'] === 'academic_head_denied'));
            if (!$permitted || (int)$intent['performed_by'] !== (int)getCurrentUserId()) throw new RuntimeException('You may recover only your own authorized rejection notice.');
        }
        $_SESSION['flash_success'] = $outcomeNotifications->sendPending($retryId, (int)(getCurrentUserId() ?? 0));
    } catch (Throwable $e) {
        $_SESSION['flash_warning'] = $e->getMessage();
    }
    header('Location: hiring-process.php?stage=' . urlencode((string)($_POST['stage_filter'] ?? '')));
    exit;
}
$workflowModel = new Workflow($db);
$user = getCurrentUser() ?? [];
$normalizedRole = normalizeRoleName($user['role_name'] ?? '');
$userDept = $user['department_id'] ?? null;
$deptFilter = null; // Filter against authoritative department assignments below.

$allowedStages = ['hr_processing','teaching_demo','program_head_initial_interview','academic_head_interview','school_administration_interview','approved','denied','pull','dormant','pending_resumption'];
$stageFilter = hasRole('Seasoned Faculty')?'teaching_demo':($_GET['stage']??null);
if(hasRole('Seasoned Faculty'))$allowedStages=['teaching_demo'];
if ($stageFilter !== null && !in_array($stageFilter, $allowedStages, true)) {
    $stageFilter = null;
}
$processes = $workflowModel->getFilteredProcesses($stageFilter, $deptFilter);
require_once __DIR__.'/../../app/services/DashboardWorkflowRead.php';
$processes = DashboardWorkflowRead::visibleRows($db,$processes);
// Match the dashboard counts without hiding historical records from the ordinary workflow list.
if(($_GET['dashboard_current']??'')==='1') $processes=DashboardWorkflowRead::currentRows($processes);

require_once __DIR__.'/../../app/services/ExamEvaluatorPolicy.php';
// All Program Heads may monitor scheduled, ungraded examinations. Assignment still controls writes.
// Accept the former dashboard URL as well, so bookmarked monitoring links continue to work.
$pendingExamFilter = $stageFilter==='hr_processing' && $normalizedRole==='program head'
    && (($_GET['pending_exam']??'')==='1' || ($_GET['assigned_exam']??'')==='1');
$pendingExamsById = [];
if ($normalizedRole==='program head' && ($stageFilter===null || $stageFilter==='hr_processing')) {
    foreach (ExamEvaluatorPolicy::pending($db) as $pendingExam) {
        $pendingExamsById[(int)$pendingExam['id']] = $pendingExam;
    }
}
if ($pendingExamFilter) {
    $processes=array_values(array_filter($processes,static fn($row)=>isset($pendingExamsById[(int)$row['id']])));
}
// Dashboard filters are read-only and reuse the same assignment rules as the cards.
$dashboardQueue=(string)($_GET['dashboard_queue']??'');
if(in_array($dashboardQueue,['personal','demo','review'],true) && in_array($normalizedRole,['program head','academic head'],true) && ($dashboardQueue!=='review'||$normalizedRole==='academic head')){
    require_once __DIR__.'/../../app/services/DashboardWorkflowRead.php';
    $tasks=DashboardWorkflowRead::classify($db,$processes,(int)getCurrentUserId(),$normalizedRole==='academic head' && $dashboardQueue==='review');
    $processes=array_values($tasks[$dashboardQueue]);
} elseif($dashboardQueue==='hr_schedule' && in_array($normalizedRole,['hr','human resources'],true) && $stageFilter==='hr_processing'){
    require_once __DIR__.'/../../app/services/DashboardWorkflowRead.php';
    $processes=DashboardWorkflowRead::hrScheduling($db,$processes);
} else $dashboardQueue='';
$stageRoles = [
    'hr_processing' => 'hr',
    'program_head_review' => 'program head',
    'teaching_demo' => 'program head',
    'program_head_initial_interview' => 'program head',
    'academic_head_interview' => 'academic head',
    'school_administration_interview' => 'school administrator',
];
$stagePageMap = [
    'hr_processing' => 'hr-review.php',
    'program_head_review' => 'teaching-demo-evaluation.php',
    'teaching_demo' => 'teaching-demo-evaluation.php',
    'program_head_initial_interview' => 'program-head-interview.php',
    'academic_head_interview' => 'academic-head-review.php',
    'school_administration_interview' => 'admin-review.php',
];

$pageTitle = 'Faculty Hiring Workflow & Evaluation';
$extraCss = ['module5.css', 'workflow-presentation.css'];

include __DIR__ . '/../../app/views/layouts/header.php';
include __DIR__ . '/../../app/views/layouts/navbar.php';
include __DIR__ . '/../../app/views/layouts/sidebar.php';
?>

<main class="main-content m5-page-wrapper">
<div class="container-fluid">
    <div class="section-toolbar">
        <div>
            <h2><?= htmlspecialchars($pageTitle) ?></h2>
            <p class="workflow-queue-description"><?= $dashboardQueue ? htmlspecialchars(match($dashboardQueue){'personal'=>'Your assigned unfinished evaluations and interviews.','demo'=>'Your assigned unfinished demo evaluations.','review'=>'Evaluator assignments requiring review.','hr_schedule'=>'Initial recruitment arrangements awaiting scheduling.',default=>''}) : ($pendingExamFilter ? 'All pending faculty examinations across departments. Only the assigned Program Head can record results or request examination rescheduling.' : 'Monitor candidate progression, authorize stage transitions, and record evaluations across institutional review phases.') ?></p>
        </div>
        <div class="d-flex align-items-center gap-2">
            <span class="workflow-queue-count">
                <?= count($processes) ?> <?= count($processes) === 1 ? 'Candidate in Queue' : 'Candidates in Queue' ?>
            </span>
        </div>
    </div>

    <?php if (!empty($_SESSION['flash_success'])): ?>
        <div class="m5-alert m5-alert-success">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
                <polyline points="22 4 12 14.01 9 11.01"></polyline>
            </svg>
            <?= htmlspecialchars($_SESSION['flash_success']); unset($_SESSION['flash_success']); ?>
        </div>
    <?php endif; ?>

    <?php if (!empty($_SESSION['flash_error'])): ?>
        <div class="m5-alert m5-alert-danger">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="12" cy="12" r="10"></circle>
                <line x1="12" y1="8" x2="12" y2="12"></line>
                <line x1="12" y1="16" x2="12.01" y2="16"></line>
            </svg>
            <?= htmlspecialchars($_SESSION['flash_error']); unset($_SESSION['flash_error']); ?>
        </div>
    <?php endif; ?>

    <?php if (!empty($_SESSION['flash_warning'])): ?>
        <div class="m5-alert m5-alert-secondary" role="status">
            <?= htmlspecialchars((string)$_SESSION['flash_warning'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); unset($_SESSION['flash_warning']); ?>
        </div>
    <?php endif; ?>

    <!-- Stage Filtering Tabs -->
    <div class="m5-tabs-container">
        <a href="hiring-process.php" class="m5-tab-btn <?= $stageFilter === null ? 'active' : '' ?>">All Stages</a>
        <?php foreach ($allowedStages as $stage): ?>
            <a href="hiring-process.php?stage=<?= urlencode($stage) ?>" class="m5-tab-btn <?= $stageFilter === $stage ? 'active' : '' ?>">
                <?= htmlspecialchars(statusLabel($stage)) ?>
            </a>
        <?php endforeach; ?>
    </div>

    <!-- Candidate Processes Table -->
    <div class="m5-card workflow-queue-card">
        <div class="table-responsive">
            <table class="m5-table">
                <thead>
                    <tr>
                        <th class="u-ex-ac67bdb089">Applicant</th>
                        <th>Target Position</th>
                        <th>Department</th>
                        <th>Current Activity</th>
                        <th>Next Responsible Role</th>
                        <th>Workflow Started</th>
                        <th class="u-ex-3b982cc43a">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($processes)): ?>
                        <tr>
                            <td colspan="7" class="m5-empty">
                                <div class="u-ex-f490d4e7c2">
                                    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                        <polyline points="22 12 18 12 15 21 9 3 6 12 2 12"></polyline>
                                    </svg>
                                </div>
                                <div class="u-ex-3d5b7801a7">No Applications In This Stage</div>
                                <div class="u-ex-8c10777363">There are currently no active applications matching the selected stage filter.</div>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($processes as $proc): 
                            $stage = $proc['current_stage'];
                            $pendingExam = $stage==='hr_processing' ? ($pendingExamsById[(int)$proc['id']] ?? null) : null;
                            $examEvaluatorId=$stage==='hr_processing'?ExamEvaluatorPolicy::activeId($db,(int)$proc['id']):0;
                            $examEvaluatorName=$stage==='hr_processing'?ExamEvaluatorPolicy::name($db,$examEvaluatorId):'';
                            $outcomeIntent = in_array($stage, ['approved','denied','pull'], true)
                                ? $outcomeNotifications->intent((int)$proc['id']) : null;
                            $outcomeMail = $outcomeIntent ? $outcomeNotifications->outgoing((int)$proc['id']) : null;
                            $mayRetryOutcome = $outcomeIntent
                                && (!$outcomeMail || $outcomeMail['state'] === 'prepared')
                                && ($normalizedRole === 'hr' || (int)$outcomeIntent['performed_by'] === (int)(getCurrentUserId() ?? 0));
                            $canAct = isset($stageRoles[$stage]) && $normalizedRole === $stageRoles[$stage];
                            if ($stage==='hr_processing' && $normalizedRole==='academic head') $canAct=true;
                            if ($stage==='hr_processing' && $normalizedRole==='program head' && $examEvaluatorId>0 && $examEvaluatorId===(int)getCurrentUserId()) $canAct=true;
                            if ($canAct && $normalizedRole === 'program head' && $stage === 'program_head_initial_interview') {
                                // Department heads may designate the interviewer; an assigned interviewer may act.
                                $canAct = canAccessDepartment($db, (int)$proc['department_id'])
                                    || (int)($proc['program_head_interviewer_id'] ?? 0) === (int)(getCurrentUserId() ?? 0);
                            }
                            if ($stage==='teaching_demo' && in_array($normalizedRole,['academic head','hr','program head','seasoned faculty'],true)) {
                                $canAct=true;
                            }
                            if ($stage==='program_head_initial_interview' && (Phase2Policy::can($db,(int)getCurrentUserId(),'manage_panel') || Phase2Policy::can($db,(int)getCurrentUserId(),'bypass') || ((int)($proc['program_head_interviewer_id']??0)===(int)getCurrentUserId() && Phase2Policy::can($db,(int)getCurrentUserId(),'initial_interview')))) $canAct=true;
                            // All three Program Heads use the same teaching-demonstration page.
                            // A missing HR itinerary is shown read-only rather than opening a second scheduler.
                            $actionPage = $stagePageMap[$stage] ?? 'export-dossier.php';
                            $decisionMode = applicantDecisionMode($db, $proc);
                            if ($decisionMode) {
                                // Open the individual's existing workflow, or the HR-only status view
                                // where the normal evaluation page belongs to another role.
                                $actionPage = applicantDecisionPage($proc);
                                $canAct = true;
                            }
                            $initials = strtoupper(substr($proc['first_name'] ?? 'A', 0, 1) . substr($proc['last_name'] ?? 'P', 0, 1));
                        ?>
                            <tr>
                                <td class="u-ex-ac67bdb089">
                                    <div class="d-flex align-items-center gap-3">
                                        <div class="u-ex-a9c4fdc2c7">
                                            <?= $initials ?>
                                        </div>
                                        <div>
                                            <?php if (!hasRole('Seasoned Faculty')): ?><a href="<?= BASE_URL ?>/modules/module2-profile/applicant-view.php?id=<?= (int)$proc['applicant_id'] ?>" class="u-ex-2c663450ba"><?php endif; ?>
                                                <?= htmlspecialchars($proc['first_name'] . ' ' . $proc['last_name']) ?>
                                            <?php if (!hasRole('Seasoned Faculty')): ?></a><?php endif; ?>
                                            <div class="u-ex-ddf677400a">ID: #APP-<?= str_pad((string)$proc['applicant_id'], 4, '0', STR_PAD_LEFT) ?></div>
                                        </div>
                                    </div>
                                </td>
                                <td class="u-ex-3082d3e27b"><?= htmlspecialchars($proc['position_name']) ?></td>
                                <td class="u-ex-8bc32f9eb8"><?= htmlspecialchars($proc['department_name']) ?></td>
                                <?php $activity = workflowActivityStatus($proc); if ($stage==='hr_processing') $activity['responsible']='HR (initial scheduling) / '.$examEvaluatorName; ?>
                                <td>
                                    <div class="u-ex-88804a03b0"><?= htmlspecialchars($activity['stage_label']) ?></div>
                                    <span class="m5-badge u-ex-612e182575"><?= htmlspecialchars($activity['activity']) ?></span>
                                    <?php if ($pendingExam): ?><div><small><?= htmlspecialchars(date('M d, Y · g:i A', strtotime($pendingExam['scheduled_at']))) ?></small></div><?php endif; ?>
                                </td>
                                <td class="u-ex-c7a90b5421"><?= htmlspecialchars($activity['responsible']) ?></td>
                                <td class="u-ex-57104f0678">
                                    <?= htmlspecialchars(date('M d, Y', strtotime($proc['started_at']))) ?>
                                </td>
                                <td class="u-ex-3b982cc43a">
                                    <?php if ($canAct): ?>
                                        <a href="<?= htmlspecialchars($actionPage) ?>?id=<?= (int)$proc['id'] ?>" class="m5-btn m5-btn-primary m5-btn-sm u-ex-5db75d4d4e">
                                            <span>Open Action</span>
                                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                <polyline points="9 18 15 12 9 6"></polyline>
                                            </svg>
                                        </a>
                                    <?php elseif ($pendingExam && $normalizedRole==='program head'): ?>
                                        <a href="hr-review.php?id=<?= (int)$proc['id'] ?>#workflow-exam" class="m5-btn m5-btn-secondary m5-btn-sm">View Examination</a>
                                    <?php elseif (in_array($stage, ['approved','denied','pull','dormant'], true)): ?>
                                        <a href="export-dossier.php?id=<?= (int)$proc['id'] ?>" target="_blank" class="m5-btn m5-btn-secondary m5-btn-sm">
                                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                                                <polyline points="14 2 14 8 20 8"></polyline>
                                            </svg>
                                            View Dossier
                                        </a>
                                    <?php else: ?>
                                        <a href="<?= BASE_URL ?>/modules/module2-profile/applicant-view.php?id=<?= (int)$proc['applicant_id'] ?>" class="m5-btn m5-btn-secondary m5-btn-sm">
                                            View Applicant
                                        </a>
                                    <?php endif; ?>



                                    <?php if ($outcomeIntent): ?>
                                        <div class="m5-info-label" role="status">
                                            Outcome email: <?= htmlspecialchars($outcomeMail['state'] ?? 'pending template / preparation') ?>
                                        </div>
                                        <?php if ($mayRetryOutcome && (hasRole('HR') || (hasRole('Program Head','Academic Head','School Administrator') && $outcomeIntent['outcome']==='direct_denied') || (hasRole('Academic Head') && $outcomeIntent['outcome']==='academic_head_denied'))): ?>
                                            <form method="post" action="hiring-process.php" class="m5-form">
                                                <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars(csrfToken(), ENT_QUOTES) ?>">
                                                <input type="hidden" name="form_action" value="retry_workflow_outcome">
                                                <input type="hidden" name="process_id" value="<?= (int)$proc['id'] ?>">
                                                <input type="hidden" name="stage_filter" value="<?= htmlspecialchars($stageFilter ?? '', ENT_QUOTES) ?>">
                                                <button type="submit" class="m5-btn m5-btn-secondary m5-btn-sm">Send pending outcome notice</button>
                                            </form>
                                        <?php elseif ($outcomeMail && in_array($outcomeMail['state'], ['uncertain','sending'], true)): ?>
                                            <small>Check Outlook Sent Items and Communications history before further action.</small>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
</main>

<?php include __DIR__ . '/../../app/views/layouts/footer.php'; ?>
