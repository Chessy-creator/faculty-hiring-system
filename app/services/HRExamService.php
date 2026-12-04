<?php
require_once __DIR__.'/../models/TeachingDemo.php';
require_once __DIR__.'/RecruitmentAvailabilityService.php';
require_once __DIR__.'/../models/Document.php';
require_once __DIR__.'/WorkflowService.php';
require_once __DIR__.'/HRExamNotificationService.php';
require_once __DIR__.'/ExamEvaluatorPolicy.php';
final class HRExamService {
 private PDO $db;
 public function __construct(PDO $db){$this->db=$db;}
 public function exam(int $id):?array{$s=$this->db->prepare('SELECT * FROM hr_examinations WHERE hiring_process_id=?');$s->execute([$id]);return $s->fetch(PDO::FETCH_ASSOC)?:null;}
 public function evidence(int $id):array{$s=$this->db->prepare('SELECT e.* FROM hr_exam_evidence e JOIN hr_examinations x ON e.examination_id=x.id WHERE x.hiring_process_id=? ORDER BY e.id DESC');$s->execute([$id]);return $s->fetchAll(PDO::FETCH_ASSOC);}
 private function role(int $uid):string{$s=$this->db->prepare('SELECT r.name FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=? AND u.is_active=1');$s->execute([$uid]);return (string)$s->fetchColumn();}
 private function process(int $id,bool $lock=false):array{$s=$this->db->prepare('SELECT current_stage FROM hiring_processes WHERE id=?'.($lock?' FOR UPDATE':''));$s->execute([$id]);$p=$s->fetch(PDO::FETCH_ASSOC);if(!$p)throw new RuntimeException('Hiring record not found.');return $p;}
 private function audit(int $id,int $uid,string $action,string $note):void{$s=$this->db->prepare('INSERT INTO workflow_actions(hiring_process_id,performed_by,action,from_stage,to_stage,remarks) SELECT id,?, ?, current_stage,current_stage,? FROM hiring_processes WHERE id=?');$s->execute([$uid,$action,$note,$id]);}
 private function date(string $v):string{RecruitmentSchedulePolicy::assertValid($v);return RecruitmentSchedulePolicy::parse($v)->format('Y-m-d H:i:s');}
 public function schedule(int $id,int $uid,array $post):void{
  $c=$this->db->prepare("SELECT COUNT(*) FROM recruitment_invitation_confirmations WHERE hiring_process_id=? AND status='confirmed'");$c->execute([$id]);if($c->fetchColumn())throw new RuntimeException('Use the centralized itinerary for a confirmed invitation.');
  if($this->role($uid)!=='HR')throw new RuntimeException('HR permission required.');
  $when=$this->date((string)($post['exam_at']??''));$venue=trim((string)($post['exam_venue']??''));if(!$venue||strlen($venue)>255)throw new RuntimeException('Enter a valid examination venue.');
  $demoInput=trim((string)($post['demo_at']??''));$demoWhen=$demoInput!==''?$this->date($demoInput):null;
  $mode=(string)($post['arrangement_mode']??'onsite');$demoVenue=trim((string)($post['demo_venue']??''));$link=trim((string)($post['meeting_url']??''));
  if($demoWhen){if(!in_array($mode,['onsite','virtual','hybrid'],true)||($mode!=='virtual'&&!$demoVenue)||($mode!=='onsite'&&(!filter_var($link,FILTER_VALIDATE_URL)||parse_url($link,PHP_URL_SCHEME)!=='https')))throw new RuntimeException('Demonstration venue/mode/link invalid.');}
  $this->db->beginTransaction();try{ExamEvaluatorPolicy::lockAssignments($this->db);
   (new RecruitmentAvailabilityService($this->db))->assertAvailable($when,$venue,'hr_examination',$id);
   if($demoWhen)(new RecruitmentAvailabilityService($this->db))->assertAvailable($demoWhen,$demoVenue,'teaching_demo',$id,$mode);
   $p=$this->process($id,true);$x=$this->exam($id);if($p['current_stage']!=='hr_processing'||!$x||!$x['approved_at']||$x['result']!==null||$x['scheduled_at'])throw new RuntimeException('Initial scheduling requires an unscheduled, active examination. Only the assigned evaluator may change an existing schedule.');
   $conflictExam=$this->db->prepare('SELECT id FROM hr_examinations WHERE hiring_process_id<>? AND scheduled_at>DATE_SUB(?,INTERVAL 60 MINUTE) AND scheduled_at<DATE_ADD(?,INTERVAL 60 MINUTE) AND LOWER(venue)=LOWER(?) LIMIT 1');
   $conflictExam->execute([$id,$when,$when,$venue]);if($conflictExam->fetch())throw new RuntimeException('Examination venue is booked within this 60-minute window.');
   if($demoWhen && strtotime($demoWhen)<strtotime($when)+75*60)throw new RuntimeException('Teaching Demo must be at least 75 minutes after the Faculty Examination.');
   $this->db->prepare('UPDATE hr_examinations SET scheduled_at=?,venue=?,updated_by=? WHERE hiring_process_id=?')->execute([$when,$venue,$uid,$id]);
   if($demoWhen){$model=new TeachingDemo($this->db);$demo=$model->getByProcessId($id);if($demo&&$demo['status']!=='tentative')throw new RuntimeException('A non-tentative demonstration already exists.');
    $s=$this->db->prepare("SELECT id FROM teaching_demos WHERE hiring_process_id<>? AND status IN ('tentative','scheduled') AND scheduled_at > DATE_SUB(?,INTERVAL 60 MINUTE) AND scheduled_at < DATE_ADD(?,INTERVAL 60 MINUTE) LIMIT 1");$s->execute([$id,$demoWhen,$demoWhen]);if($s->fetch())throw new RuntimeException('Demonstration panel conflict within 60 minutes.');
    if($demo){$this->db->prepare("UPDATE teaching_demos SET scheduled_at=?,status='tentative' WHERE id=?")->execute([$demoWhen,$demo['id']]);}
    else{$this->db->prepare("INSERT INTO teaching_demos(hiring_process_id,scheduled_at,status,created_by) VALUES(?,?,'tentative',?)")->execute([$id,$demoWhen,$uid]);}
    $this->db->prepare("INSERT INTO hiring_stage_arrangements(hiring_process_id,stage,arrangement_mode,scheduled_at,venue,meeting_url,instructions,arrangement_status,updated_by) VALUES(?,'teaching_demo',?,?,?,?,'Tentative; contingent on passing HR examination.','scheduled',?) ON DUPLICATE KEY UPDATE arrangement_mode=VALUES(arrangement_mode),scheduled_at=VALUES(scheduled_at),venue=VALUES(venue),meeting_url=VALUES(meeting_url),updated_by=VALUES(updated_by)")->execute([$id,$mode,$demoWhen,$demoVenue,$mode==='onsite'?null:$link,$uid]);
   }
   $this->audit($id,$uid,'HR_EXAM_SCHEDULED','Examination: '.$when.' at '.$venue.($demoWhen?'; tentative demonstration: '.$demoWhen:''));$this->db->commit();
  }catch(Throwable $e){$this->db->rollBack();throw $e;}
 }
 public function result(int $id,int $uid,array $post,?array $file):array{
  if(!ExamEvaluatorPolicy::canEvaluate($this->db,$id,$uid))throw new RuntimeException('Only the assigned examination Program Head may record results.');
  $score=trim((string)($post['score']??''));$result=(string)($post['result']??'');
  if(!is_numeric($score)||!is_finite((float)$score)||(float)$score<0||(float)$score>99999999.99||strlen($score)>12||!in_array($result,['passed','failed'],true))throw new RuntimeException('Provide a nonnegative numerical score and explicit Pass/Fail result.');
  $tmp=null;$name=null;$mime=null;$fileSize=null;
  if($file&&($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE){
   if($file['error']!==UPLOAD_ERR_OK||$file['size']>10*1024*1024||$file['size']<=0)throw new RuntimeException('Evidence upload failed or exceeds 10 MB.');
   $mime=(new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
   if(!in_array($mime,['application/pdf','image/jpeg','image/png','image/webp'],true))throw new RuntimeException('Evidence must be PDF, JPG, PNG, or WebP.');
   $name=basename((string)$file['name']);
   if($name===''||strlen($name)>255||preg_match('~[\\\\/\x00-\x1F\x7F]~',$name))throw new RuntimeException('Invalid evidence filename.');
   $tmp=$file['tmp_name'];$fileSize=(int)$file['size'];
  }
  $notice=new HRExamNotificationService($this->db);
  // Preserve the selected official template as part of the same committed HR decision.
  // Missing templates do NOT prevent recording a genuine failed examination.
  $template=$result==='failed'?$notice->templateForFailure():null;
  $this->db->beginTransaction();$stored=null;
  try{
   if(!ExamEvaluatorPolicy::canEvaluate($this->db,$id,$uid,true))throw new RuntimeException('Examination evaluator assignment changed.');
   $p=$this->process($id,true);$x=$this->exam($id);
   if($p['current_stage']!=='hr_processing'||!$x||!$x['approved_at']||!$x['scheduled_at']||$x['result']!==null)
    throw new RuntimeException('Examination must be scheduled and ungraded in the active examination stage. Previously recorded results cannot be submitted twice.');
   if($reason=ExamEvaluatorPolicy::blockReason($this->db,$id,$x['scheduled_at']))throw new RuntimeException($reason);
   $remarks=trim((string)($post['remarks']??''));
   if($result==='failed'&&$remarks==='')throw new RuntimeException('Reason for Rejection is required.');
   if(strlen($remarks)>16000)throw new RuntimeException('Remarks are too long.');
   $s=$this->db->prepare('UPDATE hr_examinations SET score=?,result=?,remarks=?,evaluator_id=?,evaluated_at=NOW(),updated_by=? WHERE id=? AND result IS NULL');
   $s->execute([$score,$result,$remarks,$uid,$uid,$x['id']]);
   if($s->rowCount()!==1)throw new RuntimeException('Result already recorded.');
   if($tmp){
    // One physical file, shared by the HR exam record and the applicant's document repository.
    $q=$this->db->prepare('SELECT a.applicant_id FROM hiring_processes hp JOIN applications a ON a.id=hp.application_id WHERE hp.id=?');
    $q->execute([$id]);$applicantId=(int)$q->fetchColumn();
    if($applicantId<=0)throw new RuntimeException('Cannot identify the applicant for examination evidence.');
    $folder=dirname(__DIR__,2).'/storage/documents/applicants/'.$applicantId;
    if(!is_dir($folder)&&!mkdir($folder,0750,true)&&!is_dir($folder))throw new RuntimeException('Cannot create applicant evidence storage.');
    $extension=['application/pdf'=>'pdf','image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'][$mime];
    $storedName='exam_'.bin2hex(random_bytes(20)).'.'.$extension;
    $stored=$folder.'/'.$storedName;
    if(!move_uploaded_file($tmp,$stored))throw new RuntimeException('Could not store evidence.');
    @chmod($stored,0640);
    $this->db->prepare('INSERT INTO hr_exam_evidence(examination_id,original_name,storage_name,media_type,uploaded_by) VALUES(?,?,?,?,?)')->execute([$x['id'],$name,$storedName,$mime,$uid]);
    (new Document($this->db))->create([
     'applicant_id'=>$applicantId,'document_type'=>'HR Examination Evidence',
     'original_filename'=>$name,'stored_filename'=>$storedName,
     'file_path'=>'storage/documents/applicants/'.$applicantId.'/'.$storedName,
     'mime_type'=>$mime,'file_size'=>$fileSize,'extraction_status'=>'not_processed',
     'verification_status'=>'verified','uploaded_by'=>$uid
    ]);
   }
   $this->db->prepare("UPDATE teaching_demos SET status=? WHERE hiring_process_id=? AND status='tentative'")->execute([$result==='passed'?'scheduled':'cancelled',$id]);
   if($result==='failed')$this->db->prepare("UPDATE hiring_stage_arrangements SET arrangement_status='cancelled' WHERE hiring_process_id=? AND arrangement_status='scheduled'")->execute([$id]);
   $this->audit($id,$uid,'HR_EXAM_RESULT_RECORDED',strtoupper($result).'; score '.$score.'; '.$remarks);
   // Use the existing transition + internal role notifications within THIS transaction.
   // Disable the obsolete SMTP applicant email path.
   $transition=(new WorkflowService($this->db))->endorseFromHR($id,$uid,$remarks,$result,'',false);
   if(!$transition['success'])throw new RuntimeException($transition['message']);
   if($result==='failed'){
    $intent=json_encode(['template_id'=>$template?(int)$template['id']:0],JSON_THROW_ON_ERROR);
    $this->audit($id,$uid,'HR_EXAM_AUTO_NOTICE_INTENT',$intent);
   }
   $this->db->commit();
  }catch(Throwable $e){
   if($this->db->inTransaction())$this->db->rollBack();
   if($stored&&is_file($stored))unlink($stored);
   throw $e;
  }
  if($result==='passed')return ['message'=>'Examination passed. Applicant moved to Teaching Demonstration. Existing workflow notifications were issued.','warning'=>false];
  try{
   $message=$notice->sendPending($id,$uid);
   return ['message'=>'Examination failed and the hiring process was closed. '.$message,'warning'=>false];
  }catch(Throwable $e){
   error_log('HR exam notification pending for process '.$id.': '.$e->getMessage());
   return ['message'=>'Examination failed and the hiring process was closed. Official notification needs attention: '.$e->getMessage(),'warning'=>true];
  }
 }

 public function proceed(int $id,int $uid,string $remarks):array{
  if(!ExamEvaluatorPolicy::canEvaluate($this->db,$id,$uid))throw new RuntimeException('Only the assigned examination Program Head may finalize results.');$x=$this->exam($id);if(!$x||!in_array($x['result'],['passed','failed'],true))throw new RuntimeException('Record the HR exam result first.');
  $svc=new WorkflowService($this->db);return $svc->endorseFromHR($id,$uid,$remarks,$x['result'],'',false);
 }
}
