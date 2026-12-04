<?php
/**
 * HR-authorized intake decisions with existing Graph templates and reply tracking.
 * No email is sent inside the registration transaction. Each decision has one
 * stable outbox event key, so a failed send never re-registers the applicant.
 */
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/ApplicantIntakeService.php';
require_once __DIR__.'/IntakeVerificationService.php';
require_once __DIR__.'/CommunicationCenter.php';
require_once __DIR__.'/SchedulingReplyService.php';

final class IntakeDecisionAutomationService {
 private PDO $db;
 private ApplicantIntakeService $intake;
 private IntakeVerificationService $verification;
 private CommunicationCenter $communications;

 public function __construct() {
  $this->db=Database::getConnection();
  $this->intake=new ApplicantIntakeService();
  $this->verification=new IntakeVerificationService();
  $this->communications=new CommunicationCenter();
 }

 private static function eventKey(int $draftId,string $action):string {
  return 'intake-screening-'.$draftId.'-'.$action;
 }

 /** Match the explicit system assignment only. */
 public static function templateMatches(array $template,string $action):bool {
  return CommunicationTemplatePolicy::is($template,CommunicationTemplatePolicy::screeningPurpose($action));
 }
 public function templateFor(string $action):?array {
  return CommunicationTemplatePolicy::active($this->db,CommunicationTemplatePolicy::screeningPurpose($action));
 }

 public function communication(int $draftId,string $action):?array {
  $q=$this->db->prepare('SELECT id,state,recipient,sent_at,created_at,last_error,template_id FROM applicant_communications WHERE event_key=? LIMIT 1');
  $q->execute([self::eventKey($draftId,$action)]);
  return $q->fetch(PDO::FETCH_ASSOC)?:null;
 }

 private function pendingDecision(array $draft,string $action):bool {
  if($action==='approve')return $draft['status']==='Processed' && (int)$draft['official_applicant_id']>0 && (int)$draft['official_application_id']>0;
  if($action==='reserve')return $draft['status']==='Reserved';
  return $draft['status']==='Excluded' && trim((string)$draft['decision_reason'])!=='';
 }

 /** Preflight before any irreversible HR decision; do not send generic fallback emails. */
 private function validate(array $draft,string $action,string $reason,array $post,array $tpl):void {
  if($action!=='approve' && trim($reason)==='')throw new RuntimeException('Enter the HR decision reason first.');
  if(!filter_var(trim((string)$draft['sender_email']),FILTER_VALIDATE_EMAIL))throw new RuntimeException('Verify the applicant sender email in Overview before deciding.');
  if($action==='approve') {
   $profile=$this->verification->profile($draft);
   if(!filter_var(trim((string)($profile['email']??'')),FILTER_VALIDATE_EMAIL))throw new RuntimeException('Save a valid applicant email in Personnel information.');
   if(strcasecmp(trim((string)$profile['email']),trim((string)$draft['sender_email']))!==0)throw new RuntimeException('The verified applicant email differs from the Outlook sender. Confirm and align both addresses before registering and inviting, so the correct applicant receives the invitation.');
   if(!str_contains((string)$tpl['body'],'{{schedule}}'))throw new RuntimeException('Activate a recruitment invitation template containing {{schedule}}. No registration was performed.');
   $proposal=(new SchedulingReplyService())->proposal($post);
  }
  // Verify every supported placeholder against the pre-decision context before
  // registration/reservation/decline commits. This avoids locked decisions that
  // cannot be sent simply because a template needs missing information.
  $available=['applicant_name','position','schedule','venue','requirements'];
  $needed=$this->communications->missing((string)$tpl['subject'],(string)$tpl['body']);
  foreach($needed as $field){if(!in_array($field,$available,true))throw new RuntimeException('Unrecognized template placeholder {{'.$field.'}}. Correct the template before deciding.');}
  if(in_array('requirements',$needed,true) && trim($reason)==='')throw new RuntimeException('This template needs {{requirements}}. Enter suitable instructions in the decision reason field.');
  $ctx=$this->communications->context(null,(int)$draft['id']);
  $ctx['requirements']=$reason;
  if($action==='approve'){
   $profile=$this->verification->profile($draft);
   $ctx['applicant_name']=trim((string)($profile['first_name']??'').' '.(string)($profile['last_name']??''));
   $ctx['schedule']=$proposal['schedule'];
   $ctx['venue']=$proposal['proposed_venue'];
  }
  $renderedSubject=$this->communications->render((string)$tpl['subject'],$ctx);
  $renderedBody=$this->communications->render((string)$tpl['body'],$ctx);
  $missing=$this->communications->missing($renderedSubject,$renderedBody);
  if($missing)throw new RuntimeException('Fill missing template information before deciding: '.implode(', ',$missing));
 }

 /** The last committed decision, sourced from the existing intake audit trail. */
 public function decisionAudit(int $draftId,string $action):?array {
  $kind=['approve'=>'approved','reserve'=>'reserved','decline'=>'decline'][$action]??null;
  if(!$kind)return null;
  $q=$this->db->prepare("SELECT a.id,a.created_at,a.user_id, TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''))) AS reviewer, u.username FROM intake_audit a LEFT JOIN users u ON u.id=a.user_id WHERE a.draft_id=? AND a.action=? ORDER BY a.id DESC LIMIT 1");
  $q->execute([$draftId,$kind]);
  return $q->fetch(PDO::FETCH_ASSOC)?:null;
 }

 /** An intent written AFTER the latest decision in the SAME transaction proves
  * that an automated notification was requested for this decision. Older
  * manually finalized intakes have no such intent and must stay read-only. */
 public function notificationIntent(int $draftId,string $action):?array {
  $audit=$this->decisionAudit($draftId,$action);
  if(!$audit)return null;
  $q=$this->db->prepare("SELECT detail FROM intake_audit WHERE draft_id=? AND action='automation_intent' AND id>? ORDER BY id DESC LIMIT 1");
  $q->execute([$draftId,(int)$audit['id']]);
  $intent=json_decode((string)$q->fetchColumn(),true);
  return is_array($intent) && ($intent['action']??null)===$action && (int)($intent['template_id']??0)>0?$intent:null;
 }

 /** Only an undecided intake can start a new screening action. Replays are
  * rejected even when the same action was chosen earlier. */
 public function execute(int $draftId,string $action,string $reason,int $uid,array $post=[]):string {
  if(!in_array($action,['approve','reserve','decline'],true))throw new RuntimeException('Invalid automated intake decision.');
  $draft=$this->intake->get($draftId);
  if(!$draft)throw new RuntimeException('Intake draft not found.');
  if(in_array($draft['status'],['Processed','Reserved','Excluded'],true))
   throw new RuntimeException('Screening is already finalized. Decisions cannot be submitted again. Use the notification recovery control only if one is available.');
  $tpl=$this->templateFor($action);
  if(!$tpl)throw new RuntimeException('No active '.$this->label($action).' email template. Activate the official template before deciding.');
  $this->validate($draft,$action,$reason,$post,$tpl);
  $intent=['action'=>$action,'template_id'=>(int)$tpl['id']];
  if($action==='approve'){
   $intent['proposed_exam_at']=trim((string)($post['proposed_exam_at']??''));
   $intent['proposed_venue']=trim((string)($post['proposed_venue']??'HR Room'));
  }
  // The intent and decision are committed atomically, without sending a message
  // while applicant registration holds database locks.
  $this->verification->decide($draftId,$action,$reason,$uid,$intent);
  return $this->retryNotification($draftId,$uid);
 }

 /** Recover a previously committed notification WITHOUT changing the HR decision. */
 public function retryNotification(int $draftId,int $uid):string {
  $draft=$this->intake->get($draftId);
  if(!$draft)throw new RuntimeException('Intake draft not found.');
  $action=$draft['status']==='Processed'?'approve':($draft['status']==='Reserved'?'reserve':($draft['status']==='Excluded' && trim((string)$draft['decision_reason'])!==''?'decline':null));
  if(!$action || !$this->pendingDecision($draft,$action))throw new RuntimeException('There is no finalized screening notification to recover.');
  $outgoing=$this->communication($draftId,$action);
  if(!$outgoing){
   $intent=$this->notificationIntent($draftId,$action);
   if(!$intent)throw new RuntimeException('Screening is finalized. No pending automated notification is recorded. Review outgoing history; this intake cannot be used to issue a new invitation.');
   $tpl=$this->communications->template((int)$intent['template_id']);
   if(!$tpl || !(int)$tpl['active'] || (int)$tpl['archived'] || !self::templateMatches($tpl,$action))
    $tpl=$this->templateFor($action);
   if(!$tpl)throw new RuntimeException('No active template for this screening action. Activate a replacement before recovering the pending message.');
   $payload=['template_id'=>(int)$tpl['id'],'event_key'=>self::eventKey($draftId,$action)];
   if($action==='approve'){
    $payload['applicant_id']=(int)$draft['official_applicant_id'];
    $q=$this->db->prepare('SELECT id FROM hiring_processes WHERE application_id=?');
    $q->execute([(int)$draft['official_application_id']]);
    $payload['process_id']=(int)$q->fetchColumn();
    $payload['proposed_exam_at']=(string)($intent['proposed_exam_at']??'');
    $payload['proposed_venue']=(string)($intent['proposed_venue']??'');
    $payload['requirements']=trim((string)($draft['decision_reason']??''));
   }else{
    $payload['intake_id']=$draftId;
    $payload['requirements']=trim((string)$draft['decision_reason']);
   }
   try{$this->communications->prepare($payload,$uid);}
   catch(Throwable $e){
    // Concurrent recovery may have prepared this same event already.
    if(!$this->communication($draftId,$action))throw $e;
   }
   $outgoing=$this->communication($draftId,$action);
   if(!$outgoing)throw new RuntimeException('Notification preparation not confirmed. Review outgoing history.');
  }
  $state=(string)$outgoing['state'];
  if($state==='sent_to_graph')return 'Screening was already finalized and Outlook accepted notification #'.$outgoing['id'].'. No duplicate was sent.';
  if($state!=='prepared')throw new RuntimeException('Notification #'.$outgoing['id'].' is '.$state.'. Confirm its status in Communications and Outlook Sent Items before any manual intervention. No duplicate was sent.');
  $this->communications->approveAndSend((int)$outgoing['id'],$uid);
  try{
   $audit=$this->db->prepare('INSERT INTO intake_audit(draft_id,user_id,action,detail) VALUES(?,?,?,?)');
   $audit->execute([$draftId,$uid,'automatic_notification','Microsoft Graph accepted '.$action.' notification #'.$outgoing['id'].'; delivery not confirmed.']);
  }catch(Throwable $auditError){error_log('Intake notification audit: '.$auditError->getMessage());}
  return 'Screening decision locked. Microsoft Graph accepted notification #'.$outgoing['id'].'; delivery is not guaranteed.';
 }

 private function label(string $action):string {return ['approve'=>'register and invite','reserve'=>'reserve / position filled','decline'=>'screening decline'][$action]??$action;}
}
