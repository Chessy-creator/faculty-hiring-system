<?php
/** Shared HR invitation monitor. Caller supplies $invitationRows and $invitationSource. */
require_once __DIR__.'/../../services/InvitationActionService.php';
$invitationRows=$invitationRows??[];$invitationSource=$invitationSource??'intake';
$ivh=static fn($value)=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$attention=0;foreach($invitationRows as $ivRow)if(InvitationActionService::describe($ivRow)['filter']==='action')$attention++;
?>
<section class="inv-monitor" aria-label="Invitation monitoring">
 <header class="inv-monitor-header"><div><h2>Recruitment Invitation Monitoring</h2><p>Responses are checked during Outlook synchronization. Use the suggested action for the latest invitation; completed recruitment stages remain protected.</p></div><span class="inv-monitor-total"><?= $attention ?> need attention</span></header>
 <?php if(!$invitationRows):?><p class="inv-monitor-empty">No tracked recruitment invitations are available yet. Register and invite an applicant from Intake to start automatic confirmation tracking.</p>
 <?php else: ?>
 <div class="inv-monitor-tools"><label>Filter invitations<select data-inv-filter><option value="all">All invitations</option><option value="action">Needs HR action</option><option value="awaiting">Awaiting reply</option><option value="confirmed">Confirmed</option><option value="complete">Completed / history</option></select></label><label>Find applicant<input type="search" data-inv-search placeholder="Search name, email or process"></label></div>
 <div class="inv-monitor-list" data-inv-list>
 <?php foreach($invitationRows as $iv):$detail=InvitationActionService::describe($iv);$invId=(int)$iv['id'];$when=(string)$iv['proposed_exam_at'];$linkedIntake=(int)($iv['intake_id']??0);$applicant=(int)($iv['applicant_id']??0);$historyUrl=BASE_URL.'/communications/index.php?applicant='.$applicant.'&view=outgoing';?>
 <article class="inv-monitor-item" data-inv-item data-inv-status="<?= $ivh($detail['filter']) ?>" data-inv-key="<?= $ivh(strtolower(($iv['applicant_name']??'').' '.($iv['recipient']??'').' '.$iv['hiring_process_id'].' '.($iv['reply_excerpt']??''))) ?>">
  <div class="inv-monitor-person"><div><strong><?= $ivh(trim((string)($iv['applicant_name']??''))?:$iv['recipient']) ?></strong><?php if(trim((string)($iv['applicant_name']??''))!==''):?><div class="inv-monitor-meta"><?= $ivh($iv['recipient']) ?></div><?php endif;?><div class="inv-monitor-meta">Process #<?= (int)$iv['hiring_process_id'] ?> · Proposed: <?= $ivh(date('M j, Y g:i A',strtotime($when))) ?> · <?= $ivh($iv['proposed_venue']) ?></div><?php if(!empty($iv['confirmed_exam_at'])&&$iv['status']!=='confirmed'):?><div class="inv-monitor-meta">Existing confirmed schedule: <?= $ivh(date('M j, Y g:i A',strtotime($iv['confirmed_exam_at']))) ?> (retained pending acceptance)</div><?php endif;?></div><span class="inv-monitor-badge inv-monitor-badge-<?= $ivh($detail['filter']) ?>"><?= $ivh($detail['status']) ?></span></div>
  <div class="inv-monitor-bottom"><div class="inv-monitor-reply"><?php if(trim((string)($iv['reply_excerpt']??''))!==''):?><details><summary>Latest applicant reply</summary><p><?= $ivh(mb_substr((string)$iv['reply_excerpt'],0,1000)) ?></p></details><?php else: ?><span>Last invitation <?= $iv['sent_at']?$ivh($iv['sent_at']):'not sent yet' ?> · No classified reply</span><?php endif;?></div>
   <div class="inv-monitor-actions">
    <?php if($detail['action']==='manage_resumption'):?><a href="<?= $ivh(BASE_URL) ?>/modules/module5-workflow/applicant-status.php?id=<?= (int)$iv['hiring_process_id'] ?>#workflow-applicant-decision" class="inv-monitor-primary inv-monitor-workflow-link">Manage Resumption</a>
    <?php elseif($detail['action']==='manage_workflow'):?><a href="<?= $ivh(BASE_URL) ?>/modules/module5-workflow/hr-review.php?id=<?= (int)$iv['hiring_process_id'] ?>#workflow-schedule" class="inv-monitor-primary inv-monitor-workflow-link">View Examination Itinerary</a>
    <?php elseif(in_array($detail['action'],['resend','send_prepared'],true)):?><form method="post" class="inv-monitor-action-form"><input type="hidden" name="_csrf_token" value="<?= $ivh(csrfToken()) ?>"><input type="hidden" name="invitation_id" value="<?= $invId ?>"><button type="submit" name="action" value="<?= $detail['action']==='resend'?'invitation_resend':'invitation_send_prepared' ?>" class="inv-monitor-primary"><?= $ivh($detail['label']) ?></button></form>
    <?php elseif(in_array($detail['action'],['propose','reinvite'],true)):?><details class="inv-monitor-proposal"><summary class="inv-monitor-primary"><?= $ivh($detail['label']) ?></summary><form method="post" class="inv-monitor-date-form"><input type="hidden" name="_csrf_token" value="<?= $ivh(csrfToken()) ?>"><input type="hidden" name="invitation_id" value="<?= $invId ?>"><label>New date / reporting time<input type="datetime-local" data-schedule-picker data-schedule-stage="hr_examination" data-schedule-process="<?= (int)$iv['hiring_process_id'] ?>" name="proposed_exam_at" required></label><label>Venue<input name="proposed_venue" maxlength="255" value="<?= $ivh($iv['proposed_venue']) ?>" required></label><p><?= $detail['action']==='reinvite'?'The previous proposed date has passed. Select a future date for the new invitation; the applicant must accept before an examination is scheduled.':(!empty($iv['confirmed_exam_at'])?'The confirmed itinerary remains until the applicant accepts this proposal.':'The applicant must accept before an examination is scheduled.') ?></p><button class="inv-monitor-primary" type="submit" name="action" value="invitation_propose"><?= $detail['action']==='reinvite'?'Send Re-invitation':'Send Revised Proposal' ?></button></form></details>
    <?php endif; ?>
    <a href="<?= $ivh($historyUrl) ?>" class="inv-monitor-secondary">History</a>
    <?php if($linkedIntake && !in_array($invitationSource,['intake-detail','web-detail'],true)):?><a href="<?= $ivh(BASE_URL) ?>/intake/index.php?id=<?= $linkedIntake ?>" class="inv-monitor-secondary">Intake record</a><?php endif; ?>
   </div>
  </div>
 </article>
 <?php endforeach; ?>
 </div><p class="inv-monitor-empty" data-inv-empty hidden>No invitations match this filter.</p>
 <?php endif; ?>
</section>
