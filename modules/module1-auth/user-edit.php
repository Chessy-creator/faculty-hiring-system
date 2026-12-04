<?php
require_once __DIR__ . '/../../app/controllers/AccountController.php';
$controller = new AccountController();
$userId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
$users = new User();
$target = $userId ? $users->findById((int)$userId) : null;
if (!$target) {
    $_SESSION['flash_error'] = 'Account not found.';
    header('Location: ' . BASE_URL . '/modules/module1-auth/users.php'); exit;
}
if (!$controller->canManage($target)) { http_response_code(403); exit('Access denied.'); }
$roles = $controller->rolesForActor();
$controller->handleIdentityApproval((int)$userId);
$controller->update((int)$userId);
$linked = $users->hasMicrosoftIdentity((int)$userId);
require_once __DIR__.'/../../app/services/Phase2Policy.php';
$pageTitle = 'Manage Microsoft Account';
$extraCss = ['microsoft-accounts.css'];
include __DIR__ . '/../../app/views/layouts/header.php';
include __DIR__ . '/../../app/views/layouts/navbar.php';
include __DIR__ . '/../../app/views/layouts/sidebar.php';
?>
<main class="app-content">
    <div class="content-header"><h1>Manage Account</h1><a href="<?= BASE_URL ?>/modules/module1-auth/users.php" class="btn btn-secondary">Back to Accounts</a></div>
    <?php include __DIR__ . '/../../app/views/components/alerts.php'; ?>
    <div class="card form-card account-form-card">
        <?php if(isset(Phase2Policy::EDITABLE[$target['role_name']])): ?><p><a class="btn btn-secondary" href="phase2-permissions.php?id=<?=(int)$userId?>">Edit Recruitment Permissions</a></p><?php endif; ?>
        <p class="account-note">Microsoft authentication is handled by Microsoft. Changes to roles and account status control access to this system.</p>
        <p class="account-link-state"><strong>Sign-in status:</strong>
            <?= $linked ? 'Microsoft identity linked' : ((int)$target['sso_provisioned'] ? 'Waiting for first Microsoft sign-in' : 'Legacy account: FHS password required for initial linking') ?></p>
        <?php $pending = $users->findPendingMicrosoftIdentity((int)$userId); ?>
        <?php if ($pending && !$linked): ?>
            <section class="account-approval">
                <h3>Pending Microsoft Sign-in Approval</h3>
                <p><strong>Claimed Email:</strong> <?= sanitize($pending['claimed_email']) ?></p>
                <p><strong>Microsoft Tenant:</strong> <code><?= sanitize($pending['tenant_id']) ?></code></p>
                <p><strong>Microsoft Subject:</strong> <code><?= sanitize($pending['subject_id']) ?></code></p>
                <p><strong>Requested:</strong> <?= sanitize($pending['requested_at']) ?></p>
                <p class="account-approval-warning">Do not approve based on the email shown here alone. Confirm the Microsoft identity belongs to the intended staff member through an independent trusted channel. An email claim is not proof of identity ownership.</p>
                <form method="post" autocomplete="off">
                    <input type="hidden" name="_csrf_token" value="<?= sanitize(csrfToken()) ?>">
                    <label class="account-approval-confirm"><input type="checkbox" name="independently_verified" value="1" required> I independently verified this Microsoft identity with the staff member.</label>
                    <button class="btn btn-primary" type="submit" name="identity_action" value="approve">Approve Microsoft Sign-in</button>
                </form>
                <form method="post" autocomplete="off" class="account-reject-form">
                    <input type="hidden" name="_csrf_token" value="<?= sanitize(csrfToken()) ?>">
                    <button class="btn btn-secondary" type="submit" name="identity_action" value="reject">Reject Request</button>
                </form>
            </section>
        <?php endif; ?>
        <form method="post" autocomplete="off">
            <input type="hidden" name="_csrf_token" value="<?= sanitize(csrfToken()) ?>">
            <div class="form-row">
                <div class="form-group col"><label for="first_name">First Name *</label><input class="form-control" id="first_name" name="first_name" maxlength="100" value="<?= sanitize($_POST['first_name'] ?? $target['first_name']) ?>" required></div>
                <div class="form-group col"><label for="last_name">Last Name *</label><input class="form-control" id="last_name" name="last_name" maxlength="100" value="<?= sanitize($_POST['last_name'] ?? $target['last_name']) ?>" required></div>
            </div>
            <div class="form-row">
                <div class="form-group col"><label for="email">Microsoft Sign-in Email *</label><input type="email" class="form-control" id="email" name="email" maxlength="150" value="<?= sanitize($_POST['email'] ?? $target['email']) ?>" <?= $linked ? 'readonly' : '' ?> required>
                    <?php if ($linked): ?><small>This identity is linked. To replace the person, deactivate this record and register a new account.</small><?php endif; ?></div>
                <div class="form-group col"><label for="role_id">Assigned Role *</label><select class="form-control" id="role_id" name="role_id" required><?php foreach ($roles as $role): ?><option value="<?= (int)$role['id'] ?>" <?= (string)($_POST['role_id'] ?? $target['role_id']) === (string)$role['id'] ? 'selected' : '' ?>><?= sanitize($role['name']) ?></option><?php endforeach; ?></select></div>
            </div>
            <div class="form-row">
                <div class="form-group col"><label for="status">Access Status</label><select class="form-control" id="status" name="status"><option value="active" <?= ($_POST['status'] ?? ($target['is_active'] ? 'active' : 'inactive')) === 'active' ? 'selected' : '' ?>>Active</option><option value="inactive" <?= ($_POST['status'] ?? ($target['is_active'] ? 'active' : 'inactive')) === 'inactive' ? 'selected' : '' ?>>Inactive</option></select></div>
            </div>
            <?php if (!$linked && !(int)$target['sso_provisioned']): ?>
                <label class="account-enrollment"><input type="checkbox" name="enable_sso_enrollment" value="1" <?= !empty($_POST['enable_sso_enrollment']) ? 'checked' : '' ?>><span><strong>Enable password-free Microsoft enrollment</strong><small>For this existing legacy account, allow the assigned Microsoft email to link on first sign-in without an old FHS password. This conversion cannot be reversed here.</small></span></label>
            <?php endif; ?>
            <div class="form-actions"><button class="btn btn-primary" type="submit">Save Account</button></div>
        </form>
    </div>
</main>
<?php include __DIR__ . '/../../app/views/layouts/footer.php'; ?>
