<?php
// Presentation only. The caller and HRExamService retain authorization and workflow rules.
$examRecorded = $exam && $exam['result'] !== null;
$examStageCurrent = $process['current_stage'] === 'hr_processing';
$examRegistered = $exam && $exam['approved_at'];
$examScheduled = !empty($exam['scheduled_at']);
$examInvitationLabel = ucfirst(str_replace('_', ' ', (string)($invitationConfirmation['status'] ?? 'Not proposed')));
$examResultLabel = $examRecorded ? ($exam['result'] === 'passed' ? 'Pass' : ($exam['result'] === 'failed' ? 'Fail' : ucfirst((string)$exam['result']))) : '';
$block = null;
if ($examStageCurrent && $examRegistered && !$examRecorded && $canEvaluate && $examScheduled) {
    $block = ExamEvaluatorPolicy::blockReason($db, $processId, $exam['scheduled_at']);
}
?>
<div class="m5-card fhs-exam-panel">
    <div class="m5-card-header"><h3 class="m5-card-title">Faculty Examination &amp; Results</h3></div>
    <div class="fhs-exam-summary">
        <div><span class="fhs-exam-meta"><?= $examRecorded ? 'Recorded examination evaluator' : 'Assigned examination evaluator' ?></span><strong><?= htmlspecialchars($examRecorded ? ($recordedEvaluator ?: 'Historical evaluator unavailable') : $evaluatorName) ?></strong></div>
        <div><span class="fhs-exam-meta">Invitation status</span><span class="fhs-exam-status <?= ($invitationConfirmation['status'] ?? '') === 'confirmed' ? 'fhs-exam-status--pass' : '' ?>"><?= htmlspecialchars($examInvitationLabel) ?></span></div>
        <div><span class="fhs-exam-meta">Examination schedule</span><strong><?= $examScheduled ? htmlspecialchars(formatDate($exam['scheduled_at'], 'F j, Y · g:i A')) : 'Not scheduled' ?></strong></div>
        <div><span class="fhs-exam-meta">Venue</span><strong><?= htmlspecialchars((string)($exam['venue'] ?? '') ?: 'Not specified') ?></strong></div>
    </div>
    <div class="fhs-exam-context">
        <?php if (!$canEvaluate): ?><span class="fhs-exam-meta">Read-only examination results</span><?php endif; ?>
        <?php if ($examStageCurrent && $examRegistered && !$examRecorded && $canEvaluate && $examScheduled): ?><a href="#workflow-schedule" data-workflow-tab-link="schedule">Manage examination schedule</a><?php endif; ?>
        <?php if ($isHR): ?><a href="<?= htmlspecialchars(BASE_URL) ?>/communications/index.php?applicant=<?= (int)$process['applicant_id'] ?>&amp;process=<?= $processId ?>">View official Outlook correspondence and delivery history</a><?php endif; ?>
    </div>
    <?php if ($canAssignExam): ?>
        <form method="post" class="m5-form fhs-exam-section fhs-exam-assign" data-validation-after-edit>
            <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
            <input type="hidden" name="form_action" value="assign_exam_evaluator">
            <h4>Examination evaluator assignment</h4>
            <div class="fhs-exam-assign-row">
                <div class="m5-form-group"><label class="m5-label" for="exam-evaluator">Examination evaluator</label>
                <select id="exam-evaluator" name="evaluator_id" class="m5-input" required>
                    <option value="default" <?= $examSetting['evaluator_id']===null?'selected':'' ?>>IT Program Head (default) — <?= htmlspecialchars(ExamEvaluatorPolicy::name($db,ExamEvaluatorPolicy::defaultId($db))) ?></option>
                    <?php foreach(ExamEvaluatorPolicy::eligible($db) as $person): ?><option value="<?= (int)$person['id'] ?>" <?= (int)$examSetting['evaluator_id']===(int)$person['id']?'selected':'' ?>><?= htmlspecialchars(trim($person['first_name'].' '.$person['last_name']).($person['departments']?' — '.$person['departments']:'')) ?></option><?php endforeach; ?>
                </select></div>
                <button class="m5-btn m5-btn-primary" type="submit">Save Evaluator</button>
            </div>
            <p class="fhs-exam-meta">Applies only to this applicant. HR sets the initial schedule; the assigned evaluator manages subsequent examination changes.</p>
        </form>
    <?php endif; ?>
    <?php if($examConflicts): ?><div class="m5-alert m5-alert-danger fhs-exam-section"><strong>Scheduling conflict — assigned evaluator must review.</strong><p>The assigned evaluator has another recruitment activity within 60 minutes. Existing schedules have not been changed.</p><?php foreach($examConflicts as $conflict): ?><p>Process #<?= (int)$conflict['other_process'] ?> — <?= htmlspecialchars(str_replace('_',' ',$conflict['other_stage'])) ?> · <?= htmlspecialchars($conflict['other_at']) ?></p><?php endforeach; ?></div><?php endif; ?>

    <?php if ($examRecorded): ?>
        <section class="fhs-exam-section" aria-label="Recorded examination result">
            <h4>Recorded examination result</h4>
            <div class="fhs-exam-summary fhs-exam-recorded">
                <div><span class="fhs-exam-meta">Numeric score</span><strong class="fhs-exam-score"><?= htmlspecialchars((string)($exam['score'] ?? 'Not recorded')) ?></strong></div>
                <div><span class="fhs-exam-meta">Result</span><span class="fhs-exam-status <?= $exam['result'] === 'passed' ? 'fhs-exam-status--pass' : ($exam['result'] === 'failed' ? 'fhs-exam-status--fail' : '') ?>"><?= htmlspecialchars($examResultLabel) ?></span></div>
                <div><span class="fhs-exam-meta">Evaluated at</span><strong><?= !empty($exam['evaluated_at']) ? htmlspecialchars(formatDate($exam['evaluated_at'], 'M j, Y · g:i A')) : 'Not recorded' ?></strong></div>
            </div>
            <div class="fhs-exam-remarks"><span class="fhs-exam-meta">Internal remarks / Reason for rejection</span><p><?= trim((string)($exam['remarks'] ?? '')) !== '' ? nl2br(htmlspecialchars((string)$exam['remarks'])) : 'No remarks recorded.' ?></p></div>
            <p class="fhs-exam-meta">This result cannot be submitted twice.</p>
        </section>
    <?php endif; ?>
    <?php if ($evidence): ?>
        <section class="fhs-exam-section"><h4>Examination evidence</h4><div class="fhs-exam-files">
            <?php foreach($evidence as $file): ?><a class="fhs-exam-file" href="hr-exam-evidence.php?id=<?= (int)$file['id'] ?>&amp;process=<?= $processId ?>" target="_blank" rel="noopener"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M8 13h8M8 17h6"/></svg><span><?= htmlspecialchars($file['original_name']) ?></span><span class="fhs-exam-meta">View file</span></a><?php endforeach; ?>
        </div></section>
    <?php endif; ?>

    <?php if ($examStageCurrent): ?>
        <?php if (!$examRegistered): ?>
            <p class="fhs-exam-notice">This applicant needs an active official registration before an examination invitation can be prepared.</p>
        <?php elseif (!$examRecorded): ?>
            <?php if (!$examScheduled): ?><p class="fhs-exam-notice">Officially registered — eligible for an examination invitation. HR arranges the initial recruitment schedule through Communications.</p><?php endif; ?>
            <?php if ($block): ?><p class="m5-alert m5-alert-secondary fhs-exam-section"><?= htmlspecialchars($block) ?></p><?php endif; ?>
            <?php if ($canEvaluate && $examScheduled && empty($block)): ?>
                <form method="post" enctype="multipart/form-data" class="m5-form fhs-exam-section fhs-exam-result-form" data-validation-after-edit>
                    <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>"><input type="hidden" name="form_action" value="result">
                    <h4>Record examination result</h4>
                    <div class="fhs-exam-field-grid">
                        <div class="m5-form-group"><label class="m5-label" for="exam-score">Numeric score</label><input id="exam-score" class="m5-input" type="number" min="0" step="0.01" name="score" placeholder="Enter score" required></div>
                        <div class="m5-form-group"><label class="m5-label" for="exam-result">Examination result</label><select id="exam-result" class="m5-input" name="result" required><option value="">Choose result</option><option value="passed">Pass</option><option value="failed">Fail</option></select></div>
                    </div>
                    <div class="m5-form-group fhs-exam-upload" data-exam-upload>
                        <label class="m5-label" for="exam-evidence">Examination evidence <span class="fhs-exam-optional">(optional)</span></label>
                        <div class="fhs-exam-drop" data-exam-drop>
                            <div class="fhs-exam-upload-copy" aria-hidden="true"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M12 16V4m-5 5 5-5 5 5M4 16v4a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-4"/></svg><strong>Choose a file or drag and drop</strong><span class="fhs-exam-meta" data-exam-file-name>No file selected</span></div>
                            <input id="exam-evidence" class="m5-input" type="file" accept=".pdf,.jpg,.jpeg,.png,.webp" name="evidence" aria-describedby="exam-evidence-help">
                        </div>
                        <div class="fhs-exam-upload-footer"><small id="exam-evidence-help" class="fhs-exam-meta">PDF, JPG, PNG or WebP · Maximum 10 MB</small><button type="button" class="m5-btn m5-btn-secondary fhs-exam-remove" data-exam-remove hidden>Remove file</button></div>
                        <span class="fhs-exam-sr-only" role="status" data-exam-file-status></span><small class="fhs-exam-drop-error" role="alert" data-exam-drop-error hidden></small>
                    </div>
                    <div class="m5-form-group"><label class="m5-label" for="phase3-hr-remarks">Internal remarks / Reason for rejection</label><textarea id="phase3-hr-remarks" class="m5-input" name="remarks" rows="3" data-phase3-reason="result" data-phase3-reject="failed" maxlength="4000" placeholder="Enter examination remarks..." aria-describedby="exam-remarks-help"></textarea><small id="exam-remarks-help" class="fhs-exam-meta">A reason for rejection is required when the result is Fail.</small></div>
                    <div class="fhs-exam-actions">
                        <div class="fhs-exam-outcomes"><p><strong class="fhs-exam-pass-text">Pass</strong> — Proceed to Teaching Demonstration.</p><p><strong class="fhs-exam-fail-text">Fail</strong> — Close the application and notify the applicant via Outlook.</p><p class="fhs-exam-meta">The recorded result cannot be changed here after finalization.</p></div>
                        <button class="m5-btn m5-btn-primary" type="submit">Save Result &amp; Finalize Stage</button>
                    </div>
                </form>
            <?php endif; ?>
        <?php elseif ($canEvaluate): ?>
            <form method="post" class="m5-form fhs-exam-section" data-validation-after-edit><input type="hidden" name="_csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>"><input type="hidden" name="form_action" value="proceed">
                <h4>Finalize previously recorded result</h4><p class="fhs-exam-meta">This previously recorded result may be finalized once by the assigned evaluator; no historical applicant email will be sent automatically.</p>
                <div class="m5-form-group"><label class="m5-label" for="exam-progression-remarks">Workflow progression remarks</label><textarea id="exam-progression-remarks" class="m5-input" name="remarks" rows="3" required></textarea></div>
                <div class="fhs-exam-actions"><button class="m5-btn m5-btn-primary" type="submit">Finalize Previously Recorded Result</button></div>
            </form>
        <?php endif; ?>
    <?php elseif (!$examRecorded): ?><p class="fhs-exam-notice">No examination result is recorded for this hiring stage.</p><?php endif; ?>
            <?php if ($exam && $exam['result'] === 'failed'): ?>
                <section class="fhs-exam-section fhs-exam-notification"><h4>Examination failure notification</h4>
                <?php if ($examMailIntent === null): ?>
                    <p>Historical result: no automatic failure-notification intent was recorded. Review existing Communications history; no new message will be sent from this examination.</p>
                <?php elseif ($examMail): ?>
                    <p>Official Outlook notice #<?= (int)$examMail['id'] ?> — <strong><?= htmlspecialchars(str_replace('_', ' ', (string)$examMail['state'])) ?></strong>
                    <?php if ($examMail['state'] === 'sent_to_graph'): ?> (accepted by Microsoft Graph; final delivery is not guaranteed).<?php endif; ?></p>
                    <?php if (in_array($examMail['state'], ['uncertain', 'sending', 'failed'], true)): ?>
                        <p>Check Outlook Sent Items and Communications before any manual action. Automatic resend is disabled for this state.</p>
                    <?php endif; ?>
                <?php else: ?>
                    <p>Final decision recorded. The official exam-failure notice has not yet been prepared. Activate the examination-unsuccessful template if necessary.</p>
                <?php endif; ?>
                <?php if ($isHR && $examMailRecoverable && $process['current_stage'] === 'denied'): ?>
                    <form method="post" class="m5-form">
                        <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
                        <input type="hidden" name="form_action" value="retry_exam_notification">
                        <button class="m5-btn m5-btn-secondary">Send Pending Examination Notice</button>
                    </form>
                <?php endif; ?>
            </section>
            <?php endif; ?>
            <?php if ($demoReschedules): ?><details class="fhs-exam-section fhs-exam-history"><summary>Demonstration reschedule history</summary><?php foreach($demoReschedules as $change): ?><p><?= htmlspecialchars($change['old_schedule'].' → '.$change['new_schedule'].' | '.$change['reason'].' | '.$change['first_name'].' '.$change['last_name']) ?></p><?php endforeach; ?></details><?php endif; ?>

</div>
