<?php
require_once __DIR__.'/../../app/config/app.php';require_once __DIR__.'/../../app/config/database.php';require_once __DIR__.'/../../app/helpers/auth.php';require_once __DIR__.'/../../app/helpers/csrf.php';require_once __DIR__.'/../../app/middleware/RoleMiddleware.php';require_once __DIR__.'/../../app/services/RecruitmentAvailabilityService.php';require_once __DIR__.'/../../app/services/StageRescheduleAutomationService.php';require_once __DIR__.'/../../app/models/Workflow.php';
require_once __DIR__.'/../../app/helpers/remaining_schedule.php';
RoleMiddleware::allow('HR');$db=Database::getConnection();$uid=(int)getCurrentUserId();$processId=(int)($_GET['id']??0);$model=new Workflow($db);$process=$model->getHiringProcessById($processId);
if (!$process || !canViewProcess($db,$processId) || !remainingScheduleVisible($process)) {http_response_code(404);exit('No eligible bypass itinerary found.');}
$stage=$process['current_stage'];
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {header('Location: '.remainingScheduleUrl($process));exit;}
if($_SERVER['REQUEST_METHOD']==='POST'){
 verifyCsrfToken(is_string($_POST['_csrf_token']??null) ? $_POST['_csrf_token'] : null);
 try{
  if (($_POST['expected_stage']??'') !== $stage) throw new RuntimeException('The current stage changed. Review the applicant workflow again.');
  if (empty($process['bypassed_stages'])) throw new RuntimeException('No bypass itinerary is available for this applicant.');
  if(($_POST['confirmed']??'')!=='1')throw new RuntimeException('Coordinate the time with the applicant and confirm before saving.');
  $input=is_string($_POST['scheduled_at']??null)?$_POST['scheduled_at']:'';RecruitmentSchedulePolicy::assertValid($input);$at=RecruitmentSchedulePolicy::parse($input)->format('Y-m-d H:i:s');$venue=is_string($_POST['venue']??null)?trim($_POST['venue']):'';if($venue===''||strlen($venue)>255)throw new RuntimeException('Enter a valid venue.');
  $db->beginTransaction();$q=$db->prepare('SELECT hp.current_stage,a.status FROM hiring_processes hp JOIN applications a ON a.id=hp.application_id WHERE hp.id=? FOR UPDATE');$q->execute([$processId]);$row=$q->fetch(PDO::FETCH_ASSOC);
  if(!$row||$row['current_stage']!==$stage||$row['status']!=='active'||Phase2Policy::skipped($db,$processId,$stage))throw new RuntimeException('The current stage changed.');
  $q=$db->prepare('SELECT * FROM hiring_stage_arrangements WHERE hiring_process_id=? AND stage=? FOR UPDATE');$q->execute([$processId,$stage]);$old=$q->fetch(PDO::FETCH_ASSOC);
  if($old&&($old['scheduled_at']||$old['arrangement_status']!=='scheduled'))throw new RuntimeException('Use the existing rescheduling workflow for an allocated appointment.');
  if(StageRescheduleAutomationService::pendingForStage($db,$processId,$stage))throw new RuntimeException('A pending schedule proposal must be resolved first.');
  // Maintain handoff ordering; cancelled bypass slots are ignored.
  $order=['teaching_demo','program_head_initial_interview','academic_head_interview','school_administration_interview'];$idx=array_search($stage,$order,true);
  $q=$db->prepare("SELECT stage,scheduled_at FROM hiring_stage_arrangements WHERE hiring_process_id=? AND scheduled_at IS NOT NULL AND arrangement_status IN ('scheduled','completed')");$q->execute([$processId]);foreach($q->fetchAll(PDO::FETCH_ASSOC) as $slot){if($slot['stage']===$stage)continue;$i=array_search($slot['stage'],$order,true);if($i===false)continue;if(($i<$idx&&strtotime($slot['scheduled_at'])+4500>strtotime($at))||($i>$idx&&strtotime($at)+4500>strtotime($slot['scheduled_at'])))throw new RuntimeException('The selected time conflicts with the existing itinerary order. Coordinate the remaining appointments first.');}
  (new RecruitmentAvailabilityService($db))->assertAvailable($at,$venue,$stage,$processId);
  $db->prepare("INSERT INTO hiring_stage_arrangements(hiring_process_id,stage,arrangement_mode,scheduled_at,venue,instructions,arrangement_status,updated_by) VALUES(?,?,'onsite',?,?,'HR-confirmed missing appointment following a stage bypass.','scheduled',?) ON DUPLICATE KEY UPDATE scheduled_at=VALUES(scheduled_at),venue=VALUES(venue),updated_by=VALUES(updated_by)")->execute([$processId,$stage,$at,$venue,$uid]);
  $detail='HR recorded applicant-coordinated appointment: '.$at.' | '.$venue;$db->prepare("INSERT INTO workflow_actions(hiring_process_id,performed_by,action,from_stage,to_stage,remarks) VALUES(?,?,'BYPASS_ITINERARY_SCHEDULED',?,?,?)")->execute([$processId,$uid,$stage,$stage,$detail]);$db->prepare("INSERT INTO audit_logs(user_id,action,table_name,record_id,description) VALUES(?,'BYPASS_ITINERARY_SCHEDULED','hiring_processes',?,?)")->execute([$uid,$processId,$detail]);$db->commit();$_SESSION['remaining_schedule_flash'][$processId]=['stage'=>$stage,'success'=>true,'message'=>'Missing appointment scheduled. Confirm correspondence in Communications.'];header('Location: '.remainingScheduleUrl($process));exit;
 }catch(Throwable $e){
  if($db->inTransaction())$db->rollBack();error_log($e->getMessage());
  $error=$e instanceof RuntimeException&&!($e instanceof PDOException)?$e->getMessage():'The appointment could not be saved.';
  $fresh=$model->getHiringProcessById($processId);
  if (!$fresh || !remainingScheduleVisible($fresh) || $fresh['current_stage']!==$stage) {
      $_SESSION['flash_error']=$error;header('Location: hiring-process.php');exit;
  }
  $_SESSION['remaining_schedule_flash'][$processId]=['stage'=>$stage,'success'=>false,'message'=>$error,
      'scheduled_at'=>is_string($_POST['scheduled_at']??null)?substr($_POST['scheduled_at'],0,32):'',
      'venue'=>is_string($_POST['venue']??null)?substr($_POST['venue'],0,255):''];
  header('Location: '.remainingScheduleUrl($fresh));exit;
 }
}
