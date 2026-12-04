<?php
$selected=array_map('intval',array_column($programHeads,'id'));
$eligible=Phase2Policy::eligible($db,'demo_evaluate');
$choices=[];foreach(array_merge($programHeads,$eligible) as $person)$choices[(int)$person['id']]=$person;
?>
<details class="m5-card m5-evaluator-panel" <?=isset($_GET['panel']) || (($_POST['form_action']??'')==='panel') ? 'open' : ''?>><summary><strong>Manage evaluator panel (<?=count($selected)+count($guestSlots)?> assigned / <?=$requiredEvaluations?> required)</strong></summary>
<p class="m5-panel-intro">Keep the three-person panel whenever possible. Select substitutes who actually observed the demo. The selected count is the required number of submissions. Submitted evaluations cannot be removed.</p>
<form method="post" class="m5-form"><input type="hidden" name="_csrf_token" value="<?=htmlspecialchars(csrfToken(),ENT_QUOTES)?>"><input type="hidden" name="form_action" value="panel">
<div class="m5-evaluator-choices">
<?php foreach($choices as $id=>$person): $done=isset($evaluationByUser[$id]); $authorized=Phase2Policy::can($db,$id,'demo_evaluate'); ?>
<div class="m5-info-item m5-evaluator-choice"><label><input type="checkbox" name="members[]" value="<?=$id?>" <?=in_array($id,$selected,true)?'checked':''?> <?=$done||!$authorized?'disabled':''?>> <?=htmlspecialchars($person['first_name'].' '.$person['last_name'].' — '.$person['role_name'])?><?=$done?' (submitted)':(!$authorized?' (unavailable)':'')?></label><?php if($done):?><input type="hidden" name="members[]" value="<?=$id?>"><?php endif;?></div>
<?php endforeach; ?>
</div>
<div class="guest-panel-section m5-info-item">
    <?php $guestDone=count(array_filter($guestSlots,static fn($g)=>!empty($g['evaluation_id']))); $guestCount=count($guestSlots); $guestLink=$guestSlots[0]??null; ?>
    <strong>Guest evaluators (non-system users)</strong>
    <div data-guest-count><label for="guest-count">Number of guest evaluators</label><input id="guest-count" class="m5-input" type="number" name="guest_count" min="<?=$guestDone?>" max="<?=max(GuestDemoPanel::MAX_GUESTS,$guestDone)?>" step="1" value="<?=min($guestCount,max(GuestDemoPanel::MAX_GUESTS,$guestDone))?>" required <?=$guestDone>GuestDemoPanel::MAX_GUESTS?'readonly':''?> inputmode="numeric"></div>
    <small>Maximum of <?=GuestDemoPanel::MAX_GUESTS?> guest evaluators. Enter 0 if no guests are needed.</small>
    <?php if($guestCount>GuestDemoPanel::MAX_GUESTS): ?><small>Existing submitted evaluations are preserved. Saving this panel removes excess unused guest slots.</small><?php endif; ?>
    <small>Save the panel to generate one shared link for all assigned guests. No account or email is required.</small>
    <?php if($guestCount): ?>
        <div class="guest-panel-results">
        <strong>Guest submissions: <?=$guestDone?> / <?=$guestCount?></strong>
        <?php foreach($guestSlots as $index=>$guest): if(!$guest['evaluation_id'])continue; ?><small><?=htmlspecialchars($guest['guest_evaluator_name'],ENT_QUOTES,'UTF-8')?> — Submitted</small><?php endforeach; ?>
        <?php if($guestDone<$guestCount): ?>
            <?php if(!$guestLink['is_expired']): ?><div class="guest-link-row"><input class="m5-input" type="text" readonly aria-label="Shared guest evaluation link" value="<?=htmlspecialchars(GuestDemoPanel::url($guestLink['token']),ENT_QUOTES)?>"><button type="button" class="m5-btn m5-btn-secondary" data-copy-guest>Copy link</button></div><small>Share this same link privately with all guest evaluators. Expires <?=htmlspecialchars(date('M j, Y · g:i A',strtotime($guestLink['expires_at'])))?>.</small><?php else: ?><small>The shared link has expired. Save the panel to renew it.</small><?php endif; ?>
            <label class="guest-renew"><input type="checkbox" name="renew_guest_link" value="1"> Generate a new shared link on save (invalidates the previous link)</label>
        <?php else: ?><small>All assigned guest evaluations have been submitted. The link is closed.</small><?php endif; ?>
        </div>
    <?php endif; ?>
</div>
<div class="m5-form-group"><label class="m5-label" for="p2-panel-reason">Reason for assignment / adjustment</label><textarea name="reason" id="p2-panel-reason" class="m5-input" rows="3" maxlength="2000" required></textarea></div><div class="m5-actions"><button type="submit" class="m5-btn m5-btn-primary">Save Panel</button></div></form></details>
