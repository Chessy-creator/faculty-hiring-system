<?php
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/OutlookMailboxService.php';
require_once __DIR__.'/CommunicationTemplatePolicy.php';
final class CommunicationCenter {
 private PDO $db;
 public function __construct(){ $this->db=Database::getConnection(); }
 public const ACADEMIC_REJECTION_PURPOSE = 'workflow_academic_head_denied';
 public static function academicTemplate(?array $template):bool {return CommunicationTemplatePolicy::is($template,self::ACADEMIC_REJECTION_PURPOSE);}
 public function academicCanSend(array $message,int $uid):bool {
  if ((int)($message['created_by']??0)!==$uid || empty($message['applicant_id']) || !empty($message['intake_id'])) return false;
  if (strtolower(trim((string)($message['purpose']??'')))==='invitation') return false;
  // Tracked recruitment messages are HR-only, irrespective of their template's current wording or purpose.
  $q=$this->db->prepare('SELECT 1 FROM recruitment_invitation_confirmations WHERE communication_id=? LIMIT 1');$q->execute([(int)$message['id']]);return !$q->fetchColumn();
 }
 public function requireAcademicSend(int $id,int $uid):void {
  $q=$this->db->prepare('SELECT * FROM applicant_communications WHERE id=?');$q->execute([$id]);$row=$q->fetch();
  if (!$row || !$this->academicCanSend($row,$uid)) throw new RuntimeException('You may send only your own authorized applicant messages.');
 }
 public function templates(bool $active=false):array {return $this->db->query('SELECT * FROM communication_templates WHERE archived=0'.($active?' AND active=1':'').' ORDER BY id')->fetchAll();}
 public function template(int $id):?array{$q=$this->db->prepare('SELECT * FROM communication_templates WHERE id=?');$q->execute([$id]);return $q->fetch()?:null;}
 public function audit(string $action,int $uid,?int $comm=null,?int $template=null,string $detail=''):void{$q=$this->db->prepare('INSERT INTO applicant_communication_audit(communication_id,template_id,actor_id,action,detail) VALUES(?,?,?,?,?)');$q->execute([$comm,$template,$uid,$action,substr($detail,0,500)]);}
 /** Serialize template mutations across HR/AH sessions using a database-scoped advisory lock. */
 private function mutateTemplates(callable $work):void {
  $q=$this->db->query("SELECT GET_LOCK(CONCAT('fhs_tpl_',MD5(DATABASE())),10)");
  if((int)$q->fetchColumn()!==1)throw new RuntimeException('Template management is busy. Try again.');
  try{$this->db->beginTransaction();try{$work();$this->db->commit();}catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}}
  finally{$this->db->query("SELECT RELEASE_LOCK(CONCAT('fhs_tpl_',MD5(DATABASE())))");}
 }
 public function saveTemplate(array $post,int $uid):void {
  $id=(int)($post['id']??0);$name=trim((string)($post['name']??''));$subject=trim((string)($post['subject']??''));$body=trim((string)($post['body']??''));$purpose=trim((string)($post['purpose']??''));
  if($name===''||strlen($name)>180)throw new RuntimeException('Enter a valid template name.');
  CommunicationTemplatePolicy::validate($purpose,$subject,$body);
  $this->mutateTemplates(function()use($id,$name,$subject,$body,$purpose,$uid,$post){
   if($id){$q=$this->db->prepare('SELECT * FROM communication_templates WHERE id=? FOR UPDATE');$q->execute([$id]);$old=$q->fetch();if(!$old)throw new RuntimeException('Template not found.');
    if((int)$old['archived'])throw new RuntimeException('Restore this template before editing it.');
    if((int)($post['version']??0)!==(int)$old['version'])throw new RuntimeException('The template changed in another session. Reload before saving.');
    if((int)$old['active'] && $purpose!==CommunicationTemplatePolicy::assignment($old))throw new RuntimeException('An active template cannot be reassigned. Create a replacement or edit an inactive template.');
    $v=(int)$old['version']+1;$q=$this->db->prepare('UPDATE communication_templates SET name=?,purpose=?,subject=?,body=?,version=?,updated_by=? WHERE id=?');$q->execute([$name,$purpose,$subject,$body,$v,$uid,$id]);
   }else{$v=1;$q=$this->db->prepare('INSERT INTO communication_templates(code,name,purpose,subject,body,created_by,updated_by) VALUES(?,?,?,?,?,?,?)');$q->execute(['custom-'.bin2hex(random_bytes(8)),$name,$purpose,$subject,$body,$uid,$uid]);$id=(int)$this->db->lastInsertId();}
   $this->snapshot($id,$v,$subject,$body,$uid);$this->audit('template_saved',$uid,null,$id,'Assignment: '.($old['purpose']??'(new)').' -> '.$purpose);
  });
 }
 private function snapshot(int $id,int $version,string $subject,string $body,int $uid):void {$q=$this->db->prepare('SELECT active,archived FROM communication_templates WHERE id=?');$q->execute([$id]);$r=$q->fetch();$q=$this->db->prepare('INSERT INTO communication_template_versions(template_id,version,subject,body,active,archived,changed_by) VALUES(?,?,?,?,?,?,?)');$q->execute([$id,$version,$subject,$body,$r['active'],$r['archived'],$uid]);}
 private function writeTemplateState(array $r,int $active,int $archived,int $uid,string $action,string $detail=''):void {
  $id=(int)$r['id'];$v=(int)$r['version']+1;
  $q=$this->db->prepare('UPDATE communication_templates SET active=?,archived=?,version=?,updated_by=? WHERE id=?');$q->execute([$active,$archived,$v,$uid,$id]);
  $this->snapshot($id,$v,$r['subject'],$r['body'],$uid);$this->audit('template_'.$action,$uid,null,$id,$detail);
 }
 public function setTemplateState(int $id,string $action,int $uid,?int $expectedReplacement=null,?int $expectedVersion=null):void {
  if(!in_array($action,['activate','deactivate','archive','restore'],true))throw new RuntimeException('Invalid action.');
  $this->mutateTemplates(function()use($id,$action,$uid,$expectedReplacement,$expectedVersion){
   $q=$this->db->prepare('SELECT * FROM communication_templates WHERE id=? FOR UPDATE');$q->execute([$id]);$r=$q->fetch();if(!$r)throw new RuntimeException('Template not found.');
   if($expectedVersion!==null && $expectedVersion!==(int)$r['version'])throw new RuntimeException('Template changed. Reload the register.');
   if($action==='restore' && !(int)$r['archived'])throw new RuntimeException('Template is not archived.');
   if($action==='archive' && (int)$r['archived'])throw new RuntimeException('Template is already archived.');
   if($action==='activate' && (int)$r['archived'])throw new RuntimeException('Restore this template before activating it.');
   if($action==='deactivate' && (int)$r['archived'])throw new RuntimeException('Template is archived.');
   $purpose=CommunicationTemplatePolicy::assignment($r);$automated=CommunicationTemplatePolicy::automated($purpose);
   if($automated && (int)$r['active'] && in_array($action,['deactivate','archive'],true))throw new RuntimeException('Activate a replacement for this automated action first.');
   if($action==='activate'){
    if((int)$r['active'])throw new RuntimeException('Template is already active.');
    CommunicationTemplatePolicy::validate($purpose,$r['subject'],$r['body']);
    if($automated){
     $q=$this->db->prepare('SELECT * FROM communication_templates WHERE purpose=? AND active=1 AND archived=0 AND id<>? FOR UPDATE');$q->execute([$purpose,$id]);$previous=$q->fetchAll(PDO::FETCH_ASSOC);
     if(count($previous)>1)throw new RuntimeException('Multiple existing active assignments. Apply the template migration first.');
     $previousId=(int)($previous[0]['id']??0);
     if($previousId!==($expectedReplacement??-1))throw new RuntimeException('The active template changed or replacement was not confirmed. Review the register and try again.');
     foreach($previous as $old)$this->writeTemplateState($old,0,0,$uid,'replaced','Replaced by template #'.$id.' for '.$purpose);
    }
   }
   $active=$action==='activate'?1:0;$archived=$action==='archive'?1:($action==='restore'?0:(int)$r['archived']);
   $this->writeTemplateState($r,$active,$archived,$uid,$action,'Assignment: '.$purpose);
  });
 }
 public function recipients():array {
  return ['applicants'=>$this->db->query('SELECT id,first_name,middle_name,last_name,email FROM applicants WHERE email IS NOT NULL AND email<>\'\' ORDER BY id DESC LIMIT 250')->fetchAll(),
  'intakes'=>$this->db->query("SELECT id,sender_name,sender_email,position_id,official_applicant_id,status FROM intake_drafts WHERE sender_email<>'' AND status NOT IN ('Excluded','Processed') ORDER BY CASE WHEN status='Reserved' THEN 0 ELSE 1 END, id DESC LIMIT 500")->fetchAll()];
 }
 public function context(?int $applicant,?int $intake):array {
  if(($applicant?1:0)+($intake?1:0)!==1)throw new RuntimeException('Choose exactly one recipient.');
  if($applicant){$q=$this->db->prepare('SELECT * FROM applicants WHERE id=?');$q->execute([$applicant]);$r=$q->fetch();if(!$r)throw new RuntimeException('Applicant missing.');
    $ctx=['email'=>$r['email'],'applicant_name'=>trim($r['first_name'].' '.$r['last_name']),'position'=>'','schedule'=>'','venue'=>'','requirements'=>''];
    $q=$this->db->prepare("SELECT p.name AS position_name,x.scheduled_at AS exam_at,x.venue AS exam_venue,td.scheduled_at AS demo_at,td.status AS demo_status,arr.venue AS demo_venue,arr.meeting_url FROM applications ap JOIN positions p ON p.id=ap.position_id JOIN hiring_processes hp ON hp.application_id=ap.id LEFT JOIN hr_examinations x ON x.hiring_process_id=hp.id LEFT JOIN teaching_demos td ON td.hiring_process_id=hp.id LEFT JOIN hiring_stage_arrangements arr ON arr.hiring_process_id=hp.id AND arr.stage='teaching_demo' WHERE ap.applicant_id=? ORDER BY hp.id DESC LIMIT 1");
    $q->execute([$applicant]);$workflow=$q->fetch();
    if($workflow){$ctx['position']=$workflow['position_name'];
     if($workflow['exam_at']){$ctx['schedule']='Faculty examination: '.date('F j, Y g:i A',strtotime($workflow['exam_at']));$ctx['venue']=$workflow['exam_venue']??'';}
     if($workflow['demo_at'] && in_array($workflow['demo_status'],['tentative','scheduled'],true)){$ctx['schedule'].=($ctx['schedule']?' | ':'').'Teaching demonstration: '.date('F j, Y g:i A',strtotime($workflow['demo_at'])).($workflow['demo_status']==='tentative'?' (tentative; subject to passing HR exam)':'');$ctx['venue'].=($ctx['venue']?' | ':'').($workflow['demo_venue']?:'');if($workflow['meeting_url'])$ctx['venue'].=' | Online: '.$workflow['meeting_url'];}
    }
    return $ctx;}
  $q=$this->db->prepare('SELECT d.*,p.name AS position_name FROM intake_drafts d LEFT JOIN positions p ON p.id=d.position_id WHERE d.id=?');$q->execute([$intake]);$r=$q->fetch();if(!$r)throw new RuntimeException('Intake record unavailable.');
  $profile=json_decode((string)($r['profile_json']??''),true)?:[];
  return ['email'=>$r['sender_email'],'applicant_name'=>trim($r['sender_name']?:trim(($profile['first_name']??'').' '.($profile['last_name']??''))),'position'=>$r['position_name']??'','schedule'=>'','venue'=>'','requirements'=>''];
 }
 public function render(string $text,array $vars):string {return preg_replace_callback('/\{\{([a-z_]+)\}\}/',static fn($m)=>trim((string)($vars[$m[1]]??''))!==''?(string)$vars[$m[1]]:$m[0],$text);}
 public function missing(string $subject,string $body):array {preg_match_all('/\{\{([a-z_]+)\}\}/',$subject."\n".$body,$m);return array_values(array_unique($m[1]));}
 // A mailbox recipient lock serializes duplicate checks across distinct draft IDs.
 // It protects against two HR sessions preparing/sending matching correspondence concurrently.
 private function withRecipientLock(string $email, callable $work) {
  $lock='fh_comm_'.hash('sha256',strtolower(trim($email)));
  $q=$this->db->prepare('SELECT GET_LOCK(?, 10)');$q->execute([$lock]);
  if((int)$q->fetchColumn()!==1)throw new RuntimeException('Communication is busy. Try again after checking the outgoing history.');
  try{return $work();}
  finally{$q=$this->db->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$lock]);}
 }
 private function duplicate(string $email,string $subject,string $body,?int $except=null,bool $sendingOnly=false):?array {
  // Exact rendered content (not merely template ID) keeps changed schedules and corrected replies possible.
  $sql="SELECT id,state FROM applicant_communications WHERE LOWER(recipient)=LOWER(?) AND BINARY subject=BINARY ? AND BINARY body=BINARY ? AND state IN ('prepared','sending','sent_to_graph','uncertain')";
  $params=[$email,$subject,$body];
  if($except!==null){$sql.=' AND id<>?';$params[]=$except;}
  if($sendingOnly){$sql="SELECT id,state FROM applicant_communications WHERE LOWER(recipient)=LOWER(?) AND BINARY subject=BINARY ? AND BINARY body=BINARY ? AND state IN ('sending','sent_to_graph','uncertain')".($except!==null?' AND id<>?':'');}
  $sql.=' ORDER BY id DESC LIMIT 1';$q=$this->db->prepare($sql);$q->execute($params);return $q->fetch()?:null;
 }
 /** Official recruitment invitation templates use the existing template catalog, not a new sender. */
 public static function isRecruitmentInvitation(?array $tpl):bool {
  return CommunicationTemplatePolicy::is($tpl,CommunicationTemplatePolicy::INVITATION);
 }
 public function prepare(array $post,int $uid,bool $academicOnly=false):int {
  $aid=(int)($post['applicant_id']??0);$iid=(int)($post['intake_id']??0);$context=$this->context($aid?:null,$iid?:null);
  $email=trim((string)$context['email']);if(!filter_var($email,FILTER_VALIDATE_EMAIL))throw new RuntimeException('Recipient email is invalid.');
  $tid=(int)($post['template_id']??0);$tpl=$tid?$this->template($tid):null;if($tid&&(!$tpl||!$tpl['active']||$tpl['archived']))throw new RuntimeException('Template not active.');
  // Reserved applications remain intake records. Only the position-filled notice may be prepared for them.
  if($iid){
   $statusQuery=$this->db->prepare('SELECT status FROM intake_drafts WHERE id=?');
   $statusQuery->execute([$iid]);
   $intakeStatus=$statusQuery->fetchColumn();
   if($intakeStatus==='Reserved'){
    $filledNotice=CommunicationTemplatePolicy::is($tpl,CommunicationTemplatePolicy::VACANCY);
    if(!$filledNotice)throw new RuntimeException('Reserved applicants may only receive the activated position-filled notification template.');
   }
   if($intakeStatus==='Excluded'){
    $screeningNotice=CommunicationTemplatePolicy::is($tpl,CommunicationTemplatePolicy::SCREENING);
    if(!$screeningNotice)throw new RuntimeException('Excluded intakes may only receive the activated screening-decline notification template.');
   }
  }
  if (CommunicationTemplatePolicy::is($tpl,CommunicationTemplatePolicy::RESUMPTION)) throw new RuntimeException('Send this template from the applicant Pending Resumption workflow.');
  $tracking=self::isRecruitmentInvitation($tpl);
  if($academicOnly && (!$aid || $iid || $tracking))throw new RuntimeException('Only official applicant messages without recruitment invitation tracking are authorized.');
  $processId=0;$proposal=[];
  if($tracking){
   if(!$aid||$iid)throw new RuntimeException('Select an official registered applicant (not pending intake) for scheduling invitations.');
   require_once __DIR__.'/SchedulingReplyService.php';
   $reply=new SchedulingReplyService();
   $requested=(int)($post['process_id']??0);
   $processId=$reply->resolveProcess($aid,$requested?:null);
   $proposal=$reply->proposal($post,$processId);
   $context['schedule']=$proposal['schedule'];$context['venue']=$proposal['proposed_venue'];
   $rawBody=trim((string)((trim((string)($post['body']??''))!=='')?$post['body']:($tpl['body']??'')));
   if(!str_contains($rawBody,'{{schedule}}')||!str_contains($rawBody,'{{venue}}'))throw new RuntimeException('The invitation message must contain both Recruitment Schedule and Venue.');

  }
  foreach(['position','schedule','venue','requirements'] as $field){
   if($tracking&&in_array($field,['schedule','venue'],true))continue;
   if(!$tracking&&in_array($field,['schedule','venue'],true))continue;
   if(trim((string)($post[$field]??''))!=='')$context[$field]=trim((string)$post[$field]);
  }
  $sub=$this->render(trim((string)((trim((string)($post['subject']??''))!=='')?$post['subject']:($tpl['subject']??''))),$context);
  $body=$this->render(trim((string)((trim((string)($post['body']??''))!=='')?$post['body']:($tpl['body']??''))),$context);
  $missing=$this->missing($sub,$body);if($missing)throw new RuntimeException('Fill missing placeholders: '.implode(', ',$missing));
  if($sub===''||$body===''||strlen($sub)>900||strlen($body)>100000)throw new RuntimeException('Subject or message invalid.');
  $key=trim((string)($post['event_key']??''));if($key!=='' && !preg_match('/^[a-zA-Z0-9:_-]{1,190}$/',$key))throw new RuntimeException('Invalid event key.');
  return $this->withRecipientLock($email,function() use($aid,$iid,$tid,$tpl,$email,$sub,$body,$uid,$key,$tracking,$processId,$proposal){
   $existing=$this->duplicate($email,$sub,$body);
   if($existing)throw new RuntimeException('Duplicate communication blocked: an identical message for this email address already exists (#'.$existing['id'].', '.$existing['state'].'). Check outgoing history before preparing another.');
   $this->db->beginTransaction();
   try {
    $q=$this->db->prepare('INSERT INTO applicant_communications(applicant_id,intake_id,template_id,template_version,purpose,recipient,subject,body,created_by,event_key) VALUES(?,?,?,?,?,?,?,?,?,?)');
    $q->execute([$aid?:null,$iid?:null,$tid?:null,$tpl['version']??null,$tpl['purpose']??'custom',$email,$sub,$body,$uid,$key?:null]);
    $id=(int)$this->db->lastInsertId();
    if($tracking)(new SchedulingReplyService())->register($id,$aid,$processId,$proposal);
    $this->audit('prepared',$uid,$id,$tid?:null);
    $this->db->commit();
    return $id;
   }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
  });
 }
 /** Prepare a stage-aware re-invitation through the existing outbox and token confirmation mechanism. */
 public function prepareResumption(int $process,int $uid,array $post):int {
  require_once __DIR__.'/RecruitmentResumptionService.php';
  $q=$this->db->prepare("SELECT 1 FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=? AND u.is_active=1 AND r.name='HR'");$q->execute([$uid]);if(!$q->fetchColumn())throw new RuntimeException('Only HR may send a resumption invitation.');
  $hp=RecruitmentResumptionService::state($this->db,$process);$email=trim((string)$hp['email']);if(!filter_var($email,FILTER_VALIDATE_EMAIL))throw new RuntimeException('Applicant email is invalid.');
  $when=RecruitmentSchedulePolicy::parse((string)($post['proposed_exam_at']??''))->format('Y-m-d H:i:s');
  $venue=trim((string)($post['proposed_venue']??''));if($venue===''||strlen($venue)>255)throw new RuntimeException('Enter a valid venue.');
  return $this->withRecipientLock($email,function()use($process,$uid,$email,$when,$venue){
   $this->db->beginTransaction();try{
    ExamEvaluatorPolicy::lockAssignments($this->db);
    $hp=RecruitmentResumptionService::state($this->db,$process,true);
    if(strcasecmp($email,trim((string)$hp['email']))!==0)throw new RuntimeException('Applicant email changed. Refresh and try again.');
    $latest=RecruitmentResumptionService::latest($this->db,$process);
    if($latest&&in_array($latest['communication_state'],['prepared','sending','uncertain'],true))throw new RuntimeException('Resolve the previous prepared or uncertain message before sending another invitation.');
    if($latest&&$latest['communication_state']==='sent_to_graph'&&$latest['status']==='awaiting_confirmation'&&$latest['proposed_exam_at']===$when&&$latest['proposed_venue']===$venue)throw new RuntimeException('An invitation for this date and venue is already awaiting confirmation. Choose a new date or review the existing message.');
    $plan=RecruitmentResumptionService::plan($this->db,$process,$when,$venue);
    $tpl=CommunicationTemplatePolicy::active($this->db,CommunicationTemplatePolicy::RESUMPTION);if(!$tpl)throw new RuntimeException('Activate the Recruitment Resumption template in Communications first.');
    $labels=RecruitmentResumptionService::remaining($this->db,$process);
    require_once __DIR__.'/SchedulingReplyService.php';
    $schedule=isset($labels['hr_processing'])?SchedulingReplyService::scheduleText($when):'Proposed recruitment date: '.RecruitmentSchedulePolicy::parse($when)->format('F j, Y').'; reporting time: '.RecruitmentSchedulePolicy::parse($when)->format('g:i A').'. Remaining activities: '.implode(', ',$labels).'. Completed stages do not need to be repeated. Individual times will be coordinated after confirmation.';
    if(!str_contains($tpl['body'],'{{schedule}}')||!str_contains($tpl['body'],'{{venue}}'))throw new RuntimeException('Resumption template must include {{schedule}} and {{venue}}.');
    $vars=['applicant_name'=>trim($hp['first_name'].' '.$hp['last_name']),'position'=>$hp['position_name'],'schedule'=>$schedule,'venue'=>$venue];
    $subject=$this->render($tpl['subject'],$vars);$body=$this->render($tpl['body'],$vars);
    if($this->missing($subject,$body)||trim($subject)===''||trim($body)==='')throw new RuntimeException('Resumption template has unresolved fields.');
    // Distinguish legitimate follow-ups from duplicate sends, including repeat dormancy.
    $q=$this->db->prepare("SELECT COUNT(*) FROM recruitment_invitation_confirmations i JOIN applicant_communications c ON c.id=i.communication_id WHERE i.hiring_process_id=? AND c.purpose='recruitment_resumption'");$q->execute([$process]);$seq=1+(int)$q->fetchColumn();
    $subject.=' [Resumption '.$process.'-'.$seq.']';
    $q=$this->db->prepare("INSERT INTO applicant_communications(applicant_id,template_id,template_version,purpose,recipient,subject,body,created_by,event_key) VALUES(?,?,?,'recruitment_resumption',?,?,?,?,?)");$q->execute([$hp['applicant_id'],$tpl['id'],$tpl['version'],$email,$subject,$body,$uid,'resumption-'.$process.'-'.RecruitmentResumptionService::cycle($this->db,$process).'-'.$seq]);$id=(int)$this->db->lastInsertId();
    $q=$this->db->prepare("INSERT INTO recruitment_invitation_confirmations(communication_id,hiring_process_id,reply_token,proposed_exam_at,proposed_venue,status) VALUES(?,?,?,?,?,'proposed')");$q->execute([$id,$process,bin2hex(random_bytes(16)),$when,$venue]);
    $this->audit('prepared',$uid,$id,(int)$tpl['id']);$this->db->commit();return $id;
   }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
  });
 }
 /** Prepare and authorize a follow-up with one HR action, reusing Outlook/approval tracking. */
 public function prepareInvitationFollowUp(int $sourceId,int $uid,?array $newProposal=null):int {
  if($sourceId<=0||$uid<=0)throw new RuntimeException('Valid HR authorization and invitation are required.');
  $q=$this->db->prepare('SELECT i.*,c.applicant_id,c.recipient,c.subject,c.body,c.template_id,c.purpose,c.state communication_state FROM recruitment_invitation_confirmations i JOIN applicant_communications c ON c.id=i.communication_id WHERE i.id=?');
  $q->execute([$sourceId]);$source=$q->fetch(PDO::FETCH_ASSOC);
  if(!$source||!filter_var($source['recipient'],FILTER_VALIDATE_EMAIL)||!$source['applicant_id']||$source['communication_state']!=='sent_to_graph')throw new RuntimeException('Only a tracked, previously sent invitation can be followed up.');
  require_once __DIR__.'/SchedulingReplyService.php';
  $reply=new SchedulingReplyService();
  $change=$newProposal!==null;
  $proposal=$newProposal??[
   'proposed_exam_at'=>$source['proposed_exam_at'],'proposed_demo_at'=>$source['proposed_demo_at'],
   'proposed_program_at'=>$source['proposed_program_at'],'proposed_academic_at'=>$source['proposed_academic_at'],
   'proposed_admin_at'=>$source['proposed_admin_at'],'proposed_venue'=>$source['proposed_venue']];
  $subject=($change?'Revised schedule':'Invitation reminder').' #'.$sourceId.' — '.$source['subject'];
  $body=(string)$source['body'];
  if($change){
   $old=SchedulingReplyService::scheduleText($source['proposed_exam_at']);
   if(!str_contains($body,$old))throw new RuntimeException('Cannot identify the original schedule in this invitation. Review its message in Communications before revising.');
   $body=str_replace($old,$proposal['schedule'],$body);$subject=str_replace($old,$proposal['schedule'],$subject);
   if($source['proposed_venue']!==$proposal['proposed_venue']){
    $oldVenue=(string)$source['proposed_venue'];$newVenue=(string)$proposal['proposed_venue'];
    if($oldVenue===''||substr_count($body,$oldVenue)!==1)throw new RuntimeException('The original venue is missing or appears multiple times in the invitation. Keep the venue or review the message before revising.');
    $body=str_replace($oldVenue,$newVenue,$body);
    if($subject!=='' && substr_count($subject,$oldVenue)===1)$subject=str_replace($oldVenue,$newVenue,$subject);
   }
  }
  if(!str_contains($body,'Response Instructions:')){
   $body.=implode("\n",['', '', 'Response Instructions:', 'To confirm attendance, reply with:', '"I accept and confirm the proposed schedule."', '', 'If you cannot attend at the proposed time, reply with:', '"I would like to request a different schedule."', 'Please include your preferred date and time.']);
  }
  $body.="\n\n".($change?'This revised proposal does not replace a previously confirmed schedule until you accept it.':'This is a follow-up to our earlier invitation. Please respond to this latest message.');
  if(strlen($subject)>900||strlen($body)>100000)throw new RuntimeException('The follow-up message exceeds allowed length.');
  $id=$this->withRecipientLock($source['recipient'],function()use($sourceId,$uid,$proposal,$change,$subject,$body,$source,$reply){
   $this->db->beginTransaction();try{
    require_once __DIR__.'/ExamEvaluatorPolicy.php';
    ExamEvaluatorPolicy::lockAssignments($this->db);
    $q=$this->db->prepare('SELECT i.*,c.applicant_id,c.recipient,c.state communication_state FROM recruitment_invitation_confirmations i JOIN applicant_communications c ON c.id=i.communication_id WHERE i.id=? FOR UPDATE');
    $q->execute([$sourceId]);$current=$q->fetch(PDO::FETCH_ASSOC);
    if(!$current||$current['communication_state']!=='sent_to_graph'||$current['status']!==$source['status'])throw new RuntimeException('This invitation has changed. Refresh and try again.');
    $duplicate=$this->duplicate($current['recipient'],$subject,$body);
    if($duplicate)throw new RuntimeException('An identical follow-up was already prepared. Review outgoing history.');
    $q=$this->db->prepare('INSERT INTO applicant_communications(applicant_id,template_id,template_version,purpose,recipient,subject,body,created_by,event_key) SELECT applicant_id,template_id,template_version,CASE WHEN purpose=\'recruitment_resumption\' THEN \'invitation\' ELSE purpose END,?,?,?,?,? FROM applicant_communications WHERE id=?');
    $q->execute([$current['recipient'],$subject,$body,$uid,'invitation-followup-'.$sourceId,$source['communication_id']]);
    $id=(int)$this->db->lastInsertId();
    $reply->registerFollowUp($id,$current,$proposal,$change,$uid);
    $this->audit('invitation_followup_prepared',$uid,$id,(int)($source['template_id']??0)?:null,($change?'revised':'reminder').' invitation #'.$sourceId);
    $this->db->commit();return $id;
   }catch(Throwable $e){$this->db->rollBack();throw $e;}
  });
  $this->approveAndSend($id,$uid);
  return $id;
 }
 public function messages(?int $aid=null,?int $iid=null,bool $officialOnly=false):array {
  $sql='SELECT c.*,t.name AS template_name FROM applicant_communications c LEFT JOIN communication_templates t ON t.id=c.template_id WHERE 1=1';$args=[];
  if($aid){$sql.=' AND (c.applicant_id=? OR c.intake_id IN (SELECT id FROM intake_drafts WHERE official_applicant_id=?))';$args=[$aid,$aid];}
  if($iid){$sql.=' AND c.intake_id=?';$args[]=$iid;}
  if($officialOnly)$sql.=' AND (c.applicant_id IS NOT NULL OR EXISTS(SELECT 1 FROM intake_drafts d WHERE d.id=c.intake_id AND d.official_applicant_id IS NOT NULL))';
  $sql.=' ORDER BY c.id DESC LIMIT 150';$q=$this->db->prepare($sql);$q->execute($args);return $q->fetchAll();
 }
 public function approveAndSend(int $id,int $uid,bool $retryUncertain=false):void {
  $q=$this->db->prepare('SELECT * FROM applicant_communications WHERE id=?');$q->execute([$id]);$r=$q->fetch();
  if(!$r)throw new RuntimeException('Communication not found.');
  // Protect examination-specific outbox messages even through the generic Communications POST route.
  $key=(string)($r['event_key']??'');$examProcess=0;
  if(preg_match('/^stage-reschedule-([0-9]+)$/D',$key,$match)){
   $q=$this->db->prepare("SELECT hiring_process_id FROM recruitment_reschedule_requests WHERE id=? AND stage='hr_examination'");$q->execute([(int)$match[1]]);$examProcess=(int)$q->fetchColumn();
  }elseif(preg_match('/^invitation-followup-[0-9]+$/D',$key)){
   $q=$this->db->prepare('SELECT i.hiring_process_id FROM recruitment_invitation_confirmations i JOIN hr_examinations x ON x.hiring_process_id=i.hiring_process_id WHERE i.communication_id=? AND x.scheduled_at IS NOT NULL');$q->execute([$id]);$examProcess=(int)$q->fetchColumn();
  }
  if($examProcess){require_once __DIR__.'/ExamEvaluatorPolicy.php';if(!ExamEvaluatorPolicy::canEvaluate($this->db,$examProcess,$uid))throw new RuntimeException('Only the assigned examination evaluator can send this schedule change.');}
  if($retryUncertain){
   if($r['state']!=='uncertain')throw new RuntimeException('Only uncertain messages can be retried.');
  }elseif($r['state']!=='prepared')throw new RuntimeException('Already handled; duplicate send blocked.');
  // Lock across the duplicate check and transition to sending, but NOT across the network request.
  // Another prepared copy cannot be sent after this communication is claimed.
  $this->withRecipientLock($r['recipient'],function()use($id,$uid,$r,$retryUncertain){
   $existing=$this->duplicate($r['recipient'],$r['subject'],$r['body'],$id,true);
   if($existing)throw new RuntimeException('Duplicate send blocked: identical correspondence already has a send attempt (#'.$existing['id'].', '.$existing['state'].'). Check Outlook Sent Items and outgoing history.');
   $expected=$retryUncertain?'uncertain':'prepared';
   $resumption=$r['purpose']==='recruitment_resumption';
   if($resumption){
    require_once __DIR__.'/RecruitmentResumptionService.php';
    $this->db->beginTransaction();
    try{
     $q=$this->db->prepare("SELECT i.hiring_process_id FROM recruitment_invitation_confirmations i JOIN users u ON u.id=? AND u.is_active=1 JOIN roles ro ON ro.id=u.role_id AND ro.name='HR' WHERE i.communication_id=?");$q->execute([$uid,$id]);$process=(int)$q->fetchColumn();
     RecruitmentResumptionService::state($this->db,$process,true);
     $latest=RecruitmentResumptionService::latest($this->db,$process);if(!$latest||(int)$latest['communication_id']!==$id||$latest['status']!=='proposed')throw new RuntimeException('Resumption invitation is obsolete.');
     $q=$this->db->prepare("UPDATE applicant_communications SET state='sending',approved_by=?,approved_at=NOW(),last_error=NULL WHERE id=? AND state=?");$q->execute([$uid,$id,$expected]);
     if($q->rowCount()!==1)throw new RuntimeException('Already handled; duplicate send blocked.');
     $this->db->commit();
    }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
   }else{$q=$this->db->prepare("UPDATE applicant_communications SET state='sending',approved_by=?,approved_at=NOW(),last_error=NULL WHERE id=? AND state=?");$q->execute([$uid,$id,$expected]);}
   if($q->rowCount()!==1)throw new RuntimeException('Already handled; duplicate send blocked.');
   $this->audit($retryUncertain?'retry_authorized':'send_authorized',$uid,$id,$r['template_id']?:null);
  });
  try{$service=new OutlookMailboxService();
   $outgoingBody=$r['body'];
   require_once __DIR__.'/SchedulingReplyService.php';
   $outgoingBody=(new SchedulingReplyService())->outgoingBody($id,$outgoingBody);
   $service->sendAuthorizedMessage($r['recipient'],$r['subject'],$outgoingBody);
   $q=$this->db->prepare("UPDATE applicant_communications SET state='sent_to_graph',sent_at=NOW() WHERE id=?");$q->execute([$id]);(new SchedulingReplyService())->markSent($id);$this->audit('accepted_by_graph',$uid,$id,$r['template_id']?:null);
  }catch(Throwable $e){$q=$this->db->prepare("UPDATE applicant_communications SET state='uncertain',last_error=? WHERE id=?");$q->execute([substr($e->getMessage(),0,2000),$id]);$this->audit('send_uncertain',$uid,$id,$r['template_id']?:null);throw new RuntimeException('Sending not confirmed; check Outlook Sent Items and the recipient inbox before taking further action. '.$e->getMessage());}
 }

}
