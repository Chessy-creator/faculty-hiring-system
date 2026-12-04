<?php
/** Context-aware HR invitation controls; no independent outbox or workflow. */
require_once __DIR__.'/SchedulingReplyService.php';
require_once __DIR__.'/CommunicationCenter.php';
final class InvitationActionService {
 public static function describe(array $row):array {
  $status=(string)$row['status'];$state=(string)($row['communication_state']??'');
  if(($row['current_stage']??'')==='pending_resumption')return ['status'=>'Pending Resumption — '.ucwords(str_replace('_',' ',$status)),'filter'=>in_array($status,['awaiting_confirmation','proposed'],true)?'awaiting':'action','action'=>'manage_resumption','label'=>'Manage Resumption'];
  $eligible=($row['current_stage']??'')==='hr_processing' && ($row['exam_result']??null)===null;
  $confirmed=!empty($row['confirmed_exam_at']);
  if(!$eligible)return ['status'=>'Stage Progressed','filter'=>'complete','action'=>'history','label'=>'View History'];
  // A confirmed HR examination is rescheduled from its workflow itinerary,
  // including when a revised proposal is pending or delivery is uncertain.
  // Do not rely on the original scheduled time to infer completion.
  if($confirmed){
   $label=match($status){
    'confirmed'=>'Confirmed', 'alternative_requested'=>'Reschedule Requested',
    'conflict'=>'Schedule Conflict', 'unclear'=>'Revision Reply Unclear',
    'awaiting_confirmation'=>'Revision Awaiting Reply',
    'proposed'=>'Revision Preparing', 'declined'=>'Revision Declined',
    default=>ucwords(str_replace('_',' ',$status))};
   if(in_array($state,['sending','uncertain','failed'],true))$label='Verify Delivery';
   return ['status'=>$label,'filter'=>in_array($status,['confirmed'],true)?'confirmed':(in_array($status,['awaiting_confirmation','proposed'],true)?'awaiting':'action'),'action'=>'manage_workflow','label'=>'View Examination Itinerary'];
  }
  if($state==='prepared' && $status==='proposed')return ['status'=>'Prepared — not sent','filter'=>'action','action'=>'send_prepared','label'=>'Send Prepared Invitation'];
  if(in_array($state,['sending','uncertain','failed'],true))return ['status'=>'Verify Delivery','filter'=>'action','action'=>'history','label'=>'Check Outgoing History'];
  if($status==='confirmed')return ['status'=>'Confirmed','filter'=>'confirmed','action'=>'history','label'=>'View History'];
  if($status==='alternative_requested')return ['status'=>'Reschedule Requested','filter'=>'action','action'=>'propose','label'=>'Propose New Date'];
  if($status==='conflict')return ['status'=>'Schedule Conflict','filter'=>'action','action'=>'propose','label'=>'Propose New Date'];
  if(in_array($status,['awaiting_confirmation','unclear'],true)){
   $label=$confirmed?'Revision Pending':($status==='unclear'?'Unclear':'Awaiting Reply');
   $canResend=strtotime((string)$row['proposed_exam_at'])>time();
   // Unconfirmed candidates need an invitation, not a revision to a schedule
   // that does not exist. An expired proposal requires a fresh valid date.
   if(!$confirmed){
    $action=$canResend?'resend':'reinvite';
    $filter=($status==='unclear'||!$canResend)?'action':'awaiting';
    return ['status'=>$label,'filter'=>$filter,'action'=>$action,'label'=>$status==='unclear'||!$canResend?'Re-invite':'Resend Invitation'];
   }
   return ['status'=>$label,'filter'=>'action','action'=>$canResend?'resend':'propose','label'=>$canResend?'Resend Proposal':'Propose New Date'];
  }
  if($status==='proposed')return ['status'=>'Preparing Invitation','filter'=>'action','action'=>'history','label'=>'View Outgoing History'];
  if($status==='declined')return ['status'=>'Declined Invitation','filter'=>'action','action'=>'history','label'=>'Review Reply'];
  return ['status'=>ucwords(str_replace('_',' ',$status)),'filter'=>'complete','action'=>'history','label'=>'View History'];
 }
 /** Same classification used by the intake workspace and dashboard. */
 public static function attentionCount(array $rows):int {
  $count=0;foreach($rows as $row)if(self::describe($row)['filter']==='action')$count++;
  return $count;
 }
 /** Current HR-workflow invitation status; no applicant identity inferred from email. */
 public static function workflowAction(array $row):string {
  if(($row['current_stage']??'')!=='hr_processing' || ($row['exam_result']??null)!==null || empty($row['confirmed_exam_at']))return '';
  $status=(string)$row['status'];$state=(string)($row['communication_state']??'');
  if($state==='prepared' && $status==='proposed')return 'send_prepared';
  if($state!=='sent_to_graph')return '';
  if(in_array($status,['confirmed','alternative_requested','conflict'],true))return 'propose';
  if(in_array($status,['awaiting_confirmation','unclear'],true)){
   return strtotime((string)$row['proposed_exam_at'])>time()?'resend':'propose';
  }
  return '';
 }
 public function latestForWorkflow(int $process):?array {
  if($process<=0)return null;
  return (new SchedulingReplyService())->statusRows(null,$process)[0]??null;
 }
 /** Resolve outstanding legacy examination revisions without creating a second scheduling path. */
 public function actForWorkflow(string $action,int $process,int $uid,array $post):string {
  if($process<=0||$uid<=0)throw new RuntimeException('Invalid examination rescheduling request.');
  $db=Database::getConnection();
  require_once __DIR__.'/ExamEvaluatorPolicy.php';
  if(!ExamEvaluatorPolicy::canEvaluate($db,$process,$uid))throw new RuntimeException('Only the assigned examination Program Head may resolve a revised examination invitation.');
  $row=$this->latestForWorkflow($process);
  $allowed=$row && $row['status']!=='confirmed'?self::workflowAction($row):'';
  if(!$allowed)throw new RuntimeException('There is no outstanding legacy examination revision. Check the examination result and outgoing history.');
  $expected=['hr_exam_propose'=>'propose','hr_exam_resend'=>'resend','hr_exam_send_prepared'=>'send_prepared'][$action]??'';
  if($expected!==$allowed)throw new RuntimeException('The available examination invitation action has changed. Refresh the itinerary.');
  $center=new CommunicationCenter();
  if($allowed==='send_prepared'){
   $center->approveAndSend((int)$row['communication_id'],$uid);
   return 'The prepared revised invitation was accepted by Microsoft Graph. Awaiting applicant confirmation.';
  }
  if($allowed==='resend'){
   $sent=$center->prepareInvitationFollowUp((int)$row['id'],$uid);
   return 'Examination reschedule reminder #'.$sent.' was accepted by Microsoft Graph. Awaiting applicant confirmation.';
  }
  $reason=trim((string)($post['reason']??''));
  if($reason===''||mb_strlen($reason)>2000)throw new RuntimeException('Provide a rescheduling reason (up to 2,000 characters).');
  $proposal=(new SchedulingReplyService())->proposal($post,$process);
  $sent=$center->prepareInvitationFollowUp((int)$row['id'],$uid,$proposal);
  // Record the HR rationale without a schema change; the invitation itself is
  // tracked separately and the existing schedule remains until acceptance.
  try{
   $q=$db->prepare("INSERT INTO workflow_actions(hiring_process_id,performed_by,action,from_stage,to_stage,remarks) VALUES(?,?,'HR_EXAM_RESCHEDULE_PROPOSED','hr_processing','hr_processing',?)");
   $q->execute([$process,$uid,'Invitation #'.$sent.'; proposed '.$proposal['proposed_exam_at'].' at '.$proposal['proposed_venue'].'. Reason: '.$reason]);
  }catch(Throwable $e){error_log('HR examination rescheduling audit: '.$e->getMessage());}
  return 'Revised examination invitation #'.$sent.' was accepted by Microsoft Graph. The confirmed itinerary stays unchanged until the applicant accepts.';
 }
 public function act(string $action,int $invitation,int $uid,array $post=[]):string {
  if(!$uid||!$invitation)throw new RuntimeException('Invalid invitation request.');
  $reply=new SchedulingReplyService();$row=null;
  foreach($reply->statusRows() as $candidate)if((int)$candidate['id']===$invitation){$row=$candidate;break;}
  if(!$row)throw new RuntimeException('Invitation is outdated or not in the current monitoring list. Refresh the page.');
  if(!empty($row['confirmed_exam_at']))throw new RuntimeException('The assigned examination evaluator manages changes to a confirmed examination in the Recruitment Itinerary.');
  $suggested=self::describe($row);
  $center=new CommunicationCenter();
  if($action==='invitation_resend' && $suggested['action']==='resend'){
   $sent=$center->prepareInvitationFollowUp($invitation,$uid);
   return 'Follow-up invitation #'.$sent.' was accepted by Microsoft Graph. Waiting for the applicant response.';
  }
  if($action==='invitation_propose' && in_array($suggested['action'],['propose','reinvite'],true)){
   $proposal=$reply->proposal($post,(int)$row['hiring_process_id']);
   $sent=$center->prepareInvitationFollowUp($invitation,$uid,$proposal);
   if($suggested['action']==='reinvite')return 'Re-invitation #'.$sent.' was accepted by Microsoft Graph. Awaiting applicant confirmation of the new proposed date.';
   return 'Revised invitation #'.$sent.' was accepted by Microsoft Graph. The existing confirmed schedule, if any, remains unchanged until the applicant accepts.';
  }
  if($action==='invitation_send_prepared' && $suggested['action']==='send_prepared'){
   $center->approveAndSend((int)$row['communication_id'],$uid);
   return 'Prepared invitation was accepted by Microsoft Graph. Waiting for the applicant response.';
  }
  throw new RuntimeException('This invitation action is no longer available. Refresh the page.');
 }
}
