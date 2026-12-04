<?php
require_once __DIR__.'/../app/config/app.php';require_once __DIR__.'/../app/helpers/auth.php';require_once __DIR__.'/../app/helpers/csrf.php';require_once __DIR__.'/../app/services/CommunicationCenter.php';require_once __DIR__.'/../app/services/InvitationActionService.php';
require_once __DIR__.'/../app/helpers/IncomingMessageFormatter.php';
checkRole(['HR','Human Resources','Academic Head']);$academicOnly=hasRole('Academic Head');$svc=new CommunicationCenter();$uid=(int)($_SESSION['user']['id']??0);$notice='';$error='';$preview=null;$created=null;
$aid=(int)($academicOnly?($_POST['applicant_id']??$_GET['applicant']??0):($_GET['applicant']??$_POST['applicant_id']??0));$iid=(int)($academicOnly?($_POST['intake_id']??$_GET['intake']??0):($_GET['intake']??$_POST['intake_id']??0));
if($academicOnly && $iid){http_response_code(403);exit('Intake communications are restricted to HR.');}$tid=(int)($_POST['template_id']??0);
// Phase 5 links verified applicant schedules to the existing official composer.
$phase5Fields=[];$phase5Process=(int)($_GET['process']??$_POST['process_id']??0);
if($academicOnly)$phase5Process=0;
$GLOBALS['revb_process_id']=$phase5Process;
if($phase5Process && $aid){
 $sql="SELECT x.scheduled_at AS exam_at,x.venue AS exam_venue,td.scheduled_at AS demo_at,td.status AS demo_status,arr.venue AS demo_venue,arr.meeting_url AS meeting_url,p.name AS position_name FROM hiring_processes hp JOIN applications ap ON ap.id=hp.application_id JOIN positions p ON p.id=ap.position_id LEFT JOIN hr_examinations x ON x.hiring_process_id=hp.id LEFT JOIN teaching_demos td ON td.hiring_process_id=hp.id LEFT JOIN hiring_stage_arrangements arr ON arr.hiring_process_id=hp.id AND arr.stage='teaching_demo' WHERE hp.id=? AND ap.applicant_id=?";
 try{$qs=Database::getConnection()->prepare($sql);$qs->execute([$phase5Process,$aid]);$v=$qs->fetch(PDO::FETCH_ASSOC);if($v){
  $phase5Fields['position']=$v['position_name'];
  $phase5Fields['schedule']=$v['exam_at']?'HR examination: '.date('F j, Y g:i A',strtotime($v['exam_at'])):'';
  if($v['demo_at'])$phase5Fields['schedule'].=' | Teaching demonstration: '.date('F j, Y g:i A',strtotime($v['demo_at'])).($v['demo_status']==='tentative'?' (tentative; subject to passing HR exam)':'');
  $phase5Fields['venue']=$v['exam_venue']?:'';
  if($v['demo_venue'])$phase5Fields['venue'].=' | Demo venue: '.$v['demo_venue'];
  if($v['meeting_url'])$phase5Fields['venue'].=' | Online: '.$v['meeting_url'];
 }}catch(Throwable $e){error_log('Phase5 communications context: '.$e->getMessage());}
}

try {
 if($_SERVER['REQUEST_METHOD']==='POST'){
  verifyCsrfToken($_POST['_csrf_token']??null);$action=(string)($_POST['action']??'');
  if(in_array($action,['invitation_resend','invitation_propose','invitation_send_prepared'],true)){
   if($academicOnly)throw new RuntimeException('Recruitment invitations are restricted to HR.');
   $notice=(new InvitationActionService())->act($action,(int)($_POST['invitation_id']??0),$uid,$_POST);
  }elseif($action==='preview' || $action==='prepare'){
   $tpl=$tid?$svc->template($tid):null;if($tid && (!$tpl || !$tpl['active'] || $tpl['archived'] || !CommunicationTemplatePolicy::composerAvailable($tpl)))throw new RuntimeException('Select an active template available for manual correspondence.');
   if($academicOnly){
    if(!$aid || $iid)throw new RuntimeException('Select an official applicant.');
    // Use the validated recipient for preview AND preparation; never accept invitation/event controls from AH.
    $_POST['applicant_id']=$aid;$_POST['intake_id']=0;$_POST['process_id']=0;$_POST['event_key']='';
   }
   if($iid){
    $recipientStatus=Database::getConnection()->prepare('SELECT status FROM intake_drafts WHERE id=?');
    $recipientStatus->execute([$iid]);
    if($recipientStatus->fetchColumn()==='Reserved'){
     $isFilledNotice=CommunicationTemplatePolicy::is($tpl,CommunicationTemplatePolicy::VACANCY);
     if(!$isFilledNotice)throw new RuntimeException('Reserved applicants may only receive the activated position-filled notification template.');
    }
   }
   $ctx=$svc->context($aid?:null,$iid?:null);
   $isInvitationForPost=CommunicationCenter::isRecruitmentInvitation($tpl);
   if($academicOnly && $isInvitationForPost)throw new RuntimeException('Recruitment invitations are restricted to HR.');
   if($isInvitationForPost){
    require_once __DIR__.'/../app/services/SchedulingReplyService.php';
    $proposal=(new SchedulingReplyService())->proposal($_POST);
    $ctx['schedule']=$proposal['schedule'];$ctx['venue']=$proposal['proposed_venue'];
   }
   foreach(['position','requirements'] as $f)if(trim((string)($_POST[$f]??''))!=='')$ctx[$f]=trim((string)$_POST[$f]);
   $subject=$svc->render((string)((trim((string)($_POST['subject']??''))!=='')?$_POST['subject']:($tpl['subject']??'')),$ctx);$body=$svc->render((string)((trim((string)($_POST['body']??''))!=='')?$_POST['body']:($tpl['body']??'')),$ctx);
   $preview=['subject'=>$subject,'body'=>$body,'email'=>$ctx['email'],'missing'=>$svc->missing($subject,$body)];
   if($action==='prepare'){$created=$svc->prepare($_POST,$uid,$academicOnly);$notice='Prepared message #'.$created.'. It has not been sent.';}
  }elseif($action==='send' || $action==='retry_uncertain'){
   if($action==='retry_uncertain' && ($_POST['verified_not_sent']??'')!=='1')throw new RuntimeException('Before retrying, check Outlook Sent Items and the recipient inbox, then confirm that the message was not delivered.');
   if($academicOnly)$svc->requireAcademicSend((int)($_POST['communication_id']??0),$uid);
   $svc->approveAndSend((int)($_POST['communication_id']??0),$uid,$action==='retry_uncertain');
   $notice='Microsoft Graph accepted the send request. Delivery is not confirmed.';
  }
 }
 $templates=array_values(array_filter($svc->templates(true),static fn(array $t):bool=>CommunicationTemplatePolicy::composerAvailable($t)));$recipients=$svc->recipients();
 if($academicOnly){$templates=array_values(array_filter($templates,static fn(array $t):bool=>!CommunicationCenter::isRecruitmentInvitation($t)));$recipients['intakes']=[];}
 $messages=$svc->messages($aid?:null,$iid?:null,$academicOnly);
 // Latest tracked state is shown alongside outgoing messages; never change invitation state from history.
 $trackedByCommunication=[];
 $trackIds=array_values(array_unique(array_map(static fn($m)=>(int)$m['id'],$messages)));
 if($trackIds){
  $placeholders=implode(',',array_fill(0,count($trackIds),'?'));
  $q=Database::getConnection()->prepare('SELECT communication_id,status FROM recruitment_invitation_confirmations WHERE communication_id IN ('.$placeholders.') ORDER BY id DESC');
  $q->execute($trackIds);
  foreach($q->fetchAll(PDO::FETCH_ASSOC) as $track){$cid=(int)$track['communication_id'];if(!isset($trackedByCommunication[$cid]))$trackedByCommunication[$cid]=$track['status'];}
 }
 // Only incoming correspondence linked to an intake application or a tracked invitation reply.
 // Without an applicant filter, display records across applicants rather than a blank page.
 $db=Database::getConnection();$incomingParams=[];
 $intakeFilter=$academicOnly?' AND d.official_applicant_id IS NOT NULL':'';$replyFilter=$academicOnly?' AND c.applicant_id IS NOT NULL':'';
 if($aid){
  $intakeFilter=' AND d.official_applicant_id=?';
  $replyFilter=' AND c.applicant_id=?';
  $incomingParams=[$aid,$aid];
 }elseif($iid){
  $intakeFilter=' AND d.id=?';
  $replyFilter=' AND EXISTS(SELECT 1 FROM intake_drafts linked WHERE linked.official_applicant_id=c.applicant_id AND linked.id=?)';
  $incomingParams=[$iid,$iid];
 }
 // Invitation replies have an exact, read-only link to their original outgoing
 // message. That body retains line breaks that the older HTML email import lost.
 // No changes are made to the stored Outlook content or reply classification.
 $sql="SELECT m.id,m.received_at,m.sender,m.subject,m.body_text,
  (SELECT c.body FROM recruitment_invitation_replies linked_reply
   JOIN recruitment_invitation_confirmations linked_inv ON linked_inv.id=linked_reply.invitation_id
   JOIN applicant_communications c ON c.id=linked_inv.communication_id
   WHERE linked_reply.message_id=m.id AND c.state='sent_to_graph'
    AND LOWER(c.recipient)=LOWER(m.sender)
   ORDER BY linked_reply.id DESC LIMIT 1) AS original_outgoing_body
  FROM outlook_messages m WHERE
  EXISTS(SELECT 1 FROM intake_drafts d WHERE d.message_id=m.id".$intakeFilter.")
  OR EXISTS(SELECT 1 FROM recruitment_invitation_replies rr
    JOIN recruitment_invitation_confirmations iv ON iv.id=rr.invitation_id
    JOIN applicant_communications c ON c.id=iv.communication_id
    WHERE rr.message_id=m.id".$replyFilter.")
  ORDER BY m.received_at DESC,m.id DESC LIMIT 150";
 $q=$db->prepare($sql);$q->execute($incomingParams);$incoming=$q->fetchAll(PDO::FETCH_ASSOC);
 // Some incoming replies have the invitation reference but no row in
 // recruitment_invitation_replies (for example an older or unclassified
 // response). Resolve those originals in one read-only, token-batched lookup.
 // Matching both the unique token and the sent recipient prevents mixing
 // correspondence between applicants. Do not update reply states here.
 $tokensToFind=[];
 foreach($incoming as $mail){
  if(trim((string)($mail['original_outgoing_body']??''))!=='')continue;
  foreach(IncomingMessageFormatter::referenceTokens((string)($mail['body_text']??'')) as $token){$tokensToFind[$token]=true;}
 }
 if($tokensToFind){
  $tokens=array_keys($tokensToFind);
  $tokenMarks=implode(',',array_fill(0,count($tokens),'?'));
  $originalQuery=$db->prepare('SELECT i.reply_token,c.body,c.recipient FROM recruitment_invitation_confirmations i JOIN applicant_communications c ON c.id=i.communication_id WHERE i.reply_token IN ('.$tokenMarks.") AND c.state='sent_to_graph'");
  $originalQuery->execute($tokens);
  $originalByToken=[];
  foreach($originalQuery->fetchAll(PDO::FETCH_ASSOC) as $sent){$originalByToken[strtolower((string)$sent['reply_token'])]=$sent;}
  foreach($incoming as &$mail){
   if(trim((string)($mail['original_outgoing_body']??''))!=='')continue;
   foreach(IncomingMessageFormatter::referenceTokens((string)($mail['body_text']??'')) as $token){
    $sent=$originalByToken[$token]??null;
    if($sent && strcasecmp(trim((string)$mail['sender']),trim((string)$sent['recipient']))===0){
     $mail['original_outgoing_body']=$sent['body'];
     break;
    }
   }
  }
  unset($mail);
 }
}catch(Throwable $ex){
 $error=$ex->getMessage();$templates=$templates??[];$recipients=$recipients??['applicants'=>[],'intakes'=>[]];
 $messages=$messages??[];$incoming=[];$trackedByCommunication=[];
}
$commView=(string)($_GET['view']??'all');
if($_SERVER['REQUEST_METHOD']==='POST'){
 $postedAction=(string)($_POST['action']??'');
 if($postedAction==='preview' || ($postedAction==='prepare' && $error!==''))$commView='compose';
 elseif($postedAction==='prepare' && $error==='')$commView='outgoing';
 elseif(str_starts_with($postedAction,'invitation_'))$commView='all';
}
if(!in_array($commView,['all','outgoing','incoming','compose'],true))$commView='all';
// Existing deep links to ?view=compose and ?applicant=... remain supported.
$commQuery=$_GET;
unset($commQuery['view']);
$commUrl=static function(string $view)use($commQuery):string{return '?'.http_build_query(array_merge($commQuery,['view'=>$view]));};
// Read-only combined history; existing prepared/uncertain outgoing send approvals remain available.
$history=[];
if($commView==='all' || $commView==='outgoing'){
 foreach($messages as $m){$history[]=['direction'=>'outgoing','at'=>(string)($m['sent_at']?:$m['created_at']),'id'=>(int)$m['id'],'row'=>$m];}
}
if($commView==='all' || $commView==='incoming'){
 foreach($incoming as $m){$history[]=['direction'=>'incoming','at'=>(string)$m['received_at'],'id'=>(int)$m['id'],'row'=>$m];}
}
usort($history,static function($a,$b):int{
 $dateCompare=strcmp($b['at'],$a['at']);
 return $dateCompare!==0?$dateCompare:($b['id']<=>$a['id']);
});
$history=array_slice($history,0,150);
$isInvitationTemplate=[CommunicationCenter::class,'isRecruitmentInvitation'];
// Keep technical delivery states unchanged in the database; display plain-language labels only.
$communicationStateLabel=static function(string $state):string {
 return match($state){
  'sent_to_graph'=>'Sent',
  'prepared'=>'Ready to send',
  'sending'=>'Sending',
  'uncertain'=>'Sending not confirmed',
  'failed'=>'Send failed',
  default=>ucwords(str_replace('_',' ',trim($state)))
 };
};
$h=static fn($s)=>htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');$pageTitle='Communications';$extraCss=['communications.css'];require_once __DIR__.'/../app/views/layouts/header.php';require_once __DIR__.'/../app/views/layouts/navbar.php';require_once __DIR__.'/../app/views/layouts/sidebar.php';
?>
<main class="main-content"><section class="comm-page">
<header class="comm-page-head"><div><h1>Applicant Communications</h1><p><?= $academicOnly?'Review official applicant correspondence and send authorized messages.':'Review official correspondence linked to applicants and intake records. Routine invitations and rescheduling are managed in Applicant Intake.' ?></p></div>
<a class="comm-btn comm-btn-secondary comm-manual-link" href="<?= $h($commUrl($commView==='compose'?'all':'compose')) ?>"><?= $commView==='compose'?'Back to History':'Manual Message' ?></a></header>
<?php if($notice):?><p class="comm-success" role="status"><?= $h($notice) ?></p><?php endif;if($error):?><p class="comm-error" role="alert"><?= $h($error) ?></p><?php endif;?>
<?php if($commView==='compose' && $phase5Process && $phase5Fields): ?><div class="comm-context"><strong>Hiring process context loaded.</strong> Enter the proposed date and venue in Communications before sending. The approved examination invitation does not explicitly make demonstration participation conditional on passing; do not send it unchanged for a tentative demonstration. Schedule changes require review of previously prepared messages.</div><?php endif; ?>
<nav class="comm-tabs" aria-label="Correspondence filters">
<a href="<?= $h($commUrl('all')) ?>" class="comm-tab<?= $commView==='all'?' is-active':'' ?>" <?= $commView==='all'?'aria-current="page"':'' ?>>All Messages</a>
<a href="<?= $h($commUrl('outgoing')) ?>" class="comm-tab<?= $commView==='outgoing'?' is-active':'' ?>" <?= $commView==='outgoing'?'aria-current="page"':'' ?>>Outgoing</a>
<a href="<?= $h($commUrl('incoming')) ?>" class="comm-tab<?= $commView==='incoming'?' is-active':'' ?>" <?= $commView==='incoming'?'aria-current="page"':'' ?>>Incoming</a>
</nav>
<?php if($commView==='compose'): ?>
<form method="post" class="comm-form" id="comm-compose"><input type="hidden" name="process_id" value="<?= (int)$phase5Process ?>"><input type="hidden" name="_csrf_token" value="<?= $h(csrfToken()) ?>">
<div class="comm-card"><div class="comm-section-heading"><h2>Recipient &amp; template</h2><p>Select the recipient and the approved template to prepare your message.</p></div>
<div class="comm-grid comm-grid-two">
<label>Official applicant<select name="applicant_id" id="comm-applicant"><option value="0">None</option><?php foreach($recipients['applicants'] as $r):?><option value="<?= (int)$r['id'] ?>" <?= $aid===(int)$r['id']?'selected':'' ?>>#<?= (int)$r['id'] ?> <?= $h($r['first_name'].' '.$r['last_name'].' – '.$r['email']) ?></option><?php endforeach;?></select></label>
<?php if(!$academicOnly):?><label>Intake applicant (pending or reserved)<select name="intake_id" id="comm-intake"><option value="0">None</option><?php foreach($recipients['intakes'] as $r):?><option value="<?= (int)$r['id'] ?>" <?= $iid===(int)$r['id']?'selected':'' ?>><?= $h($r['status']==='Reserved'?'[Reserved] ':'[Intake] ') ?>#<?= (int)$r['id'] ?> <?= $h(($r['sender_name']?:'Applicant').' – '.$r['sender_email']) ?></option><?php endforeach;?></select></label><?php endif;?>
<label class="comm-span-all">Template<select name="template_id" id="comm-template"><option value="0"><?= $academicOnly?'Custom message':'Controlled HR-authored message' ?></option><?php foreach($templates as $t):?><option value="<?= (int)$t['id'] ?>" data-recruitment-invitation="<?= $isInvitationTemplate($t)?'1':'0' ?>" data-requirements="<?= in_array('requirements',CommunicationTemplatePolicy::catalog()[CommunicationTemplatePolicy::assignment($t)]['fields'],true)?'1':'0' ?>" <?= $tid===(int)$t['id']?'selected':'' ?>><?= $h($t['name']) ?></option><?php endforeach;?></select></label></div></div>
<div class="comm-card" id="comm-message-context"><div class="comm-section-heading"><h2>Message details</h2><p>Position is optional and may be used by the official template.</p></div><div class="comm-grid comm-grid-two">
<label>Position<input name="position" value="<?= $h($_POST['position']??($phase5Fields['position']??'')) ?>"></label>
<label id="comm-requirements-field">Requirements / further instructions<input name="requirements" value="<?= $h($_POST['requirements']??'') ?>"></label></div></div>
<?php if(!$academicOnly):?><div class="comm-card" id="comm-recruitment-schedule"><div class="comm-section-heading"><h2>Proposed one-day recruitment schedule</h2><p>Choose one recruitment date, reporting/start time, and venue. No examination is scheduled until the applicant confirms through Outlook. Official applicant registration is required first. Subsequent activity times are coordinated during the day.</p></div>
<div class="comm-grid comm-grid-two">
<div class="comm-schedule-control">
<label>Recruitment date and starting time<input type="datetime-local" data-schedule-picker data-schedule-stage="hr_examination" data-schedule-process="<?= (int)$phase5Process ?>" name="proposed_exam_at" value="<?= $h($_POST['proposed_exam_at']??'') ?>"></label>
</div>
<label>Venue<input name="proposed_venue" maxlength="255" value="<?= $h($_POST['proposed_venue']??'HR Room') ?>"></label>
</div>
<p>The recruitment date/start time automatically fills <code>{{schedule}}</code> in the official invitation; the venue automatically fills <code>{{venue}}</code>. Activities: HR examination → Teaching demonstration → Program Head interview → Academic Head interview → School Administration interview. Later activity times are coordinated during the day.</p></div><?php endif;?>
<div class="comm-card"><div class="comm-section-heading"><h2>Message content</h2><p>Leave the subject or body empty to use the selected official template.</p></div>
<label>Subject override<textarea name="subject" rows="2"><?= $h($_POST['subject']??'') ?></textarea></label>
<label>Message override<textarea name="body" rows="7"><?= $h($_POST['body']??'') ?></textarea></label>
<?php if(!$academicOnly):?><label>Unique workflow event key <span class="comm-optional">(optional; prevents duplicate preparation)</span><input name="event_key" placeholder="e.g. screening-invite-123" value="<?= $h($_POST['event_key']??'') ?>"></label><?php endif;?>
<div class="comm-form-actions"><button type="submit" class="comm-btn comm-btn-secondary" name="action" value="preview">Preview</button><button type="submit" class="comm-btn comm-btn-primary" name="action" value="prepare">Save prepared message</button></div></div>
</form>
<?php if($preview):?><div class="comm-card comm-preview" id="comm-preview"><h2>Personalized preview — <?= $h($preview['email']) ?></h2><h3><?= $h($preview['subject']) ?></h3><pre><?= $h($preview['body']) ?></pre><?php if($preview['missing']):?><p class="comm-error">Unresolved placeholders: <?= $h(implode(', ',$preview['missing'])) ?></p><?php endif;?></div><?php endif;?>
<?php else: ?>
<section class="comm-card comm-history-card" aria-label="Correspondence history">
 <div class="comm-history-heading">
  <div class="comm-section-heading"><h2><?= $h($commView==='outgoing'?'Outgoing History':($commView==='incoming'?'Incoming Messages':'Correspondence History')) ?></h2><p><?= $aid||$iid?'Messages linked to the selected applicant or intake record.':'Recent communications associated with applicant and intake records.' ?> Sent messages reflect Outlook send requests, not guaranteed delivery.</p></div>
  <label class="comm-search-label" for="comm-history-search">Search visible messages <input type="search" id="comm-history-search" placeholder="Applicant, email, subject, status..." autocomplete="off"></label>
 </div>
 <?php if($history): ?>
 <div class="comm-history-list">
 <?php foreach($history as $item): $m=$item['row'];$outgoing=$item['direction']==='outgoing'; ?>
 <article class="comm-history-item" data-comm-history-item>
  <div class="comm-history-main">
   <div class="comm-history-meta"><span class="comm-direction <?= $outgoing?'comm-direction-out':'comm-direction-in' ?>"><?= $outgoing?'Outgoing':'Incoming' ?></span><time><?= $h($item['at']) ?></time><?php if($outgoing):?><span class="comm-status"<?= $m['state']==='sent_to_graph'?' title="Sent for delivery; arrival in the applicant&#039;s inbox is not confirmed."':'' ?>><?= $h($communicationStateLabel((string)$m['state'])) ?></span><?php endif;?></div>
   <strong class="comm-history-subject"><?= $h($m['subject']?:'(No subject)') ?></strong>
   <p class="comm-history-contact"><?= $outgoing?'To: ':'From: ' ?><?= $h($outgoing?$m['recipient']:$m['sender']) ?></p>
   <?php if($outgoing && isset($trackedByCommunication[(int)$m['id']])): ?><p class="comm-history-note">Invitation: <?= $h(str_replace('_',' ',$trackedByCommunication[(int)$m['id']])) ?></p><?php endif;?>
   <?php if($outgoing && !empty($m['last_error'])): ?><p class="comm-history-error"><?= $h($m['last_error']) ?></p><?php endif;?>
   <details class="comm-history-details"><summary>View message</summary>
   <?php if($outgoing): ?>
    <pre><?= $h($m['body']) ?></pre>
   <?php else:
    $incomingParts=IncomingMessageFormatter::split((string)($m['body_text']??''));
    $originalOutgoing=trim((string)($m['original_outgoing_body']??''));
    $hasFormattedOriginal=$incomingParts['quoted']!=='' && $originalOutgoing!=='';
    $quotedHeader=$hasFormattedOriginal?IncomingMessageFormatter::quoteHeader($incomingParts['quoted']):'';
   ?>
    <div class="comm-incoming-body">
    <?php if($incomingParts['quoted']!==''): ?>
     <div class="comm-incoming-latest">
      <span class="comm-incoming-label">Latest reply</span>
      <pre><?= $h($incomingParts['latest']) ?></pre>
     </div>
     <details class="comm-incoming-quoted">
      <summary><?= $hasFormattedOriginal?'Previous correspondence (formatted original)':'Previous correspondence (quoted email)' ?></summary>
      <?php if($hasFormattedOriginal && $quotedHeader!==''): ?>
       <p class="comm-incoming-quote-header"><?= $h($quotedHeader) ?></p>
      <?php endif; ?>
      <pre><?= $h($hasFormattedOriginal?$originalOutgoing:$incomingParts['quoted']) ?></pre>
     </details>
    <?php else: ?>
     <pre><?= $h($incomingParts['latest']) ?></pre>
    <?php endif; ?>
    </div>
   <?php endif; ?>
   </details>
  </div>
  <?php if($outgoing && $m['state']==='prepared' && (!$academicOnly || $svc->academicCanSend($m,$uid))): ?>
   <form method="post" class="comm-history-action" data-confirm-send><input type="hidden" name="_csrf_token" value="<?= $h(csrfToken()) ?>"><input type="hidden" name="communication_id" value="<?= (int)$m['id'] ?>"><button class="comm-btn comm-btn-primary" name="action" value="send">Authorize &amp; Send</button></form>
  <?php elseif($outgoing && $m['state']==='uncertain' && (!$academicOnly || $svc->academicCanSend($m,$uid))): ?>
   <form method="post" class="comm-history-action" data-confirm-send><input type="hidden" name="_csrf_token" value="<?= $h(csrfToken()) ?>"><input type="hidden" name="communication_id" value="<?= (int)$m['id'] ?>"><label class="comm-retry-confirm"><input type="checkbox" name="verified_not_sent" value="1" required> I checked Outlook Sent Items and the recipient inbox; the message was not delivered.</label><button class="comm-btn comm-btn-secondary" name="action" value="retry_uncertain">Retry after verification</button></form>
  <?php endif; ?>
 </article>
 <?php endforeach; ?>
 </div>
 <p class="comm-empty" id="comm-search-empty" hidden>No messages match your search.</p>
 <?php else: ?><p class="comm-empty"><?= $aid||$iid?'No correspondence found for the selected applicant or intake.':'No linked applicant correspondence found.' ?></p><?php endif; ?>
</section>
<?php endif; ?>
</section></main>
<script src="<?= $h(BASE_URL) ?>/public/assets/js/communications.js" defer></script>
<?php require_once __DIR__.'/../app/views/layouts/footer.php'; ?>
