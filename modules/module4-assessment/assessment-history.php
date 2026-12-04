<?php
// modules/module4-assessment/assessment-history.php
require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers/auth.php';
require_once __DIR__ . '/../../app/helpers/access.php';
require_once __DIR__ . '/../../app/middleware/RoleMiddleware.php';
require_once __DIR__ . '/../../app/models/AuditLog.php';

RoleMiddleware::allow('HR', 'Program Head', 'Academic Head', 'School Administrator');

$db = Database::getConnection();

$applicationId = isset($_GET['application_id']) ? (int)$_GET['application_id'] : 0;

if ($applicationId <= 0) {
    $_SESSION['flash_error'] = "Invalid application selected for assessment history.";
    header("Location: javascript:history.back()");
    exit;
}

requireRecordAccess(canViewApplication($db,$applicationId));

// 1. Fetch Application & Applicant Metadata
$stmtApp = $db->prepare("
    SELECT app.id AS app_id, 
           cand.first_name AS app_fn, cand.middle_name AS app_mn, cand.last_name AS app_ln,
           pos.name AS position_name, dep.name AS department_name
    FROM applications app
    JOIN applicants cand ON app.applicant_id = cand.id
    JOIN positions pos ON app.position_id = pos.id
    JOIN departments dep ON pos.department_id = dep.id
    WHERE app.id = :app_id
");
$stmtApp->execute([':app_id' => $applicationId]);
$application = $stmtApp->fetch(PDO::FETCH_ASSOC);

if (!$application) {
    $_SESSION['flash_error'] = "Application record not found.";
    header("Location: javascript:history.back()");
    exit;
}

$applicantName = trim($application['app_fn'] . ' ' . ($application['app_mn'] ? $application['app_mn'] . ' ' : '') . $application['app_ln']);

// 2. Fetch Historical Assessment Snapshots
$stmtHistory = $db->prepare("
    SELECT a.*, 
           mv.version_name,
           u.first_name AS user_fn, u.last_name AS user_ln, r.name AS role_name
    FROM assessments a
    JOIN maq_versions mv ON a.maq_version_id = mv.id
    LEFT JOIN users u ON a.assessed_by = u.id
    LEFT JOIN roles r ON u.role_id = r.id
    WHERE a.application_id = :app_id
    ORDER BY a.id DESC
");
$stmtHistory->execute([':app_id' => $applicationId]);
$historyRows = $stmtHistory->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = "Assessment History - Module 4";
require_once __DIR__ . '/../../app/views/layouts/header.php';
require_once __DIR__ . '/../../app/views/layouts/navbar.php';
?>

<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/module4.css?v=<?= time() ?>">

<?php require_once __DIR__ . '/../../app/views/layouts/sidebar.php'; ?>

<main class="main-content">
    <div class="m4-container">
        
        <div class="m4-breadcrumb">
            <a href="javascript:history.back()">&laquo; Back to Applications</a>
        </div>

        <div class="m4-header">
            <div>
                <h2>Assessment History</h2>
                <p class="m4-subtitle">Historical qualification evaluation snapshots for <strong><?= htmlspecialchars($applicantName) ?></strong></p>
            </div>
            <span class="m4-badge m4-badge-info"><?= count($historyRows) ?> Recorded Run(s)</span>
        </div>

        <!-- Candidate Info Card -->
        <div class="m4-card">
            <h3>Candidate & Application Context</h3>
            <div class="m4-info-list">
                <p><strong>Applicant Name:</strong> <?= htmlspecialchars($applicantName) ?></p>
                <p><strong>Applied Position:</strong> <?= htmlspecialchars($application['position_name']) ?></p>
                <p><strong>Department:</strong> <?= htmlspecialchars($application['department_name']) ?></p>
            </div>
        </div>

        <!-- History Table Card -->
        <div class="m4-card">
            <h3>Evaluation Runs & Audit Records</h3>
            
            <?php if (empty($historyRows)): ?>
                <div class="m4-alert m4-alert-warning">
                    No official locked assessment records found for this application.
                </div>
            <?php else: ?>
                <div class="m4-table-responsive">
                    <table class="m4-table">
                        <thead>
                            <tr>
                                <th>ASSESSMENT ID</th>
                                <th>MAQ VERSION USED</th>
                                <th>MAQ SUBJECTS</th>
                                <th>SUBJECT FINDING</th>
                                <th>EVALUATED BY</th>
                                <th>DATE & TIME</th>
                                <th>ACTION</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($historyRows as $row): ?>
                                <?php 
                                    $evaluator = trim(($row['user_fn'] ?? 'System') . ' ' . ($row['user_ln'] ?? ''));
                                    $roleTag   = $row['role_name'] ? "({$row['role_name']})" : "";
                                ?>
                                <tr>
                                    <td><strong>#<?= $row['id'] ?></strong></td>
                                    <td>
                                        <span class="m4-badge m4-badge-secondary">
                                            <?= htmlspecialchars($row['version_name']) ?>
                                        </span>
                                    </td>
                                    <td><?= $row['matched_count'] ?> / <?= $row['required_count'] ?></td>
                                    <td>
                                        <span class="m4-badge <?= (int)$row['matched_count'] === (int)$row['required_count'] ? 'm4-badge-success' : 'm4-badge-warning' ?>">
                                            <?= (int)$row['matched_count'] ?> / <?= (int)$row['required_count'] ?> matched
                                        </span>
                                        <?php if ((int)$row['matched_count'] !== (int)$row['required_count']): ?>
                                            <br><small class="m4-text-muted"><?= max(0, (int)$row['required_count'] - (int)$row['matched_count']) ?> missing</small>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?= htmlspecialchars($evaluator) ?> 
                                        <small class="m4-text-muted"><?= htmlspecialchars($roleTag) ?></small>
                                    </td>
                                    <td><?= date('M d, Y h:i A', strtotime($row['created_at'])) ?></td>
                                    <td>
                                        <a href="<?= BASE_URL ?>/modules/module4-assessment/gap-analysis.php?id=<?= $row['id'] ?>" class="m4-btn m4-btn-primary">
                                            View Gap Details
                                        </a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

    </div>
</main>

<?php require_once __DIR__ . '/../../app/views/layouts/footer.php'; ?>