<?php
require_once __DIR__.'/../../services/Phase2Policy.php';
if(!isset($db,$processId,$process)||!Phase2Policy::can($db,(int)getCurrentUserId(),'bypass')||!in_array($process['current_stage'],['teaching_demo','program_head_initial_interview'],true))return;
?>
<details class="m5-card m5-bypass-panel"><summary><strong>Bypass hiring stage (exception)</strong></summary>
<p class="m5-panel-intro">Use only when a stage is unnecessary or cannot reasonably be conducted. A bypass is not a passing evaluation.</p>
<form method="post" action="phase2-bypass.php" class="m5-form">
<input type="hidden" name="_csrf_token" value="<?=htmlspecialchars(csrfToken(),ENT_QUOTES)?>"><input type="hidden" name="process_id" value="<?=(int)$processId?>"><input type="hidden" name="from_stage" value="<?=htmlspecialchars($process['current_stage'],ENT_QUOTES)?>">
<div class="m5-form-group"><label class="m5-label" for="p2-destination">Proceed directly to</label><select id="p2-destination" name="destination" class="m5-input" required><option value="">Select destination</option><?php if($process['current_stage']==='teaching_demo'):?><option value="program_head_initial_interview">Program Head Interview — skip teaching demo</option><option value="academic_head_interview">Academic Head Interview — skip demo and PH interview</option><?php else:?><option value="academic_head_interview">Academic Head Interview — skip PH interview</option><?php endif;?></select></div>
<div class="m5-form-group"><label class="m5-label" for="p2-bypass-reason">Required justification</label><textarea id="p2-bypass-reason" name="reason" rows="3" maxlength="2000" class="m5-input" required></textarea></div>
<label class="m5-bypass-confirm"><input type="checkbox" name="confirm" value="1" required> I confirm that the selected stages will be bypassed, not marked as passed. Pending affected appointments will be cancelled.</label>
<div class="m5-actions"><button class="m5-btn m5-btn-secondary" type="submit">Confirm Bypass</button></div></form></details>
