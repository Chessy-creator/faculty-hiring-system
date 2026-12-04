<?php
require_once __DIR__.'/../../app/controllers/AccountController.php';
require_once __DIR__.'/../../app/config/database.php';
require_once __DIR__.'/../../app/helpers/auth.php';
require_once __DIR__.'/../../app/services/Phase2Policy.php';
$controller=new AccountController();$db=Database::getConnection();$id=(int)($_GET['id']??0);$target=(new User())->findById($id);
if(!$target||!$controller->canManage($target)||!isset(Phase2Policy::EDITABLE[$target['role_name']])){http_response_code(404);exit('Account not found or not eligible.');}
$role=$target['role_name'];$caps=Phase2Policy::EDITABLE[$role];$error=null;
if($_SERVER['REQUEST_METHOD']==='POST'){
 verifyCsrfToken($_POST['_csrf_token']??null);
 try{$db->beginTransaction();$q=$db->prepare('SELECT r.name FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=? FOR UPDATE');$q->execute([$id]);if($q->fetchColumn()!==$role || ($_POST['role']??'')!==$role)throw new RuntimeException('Account role changed. Reload the page.');
 $q=$db->prepare('INSERT INTO phase2_permissions(user_id,role_name,capability,allowed) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE allowed=VALUES(allowed)');$details=[];
 foreach($caps as $cap){$allowed=in_array($cap,(array)($_POST['capabilities']??[]),true)?1:0;$q->execute([$id,$role,$cap,$allowed]);$details[]=$cap.'='.$allowed;}
 $db->prepare("INSERT INTO audit_logs(user_id,action,table_name,record_id,description) VALUES(?,'EVALUATOR_PERMISSIONS_UPDATED','users',?,?)")->execute([(int)getCurrentUserId(),$id,$role.': '.implode(', ',$details)]);$db->commit();$_SESSION['flash_success']='Permissions saved.';header('Location: user-edit.php?id='.$id);exit;
 }catch(Throwable $e){if($db->inTransaction())$db->rollBack();error_log($e->getMessage());$error='Permissions could not be saved. Reload and try again.';}
}
$pageTitle='Recruitment Permissions';$extraCss=['microsoft-accounts.css'];include __DIR__.'/../../app/views/layouts/header.php';include __DIR__.'/../../app/views/layouts/navbar.php';include __DIR__.'/../../app/views/layouts/sidebar.php';
?>
<main class="app-content"><div class="content-header"><h1>Recruitment Permissions</h1><a class="btn btn-secondary" href="user-edit.php?id=<?=$id?>">Back to Account</a></div><div class="card form-card account-form-card">
<h3><?=htmlspecialchars($target['first_name'].' '.$target['last_name'].' — '.$role)?></h3><p>Permissions apply only to this account and role. Existing assigned evaluations remain preserved if access is revoked. A seasoned faculty account can only evaluate explicitly assigned demonstrations.</p>
<?php if($error):?><div class="alert alert-danger"><?=htmlspecialchars($error)?></div><?php endif;?>
<form method="post"><input type="hidden" name="_csrf_token" value="<?=htmlspecialchars(csrfToken(),ENT_QUOTES)?>"><input type="hidden" name="role" value="<?=htmlspecialchars($role,ENT_QUOTES)?>">
<?php foreach($caps as $cap):?><div class="form-group"><label><input type="checkbox" name="capabilities[]" value="<?=htmlspecialchars($cap)?>" <?=Phase2Policy::can($db,$id,$cap)?'checked':''?>> <?=htmlspecialchars(Phase2Policy::CAPS[$cap])?></label></div><?php endforeach;?>
<button class="btn btn-primary" type="submit">Save Permissions</button></form></div></main><?php include __DIR__.'/../../app/views/layouts/footer.php';?>
