<?php
require_once __DIR__ . '/../../app/controllers/AccountController.php';
$controller = new AccountController();
$roles = $controller->rolesForActor();
$controller->create();
$pageTitle = 'Register Microsoft Account';
$extraCss = ['microsoft-accounts.css'];
include __DIR__ . '/../../app/views/layouts/header.php';
include __DIR__ . '/../../app/views/layouts/navbar.php';
include __DIR__ . '/../../app/views/layouts/sidebar.php';
?>
<main class="app-content">
    <div class="content-header"><h1>Register Microsoft Account</h1>
        <a href="<?= BASE_URL ?>/modules/module1-auth/users.php" class="btn btn-secondary">Back to Accounts</a></div>
    <?php include __DIR__ . '/../../app/views/components/alerts.php'; ?>
    <div class="card form-card account-form-card">
        <p class="account-note">Add an existing personal Microsoft account to FHS. No new Microsoft account or FHS password is created. On first Microsoft sign-in, HR verifies and approves the Microsoft identity before access is granted.</p>
        <form method="post" autocomplete="off">
            <input type="hidden" name="_csrf_token" value="<?= sanitize(csrfToken()) ?>">
            <div class="form-row">
                <div class="form-group col"><label for="first_name">First Name *</label><input class="form-control" id="first_name" name="first_name" value="<?= sanitize($_POST['first_name'] ?? '') ?>" maxlength="100" required></div>
                <div class="form-group col"><label for="last_name">Last Name *</label><input class="form-control" id="last_name" name="last_name" value="<?= sanitize($_POST['last_name'] ?? '') ?>" maxlength="100" required></div>
            </div>
            <div class="form-row">
                <div class="form-group col"><label for="email">Microsoft Sign-in Email *</label><input type="email" class="form-control" id="email" name="email" maxlength="150" value="<?= sanitize($_POST['email'] ?? '') ?>" placeholder="staff@outlook.com" required><small>Enter the email the staff member uses to sign in with Microsoft. Other Microsoft account email domains are also supported.</small></div>
                <div class="form-group col"><label for="role_id">Assigned Role *</label><select class="form-control" id="role_id" name="role_id" required><option value="">Select role</option><?php foreach ($roles as $role): ?><option value="<?= (int)$role['id'] ?>" <?= (string)($_POST['role_id'] ?? '') === (string)$role['id'] ? 'selected' : '' ?>><?= sanitize($role['name']) ?></option><?php endforeach; ?></select></div>
            </div>
            <div class="form-actions"><button class="btn btn-primary" type="submit">Register Account</button></div>
        </form>
    </div>
</main>
<?php include __DIR__ . '/../../app/views/layouts/footer.php'; ?>
