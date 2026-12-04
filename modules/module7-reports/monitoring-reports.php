<?php
require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers/auth.php';
require_once __DIR__ . '/../../app/helpers/permissions.php';
require_once __DIR__ . '/../../app/services/ReportService.php';

checkRole(['HR', 'Program Head', 'Academic Head', 'School Administrator']);
// The previous report views have been replaced with the analytics dashboard.
// Retain legacy CSV export URLs for existing operational workflows/bookmarks.
if (($_GET['export'] ?? '') !== 'csv') {
    header('Location: ' . BASE_URL . '/modules/module7-reports/index.php', true, 302);
    exit;
}


$currentUser = $_SESSION['user'] ?? [];
$roleName = $currentUser['role_name'] ?? '';
$userDeptId = $currentUser['department_id'] ?? null;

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

$filters = [
    'stage'         => $_GET['stage'] ?? '',
    'status'        => $_GET['status'] ?? '',
    'department_id' => $_GET['department_id'] ?? '',
    'search'        => trim($_GET['search'] ?? '')
];

$reportService = new ReportService($db);
$processes = $reportService->getHiringMonitoringReport($filters, $roleName, $userDeptId);
$departments = $reportService->getDepartments();

if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=Hiring_Process_Monitoring_Report.csv');
    header('X-Content-Type-Options: nosniff');
    $output = fopen('php://output', 'w');
    if (!empty($processes)) {
        fputcsv($output, array_keys($processes[0]));
        foreach ($processes as $row) {
            fputcsv($output, $row);
        }
    } else {
        fputcsv($output, ['No data available for export']);
    }
    fclose($output);
    exit;
}

// monitoring-reports.php
require_once __DIR__ . '/../../app/views/layouts/header.php';
require_once __DIR__ . '/../../app/views/layouts/navbar.php';
require_once __DIR__ . '/../../app/views/layouts/sidebar.php';
?>

<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/module7.css">

<main class="main-content">
    <div class="report-header">
        <div>
            <h2>Hiring Process Lifecycle & Bottleneck Reports</h2>
            <p class="text-muted">Track candidate stage progression, days in pipeline, and workflow action history.</p>
        </div>
        <div class="report-actions">
            <button onclick="window.print()" class="btn btn-secondary">Print</button>
            <a href="?<?php echo http_build_query(array_merge($_GET, ['export' => 'csv'])); ?>" class="btn btn-primary">Export CSV</a>
        </div>
    </div>

    <!-- Filters -->
    <div class="filter-card">
        <form method="GET" action="" class="filter-form">
            <div class="filter-group">
                <label for="stage">Current Stage</label>
                <select name="stage" id="stage">
                    <option value="">All Stages</option>
                    <option value="hr_processing" <?= ($filters['stage'] == 'hr_processing') ? 'selected' : '' ?>>HR Processing</option>
                    <option value="teaching_demo" <?= ($filters['stage'] == 'teaching_demo') ? 'selected' : '' ?>>Teaching Demo</option>
                    <option value="program_head_initial_interview" <?= ($filters['stage'] == 'program_head_initial_interview') ? 'selected' : '' ?>>Program Head Initial Interview</option>
                    <option value="academic_head_interview" <?= ($filters['stage'] == 'academic_head_interview') ? 'selected' : '' ?>>Academic Head Interview</option>
                    <option value="school_administration_interview" <?= ($filters['stage'] == 'school_administration_interview') ? 'selected' : '' ?>>School Administration Interview</option>
                    <option value="approved" <?= ($filters['stage'] == 'approved') ? 'selected' : '' ?>>Approved</option>
                    <option value="denied" <?= ($filters['stage'] == 'denied') ? 'selected' : '' ?>>Denied</option>
                    <option value="pull" <?= ($filters['stage'] == 'pull') ? 'selected' : '' ?>>PULL / Reserved</option>
                </select>
            </div>

            <div class="filter-group">
                <label for="status">Effective Status</label>
                <select name="status" id="status">
                    <option value="">All Statuses</option>
                    <option value="active" <?= ($filters['status'] ?? '') === 'active' ? 'selected' : '' ?>>Active</option>
                    <option value="hired" <?= ($filters['status'] ?? '') === 'hired' ? 'selected' : '' ?>>Hired</option>
                    <option value="rejected" <?= ($filters['status'] ?? '') === 'rejected' ? 'selected' : '' ?>>Rejected</option>
                    <option value="pull" <?= ($filters['status'] ?? '') === 'pull' ? 'selected' : '' ?>>PULL / Reserved</option>
                    <option value="withdrawn" <?= ($filters['status'] ?? '') === 'withdrawn' ? 'selected' : '' ?>>Withdrawn</option>
                </select>
            </div>

            <div class="filter-group">
                <label for="department_id">Department</label>
                <select name="department_id" id="department_id">
                    <option value="">All Departments</option>
                    <?php foreach ($departments as $dept): ?>
                        <option value="<?= (int)$dept['id'] ?>" <?= ($filters['department_id'] ?? '') == $dept['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($dept['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="filter-group">
                <label for="search">Search Applicant</label>
                <input type="text" name="search" id="search" value="<?= htmlspecialchars($filters['search'] ?? '') ?>" placeholder="Name or email...">
            </div>

            <div class="filter-group filter-buttons">
                <button type="submit" class="btn btn-primary">Filter</button>
                <a href="monitoring-reports.php" class="btn btn-link">Reset</a>
            </div>
        </form>
    </div>

    <!-- Pipeline Table -->
    <div class="card">
        <div class="table-responsive">
            <table class="report-table">
                <thead>
                    <tr>
                        <th>Applicant</th>
                        <th>Department & Position</th>
                        <th>Current Stage</th>
                        <th>Effective Status</th>
                        <th>Started At</th>
                        <th>Time in Pipeline</th>
                        <th>Actions Logged</th>
                        <th>Last Activity</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($processes)): ?>
                        <tr><td colspan="8" class="text-center">No hiring processes recorded.</td></tr>
                    <?php else: ?>
                        <?php foreach ($processes as $proc): ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($proc['applicant_name']) ?></strong></td>
                                <td><?= htmlspecialchars($proc['department_name']) ?><br><small><?= htmlspecialchars($proc['position_name']) ?></small></td>
                                <td><span class="status-badge status-<?= htmlspecialchars(statusClass($proc['current_stage'])) ?>"><?= htmlspecialchars(statusLabel($proc['current_stage'])) ?></span></td>
                                <td><span class="status-badge status-<?= htmlspecialchars(statusClass($proc['effective_status'] ?? $proc['application_status'])) ?>"><?= htmlspecialchars(statusLabel($proc['effective_status'] ?? $proc['application_status'])) ?></span></td>
                                <td><?= date('M d, Y', strtotime($proc['started_at'])) ?></td>
                                <td>
                                    <span class="<?= ($proc['total_days_in_pipeline'] > 30) ? 'text-danger fw-bold' : '' ?>">
                                        <?= $proc['total_days_in_pipeline'] ?> Days
                                    </span>
                                </td>
                                <td><?= $proc['action_count'] ?> actions</td>
                                <td><?= $proc['last_activity_date'] ? date('M d, Y H:i', strtotime($proc['last_activity_date'])) : 'None' ?></td>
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