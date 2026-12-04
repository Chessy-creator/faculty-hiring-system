<?php
/** Read-only free/busy endpoint. Never exposes applicant details. */
require_once __DIR__.'/../app/config/app.php';
require_once __DIR__.'/../app/config/database.php';
require_once __DIR__.'/../app/helpers/auth.php';
require_once __DIR__.'/../app/helpers/access.php';
require_once __DIR__.'/../app/services/RecruitmentAvailabilityService.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
try {
    checkAuth();
    $stage=trim((string)($_GET['stage']??'hr_examination'));
    $valid=['pending_resumption','hr_examination','teaching_demo','program_head_initial_interview','academic_head_interview','school_administration_interview'];
    if(!in_array($stage,$valid,true))throw new RuntimeException('Invalid recruitment stage.');
    $allowed=['pending_resumption'=>['HR','Human Resources'],'hr_examination'=>['HR','Human Resources','Program Head'],'teaching_demo'=>['Program Head'],
        'program_head_initial_interview'=>['Program Head'],'academic_head_interview'=>['Academic Head'],
        'school_administration_interview'=>['School Administrator']];
    $role=trim((string)(getCurrentUser()['role_name']??''));
    if(!in_array($role,$allowed[$stage],true))throw new RuntimeException('Not authorized to view this stage.');
    $process=filter_var($_GET['process']??0,FILTER_VALIDATE_INT);
    if($process===false || $process<0)throw new RuntimeException('Invalid process.');
    $db=Database::getConnection();
    if($stage!=='hr_examination' && $process<1)throw new RuntimeException('Process required.');
    if($process>0 && !canViewProcess($db,$process))throw new RuntimeException('Applicant record is not accessible.');
    // Resumption is HR-only. Resolve the real first unfinished stage from
    // the stored workflow, never from a caller-supplied stage or evaluator.
    $resumption=$stage==='pending_resumption';
    if($resumption) {
        require_once __DIR__.'/../app/services/RecruitmentResumptionService.php';
        RecruitmentResumptionService::state($db,(int)$process);
        $remaining=RecruitmentResumptionService::remaining($db,(int)$process);
        $firstStage=array_key_first($remaining);
        $stage=$firstStage==='hr_processing'?'hr_examination':$firstStage;
        // The shared slot checker covers the reporting appointment. The
        // resumption service checks the entire itinerary before send/confirm.
    }
    if($stage==='hr_examination' && $role==='Program Head' && ($process<1 || !ExamEvaluatorPolicy::canEvaluate($db,(int)$process,(int)getCurrentUserId())))throw new RuntimeException('Only the assigned examination evaluator can check available examination rescheduling slots.');
    $venue=trim((string)($_GET['venue']??''));
    if(strlen($venue)>255)throw new RuntimeException('Invalid venue.');
    $mode=(string)($_GET['mode']??'onsite');
    if($resumption && $mode!=='onsite')throw new RuntimeException('Resumption appointments must be onsite.');
    if(!in_array($mode,['onsite','hybrid','virtual'],true))throw new RuntimeException('Invalid arrangement mode.');
    $availability=new RecruitmentAvailabilityService($db);
    if(isset($_GET['month']))$result=['full_days'=>$availability->month((string)$_GET['month'],$venue,$stage,(int)$process,$mode)];
    else $result=['slots'=>$availability->slots((string)($_GET['date']??''),$venue,$stage,(int)$process,$mode)];
    echo json_encode(['ok'=>true]+$result,JSON_THROW_ON_ERROR);
}catch(Throwable $e){http_response_code(400);echo json_encode(['ok'=>false,'error'=>$e->getMessage()]);}
