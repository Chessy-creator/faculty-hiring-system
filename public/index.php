<?php
// public/index.php
require_once __DIR__ . '/../app/config/app.php';
require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../app/helpers/workflow_status.php';
require_once __DIR__ . '/../app/helpers/access.php';
AuthMiddleware::check();

$user = currentUser() ?? [];
$role = normalizeRoleName($user['role_name'] ?? '');
// Technical users must never receive applicant counts or dashboard queues.
if ($role === 'system administrator') {
    header('Location: ' . BASE_URL . '/modules/module8-admin/dashboard.php');
    exit;
}
if ($role === 'developer') {
    header('Location: ' . BASE_URL . '/modules/module9-developer/dashboard.php');
    exit;
}
if ($role==='seasoned faculty') {header('Location: '.BASE_URL.'/modules/module5-workflow/hiring-process.php');exit;}
require_once __DIR__.'/../app/helpers/dashboard_refresh.php';
$dashboardFragment=dashboardFragmentRequested();
$db = Database::getConnection();

$dashboard = [
    'cards' => [],
    'queues' => [],
    'activity' => [],
    'pipeline' => [],
    'error' => null,
    'activity_unavailable' => false,
    'missing_workflows' => null,
];

require_once __DIR__.'/../app/models/Workflow.php';
require_once __DIR__.'/../app/services/DashboardWorkflowRead.php';
require_once __DIR__.'/../app/services/AcademicTermService.php';
require_once __DIR__.'/../app/services/RecruitmentCalendarRead.php';
$uid=(int)($user['id']??0);
if(!in_array($role,['hr','human resources','program head','academic head','school administrator'],true)){http_response_code(403);exit('Access denied.');}
$termLabel='Academic term not configured'; $termDetail='';
try {
    $active=array_values(array_filter(AcademicTermService::terms($db),static fn($t)=>(int)$t['active_count']>0));
    if(count($active)===1){
        $term=$active[0];$termLabel='Academic Year '.$term['academic_year'].' · '.$term['term_name'];
        $termDetail=AcademicTermService::hasDateConflict($term)||(int)$term['dated_count']!==(int)$term['department_count']||!$term['start_date']||!$term['end_date']?'Semester dates require review':date('M j, Y',strtotime($term['start_date'])).' – '.date('M j, Y',strtotime($term['end_date']));
    } elseif(count($active)>1) $termLabel='Academic terms require review';
} catch(Throwable $e){error_log('Dashboard term: '.$e->getMessage());$termLabel='Academic term unavailable';}
$workflowLink='modules/module5-workflow/hiring-process.php';
$card=static fn($label,$value,$tone,$icon,$link)=>compact('label','value','tone','icon','link');
$queue=static function($title,$description,?array $rows,$link,$action=null){
    return ['title'=>$title,'description'=>$description,'items'=>array_slice(array_values($rows??[]),0,6),'link'=>$link,'action'=>$action,'empty'=>$rows===null?'Queue unavailable. Open the full queue or refresh to try again.':'No actions currently pending.'];
};
// Keep unrelated cards and sections available if a query or optional migration fails.
$read=static function(string $section,callable $load) use (&$dashboard){
    try { return $load(); }
    catch(Throwable $e){
        error_log('Dashboard '.$section.': '.$e->getMessage());
        $dashboard['error']='Some dashboard information is unavailable (—). Other counts remain current. Refresh or use the navigation menu to retry.';
        return null;
    }
};
$rows=$read('workflow',static fn()=>DashboardWorkflowRead::currentRows((new Workflow($db))->getFilteredProcesses(null,null,true)));
$visibleRows=$rows===null?null:$read('workflow access',static fn()=>DashboardWorkflowRead::visibleRows($db,$rows));
$byStage=static fn($stage)=>$visibleRows===null?null:DashboardWorkflowRead::stageRows($visibleRows,$stage);
$count=static fn($stage)=>$visibleRows===null?null:count($byStage($stage));
// This panel intentionally shows institution-wide totals, as in the existing dashboard.
$pipelineStages=['hr_processing'=>'Faculty Examination','teaching_demo'=>'Teaching Demo','program_head_initial_interview'=>'Program Head Interview','academic_head_interview'=>'Academic Head Interview','school_administration_interview'=>'School Administration Interview','pending_resumption'=>'Pending Resumption','dormant'=>'Dormant','approved'=>'Approved','denied'=>'Denied','pull'=>'PULL / Reserved'];
foreach($pipelineStages as $stage=>$label)$dashboard['pipeline'][]=['stage'=>$label,'count'=>$rows===null?null:count(DashboardWorkflowRead::stageRows($rows,$stage))];
$legacyCount=$rows===null?null:count(array_filter($rows,static fn($r)=>in_array($r['current_stage'],['program_head_review','academic_head_review','admin_review'],true)));
if($legacyCount===null||$legacyCount>0)$dashboard['pipeline'][]=['stage'=>'Legacy workflow records','count'=>$legacyCount];
$stageLink=static fn($stage)=>$workflowLink.'?stage='.$stage.'&dashboard_current=1';
$taskLink=static fn($queue)=>$workflowLink.'?dashboard_queue='.$queue.'&dashboard_current=1';
$taskCount=static fn($tasks,$key)=>$tasks===null?null:count($tasks[$key]);
if(in_array($role,['hr','human resources'],true)){
    $intakePending=$read('intake',static function(){
        require_once __DIR__.'/../app/services/ApplicantIntakeService.php';
        return (new ApplicantIntakeService())->queueStats()['needs_review'];
    });
    $onlinePending=$read('online applications',static function(){
        require_once __DIR__.'/../app/services/WebApplicationService.php';
        return (new WebApplicationService())->pendingCount();
    });
    $invitationPending=$read('invitation follow-ups',static function(){
        require_once __DIR__.'/../app/services/InvitationActionService.php';
        return InvitationActionService::attentionCount((new SchedulingReplyService())->statusRows());
    });
    $dashboard['cards']=[
        $card('Pending Applicant Intake',$intakePending,'blue','doc','intake/index.php?queue=applications'),
        $card('Pending Online Applications',$onlinePending,'amber','users','web-applications/index.php'),
        $card('Dormant Applicants',$count('dormant'),'coral','clock',$stageLink('dormant')),
        $card('Pending Resumption',$count('pending_resumption'),'purple','clock',$stageLink('pending_resumption')),
        $card('Invitation Follow-ups',$invitationPending,'indigo','alert','intake/index.php?queue=invitations'),
    ];
    $needsSchedule=$visibleRows===null?null:$read('HR scheduling',static fn()=>DashboardWorkflowRead::hrScheduling($db,$byStage('hr_processing')));
    $dashboard['queues'][]=$queue('Recruitment Scheduling Queue','Initial recruitment arrangements still requiring HR attention.', $needsSchedule,$stageLink('hr_processing').'&dashboard_queue=hr_schedule','hr-review.php');
    $dashboard['queues'][]=$queue('Pending Resumption Queue','Returning applicants requiring re-invitation or confirmation.', $byStage('pending_resumption'),$stageLink('pending_resumption'),'applicant-status.php');
    // Do not invent hiring stages for imported applications that have no process.
    $dashboard['missing_workflows']=$read('unlinked applications',static fn()=>DashboardWorkflowRead::missingWorkflowCount($db));
} elseif($role==='program head') {
    $tasks=$visibleRows===null?null:$read('assigned evaluations',static fn()=>DashboardWorkflowRead::classify($db,$visibleRows,$uid));
    $pendingExams=$read('pending examinations',static fn()=>count(ExamEvaluatorPolicy::pending($db)));
    $vacancies=$read('department vacancies',static fn()=>DashboardWorkflowRead::unfilledVacancies($db,$uid));
    $dashboard['cards']=[
        $card('Pending Faculty Examinations',$pendingExams,'amber','doc',$stageLink('hr_processing').'&pending_exam=1'),
        $card('Pending Teaching Demonstrations',$count('teaching_demo'),'purple','video',$stageLink('teaching_demo')),
        $card('Pending PH Interviews',$count('program_head_initial_interview'),'coral','alert',$stageLink('program_head_initial_interview')),
        $card('My Pending Evaluations',$taskCount($tasks,'personal'),'blue','check',$taskLink('personal')),
        $card('Department Vacancies',$vacancies,'indigo','book','modules/module8-admin/positions/vacancy-monitor.php#official-vacancies'),
    ];
    $dashboard['queues'][]=$queue('Program Head Action Queue','Your assigned, unfinished examinations, demonstrations and interviews.', $tasks['personal']??null,$taskLink('personal'));
} elseif($role==='academic head'){
    $tasks=$visibleRows===null?null:$read('assigned evaluations and review',static fn()=>DashboardWorkflowRead::classify($db,$visibleRows,$uid,true));
    $review=$tasks['review']??null;
    $dashboard['cards']=[
        $card('Pending AH Interviews',$count('academic_head_interview'),'amber','clock',$stageLink('academic_head_interview')),
        $card('Assigned Demo Evaluations',$taskCount($tasks,'demo'),'purple','video',$stageLink('teaching_demo').'&dashboard_queue=demo'),
        $card('Evaluator Assignments Requiring Review',$review===null?null:count($review),'coral','alert',$taskLink('review')),
        $card('Approved Applicants',$count('approved'),'green','check',$stageLink('approved')),
        $card('PULL / Reserved',$count('pull'),'indigo','book',$stageLink('pull')),
    ];
    $dashboard['queues'][]=$queue('Academic Head Action Queue','Your assigned evaluations and interviews.', $tasks['personal']??null,$taskLink('personal'));
    $dashboard['queues'][]=$queue('Evaluator Assignments Requiring Review','Missing or unavailable evaluator assignments and incomplete panels.', $review,$taskLink('review'));
} else {
    $vacancies=$read('unfilled vacancies',static fn()=>DashboardWorkflowRead::unfilledVacancies($db));
    $dashboard['cards']=[
        $card('Pending Final Interviews',$count('school_administration_interview'),'amber','clock',$stageLink('school_administration_interview')),
        $card('Approved Applicants',$count('approved'),'green','check',$stageLink('approved')),
        $card('Denied Applicants',$count('denied'),'coral','alert',$stageLink('denied')),
        $card('PULL / Reserved',$count('pull'),'purple','book',$stageLink('pull')),
        $card('Unfilled Vacancies',$vacancies,'indigo','users','modules/module8-admin/positions/vacancy-monitor.php#official-vacancies'),
    ];
    $dashboard['queues'][]=$queue('School Administration Final Decision Queue','Applications awaiting the final institutional interview and decision.', $byStage('school_administration_interview'),$stageLink('school_administration_interview'),'admin-review.php');
}
$activity=$read('recent activity',static function() use($db,$role,$uid){
    $result=[];
    // Recent activity is scoped by responsibility and existing read permission. Do not expose internal remarks here.
    $activitySql="SELECT wa.action,wa.created_at,wa.hiring_process_id,app.first_name,app.last_name FROM workflow_actions wa JOIN hiring_processes hp ON hp.id=wa.hiring_process_id JOIN applications a ON a.id=hp.application_id JOIN applicants app ON app.id=a.applicant_id WHERE ";
    $scope=match($role){
        'program head'=>"(wa.performed_by=? OR wa.from_stage IN ('hr_processing','teaching_demo','program_head_initial_interview'))",
        'academic head'=>"(wa.performed_by=? OR wa.from_stage='academic_head_interview' OR wa.action IN ('DEMO_PANEL_CHANGED','PROGRAM_HEAD_INTERVIEWER_ASSIGNED','STAGE_BYPASSED'))",
        'school administrator'=>"(wa.performed_by=? OR wa.to_stage IN ('school_administration_interview','approved','denied','pull'))",
        default=>"(wa.performed_by=? OR wa.action LIKE '%SCHEDULE%' OR wa.action LIKE '%INVITATION%' OR wa.action LIKE '%DORMANT%' OR wa.action LIKE '%RESUMPTION%' OR wa.from_stage='hr_processing')",
    };
    $stmt=$db->prepare($activitySql.$scope." ORDER BY wa.created_at DESC,wa.id DESC LIMIT 100");$stmt->execute([$uid]);
    foreach($stmt->fetchAll(PDO::FETCH_ASSOC) as $act){
        if(!canViewProcess($db,(int)$act['hiring_process_id']) && !canViewDossier($db,(int)$act['hiring_process_id']))continue;
        $result[]=$act;if(count($result)>=5)break;
    }
    return $result;
});
$dashboard['activity']=$activity??[];
$dashboard['activity_unavailable']=$activity===null;
$dashboard['cards'][]=$card('Upcoming Events',$read('calendar',static fn()=>count(RecruitmentCalendarRead::rows($db,date('Y-m-d H:i:s')))),'blue','clock','modules/module6-monitoring/events-calendar.php');

$dashboardRoleTitles = [
    'hr' => 'HR',
    'human resources' => 'HR',
    'program head' => 'Program Head',
    'academic head' => 'Academic Head',
    'school administrator' => 'School Administrator',
    'system administrator' => 'System Administrator',
];
$dashboardRoleTitle = $dashboardRoleTitles[$role] ?? 'Dashboard';
$pageTitle = $dashboardRoleTitle . " Dashboard - " . APP_NAME;
$baseUrl = BASE_URL;
if(!$dashboardFragment){
    include __DIR__ . '/../app/views/layouts/header.php';
    include __DIR__ . '/../app/views/layouts/navbar.php';
    include __DIR__ . '/../app/views/layouts/sidebar.php';
}
require_once __DIR__.'/../app/helpers/formatting.php';

// Helper function to render metric SVG icons
function renderMetricIcon($icon) {
    switch ($icon) {
        case 'users':
            return '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path></svg>';
        case 'doc':
            return '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line></svg>';
        case 'video':
            return '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="2" width="20" height="20" rx="2.18" ry="2.18"></rect><line x1="7" y1="2" x2="7" y2="22"></line><line x1="17" y1="2" x2="17" y2="22"></line><line x1="2" y1="12" x2="22" y2="12"></line><line x1="2" y1="7" x2="7" y2="7"></line><line x1="2" y1="17" x2="7" y2="17"></line><line x1="17" y1="17" x2="22" y2="17"></line><line x1="17" y1="7" x2="22" y2="7"></line></svg>';
        case 'clock':
            return '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg>';
        case 'check':
            return '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline></svg>';
        case 'book':
            return '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"></path><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"></path></svg>';
        default:
            return '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>';
    }
}

// Calculate max pipeline count for bar widths
$maxCount = 1;
foreach ($dashboard['pipeline'] as $p) {
    if ($p['count'] > $maxCount) $maxCount = $p['count'];
}
?>

<?php if(!$dashboardFragment): ?>
<link rel="stylesheet" href="<?= $baseUrl ?>/public/assets/css/extracted-inline.css?v=<?= time() ?>">
<link rel="stylesheet" href="<?= $baseUrl ?>/public/assets/css/dashboard.css?v=<?= time() ?>">
<?php endif; ?>

<main class="app-content dashboard-page" data-dashboard-kind="<?= htmlspecialchars($role,ENT_QUOTES) ?>">
    <!-- Header Section (Sample UI Page 2) -->
    <div class="dashboard-header">
        <div class="dashboard-title-wrap">
            <h1><?= htmlspecialchars(in_array(strtolower($role ?: 'hr'), ['hr', 'human resources'], true) ? 'HR' : ucwords($role)) ?> Dashboard</h1>
            <p><?= htmlspecialchars($termLabel) ?> &bull; Faculty Hiring Cycle<?php if($role==='academic head' && $termDetail): ?> · <a href="<?= $baseUrl ?>/modules/module8-admin/departments/academic-terms.php"><?= htmlspecialchars($termDetail) ?></a><?php endif; ?></p>
        </div>
        <div class="dashboard-header-meta">
            <span class="dashboard-timestamp" data-dashboard-timestamp>Last updated: <?= date('M d, Y') ?> &bull; <?= date('h:i A') ?></span>
            <?php if ($role !== 'system administrator'): ?>
                <a href="<?= $baseUrl ?>/modules/module2-profile/applicants.php" class="btn btn-primary btn-sm">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path>
                        <circle cx="9" cy="7" r="4"></circle>
                    </svg>
                    <span>View All Applicants</span>
                </a>
            <?php endif; ?>
        </div>
    </div>

    <?php if(!$dashboardFragment) include __DIR__ . '/../app/views/components/alerts.php'; ?>
    <p class="dashboard-refresh-status" data-dashboard-refresh-status role="status" hidden></p>

    <?php if (!empty($dashboard['error'])): ?>
        <div class="dashboard-data-warning dashboard-data-error" role="status"><?= htmlspecialchars($dashboard['error']) ?></div>
    <?php endif; ?>

    <?php if(($dashboard['missing_workflows']??0)>0): ?>
        <div class="dashboard-data-warning" role="status"><?= (int)$dashboard['missing_workflows'] ?> active application(s) have no hiring workflow record and cannot appear in the hiring pipeline. Review the imported or registered applications before attempting evaluation.</div>
    <?php endif; ?>

    <!-- 6-Metric Stat Cards Grid (Sample UI Page 2) -->
    <section class="dashboard-metrics-grid">
        <?php foreach (($dashboard['cards'] ?? []) as $card): ?>
            <a href="<?= htmlspecialchars($baseUrl . '/' . ltrim($card['link'], '/')) ?>" class="metric-stat-card">
                <div class="metric-icon-badge tone-<?= htmlspecialchars($card['tone'] ?? 'blue') ?>">
                    <?= renderMetricIcon($card['icon'] ?? 'users') ?>
                </div>
                <div class="metric-stat-content">
                    <span class="metric-stat-value"><?= $card['value']===null?'—':(int)$card['value'] ?></span>
                    <span class="metric-stat-label"><?= htmlspecialchars($card['label']) ?></span>
                </div>
            </a>
        <?php endforeach; ?>
    </section>

    <!-- 2-Column Split: Hiring Pipeline Overview & Recent Activities (Sample UI Page 2) -->
    <section class="dashboard-split-grid">
        <!-- Hiring Pipeline Overview -->
        <div class="pipeline-card">
            <div class="pipeline-card-header">
                <h2 class="pipeline-card-title">Hiring Pipeline Overview</h2>
                <p class="card-subtitle">Institution-wide hiring stages and suspended applications.</p>
            </div>
            <div class="pipeline-rows">
                <?php foreach ($dashboard['pipeline'] as $pipe): 
                    $pct = $pipe['count']===null?0:round(($pipe['count'] / max($maxCount, 1)) * 100);
                ?>
                    <div class="pipeline-row">
                        <span class="pipeline-stage-name"><?= htmlspecialchars($pipe['stage']) ?></span>
                        <div class="pipeline-track">
                            <div class="pipeline-fill ex-width-<?= min(100, max(0, (int)$pct)) ?>"></div>
                        </div>
                        <span class="pipeline-count"><?= $pipe['count']===null?'—':(int)$pipe['count'] ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- Recent Activities Feed -->
        <div class="activity-card">
            <div class="activity-card-header">
                <h2 class="activity-card-title">Recent Activities</h2>
            </div>
            <div class="activity-list">
                <?php if (empty($dashboard['activity'])): ?>
                    <div class="activity-item">
                        <div class="activity-dot dot-blue"></div>
                        <div class="activity-body">
                            <div class="activity-title"><?= $dashboard['activity_unavailable']?'Activity unavailable':'No recent activities' ?></div>
                            <div class="activity-detail"><?= $dashboard['activity_unavailable']?'Recent workflow events could not be loaded.':'No relevant workflow events have been recorded.' ?></div>
                            
                        </div>
                    </div>
                <?php else: 
                    $dots = ['dot-green', 'dot-blue', 'dot-amber', 'dot-purple'];
                    $i = 0;
                    foreach ($dashboard['activity'] as $act): 
                        $dotClass = $dots[$i % count($dots)];
                        $i++;
                        $actionName = ucwords(strtolower(str_replace('_', ' ', $act['action'] ?? 'Update')));
                        $candidate = trim(($act['first_name'] ?? '') . ' ' . ($act['last_name'] ?? ''));
                ?>
                    <div class="activity-item">
                        <div class="activity-dot <?= $dotClass ?>"></div>
                        <div class="activity-body">
                            <div class="activity-title"><?= htmlspecialchars($actionName) ?></div>
                            <div class="activity-detail"><?= htmlspecialchars($candidate ?: 'Candidate record') ?><?php if (!empty($act['remarks'])): ?> &bull; <?= htmlspecialchars($act['remarks']) ?><?php endif; ?></div>
                            <div class="activity-time"><?= date('M d', strtotime($act['created_at'])) ?> &bull; <?= date('h:i A', strtotime($act['created_at'])) ?></div>
                        </div>
                    </div>
                <?php endforeach; endif; ?>
            </div>
        </div>
    </section>

    <!-- Role Queues / Action Section -->
        <?php foreach (($dashboard['queues'] ?? []) as $queue): ?>
            <section class="card">
                <div class="card-header">
                    <div>
                        <h3 class="card-title"><?= htmlspecialchars($queue['title']) ?></h3>
                        <p class="card-subtitle"><?= htmlspecialchars($queue['description']) ?></p>
                    </div>
                    <a href="<?= htmlspecialchars($baseUrl . '/' . $queue['link']) ?>" class="btn btn-outline-primary btn-sm">View Full Queue &rarr;</a>
                </div>
                <?php if (empty($queue['items'])): ?>
                    <div class="dashboard-empty"><?= htmlspecialchars($queue['empty']) ?></div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>Applicant</th>
                                    <th>Position Applied</th>
                                    <th>Status / Stage</th>
                                    <th class="text-right">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($queue['items'] as $item):
                                    $stage = $item['current_stage'] ?? 'hr_processing';
                                    $activity = workflowActivityStatus($item);
                                    $actionPage = $queue['action'] ?? 'hiring-process.php';
                                    if (in_array($role, ['program head','academic head'],true) && $queue['action']===null) {
                                        // Keep the dashboard consistent with the main workflow queue.
                                        $actionPage = match ($stage) {
                                            'hr_processing' => 'hr-review.php',
                                            'teaching_demo', 'program_head_review' => 'teaching-demo-evaluation.php',
                                            'program_head_initial_interview' => 'program-head-interview.php',
                                            'academic_head_interview' => 'academic-head-review.php',
                                            default => 'hiring-process.php',
                                        };
                                    }
                                    $href = $actionPage
                                        ? $baseUrl . '/modules/module5-workflow/' . $actionPage . '?id=' . (int)$item['id']
                                        : $baseUrl . '/modules/module5-workflow/hiring-process.php?stage=' . urlencode($stage);
                                ?>
                                    <tr>
                                        <td>
                                            <div class="table-applicant-cell">
                                                <div class="table-avatar avatar-blue">
                                                    <?= strtoupper(substr($item['first_name'] ?? 'A', 0, 1) . substr($item['last_name'] ?? 'P', 0, 1)) ?>
                                                </div>
                                                <div class="table-applicant-info">
                                                    <a href="<?= $baseUrl ?>/modules/module2-profile/applicant-view.php?id=<?= (int)($item['applicant_id'] ?? 0) ?>" class="table-applicant-name">
                                                        <?= htmlspecialchars($item['first_name'] . ' ' . $item['last_name']) ?>
                                                    </a>
                                                </div>
                                            </div>
                                        </td>
                                        <td><?= htmlspecialchars($item['position_name']) ?></td>
                                        <td>
                                            <span class="badge status-warning"><?= htmlspecialchars($activity['activity']) ?></span><br><small class="u-ex-064028e7a7">Next: <?= htmlspecialchars($activity['responsible']) ?></small>
                                        </td>
                                        <td class="text-right">
                                            <a href="<?= htmlspecialchars($href) ?>" class="btn btn-primary btn-sm">Open Action &rarr;</a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
        <?php endforeach; ?>
</main>

<?php if(!$dashboardFragment): ?>
<script src="<?= $baseUrl ?>/public/assets/js/dashboard-refresh.js?v=1" defer></script>
<?php include __DIR__ . '/../app/views/layouts/footer.php'; endif; ?>
