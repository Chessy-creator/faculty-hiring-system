<?php
require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/config/database.php';

if (file_exists(__DIR__ . '/../../app/helpers/auth.php')) {
    require_once __DIR__ . '/../../app/helpers/auth.php';
require_once __DIR__ . '/../../app/helpers/permissions.php';
}

require_once __DIR__ . '/../../app/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../../app/models/Workflow.php';
require_once __DIR__ . '/../../app/helpers/access.php';
require_once __DIR__ . '/../../app/models/TeachingDemo.php';

AuthMiddleware::check();
checkRole(['HR', 'Program Head', 'Academic Head', 'School Administrator']);

$db = Database::getConnection();
$workflowModel = new Workflow($db);
$teachingDemoModel = new TeachingDemo($db);

$processId = (int)($_GET['id'] ?? 0);
$process = $workflowModel->getHiringProcessById($processId);

if (!$process) {
    http_response_code(404);
    exit("Hiring process record not found.");
}

requireRecordAccess(canViewDossier($db, $processId));

$history = $workflowModel->getWorkflowHistory($processId);
// The model returns newest-first for other screens. Sort a local copy oldest-first for this dossier timeline.
usort($history, static function (array $a, array $b): int {
    $timeCompare = strcmp((string)($a['created_at'] ?? ''), (string)($b['created_at'] ?? ''));
    return $timeCompare !== 0 ? $timeCompare : ((int)($a['id'] ?? 0) <=> (int)($b['id'] ?? 0));
});

$assessment = $workflowModel->getLatestAssessmentByApplicationId((int)$process['application_id']);
$documentSummary = $workflowModel->getDocumentSummaryByApplicantId((int)$process['applicant_id']);

$assessmentResults = [];
if ($assessment) {
    $stmt = $db->prepare("
        SELECT ar.status, ar.notes, mc.category, mc.criterion, mc.description, mc.is_required
        FROM assessment_results ar
        JOIN maq_criteria mc ON mc.id = ar.maq_criterion_id
        WHERE ar.assessment_id = :assessment_id
        ORDER BY mc.is_required DESC, mc.category ASC, mc.id ASC
    ");
    $stmt->execute(['assessment_id' => (int)$assessment['id']]);
    $assessmentResults = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// Fetch evaluation records separately from criterion scores so each evaluator's
// recommendation, remarks, and date remain associated with the correct evaluation.
$stmt = $db->prepare("
    SELECT e.id, e.overall_score, e.recommendation, e.remarks, e.created_at,
           COALESCE(e.guest_evaluator_name,u.first_name) AS evaluator_first_name, COALESCE(u.last_name,'') AS evaluator_last_name,
           td.scheduled_at AS demo_scheduled_at, td.status AS demo_status
    FROM evaluations e
    JOIN teaching_demos td ON td.id = e.teaching_demo_id
    LEFT JOIN users u ON u.id = e.evaluator_id
    WHERE td.hiring_process_id = :process_id
    ORDER BY e.created_at ASC, e.id ASC
");
$stmt->execute(['process_id' => $processId]);
$evaluationRecords = $stmt->fetchAll(PDO::FETCH_ASSOC);

$evaluationScores = [];
if ($evaluationRecords) {
    $evaluationIds = array_map(static fn(array $row): int => (int)$row['id'], $evaluationRecords);
    $placeholders = implode(',', array_fill(0, count($evaluationIds), '?'));
    $scoreStmt = $db->prepare("
        SELECT es.evaluation_id, es.score, es.remarks AS score_remarks,
               ec.name AS criteria_name, ec.max_score
        FROM evaluation_scores es
        JOIN evaluation_criteria ec ON ec.id = es.criterion_id
        WHERE es.evaluation_id IN ($placeholders)
        ORDER BY ec.id ASC, es.id ASC
    ");
    $scoreStmt->execute($evaluationIds);
    foreach ($scoreStmt->fetchAll(PDO::FETCH_ASSOC) as $scoreRow) {
        $evaluationScores[(int)$scoreRow['evaluation_id']][] = $scoreRow;
    }
}

// Institutional interview ratings, grouped with their criterion-level evidence.
require_once __DIR__ . '/../../app/models/InterviewRating.php';
$interviewRatingsStmt = $db->prepare('SELECT ir.*, u.first_name, u.last_name FROM interview_ratings ir JOIN users u ON u.id = ir.evaluator_id WHERE ir.hiring_process_id = ? ORDER BY ir.created_at, ir.id');
$interviewRatingsStmt->execute([$processId]);
$interviewRatings = $interviewRatingsStmt->fetchAll(PDO::FETCH_ASSOC);
$interviewScoreStmt = $db->prepare('SELECT criterion_no, rating FROM interview_rating_scores WHERE rating_id = ? ORDER BY criterion_no');
$finalDecisionActions = [
    'SCHOOL_ADMIN_APPROVED' => ['label' => 'Approved / Hired', 'class' => 'decision-approved'],
    'APPLICATION_APPROVED' => ['label' => 'Approved / Hired', 'class' => 'decision-approved'],
    'SCHOOL_ADMIN_DENIED' => ['label' => 'DENIED', 'class' => 'decision-denied'],
    'HR_DIRECT_REJECTION' => ['label' => 'DENIED — direct rejection by HR', 'class' => 'decision-denied'],
    'PROGRAM_HEAD_DIRECT_REJECTION' => ['label' => 'DENIED — direct rejection by Program Head', 'class' => 'decision-denied'],
    'ACADEMIC_HEAD_DIRECT_REJECTION' => ['label' => 'DENIED — direct rejection by Academic Head', 'class' => 'decision-denied'],
    'SCHOOL_ADMIN_DIRECT_REJECTION' => ['label' => 'DENIED — direct rejection by School Administrator', 'class' => 'decision-denied'],
    'PROGRAM_HEAD_INTERVIEW_DENIED' => ['label' => 'DENIED', 'class' => 'decision-denied'],
    'ACADEMIC_HEAD_NOT_RECOMMENDED' => ['label' => 'DENIED', 'class' => 'decision-denied'],
    'HR_EXAM_CHECKLIST_FAILED' => ['label' => 'DENIED', 'class' => 'decision-denied'],
    'APPLICATION_DENIED' => ['label' => 'DENIED', 'class' => 'decision-denied'],
    'SCHOOL_ADMIN_PULL' => ['label' => 'PULL / Reserved', 'class' => 'decision-pull'],
    'APPLICATION_PULLED' => ['label' => 'PULL / Reserved', 'class' => 'decision-pull'],
];
$finalDecision = null;
foreach (array_reverse($history) as $action) {
    $actionCode = strtoupper((string)($action['action'] ?? ''));
    if (isset($finalDecisionActions[$actionCode])) {
        $finalDecision = $action + $finalDecisionActions[$actionCode];
        break;
    }
}

$h = static fn($value): string => htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
$displayDate = static function ($value): string {
    if (empty($value)) return 'Not recorded';
    $timestamp = strtotime((string)$value);
    return $timestamp === false ? 'Not recorded' : date('M d, Y h:i A', $timestamp);
};
$humanize = static function ($value): string {
    $value = str_replace('_', ' ', (string)$value);
    return ucwords(strtolower($value));
};
$basePath = str_replace($_SERVER['DOCUMENT_ROOT'], '', str_replace('\\', '/', dirname(__DIR__, 2)));
?>
<!DOCTYPE html>
<html lang="en">
<head>
<link rel="stylesheet" href="../../public/assets/css/extracted-inline.css">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Faculty Hiring Dossier - <?= htmlspecialchars($process['first_name'] . ' ' . $process['last_name']) ?></title>
    <link rel="stylesheet" href="../../public/assets/css/extracted-modules-module5-workflow-export-dossier.css">
</head>
<body>

<div class="no-print">
    <button onclick="window.print()" class="btn-print">🖨 Save as PDF / Print Dossier</button>
</div>

<div class="pdf-container">
    <div class="pdf-header">
        <h1>Institutional Faculty Appointment Dossier</h1>
        <p>Official Record of Evaluation, Assessment & Authorization Lifecycle</p>
    </div>

    <div class="section-title">Applicant Profile</div>
    <div class="grid-two">
        <div class="info-box"><strong>Full Applicant Name</strong><span><?= $h(trim(($process['first_name'] ?? '') . ' ' . ($process['middle_name'] ?? '') . ' ' . ($process['last_name'] ?? ''))) ?></span></div>
        <div class="info-box"><strong>Target Academic Position</strong><span><?= $h($process['position_name'] ?? 'Not recorded') ?></span></div>
        <div class="info-box"><strong>Department / College</strong><span><?= $h($process['department_name'] ?? 'Not recorded') ?></span></div>
        <div class="info-box"><strong>Current Hiring Stage</strong><span><?= $h($humanize($process['current_stage'] ?? 'Unknown')) ?></span></div>
        <div class="info-box"><strong>Application Status</strong><span><?= $h($humanize($process['application_status'] ?? 'Unknown')) ?></span></div>
        <div class="info-box"><strong>Hiring Process Started</strong><span><?= $h($displayDate($process['started_at'] ?? null)) ?></span></div>
    </div>

    <div class="section-title">Final Decision and Recorded Justification</div>
    <?php if ($finalDecision): ?>
        <div class="decision-card <?= $h($finalDecision['class']) ?>">
            <h3><?= $h($finalDecision['label']) ?></h3>
            <div class="decision-meta">Recorded <?= $h($displayDate($finalDecision['created_at'] ?? null)) ?> · Officer: <?= $h(trim(($finalDecision['first_name'] ?? '') . ' ' . ($finalDecision['last_name'] ?? ''))) ?></div>
            <strong>Internal decision remarks</strong>
            <div class="remarks"><?= $h(trim((string)($finalDecision['remarks'] ?? '')) !== '' ? $finalDecision['remarks'] : 'No decision remarks were recorded for this action.') ?></div>
        </div>
        <p class="section-intro">This section reproduces the final decision action and its recorded internal remarks. It does not generate or infer a rationale.</p>
    <?php else: ?>
        <div class="empty-state">No recognized final decision action is recorded in the workflow history available for this dossier. The current application status is shown above and is not treated as a substitute for a recorded decision rationale.</div>
    <?php endif; ?>

    <div class="section-title">Qualification Assessment Evidence</div>
    <?php if ($assessment): ?>
        <div class="grid-two">
            <div class="info-box"><strong>MAQ Version</strong><span><?= $h($assessment['maq_version_name'] ?? 'Not recorded') ?></span></div>
            <div class="info-box"><strong>Assessment Date</strong><span><?= $h($displayDate($assessment['created_at'] ?? null)) ?></span></div>
            <div class="info-box"><strong>Required Criteria Matched</strong><span><?= (int)$assessment['matched_count'] ?> / <?= (int)$assessment['required_count'] ?></span></div>
            <div class="info-box"><strong>MAQ Subject Findings</strong><span><?= (int)($assessment['matched_count'] ?? 0) ?> of <?= (int)($assessment['required_count'] ?? 0) ?> matched</span></div>
            <div class="info-box"><strong>Assessed By</strong><span><?= $h(trim(($assessment['assessor_first'] ?? '') . ' ' . ($assessment['assessor_last'] ?? '')) ?: 'Not recorded') ?></span></div>
        </div>
        <?php if ($assessmentResults): ?>
            <table>
                <thead><tr><th class="u-ex-607c2bdd30">Category</th><th class="u-ex-c15b25bfc3">MAQ Criterion</th><th class="u-ex-afb1c4d31a">Required?</th><th class="u-ex-afb1c4d31a">Result</th><th class="u-ex-0cb4b441de">Recorded Evidence / Notes</th></tr></thead>
                <tbody>
                <?php foreach ($assessmentResults as $result): ?>
                    <tr>
                        <td><?= $h($humanize($result['category'] ?? '')) ?></td>
                        <td><?= $h($result['criterion'] ?? 'Not recorded') ?><?php if (!empty($result['description'])): ?><br><span class="muted"><?= $h($result['description']) ?></span><?php endif; ?></td>
                        <td><?= !empty($result['is_required']) ? 'Yes' : 'No' ?></td>
                        <td class="status"><?= $h($humanize($result['status'] ?? 'Unknown')) ?></td>
                        <td class="remarks"><?= $h(trim((string)($result['notes'] ?? '')) !== '' ? $result['notes'] : 'No notes recorded.') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php else: ?>
            <div class="empty-state">No individual assessment-result records are available for this assessment.</div>
        <?php endif; ?>
    <?php else: ?>
        <div class="empty-state">No qualification assessment record was found for this application.</div>
    <?php endif; ?>

    <div class="section-title">Credential Document Summary</div>
    <div class="grid-two">
        <div class="info-box"><strong>Total Documents</strong><span><?= (int)($documentSummary['total_documents'] ?? 0) ?></span></div>
        <div class="info-box"><strong>Verified Documents</strong><span><?= (int)($documentSummary['verified_documents'] ?? 0) ?></span></div>
        <div class="info-box"><strong>Unverified Documents</strong><span><?= (int)($documentSummary['unverified_documents'] ?? 0) ?></span></div>
    </div>

    <div class="section-title">Teaching Demonstration Evaluations</div>
    <p class="section-intro">Each evaluation is shown separately so scores and recommendations remain linked to the evaluator who recorded them.</p>
    <?php if ($evaluationRecords): ?>
        <?php foreach ($evaluationRecords as $evaluation): ?>
            <div class="record-card">
                <h3>Evaluator: <?= $h(trim(($evaluation['evaluator_first_name'] ?? '') . ' ' . ($evaluation['evaluator_last_name'] ?? '')) ?: 'Not recorded') ?></h3>
                <div class="record-meta">
                    <span>Evaluation date: <?= $h($displayDate($evaluation['created_at'] ?? null)) ?></span>
                    <span>Overall score: <strong><?= $evaluation['overall_score'] !== null ? $h(number_format((float)$evaluation['overall_score'], 2)) : 'Not recorded' ?></strong></span>
                    <span>Recommendation: <strong><?= $h($humanize($evaluation['recommendation'] ?? 'Unknown')) ?></strong></span>
                    <span>Demo status: <?= $h($humanize($evaluation['demo_status'] ?? 'Unknown')) ?></span>
                </div>
                <p><strong>Evaluator remarks:</strong><br><span class="remarks"><?= $h(trim((string)($evaluation['remarks'] ?? '')) !== '' ? $evaluation['remarks'] : 'No evaluator remarks recorded.') ?></span></p>
                <?php $scores = $evaluationScores[(int)$evaluation['id']] ?? []; ?>
                <?php if ($scores): ?>
                    <table>
                        <thead><tr><th class="u-ex-f8a6a8bb67">Evaluation Criterion</th><th class="u-ex-2e6e997171">Score</th><th class="u-ex-2e6e997171">Maximum</th><th class="u-ex-0a77833b59">Criterion Notes</th></tr></thead>
                        <tbody><?php foreach ($scores as $score): ?><tr><td><?= $h($score['criteria_name']) ?></td><td><?= $score['score'] === null ? 'N/A' : $h($score['score']) ?></td><td><?= $h($score['max_score']) ?></td><td class="remarks"><?= $h(trim((string)($score['score_remarks'] ?? '')) !== '' ? $score['score_remarks'] : '—') ?></td></tr><?php endforeach; ?></tbody>
                    </table>
                <?php else: ?>
                    <div class="empty-state">No criterion-level scores are recorded for this evaluation.</div>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    <?php else: ?>
        <div class="empty-state">No teaching-demo evaluation records were found for this hiring process.</div>
    <?php endif; ?>

    <div class="section-title">Official Interview Rating Forms</div>
    <?php if ($interviewRatings): foreach ($interviewRatings as $rating): ?>
      <div class="record-card">
        <h3><?= $h($humanize($rating['stage'])) ?> — <?= $h(trim($rating['first_name'].' '.$rating['last_name'])) ?></h3>
        <div class="record-meta"><span>Date: <?= $h($displayDate($rating['created_at'])) ?></span><span>Official score: <?= $h(number_format((float)$rating['percentage'],2)) ?> / 100</span><span>Recommendation: <?= $h($rating['recommendation']) ?></span></div>
        <p class="remarks"><?= $h($rating['comments'] ?? '') ?></p>
        <?php $interviewScoreStmt->execute([(int)$rating['id']]); $ratingScores=$interviewScoreStmt->fetchAll(PDO::FETCH_ASSOC); ?>
        <table><thead><tr><th>Category</th><th>Criterion</th><th>Rating</th></tr></thead><tbody>
        <?php $savedRubric=InterviewRating::saved($db,(int)$rating['id']); foreach ($ratingScores as $rs): $entry=$savedRubric['rows'][(int)$rs['criterion_no']] ?? ['category'=>'Unknown','name'=>'Unknown']; $criterion=[$entry['category'],$entry['name']]; ?>
         <tr><td><?= $h($criterion[0]) ?></td><td><?= $h($criterion[1]) ?></td><td><?= $rs['rating'] === null ? 'N/A' : (int)$rs['rating'] ?></td></tr>
        <?php endforeach; ?></tbody></table>
      </div>
    <?php endforeach; else: ?><div class="empty-state">No structured interview ratings have been recorded.</div><?php endif; ?>

    <div class="section-title">Chronological Hiring Decision Timeline</div>
    <p class="section-intro">Actions are displayed from earliest to latest. Remarks are reproduced from workflow history and may include stage endorsements, internal notes, or final decision remarks.</p>
    <?php if ($history): ?>
        <div class="timeline">
            <?php foreach ($history as $act): ?>
                <?php $isFinalAction = isset($finalDecisionActions[strtoupper((string)($act['action'] ?? ''))]); ?>
                <div class="timeline-item <?= $isFinalAction ? 'final' : '' ?>">
                    <div class="timeline-heading"><?= $h($humanize($act['action'] ?? 'Workflow action')) ?></div>
                    <div class="timeline-meta"><?= $h($displayDate($act['created_at'] ?? null)) ?> · Officer: <?= $h(trim(($act['first_name'] ?? '') . ' ' . ($act['last_name'] ?? '')) ?: 'Not recorded') ?></div>
                    <?php if (!empty($act['from_stage']) || !empty($act['to_stage'])): ?>
                        <div class="timeline-meta">Stage: <?= $h(!empty($act['from_stage']) ? $humanize($act['from_stage']) : 'Initial') ?> → <?= $h(!empty($act['to_stage']) ? $humanize($act['to_stage']) : 'Not recorded') ?></div>
                    <?php endif; ?>
                    <div class="timeline-remarks"><?= $h(trim((string)($act['remarks'] ?? '')) !== '' ? $act['remarks'] : 'No remarks recorded for this action.') ?></div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php else: ?>
        <div class="empty-state">No workflow-history actions are available for this hiring process.</div>
    <?php endif; ?>

    <div class="signature-grid">
        <div>
            <div class="sig-line">Examination Evaluator</div>
        </div>
        <div>
            <div class="sig-line">Academic Head</div>
        </div>
        <div>
            <div class="sig-line">School Administrator</div>
        </div>
    </div>
</div>

</body>
</html>