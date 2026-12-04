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
    'department_id'  => $_GET['department_id'] ?? '',
    'recommendation' => $_GET['recommendation'] ?? '',
    'date_from'      => $_GET['date_from'] ?? '',
    'date_to'        => $_GET['date_to'] ?? ''
];

$reportService = new ReportService($db);
$evaluations = $reportService->getEvaluationSummaryReport($filters, $roleName, $userDeptId);
$departments = $reportService->getDepartments();

if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=Evaluation_And_Endorsement_Report.csv');
    header('X-Content-Type-Options: nosniff');
    $output = fopen('php://output', 'w');
    if (!empty($evaluations)) {
        fputcsv($output, array_keys($evaluations[0]));
        foreach ($evaluations as $row) {
            fputcsv($output, $row);
        }
    } else {
        fputcsv($output, ['No data available for export']);
    }
    fclose($output);
    exit;
}

// evaluation-reports.php
require_once __DIR__ . '/../../app/views/layouts/header.php';
require_once __DIR__ . '/../../app/views/layouts/navbar.php';
require_once __DIR__ . '/../../app/views/layouts/sidebar.php';
?>

<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/module7.css">

<main class="main-content">
    <div class="report-header">
        <div>
            <h2>Teaching Demo & Endorsement Evaluation Reports</h2>
            <p class="text-muted">Consolidated evaluations, teaching demonstration scores, and Program Head recommendations.</p>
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
                <label for="department_id">Department</label>
                <select name="department_id" id="department_id">
                    <option value="">All Departments</option>
                    <?php foreach ($departments as $dept): ?>
                        <option value="<?= $dept['id'] ?>" <?= ($filters['department_id'] == $dept['id']) ? 'selected' : '' ?>>
                            <?= htmlspecialchars($dept['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="filter-group">
                <label for="recommendation">Recommendation</label>
                <select name="recommendation" id="recommendation">
                    <option value="">All Recommendations</option>
                    <option value="Highly Recommended" <?= ($filters['recommendation'] == 'Highly Recommended') ? 'selected' : '' ?>>Highly Recommended</option>
                    <option value="Conditionally Recommended" <?= ($filters['recommendation'] == 'Conditionally Recommended') ? 'selected' : '' ?>>Conditionally Recommended</option>
                    <option value="Not Recommended" <?= ($filters['recommendation'] == 'Not Recommended') ? 'selected' : '' ?>>Not Recommended</option>
                </select>
            </div>

            <div class="filter-group">
                <label for="date_from">Demo Date From</label>
                <input type="date" name="date_from" id="date_from" value="<?= htmlspecialchars($filters['date_from'] ?? '') ?>">
            </div>

            <div class="filter-group">
                <label for="date_to">Demo Date To</label>
                <input type="date" name="date_to" id="date_to" value="<?= htmlspecialchars($filters['date_to'] ?? '') ?>">
            </div>

            <div class="filter-group filter-buttons">
                <button type="submit" class="btn btn-primary">Filter</button>
                <a href="evaluation-reports.php" class="btn btn-link">Reset</a>
            </div>
        </form>
    </div>

    <!-- Data Table -->
    <div class="card">
        <div class="table-responsive">
            <table class="report-table">
                <thead>
                    <tr>
                        <th>Demo Date</th>
                        <th>Applicant</th>
                        <th>Department / Position</th>
                        <th>Evaluator</th>
                        <th>Score (official / 100; earlier evaluations retain legacy scale)</th>
                        <th>Recommendation</th>
                        <th>Current Hiring Stage</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($evaluations)): ?>
                        <tr><td colspan="8" class="text-center">No teaching demonstration evaluations found.</td></tr>
                    <?php else: ?>
                        <?php foreach ($evaluations as $eval): ?>
                            <tr>
                                <td><?= date('M d, Y g:i A', strtotime($eval['scheduled_at'])) ?></td>
                                <td><strong><?= htmlspecialchars($eval['applicant_name']) ?></strong></td>
                                <td><?= htmlspecialchars($eval['department_name']) ?><br><small><?= htmlspecialchars($eval['position_name']) ?></small></td>
                                <td><?= htmlspecialchars($eval['evaluator_name'] ?? 'Unassigned') ?></td>
                                <td><strong><?= number_format($eval['overall_score'] ?? 0, 2) ?></strong></td>
                                <td>
                                    <span class="badge badge-<?= ($eval['recommendation'] === 'recommended') ? 'success' : (($eval['recommendation'] === 'not_recommended') ? 'danger' : 'warning') ?>">
                                        <?= htmlspecialchars(statusLabel($eval['recommendation'])) ?>
                                    </span>
                                </td>
                                <td><span class="status-badge status-<?= htmlspecialchars(statusClass($eval['current_stage'])) ?>"><?= htmlspecialchars(statusLabel($eval['current_stage'])) ?></span></td>
                                <td>
                                    <button type="button" class="btn btn-sm btn-secondary" onclick="viewRubricModal(<?= $eval['teaching_demo_id'] ?>)">Rubric Breakdown</button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</main>

<script src="<?= htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8') ?>/public/assets/js/module7.js" data-rubric-endpoint="<?= htmlspecialchars(BASE_URL . '/app/controllers/ReportController.php', ENT_QUOTES, 'UTF-8') ?>"></script>
<?php require_once __DIR__ . '/../../app/views/layouts/footer.php'; ?>