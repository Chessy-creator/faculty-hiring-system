<?php
require_once __DIR__.'/../../app/config/app.php';
require_once __DIR__.'/../../app/config/database.php';
require_once __DIR__.'/../../app/helpers/auth.php';
require_once __DIR__.'/../../app/helpers/csrf.php';
require_once __DIR__.'/../../app/helpers/access.php';
require_once __DIR__.'/../../app/middleware/RoleMiddleware.php';
require_once __DIR__.'/../../app/services/StageRescheduleAutomationService.php';
RoleMiddleware::allow('HR','Program Head','Academic Head','School Administrator');
$db=Database::getConnection();
$process=(int)($_POST['process_id']??0);
$uid=(int)(getCurrentUserId()??0);
$role=trim((string)(getCurrentUser()['role_name']??''));
// Return panel evaluators to the shared teaching-demo page, not the
// department-restricted Program Head review page.
$stage=trim((string)($_POST['stage']??''));
$redirect=match($role){
    'HR'=>'hr-review.php',
    'Program Head'=>match($stage){'hr_examination'=>'hr-review.php','program_head_initial_interview'=>'program-head-interview.php',default=>'teaching-demo-evaluation.php'},
    'Academic Head'=>match($stage){'teaching_demo'=>'teaching-demo-evaluation.php','program_head_initial_interview'=>'program-head-interview.php',default=>'academic-head-review.php'},
    default=>'admin-review.php'
};
try {
    if ($_SERVER['REQUEST_METHOD']!=='POST')throw new RuntimeException('POST required.');
    verifyCsrfToken($_POST['_csrf_token']??null);
    if ($process<1 || $uid<1)throw new RuntimeException('Invalid request.');
    if (!canViewProcess($db, $process)) throw new RuntimeException('Hiring process not found.');
    $service=new StageRescheduleAutomationService($db);
    $action=(string)($_POST['action']??'');
    if (in_array($action,['reschedule','request'],true)) {
        if ($role==='HR')throw new RuntimeException('Only the responsible evaluator can initiate this direct activity reschedule.');
        $result=$service->reschedule($process,trim((string)($_POST['stage']??'')),$uid,(string)($_POST['scheduled_at']??''),(string)($_POST['reason']??''));
        try {
            $send=$service->sendPending((int)$result['request_id'],$uid);
            $_SESSION['flash_success']=($result['confirmation_required']?'New date proposed; awaiting applicant acceptance. ':'Same-day itinerary updated. ').$send;
        }catch(Throwable $sendError){
            $_SESSION['flash_success']=$result['confirmation_required']?'New-date proposal saved; existing schedule remains until applicant acceptance.':'Same-day itinerary updated and recorded.';
            $_SESSION['flash_error']='Automatic Outlook notification needs attention: '.$sendError->getMessage();
        }
    }elseif($action==='recover_notice'){
        $requestId=(int)($_POST['request_id']??0);
        if ($requestId<1)throw new RuntimeException('Invalid notification reference.');
        $q=$db->prepare('SELECT stage FROM recruitment_reschedule_requests WHERE id=? AND hiring_process_id=?');$q->execute([$requestId,$process]);$requestStage=$q->fetchColumn();
        if (!$requestStage || $stage!==$requestStage)throw new RuntimeException('The notification does not belong to this activity.');
        $_SESSION['flash_success']=$service->sendPending($requestId,$uid);
    }else throw new RuntimeException('Initial scheduling and HR approval forms are no longer used for direct rescheduling.');
}catch(Throwable $e){$_SESSION['flash_error']=$e->getMessage();}
header('Location: '.$redirect.'?id='.$process.($role==='Program Head' && in_array($stage,['teaching_demo','hr_examination'],true)?'#workflow-schedule':''));exit;
