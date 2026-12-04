<?php
require_once __DIR__.'/../../services/RecruitmentResumptionService.php';
try{$remaining=RecruitmentResumptionService::remaining($db,$decisionId);$latest=RecruitmentResumptionService::latest($db,$decisionId);}catch(RuntimeException $e){?><div class="m5-alert m5-alert-danger"><?= $decisionEsc($e->getMessage()) ?></div><?php return;}
// Align the native fallback minimum with the shared 15-minute slots.
$resumeMin=(new DateTimeImmutable('@'.((intdiv(time(),900)+1)*900)))->setTimezone(new DateTimeZone('Asia/Manila'))->format('Y-m-d\TH:i');
$status=$latest?match($latest['communication_state']){'prepared'=>'Prepared — not sent','sending','uncertain'=>'Verify delivery in Communications',default=>match($latest['status']){'awaiting_confirmation'=>'Awaiting applicant confirmation','alternative_requested'=>'Applicant requested another schedule','conflict'=>'Schedule conflict — propose another date','unclear'=>'Unclear reply — review or re-invite','declined'=>'Invitation declined — review or suspend',default=>statusLabel($latest['status'])}}:'Awaiting re-invitation';
?>
<div class="phase3-decision-action">
 <h4 class="phase3-decision-heading">Re-invite Applicant</h4>
 <p class="phase3-decision-description">Resume from <?= $decisionEsc(reset($remaining)) ?>. Completed activities will not be repeated. New schedules become active only after the applicant confirms.</p>
 <div class="m5-info-grid"><div class="m5-info-item"><span class="m5-info-label">Remaining activities</span><span class="m5-info-value"><?= $decisionEsc(implode(' → ',$remaining)) ?></span></div><div class="m5-info-item"><span class="m5-info-label">Invitation status</span><span class="m5-info-value"><?= $decisionEsc($status) ?></span></div><?php if($latest):?><div class="m5-info-item"><span class="m5-info-label">Last proposed reporting time</span><span class="m5-info-value"><?= $decisionEsc(date('M j, Y g:i A',strtotime($latest['proposed_exam_at']))) ?> · <?= $decisionEsc($latest['proposed_venue']) ?></span></div><?php endif;?></div>
 <?php if($latest&&in_array($latest['communication_state'],['sending','uncertain'],true)):?>
 <p>Check the outgoing message history and Outlook Sent Items before retrying. No new invitation will be issued while delivery is uncertain.</p><a class="m5-btn m5-btn-secondary" href="<?= $decisionEsc(BASE_URL) ?>/communications/index.php">Communications</a>
 <?php else: ?>
 <div class="fhs-itinerary-reschedule-box">
 <form method="post" class="m5-form fhs-itinerary-form<?= $latest && $latest['communication_state']==='prepared' ? '' : ' fhs-itinerary-edit fhs-resumption-edit' ?>" data-validation-after-edit action="applicant-status.php?id=<?= $decisionId ?>&amp;mode=resume">
 <input type="hidden" name="_csrf_token" value="<?= $decisionEsc(csrfToken()) ?>"><input type="hidden" name="expected_stage" value="pending_resumption">
 <?php if($latest&&$latest['communication_state']==='prepared'):?>
 <button class="m5-btn m5-btn-primary" type="submit" name="resume_action" value="send_prepared">Send Prepared Invitation</button>
 <?php else: ?>
 <h4 class="fhs-itinerary-heading"><?= $latest ? 'Revise Proposed Schedule' : 'Arrange Resumption Schedule' ?></h4>
 <div class="m5-form-group"><label class="m5-label" for="resume-date">Recruitment date and reporting time *</label><input class="m5-input" type="datetime-local" id="resume-date" name="proposed_exam_at" data-schedule-picker data-schedule-stage="pending_resumption" data-schedule-process="<?= $decisionId ?>" data-schedule-mode="onsite" min="<?= $decisionEsc($resumeMin) ?>" step="900" required></div>
 <div class="m5-form-group"><label class="m5-label" for="resume-venue">Venue *</label><input class="m5-input" id="resume-venue" name="proposed_venue" placeholder="Enter recruitment venue" maxlength="255" value="<?= $decisionEsc($latest['proposed_venue']??'') ?>" required></div>
 <div class="fhs-itinerary-actions"><p class="fhs-itinerary-note">All remaining activities are checked before sending. The new itinerary takes effect only after applicant confirmation.</p><button class="m5-btn m5-btn-primary" type="submit" name="resume_action" value="send">Send <?= $latest?'New Proposal':'Re-invitation' ?></button></div>
 <?php endif; ?>
 </form></div><?php endif; ?>
</div>
