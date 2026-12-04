<?php
require_once __DIR__ . '/../../../app/config/app.php';
require_once __DIR__ . '/../../../app/config/database.php';
require_once __DIR__ . '/../../../app/helpers/auth.php';
require_once __DIR__ . '/../../../app/middleware/RoleMiddleware.php';
require_once __DIR__ . '/../../../app/models/Department.php';
require_once __DIR__ . '/../../../app/models/AuditLog.php';
RoleMiddleware::allow('Academic Head');
$departmentModel = new Department(); $auditModel = new AuditLog();
$id = (int)($_GET['id'] ?? 0); $department = $departmentModel->getById($id);
if (!$department) { $_SESSION['flash_error'] = 'Department not found.'; header('Location: '.BASE_URL.'/modules/module8-admin/departments/department-list.php'); exit; }
$programHeads = $departmentModel->getProgramHeads();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
 $name=trim($_POST['name']??''); $description=trim($_POST['description']??''); $headId=(int)($_POST['program_head_user_id']??0); $isActive=isset($_POST['is_active'])?1:0;
 if ($name==='') $_SESSION['flash_error']='Department name is required.';
 else if ($departmentModel->update($id,['name'=>$name,'description'=>$description,'program_head_user_id'=>$headId,'is_active'=>$isActive])) {
  $auditModel->log($_SESSION['user']['id'],'UPDATE_DEPARTMENT','departments',$id,"Updated department: {$name}"); $_SESSION['flash_success']='Department updated successfully.'; header('Location: '.BASE_URL.'/modules/module8-admin/departments/department-list.php'); exit;
 } else $_SESSION['flash_error']='Failed to update department. Verify the selected Program Head and department details.';
 $department = array_merge($department,['name'=>$name,'description'=>$description,'program_head_user_id'=>$headId,'is_active'=>$isActive]);
}
$pageTitle='Edit Department - System Administration'; require_once __DIR__.'/../../../app/views/layouts/header.php'; require_once __DIR__.'/../../../app/views/layouts/navbar.php';
?>
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/module8.css">
<div class="m8-layout"><?php require_once __DIR__.'/../../../app/views/layouts/sidebar.php'; ?><main class="m8-main-content">
 <div class="m8-header"><h1>Edit Department</h1><p class="m8-subtitle">Manage Program Head, description, and status for <?= htmlspecialchars($department['name']) ?>.</p></div>
 <?php if(isset($_SESSION['flash_error'])): ?><div class="m8-alert m8-alert-danger"><?= htmlspecialchars($_SESSION['flash_error']); unset($_SESSION['flash_error']); ?></div><?php endif; ?>
 <div class="m8-card m8-form-container"><form method="POST" action="">
  <div class="m8-form-group"><label for="name">Department Name *</label><input type="text" id="name" name="name" required maxlength="150" class="m8-input" value="<?= htmlspecialchars($department['name']) ?>"></div>
  <div class="m8-form-group"><label for="program_head_user_id">Assigned Program Head</label><select id="program_head_user_id" name="program_head_user_id" class="m8-input"><option value="0">-- Not assigned --</option><?php foreach($programHeads as $head): ?><option value="<?= (int)$head['id'] ?>" <?= (int)($department['program_head_user_id']??0)===(int)$head['id']?'selected':'' ?>><?= htmlspecialchars($head['first_name'].' '.$head['last_name'].' ('.($head['email'] ?: 'No email').')') ?></option><?php endforeach; ?></select><small>Only active Program Head accounts are listed. If an assigned account is later deactivated or changes role, review this assignment.</small></div>
  <div class="m8-form-group"><label for="description">Description</label><textarea id="description" name="description" rows="4" class="m8-input"><?= htmlspecialchars($department['description']??'') ?></textarea></div>
  <div class="m8-form-group m8-checkbox-group"><label><input type="checkbox" name="is_active" value="1" <?= !empty($department['is_active'])?'checked':'' ?>> Active Status</label></div>
  <div class="m8-form-actions"><button type="submit" class="m8-btn m8-btn-primary">Update Department</button><a href="<?= BASE_URL ?>/modules/module8-admin/departments/department-list.php" class="m8-btn m8-btn-secondary">Cancel</a></div>
 </form></div>
</main></div><?php require_once __DIR__.'/../../../app/views/layouts/footer.php'; ?>
