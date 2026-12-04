<?php
// modules/module8-admin/positions/position-create.php
require_once __DIR__ . '/../../../app/config/app.php';
require_once __DIR__ . '/../../../app/config/database.php';
require_once __DIR__ . '/../../../app/helpers/auth.php';
require_once __DIR__ . '/../../../app/middleware/RoleMiddleware.php';
require_once __DIR__ . '/../../../app/models/Department.php';
require_once __DIR__ . '/../../../app/models/Position.php';
require_once __DIR__ . '/../../../app/models/AuditLog.php';
require_once __DIR__ . '/../../../app/helpers/access.php';

RoleMiddleware::allow('Program Head', 'Academic Head');

$departmentModel = new Department();
$positionModel   = new Position();
$auditModel      = new AuditLog();

$departments = $departmentModel->getAll();
if (hasRole('Program Head')) $departments=array_values(array_filter($departments,fn($d)=>canAccessDepartment(Database::getConnection(),(int)$d['id'])));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $departmentId = (int)($_POST['department_id'] ?? 0);
    $name         = trim($_POST['name'] ?? '');
    $description  = trim($_POST['description'] ?? '');
    $isActive     = isset($_POST['is_active']) ? 1 : 0;

    if (empty($name) || $departmentId <= 0 || !canAccessDepartment(Database::getConnection(),$departmentId)) {
        $_SESSION['flash_error'] = 'Department and Position Title are required.';
    } else {
        $id = $positionModel->create([
            'department_id' => $departmentId,
            'name'          => $name,
            'description'   => $description,
            'is_active'     => $isActive
        ]);

        if ($id) {
            $auditModel->log($_SESSION['user']['id'], 'CREATE_POSITION', 'positions', (int)$id, "Created position: {$name}");
            $_SESSION['flash_success'] = 'Faculty position created successfully.';
            header('Location: ' . BASE_URL . '/modules/module8-admin/positions/position-list.php');
            exit;
        } else {
            $_SESSION['flash_error'] = 'Failed to create position. Title may already exist in selected department.';
        }
    }
}

$pageTitle = "Create Faculty Position - System Administration";
require_once __DIR__ . '/../../../app/views/layouts/header.php';
require_once __DIR__ . '/../../../app/views/layouts/navbar.php';
?>

<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/module8.css">

<div class="m8-layout">
    <?php require_once __DIR__ . '/../../../app/views/layouts/sidebar.php'; ?>
    <main class="m8-main-content">
        <div class="m8-header">
            <h1>Create Faculty Position</h1>
            <p class="m8-subtitle">Add a new position title to a department.</p>
        </div>

        <?php if (isset($_SESSION['flash_error'])): ?>
            <div class="m8-alert m8-alert-danger"><?= htmlspecialchars($_SESSION['flash_error']); unset($_SESSION['flash_error']); ?></div>
        <?php endif; ?>

        <div class="m8-card m8-form-container">
            <form method="POST" action="">
                <div class="m8-form-group">
                    <label for="department_id">Department *</label>
                    <select id="department_id" name="department_id" required class="m8-input">
                        <option value="">-- Select Department --</option>
                        <?php foreach ($departments as $dept): ?>
                            <option value="<?= $dept['id'] ?>"><?= htmlspecialchars($dept['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="m8-form-group">
                    <label for="name">Position Title *</label>
                    <input type="text" id="name" name="name" required class="m8-input" placeholder="e.g., Assistant Professor I">
                </div>

                <div class="m8-form-group">
                    <label for="description">Description</label>
                    <textarea id="description" name="description" rows="4" class="m8-input" placeholder="Role description or requirements summary..."></textarea>
                </div>

                <div class="m8-form-group m8-checkbox-group">
                    <label>
                        <input type="checkbox" name="is_active" value="1" checked>
                        Active Status
                    </label>
                </div>

                <div class="m8-form-actions">
                    <button type="submit" class="m8-btn m8-btn-primary">Save Position</button>
                    <a href="<?= BASE_URL ?>/modules/module8-admin/positions/position-list.php" class="m8-btn m8-btn-secondary">Cancel</a>
                </div>
            </form>
        </div>
    </main>
</div>

<?php require_once __DIR__ . '/../../../app/views/layouts/footer.php'; ?>