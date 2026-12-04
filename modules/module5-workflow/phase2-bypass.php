<?php
require_once __DIR__.'/../../app/config/app.php';
require_once __DIR__.'/../../app/config/database.php';
require_once __DIR__.'/../../app/helpers/auth.php';
require_once __DIR__.'/../../app/helpers/csrf.php';
require_once __DIR__.'/../../app/middleware/RoleMiddleware.php';
require_once __DIR__.'/../../app/services/WorkflowService.php';
RoleMiddleware::allow('Academic Head');
if($_SERVER['REQUEST_METHOD']!=='POST'){http_response_code(405);exit;}
verifyCsrfToken($_POST['_csrf_token']??null);
$id=(int)($_POST['process_id']??0);$from=(string)($_POST['from_stage']??'');$to=(string)($_POST['destination']??'');
if(($_POST['confirm']??'')!=='1')$result=['success'=>false,'message'=>'Confirm that the selected stages will not be evaluated.'];
else $result=(new WorkflowService(Database::getConnection()))->bypassStages($id,(int)getCurrentUserId(),$from,$to,(string)($_POST['reason']??''));
if($result['success']){$_SESSION['flash_success']='Stage bypass recorded. HR must review the revised itinerary and inform the applicant.';header('Location: '.($to==='academic_head_interview'?'academic-head-review.php':'program-head-interview.php').'?id='.$id);}
else {$_SESSION['flash_error']=$result['message'];header('Location: hiring-process.php');}exit;
