<?php
require_once __DIR__.'/../../services/StageRescheduleAutomationService.php';
$it=new RecruitmentItineraryService($db);
$automation=new StageRescheduleAutomationService($db);
$inv=$it->invitation($processId);
if ($inv && (!isset($isHR) || $isHR)) {
    try{$db->beginTransaction();$it->allocateConfirmed($processId);$db->commit();}
    catch(Throwable $e){if($db->inTransaction())$db->rollBack();error_log('Itinerary auto-allocation: '.$e->getMessage());}
}
$h=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');
require_once __DIR__.'/itinerary-presentation.php';
$showExamPanel = !empty($exam) && !empty($exam['scheduled_at']) && ($process['current_stage']??'')==='hr_processing';
?>
<section class="m5-card fhs-itinerary-panel fhs-itinerary-central"><div class="m5-card-header"><h3 class="m5-card-title">Centralized Recruitment Itinerary</h3></div>
<?php if (!$inv):?><p>Awaiting applicant confirmation through Outlook Communications.</p>
<?php else: ?>
<div class="fhs-itinerary-intro">
 <div><span class="fhs-itinerary-meta">Originally confirmed recruitment date</span><strong><?=$h(fhsItineraryDate($inv['proposed_exam_at'],'F j, Y'))?></strong></div>
 <?php if (!$showExamPanel || ($inv['invitation_purpose']??'')==='recruitment_resumption'): ?>
 <div><span class="fhs-itinerary-meta"><?= ($inv['invitation_purpose']??'')==='recruitment_resumption'?'Confirmed resumption reporting time':'Current Faculty Examination' ?></span><strong><?=$h(fhsItineraryDate($inv['exam_at']))?><?=$inv['exam_venue']?' · '.$h($inv['exam_venue']):''?></strong></div>
 <?php endif; ?>
</div>
<p class="fhs-itinerary-note">HR sets the initial itinerary. Subsequent changes are managed by the responsible evaluators.</p>
<?php
$workflowInvitation = (new InvitationActionService())->latestForWorkflow($processId);
$examAction = $workflowInvitation?InvitationActionService::workflowAction($workflowInvitation):'';
$examStatus = $workflowInvitation?(string)$workflowInvitation['status']:'';
$examCommunicationState = $workflowInvitation?(string)$workflowInvitation['communication_state']:'';
?>
<?php ob_start(); ?>
<?php if (!empty($canEvaluate) && $automation->legacyExamRevisionPending($processId) && ($process['current_stage']??'')==='hr_processing' && $exam && $exam['result']===null): ?><div class="hr-exam-reschedule fhs-itinerary-legacy">
 <h4>Outstanding Examination Invitation Revision</h4>
 <?php if($examAction==='propose'): ?>
 <p class="hr-exam-reschedule-note">Update the examination reporting date/time or venue. The assigned evaluator will send a revised proposal through Outlook; the confirmed schedule is kept until the applicant replies and accepts.</p>
 <form method="post" class="m5-form fhs-itinerary-form hr-exam-reschedule-form" data-validation-after-edit>
  <input type="hidden" name="_csrf_token" value="<?=$h(csrfToken())?>"><input type="hidden" name="form_action" value="hr_exam_propose">
  <div class="m5-form-group"><label class="m5-label" for="hr-exam-new-at">New examination date and time</label><input class="m5-input" id="hr-exam-new-at" name="proposed_exam_at" type="datetime-local" data-schedule-picker data-schedule-stage="hr_examination" data-schedule-process="<?= (int)$processId ?>" required></div>
  <div class="m5-form-group"><label class="m5-label" for="hr-exam-new-venue">Venue</label><input class="m5-input" id="hr-exam-new-venue" name="proposed_venue" maxlength="255" value="<?=$h($inv['exam_venue']?:'HR Room')?>" required></div>
  <div class="m5-form-group"><label class="m5-label" for="hr-exam-reason">Reason for rescheduling</label><textarea class="m5-input" id="hr-exam-reason" name="reason" rows="2" maxlength="2000" required></textarea></div>
  <button class="m5-btn m5-btn-primary" type="submit">Propose New Date &amp; Notify Applicant</button>
 </form>
 <?php elseif($examAction==='resend'): ?>
 <p class="hr-exam-reschedule-note">A revised examination proposal is awaiting the applicant's reply. The confirmed schedule remains unchanged. You may resend the pending proposal.</p>
 <form method="post" class="m5-form"><input type="hidden" name="_csrf_token" value="<?=$h(csrfToken())?>"><button class="m5-btn m5-btn-secondary" type="submit" name="form_action" value="hr_exam_resend">Resend Revised Proposal</button></form>
 <?php elseif($examAction==='send_prepared'): ?>
 <p class="hr-exam-reschedule-note">A revised examination invitation is prepared but has not yet been sent. Review outgoing history before sending.</p>
 <form method="post" class="m5-form"><input type="hidden" name="_csrf_token" value="<?=$h(csrfToken())?>"><button class="m5-btn m5-btn-secondary" type="submit" name="form_action" value="hr_exam_send_prepared">Send Prepared Proposal</button></form>
 <?php elseif(($process['current_stage']??'')!=='hr_processing'||($exam&&$exam['result']!==null)): ?>
 <p class="hr-exam-reschedule-note">Examination rescheduling is unavailable because this hiring stage has been completed or is no longer active.</p>
 <?php else: ?>
 <p class="hr-exam-reschedule-note">No new rescheduling action is available for the latest invitation (<?=$h(str_replace('_',' ',$examStatus))?>, Outlook <?=$h(str_replace('_',' ',$examCommunicationState))?>). Check the latest message and applicant reply in Communications before taking further action.</p>
 <?php endif; ?>
 <p class="hr-exam-reschedule-note"><a href="<?=$h(BASE_URL)?>/communications/index.php?applicant=<?=(int)$process['applicant_id']?>&amp;view=outgoing">View examination invitation history</a></p>
</div><?php endif; ?>
<?php $legacyItineraryActions = trim(ob_get_clean()); $itineraryRescheduleActions = ''; ?>
<?php if ($showExamPanel): ?>
<?php $virtualStage=StageRescheduleAutomationService::EXAM_STAGE; $itineraryEmbedded=true; include __DIR__.'/virtual-arrangement.php'; unset($virtualStage,$itineraryEmbedded); ?>
<?php endif; ?>
<div class="fhs-itinerary-remaining">
<h4 class="fhs-itinerary-heading">Remaining recruitment schedule</h4>
<div class="fhs-itinerary-list">
<?php foreach ($it->labels() as $stage=>$label):$rec=$it->stage($processId,$stage);?>
<div class="fhs-itinerary-list-item">
<?php fhsItineraryAppointment($label,$rec,true,true); ?>
<?php $notice=$automation->latest($processId,$stage);if($notice):?>
<div class="fhs-itinerary-list-notice">
<p><strong>Latest rescheduling:</strong> <?=$h(fhsItineraryState($notice['state']))?> · Outlook <?=$h(fhsItineraryState($notice['communication_state']??'not prepared'))?>.</p>
<?php if(in_array($notice['state'],['awaiting_confirmation','unclear'],true)):?><p><strong>Proposed:</strong> <?=$h(fhsItineraryDate($notice['proposed_at']??null))?> — awaiting confirmation.</p><?php endif;?>
<?php if((!isset($isHR) || $isHR) && $automation->maySendNotice($notice,(int)getCurrentUserId()) && (!$notice['communication_state'] || $notice['communication_state']==='prepared')):?>
<form method="post" action="<?=$h(BASE_URL)?>/modules/module5-workflow/itinerary-action.php" class="m5-form fhs-itinerary-form">
<input type="hidden" name="_csrf_token" value="<?=$h(csrfToken())?>"><input type="hidden" name="process_id" value="<?=(int)$processId?>"><input type="hidden" name="request_id" value="<?=(int)$notice['request_id']?>"><input type="hidden" name="stage" value="<?=$h($stage)?>"><button class="m5-btn m5-btn-secondary" name="action" value="recover_notice">Send Pending Notification</button></form>
<?php endif;?>
<?php if(in_array($notice['communication_state'],['sending','uncertain'],true)):?><p class="fhs-itinerary-warning">Delivery unverified. Check Outlook Sent Items before taking further action.</p><?php endif;?>
</div><?php endif;?></div>
<?php endforeach;?>
</div></div>
<?php $itineraryRequests=$it->requests($processId); if($itineraryRequests): ?>
<details class="fhs-itinerary-history">
 <summary>Rescheduling history <span class="fhs-itinerary-meta"><?=count($itineraryRequests)?> records</span></summary>
 <div class="fhs-itinerary-list">
 <?php foreach($itineraryRequests as $r):?>
 <div class="fhs-itinerary-history-item">
  <div class="fhs-itinerary-notice-title"><strong><?=$h($automation->labels()[$r['stage']]??$r['stage'])?></strong><span class="fhs-itinerary-state"><?=$h(fhsItineraryState($r['status']))?></span></div>
  <p><?=$h($r['first_name'].' '.$r['last_name'])?> · Proposed <?=$h(fhsItineraryDate($r['proposed_at']))?></p>
  <p><strong>Reason:</strong> <?=$h($r['reason'])?></p>
 </div>
 <?php endforeach;?>
 </div>
</details>
<?php endif; ?>
<?php if ($itineraryRescheduleActions !== ''): ?>
<div class="fhs-itinerary-reschedule-box"><?= $itineraryRescheduleActions ?></div>
<?php endif; ?>
<?= $legacyItineraryActions ?>
<?php unset($itineraryRescheduleActions, $legacyItineraryActions); ?>
<?php endif;?></section>
