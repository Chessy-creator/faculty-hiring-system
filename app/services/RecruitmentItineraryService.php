<?php
require_once __DIR__.'/RecruitmentAvailabilityService.php';
require_once __DIR__.'/TeachingDemoRescheduleGuard.php';
class RecruitmentItineraryService {
 private PDO $db;
 public function __construct(PDO $db){$this->db=$db;}
 public function labels():array{return ['teaching_demo'=>'Teaching Demonstration','program_head_initial_interview'=>'Program Head Interview','academic_head_interview'=>'Academic Head Interview','school_administration_interview'=>'School Administrator Interview'];}
 public function stage(int $process,string $stage):?array{
  $q=$this->db->prepare('SELECT * FROM hiring_stage_arrangements WHERE hiring_process_id=? AND stage=?');$q->execute([$process,$stage]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
 }
 public function invitation(int $process):?array{
  $q=$this->db->prepare("SELECT i.*,CASE WHEN c.purpose='recruitment_resumption' THEN i.proposed_exam_at ELSE x.scheduled_at END exam_at,CASE WHEN c.purpose='recruitment_resumption' THEN i.proposed_venue ELSE x.venue END exam_venue,c.purpose invitation_purpose FROM recruitment_invitation_confirmations i JOIN applicant_communications c ON c.id=i.communication_id LEFT JOIN hr_examinations x ON x.hiring_process_id=i.hiring_process_id WHERE i.hiring_process_id=? AND i.status='confirmed' ORDER BY i.id DESC LIMIT 1");$q->execute([$process]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
 }
 /** Allocate once using the applicant-confirmed start; never alter existing scheduled/evaluated records. */
 public function allocateConfirmed(int $process):void{
  ExamEvaluatorPolicy::lockAssignments($this->db);
  $inv=$this->invitation($process);if(!$inv||empty($inv['exam_at'])||($inv['invitation_purpose']??'')==='recruitment_resumption')return;
  $lock=$this->db->prepare('SELECT id,current_stage FROM hiring_processes WHERE id=? FOR UPDATE');$lock->execute([$process]);$hp=$lock->fetch(PDO::FETCH_ASSOC);
  if(!$hp||in_array($hp['current_stage'],['rejected','denied','withdrawn','hired','completed','approved','pull','dormant','pending_resumption'],true))return;
  $owner=(int)($inv['updated_by']??0);
  $q=$this->db->prepare('SELECT approval_by,updated_by FROM hr_examinations WHERE hiring_process_id=?');$q->execute([$process]);$exam=$q->fetch(PDO::FETCH_ASSOC);
  $owner=(int)($exam['approval_by']??$exam['updated_by']??0);if(!$owner)return;
  $start=new DateTimeImmutable($inv['exam_at']);$date=$start->format('Y-m-d');
  // One 60-minute examination, then 15-minute transition gaps and 60-minute activities.
  $cursor=$start->modify('+75 minutes');$venue=(string)($inv['exam_venue']?:'HR Room');
  foreach($this->labels() as $stage=>$label){
   if(Phase2Policy::skipped($this->db,$process,$stage))continue;
   $existing=$this->stage($process,$stage);
   if($existing){
    if($existing['scheduled_at']){$end=new DateTimeImmutable($existing['scheduled_at']);$cursor=$end->modify('+75 minutes');}
    // Never rewrite existing arrangements, including completed/cancelled stages.
    continue;
   }
   $found=false;
   for($attempt=0;$attempt<96;$attempt++){
    if($cursor->format('Y-m-d')!==$date || $cursor->format('H:i')>'17:00')break;
    $when=$cursor->format('Y-m-d H:i:s');
    $occupied=false;
    try {(new RecruitmentAvailabilityService($this->db))->assertAvailable($when, $venue, $stage, $process);}
    catch(RuntimeException $conflict){$occupied=true;}
    if(!$occupied){$found=true;break;}$cursor=$cursor->modify('+15 minutes');
   }
   if(!$found)break; // Keep confirmed invitation; expose unallocated stages for HR resolution.
   $this->db->prepare("INSERT INTO hiring_stage_arrangements(hiring_process_id,stage,arrangement_mode,scheduled_at,venue,instructions,arrangement_status,updated_by) VALUES(?,?,'onsite',?,?,'Automatically allocated from applicant-confirmed one-day itinerary; subject to evaluation progression.','scheduled',?)")->execute([$process,$stage,$when,$venue,$owner]);
   if($stage==='teaching_demo'){
    $q=$this->db->prepare('SELECT id FROM teaching_demos WHERE hiring_process_id=?');$q->execute([$process]);
    if(!$q->fetchColumn())$this->db->prepare("INSERT INTO teaching_demos(hiring_process_id,scheduled_at,status,created_by) VALUES(?,?,'tentative',?)")->execute([$process,$when,$owner]);
   }
   $cursor=$cursor->modify('+75 minutes');
  }
 }
 public function requests(int $process):array{$q=$this->db->prepare('SELECT r.*,u.first_name,u.last_name FROM recruitment_reschedule_requests r JOIN users u ON u.id=r.requested_by WHERE r.hiring_process_id=? ORDER BY r.id DESC');$q->execute([$process]);return $q->fetchAll(PDO::FETCH_ASSOC);}
 public function request(int $process,string $stage,int $uid,string $when,string $reason):void{
  if(!isset($this->labels()[$stage])||Phase2Policy::skipped($this->db,$process,$stage))throw new RuntimeException('Invalid or bypassed activity.');
  if($stage==='teaching_demo')TeachingDemoRescheduleGuard::assertUnlocked($this->db,$process);
  if(!$this->invitation($process))throw new RuntimeException('Only accepted recruitment itineraries may use this workflow.');
  $current=$this->stage($process,$stage);if(!$current||!$current['scheduled_at']||$current['arrangement_status']!=='scheduled')throw new RuntimeException('No active scheduled activity exists to reschedule.');
  $dt=$this->parse($when);$inv=$this->invitation($process);if(substr($dt,0,10)!==substr($inv['proposed_exam_at'],0,10))throw new RuntimeException('A different recruitment date requires applicant reconfirmation through Communications before submission.');if(trim($reason)==='')throw new RuntimeException('A reason is required.');
  $this->db->prepare("INSERT INTO recruitment_reschedule_requests(hiring_process_id,stage,proposed_at,reason,requested_by,status) VALUES(?,?,?,?,?,'pending')")->execute([$process,$stage,$dt,mb_substr(trim($reason),0,2000),$uid]);
 }
 public function parse(string $when):string{$dt=RecruitmentSchedulePolicy::parse($when);RecruitmentSchedulePolicy::assertValid($when);return $dt->format('Y-m-d H:i:s');}
 public function apply(int $process,string $stage,string $when,string $venue,string $mode,string $link,int $uid,?int $requestId=null):void{
  if(!isset($this->labels()[$stage])||Phase2Policy::skipped($this->db,$process,$stage))throw new RuntimeException('Invalid or bypassed activity.');
  $inv=$this->invitation($process);if(!$inv)throw new RuntimeException('An accepted invitation is required.');
  $when=$this->parse($when);
  if(substr($when,0,10)!==substr($inv['proposed_exam_at'],0,10))throw new RuntimeException('Changing the applicant-confirmed recruitment date requires a new applicant-confirmation workflow; no change was saved.');
  if(($inv['invitation_purpose']??'')!=='recruitment_resumption' && strtotime($when)<=strtotime($inv['exam_at']))throw new RuntimeException('Activities must follow the Faculty examination.');
  if(($inv['invitation_purpose']??'')==='recruitment_resumption' && strtotime($when)<strtotime($inv['exam_at']))throw new RuntimeException('Activities cannot precede the confirmed reporting time.');
  (new RecruitmentAvailabilityService($this->db))->assertAvailable($when,$venue,$stage,$process,$mode);
  if(!in_array($mode,['onsite','virtual','hybrid'],true))throw new RuntimeException('Invalid mode.');
  if($mode!=='onsite'&&(!filter_var($link,FILTER_VALIDATE_URL)||parse_url($link,PHP_URL_SCHEME)!=='https'))throw new RuntimeException('Virtual links require HTTPS.');
  if($mode==='onsite')$link='';
  $this->db->beginTransaction();try{
   ExamEvaluatorPolicy::lockAssignments($this->db);
   $lock=$this->db->prepare('SELECT * FROM hiring_processes WHERE id=? FOR UPDATE');$lock->execute([$process]);$hp=$lock->fetch(PDO::FETCH_ASSOC);if(!$hp)throw new RuntimeException('Hiring process missing.');
   if(Phase2Policy::skipped($this->db,$process,$stage))throw new RuntimeException('A bypassed stage cannot be scheduled.');
   if($stage==='teaching_demo')TeachingDemoRescheduleGuard::assertUnlocked($this->db,$process);
   if(in_array($hp['current_stage'],['rejected','denied','withdrawn','hired','completed','approved','pull','dormant','pending_resumption'],true))throw new RuntimeException('Inactive hiring process.');
   $original=$this->stage($process,$stage);
   if($original && $original['arrangement_status']!=='scheduled')throw new RuntimeException('Completed/cancelled activities cannot be rescheduled.');
   $order=array_keys($this->labels());$index=array_search($stage,$order,true);
   foreach($order as $i=>$other){if($other===$stage)continue;$r=$this->stage($process,$other);if(!$r||!$r['scheduled_at']||$r['arrangement_status']!=='scheduled')continue;if($i<$index&&strtotime($r['scheduled_at'])+75*60>strtotime($when))throw new RuntimeException('Activity must follow the preceding stage by at least 75 minutes.');if($i>$index&&strtotime($when)+75*60>strtotime($r['scheduled_at']))throw new RuntimeException('Activity must precede the next stage by at least 75 minutes.');}
   (new RecruitmentAvailabilityService($this->db))->assertAvailable($when,$venue,$stage,$process,$mode);
   $old=$original['scheduled_at']??null;
   $q=$this->db->prepare("INSERT INTO hiring_stage_arrangements(hiring_process_id,stage,scheduled_at,venue,arrangement_mode,meeting_url,instructions,arrangement_status,updated_by) VALUES(?,?,?,?,?,?,'HR-controlled recruitment itinerary','scheduled',?) ON DUPLICATE KEY UPDATE scheduled_at=VALUES(scheduled_at),venue=VALUES(venue),arrangement_mode=VALUES(arrangement_mode),meeting_url=VALUES(meeting_url),updated_by=VALUES(updated_by)");$q->execute([$process,$stage,$when,$venue,$mode,$link?:null,$uid]);
   if($stage==='teaching_demo'){$q=$this->db->prepare("INSERT INTO teaching_demos(hiring_process_id,scheduled_at,status,created_by) VALUES(?,?,'tentative',?) ON DUPLICATE KEY UPDATE scheduled_at=VALUES(scheduled_at)");$q->execute([$process,$when,$uid]);}
   $this->db->prepare('INSERT INTO recruitment_itinerary_history(hiring_process_id,stage,old_at,new_at,changed_by,request_id) VALUES(?,?,?,?,?,?)')->execute([$process,$stage,$old,$when,$uid,$requestId]);
   if($requestId)$this->db->prepare("UPDATE recruitment_reschedule_requests SET status='approved',reviewed_by=?,reviewed_at=NOW() WHERE id=? AND hiring_process_id=? AND status='pending'")->execute([$uid,$requestId,$process]);
   $this->db->commit();
  }catch(Throwable $e){$this->db->rollBack();throw $e;}
 }
 public function reject(int $process,int $request,int $uid):void{$q=$this->db->prepare("UPDATE recruitment_reschedule_requests SET status='rejected',reviewed_by=?,reviewed_at=NOW() WHERE id=? AND hiring_process_id=? AND status='pending'");$q->execute([$uid,$request,$process]);if(!$q->rowCount())throw new RuntimeException('Pending request not found.');}
}
