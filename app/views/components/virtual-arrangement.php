<?php
require_once __DIR__.'/../../services/StageRescheduleAutomationService.php';
$itineraryService = new RecruitmentItineraryService($db);
$virtualStage = $virtualStage ?? ($process['current_stage'] ?? '');
if (!empty($virtualHandleOnly)) {
    if ($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['form_action']??'')==='save_virtual_arrangement') {
        verifyCsrfToken($_POST['_csrf_token']??null);
        $_SESSION['flash_error']='Initial scheduling uses the confirmed itinerary. Use the direct rescheduling panel for changes.';
        header('Location: '.$_SERVER['PHP_SELF'].'?id='.(int)$processId);exit;
    }
    return;
}
require_once __DIR__.'/itinerary-presentation.php';
$reschedule=new StageRescheduleAutomationService($db);
$virtualRecord=$reschedule->arrangement($processId,$virtualStage);
$virtualLabel=$reschedule->labels()[$virtualStage]??'Recruitment Activity';
$latestNotice=$reschedule->latest($processId,$virtualStage);
$demoLockReason=$virtualStage==='teaching_demo' ? TeachingDemoRescheduleGuard::lockReason($db,$processId) : null;
$mayEdit=$reschedule->mayReschedule($processId,$virtualStage,(int)(getCurrentUserId()??0));
$h=static fn($value)=>htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');
?>
<section class="m5-card virtual-arrangement fhs-itinerary-panel<?= !empty($itineraryEmbedded) ? ' fhs-itinerary-embedded' : '' ?>">
 <div class="m5-card-header"><h3 class="m5-card-title"><?=$h($virtualLabel)?> — Recruitment Itinerary</h3></div>
 <h4 class="fhs-itinerary-heading">Current appointment</h4>
 <div class="fhs-itinerary-current">
  <?php fhsItineraryAppointment($virtualLabel, $virtualRecord, $virtualStage !== 'teaching_demo', (bool)($virtualRecord['scheduled_at'] ?? false)); ?>
 </div>
 <?php if (empty($virtualRecord['scheduled_at'])): ?><p class="fhs-itinerary-note">Time allocation is pending HR coordination.</p><?php endif; ?>
 <?php if ($virtualStage===StageRescheduleAutomationService::EXAM_STAGE && !$mayEdit): ?><p class="fhs-itinerary-note">Read-only unless you are the assigned evaluator and the examination is active with a confirmed invitation.</p><?php endif; ?>
 <?php if ($latestNotice): ?>
 <div class="fhs-itinerary-notice">
 <div class="fhs-itinerary-notice-title"><strong>Latest rescheduling update</strong><span class="fhs-itinerary-state"><?=$h(fhsItineraryState($latestNotice['state']))?></span></div>
 <?php if (in_array($latestNotice['state'],['awaiting_confirmation','unclear'],true)): ?>
 <p><strong>Proposed appointment:</strong> <?=$h(fhsItineraryDate($latestNotice['proposed_at']??null))?>. The current schedule remains in effect until confirmation.</p>
 <?php endif; ?>
 <p>Outlook: <?=$h(fhsItineraryState($latestNotice['communication_state']??'not prepared'))?>.</p>
 <?php if ($reschedule->maySendNotice($latestNotice,(int)getCurrentUserId()) && (!$latestNotice['communication_state'] || $latestNotice['communication_state']==='prepared')): ?>
 <form method="post" action="<?=$h(BASE_URL)?>/modules/module5-workflow/itinerary-action.php" class="m5-form fhs-itinerary-form">
  <input type="hidden" name="_csrf_token" value="<?=$h(csrfToken())?>"><input type="hidden" name="process_id" value="<?=(int)$processId?>"><input type="hidden" name="request_id" value="<?=(int)$latestNotice['request_id']?>"><input type="hidden" name="stage" value="<?=$h($virtualStage)?>"><button class="m5-btn m5-btn-secondary" name="action" value="recover_notice">Send Pending Schedule Notification</button>
 </form><?php endif;?>
 <?php if ($latestNotice['communication_state']==='uncertain' || $latestNotice['communication_state']==='sending'):?><p class="fhs-itinerary-warning">Delivery is unverified. Review Outlook Sent Items and Communications before retrying; the system will not resend automatically.</p><?php endif;?>
 </div>
 <?php endif;?>
 <?php ob_start(); ?>
 <?php if ($demoLockReason!==null && ($process['current_stage']??'')==='teaching_demo' && $virtualRecord && $virtualRecord['scheduled_at']): ?>
 <p class="fhs-itinerary-note fhs-itinerary-warning" role="status"><?=$h($demoLockReason)?></p>
 <div class="m5-form fhs-itinerary-form fhs-itinerary-edit virtual-arrangement-locked" aria-label="Teaching Demo rescheduling disabled">
  <h4 class="fhs-itinerary-heading">Reschedule appointment</h4>
  <div class="m5-form-group"><label class="m5-label">Revised date and time</label><div class="fhs-schedule-picker"><div class="fhs-schedule-picker-fields"><label class="fhs-schedule-field">Date<input type="date" disabled></label><label class="fhs-schedule-field">Start time<input type="time" disabled></label></div></div></div>
  <div class="m5-form-group"><label class="m5-label" for="fhs-locked-reason">Reason for schedule change (internal record)</label><textarea id="fhs-locked-reason" class="m5-input" rows="2" disabled></textarea></div>
  <div class="fhs-itinerary-actions"><button type="button" class="m5-btn m5-btn-primary" disabled>Reschedule &amp; Notify Applicant</button></div>
 </div>
 <?php endif; ?>
 <?php $blockingNotice=$virtualStage===StageRescheduleAutomationService::EXAM_STAGE?$reschedule->latest($processId):$latestNotice; ?>
 <?php if ($mayEdit && $virtualRecord && $virtualRecord['scheduled_at'] && $virtualRecord['arrangement_status']==='scheduled' && !($blockingNotice && (in_array($blockingNotice['state'],['awaiting_confirmation','unclear'],true) || ($blockingNotice['state']==='applied' && (!$blockingNotice['communication_state'] || in_array($blockingNotice['communication_state'],['prepared','sending','uncertain'],true)))))): ?>
 <form method="post" action="<?=$h(BASE_URL)?>/modules/module5-workflow/itinerary-action.php" class="m5-form fhs-itinerary-form fhs-itinerary-edit" data-validation-after-edit>
  <input type="hidden" name="_csrf_token" value="<?=$h(csrfToken())?>"><input type="hidden" name="process_id" value="<?=(int)$processId?>"><input type="hidden" name="stage" value="<?=$h($virtualStage)?>">
  <h4 class="fhs-itinerary-heading">Reschedule appointment</h4>
  <div class="m5-form-group"><label class="m5-label" for="fhs-revised-at">Revised date and time</label><input id="fhs-revised-at" type="datetime-local" name="scheduled_at" data-schedule-picker data-schedule-stage="<?=$h($virtualStage)?>" data-schedule-process="<?=(int)$processId?>" data-schedule-mode="<?=$h($virtualRecord['arrangement_mode']??'onsite')?>" data-schedule-venue="<?=$h($virtualRecord['venue']??'')?>" class="m5-input" required></div>
  <div class="m5-form-group"><label class="m5-label" for="fhs-revised-reason">Reason for schedule change (internal record)</label><textarea id="fhs-revised-reason" name="reason" class="m5-input" rows="2" placeholder="Enter the reason for changing this appointment..." required maxlength="2000"></textarea></div>
  <div class="fhs-itinerary-actions">
   <p class="fhs-itinerary-note">Same-day changes take effect immediately. A new date requires applicant confirmation. The applicant is notified automatically.</p>
   <button class="m5-btn m5-btn-primary" name="action" value="reschedule">Reschedule &amp; Notify Applicant</button>
  </div>
 </form>
 <?php endif;?>
 <?php $itineraryRescheduleActions = trim(ob_get_clean()); ?>
 <?php if (empty($itineraryEmbedded)): ?>
 <?php $laterStages = array_slice($reschedule->labels(), array_search($virtualStage, array_keys($reschedule->labels()), true) + 1, null, true); ?>
 <?php if ($laterStages): ?>
 <div class="fhs-itinerary-remaining">
  <h4 class="fhs-itinerary-heading">Remaining recruitment schedule</h4>
  <div class="fhs-itinerary-list">
   <?php foreach ($laterStages as $laterStage=>$laterLabel): ?>
    <?php fhsItineraryAppointment($laterLabel, $itineraryService->stage($processId,$laterStage)); ?>
   <?php endforeach; ?>
  </div>
 </div>
 <?php endif; ?>
 <?php if ($itineraryRescheduleActions !== ''): ?>
 <div class="fhs-itinerary-reschedule-box"><?= $itineraryRescheduleActions ?></div>
 <?php endif; unset($itineraryRescheduleActions); ?>
 <?php endif; ?>
</section>
