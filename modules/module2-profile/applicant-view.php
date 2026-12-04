<?php
require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../../app/controllers/ApplicantController.php';
require_once __DIR__ . '/../../app/helpers/workflow_status.php';

$db = Database::getConnection();
$id = $_GET['id'] ?? null;
$controller = new ApplicantController($db);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_application_settings') {
    $controller->updateApplicationSettings();
}

$data = $controller->view($id);

$applicant = $data['applicant'];
$applications = $data['applications'];
$facultyRecord = $data['facultyRecord'];

if (empty($_SESSION['vacancy_assignment_csrf'])) {
    $_SESSION['vacancy_assignment_csrf'] = bin2hex(random_bytes(24));
}
$vacanciesByPosition = [];
require_once __DIR__ . '/../../app/services/VacancyAutoAssignmentService.php';
if (hasRole('HR')) {
    $vacancyModel = new Applicant($db);
    foreach ($applications as $application) {
        $positionId = (int)$application['position_id'];
        if (!isset($vacanciesByPosition[$positionId])) {
            $vacanciesByPosition[$positionId] = $vacancyModel->getAssignableVacancies($positionId);
        }
    }
}

$basePath = str_replace($_SERVER['DOCUMENT_ROOT'], '', str_replace('\\', '/', dirname(__DIR__, 2)));

$isAuthorized = hasRole('HR');



$pageTitle = "Applicant Profile - " . $applicant['full_name'];
include __DIR__ . '/../../app/views/layouts/header.php';
include __DIR__ . '/../../app/views/layouts/navbar.php';
include __DIR__ . '/../../app/views/layouts/sidebar.php';
?>

<link rel="stylesheet" href="<?= $basePath ?>/public/assets/css/extracted-inline.css?v=<?= time() ?>">
<link rel="stylesheet" href="<?= $basePath ?>/public/assets/css/module2.css">
<link rel="stylesheet" href="<?= $basePath ?>/public/assets/css/application-vacancy.css">

<main class="main-content">
    <div class="container-fluid">
        <!-- Section Header -->
        <div class="section-toolbar">
            <div>
                <h2>Applicant Profile</h2>
                <p class="text-muted">Personal details and institutional position applications.</p>
            </div>
            <div class="u-ex-6456f65215">
                <a href="<?= $basePath ?>/modules/module2-profile/applicants.php" class="btn btn-secondary">← Back to Directory</a>
                <?php if (hasRole('HR', 'Human Resources','Academic Head')): ?>
                    <a href="<?= BASE_URL ?>/communications/index.php?applicant=<?= (int)$applicant['id'] ?>" class="btn btn-outline-primary">Communications / History</a>
                <?php endif; ?>
                <?php if ($isAuthorized): ?>
                    <a href="<?= $basePath ?>/modules/module2-profile/applicant-edit.php?id=<?= $applicant['id'] ?>" class="btn btn-outline-primary">Edit Personal Info</a>
                <?php endif; ?>
            </div>
        </div>

        <!-- Alert Notification -->
        <?php if (!empty($_SESSION['flash_success'])): ?>
            <div class="alert alert-success u-ex-b7553b3f71">
                <?= htmlspecialchars($_SESSION['flash_success']); unset($_SESSION['flash_success']); ?>
            </div>
        <?php endif; ?>
        <?php if (!empty($_SESSION['flash_error'])): ?>
            <div class="alert alert-danger u-ex-927424759f">
                <?= htmlspecialchars($_SESSION['flash_error']); unset($_SESSION['flash_error']); ?>
            </div>
        <?php endif; ?>

        <!-- Identity & Profile Details Card -->
        <div class="profile-card">
            <div class="profile-identity-block">
                <div class="profile-avatar">
                    <?= strtoupper(substr($applicant['first_name'], 0, 1) . substr($applicant['last_name'], 0, 1)) ?>
                </div>
                <div class="profile-identity-info">
                    <h3><?= htmlspecialchars($applicant['full_name']) ?></h3>
                    <div class="meta-text">
                        Registered by <strong><?= htmlspecialchars($applicant['created_by_name'] ?? 'System') ?></strong> on <?= date('F d, Y', strtotime($applicant['created_at'])) ?>
                    </div>
                </div>
                <?php if ($facultyRecord): ?>
                    <div class="u-ex-e9e9f10b02">
                        <span class="application-badge status-hired">✓ Official Faculty Member</span>
                        <?php if (canViewFaculty($db, (int)$facultyRecord['id'])): ?>
                            <a href="<?= $basePath ?>/modules/module2-profile/faculty-view.php?id=<?= $facultyRecord['id'] ?>" class="btn btn-sm btn-primary">View Faculty Profile</a>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>

            <div class="profile-meta-grid">
                <div class="meta-item"><span class="meta-label">Email Address</span><span class="meta-value"><?= htmlspecialchars($applicant['email'] ?: 'Not Provided') ?></span></div>
                <div class="meta-item"><span class="meta-label">Primary Phone</span><span class="meta-value"><?= htmlspecialchars($applicant['phone'] ?: 'Not Provided') ?></span></div>
                <div class="meta-item"><span class="meta-label">Secondary Phone</span><span class="meta-value"><?= htmlspecialchars($applicant['secondary_phone'] ?: 'Not Provided') ?></span></div>
                <div class="meta-item"><span class="meta-label">Former / Maiden Name</span><span class="meta-value"><?= htmlspecialchars($applicant['former_name'] ?: 'Not Provided') ?></span></div>
                <div class="meta-item"><span class="meta-label">Date of Birth</span><span class="meta-value"><?= !empty($applicant['date_of_birth']) ? htmlspecialchars(date('F j, Y', strtotime($applicant['date_of_birth']))) : 'Not Provided' ?></span></div>
                <div class="meta-item"><span class="meta-label">Nationality</span><span class="meta-value"><?= htmlspecialchars($applicant['nationality'] ?: 'Not Provided') ?></span></div>
                <div class="meta-item"><span class="meta-label">Citizenship Status</span><span class="meta-value"><?= htmlspecialchars($applicant['citizenship_status'] ?: 'Not Provided') ?></span></div>
                <div class="meta-item"><span class="meta-label">Work Authorization</span><span class="meta-value"><?= htmlspecialchars($applicant['work_authorization_status'] ?: 'Not Provided') ?></span></div>
                <div class="meta-item"><span class="meta-label">Current Residential Address</span><span class="meta-value"><?= htmlspecialchars($applicant['address'] ?: 'Not Provided') ?></span></div>
                <div class="meta-item"><span class="meta-label">Permanent Address</span><span class="meta-value"><?php if (!empty($applicant['permanent_same_as_current'])): ?>Same as current address<?php else: ?><?= htmlspecialchars(implode(', ', array_filter([$applicant['permanent_address_line'] ?? '', $applicant['permanent_barangay'] ? 'Barangay ' . $applicant['permanent_barangay'] : '', $applicant['permanent_city'] ?? '', $applicant['permanent_province'] ?? '', $applicant['permanent_postal_code'] ?? '', $applicant['permanent_country'] ?? '']))) ?: 'Not Provided' ?><?php endif; ?></span></div>
            </div>
        </div>

        <!-- Submitted Applications Card -->
        <div class="profile-card">
            <div class="profile-card-header">
                <h4>Submitted Applications</h4>
            </div>
            <div class="applicant-applications-scroll">
                <table class="table applicant-applications-table">
                    <thead>
                        <tr>
                            <th>Position Title</th>
                            <th>Department</th>
                            <th>Employment Type</th>
                            <th>Linked Staffing Vacancy</th>
                            <th>Applied Date</th>
                            <th>Application Status</th>
                            <th>Current Activity / Next Action</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($applications as $app):
                            $rawStage = $app['current_stage'] ?? 'hr_processing';
                            $activity = workflowActivityStatus($app);
                            $isActive = ($app['status'] ?? '') === 'active';
                            $candidateVacancies = $vacanciesByPosition[(int)$app['position_id']] ?? [];
                            $linkedVacancy = !empty($app['vacancy_id']) ? (int)$app['vacancy_id'] : null;
                            $matchType = VacancyAutoAssignmentService::assess($candidateVacancies, $linkedVacancy);
                            $formId = 'application-settings-' . (int)$app['id'];
                        ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($app['position_name']) ?></strong><?php if ((int)($app['attempt_number']??1)>1): ?> <small>Attempt <?= (int)$app['attempt_number'] ?></small><?php endif; ?></td>
                                <td><?= htmlspecialchars($app['department_name']) ?></td>
                                <td>
                                    <?php if ($isAuthorized && $rawStage!=='dormant'): ?>
                                        <select name="employment_type" form="<?= $formId ?>" class="form-control applicant-settings-select" aria-label="Employment type" required>
                                            <?php if (empty($app['employment_type'])): ?><option value="" selected disabled>Select type</option><?php endif; ?>
                                            <option value="full_time" <?= ($app['employment_type'] ?? '') === 'full_time' ? 'selected' : '' ?>>Full-time</option>
                                            <option value="part_time" <?= ($app['employment_type'] ?? '') === 'part_time' ? 'selected' : '' ?>>Part-time</option>
                                        </select>
                                    <?php else: ?>
                                        <?= htmlspecialchars(($app['employment_type'] ?? '') === 'full_time' ? 'Full-time' : (($app['employment_type'] ?? '') === 'part_time' ? 'Part-time' : 'Not recorded')) ?>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($isAuthorized && $isActive): ?>
                                        <select name="vacancy_id" form="<?= $formId ?>" class="form-control applicant-settings-select" aria-label="Staffing vacancy for this application">
                                            <option value="" <?= $linkedVacancy === null ? 'selected' : '' ?>><?= $matchType === 'automatic' ? 'Automatic on hiring' : 'Not assigned' ?></option>
                                            <?php foreach ($candidateVacancies as $vacancy): ?>
                                                <option value="<?= (int)$vacancy['id'] ?>" <?= $linkedVacancy === (int)$vacancy['id'] ? 'selected' : '' ?>><?= htmlspecialchars($vacancy['subject_name']) ?> (<?= (int)$vacancy['remaining_slots'] ?> open, #<?= (int)$vacancy['id'] ?>)</option>
                                            <?php endforeach; ?>
                                            <?php if ($matchType === 'invalid'): ?>
                                                <option value="<?= $linkedVacancy ?>" selected disabled>Previous vacancy unavailable (#<?= $linkedVacancy ?>)</option>
                                            <?php endif; ?>
                                        </select>
                                        <?php if ($matchType === 'automatic'): ?>
                                            <div class="applicant-vacancy-hint">One match: <?= htmlspecialchars($candidateVacancies[0]['subject_name']) ?>. Auto-linked upon approval.</div>
                                        <?php elseif ($matchType === 'selection_required'): ?>
                                            <div class="applicant-vacancy-hint applicant-vacancy-hint--attention">Several matches: HR must choose before final approval.</div>
                                        <?php elseif ($matchType === 'no_vacancy'): ?>
                                            <div class="applicant-vacancy-hint">No unfilled vacancy for this position. Hiring can continue.</div>
                                        <?php elseif ($matchType === 'invalid'): ?>
                                            <div class="applicant-vacancy-hint applicant-vacancy-hint--attention">Existing link unavailable. Clear or replace it before approval.</div>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <?= !empty($app['vacancy_subject_name']) ? htmlspecialchars($app['vacancy_subject_name']) : 'Not assigned' ?>
                                    <?php endif; ?>
                                </td>
                                <td><?= htmlspecialchars(date('M d, Y', strtotime($app['applied_at']))) ?></td>
                                <td><span class="status-badge status-<?= htmlspecialchars(statusClass($app['status'])) ?>"><?= htmlspecialchars(statusLabel($app['status'])) ?></span></td>
                                <td>
                                    <span class="status-badge status-<?= htmlspecialchars(statusClass($rawStage)) ?>"><?= htmlspecialchars($activity['stage_label']) ?></span>
                                    <div class="applicant-activity-details">
                                        <strong><?= htmlspecialchars($activity['activity']) ?></strong><br>
                                        Next: <?= htmlspecialchars($activity['responsible']) ?>
                                    </div>
                                </td>
                                <td class="applicant-settings-actions">
                                    <?php if ($isAuthorized && $rawStage!=='dormant'): ?>
                                        <form method="post" id="<?= $formId ?>">
                                            <input type="hidden" name="action" value="update_application_settings">
                                            <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['vacancy_assignment_csrf']) ?>">
                                            <input type="hidden" name="applicant_id" value="<?= (int)$applicant['id'] ?>">
                                            <input type="hidden" name="application_id" value="<?= (int)$app['id'] ?>">
                                            <?php if (!$isActive): ?><input type="hidden" name="vacancy_id" value="<?= (int)($app['vacancy_id'] ?? 0) ?: '' ?>"><?php endif; ?>
                                            <button type="submit" class="btn btn-sm btn-outline-primary">Save</button>
                                        </form>
                                    <?php endif; ?>
                                    <?php if (!empty($app['hiring_process_id'])): ?>
                                        <?php if (in_array($rawStage, ['approved', 'denied', 'pull', 'dormant'], true)): ?>
                                            <a href="<?= $basePath ?>/modules/module5-workflow/export-dossier.php?id=<?= (int)$app['hiring_process_id'] ?>" target="_blank" rel="noopener" class="btn btn-sm btn-link">View Dossier</a>
                                        <?php else: ?>
                                            <a href="<?= $basePath ?>/modules/module5-workflow/hiring-process.php?stage=<?= urlencode($rawStage) ?>" class="btn btn-sm btn-link">Open Workflow</a>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <?php foreach ($applications as $app): ?>
            <?php if (!empty($app['hiring_process_id'])): ?>
                <?php $pipelineSteps = workflowPipelineSteps($app); $activity = workflowActivityStatus($app); ?>
                <div class="profile-card applicant-pipeline-card">
                    <div class="profile-card-header">
                        <div>
                            <h4>Hiring Pipeline — <?= htmlspecialchars($app['position_name']) ?> · Attempt <?= (int)($app['attempt_number']??1) ?></h4>
                            <div class="applicant-pipeline-subtitle">Current: <strong><?= htmlspecialchars($activity['activity']) ?></strong> · Next: <?= htmlspecialchars($activity['responsible']) ?></div>
                        </div>
                        <?php if ($activity['terminal']): ?>
                            <span class="status-badge status-<?= htmlspecialchars(statusClass($app['current_stage'])) ?>"><?= htmlspecialchars($activity['activity']) ?></span>
                        <?php endif; ?>
                    </div>
                    <div class="applicant-pipeline-steps">
                        <?php foreach ($pipelineSteps as $step): ?>
                            <div class="applicant-pipeline-step applicant-pipeline-step--<?= htmlspecialchars($step['state']) ?>">
                                <div class="applicant-pipeline-step-label"><?= htmlspecialchars($step['label']) ?></div>
                                <div class="applicant-pipeline-step-detail"><?= htmlspecialchars($step['detail']) ?></div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="applicant-pipeline-reason">
                        <?= htmlspecialchars($activity['reason']) ?>
                    </div>
                </div>
            <?php endif; ?>
        <?php endforeach; ?>
    </div>
</main>

<script src="<?= $basePath ?>/public/assets/js/module2.js"></script>
<?php include __DIR__ . '/../../app/views/layouts/footer.php'; ?>