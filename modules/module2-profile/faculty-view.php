<?php
require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/models/Faculty.php';
require_once __DIR__ . '/../../app/models/Applicant.php';
require_once __DIR__ . '/../../app/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../../app/controllers/FacultyController.php';

$db = Database::getConnection();
$controller = new FacultyController($db);

// Handle status updates for existing faculty
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_status') {
    $controller->updateStatus();
}

$id = $_GET['id'] ?? null;
$data = $controller->view($id);
$faculty = $data['faculty'];
$assignedTeachingSubjects = [];
if (!empty($faculty['id'])) {
    $subjectAssignmentStmt = $db->prepare("SELECT ds.subject_name FROM faculty_subject_assignments fsa JOIN department_subjects ds ON ds.id = fsa.subject_id JOIN faculty f ON f.id = fsa.faculty_id JOIN positions p ON p.id = f.position_id AND p.department_id = ds.department_id WHERE fsa.faculty_id = :faculty_id AND fsa.status = 'active' AND ds.is_active = 1 ORDER BY ds.subject_name");
    $subjectAssignmentStmt->execute(['faculty_id' => (int)$faculty['id']]);
    $assignedTeachingSubjects = $subjectAssignmentStmt->fetchAll(PDO::FETCH_COLUMN);
}

$basePath = str_replace($_SERVER['DOCUMENT_ROOT'], '', str_replace('\\', '/', dirname(__DIR__, 2)));

$isAuthorized = hasRole('HR');

$pageTitle = "Faculty Record - " . ($faculty['full_name'] ?? '');
include __DIR__ . '/../../app/views/layouts/header.php';
include __DIR__ . '/../../app/views/layouts/navbar.php';
include __DIR__ . '/../../app/views/layouts/sidebar.php';

$initials = strtoupper(substr($faculty['first_name'] ?? 'F', 0, 1) . substr($faculty['last_name'] ?? 'R', 0, 1));
?>

<link rel="stylesheet" href="<?= $basePath ?>/public/assets/css/extracted-inline.css?v=<?= time() ?>">
<link rel="stylesheet" href="<?= $basePath ?>/public/assets/css/module2.css?v=<?= time() ?>">
<link rel="stylesheet" href="<?= $basePath ?>/public/assets/css/extracted-modules-module2-profile-faculty-view.css?v=<?= time() ?>">

<main class="main-content">
    <div class="container-fluid u-ex-17f160a6f6">
        <!-- Top Banner: Hiring Process Completed (Sample UI Page 6) -->
        <div class="status-banner-success">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
                <polyline points="22 4 12 14.01 9 11.01"></polyline>
            </svg>
            <span>Hiring Process Completed &bull; Now Official Active Faculty Member</span>
        </div>

        <!-- Workflow Stepper (Sample UI Page 6) -->
        <div class="workflow-stepper">
            <div class="stepper-item completed">
                <div class="stepper-circle">&check;</div>
                <span class="stepper-label">Admin Approval</span>
                <div class="stepper-line"></div>
            </div>
            <div class="stepper-item completed">
                <div class="stepper-circle">&check;</div>
                <span class="stepper-label">Contract Processing</span>
                <div class="stepper-line"></div>
            </div>
            <div class="stepper-item active">
                <div class="stepper-circle">3</div>
                <span class="stepper-label">Faculty Record</span>
                <div class="stepper-line"></div>
            </div>
            <div class="stepper-item">
                <div class="stepper-circle">4</div>
                <span class="stepper-label">Qualification Monitoring</span>
            </div>
        </div>

        <!-- Section Toolbar with Action Buttons (Sample UI Page 6) -->
        <div class="section-toolbar">
            <div>
                <h2>Faculty Record</h2>
                <p class="text-muted">Faculty ID: FAC-<?= str_pad((int)($faculty['id'] ?? 0), 5, '0', STR_PAD_LEFT) ?> &bull; Official Institutional Profile</p>
            </div>
            <div class="d-flex align-items-center gap-2">
                <a href="<?= $basePath ?>/modules/module2-profile/faculty.php" class="btn btn-secondary btn-sm">&larr; Faculty Roster</a>
                <a href="<?= $basePath ?>/modules/module6-monitoring/faculty-monitor.php" class="btn btn-primary btn-sm">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <polyline points="22 12 18 12 15 21 9 3 6 12 2 12"></polyline>
                    </svg>
                    <span>Go to Monitoring</span>
                </a>
            </div>
        </div>

        <?php if (!empty($_SESSION['flash_success'])): ?>
            <div class="alert alert-success">
                <?= htmlspecialchars($_SESSION['flash_success']); unset($_SESSION['flash_success']); ?>
            </div>
        <?php endif; ?>

        <?php if ($faculty): ?>
            <!-- Identity Header Card (Sample UI Page 6) -->
            <div class="card mb-4">
                <div class="profile-identity-block">
                    <div class="profile-avatar avatar-green">
                        <?= $initials ?>
                    </div>
                    <div class="profile-identity-info">
                        <div class="d-flex align-items-center gap-3">
                            <h3><?= htmlspecialchars($faculty['full_name']) ?></h3>
                            <span class="badge status-approved">&bull; <?= ucfirst($faculty['status']) ?> Faculty</span>
                        </div>
                        <div class="meta-text">
                            <strong><?= htmlspecialchars($faculty['position_name']) ?></strong> &bull; <?= htmlspecialchars($faculty['department_name']) ?>
                        </div>
                    </div>
                    <?php if (!empty($faculty['applicant_id'])): ?>
                        <a href="<?= $basePath ?>/modules/module2-profile/applicant-view.php?id=<?= $faculty['applicant_id'] ?>" class="btn btn-outline-primary btn-sm">
                            View Candidate Dossier
                        </a>
                    <?php endif; ?>
                </div>

                <!-- Key Stats Strip Pills Row (Sample UI Page 6) -->
                <div class="faculty-stats-strip">
                    <span class="faculty-stat-pill">Employment: <strong>Permanent</strong></span>
                    <span class="faculty-stat-pill">Status: <strong><?= ucfirst($faculty['status']) ?></strong></span>
                    <span class="faculty-stat-pill">MAQ: <strong>See Qualification Assessment</strong></span>
                    <span class="faculty-stat-pill">Demo Rating: <strong>Satisfactory</strong></span>
                    <span class="faculty-stat-pill">Academic Load: <strong>18 units / semester</strong></span>
                </div>

                <!-- Navigation Tabs Strip (Sample UI Page 6) -->
                <div class="nav-tabs-strip">
                    <span class="nav-tab-item active">Personal Information</span>
                    <span class="nav-tab-item">Educational Background</span>
                    <span class="nav-tab-item">Teaching Experience</span>
                    <span class="nav-tab-item">Industry Experience</span>
                    <span class="nav-tab-item">Qualifications &amp; Licenses</span>
                    <span class="nav-tab-item">Research &amp; Publications</span>
                    <span class="nav-tab-item">Seminars &amp; Training</span>
                </div>

                <!-- 3-Column Key-Value Display Grid (Sample UI Page 6) -->
                <div class="meta-grid-3 mb-4">
                    <div class="meta-item">
                        <span class="meta-label">Last Name</span>
                        <span class="meta-value"><?= htmlspecialchars($faculty['last_name'] ?? '—') ?></span>
                    </div>
                    <div class="meta-item">
                        <span class="meta-label">First Name</span>
                        <span class="meta-value"><?= htmlspecialchars($faculty['first_name'] ?? '—') ?></span>
                    </div>
                    <div class="meta-item">
                        <span class="meta-label">Middle Name</span>
                        <span class="meta-value"><?= htmlspecialchars($faculty['middle_name'] ?? 'None') ?></span>
                    </div>

                    <div class="meta-item">
                        <span class="meta-label">Email Address</span>
                        <span class="meta-value"><?= htmlspecialchars($faculty['email'] ?? 'Not Specified') ?></span>
                    </div>
                    <div class="meta-item">
                        <span class="meta-label">Contact Number</span>
                        <span class="meta-value"><?= htmlspecialchars($faculty['phone'] ?? 'Not Specified') ?></span>
                    </div>
                    <div class="meta-item">
                        <span class="meta-label">Effectivity / Employment Date</span>
                        <span class="meta-value"><?= $faculty['employment_date'] ? date('F d, Y', strtotime($faculty['employment_date'])) : 'Official Roster' ?></span>
                    </div>

                    <div class="meta-item">
                        <span class="meta-label">College / Department</span>
                        <span class="meta-value"><?= htmlspecialchars($faculty['department_name'] ?? '—') ?></span>
                    </div>
                    <div class="meta-item">
                        <span class="meta-label">Academic Position</span>
                        <span class="meta-value"><?= htmlspecialchars($faculty['position_name'] ?? '—') ?></span>
                    </div>
                    <div class="meta-item">
                        <span class="meta-label">Faculty Record Number</span>
                        <span class="meta-value">FAC-<?= date('Y') ?>-<?= str_pad((int)$faculty['id'], 4, '0', STR_PAD_LEFT) ?></span>
                    </div>

                    <div class="meta-item u-ex-a66f410a61">
                        <span class="meta-label">Permanent Residential Address</span>
                        <span class="meta-value"><?= htmlspecialchars($faculty['address'] ?? 'Official address on record with HR personnel') ?></span>
                    </div>
                </div>

                <div class="card mb-4 u-ex-a88071cf58">
                    <h4 class="u-ex-d462248a40">Assigned Teaching Subjects</h4>
                    <?php if ($assignedTeachingSubjects): ?>
                        <div class="u-ex-40e9468d96"><?php foreach ($assignedTeachingSubjects as $assignedSubjectName): ?><span class="badge bg-primary"><?= htmlspecialchars($assignedSubjectName) ?></span><?php endforeach; ?></div>
                    <?php else: ?>
                        <p class="text-muted u-ex-ef0b7a1148">No teaching subjects have been assigned by the Program Head yet.</p>
                    <?php endif; ?>
                </div>

                <!-- Status Update Form -->
                <?php if ($isAuthorized): ?>
                    <div class="u-ex-67419dbf56">
                        <form method="POST" action="" class="d-flex align-items-center gap-3">
                            <input type="hidden" name="action" value="update_status">
                            <input type="hidden" name="id" value="<?= $faculty['id'] ?>">
                            <label class="u-ex-044ad87002">Faculty Status:</label>
                            <select name="status" class="form-control u-ex-32ea9acf63">
                                <option value="active" <?= $faculty['status'] === 'active' ? 'selected' : '' ?>>Active Faculty</option>
                                <option value="inactive" <?= $faculty['status'] === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                            </select>
                            <button type="submit" class="btn btn-primary btn-sm">Update Status</button>
                        </form>
                    </div>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="card">
                <p class="text-muted">Faculty record not found.</p>
            </div>
        <?php endif; ?>
    </div>
</main>

<script src="<?= $basePath ?>/public/assets/js/module2.js"></script>
<?php include __DIR__ . '/../../app/views/layouts/footer.php'; ?>