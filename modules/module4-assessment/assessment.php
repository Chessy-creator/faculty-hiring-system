<?php
// modules/module4-assessment/assessment.php
require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers/auth.php';
require_once __DIR__ . '/../../app/helpers/access.php';
require_once __DIR__ . '/../../app/middleware/RoleMiddleware.php';
require_once __DIR__ . '/../../app/models/AuditLog.php';

RoleMiddleware::allow('HR', 'Program Head', 'Academic Head', 'School Administrator');

$db = Database::getConnection();

// Fetch applicant records with their latest assessment score
$stmt = $db->prepare("
    SELECT 
        app.id AS application_id,
        app.applicant_id,
        app.status AS application_status,
        cand.first_name AS app_fn, cand.middle_name AS app_mn, cand.last_name AS app_ln, cand.email,
        pos.name AS position_name,
        dep.name AS department_name,
        latest_ast.alignment_percentage,
        latest_ast.matched_count,
        latest_ast.required_count,
        latest_ast.created_at AS last_assessed_at,
        latest_ast.id AS latest_assessment_id
    FROM applications app
    JOIN applicants cand ON app.applicant_id = cand.id
    JOIN positions pos ON app.position_id = pos.id
    JOIN departments dep ON pos.department_id = dep.id
    LEFT JOIN (
        SELECT a1.*
        FROM assessments a1
        INNER JOIN (
            SELECT application_id, MAX(id) AS max_id
            FROM assessments
            GROUP BY application_id
        ) a2 ON a1.id = a2.max_id
    ) latest_ast ON app.id = latest_ast.application_id
    ORDER BY app.id DESC
");
$stmt->execute();
$applications = array_values(array_filter($stmt->fetchAll(PDO::FETCH_ASSOC),fn($a)=>canViewApplication($db,(int)$a['application_id'])));

$pageTitle = "Qualification Assessment & Gap Analysis - Module 4";
require_once __DIR__ . '/../../app/views/layouts/header.php';
require_once __DIR__ . '/../../app/views/layouts/navbar.php';
?>

<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/extracted-inline.css?v=<?= time() ?>">
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/module4.css?v=<?= time() ?>">

<?php require_once __DIR__ . '/../../app/views/layouts/sidebar.php'; ?>

<main class="main-content">
    <div class="m4-container">
        
        <?php if (isset($_SESSION['flash_success'])): ?>
            <div class="m4-alert m4-alert-success"><?= htmlspecialchars($_SESSION['flash_success']); unset($_SESSION['flash_success']); ?></div>
        <?php endif; ?>
        <?php if (isset($_SESSION['flash_error'])): ?>
            <div class="m4-alert m4-alert-danger"><?= htmlspecialchars($_SESSION['flash_error']); unset($_SESSION['flash_error']); ?></div>
        <?php endif; ?>

        <div class="m4-header">
            <div>
                <h2>Qualification Assessment & Gap Analysis</h2>
                <p class="m4-subtitle">Review applicant qualification evidence against the configured MAQ subjects.</p>
            </div>
        </div>

        <div class="card">
            <div class="card-header">
                <div>
                    <h3 class="card-title">Candidate Applications</h3>
                    <p class="card-subtitle">Showing <?= count($applications) ?> registered applications ready for MAQ qualification evaluation</p>
                </div>
            </div>
            
            <?php if (empty($applications)): ?>
                <div class="alert alert-warning m-4">
                    No applicant applications are currently available for qualification assessment. <a href="<?= BASE_URL ?>/modules/module2-profile/applicants.php">Open Applicant Directory</a>.
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table">
                        <thead>
                            <tr>
                                <th class="u-ex-4d2a6c51ae">Applicant</th>
                                <th class="u-ex-97107286d2">Position &amp; Department</th>
                                <th class="u-ex-2c5b50693a">Application Status</th>
                                <th class="u-ex-19f27cf64a">MAQ Comparison</th>
                                <th class="u-ex-19f27cf64a">Last Assessed</th>
                                <th class="text-right u-ex-dc79cbe76b">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($applications as $app): ?>
                                <?php 
                                    $applicantName = trim($app['app_fn'] . ' ' . ($app['app_mn'] ? $app['app_mn'] . ' ' : '') . $app['app_ln']);
                                    $initials = strtoupper(substr($app['app_fn'] ?? 'A', 0, 1) . substr($app['app_ln'] ?? 'P', 0, 1));
                                    $hasAssessment = !is_null($app['last_assessed_at']);
                                    $matched = $hasAssessment ? (int)($app['matched_count'] ?? 0) : 0;
                                    $required = $hasAssessment ? (int)($app['required_count'] ?? 0) : 0;
                                    $appStatus = !empty($app['application_status']) ? $app['application_status'] : 'active';
                                    
                                    $avatarTones = ['avatar-blue', 'avatar-indigo', 'avatar-purple', 'avatar-teal', 'avatar-green'];
                                    $avatarTone = $avatarTones[((int)$app['applicant_id']) % count($avatarTones)];
                                ?>
                                <tr>
                                    <td>
                                        <div class="table-applicant-cell">
                                            <div class="table-avatar <?= $avatarTone ?>">
                                                <?= $initials ?>
                                            </div>
                                            <div class="table-applicant-info">
                                                <a href="<?= BASE_URL ?>/modules/module2-profile/applicant-view.php?id=<?= (int)$app['applicant_id'] ?>" class="table-applicant-name">
                                                    <?= htmlspecialchars($applicantName) ?>
                                                </a>
                                                <span class="text-muted u-ex-0fedcf949d"><?= htmlspecialchars($app['email']) ?></span>
                                            </div>
                                        </div>
                                    </td>
                                    <td>
                                        <div class="fw-semibold text-dark"><?= htmlspecialchars($app['position_name']) ?></div>
                                        <div class="text-muted u-ex-0fedcf949d"><?= htmlspecialchars($app['department_name']) ?></div>
                                    </td>
                                    <td>
                                        <span class="status-badge status-<?= htmlspecialchars(statusClass($appStatus)) ?>">
                                            <?= htmlspecialchars(statusLabel($appStatus)) ?>
                                        </span>
                                    </td>
                                    <td>
                                        <?php if ($hasAssessment): ?>
                                            <span class="badge <?= $matched === $required ? 'status-approved' : 'status-warning' ?> fw-bold">
                                                <?= $matched ?> / <?= $required ?> matched
                                            </span>
                                            <?php if ($matched !== $required): ?>
                                                <small class="text-muted d-block"><?= max(0, $required - $matched) ?> missing</small>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span class="badge status-inactive text-muted">Not Assessed</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($hasAssessment && $app['last_assessed_at']): ?>
                                            <div class="u-ex-eb9510e8ed">
                                                <?= date('M d, Y', strtotime($app['last_assessed_at'])) ?>
                                                <span class="text-muted u-ex-3017c022d7"><?= date('h:i A', strtotime($app['last_assessed_at'])) ?></span>
                                            </div>
                                        <?php else: ?>
                                            <span class="text-muted u-ex-59700b7741">N/A</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-right">
                                        <div class="d-flex align-items-center justify-content-end gap-2">
                                            <a href="<?= BASE_URL ?>/modules/module4-assessment/qualification-match.php?application_id=<?= $app['application_id'] ?>" class="btn btn-primary btn-sm">
                                                Run / Review Match
                                            </a>
                                            <?php if ($hasAssessment): ?>
                                                <a href="<?= BASE_URL ?>/modules/module4-assessment/assessment-history.php?application_id=<?= $app['application_id'] ?>" class="btn btn-outline-secondary btn-sm" title="View Assessment History">
                                                    History
                                                </a>
                                            <?php endif; ?>
                                        </div>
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