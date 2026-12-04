<?php
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/RecruitmentAvailabilityService.php';
/** Revision B: one invitation per outgoing communication; no stage advancement. */
final class SchedulingReplyService {
 private PDO $db;
 public function __construct(){ $this->db=Database::getConnection(); }
 /** Resolve the newest matching hiring process from a registered applicant; never infer from email alone. */
 public function resolveProcess(int $applicant, ?int $requested=null):int {
  $sql="SELECT hp.id FROM hiring_processes hp JOIN applications a ON a.id=hp.application_id LEFT JOIN hr_examinations x ON x.hiring_process_id=hp.id WHERE a.applicant_id=? AND a.status='active' AND (x.result IS NULL) AND hp.current_stage='hr_processing'";
  $args=[$applicant];if($requested){$sql.=' AND hp.id=?';$args[]=$requested;}
  $sql.=' ORDER BY hp.id DESC LIMIT 1';$q=$this->db->prepare($sql);$q->execute($args);$id=(int)$q->fetchColumn();
  if(!$id)throw new RuntimeException('Applicant must be officially registered with an active HR-stage application.');return $id;
 }
 public function proposal(array $post, int $process=0):array {
  // One proposed reporting time. Individual stage times are not invented.
  $v=trim((string)($post['proposed_exam_at']??''));
  $date=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$v);
  if(!$date||$date->format('Y-m-d\TH:i')!==$v)throw new RuntimeException('Enter a valid recruitment date and starting time.');
  RecruitmentSchedulePolicy::assertValid($date->format('Y-m-d H:i:s'));
  $venue=trim((string)($post['proposed_venue']??'HR Room'));
  if($venue===''||strlen($venue)>255)throw new RuntimeException('Enter a valid venue.');
  (new RecruitmentAvailabilityService($this->db))->assertAvailable($date->format('Y-m-d H:i:s'), $venue, 'hr_examination', $process);
  $times=['proposed_exam_at'=>$date->format('Y-m-d H:i:s'),
          'proposed_demo_at'=>null,'proposed_program_at'=>null,
          'proposed_academic_at'=>null,'proposed_admin_at'=>null,
          'proposed_venue'=>$venue];
  $times['schedule']=self::scheduleText($times['proposed_exam_at']);
  return $times;
 }
 /** Same schedule wording as the original registration invitation, for safe follow-ups. */
 public static function scheduleText(string $when):string {
  $date=new DateTimeImmutable($when);
  return 'Proposed one-day recruitment date: '.$date->format('F j, Y').
   '; reporting/start time: '.$date->format('g:i A').
   '. Activities in order: Faculty examination, teaching demonstration, Program Head interview, Academic Head interview, School Administration interview. Individual activity times will be coordinated during the recruitment day; subsequent activities depend on the relevant prior-stage results.';
 }
 /** Check whether a new proposal can safely change an existing, unstarted itinerary. */
 public function revisionPlan(int $process,string $newWhen,string $newVenue):array {
  $q=$this->db->prepare('SELECT x.*,hp.current_stage,a.status application_status FROM hr_examinations x JOIN hiring_processes hp ON hp.id=x.hiring_process_id JOIN applications a ON a.id=hp.application_id WHERE x.hiring_process_id=? FOR UPDATE');
  $q->execute([$process]);$x=$q->fetch(PDO::FETCH_ASSOC);
  if(!$x||$x['application_status']!=='active'||$x['current_stage']!=='hr_processing'||$x['result']!==null||!$x['approved_at']||!$x['scheduled_at'])throw new RuntimeException('This recruitment has progressed; its confirmed examination and itinerary cannot be replaced.');
  $q=$this->db->prepare("SELECT COUNT(*) FROM recruitment_invitation_confirmations WHERE hiring_process_id=? AND status='confirmed'");$q->execute([$process]);
  if(!$q->fetchColumn())throw new RuntimeException('No applicant-confirmed itinerary exists to replace. Review the recruitment schedule manually.');
  RecruitmentSchedulePolicy::assertValid($newWhen);
  $q=$this->db->prepare('SELECT * FROM teaching_demos WHERE hiring_process_id=? FOR UPDATE');$q->execute([$process]);$demo=$q->fetch(PDO::FETCH_ASSOC)?:null;
  if($demo){
   if(!in_array($demo['status'],['tentative','scheduled'],true))throw new RuntimeException('Teaching demonstration has progressed; the schedule cannot be replaced here.');
   $q=$this->db->prepare('SELECT COUNT(*) FROM evaluations WHERE teaching_demo_id=?');$q->execute([$demo['id']]);if($q->fetchColumn())throw new RuntimeException('Teaching demonstration evaluations exist; use stage scheduling controls.');
  }
  $q=$this->db->prepare('SELECT * FROM hiring_stage_arrangements WHERE hiring_process_id=? FOR UPDATE');$q->execute([$process]);$stages=$q->fetchAll(PDO::FETCH_ASSOC);
  foreach($stages as $stage){
   if($stage['arrangement_status']!=='scheduled'||$stage['arrangement_mode']!=='onsite'||$stage['meeting_url']||$stage['recording_url']||!str_starts_with((string)$stage['instructions'],'Automatically allocated from applicant-confirmed one-day itinerary')||substr((string)$stage['scheduled_at'],0,10)!==substr($x['scheduled_at'],0,10)||strcasecmp(trim((string)$stage['venue']),trim((string)$x['venue']))!==0)
    throw new RuntimeException('Some activities have been changed or completed. Review their scheduling controls before replacing the full itinerary.');
  }
  $q=$this->db->prepare("SELECT COUNT(*) FROM recruitment_reschedule_requests WHERE hiring_process_id=? AND status='pending'");$q->execute([$process]);if($q->fetchColumn())throw new RuntimeException('Resolve pending stage reschedule requests first.');
  $q=$this->db->prepare("SELECT COUNT(*) FROM recruitment_reschedule_notifications n JOIN recruitment_reschedule_requests r ON r.id=n.request_id WHERE r.hiring_process_id=? AND n.state IN ('awaiting_confirmation','unclear')");$q->execute([$process]);if($q->fetchColumn())throw new RuntimeException('Resolve pending activity confirmations first.');
  $newExam=strtotime($newWhen);$oldExam=strtotime($x['scheduled_at']);$shifted=[];
  foreach($stages as $stage){
   $new=date('Y-m-d H:i:s',$newExam+strtotime($stage['scheduled_at'])-$oldExam);
   if(substr($new,0,10)!==substr($newWhen,0,10))throw new RuntimeException('The proposed start time would move a recruitment activity to another day. Choose an earlier time.');
   RecruitmentSchedulePolicy::assertValid($new);
   $shifted[]=['stage'=>$stage,'new_at'=>$new];
  }
  if($demo && $demo['scheduled_at'] && substr($demo['scheduled_at'],0,10)!==substr($x['scheduled_at'],0,10))throw new RuntimeException('Teaching demonstration has a separately edited date.');
  $availability = new RecruitmentAvailabilityService($this->db);
  $availability->assertAvailable($newWhen, $newVenue, 'hr_examination', $process);
  foreach ($shifted as $item) {
   $availability->assertAvailable($item['new_at'], $newVenue, (string)$item['stage']['stage'], $process);
  }
  return ['exam'=>$x,'demo'=>$demo,'stages'=>$shifted];
 }
 /** Register a new, uniquely tracked invitation without re-registering the applicant. */
 public function registerFollowUp(int $communication,array $source,array $proposal,bool $change,int $uid):void {
  $process=(int)$source['hiring_process_id'];
  $q=$this->db->prepare('SELECT id FROM recruitment_invitation_confirmations WHERE hiring_process_id=? ORDER BY id DESC LIMIT 1 FOR UPDATE');$q->execute([$process]);
  if((int)$q->fetchColumn()!==(int)$source['id'])throw new RuntimeException('A newer invitation exists. Refresh before sending another.');
  $q=$this->db->prepare('SELECT hp.current_stage,a.status,x.result,x.scheduled_at,x.approved_at FROM hiring_processes hp JOIN applications a ON a.id=hp.application_id JOIN hr_examinations x ON x.hiring_process_id=hp.id WHERE hp.id=? FOR UPDATE');$q->execute([$process]);$state=$q->fetch(PDO::FETCH_ASSOC);
  if(!$state||$state['current_stage']!=='hr_processing'||$state['status']!=='active'||$state['result']!==null||!$state['approved_at'])throw new RuntimeException('This hiring process is no longer eligible for invitation actions.');
  $allowed=$change?['confirmed','awaiting_confirmation','unclear','alternative_requested','conflict']:['awaiting_confirmation','unclear'];
  if(!in_array($source['status'],$allowed,true))throw new RuntimeException('The latest invitation status no longer supports this action. Refresh the page.');
  if(!$change && strtotime($proposal['proposed_exam_at'])<=time())throw new RuntimeException('The invitation date has passed. Propose a new date instead.');
  if(!$change && $proposal['proposed_exam_at']!==$source['proposed_exam_at'])throw new RuntimeException('Resending must retain the original proposed time.');
  if($change && $proposal['proposed_exam_at']===$source['proposed_exam_at'] && $proposal['proposed_venue']===$source['proposed_venue'])throw new RuntimeException('Choose a different date, time or venue.');
  if($state['scheduled_at']){
   if(!ExamEvaluatorPolicy::canEvaluate($this->db,$process,$uid))throw new RuntimeException('Only the assigned examination evaluator may revise a confirmed examination.');
   $this->revisionPlan($process,$proposal['proposed_exam_at'],$proposal['proposed_venue']);
  }
  elseif($source['status']==='confirmed')throw new RuntimeException('No confirmed examination time is available for this applicant.');
  $q=$this->db->prepare('INSERT INTO recruitment_invitation_confirmations(communication_id,hiring_process_id,reply_token,proposed_exam_at,proposed_demo_at,proposed_program_at,proposed_academic_at,proposed_admin_at,proposed_venue,status) VALUES(?,?,?,?,?,?,?,?,?,"proposed")');
  $q->execute([$communication,$process,bin2hex(random_bytes(16)),$proposal['proposed_exam_at'],$proposal['proposed_demo_at']??null,$proposal['proposed_program_at']??null,$proposal['proposed_academic_at']??null,$proposal['proposed_admin_at']??null,$proposal['proposed_venue']]);
 }
 public function register(int $communication,int $applicant,int $process,array $proposal):void {
  require_once __DIR__.'/ExamInvitationEligibilityService.php';
  ExamInvitationEligibilityService::ensure($this->db,$process,(int)($_SESSION['user']['id']??0));
  $q=$this->db->prepare('SELECT hp.id,x.approved_at,x.result,x.scheduled_at FROM hiring_processes hp JOIN applications a ON a.id=hp.application_id JOIN hr_examinations x ON x.hiring_process_id=hp.id WHERE hp.id=? AND a.applicant_id=?');$q->execute([$process,$applicant]);$r=$q->fetch(PDO::FETCH_ASSOC);
  if(!$r||!$r['approved_at']||$r['result']!==null||$r['scheduled_at'])throw new RuntimeException('The registered applicant must have an unscheduled, incomplete Faculty examination.');
  $q=$this->db->prepare("SELECT COUNT(*) FROM recruitment_invitation_confirmations WHERE hiring_process_id=? AND status IN ('proposed','awaiting_confirmation','confirmed')");$q->execute([$process]);if($q->fetchColumn())throw new RuntimeException('An active invitation already exists. Review it before issuing another proposal.');
  $token=bin2hex(random_bytes(16));$q=$this->db->prepare('INSERT INTO recruitment_invitation_confirmations(communication_id,hiring_process_id,reply_token,proposed_exam_at,proposed_demo_at,proposed_program_at,proposed_academic_at,proposed_admin_at,proposed_venue,status) VALUES(?,?,?,?,?,?,?,?,?,"proposed")');
  $q->execute([$communication,$process,$token,$proposal['proposed_exam_at'],$proposal['proposed_demo_at'],$proposal['proposed_program_at'],$proposal['proposed_academic_at'],$proposal['proposed_admin_at'],$proposal['proposed_venue']]);
 }
 public function markSent(int $communication):void {
  $this->db->beginTransaction();try{
   $q=$this->db->prepare('SELECT * FROM recruitment_invitation_confirmations WHERE communication_id=? FOR UPDATE');$q->execute([$communication]);$row=$q->fetch(PDO::FETCH_ASSOC);
   if($row && $row['status']==='proposed'){
    // A confirmed itinerary remains in place until the replacement is actually accepted.
    $q=$this->db->prepare("UPDATE recruitment_invitation_confirmations SET status='rescheduled',updated_at=NOW() WHERE hiring_process_id=? AND id<? AND status IN ('awaiting_confirmation','unclear','alternative_requested','conflict','declined')");$q->execute([$row['hiring_process_id'],$row['id']]);
    $q=$this->db->prepare("UPDATE recruitment_invitation_confirmations SET status='awaiting_confirmation' WHERE id=? AND status='proposed'");$q->execute([$row['id']]);
   }
   $this->db->commit();
  }catch(Throwable $e){$this->db->rollBack();throw $e;}
 }
 public function outgoingBody(int $communication,string $body):string {
  $q=$this->db->prepare('SELECT reply_token FROM recruitment_invitation_confirmations WHERE communication_id=?');$q->execute([$communication]);$t=$q->fetchColumn();
  return $t?$body."\n\nPlease include this reference in your reply: [FH-".$t."]":$body;
 }
 public function classify(string $body):string {
  // Strip quoted threads before inspecting applicant words. Graph text may have no newlines.
  $body=preg_replace('/\[FH-[a-f0-9]{32}\]/i','',$body);
  $body=preg_split('/\bOn\s+(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun)[a-z]*,?[^\r\n]{0,180}\bwrote\s*:|(?:^|\R)\s*(?:From:|-----Original Message-----|Sent from my|>)/iu',$body,2)[0]??'';
  $body=preg_split('/Please include this reference in your reply:|Response Instructions:|Greetings!|Thank you for your application/i',$body,2)[0]??'';
  $body=trim(mb_substr($body,0,1200));
  if(preg_match('/\b(?:withdraw|withdrawing|no longer interested|not interested|decline (?:the |my )?(?:application|invitation)|cancel my application)\b/i',$body))return 'declined';
  if(preg_match('/\b(?:another|different|instead|reschedul|re.?schedul|change (?:the |my )?(?:date|time|schedule)|not available (?:on|at)|alternative|adjust(?:ed|ment)?|could we|can we move|other date|cannot attend|can.t attend|unable to attend|won.t be able to attend|request a different schedule)\b/i',$body)
   ||preg_match('/(?:ibang\s+(?:araw|oras|petsa|schedule)|pa.?resched|hindi\s+(?:po\s+)?(?:pwede|puwede|maaari|makakadalo)|pwede\s+(?:po\s+)?(?:ba\s+)?(?:ibang|ilipat))/iu',$body))return 'alternative_requested';
  if(preg_match('/\b(?:i (?:confirm|accept|agree)|confirmed|i will attend|i.ll attend|see you (?:then|there)|yes,? (?:i (?:can|will)|confirmed)|schedule (?:is|works) (?:fine|good|for me)|available on the proposed|accept and confirm)\b/i',$body)
   ||preg_match('/(?:pupunta\s+(?:po\s+)?ako|dadalo\s+(?:po\s+)?ako|makakadalo\s+(?:po\s+)?ako|sige\s+po[,.! ]+(?:pu?punta|punta)\s+(?:po\s+)?ako|oo\s+po[,.! ]+(?:pupunta|punta|dadalo))/iu',$body))return 'accepted';
  return 'unclear';
 }
 private function applyRevision(array $invitation,array $plan):void {
  $process=(int)$invitation['hiring_process_id'];$newWhen=$invitation['proposed_exam_at'];$venue=$invitation['proposed_venue'];
  $exam=$plan['exam'];$owner=(int)($exam['approval_by']?:$exam['updated_by']);
  if(!$owner)throw new RuntimeException('No HR owner is recorded for the existing itinerary.');
  $q=$this->db->prepare('UPDATE hr_examinations SET scheduled_at=?,venue=?,updated_by=? WHERE hiring_process_id=? AND result IS NULL AND scheduled_at=?');
  $q->execute([$newWhen,$venue,$owner,$process,$exam['scheduled_at']]);if($q->rowCount()!==1)throw new RuntimeException('The confirmed examination was updated concurrently.');
  if($plan['demo'] && $plan['demo']['scheduled_at']){
   $move=date('Y-m-d H:i:s',strtotime($newWhen)+strtotime($plan['demo']['scheduled_at'])-strtotime($exam['scheduled_at']));
   $q=$this->db->prepare("UPDATE teaching_demos SET scheduled_at=? WHERE id=? AND status IN ('tentative','scheduled') AND scheduled_at=?");$q->execute([$move,$plan['demo']['id'],$plan['demo']['scheduled_at']]);if($q->rowCount()!==1)throw new RuntimeException('Teaching demonstration changed concurrently.');
  }
  foreach($plan['stages'] as $item){
   $old=$item['stage'];$q=$this->db->prepare("UPDATE hiring_stage_arrangements SET scheduled_at=?,venue=?,updated_by=? WHERE id=? AND arrangement_status='scheduled' AND scheduled_at=?");
   $q->execute([$item['new_at'],$venue,$owner,$old['id'],$old['scheduled_at']]);if($q->rowCount()!==1)throw new RuntimeException('A recruitment activity changed concurrently.');
   $this->db->prepare('INSERT INTO recruitment_itinerary_history(hiring_process_id,stage,old_at,new_at,changed_by) VALUES(?,?,?,?,?)')->execute([$process,$old['stage'],$old['scheduled_at'],$item['new_at'],$owner]);
  }
  $this->db->prepare("UPDATE recruitment_invitation_confirmations SET status='rescheduled',updated_at=NOW() WHERE hiring_process_id=? AND id<>? AND status='confirmed'")->execute([$process,$invitation['id']]);
 }
 public function processInbox():int {
  // Graph receivedDateTime is stored in UTC; historical communication sent_at values
  // were written with NOW() in server-local time. Allow the maximum practical
  // timezone offset for older records while requiring the exact secret reply token,
  // intended recipient and one-time reply record to authorize confirmation.

  $sql="SELECT m.id,m.sender,m.body_text,m.received_at,i.id invitation_id,i.reply_token,i.status,c.recipient,c.sent_at,i.proposed_exam_at,i.proposed_demo_at FROM outlook_messages m JOIN recruitment_invitation_confirmations i ON m.body_text LIKE CONCAT('%[FH-',i.reply_token,']%') JOIN applicant_communications c ON c.id=i.communication_id WHERE c.state='sent_to_graph' AND m.received_at>=DATE_SUB(c.sent_at, INTERVAL 14 HOUR) AND i.status IN ('awaiting_confirmation','unclear','alternative_requested','conflict') AND LOWER(m.sender)=LOWER(c.recipient) AND NOT EXISTS (SELECT 1 FROM recruitment_invitation_replies rr WHERE rr.message_id=m.id) ORDER BY m.id,i.id DESC LIMIT 100";
  $rows=$this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC);$processed=0;
  foreach($rows as $m){
   try {$this->db->beginTransaction();
    // Lock before the first snapshot read; shared with applicant-specific assignments.
    ExamEvaluatorPolicy::lockAssignments($this->db);
    $q=$this->db->prepare('SELECT i.*,c.state,c.purpose FROM recruitment_invitation_confirmations i JOIN applicant_communications c ON c.id=i.communication_id WHERE i.id=? FOR UPDATE');$q->execute([$m['invitation_id']]);$i=$q->fetch(PDO::FETCH_ASSOC);
    if(!$i||!in_array($i['status'],['awaiting_confirmation','unclear','alternative_requested','conflict'],true)||$i['state']!=='sent_to_graph'){$this->db->rollBack();continue;}
    $latest=$this->db->prepare("SELECT MAX(i2.id) FROM recruitment_invitation_confirmations i2 JOIN applicant_communications c2 ON c2.id=i2.communication_id WHERE i2.hiring_process_id=? AND c2.state='sent_to_graph' AND i2.status IN ('awaiting_confirmation','unclear','alternative_requested','conflict','confirmed')");
    $latest->execute([$i['hiring_process_id']]);
    if((int)$latest->fetchColumn()!==(int)$i['id']){$this->db->rollBack();continue;}
    $replyText=preg_replace('/\[FH-[a-f0-9]{32}\]/i','',(string)$m['body_text']);
    $result=$this->classify($replyText);$status=$result;$resumptionResult=null;
    $isResumption=($i['purpose']??'')==='recruitment_resumption';
    if($result==='accepted' && $isResumption){
     require_once __DIR__.'/RecruitmentResumptionService.php';
     $this->db->exec('SAVEPOINT resume_confirmation');
     try{$resumptionResult=RecruitmentResumptionService::confirm($this->db,$i);$status='confirmed';}
     catch(PDOException $e){throw $e;}
     catch(RuntimeException $e){$this->db->exec('ROLLBACK TO SAVEPOINT resume_confirmation');$status='conflict';error_log('Resumption confirmation: '.$e->getMessage());}
    }elseif($result==='accepted'){
     // Commit a first proposal, or safely replace a still-unstarted confirmed itinerary.
     $q=$this->db->prepare('SELECT x.*,hp.current_stage FROM hr_examinations x JOIN hiring_processes hp ON hp.id=x.hiring_process_id WHERE x.hiring_process_id=? FOR UPDATE');$q->execute([$i['hiring_process_id']]);$x=$q->fetch(PDO::FETCH_ASSOC);
     $q=$this->db->prepare('SELECT * FROM teaching_demos WHERE hiring_process_id=? FOR UPDATE');$q->execute([$i['hiring_process_id']]);$demo=$q->fetch(PDO::FETCH_ASSOC);
     $q=$this->db->prepare('SELECT COUNT(*) FROM hiring_stage_arrangements WHERE hiring_process_id=?');$q->execute([$i['hiring_process_id']]);$arrangements=(int)$q->fetchColumn();
     if($x && $x['scheduled_at'] && $x['result']===null && $x['current_stage']==='hr_processing'){
      $plan=null;
      try{$plan=$this->revisionPlan((int)$i['hiring_process_id'],$i['proposed_exam_at'],$i['proposed_venue']);}
      catch(PDOException $databaseError){throw $databaseError;}
      catch(RuntimeException $revisionError){$status='conflict';error_log('Invitation revision requires review: '.$revisionError->getMessage());}
      if($plan!==null){$this->applyRevision($i,$plan);$status='confirmed';}
     }elseif(!$x||!$x['approved_at']||$x['result']!==null||$x['scheduled_at']||$x['current_stage']!=='hr_processing'||$demo||$arrangements)$status='conflict';
     else {
      $venue=$i['proposed_venue'];$when=$i['proposed_exam_at'];
      $clash=false;
      try {
       $available = new RecruitmentAvailabilityService($this->db);
       $available->assertAvailable($when, $venue, 'hr_examination', (int)$i['hiring_process_id']);
       foreach (['proposed_demo_at'=>'teaching_demo','proposed_program_at'=>'program_head_initial_interview','proposed_academic_at'=>'academic_head_interview','proposed_admin_at'=>'school_administration_interview'] as $field=>$stage) {
        if (!empty($i[$field])) $available->assertAvailable($i[$field], $venue, $stage, (int)$i['hiring_process_id']);
       }
      } catch (RuntimeException $invalidSchedule) {
       $clash=true;
       error_log('Invitation confirmation schedule needs review: '.$invalidSchedule->getMessage());
      }
      if($clash)$status='conflict';else {
       $q=$this->db->prepare('UPDATE hr_examinations SET scheduled_at=?,venue=?,updated_by=approval_by WHERE hiring_process_id=? AND scheduled_at IS NULL');$q->execute([$when,$venue,$i['hiring_process_id']]);if($q->rowCount()!==1)throw new RuntimeException('Examination schedule changed concurrently.');
       if($i['proposed_demo_at']){$q=$this->db->prepare("INSERT INTO teaching_demos(hiring_process_id,scheduled_at,status,created_by) VALUES(?,?,'tentative',?)");$q->execute([$i['hiring_process_id'],$i['proposed_demo_at'],$x['approval_by']]);}
       foreach(['proposed_demo_at'=>'teaching_demo','proposed_program_at'=>'program_head_initial_interview','proposed_academic_at'=>'academic_head_interview','proposed_admin_at'=>'school_administration_interview'] as $f=>$stage){if(!$i[$f])continue;$q=$this->db->prepare("INSERT INTO hiring_stage_arrangements(hiring_process_id,stage,arrangement_mode,scheduled_at,venue,instructions,arrangement_status,updated_by) VALUES(?,?,'onsite',?,?,'Confirmed by applicant; activities subject to preceding recruitment stages.','scheduled',?)");$q->execute([$i['hiring_process_id'],$stage,$i[$f],$venue,$x['approval_by']]);}
       $status='confirmed';
      }
     }

    }
    $q=$this->db->prepare('INSERT IGNORE INTO recruitment_invitation_replies(invitation_id,message_id,interpretation,received_at,excerpt) VALUES(?,?,?,?,?)');
    $q->execute([$i['id'],$m['id'],$result,$m['received_at'],mb_substr(trim($replyText),0,1000)]);
    if(!$q->rowCount()){$this->db->rollBack();continue;}
    $q=$this->db->prepare('UPDATE recruitment_invitation_confirmations SET status=?,last_reply_message_id=?,reply_excerpt=?,confirmed_at=IF(?="confirmed",NOW(),NULL),updated_at=NOW() WHERE id=?');
    $q->execute([$status,$m['id'],mb_substr(trim($replyText),0,1000),$status,$i['id']]);
    if($status==='confirmed' && $isResumption){
     try{RecruitmentResumptionService::notify($this->db,$resumptionResult);}catch(Throwable $e){error_log('Resumption notification: '.$e->getMessage());}
    }elseif($status==='confirmed'){
     require_once __DIR__.'/RecruitmentItineraryService.php';
     (new RecruitmentItineraryService($this->db))->allocateConfirmed((int)$i['hiring_process_id']);
     require_once __DIR__.'/ExamEvaluatorPolicy.php';
     $examUid=ExamEvaluatorPolicy::activeId($this->db,(int)$i['hiring_process_id']);
     try{ExamEvaluatorPolicy::notify($this->db,(int)$i['hiring_process_id'],$examUid,'confirmation-'.(int)$i['id'],'The applicant confirmed the faculty examination schedule. Review the recruitment itinerary.');}catch(Throwable $noticeError){error_log('Exam assignment notification: '.$noticeError->getMessage());}
    }
    $this->db->commit();$processed++;
   }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Invitation reply '.$m['id'].': '.$e->getMessage());}
  }
  return $processed;
 }
 public function statusRows(?int $applicant=null, ?int $process=null):array {
  $sql="SELECT i.*,c.recipient,c.applicant_id,c.state communication_state,c.subject communication_subject,c.sent_at,TRIM(CONCAT(COALESCE(ap.first_name,''),' ',COALESCE(ap.last_name,''))) applicant_name,
   hp.current_stage,c.purpose,x.result exam_result,CASE WHEN hp.current_stage='pending_resumption' THEN NULL ELSE x.scheduled_at END confirmed_exam_at,x.venue confirmed_venue,
   (SELECT d.id FROM intake_drafts d WHERE d.official_applicant_id=c.applicant_id ORDER BY d.id DESC LIMIT 1) intake_id
   FROM recruitment_invitation_confirmations i JOIN applicant_communications c ON c.id=i.communication_id
   JOIN hiring_processes hp ON hp.id=i.hiring_process_id LEFT JOIN hr_examinations x ON x.hiring_process_id=hp.id LEFT JOIN applicants ap ON ap.id=c.applicant_id
   WHERE i.id=(SELECT MAX(n.id) FROM recruitment_invitation_confirmations n WHERE n.hiring_process_id=i.hiring_process_id)";$args=[];
  if($applicant){$sql.=' AND c.applicant_id=?';$args[]=$applicant;}
  if($process){$sql.=' AND i.hiring_process_id=?';$args[]=$process;}
  $sql.=' ORDER BY i.id DESC LIMIT 500';$q=$this->db->prepare($sql);$q->execute($args);return $q->fetchAll(PDO::FETCH_ASSOC);
 }
 public function markReviewed(int $id,int $uid):void {
  if(!$id)throw new RuntimeException('Invalid invitation.');
  $q=$this->db->prepare("UPDATE recruitment_invitation_confirmations SET reviewed_by=?,reviewed_at=NOW() WHERE id=? AND status IN ('alternative_requested','declined','unclear','conflict')");$q->execute([$uid,$id]);
  if(!$q->rowCount())throw new RuntimeException('Invitation cannot be reviewed in its current state.');
 }
}
