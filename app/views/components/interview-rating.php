<?php
/** Shared institution-form presentation for the three existing interview stages. */
require_once __DIR__ . '/../../models/InterviewRating.php';
$escInterview = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$groupParts = [
    'Job Knowledge and Interest' => ['Part 1', 'A. JOB KNOWLEDGE AND INTEREST'],
    'Creativity' => ['Part 1', 'B. CREATIVITY'],
    'Leadership Qualities' => ['Part 1', 'C. LEADERSHIP QUALITIES'],
    'Personality' => ['Part 2', 'A. PERSONALITY'],
    'Communication Skills' => ['Part 2', 'B. COMMUNICATION SKILLS'],
    'Appearance' => ['Part 2', 'C. APPEARANCE'],
];
$interviewName = trim((string)($process['first_name'] ?? '') . ' ' . (string)($process['last_name'] ?? ''));
$interviewDate = !empty($meetingGate['scheduled_at']) ? date('F j, Y', strtotime($meetingGate['scheduled_at'])) : 'Not yet scheduled';
$loggedInterviewer = '';
if (isset($db) && function_exists('getCurrentUserId')) {
    $i = $db->prepare('SELECT CONCAT(first_name, " ", last_name) FROM users WHERE id = ?');
    $i->execute([(int)getCurrentUserId()]);
    $loggedInterviewer = (string)($i->fetchColumn() ?: '');
}
$rubric = InterviewRating::active($db);
$lastPart = null;
$lastCategory = null;
?>
<input type="hidden" name="interview_scores[_version]" value="<?= (int)$rubric['version'] ?>">
<section class="official-rating official-interview-paper" aria-label="Institutional interview rating form">
    <div class="official-interview-heading">
        <h4>INTERVIEWER RATING FORM</h4>
        <p>Institutional interview rating matrix · Individual evaluator's record</p>
    </div>
    <div class="official-interview-details">
        <div><small>Name of Applicant</small><strong><?= $escInterview($interviewName) ?></strong></div>
        <div><small>Position Applying For</small><strong><?= $escInterview($process['position_name'] ?? '') ?></strong></div>
        <div><small>Date of Interview</small><strong><?= $escInterview($interviewDate) ?></strong></div>
        <div><small>Authorized Interviewer</small><strong><?= $escInterview($loggedInterviewer) ?></strong></div>
    </div>
    <p class="official-rating-note">Select one score per criterion: 5 = highest, 1 = lowest. N/A remains available under the current system rules and is excluded from the normalized score. You may add an optional comment to any criterion.</p>
    <div class="official-interview-table-scroll" tabindex="0" role="region" aria-label="Interview ratings, scroll horizontally on narrow screens">
        <table class="official-interview-table">
            <thead><tr><th scope="col">ASPECTS</th><?php foreach ([5, 4, 3, 2, 1, 'N/A'] as $score): ?><th scope="col" class="official-interview-number"><?= $escInterview($score) ?></th><?php endforeach; ?><th scope="col" class="official-interview-comments">INTERVIEWER'S COMMENT (Optional)</th></tr></thead>
            <tbody>
                <?php foreach ($rubric['rows'] as $n => $entry): $row=[$entry['category'],$entry['name']]; ?>
                    <?php [$part, $category] = $rubric['version'] ? ['Evaluation Criteria', $row[0]] : ($groupParts[$row[0]] ?? ['Part 2', strtoupper($row[0])]); ?>
                    <?php if ($lastPart !== $part): $lastPart = $part; ?><tr class="official-interview-part"><th colspan="8" scope="colgroup"><?= $escInterview($part) ?></th></tr><?php endif; ?>
                    <?php if ($lastCategory !== $row[0]): $lastCategory = $row[0]; ?><tr class="official-interview-category"><th colspan="8" scope="colgroup"><?= $escInterview($category) ?></th></tr><?php endif; ?>
                    <tr>
                        <th scope="row" class="official-interview-aspect"><?= $escInterview($row[1]) ?><?php if($entry['description']!==''):?><small class="rubric-criterion-description"><?= $escInterview($entry['description']) ?></small><?php endif;?></th>
                        <?php foreach ([5, 4, 3, 2, 1, 'NA'] as $score): ?>
                            <td class="official-interview-select"><label>
                                <input type="radio" name="interview_scores[<?= $n ?>]" value="<?= $escInterview($score) ?>" aria-label="<?= $escInterview($row[1] . ': ' . ($score === 'NA' ? 'Not applicable' : $score)) ?>" <?= (string)($_POST['interview_scores']['_version'] ?? '') === (string)$rubric['version'] && (string)($_POST['interview_scores'][$n] ?? '') === (string)$score ? 'checked' : '' ?> required>
                            </label></td>
                        <?php endforeach; ?>
                        <td class="official-interview-comment-cell"><input class="m5-input" type="text" maxlength="500" name="interview_comments[<?= $n ?>]" aria-label="Comment for <?= $escInterview($row[1]) ?>" value="<?= $escInterview((string)($_POST['interview_scores']['_version']??'')===(string)$rubric['version'] ? ($_POST['interview_comments'][$n] ?? '') : '') ?>" placeholder="Optional observation"></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p class="official-rating-note"><?= count($rubric['rows']) ?> criteria · Maximum raw score: <?= count($rubric['rows'])*5 ?> when all criteria apply. The final score over 100 is calculated automatically. Overall interview remarks and the role-specific recommendation/decision remain in the fields below.</p>
</section>
