<?php
require_once __DIR__.'/../../app/helpers/formatting.php';
// modules/module7-reports/statistical-reports.php

// 1. Core Bootstrapping & Configuration
require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers/auth.php';
require_once __DIR__ . '/../../app/helpers/permissions.php';
checkRole(['Academic Head', 'School Administrator']);
// The previous report views have been replaced with the analytics dashboard.
// Retain legacy CSV export URLs for existing operational workflows/bookmarks.
if (!in_array($_GET['export'] ?? '', ['csv', 'recruitment_csv'], true)) {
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
    'department_id' => $_GET['department_id'] ?? ''
];

$reportService = new ReportService($db);

// Handle CSV Export
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $facultyExportData = $reportService->getFacultyQualificationReport($filters, $roleName, $userDeptId);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=Faculty_Qualification_Report.csv');
    $output = fopen('php://output', 'w');
    if (!empty($facultyExportData)) {
        fputcsv($output, array_keys($facultyExportData[0]));
        foreach ($facultyExportData as $row) {
            fputcsv($output, $row);
        }
    }
    fclose($output);
    exit;
}

// Fetch Report Datasets
$stats = $reportService->getStatisticalSummaries(
    $roleName,
    $userDeptId,
    ($filters['department_id'] ?? '') !== '' ? (int)$filters['department_id'] : null
);
$facultyData = $reportService->getFacultyQualificationReport($filters, $roleName, $userDeptId);
$departments = $reportService->getDepartments();
$decisionSupport = $reportService->getRecruitmentDecisionSupportReport($filters, $roleName, $userDeptId);

// Export the new recruitment summaries in one CSV, with a report_type column
// so the different summary tables remain distinguishable in spreadsheet tools.
if (isset($_GET['export']) && $_GET['export'] === 'recruitment_csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=Recruitment_Decision_Support_Report.csv');
    header('X-Content-Type-Options: nosniff');
    $output = fopen('php://output', 'w');
    fputcsv($output, ['report_type', 'department', 'position', 'category', 'application_count', 'hired', 'rejected', 'pull_reserved', 'active', 'full_time', 'part_time', 'employment_type_unrecorded']);
    foreach ($decisionSupport['position_breakdown'] as $row) {
        fputcsv($output, ['position', $row['department_name'], $row['position_name'], '', $row['application_count'], $row['hired_count'], $row['rejected_count'], $row['pull_count'], $row['active_count'], '', '', '']);
    }
    foreach ($decisionSupport['department_breakdown'] as $row) {
        fputcsv($output, ['department', $row['department_name'], '', '', $row['application_count'], $row['hired_count'], $row['rejected_count'], $row['pull_count'], $row['active_count'], $row['full_time_count'], $row['part_time_count'], $row['employment_type_unrecorded']]);
    }
    foreach ($decisionSupport['employment_breakdown'] as $row) {
        fputcsv($output, ['employment_type', '', '', $row['employment_type'], $row['application_count'], '', '', '', '', '', '', '']);
    }
    foreach ($decisionSupport['stage_distribution'] as $row) {
        fputcsv($output, ['stage', '', '', $row['current_stage'], $row['application_count'], '', '', '', '', '', '', '']);
    }
    foreach ($decisionSupport['outcome_breakdown'] as $row) {
        fputcsv($output, ['outcome', '', '', $row['effective_status'], $row['application_count'], '', '', '', '', '', '', '']);
    }
    fclose($output);
    exit;
}

// 4. Render Layout
require_once __DIR__ . '/../../app/views/layouts/header.php';
require_once __DIR__ . '/../../app/views/layouts/navbar.php';
require_once __DIR__ . '/../../app/views/layouts/sidebar.php';
?>

<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/module7.css">

<main class="main-content">
    <div class="report-header">
        <div>
            <h2>Institutional Faculty & Hiring Statistical Reports</h2>
            <p class="text-muted">High-level executive KPIs, department analytics, and faculty qualification metrics.</p>
        </div>
        <div class="report-actions">
            <button onclick="window.print()" class="btn btn-secondary">Print Report</button>
            <a href="?<?php echo http_build_query(array_merge($_GET, ['export' => 'recruitment_csv'])); ?>" class="btn btn-primary">Export Recruitment Summary CSV</a>
            <a href="?<?php echo http_build_query(array_merge($_GET, ['export' => 'csv'])); ?>" class="btn btn-secondary">Export Faculty CSV</a>
        </div>
    </div>

    <div class="filter-card">
        <form method="GET" action="" class="filter-form">
            <div class="filter-group">
                <label for="department_id">Department</label>
                <select name="department_id" id="department_id">
                    <option value="">All Departments</option>
                    <?php foreach ($departments as $dept): ?>
                        <option value="<?= (int)$dept['id'] ?>" <?= ($filters['department_id'] ?? '') == $dept['id'] ? 'selected' : '' ?>><?= htmlspecialchars($dept['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-group filter-buttons">
                <button type="submit" class="btn btn-primary">Apply Filter</button>
                <a href="statistical-reports.php" class="btn btn-link">Reset</a>
            </div>
        </form>
    </div>

    <!-- Summary KPI Cards -->
    <div class="stats-grid">
        <div class="stat-card">
            <span class="stat-title">Total Applications</span>
            <span class="stat-value"><?= number_format($stats['total_applications'] ?? 0) ?></span>
            <span class="stat-desc">Within the selected department scope</span>
        </div>
        <div class="stat-card">
            <span class="stat-title">Avg MAQ Alignment</span>
            <span class="stat-value text-primary"><?= number_format($stats['avg_alignment'] ?? 0, 1) ?>%</span>
            <span class="stat-desc">Average for the selected department or institution</span>
        </div>
        <div class="stat-card">
            <span class="stat-title">Active Faculty</span>
            <span class="stat-value text-success"><?= number_format($stats['active_faculty'] ?? 0) ?></span>
            <span class="stat-desc">Converted from hiring</span>
        </div>
    </div>

    <?php
    $outcomeTotals = ['hired' => 0, 'rejected' => 0, 'pull' => 0, 'active' => 0, 'withdrawn' => 0];
    foreach ($decisionSupport['outcome_breakdown'] as $outcomeRow) {
        $key = $outcomeRow['effective_status'];
        if (array_key_exists($key, $outcomeTotals)) {
            $outcomeTotals[$key] = (int)$outcomeRow['application_count'];
        }
    }
    ?>

    <div class="stats-grid mt-4">
        <div class="stat-card"><span class="stat-title">Hired / Approved</span><span class="stat-value text-success"><?= number_format($outcomeTotals['hired']) ?></span><span class="stat-desc">Final recorded hiring outcomes</span></div>
        <div class="stat-card"><span class="stat-title">Rejected / Denied</span><span class="stat-value text-danger"><?= number_format($outcomeTotals['rejected']) ?></span><span class="stat-desc">Final recorded negative outcomes</span></div>
        <div class="stat-card"><span class="stat-title">PULL / Reserved</span><span class="stat-value"><?= number_format($outcomeTotals['pull']) ?></span><span class="stat-desc">Kept separate from rejection</span></div>
        <div class="stat-card"><span class="stat-title">Active / In Progress</span><span class="stat-value text-primary"><?= number_format($outcomeTotals['active']) ?></span><span class="stat-desc">Applications without a terminal outcome</span></div>
        <div class="stat-card"><span class="stat-title">Withdrawn</span><span class="stat-value"><?= number_format($outcomeTotals['withdrawn']) ?></span><span class="stat-desc">Applications recorded as withdrawn</span></div>
    </div>

    <div class="card mt-4">
        <div class="card-header"><h3>Recruitment Outcomes by Department</h3></div>
        <div class="table-responsive"><table class="report-table">
            <thead><tr><th>Department</th><th>Applications</th><th>Hired / Approved</th><th>Rejected / Denied</th><th>PULL / Reserved</th><th>Active</th><th>Full-time</th><th>Part-time</th><th>Type Not Recorded</th></tr></thead>
            <tbody>
            <?php if (empty($decisionSupport['department_breakdown'])): ?>
                <tr><td colspan="9" class="text-center">No recruitment records found for this selection.</td></tr>
            <?php else: foreach ($decisionSupport['department_breakdown'] as $row): ?>
                <tr><td><?= htmlspecialchars($row['department_name']) ?></td><td><?= number_format((int)$row['application_count']) ?></td><td><?= number_format((int)$row['hired_count']) ?></td><td><?= number_format((int)$row['rejected_count']) ?></td><td><?= number_format((int)$row['pull_count']) ?></td><td><?= number_format((int)$row['active_count']) ?></td><td><?= number_format((int)$row['full_time_count']) ?></td><td><?= number_format((int)$row['part_time_count']) ?></td><td><?= number_format((int)$row['employment_type_unrecorded']) ?></td></tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table></div>
    </div>

    <div class="card mt-4">
        <div class="card-header"><h3>Applications by Position</h3></div>
        <div class="table-responsive"><table class="report-table">
            <thead><tr><th>Department</th><th>Position</th><th>Applications</th><th>Hired / Approved</th><th>Rejected / Denied</th><th>PULL / Reserved</th><th>Active</th></tr></thead>
            <tbody>
            <?php if (empty($decisionSupport['position_breakdown'])): ?>
                <tr><td colspan="7" class="text-center">No applications found for the selected positions.</td></tr>
            <?php else: foreach ($decisionSupport['position_breakdown'] as $row): ?>
                <tr><td><?= htmlspecialchars($row['department_name']) ?></td><td><?= htmlspecialchars($row['position_name']) ?></td><td><?= number_format((int)$row['application_count']) ?></td><td><?= number_format((int)$row['hired_count']) ?></td><td><?= number_format((int)$row['rejected_count']) ?></td><td><?= number_format((int)$row['pull_count']) ?></td><td><?= number_format((int)$row['active_count']) ?></td></tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table></div>
    </div>

    <div class="card mt-4">
        <div class="card-header"><h3>Employment Type and Hiring-Stage Distribution</h3></div>
        <div class="table-responsive"><table class="report-table">
            <thead><tr><th>Summary</th><th>Category</th><th>Applications</th></tr></thead><tbody>
            <?php foreach ($decisionSupport['employment_breakdown'] as $row): ?>
                <tr><td>Employment Type</td><td><?= htmlspecialchars(ucwords(str_replace('_', ' ', $row['employment_type']))) ?></td><td><?= number_format((int)$row['application_count']) ?></td></tr>
            <?php endforeach; ?>
            <?php foreach ($decisionSupport['stage_distribution'] as $row): ?>
                <tr><td>Current Hiring Stage</td><td><?= htmlspecialchars(statusLabel($row['current_stage'])) ?></td><td><?= number_format((int)$row['application_count']) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    </div>

    <!-- Active Faculty Qualification Table -->
    <div class="card mt-4">
        <div class="card-header">
            <h3>Active Faculty Credential Summary</h3>
        </div>
        <div class="table-responsive">
            <table class="report-table">
                <thead>
                    <tr>
                        <th>Faculty Member</th>
                        <th>Department & Position</th>
                        <th>Employment Date</th>
                        <th>Recorded Credentials</th>
                        <th>Verified Credentials</th>
                        <th>Updates Logged</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($facultyData)): ?>
                        <tr><td colspan="6" class="text-center">No active faculty records found.</td></tr>
                    <?php else: ?>
                        <?php foreach ($facultyData as $fac): ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($fac['faculty_name']) ?></strong><br><small><?= htmlspecialchars($fac['email']) ?></small></td>
                                <td><?= htmlspecialchars($fac['department_name']) ?> — <?= htmlspecialchars($fac['position_name']) ?></td>
                                <td><?= $fac['employment_date'] ? date('M d, Y', strtotime($fac['employment_date'])) : 'N/A' ?></td>
                                <td><?= $fac['total_qualifications'] ?> items</td>
                                <td><span class="text-success fw-bold"><?= $fac['verified_credentials'] ?> verified</span></td>
                                <td><?= $fac['recent_updates_count'] ?> updates</td>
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