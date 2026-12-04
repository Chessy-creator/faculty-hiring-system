<?php
require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/models/Faculty.php';
require_once __DIR__ . '/../../app/models/Applicant.php';
require_once __DIR__ . '/../../app/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../../app/middleware/RoleMiddleware.php';
require_once __DIR__ . '/../../app/controllers/FacultyController.php';

RoleMiddleware::allow('HR', 'Program Head', 'Academic Head');

$db = Database::getConnection();
$controller = new FacultyController($db);
$data = $controller->index();

$facultyList = $data['facultyList'];
$departments = $data['departments'];
$filters     = $data['filters'];

$basePath = str_replace($_SERVER['DOCUMENT_ROOT'], '', str_replace('\\', '/', dirname(__DIR__, 2)));

$pageTitle = "Faculty Roster";
include __DIR__ . '/../../app/views/layouts/header.php';
include __DIR__ . '/../../app/views/layouts/navbar.php';
include __DIR__ . '/../../app/views/layouts/sidebar.php';
?>

<link rel="stylesheet" href="<?= $basePath ?>/public/assets/css/module2.css">

<main class="main-content">
    <div class="container-fluid">
        <div class="section-toolbar">
            <div>
                <h2>Institutional Faculty Directory</h2>
                <p class="text-muted">Active and inactive faculty members retained for continuous qualification monitoring.</p>
            </div>
        </div>

        <!-- Filter Bar -->
        <div class="profile-card">
            <form method="GET" action="" class="form-grid-3">
                <div class="form-group">
                    <label>Search Name / Email</label>
                    <input type="text" name="search" class="form-control" placeholder="Search..." value="<?= htmlspecialchars($filters['search']) ?>">
                </div>
                <div class="form-group">
                    <label>Filter Department</label>
                    <select name="department_id" class="form-control" onchange="this.form.submit()">
                        <option value="">All Departments</option>
                        <?php foreach ($departments as $dept): ?>
                            <option value="<?= $dept['id'] ?>" <?= $filters['department_id'] == $dept['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($dept['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label>Status</label>
                    <select name="status" class="form-control" onchange="this.form.submit()">
                        <option value="">All Statuses</option>
                        <option value="active" <?= $filters['status'] === 'active' ? 'selected' : '' ?>>Active</option>
                        <option value="inactive" <?= $filters['status'] === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                    </select>
                </div>
            </form>
        </div>

        <!-- Faculty List Table -->
        <div class="profile-card">
            <table class="table">
                <thead>
                    <tr>
                        <th>Faculty Name</th>
                        <th>Department</th>
                        <th>Position</th>
                        <th>Employment Date</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($facultyList)): ?>
                        <tr><td colspan="6" class="text-center text-muted">No faculty records found.</td></tr>
                    <?php else: ?>
                        <?php foreach ($facultyList as $fac): ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($fac['full_name']) ?></strong></td>
                                <td><?= htmlspecialchars($fac['department_name']) ?></td>
                                <td><?= htmlspecialchars($fac['position_name']) ?></td>
                                <td><?= $fac['employment_date'] ? date('M d, Y', strtotime($fac['employment_date'])) : 'N/A' ?></td>
                                <td>
                                    <span class="application-badge status-<?= strtolower($fac['status']) ?>">
                                        <?= ucfirst($fac['status']) ?>
                                    </span>
                                </td>
                                <td>
                                    <a href="<?= $basePath ?>/modules/module2-profile/faculty-view.php?id=<?= $fac['id'] ?>" class="btn btn-sm btn-outline-primary">View Faculty Profile</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</main>

<?php include __DIR__ . '/../../app/views/layouts/footer.php'; ?>