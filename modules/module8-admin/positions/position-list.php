<?php
// modules/module8-admin/positions/position-list.php
require_once __DIR__ . '/../../../app/config/app.php';
require_once __DIR__ . '/../../../app/config/database.php';
require_once __DIR__ . '/../../../app/helpers/auth.php';
require_once __DIR__ . '/../../../app/middleware/RoleMiddleware.php';
require_once __DIR__ . '/../../../app/models/Position.php';
require_once __DIR__ . '/../../../app/helpers/access.php';

RoleMiddleware::allow('Program Head', 'Academic Head');

$positionModel = new Position();
$positions     = $positionModel->getAll();
if (hasRole('Program Head')) {
    $ids = assignedDepartmentIds(Database::getConnection());
    $positions = array_values(array_filter($positions, fn($pos) => in_array((int)$pos['department_id'],$ids,true)));
}
$db = Database::getConnection();
$positionSubjectStmt = $db->prepare("SELECT GROUP_CONCAT(ds.subject_name ORDER BY ds.subject_name SEPARATOR ', ') FROM position_subjects ps JOIN department_subjects ds ON ds.id = ps.subject_id AND ds.is_active = 1 JOIN positions p ON p.id = ps.position_id AND p.department_id = ds.department_id WHERE ps.position_id = :position_id");
foreach ($positions as &$positionRow) {
    $positionSubjectStmt->execute(['position_id' => (int)$positionRow['id']]);
    $positionRow['assigned_subjects'] = (string)($positionSubjectStmt->fetchColumn() ?: 'No subjects linked');
}
unset($positionRow);

$pageTitle = "Faculty Positions - Academic Departments";
require_once __DIR__ . '/../../../app/views/layouts/header.php';
require_once __DIR__ . '/../../../app/views/layouts/navbar.php';
?>

<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/module8.css">

<div class="m8-layout">
    <?php require_once __DIR__ . '/../../../app/views/layouts/sidebar.php'; ?>
    <main class="m8-main-content">
        <div class="m8-header m8-flex-between">
            <div>
                <h1>Faculty Positions</h1>
                <p class="m8-subtitle">Manage faculty positions and their department assignments.</p>
            </div>
            <div class="m8-position-row-actions"><a href="<?= BASE_URL ?>/modules/module8-admin/positions/vacancy-monitor.php" class="m8-btn m8-btn-secondary">Vacancy &amp; Priority Monitoring</a><a href="<?= BASE_URL ?>/modules/module8-admin/positions/position-create.php" class="m8-btn m8-btn-primary">+ Add Position</a></div>
        </div>

        <?php if (isset($_SESSION['flash_success'])): ?>
            <div class="m8-alert m8-alert-success"><?= htmlspecialchars($_SESSION['flash_success']); unset($_SESSION['flash_success']); ?></div>
        <?php endif; ?>

        <?php if (isset($_SESSION['flash_error'])): ?>
            <div class="m8-alert m8-alert-danger"><?= htmlspecialchars($_SESSION['flash_error']); unset($_SESSION['flash_error']); ?></div>
        <?php endif; ?>

        <div class="m8-card">
            <div class="m8-table-wrapper">
                <table class="m8-table">
                    <thead>
                        <tr>
                            <th>Position Name</th>
                            <th>Department</th>
                            <th>Description</th>
                            <th>Linked Subjects</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($positions)): ?>
                            <tr><td colspan="6" class="m8-text-center">No positions registered.</td></tr>
                        <?php else: ?>
                            <?php foreach ($positions as $pos): ?>
                                <tr>
                                    <td><strong><?= htmlspecialchars($pos['name']) ?></strong></td>
                                    <td><strong><?= htmlspecialchars($pos['department_name']) ?></strong><br><small>Program Head: <?= htmlspecialchars($pos['program_head_name'] ?: 'Not assigned') ?></small></td>
                                    <td><?= htmlspecialchars($pos['description'] ?? 'N/A') ?></td>
                                    <td><?= htmlspecialchars($pos['assigned_subjects']) ?></td>
                                    <td>
                                        <?php if ($pos['is_active']): ?>
                                            <span class="m8-badge m8-badge-success">Active</span>
                                        <?php else: ?>
                                            <span class="m8-badge m8-badge-danger">Inactive</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="m8-position-row-actions">
                                            <a href="<?= BASE_URL ?>/modules/module8-admin/departments/department-people.php?id=<?= (int)$pos['department_id'] ?>" class="m8-btn-sm m8-btn-primary">View People</a>
                                            <a href="<?= BASE_URL ?>/modules/module8-admin/positions/position-subjects.php?id=<?= (int)$pos['id'] ?>" class="m8-btn-sm m8-btn-primary">Manage Subjects</a>
                                            <a href="<?= BASE_URL ?>/modules/module8-admin/positions/position-edit.php?id=<?= (int)$pos['id'] ?>" class="m8-btn-sm m8-btn-secondary">Edit</a>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </main>
</div>

<?php require_once __DIR__ . '/../../../app/views/layouts/footer.php'; ?>