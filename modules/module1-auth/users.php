<?php
require_once __DIR__ . '/../../app/controllers/AccountController.php';
$controller = new AccountController();
$users = (new User())->getAll();
$pageTitle = 'Microsoft Account Management';
$extraCss = ['microsoft-accounts.css'];
include __DIR__ . '/../../app/views/layouts/header.php';
include __DIR__ . '/../../app/views/layouts/navbar.php';
include __DIR__ . '/../../app/views/layouts/sidebar.php';
?>
<main class="app-content">
    <div class="content-header">
        <h1>Account Management</h1>
        <a href="<?= BASE_URL ?>/modules/module1-auth/user-create.php" class="btn btn-primary">Register Microsoft Account</a>
    </div>
    <?php include __DIR__ . '/../../app/views/components/alerts.php'; ?>
    <div class="card account-intro">
        <p>Register staff members' Microsoft sign-in addresses and assign their FHS roles. Passwords and Microsoft accounts themselves are managed by Microsoft, not by FHS.</p>
    </div>
    <div class="table-container">
        <table class="table">
            <thead><tr><th>Staff Member</th><th>Microsoft Email</th><th>Role</th><th>Microsoft Sign-in</th><th>Access</th><th>Actions</th></tr></thead>
            <tbody>
            <?php foreach ($users as $u): ?>
                <?php if (!$controller->canManage($u)) continue; ?>
                <tr>
                    <td><strong><?= sanitize($u['first_name'] . ' ' . $u['last_name']) ?></strong></td>
                    <td><?= sanitize($u['email'] ?: 'Not set') ?></td>
                    <td><span class="badge badge-role"><?= sanitize($u['role_name']) ?></span></td>
                    <td>
                        <?php if ((int)$u['microsoft_linked']): ?>
                            <span class="status-tag status-active">Linked</span>
                        <?php elseif (!empty($u['pending_subject'])): ?>
                            <span class="status-tag account-pending">Approval Required</span>
                        <?php elseif ((int)$u['sso_provisioned']): ?>
                            <span class="status-tag account-pending">Awaiting First Sign-in</span>
                        <?php else: ?>
                            <span class="status-tag status-inactive">Legacy — Password Link</span>
                        <?php endif; ?>
                    </td>
                    <td><span class="status-tag <?= $u['is_active'] ? 'status-active' : 'status-inactive' ?>"><?= $u['is_active'] ? 'Active' : 'Inactive' ?></span></td>
                    <td><a href="<?= BASE_URL ?>/modules/module1-auth/user-edit.php?id=<?= (int)$u['id'] ?>" class="btn btn-sm btn-secondary">Manage</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</main>
<?php include __DIR__ . '/../../app/views/layouts/footer.php'; ?>
