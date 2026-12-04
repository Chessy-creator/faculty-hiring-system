<?php
require_once __DIR__ . '/../../../app/config/app.php'; require_once __DIR__ . '/../../../app/config/database.php'; require_once __DIR__ . '/../../../app/helpers/auth.php'; require_once __DIR__ . '/../../../app/middleware/RoleMiddleware.php'; require_once __DIR__ . '/../../../app/models/Department.php';
RoleMiddleware::allow('Program Head', 'Academic Head');
$user = getCurrentUser() ?? [];
$role = strtolower(trim((string)($user['role_name'] ?? '')));
$userId = (int)($user['id'] ?? 0);
$departmentModel = new Department(); $departments = $departmentModel->getAll();
// Program Heads can see only the department explicitly assigned by an Academic Head.
if ($role === 'program head') {
    $departments = array_values(array_filter($departments, static fn($dept) => (int)($dept['program_head_user_id'] ?? 0) === $userId));
}
$pageTitle='Departments - System Administration'; require_once __DIR__.'/../../../app/views/layouts/header.php'; require_once __DIR__.'/../../../app/views/layouts/navbar.php';
?>
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/module8.css">
<div class="m8-layout"><?php require_once __DIR__.'/../../../app/views/layouts/sidebar.php'; ?><main class="m8-main-content">
 <div class="m8-header m8-flex-between"><div><h1><?= $role === 'program head' ? 'My Department' : 'Academic Departments' ?></h1><p class="m8-subtitle"><?= $role === 'program head' ? 'View the department assigned to you. Department assignments are managed by the Academic Head.' : 'Manage academic departments and their assigned Program Heads.' ?></p></div><div class="m8-flex-between"><a href="<?= BASE_URL ?>/modules/module8-admin/subjects/subject-list.php" class="m8-btn m8-btn-secondary"><?= $role === 'program head' ? 'View My Department Subjects' : 'View Subject Catalog' ?></a><?php if ($role !== 'program head'): ?><a href="<?= BASE_URL ?>/modules/module8-admin/departments/department-create.php" class="m8-btn m8-btn-primary">+ Add Department</a><?php endif; ?></div></div>
 <?php if(isset($_SESSION['flash_success'])): ?><div class="m8-alert m8-alert-success"><?= htmlspecialchars($_SESSION['flash_success']); unset($_SESSION['flash_success']); ?></div><?php endif; ?>
 <?php if(isset($_SESSION['flash_error'])): ?><div class="m8-alert m8-alert-danger"><?= htmlspecialchars($_SESSION['flash_error']); unset($_SESSION['flash_error']); ?></div><?php endif; ?>
 <div class="m8-card m8-department-overview-card"><strong>Department overview</strong><p class="m8-department-overview-text"><?= count($departments) ?> <?= count($departments) === 1 ? 'department' : 'departments' ?></p></div>
 <?php if ($role === 'program head' && !$departments): ?><div class="m8-alert m8-alert-secondary">No department is currently assigned to your account. Contact the Academic Head to assign your department.</div><?php endif; ?>
 <?php if ($departments): ?>
 <section class="m8-card m8-department-level-card"><div class="m8-table-wrapper m8-department-table-wrapper"><table class="m8-table m8-department-table"><thead><tr><th>Department</th><th>Program Head</th><th>Description</th><th>Positions</th><th>Applications</th><th>Faculty Records</th><th>Status</th><th>Actions</th></tr></thead><tbody>
 <?php foreach($departments as $dept): ?><tr><td><strong><?= htmlspecialchars($dept['name']) ?></strong></td><td><?= htmlspecialchars($dept['program_head_name'] ?: 'Not assigned') ?></td><td><?= htmlspecialchars($dept['description']??'N/A') ?></td><td><span class="m8-badge m8-badge-info"><?= (int)$dept['position_count'] ?> Positions</span></td><td><?= (int)$dept['application_count'] ?></td><td><?= (int)$dept['faculty_count'] ?></td><td><?php if($dept['is_active']): ?><span class="m8-badge m8-badge-success">Active</span><?php else: ?><span class="m8-badge m8-badge-danger">Inactive</span><?php endif; ?></td><td><div class="m8-department-row-actions"><a href="<?= BASE_URL ?>/modules/module8-admin/departments/department-people.php?id=<?= (int)$dept['id'] ?>" class="m8-btn-sm m8-btn-primary">View People</a><a href="<?= BASE_URL ?>/modules/module8-admin/subjects/subject-list.php?department_id=<?= (int)$dept['id'] ?>" class="m8-btn-sm m8-btn-secondary">View Subjects</a><?php if ($role !== 'program head'): ?><a href="<?= BASE_URL ?>/modules/module8-admin/departments/department-edit.php?id=<?= (int)$dept['id'] ?>" class="m8-btn-sm m8-btn-secondary">Edit</a><?php endif; ?></div></td></tr><?php endforeach; ?>
 </tbody></table></div></section><?php endif; ?>
</main></div><?php require_once __DIR__.'/../../../app/views/layouts/footer.php'; ?>
