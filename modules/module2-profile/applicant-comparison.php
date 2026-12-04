<?php
require_once __DIR__.'/../../app/helpers/formatting.php';
require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers/access.php';
require_once __DIR__ . '/../../app/middleware/RoleMiddleware.php';

RoleMiddleware::allow('HR', 'Human Resources', 'Program Head', 'Academic Head', 'School Administrator', 'SCHOOL_ADMIN');
$db = Database::getConnection();
$basePath = str_replace($_SERVER['DOCUMENT_ROOT'], '', str_replace('\\', '/', dirname(__DIR__, 2)));
$e = static fn($value) => htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');

$positions = $db->query("SELECT DISTINCT p.id, p.name AS position_name, d.name AS department_name
    FROM positions p JOIN departments d ON d.id = p.department_id
    JOIN applications a ON a.position_id = p.id
    ORDER BY d.name, p.name")->fetchAll();
// Candidate comparison is institution-wide for Program Heads; the
// School Administrator retains its existing stage-based visibility rule.
$positions = array_values(array_filter($positions, static function ($row) use ($db): bool {
    if (accessRole() === 'school administrator') {
        $stmt=$db->prepare('SELECT a.id FROM applications a WHERE a.position_id=?');
        $stmt->execute([(int)$row['id']]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) if (canViewApplication($db,(int)$id)) return true;
        return false;
    }
    return true;
}));
$positionId = filter_input(INPUT_GET, 'position_id', FILTER_VALIDATE_INT) ?: 0;
$selectedIds = $_GET['application_ids'] ?? [];
if (!is_array($selectedIds)) $selectedIds = [];
$selectedIds = array_values(array_unique(array_filter(array_map('intval', $selectedIds), static fn($id) => $id > 0)));
$selectedIds = array_slice($selectedIds, 0, 4);
$applications = [];
$comparison = [];
$position = null;

if ($positionId > 0) {
    $stmt = $db->prepare("SELECT p.id, p.name AS position_name, d.name AS department_name
        FROM positions p JOIN departments d ON d.id = p.department_id WHERE p.id = ?");
    $stmt->execute([$positionId]);
    $position = $stmt->fetch() ?: null;
    if ($position && !in_array((int)$position['id'], array_map('intval',array_column($positions,'id')),true)) requireRecordAccess(false);
    if ($position) {
        $stmt = $db->prepare("SELECT a.id AS application_id, a.status AS application_status, a.employment_type, a.applied_at,
                ap.id AS applicant_id, CONCAT_WS(' ', ap.first_name, ap.middle_name, ap.last_name, ap.suffix) AS applicant_name,
                ap.email, hp.current_stage
            FROM applications a JOIN applicants ap ON ap.id = a.applicant_id
            LEFT JOIN hiring_processes hp ON hp.application_id = a.id
            WHERE a.position_id = ? ORDER BY ap.last_name, ap.first_name");
        $stmt->execute([$positionId]);
        $applications = array_values(array_filter($stmt->fetchAll(), static fn($a) => canViewApplication($db,(int)$a['application_id'])));

        $validIds = array_map('intval', array_column($applications, 'application_id'));
        $selectedIds = array_values(array_intersect($selectedIds, $validIds));
        foreach ($selectedIds as $applicationId) {
            $stmt = $db->prepare("SELECT a.id AS application_id, a.status AS application_status, a.employment_type, a.applied_at,
                    ap.id AS applicant_id, CONCAT_WS(' ', ap.first_name, ap.middle_name, ap.last_name, ap.suffix) AS applicant_name,
                    ap.email, hp.id AS hiring_process_id, hp.current_stage
                FROM applications a JOIN applicants ap ON ap.id = a.applicant_id
                LEFT JOIN hiring_processes hp ON hp.application_id = a.id
                WHERE a.id = ? AND a.position_id = ?");
            $stmt->execute([$applicationId, $positionId]);
            $person = $stmt->fetch();
            if (!$person) continue;

            $stmt = $db->prepare("SELECT category, title, institution, date_obtained, is_verified
                FROM qualifications WHERE applicant_id = ? ORDER BY category, title");
            $stmt->execute([$person['applicant_id']]);
            $person['qualifications'] = $stmt->fetchAll();

            $stmt = $db->prepare("SELECT document_type, verification_status, extraction_status, created_at
                FROM documents WHERE applicant_id = ? AND archived_at IS NULL ORDER BY document_type, created_at DESC");
            $stmt->execute([$person['applicant_id']]);
            $person['documents'] = $stmt->fetchAll();

            $stmt = $db->prepare("SELECT ass.id, ass.maq_version_id, mv.version_name, ass.matched_count,
                    ass.required_count, ass.alignment_percentage, ass.created_at
                FROM assessments ass LEFT JOIN maq_versions mv ON mv.id = ass.maq_version_id
                WHERE ass.application_id = ? ORDER BY ass.created_at DESC, ass.id DESC LIMIT 1");
            $stmt->execute([$applicationId]);
            $person['assessment'] = $stmt->fetch() ?: null;
            $person['assessment_results'] = [];
            if ($person['assessment']) {
                $stmt = $db->prepare("SELECT mc.category, mc.criterion, mc.is_required, ar.status, ar.notes
                    FROM assessment_results ar JOIN maq_criteria mc ON mc.id = ar.maq_criterion_id
                    WHERE ar.assessment_id = ? ORDER BY mc.is_required DESC, mc.category, mc.criterion");
                $stmt->execute([$person['assessment']['id']]);
                $person['assessment_results'] = $stmt->fetchAll();
            }

            $person['evaluations'] = [];
            if (!empty($person['hiring_process_id'])) {
                $stmt = $db->prepare("SELECT td.id AS demo_id, td.scheduled_at, td.status AS demo_status,
                        ev.id AS evaluation_id, ev.overall_score, ev.recommendation, ev.remarks,
                        COALESCE(ev.guest_evaluator_name,CONCAT_WS(' ', u.first_name, u.last_name)) AS evaluator_name
                    FROM teaching_demos td LEFT JOIN evaluations ev ON ev.teaching_demo_id = td.id
                    LEFT JOIN users u ON u.id = ev.evaluator_id
                    WHERE td.hiring_process_id = ? ORDER BY td.scheduled_at DESC, ev.id");
                $stmt->execute([$person['hiring_process_id']]);
                $person['evaluations'] = $stmt->fetchAll();
                foreach ($person['evaluations'] as &$evaluation) {
                    $evaluation['criterion_scores'] = [];
                    if (!empty($evaluation['evaluation_id'])) {
                        $scoreStmt = $db->prepare("SELECT ec.name, es.score, ec.max_score, es.remarks
                            FROM evaluation_scores es JOIN evaluation_criteria ec ON ec.id = es.criterion_id
                            WHERE es.evaluation_id = ? ORDER BY ec.name");
                        $scoreStmt->execute([$evaluation['evaluation_id']]);
                        $evaluation['criterion_scores'] = $scoreStmt->fetchAll();
                    }
                }
                unset($evaluation);

                $stmt = $db->prepare("SELECT wa.action, wa.from_stage, wa.to_stage, wa.remarks, wa.created_at,
                        COALESCE(wa.guest_evaluator_name,CONCAT_WS(' ', u.first_name, u.last_name)) AS actor_name
                    FROM workflow_actions wa LEFT JOIN users u ON u.id = wa.performed_by
                    WHERE wa.hiring_process_id = ? ORDER BY wa.created_at DESC LIMIT 10");
                $stmt->execute([$person['hiring_process_id']]);
                $person['history'] = $stmt->fetchAll();
            } else {
                $person['history'] = [];
            }
            $comparison[] = $person;
        }
    }
}

$pageTitle = 'Candidate Evidence Review';
$extraCss = ['module2-comparison.css'];
include __DIR__ . '/../../app/views/layouts/header.php';
include __DIR__ . '/../../app/views/layouts/navbar.php';
include __DIR__ . '/../../app/views/layouts/sidebar.php';
?>
<main class="main-content">
  <div class="container-fluid">
    <div class="section-toolbar"><div><div class="comparison-title-row"><span class="comparison-title-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="9" cy="7" r="3.5"/><circle cx="17" cy="8" r="2.5"/><path d="M2.5 20v-1.5A4.5 4.5 0 0 1 7 14h4a4.5 4.5 0 0 1 4.5 4.5V20zM16 14h1.5a4 4 0 0 1 4 4v2"/></svg></span><div><h2>Candidate Evidence Review</h2><p class="text-muted">Review documented qualifications and hiring evidence side by side. This tool supports human review; it does not rank candidates or make hiring decisions.</p></div></div></div></div>
    <section class="card comparison-filter">
      <div class="comparison-section-heading"><span class="comparison-step">01</span><div><h3>Choose a position</h3><p>Select the position to view its applicants.</p></div></div>
      <form method="get" action="">
        <label for="position_id">Position</label>
        <select id="position_id" name="position_id" class="form-control" required onchange="this.form.submit()">
          <option value="">Select a position</option>
          <?php foreach ($positions as $item): ?>
            <option value="<?= (int)$item['id'] ?>" <?= $positionId === (int)$item['id'] ? 'selected' : '' ?>><?= $e($item['department_name'] . ' — ' . $item['position_name']) ?></option>
          <?php endforeach; ?>
        </select>
      </form>
      <?php if ($position): ?>
        <form method="get" action="" class="comparison-select-form">
          <input type="hidden" name="position_id" value="<?= (int)$positionId ?>">
          <div class="comparison-section-heading"><span class="comparison-step">02</span><div><h3>Select candidates</h3><p><?= $e($position['department_name']) ?> <span class="comparison-separator">/</span> <?= $e($position['position_name']) ?></p></div></div>
          <p class="text-muted">Select up to four applicants. Only applicants with an application for this exact position are available.</p>
          <div class="comparison-applicant-list">
            <?php foreach ($applications as $app): ?>
              <label class="comparison-applicant-option">
                <input type="checkbox" name="application_ids[]" value="<?= (int)$app['application_id'] ?>" <?= in_array((int)$app['application_id'], $selectedIds, true) ? 'checked' : '' ?> >
                <span><strong><?= $e($app['applicant_name']) ?></strong><small><?= $e($app['application_status']) ?> · <?= $e(str_replace('_', ' ', $app['current_stage'] ?? 'No workflow record')) ?></small></span>
              </label>
            <?php endforeach; ?>
            <?php if (!$applications): ?><p>No applications are recorded for this position.</p><?php endif; ?>
          </div>
          <button class="btn btn-primary" type="submit">Review Selected Candidates</button>
        </form>
      <?php elseif ($positionId > 0): ?>
        <p class="comparison-notice">That position could not be found.</p>
      <?php endif; ?>
    </section>

    <?php if ($comparison): ?>
      <div class="comparison-note"><span class="comparison-note-icon" aria-hidden="true">i</span><div><strong>How to read this review</strong><br>Evidence is displayed as recorded. Missing records are shown as unavailable, not as a negative assessment. Assessments may use different MAQ versions; review the underlying subject requirements and recorded evidence before comparing findings.</div></div>
      <div class="comparison-results-heading"><div><h3>Side-by-side evidence</h3><p>Compare the records available for each selected candidate.</p></div><span class="comparison-count"><?= count($comparison) ?> candidates</span></div>
      <div class="comparison-table-wrap"><table class="table comparison-table"><thead><tr><th class="comparison-evidence-heading">Evidence category</th><?php foreach ($comparison as $person): ?><th class="comparison-person-heading"><span class="comparison-person-avatar"><?= $e(strtoupper(substr(trim($person['applicant_name']), 0, 1))) ?></span><span class="comparison-person-name"><?= $e($person['applicant_name']) ?><small>Application #<?= (int)$person['application_id'] ?></small></span></th><?php endforeach; ?></tr></thead><tbody>
        <tr><th>Employment type</th><?php foreach ($comparison as $person): ?><td><?= !empty($person['employment_type']) ? $e($person['employment_type'] === 'full_time' ? 'Full-time' : 'Part-time') : 'Not recorded (legacy application)' ?></td><?php endforeach; ?></tr>
        <tr><th>Application status</th><?php foreach ($comparison as $person): ?><td><?= $e(ucfirst($person['application_status'])) ?></td><?php endforeach; ?></tr>
        <tr><th>Current hiring stage</th><?php foreach ($comparison as $person): ?><td><?= $e($person['current_stage'] ? statusLabel($person['current_stage']) : 'No workflow record') ?></td><?php endforeach; ?></tr>
        <tr><th>Latest qualification assessment</th><?php foreach ($comparison as $person): ?><td><?php if ($person['assessment']): ?><strong><?= (int)$person['assessment']['matched_count'] ?> of <?= (int)$person['assessment']['required_count'] ?> subjects matched</strong><br><small>MAQ: <?= $e($person['assessment']['version_name'] ?? 'Version unavailable') ?><br><?= $e($person['assessment']['created_at']) ?></small><?php else: ?>No assessment recorded<?php endif; ?></td><?php endforeach; ?></tr>
        <tr><th>Assessment criteria</th><?php foreach ($comparison as $person): ?><td><?php if ($person['assessment_results']): ?><ul><?php foreach ($person['assessment_results'] as $result): ?><li><strong><?= $e($result['criterion']) ?></strong> — <?= $e(ucfirst($result['status'])) ?><?= (int)$result['is_required'] ? ' (Required)' : ' (Optional)' ?><?= $result['notes'] ? '<br><small>' . $e($result['notes']) . '</small>' : '' ?></li><?php endforeach; ?></ul><?php else: ?>No criterion results recorded<?php endif; ?></td><?php endforeach; ?></tr>
        <tr><th>Qualifications / experience</th><?php foreach ($comparison as $person): ?><td><?php if ($person['qualifications']): ?><ul><?php foreach ($person['qualifications'] as $q): ?><li><strong><?= $e(ucwords(str_replace('_', ' ', $q['category']))) ?>:</strong> <?= $e($q['title']) ?><?= $q['institution'] ? ' — ' . $e($q['institution']) : '' ?><br><small><?= (int)$q['is_verified'] ? 'Verified' : 'Not verified' ?><?= $q['date_obtained'] ? ' · ' . $e($q['date_obtained']) : '' ?></small></li><?php endforeach; ?></ul><?php else: ?>No qualification records<?php endif; ?></td><?php endforeach; ?></tr>
        <tr><th>Documents</th><?php foreach ($comparison as $person): ?><td><?php if ($person['documents']): ?><ul><?php foreach ($person['documents'] as $doc): ?><li><?= $e($doc['document_type']) ?> — <?= $e(($doc['verification_status'] ?? '') === 'verified' ? 'Verified' : 'Unverified') ?><br><small>Extraction: <?= $e(str_replace('_', ' ', $doc['extraction_status'])) ?></small></li><?php endforeach; ?></ul><?php else: ?>No documents recorded<?php endif; ?></td><?php endforeach; ?></tr>
        <tr><th>Teaching-demo evaluations</th><?php foreach ($comparison as $person): ?><td><?php if ($person['evaluations']): ?><ul><?php foreach ($person['evaluations'] as $ev): ?><li><strong><?= $e($ev['evaluator_name'] ?: 'Evaluator unavailable') ?></strong><?php if ($ev['overall_score'] !== null): ?> — Score: <?= $e(number_format((float)$ev['overall_score'], 2)) ?><?php endif; ?><br>Recommendation: <?= $e(ucwords(str_replace('_', ' ', $ev['recommendation'] ?? 'No evaluation'))) ?><br><small>Demo: <?= $e($ev['demo_status']) ?><?= $ev['scheduled_at'] ? ' · ' . $e($ev['scheduled_at']) : '' ?></small><?= $ev['remarks'] ? '<br>' . $e($ev['remarks']) : '' ?></li><?php endforeach; ?></ul><?php else: ?>No demo/evaluation records<?php endif; ?></td><?php endforeach; ?></tr>
        <tr><th>Teaching-demo criterion scores</th><?php foreach ($comparison as $person): ?><td><?php $hasScores = false; foreach ($person['evaluations'] as $ev) { if (!empty($ev['criterion_scores'])) { $hasScores = true; break; } } ?><?php if ($hasScores): ?><ul><?php foreach ($person['evaluations'] as $ev): ?><?php if (!empty($ev['criterion_scores'])): ?><li><strong><?= $e($ev['evaluator_name'] ?: 'Evaluator unavailable') ?></strong><ul><?php foreach ($ev['criterion_scores'] as $score): ?><li><?= $e($score['name']) ?>: <?= $e(number_format((float)$score['score'], 2)) ?> / <?= $e(number_format((float)$score['max_score'], 2)) ?><?= $score['remarks'] ? '<br><small>' . $e($score['remarks']) . '</small>' : '' ?></li><?php endforeach; ?></ul></li><?php endif; ?><?php endforeach; ?></ul><?php else: ?>No criterion-level scores recorded<?php endif; ?></td><?php endforeach; ?></tr>
        <tr><th>Recent workflow history</th><?php foreach ($comparison as $person): ?><td><?php if ($person['history']): ?><ul><?php foreach ($person['history'] as $action): ?><li><strong><?= $e($action['action']) ?></strong><br><small><?= $e($action['created_at']) ?><?= $action['actor_name'] ? ' · ' . $e($action['actor_name']) : '' ?></small><?= $action['remarks'] ? '<br>' . $e($action['remarks']) : '' ?></li><?php endforeach; ?></ul><?php else: ?>No workflow history recorded<?php endif; ?></td><?php endforeach; ?></tr>
      </tbody></table></div>
    <?php elseif ($position && $selectedIds): ?>
      <p class="comparison-notice">The selected applications could not be loaded. Please select them again.</p>
    <?php elseif ($position): ?>
      <div class="comparison-empty-state"><span class="comparison-empty-icon">⇄</span><h3>Ready to review candidates?</h3><p>Select at least two candidates above, then choose <strong>Review Selected Candidates</strong> to view their evidence side by side.</p></div>
    <?php endif; ?>
  </div>
</main>
<script>
document.querySelectorAll('.comparison-applicant-option input[type="checkbox"]').forEach(function (checkbox) {
    checkbox.addEventListener('change', function () {
        var checked = document.querySelectorAll('.comparison-applicant-option input[type="checkbox"]:checked');
        if (checked.length > 4) {
            this.checked = false;
            alert('You can compare up to four applicants at a time.');
        }
    });
});
</script>
<?php include __DIR__ . '/../../app/views/layouts/footer.php'; ?>
