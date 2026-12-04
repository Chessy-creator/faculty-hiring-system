<?php
require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../../app/middleware/RoleMiddleware.php';
require_once __DIR__ . '/../../app/controllers/ApplicantController.php';

$db = Database::getConnection();
$controller = new ApplicantController($db);
$data = $controller->index();

$applicants = $data['applicants'];
$departments = $data['departments'];
$filters = $data['filters'];

$pageTitle = "Applicant Management";
include __DIR__ . '/../../app/views/layouts/header.php';
include __DIR__ . '/../../app/views/layouts/navbar.php';
include __DIR__ . '/../../app/views/layouts/sidebar.php';

// Calculate dynamic base path for XAMPP subfolders
$basePath = str_replace($_SERVER['DOCUMENT_ROOT'], '', str_replace('\\', '/', dirname(__DIR__, 2)));
$isAuthorized = hasRole('HR');

$avatarColors = ['avatar-blue', 'avatar-indigo', 'avatar-purple', 'avatar-teal', 'avatar-orange', 'avatar-green'];
?>

<link rel="stylesheet" href="<?= $basePath ?>/public/assets/css/extracted-inline.css?v=<?= time() ?>">
<link rel="stylesheet" href="<?= $basePath ?>/public/assets/css/module2.css?v=<?= time() ?>">
<link rel="stylesheet" href="<?= $basePath ?>/public/assets/css/extracted-modules-module2-profile-applicants.css?v=<?= time() ?>">

<main class="main-content">
    <div class="container-fluid">
        <!-- Header Section (Sample UI Page 3) -->
        <div class="section-toolbar">
            <div>
                <h2>Applicant Management</h2>
                <p class="text-muted"><?= count($applicants) ?> total registered applicants &bull; Academic Year 2024–2025</p>
            </div>
            <div class="d-flex align-items-center gap-2">
                <?php if ($isAuthorized): ?>
                    <a href="<?= $basePath ?>/intake/index.php" class="btn btn-primary btn-sm">Applicant Intake</a>
                <?php endif; ?>
            </div>
        </div>

        <!-- Filter Bar with Search & Department dropdown (Sample UI Page 3) -->
        <div class="card mb-4 u-ex-94bfdd650b">
            <form method="GET" action="" class="d-flex flex-wrap align-items-center justify-content-between gap-3">
                <div class="d-flex align-items-center gap-3 flex-grow-1 u-ex-2e56d2900a">
                    <div class="search-pill-wrap flex-grow-1 u-ex-5320e2c7bf">
                        <svg class="search-pill-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="11" cy="11" r="8"></circle>
                            <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
                        </svg>
                        <input type="text" name="search" class="applicant-search-input" placeholder="Search by name, email or position..." value="<?= htmlspecialchars($filters['search']) ?>">
                    </div>

                    <select name="department_id" class="form-control u-ex-cc37ecfc4c" onchange="this.form.submit()">
                        <option value="">All Departments</option>
                        <?php foreach ($departments as $dept): ?>
                            <option value="<?= $dept['id'] ?>" <?= $filters['department_id'] == $dept['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($dept['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="d-flex align-items-center gap-2">
                    <button type="submit" class="btn btn-primary btn-sm">Filter</button>
                    <?php if (!empty($filters['search']) || !empty($filters['department_id'])): ?>
                        <a href="<?= $basePath ?>/modules/module2-profile/applicants.php" class="btn btn-secondary btn-sm">Reset</a>
                    <?php endif; ?>
                </div>
            </form>
        </div>

        <!-- Applicant Modern Table (Sample UI Page 3) -->
        <div class="table-container">
            <table class="table">
                <thead>
                    <tr>
                        <th>Applicant</th>
                        <th>Position / Department</th>
                        <th>Applications</th>
                        <th>Latest Status</th>
                        <th>Registered Date</th>
                        <th class="text-right">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($applicants)): ?>
                        <tr><td colspan="6" class="text-center text-muted u-ex-e6071cdce4">No applicant records match your query.</td></tr>
                    <?php else: ?>
                        <?php 
                        $colorIdx = 0;
                        foreach ($applicants as $app): 
                            $avatarColor = $avatarColors[$colorIdx % count($avatarColors)];
                            $colorIdx++;
                            $initials = strtoupper(substr($app['first_name'] ?? 'A', 0, 1) . substr($app['last_name'] ?? 'P', 0, 1));
                        ?>
                            <tr>
                                <td>
                                    <div class="table-applicant-cell">
                                        <div class="table-avatar <?= $avatarColor ?>">
                                            <?= $initials ?>
                                        </div>
                                        <div class="table-applicant-info">
                                            <a href="<?= $basePath ?>/modules/module2-profile/applicant-view.php?id=<?= $app['id'] ?>" class="table-applicant-name">
                                                <?= htmlspecialchars($app['full_name']) ?>
                                            </a>
                                            <span class="table-applicant-dept"><?= htmlspecialchars($app['email'] ?? 'No email') ?></span>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <div class="u-ex-a68ea163f2">
                                        <?= htmlspecialchars($app['department_name'] ?? 'Faculty Applicant') ?>
                                    </div>
                                    <div class="u-ex-ddf677400a">
                                        <?= htmlspecialchars($app['phone'] ?? '—') ?>
                                    </div>
                                </td>
                                <td>
                                    <span class="badge u-ex-5de3154e6e">
                                        <?= $app['total_applications'] ?> position(s)
                                    </span>
                                </td>
                                <td>
                                    <?php if ($app['latest_status']): ?>
                                        <span class="status-badge status-<?= strtolower($app['latest_status']) ?>">
                                            <?= ucfirst($app['latest_status']) ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="text-muted">Unassigned</span>
                                    <?php endif; ?>
                                </td>
                                <td><?= date('M d, Y', strtotime($app['created_at'])) ?></td>
                                <td class="text-right">
                                    <div class="table-actions u-ex-177c6f0ecf">
                                        <a href="<?= $basePath ?>/modules/module2-profile/applicant-view.php?id=<?= $app['id'] ?>" class="action-btn-icon" title="View Profile">
                                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
                                                <circle cx="12" cy="12" r="3"></circle>
                                            </svg>
                                        </a>
                                        <?php if ($isAuthorized): ?>
                                            <a href="<?= $basePath ?>/modules/module2-profile/applicant-edit.php?id=<?= $app['id'] ?>" class="action-btn-icon" title="Edit Applicant">
                                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                    <path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path>
                                                    <path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path>
                                                </svg>
                                            </a>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>

            <!-- Pagination Bar (Sample UI Page 3) -->
            <div class="pagination-wrap">
                <span>Showing <?= count($applicants) ?> of <?= count($applicants) ?> applicants</span>
                <div class="pagination-controls">
                    <button type="button" class="page-btn active">1</button>
                </div>
            </div>
        </div>
    </div>
</main>

<script src="<?= $basePath ?>/public/assets/js/module2.js"></script>
<?php include __DIR__ . '/../../app/views/layouts/footer.php'; ?>