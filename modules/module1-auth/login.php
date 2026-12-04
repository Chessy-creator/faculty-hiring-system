<?php
// modules/module1-auth/login.php
require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/helpers/permissions.php';
require_once __DIR__ . '/../../app/controllers/AuthController.php';

// Keep the sign-in page accessible to an already authenticated user, so they
// can explicitly sign out before switching roles instead of being silently
// redirected to the previous user's dashboard.
$signedInUser = isAuthenticated() ? (currentUser() ?? []) : null;

// Microsoft SSO uses the dedicated microsoft-login.php endpoint.
// Do not invoke the retired local login handler on page load.

$pageTitle = "Sign In - " . APP_NAME;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/global.css?v=<?= time() ?>">
    <link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/forms.css?v=<?= time() ?>">
    <link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/components.css?v=<?= time() ?>">
    <link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/module1.css?v=<?= time() ?>">
    <link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/microsoft-sso.css">
    <link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/account-dialogs.css?v=1">
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/form-validation.css?v=2">
<script src="<?= BASE_URL ?>/public/assets/js/form-validation.js?v=5" defer></script>
</head>
<body class="auth-page-body">

<div class="auth-container">
    <!-- University / System Emblem Header (Sample UI Page 1) -->
    <div class="auth-brand-badge">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M22 10v6M2 10l10-5 10 5-10 5z"></path>
            <path d="M6 12v5c3 3 9 3 12 0v-5"></path>
        </svg>
    </div>
    <h1 class="auth-brand-title">Faculty Hiring System</h1>
    <p class="auth-brand-subtitle">STI College Marikina</p>

    <!-- Sign In Card -->
    <div class="auth-card">
        <div class="auth-header">
            <h2>Sign In</h2>
            <p>Authorized personnel only</p>
        </div>

        <?php include __DIR__ . '/../../app/views/components/alerts.php'; ?>

        <?php if ($signedInUser !== null): ?>
            <p class="ms-signin-help">Currently signed in as
                <strong><?= htmlspecialchars((string)($signedInUser['email'] ?? $signedInUser['username'] ?? ''), ENT_QUOTES, 'UTF-8') ?></strong>
                (<?= htmlspecialchars((string)($signedInUser['role_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>).
                Sign out before using a different account.
            </p>
            <button type="button" class="auth-submit-btn ms-signin-link fhs-switch-account-btn" data-fhs-logout-open aria-haspopup="dialog" aria-controls="fhsLogoutDialog">Sign out to switch accounts</button>
            <p class="ms-signin-help"><a href="<?= BASE_URL ?>/public/index.php">Continue with the current account</a></p>
        <?php else: ?>
        <a class="auth-submit-btn ms-signin-link" href="<?= BASE_URL ?>/modules/module1-auth/microsoft-login.php">Sign in with Microsoft</a>
        <p class="ms-signin-help">Use the Microsoft account registered by HR. Newly registered staff do not need an FHS password; some legacy accounts may require a one-time link.</p>

        <?php if (fhsLocalDeveloperLoginEnabled()): ?>
        <div class="dev-login-panel">
            <p class="dev-login-label">Local development only</p>
            <form method="post" action="<?= BASE_URL ?>/modules/module1-auth/developer-login.php" class="auth-form">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['developer_login_csrf'] ??= bin2hex(random_bytes(24)), ENT_QUOTES, 'UTF-8') ?>">
                <div class="form-group">
                    <label for="dev-username">Existing FHS username</label>
                    <input class="form-control" id="dev-username" name="username" required autocomplete="username">
                </div>
                <div class="form-group">
                    <label for="dev-password">FHS password</label>
                    <div class="ms-password-field">
                        <input class="form-control" type="password" id="dev-password" name="password" required autocomplete="current-password">
                        <button type="button" class="ms-password-toggle" data-toggle-password="dev-password" aria-label="Show password" aria-pressed="false">Show</button>
                    </div>
                </div>
                <button class="auth-submit-btn" type="submit">Local Testing Sign In</button>
            </form>
            <p class="ms-signin-help">Temporarily enabled by a Developer for localhost testing. Use an existing local test account; Microsoft-provisioned staff accounts must continue using Microsoft sign-in.</p>
        </div>
        <?php endif; ?>

        <?php endif; ?>

        <p class="ms-signin-help">Applying for a faculty position? <a href="<?= htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8') ?>/applicant-access/index.php">Complete the online application</a>. No Microsoft sign-in is required.</p>

        <!-- Warning Notice Box (Sample UI Page 1) -->
        <div class="auth-notice-box">
            This system is restricted to authorized university personnel only. Unauthorized access is prohibited.
        </div>
    </div>

    <!-- Footer Copyright & Info -->
    <p class="auth-footer-text">
        Faculty Hiring System v2.4.1 &bull; IT Services Office
    </p>
</div>

<?php if ($signedInUser !== null): ?>
<?php include __DIR__ . '/../../app/views/components/logout-confirmation.php'; ?>
<?php endif; ?>
<script src="<?= BASE_URL ?>/public/assets/js/account-dialogs.js?v=1" defer></script>
<script src="<?= BASE_URL ?>/public/assets/js/module1.js"></script>
<script src="<?= BASE_URL ?>/public/assets/js/microsoft-sso.js"></script>
</body>
</html>