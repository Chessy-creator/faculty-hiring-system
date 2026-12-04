<?php
require_once __DIR__ . '/../../app/middleware/RoleMiddleware.php';
RoleMiddleware::allow('Developer');
require_once __DIR__ . '/../../app/helpers/csrf.php';
require_once __DIR__ . '/../../app/services/LocalLoginPolicy.php';

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken(is_string($_POST['_csrf_token'] ?? null) ? $_POST['_csrf_token'] : null);
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    try {
        if ($action === 'local_login_enable' || $action === 'local_login_disable') {
            // An existing test-credential session must not extend its own access.
            if (!empty($_SESSION['developer_login'])) {
                throw new InvalidArgumentException('Sign in with your Microsoft Developer account to change local login access.');
            }
            if (!fhsLocalDeveloperLoginHostAllowed()) {
                throw new InvalidArgumentException('Local login testing is only configurable on localhost.');
            }
            if ($action === 'local_login_enable') {
                if (($_POST['login_acknowledge'] ?? '') !== 'yes') {
                    throw new InvalidArgumentException('Confirm that local test accounts will be able to sign in during this period.');
                }
                $hours = filter_var($_POST['login_hours'] ?? null, FILTER_VALIDATE_INT);
                LocalLoginPolicy::update(true, $hours === false ? 0 : $hours, (int)($_SESSION['user']['id'] ?? 0));
                $_SESSION['flash_success'] = 'Local test-credential login is enabled for the selected period.';
            } else {
                LocalLoginPolicy::update(false, 0, (int)($_SESSION['user']['id'] ?? 0));
                $_SESSION['flash_success'] = 'Local test-credential login is disabled. Existing test sessions will be signed out on their next protected request.';
            }
        } else {
            throw new InvalidArgumentException('Unknown local login testing action.');
        }
        header('Location: ' . BASE_URL . '/modules/module9-developer/local-login-testing.php');
        exit;
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
    } catch (Throwable $e) {
        $error = 'Unable to update the setting. Verify the migration and database connection.';
    }
}
$loginPolicy = LocalLoginPolicy::state(true);
$localTestingAvailable = fhsLocalDeveloperLoginHostAllowed();
$usingLocalTestAccount = !empty($_SESSION['developer_login']);
$pageTitle = 'Local Login Testing';
$extraCss = ['technical-module.css'];
require_once __DIR__ . '/../../app/views/layouts/header.php';
require_once __DIR__ . '/../../app/views/layouts/navbar.php';
require_once __DIR__ . '/../../app/views/layouts/sidebar.php';
$e = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
?>
<main class="app-content tech-page tech-dashboard">
    <header class="tech-heading"><div><h1>Local Login Testing</h1><p>Temporarily allow existing local test accounts to sign in without Microsoft authentication on localhost only.</p></div><a class="btn btn-outline-primary btn-sm" href="<?= $e(BASE_URL) ?>/modules/module9-developer/dashboard.php">Back to Developer</a></header>
    <?php if ($error): ?><p class="tech-message tech-message-error" role="alert"><?= $e($error) ?></p><?php endif; ?>
    <?php if (!empty($_SESSION['flash_success'])): ?><p class="tech-message" role="status"><?= $e($_SESSION['flash_success']) ?></p><?php unset($_SESSION['flash_success']); endif; ?>
    <section class="tech-panel tech-section">
        <h2>Local Login Testing</h2>
        <?php if (!$localTestingAvailable): ?>
            <p class="tech-policy-state tech-policy-state-safe"><strong>Unavailable outside localhost.</strong><span>Local test-credential login is restricted to XAMPP / loopback connections. Microsoft sign-in remains available on live hosting.</span></p>
        <?php elseif (!$loginPolicy['available']): ?>
            <p class="tech-message tech-message-error" role="alert">Local login testing is disabled. Import the local login migration SQL to enable this control.</p>
        <?php elseif ($loginPolicy['active']): ?>
            <p class="tech-policy-state tech-policy-state-warning"><strong>Local test-credential sign-in is enabled.</strong><span>Expires <?= $e(date('M j, Y · g:i A', strtotime($loginPolicy['expires_at']))) ?> (Philippine time). Microsoft sign-in is still available.</span></p>
        <?php else: ?>
            <p class="tech-policy-state tech-policy-state-safe"><strong>Local test-credential sign-in is disabled.</strong><span><?= $loginPolicy['expired'] ? 'The previous testing period expired automatically.' : 'Staff must use Microsoft sign-in unless testing is explicitly enabled.' ?></span></p>
        <?php endif; ?>
        <p class="tech-help">Allows existing, active FHS test accounts with local passwords to sign in temporarily on this computer. Microsoft-provisioned accounts, remote requests, and hosted installations stay blocked from password login. Turning this off or allowing it to expire ends active local-test sessions on their next protected request.</p>
        <?php if ($localTestingAvailable && $loginPolicy['available']): ?>
            <?php if ($usingLocalTestAccount): ?>
                <p class="tech-message tech-message-error">Sign in with your registered Microsoft Developer account to change this setting. A local test account cannot extend its own access.</p>
            <?php elseif ($loginPolicy['active']): ?>
                <form method="post" class="tech-policy-form">
                    <input type="hidden" name="_csrf_token" value="<?= $e(csrfToken()) ?>">
                    <input type="hidden" name="action" value="local_login_disable">
                    <button type="submit" class="btn btn-primary">Disable Local Login Now</button>
                </form>
            <?php else: ?>
                <form method="post" class="tech-policy-form">
                    <input type="hidden" name="_csrf_token" value="<?= $e(csrfToken()) ?>">
                    <input type="hidden" name="action" value="local_login_enable">
                    <label for="local-login-hours">Allow local testing login for</label>
                    <select id="local-login-hours" name="login_hours" required>
                        <option value="1">1 hour</option>
                        <option value="4" selected>4 hours</option>
                        <option value="8">8 hours</option>
                    </select>
                    <label class="tech-policy-ack"><input type="checkbox" name="login_acknowledge" value="yes" required> I understand this temporarily permits existing local test accounts to bypass Microsoft sign-in on localhost.</label>
                    <button type="submit" class="btn btn-primary">Enable Local Login Testing</button>
                </form>
            <?php endif; ?>
        <?php endif; ?>
    </section>
    <p class="tech-help">Local login testing changes are recorded in the audit logs. Access expires automatically; no cron job, .env edit, or restart is needed.</p>
</main>
<?php require_once __DIR__ . '/../../app/views/layouts/footer.php'; ?>
