                <form method="post" class="m5-form" data-validation-after-edit>
                    <?php if(!empty($guestMode)): ?><input type="hidden" name="form_action" value="submit"><input type="hidden" name="guest_name" value="<?=htmlspecialchars($confirmedName??'',ENT_QUOTES,'UTF-8')?>"><input type="hidden" name="name_proof" value="<?=htmlspecialchars($nameProof??'',ENT_QUOTES,'UTF-8')?>"><?php endif; ?>
                    <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">

                    <?php if(!empty($guestMode)): ?><fieldset class="guest-rubric-fieldset" <?=empty($confirmedName)?'disabled':''?>><?php endif; ?>
                    <div class="m5-demo-paper-header">
                        <div class="m5-demo-paper-title"><strong class="m5-demo-sti-wordmark">STI</strong><div><h3>DEMO TEACHING FORM</h3><small>FSD-2003-004 &middot; Faculty Recruitment</small></div></div>
                        <div class="m5-demo-paper-details">
                            <div><span>Name of Applicant</span><strong><?= htmlspecialchars(trim(($process['first_name'] ?? '') . ' ' . ($process['last_name'] ?? ''))) ?></strong></div>
                            <div><?php if(!empty($guestMode)): ?><span>Name of Evaluator</span><strong><?=htmlspecialchars($confirmedName?:'Enter your name above',ENT_QUOTES,'UTF-8')?></strong><?php else: ?><span>Name of Evaluator</span><strong><?= htmlspecialchars(trim((string)($_SESSION['user']['first_name'] ?? '') . ' ' . (string)($_SESSION['user']['last_name'] ?? '')) ?: (string)($_SESSION['user']['name'] ?? 'Current Evaluator')) ?></strong><?php endif; ?></div>
                            <div><span>Course / Description</span><strong><?= htmlspecialchars($demo['subject_name'] ?: 'Applicant-selected topic') ?></strong></div>
                            <div><span>Signature</span><strong>Not collected electronically</strong></div>
                            <div><span>STI School</span><strong>MARIKINA</strong></div>
                            <div><span>Final Rating</span><strong>Computed through institutional EVAL/TEMP</strong></div>
                            <div><span>Date of Demo</span><strong><?= htmlspecialchars(date('F j, Y', strtotime($demo['scheduled_at']))) ?></strong></div>
                        </div>
                    </div>
                    <div class="m5-demo-rating-guide" id="m5-demo-rating-guide">
                        <strong>Criteria for Rating</strong>
                        <div class="m5-demo-rating-guide-grid"><span><b>5</b> Excellent</span><span><b>4</b> Exceeds requirements</span><span><b>3</b> Meets requirements most of the time</span><span><b>2</b> Meets minimum requirements sometimes</span><span><b>1</b> Does not meet requirements</span><span><b>N/A</b> Not applicable</span></div>
                        <p><strong>IMPORTANT:</strong> Do not rate a criterion that was not demonstrated; select N/A instead. The official form leaves the rating cells blank for N/A. Criteria ratings are inputs to the institutional EVAL/TEMP worksheet; the system's normalized score is not its official final rating.</p>
                    </div>
                    <section class="m5-demo-scoring" aria-labelledby="m5-scoring-heading">
                        <div class="m5-demo-scoring-heading"><h4 id="m5-scoring-heading">Evaluation Criteria</h4><span class="m5-demo-scoring-count" id="m5-demo-score-count" aria-live="polite">0 / <?= count($criteria) ?> rated</span></div>
                        <div class="m5-demo-progress-track" role="progressbar" aria-label="Criteria rated" aria-valuemin="0" aria-valuemax="<?= count($criteria) ?>" aria-valuenow="0" id="m5-demo-score-progress"><div class="m5-demo-progress-fill" id="m5-demo-score-fill"></div></div>

                        <div class="m5-demo-form-table-scroll">
                            <table class="m5-demo-form-table" aria-describedby="m5-demo-rating-guide">
                                <thead><tr><th scope="col">EVALUATION CRITERIA</th><th scope="col">5</th><th scope="col">4</th><th scope="col">3</th><th scope="col">2</th><th scope="col">1</th><th scope="col">N/A</th></tr></thead>
                                <?php foreach ($criterionGroups as $group): ?>
                                    <tbody>
                                        <tr class="m5-demo-group"><th scope="rowgroup" colspan="7"><?= htmlspecialchars($group['label']) ?></th></tr>
                                        <?php foreach ($group['rows'] as $crit): $criterionId = (int)$crit['id']; $chosen = is_array($_POST['scores']??null) && is_scalar($_POST['scores'][$criterionId] ?? null) ? (string)$_POST['scores'][$criterionId] : ''; ?>
                                            <tr class="m5-demo-criterion-row" data-demo-criterion>
                                                <th scope="row"><?= htmlspecialchars($crit['name']) ?><?php if(!empty($crit['rubric_category']) && !empty($crit['description'])): ?><small class="rubric-criterion-description"><?=htmlspecialchars($crit['description'])?></small><?php endif;?></th>
                                                <?php foreach (['5','4','3','2','1','NA'] as $rating): ?>
                                                    <td><label class="m5-demo-rate-choice"><input type="radio" class="m5-demo-score-input" name="scores[<?= $criterionId ?>]" value="<?= $rating ?>" required aria-label="<?= htmlspecialchars($crit['name'] . ': ' . ($rating === 'NA' ? 'Not applicable' : $rating), ENT_QUOTES, 'UTF-8') ?>" <?= $chosen === $rating ? 'checked' : '' ?>><span aria-hidden="true"></span></label></td>
                                                <?php endforeach; ?>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                <?php endforeach; ?>
                            </table>
                        </div>
                    </section>
<?php
$evaluationDecision = [
    'id' => 'demo-evaluation', 'field' => 'recommendation',
    'title' => "Evaluator's Comments & Recommendations", 'label' => 'Recommendation',
    'placeholder' => 'Select recommendation',
    'options' => [
        'Highly Recommended' => 'Highly Recommended',
        'Conditionally Recommended' => 'Conditionally Recommended',
        'Not Recommended' => 'Not Recommended',
    ],
    'remarks_label' => "Evaluator's Comments (Optional)", 'remarks_required' => false,
    'remarks_placeholder' => 'Record pedagogy observations, subject mastery, and classroom communication notes...',
    'outcomes' => [
        '' => 'Your recommendation and comments are included in your individual evaluation PDF. Recommendations are recorded independently; they do not automatically determine the applicant\'s next stage.',
    ],
    'submit' => 'Complete Teaching Demo Evaluation',
];
include __DIR__ . '/evaluation-decision.php';
?>
                    <?php if(!empty($guestMode)): ?></fieldset><?php endif; ?>
                </form>
