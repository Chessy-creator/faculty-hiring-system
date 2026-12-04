<?php
/** Applicant-specific examination assignment. NULL selects the current IT department head. */
require_once __DIR__.'/Phase2Policy.php';
require_once __DIR__.'/../models/InternalNotification.php';
final class ExamEvaluatorPolicy {
 /** The former singleton is retained solely as a transaction mutex for scheduling and reassignment. */
 public static function lockAssignments(PDO $db): void {
  if(!$db->inTransaction())throw new LogicException('Assignment lock requires a transaction.');
  if(!$db->query('SELECT id FROM exam_evaluator_assignment WHERE id=1 FOR UPDATE')->fetchColumn())throw new RuntimeException('Import the examination assignment migration.');
 }
 public static function setting(PDO $db,int $process): array {
  $q=$db->prepare('SELECT evaluator_id,updated_by,updated_at FROM exam_process_evaluator WHERE hiring_process_id=?');$q->execute([$process]);
  return $q->fetch(PDO::FETCH_ASSOC)?:['evaluator_id'=>null,'updated_by'=>null,'updated_at'=>null];
 }
 public static function defaultId(PDO $db): int {
  $q=$db->query("SELECT u.id FROM departments d JOIN users u ON u.id=d.program_head_user_id JOIN roles r ON r.id=u.role_id WHERE UPPER(TRIM(d.name))='IT' AND d.is_active=1 AND u.is_active=1 AND r.name='Program Head' ORDER BY d.id LIMIT 1");return (int)$q->fetchColumn();
 }
 public static function activeId(PDO $db,int $process,bool $lock=false): int {
  try{if($lock)self::lockAssignments($db);$s=self::setting($db,$process);$id=$s['evaluator_id']===null?self::defaultId($db):(int)$s['evaluator_id'];return $id && Phase2Policy::role($db,$id)==='Program Head'?$id:0;}
  catch(Throwable $e){if($lock)throw $e;error_log('Exam assignment unavailable: '.$e->getMessage());return 0;}
 }
 public static function canEvaluate(PDO $db,int $process,int $uid,bool $lock=false): bool {return $uid>0 && self::activeId($db,$process,$lock)===$uid;}
 public static function eligible(PDO $db): array {
  return $db->query("SELECT u.id,u.first_name,u.last_name, (SELECT GROUP_CONCAT(d.name ORDER BY d.name SEPARATOR ', ') FROM departments d WHERE d.program_head_user_id=u.id AND d.is_active=1) departments FROM users u JOIN roles r ON r.id=u.role_id WHERE u.is_active=1 AND r.name='Program Head' ORDER BY u.last_name,u.first_name,u.id")->fetchAll(PDO::FETCH_ASSOC);
 }
 public static function name(PDO $db,int $id): string {
  foreach(self::eligible($db) as $r)if((int)$r['id']===$id)return trim($r['first_name'].' '.$r['last_name']).($r['departments']?' — '.$r['departments']:'');return 'Not assigned / unavailable';
 }
 public static function pending(PDO $db,?int $uid=null): array {
  $q=$db->prepare("SELECT hp.id,hp.application_id,x.scheduled_at,x.venue FROM hiring_processes hp JOIN applications a ON a.id=hp.application_id JOIN hr_examinations x ON x.hiring_process_id=hp.id LEFT JOIN exam_process_evaluator e ON e.hiring_process_id=hp.id WHERE hp.current_stage='hr_processing' AND a.status='active' AND x.approved_at IS NOT NULL AND x.result IS NULL AND x.scheduled_at IS NOT NULL".($uid===null?'':' AND COALESCE(e.evaluator_id,?)=?')." ORDER BY x.scheduled_at,hp.id");
  if($uid!==null && Phase2Policy::role($db,$uid)!=='Program Head')return [];
  $q->execute($uid===null?[]:[self::defaultId($db),$uid]);return $q->fetchAll(PDO::FETCH_ASSOC);
 }
 public static function notify(PDO $db,int $process,int $uid,string $key,string $message): void {
  if(!$uid)return;
  $q=$db->prepare('SELECT application_id FROM hiring_processes WHERE id=?');$q->execute([$process]);$application=(int)$q->fetchColumn();if(!$application)return;
  (new InternalNotification($db))->create(['recipient_user_id'=>$uid,'application_id'=>$application,'hiring_process_id'=>$process,'source_workflow_action_id'=>null,'notification_type'=>'FACULTY_EXAM_ASSIGNED','title'=>'Faculty Examination','message'=>$message,'target_url'=>BASE_URL.'/modules/module5-workflow/hr-review.php?id='.$process.'#workflow-exam','notification_key'=>'FACULTY_EXAM:'.$key.':'.$uid.':'.$process]);
 }
 public static function save(PDO $db,int $process,int $actor,?int $selected): void {
  if(Phase2Policy::role($db,$actor)!=='Academic Head')throw new RuntimeException('Academic Head permission required.');
  $db->beginTransaction();try{
   self::lockAssignments($db);
   $q=$db->prepare("SELECT hp.current_stage,hp.application_id,a.status,x.approved_at,x.result,x.scheduled_at FROM hiring_processes hp JOIN applications a ON a.id=hp.application_id LEFT JOIN hr_examinations x ON x.hiring_process_id=hp.id WHERE hp.id=? FOR UPDATE");$q->execute([$process]);$row=$q->fetch(PDO::FETCH_ASSOC);
   if(!$row||$row['current_stage']!=='hr_processing'||$row['status']!=='active'||!$row['approved_at']||$row['result']!==null)throw new RuntimeException('Only an active, ungraded examination can be reassigned.');
   $old=self::setting($db,$process);$previous=self::activeId($db,$process);
   $next=$selected??self::defaultId($db);
   if(!$next||Phase2Policy::role($db,$next)!=='Program Head')throw new RuntimeException('Select an active Program Head. The default requires an active IT Program Head.');
   if(($old['evaluator_id']===null?$selected===null:(int)$old['evaluator_id']===$selected)){$db->commit();return;}
   $db->prepare('INSERT INTO exam_process_evaluator(hiring_process_id,evaluator_id,updated_by) VALUES(?,?,?) ON DUPLICATE KEY UPDATE evaluator_id=VALUES(evaluator_id),updated_by=VALUES(updated_by),updated_at=NOW()')->execute([$process,$selected,$actor]);
   $db->prepare("INSERT INTO audit_logs(user_id,action,table_name,record_id,description) VALUES(?,'EXAM_EVALUATOR_ASSIGNMENT_CHANGED','hiring_processes',?,?)")->execute([$actor,$process,'Previous evaluator #'.$previous.'; new evaluator #'.$next.($selected===null?' (IT default)':' (manual assignment)')]);
   $audit=(int)$db->lastInsertId();
   if($next!==$previous){
    $db->prepare("UPDATE internal_notifications SET is_read=1,read_at=COALESCE(read_at,NOW()) WHERE hiring_process_id=? AND notification_type='FACULTY_EXAM_ASSIGNED' AND recipient_user_id<>? AND is_read=0")->execute([$process,$next]);
    if($row['scheduled_at']){
     try{self::notify($db,$process,$next,'assignment-'.$audit,'You are now responsible for this applicant’s faculty examination. Existing schedule retained. Review the itinerary for conflicts.');}catch(Throwable $e){error_log('Exam reassignment notification: '.$e->getMessage());}
     require_once __DIR__.'/RecruitmentAvailabilityService.php';
     if((new RecruitmentAvailabilityService($db))->examEvaluatorConflicts($process)){
      $q=$db->prepare("INSERT INTO workflow_actions(hiring_process_id,performed_by,action,from_stage,to_stage,remarks) VALUES(?,?,'EXAM_EVALUATOR_SCHEDULE_CONFLICT','hr_processing','hr_processing',?)");$q->execute([$process,$actor,'Reassigned examination evaluator has an overlapping appointment. The assigned evaluator must review the schedule.']);$action=(int)$db->lastInsertId();
      require_once __DIR__.'/NotificationService.php';(new NotificationService($db))->notifyUsers([$next],['id'=>$process,'application_id'=>$row['application_id']],$action,'FACULTY_EXAM_SCHEDULE_CONFLICT','Faculty Examination Scheduling Conflict','You have an overlapping appointment. Review the existing examination schedule.',BASE_URL.'/modules/module5-workflow/hr-review.php?id='.$process.'#workflow-schedule');
     }
    }
   }
   $db->commit();
  }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
 }
 /** Same date policy as demo/interview; do not evaluate while a revised exam invitation is outstanding. */
 public static function blockReason(PDO $db,int $process,?string $scheduledAt): ?string {
  require_once __DIR__.'/WorkflowDatePolicy.php';WorkflowDatePolicy::state(true);
  require_once __DIR__.'/StageRescheduleAutomationService.php';
  if(StageRescheduleAutomationService::pendingForStage($db,$process,'hr_examination'))return 'Resolve the pending examination schedule proposal before recording results.';
  if(!$scheduledAt||!fhsScheduledActivityTimeAllowed($scheduledAt))return 'Evaluation becomes available at the scheduled examination date and time.';
  $q=$db->prepare("SELECT status FROM recruitment_invitation_confirmations WHERE hiring_process_id=? ORDER BY id DESC LIMIT 1");$q->execute([$process]);$status=$q->fetchColumn();
  if($status!==false&&in_array($status,['proposed','awaiting_confirmation','unclear','alternative_requested','conflict','declined'],true))return 'Resolve the pending applicant examination schedule confirmation before recording results.';
  return null;
 }
}
