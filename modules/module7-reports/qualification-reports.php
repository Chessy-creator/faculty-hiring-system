<?php
// modules/module7-reports/qualification-reports.php

// 1. Core Bootstrapping & Configuration
require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers/auth.php';
require_once __DIR__ . '/../../app/helpers/permissions.php';
checkRole(['HR', 'Program Head', 'Academic Head', 'School Administrator']);
// The previous report views have been replaced with the analytics dashboard.
// Retain legacy CSV export URLs for existing operational workflows/bookmarks.
if (true) {
    header('Location: ' . BASE_URL . '/modules/module7-reports/index.php', true, 302);
    exit;
}

require_once __DIR__ . '/../../app/services/ReportService.php';

if (!isAuthenticated()) {
    header('Location: ' . (defined('BASE_URL') ? BASE_URL : '/faculty_hiring_system') . '/modules/module1-auth/login.php');
    exit;
}

// Resolve Database Connection Variable
if (!isset($db) || $db === null) {
    if (isset($pdo)) {
        $db = $pdo;
    } elseif (isset($conn)) {
        $db = $conn;
    } elseif (class_exists('Database') && method_exists('Database', 'getConnection')) {
        $db = Database::getConnection();
    } elseif (function_exists('getDBConnection')) {
        $db = getDBConnection();
    }
}

// 2. Extract Session User Info
$currentUser = $_SESSION['user'] ?? [];
$roleName = $currentUser['role_name'] ?? '';
$userDeptId = $currentUser['department_id'] ?? null;

// 3. Initialize Filters & Data Service
$filters = [
    'department_id' => $_GET['department_id'] ?? '',
    'position_id'   => $_GET['position_id'] ?? '',
    'min_alignment' => $_GET['min_alignment'] ?? '',
    'min_matched'   => $_GET['min_matched'] ?? '',
    'category'      => $_GET['category'] ?? '',
    'search'        => $_GET['search'] ?? ''
];

$reportService = new ReportService($db);

// Fetch Datasets
$reportData  = $reportService->getQualificationSummaryReport($filters, $roleName, $userDeptId);
$gapData     = $reportService->getQualificationGapReport($filters, $roleName, $userDeptId);
$departments = $reportService->getDepartments();
$positions = $reportService->getPositions();

// 4. Render Layout
require_once __DIR__ . '/../../app/views/layouts/header.php';
require_once __DIR__ . '/../../app/views/layouts/navbar.php';
require_once __DIR__ . '/../../app/views/layouts/sidebar.php';
?>

<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/module7.css">

<main class="main-content">
    <div class="report-header">
        <div>
            <h2>Qualification & MAQ Assessment Reports</h2>
            <p class="text-muted">Review applicant MAQ requirement matches and identified qualification gaps.</p>
        </div>
    </div>

    <!-- Filter Toolbar -->
    <div class="filter-card">
        <form method="GET" action="" class="filter-form">
            <div class="filter-group">
                <label for="department_id">Department</label>
                <select name="department_id" id="department_id" onchange="this.form.submit()">
                    <option value="">All Departments</option>
                    <?php foreach ($departments as $dept): ?>
                        <option value="<?= $dept['id'] ?>" <?= ($filters['department_id'] == $dept['id']) ? 'selected' : '' ?>>
                            <?= htmlspecialchars($dept['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="filter-group">
                <label for="position_id">Position</label>
                <select name="position_id" id="position_id">
                    <option value="">All Positions</option>
                    <?php foreach ($positions as $position): ?>
                        <option value="<?= (int)$position['id'] ?>" <?= ($filters['position_id'] == $position['id']) ? 'selected' : '' ?>>
                            <?= htmlspecialchars($position['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="filter-group">
                <label for="category">MAQ Requirement Type</label>
                <select name="category" id="category">
                    <option value="">All Types</option>
                    <?php foreach (['subject','education','license','certification','training','teaching_experience','industry_experience','research','other'] as $category): ?>
                        <option value="<?= $category ?>" <?= ($filters['category'] === $category) ? 'selected' : '' ?>>
                            <?= htmlspecialchars(ucfirst(str_replace('_', ' ', $category))) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="filter-group">
                <label for="min_matched">Minimum Matched MAQ Subjects</label>
                <input type="number" name="min_matched" id="min_matched" min="0" placeholder="e.g. 3" value="<?= htmlspecialchars($filters['min_matched']) ?>">
            </div>

            <div class="filter-group">
                <label for="search">Search Applicant / Title</label>
                <input type="text" name="search" id="search" placeholder="Search name or credential..." value="<?= htmlspecialchars($filters['search']) ?>">
            </div>

            <div class="filter-group filter-buttons">
                <button type="submit" class="btn btn-primary">Apply Filters</button>
                <a href="qualification-reports.php" class="btn btn-link">Reset</a>
            </div>
        </form>
    </div>

    <!-- Section 1: Qualification & Alignment Overview -->
    <div class="card mb-4">
        <div class="card-header">
            <h3>Applicant Qualification & Alignment Summaries</h3>
        </div>
        <div class="table-responsive">
            <table class="report-table">
                <thead>
                    <tr>
                        <th>Applicant</th>
                        <th>Position Applied</th>
                        <th>Department</th>
                        <th>MAQ Version</th>
                        <th>Matches</th>
                        <th>MAQ Comparison</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($reportData)): ?>
                        <tr><td colspan="7" class="text-center">No qualification records match the selected criteria.</td></tr>
                    <?php else: ?>
                        <?php foreach ($reportData as $row): ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($row['applicant_name']) ?></strong><br><small><?= htmlspecialchars($row['email']) ?></small></td>
                                <td><?= htmlspecialchars($row['position_name']) ?></td>
                                <td><?= htmlspecialchars($row['department_name']) ?></td>
                                <td><span class="badge badge-info"><?= htmlspecialchars($row['maq_version'] ?? 'N/A') ?></span></td>
                                <td><?= (int)$row['matched_count'] ?> / <?= (int)$row['required_count'] ?> Required</td>
                                <td>
                                    <strong><?= (int)$row['matched_count'] ?> / <?= (int)$row['required_count'] ?> matched</strong>
                                    <?php if ((int)$row['matched_count'] !== (int)$row['required_count']): ?>
                                        <br><small class="text-muted"><?= max(0, (int)$row['required_count'] - (int)$row['matched_count']) ?> missing</small>
                                    <?php else: ?>
                                        <br><small class="text-muted">No MAQ subject gaps recorded</small>
                                    <?php endif; ?>
                                </td>
                                <td><span class="status-badge status-<?= htmlspecialchars(statusClass($row['application_status'])) ?>"><?= htmlspecialchars(statusLabel($row['application_status'])) ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Section 2: Qualification Gap Analysis Report -->
    <div class="card">
        <div class="card-header">
            <h3>Identified Qualification Gaps (Missing Required MAQ Subjects)</h3>
        </div>
        <div class="table-responsive">
            <table class="report-table">
                <thead>
                    <tr>
                        <th>Applicant Name</th>
                        <th>Department & Position</th>
                        <th>Category</th>
                        <th>Missing Required Subject / MAQ Requirement</th>
                        <th>Gap Notes</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($gapData)): ?>
                        <tr><td colspan="5" class="text-center">No active qualification gaps found for current filters.</td></tr>
                    <?php else: ?>
                        <?php foreach ($gapData as $gap): ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($gap['applicant_name']) ?></strong></td>
                                <td><?= htmlspecialchars($gap['department_name']) ?> — <?= htmlspecialchars($gap['position_name']) ?></td>
                                <td><span class="category-tag"><?= ucfirst(str_replace('_', ' ', $gap['category'])) ?></span></td>
                                <td class="text-danger"><strong><?= htmlspecialchars($gap['missing_criterion']) ?></strong></td>
                                <td><small><?= htmlspecialchars($gap['gap_notes'] ?? 'No additional notes provided.') ?></small></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</main>

<script src="<?= BASE_URL ?>/public/assets/js/module7.js"></script>
<?php require_once __DIR__ . '/../../app/views/layouts/footer.php'; ?>