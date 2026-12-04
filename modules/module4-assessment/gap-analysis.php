<?php
// modules/module4-assessment/gap-analysis.php
require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers/auth.php';
require_once __DIR__ . '/../../app/helpers/access.php';
require_once __DIR__ . '/../../app/middleware/RoleMiddleware.php';
require_once __DIR__ . '/../../app/models/AuditLog.php';

RoleMiddleware::allow('HR', 'Program Head', 'Academic Head', 'School Administrator');

$db = Database::getConnection();

$assessmentId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($assessmentId <= 0) {
    $_SESSION['flash_error'] = "Invalid assessment record specified.";
    header("Location: " . BASE_URL . "/modules/module4-assessment/assessment.php");
    exit;
}

$stmt = $db->prepare("
    SELECT a.*, 
           mv.version_name, mv.status AS maq_status,
           cand.first_name AS app_fn, cand.middle_name AS app_mn, cand.last_name AS app_ln,
           pos.name AS position_name, dep.name AS department_name,
           u.first_name AS user_fn, u.last_name AS user_ln, r.name AS role_name
    FROM assessments a
    JOIN maq_versions mv ON a.maq_version_id = mv.id
    JOIN applications app ON a.application_id = app.id
    JOIN applicants cand ON app.applicant_id = cand.id
    JOIN positions pos ON app.position_id = pos.id
    JOIN departments dep ON pos.department_id = dep.id
    LEFT JOIN users u ON a.assessed_by = u.id
    LEFT JOIN roles r ON u.role_id = r.id
    WHERE a.id = :id
");
$stmt->execute([':id' => $assessmentId]);
$assessment = $stmt->fetch(PDO::FETCH_ASSOC);
if ($assessment) requireRecordAccess(canViewApplication($db,(int)$assessment['application_id']));

if (!$assessment) {
    $_SESSION['flash_error'] = "Assessment record not found.";
    header("Location: " . BASE_URL . "/modules/module4-assessment/assessment.php");
    exit;
}

$stmtResults = $db->prepare("
    SELECT ar.*,
           CASE WHEN ms.id IS NOT NULL THEN 'subject' ELSE mc.category END AS category,
           COALESCE(ms.subject_name, mc.criterion) AS criterion,
           COALESCE(ms.subject_name, mc.description) AS description,
           mc.is_required
    FROM assessment_results ar
    JOIN maq_criteria mc
      ON ar.maq_criterion_id = mc.id
     AND mc.maq_version_id = :maq_version_id
    JOIN assessments a2 ON a2.id = ar.assessment_id
    JOIN applications app2 ON app2.id = a2.application_id
    LEFT JOIN maq_subjects ms
      ON ms.maq_version_id = mc.maq_version_id
     AND ms.position_id = app2.position_id
     AND ms.subject_name = mc.criterion
    WHERE ar.assessment_id = :assessment_id
    ORDER BY mc.id ASC
");
$stmtResults->execute([
    ':assessment_id' => $assessmentId,
    ':maq_version_id' => (int)$assessment['maq_version_id']
]);
$details = $stmtResults->fetchAll(PDO::FETCH_ASSOC);

$applicantName = trim($assessment['app_fn'] . ' ' . ($assessment['app_mn'] ? $assessment['app_mn'] . ' ' : '') . $assessment['app_ln']);
$assessorName  = trim(($assessment['user_fn'] ?? 'System') . ' ' . ($assessment['user_ln'] ?? ''));
$assessorRole  = $assessment['role_name'] ?? 'Evaluator';

$pageTitle = "Qualification Gap Analysis - Module 4";
require_once __DIR__ . '/../../app/views/layouts/header.php';
require_once __DIR__ . '/../../app/views/layouts/navbar.php';
?>

<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/module4.css?v=<?= time() ?>">

<?php require_once __DIR__ . '/../../app/views/layouts/sidebar.php'; ?>

<main class="main-content">
    <div class="m4-container">
        
        <div class="m4-breadcrumb">
            <a href="javascript:history.back()">&laquo; Back to Assessment List</a>
        </div>

        <div class="m4-header">
            <div>
                <h2>Qualification Gap Analysis</h2>
                <p class="m4-subtitle">Assessment Record #<?= $assessment['id'] ?> | Preserved MAQ Standard: <strong><?= htmlspecialchars($assessment['version_name']) ?></strong></p>
            </div>
            <span class="m4-badge m4-badge-locked">&check; Locked Official Snapshot</span>
        </div>

        <div class="m4-grid-3">
            <!-- Candidate Information -->
            <div class="m4-card">
                <h3>Candidate Details</h3>
                <div class="m4-info-list">
                    <p><strong>Applicant Name:</strong> <?= htmlspecialchars($applicantName) ?></p>
                    <p><strong>Position Applied:</strong> <?= htmlspecialchars($assessment['position_name']) ?></p>
                    <p><strong>Department:</strong> <?= htmlspecialchars($assessment['department_name']) ?></p>
                    <hr class="m4-hr">
                    <p class="m4-text-muted"><small>Assessed by <strong><?= htmlspecialchars($assessorName) ?></strong> (<?= htmlspecialchars($assessorRole) ?>)<br>Date: <?= date('M d, Y h:i A', strtotime($assessment['created_at'])) ?></small></p>
                </div>
            </div>

            <!-- MAQ Comparison Summary -->
            <div class="m4-card m4-text-center">
                <h3>MAQ Comparison</h3>
                <div class="m4-stat-box">
                    <span class="m4-stat-number"><?= (int)$assessment['matched_count'] ?> / <?= (int)$assessment['required_count'] ?></span>
                    <p class="m4-stat-label">MAQ subjects matched</p>
                </div>
            </div>

            <!-- Summary Stats -->
            <div class="m4-card">
                <h3>MAQ Subject Summary</h3>
                <div class="m4-info-list">
                    <p><strong>Matched MAQ Subjects:</strong> <span class="m4-badge m4-badge-success"><?= $assessment['matched_count'] ?></span></p>
                    <p class="m4-text-muted"><small>Based on candidate qualification records</small></p>
                    <p><strong>Total MAQ Subjects:</strong> <span class="m4-badge m4-badge-info"><?= $assessment['required_count'] ?></span></p>
                    <p class="m4-text-muted"><small>Configured MAQ subjects for position</small></p>
                </div>
            </div>
        </div>

        <!-- Detailed MAQ Subject Match & Gap Findings -->
        <div class="m4-card">
            <h3>Detailed MAQ Subject Match & Gap Findings</h3>
            <p class="m4-text-muted">Findings reflect recorded qualification evidence, not independent verification of submitted credentials or a final hiring decision.</p>
            <div class="m4-table-responsive">
                <table class="m4-table">
                    <thead>
                        <tr>
                            <th>MAQ SUBJECT</th>
                            <th>MATCH STATUS</th>
                            <th>EXPLANATORY FINDINGS / GAPS</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($details as $row): ?>
                            <tr class="<?= strtolower($row['status']) === 'matched' ? 'm4-row-matched' : 'm4-row-missing' ?>">
                                
                                <td>
                                    <?= htmlspecialchars($row['criterion']) ?>
                                    <?php if (!empty($row['description'])): ?>
                                        <br><small class="m4-text-muted"><?= htmlspecialchars($row['description']) ?></small>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="m4-badge <?= strtolower($row['status']) === 'matched' ? 'm4-badge-success' : 'm4-badge-danger' ?>">
                                        <?= strtoupper(htmlspecialchars($row['status'])) ?>
                                    </span>
                                </td>
                                <td><?= htmlspecialchars($row['notes'] ?? '') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

    </div>
</main>

<?php require_once __DIR__ . '/../../app/views/layouts/footer.php'; ?>