<?php
require_once __DIR__ . '/../../app/middleware/RoleMiddleware.php';
RoleMiddleware::allow('Developer');
require_once __DIR__ . '/../../app/helpers/csrf.php';
require_once __DIR__ . '/../../app/services/SessionInactivityGuard.php';

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken(is_string($_POST['_csrf_token'] ?? null) ? $_POST['_csrf_token'] : null);
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    try {
        if ($action === 'enforce') {
            SessionInactivityPolicy::update(true, 0, (int)($_SESSION['user']['id'] ?? 0));
            $_SESSION['flash_success'] = 'Session inactivity protection is now enforced.';
        } elseif ($action === 'test') {
            if (($_POST['acknowledge'] ?? '') !== 'yes') {
                throw new InvalidArgumentException('Confirm that the temporary bypass affects all authenticated accounts on this installation.');
            }
            $hours = filter_var($_POST['hours'] ?? null, FILTER_VALIDATE_INT);
            SessionInactivityPolicy::update(false, $hours === false ? 0 : $hours, (int)($_SESSION['user']['id'] ?? 0));
            $_SESSION['flash_success'] = 'Session inactivity protection disabled for the selected period.';
        } else {
            throw new InvalidArgumentException('Unknown session inactivity control action.');
        }
        header('Location: ' . BASE_URL . '/modules/module9-developer/session-inactivity.php');
        exit;
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
    } catch (Throwable $e) {
        $error = 'Unable to update the setting. Verify the migration and database connection.';
    }
}
$policy = SessionInactivityPolicy::state(true);
$pageTitle = 'Session Inactivity Control';
$extraCss = ['technical-module.css'];
require_once __DIR__ . '/../../app/views/layouts/header.php';
require_once __DIR__ . '/../../app/views/layouts/navbar.php';
require_once __DIR__ . '/../../app/views/layouts/sidebar.php';
$e = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
?>
<main class="app-content tech-page tech-dashboard">
    <header class="tech-heading"><div><h1>Session Inactivity Control</h1><p>Temporarily suspend inactivity logout during testing and demonstrations.</p></div><a class="btn btn-outline-primary btn-sm" href="<?= $e(BASE_URL) ?>/modules/module9-developer/dashboard.php">Back to Developer</a></header>
    <?php if ($error): ?><p class="tech-message tech-message-error" role="alert"><?= $e($error) ?></p><?php endif; ?>
    <?php if (!empty($_SESSION['flash_success'])): ?><p class="tech-message" role="status"><?= $e($_SESSION['flash_success']) ?></p><?php unset($_SESSION['flash_success']); endif; ?>
    <section class="tech-panel tech-section">
        <h2>Inactivity Protection</h2>
        <?php if (!$policy['available']): ?>
            <p class="tech-message tech-message-error" role="alert">Settings unavailable. Inactivity protection remains enforced. Import the session inactivity SQL migration.</p>
        <?php elseif ($policy['testing_active']): ?>
            <p class="tech-policy-state tech-policy-state-warning"><strong>Demonstration mode active — inactivity protection suspended.</strong><span>Expires <?= $e(date('M j, Y · g:i A', strtotime($policy['until']))) ?> (Philippine time). It will automatically return to enforced mode.</span></p>
        <?php else: ?>
            <p class="tech-policy-state tech-policy-state-safe"><strong>Enforced — normal inactivity protection active.</strong><span><?= $policy['expired'] ? 'The previous testing period expired automatically.' : 'Inactive accounts are signed out after the configured idle period.' ?></span></p>
        <?php endif; ?>
        <p class="tech-help">Normal inactivity limit: <?= $e(SessionInactivityGuard::timeoutSeconds()) ?> seconds (based on the PHP session configuration).</p>
        <p class="tech-help">This setting applies to all authenticated accounts on this installation. Manual logout, account deactivation, role permissions, local login testing expiry and workflow date safeguards remain unchanged. When protection resumes, accounts already beyond the idle limit may need to sign in again. Open browser tabs use a lightweight session heartbeat; hosting or browser session termination may still require sign-in.</p>
        <?php if ($policy['available']): ?>
            <?php if ($policy['testing_active']): ?>
                <form method="post" class="tech-policy-form">
                    <input type="hidden" name="_csrf_token" value="<?= $e(csrfToken()) ?>">
                    <input type="hidden" name="action" value="enforce">
                    <button type="submit" class="btn btn-primary">Restore Inactivity Protection Now</button>
                </form>
            <?php else: ?>
                <form method="post" class="tech-policy-form">
                    <input type="hidden" name="_csrf_token" value="<?= $e(csrfToken()) ?>">
                    <input type="hidden" name="action" value="test">
                    <label for="session-test-hours">Disable inactivity protection for</label>
                    <select id="session-test-hours" name="hours" required>
                        <option value="1">1 hour</option>
                        <option value="4" selected>4 hours</option>
                        <option value="8">8 hours</option>
                    </select>
                    <label class="tech-policy-ack"><input type="checkbox" name="acknowledge" value="yes" required> I understand this temporarily suspends inactivity protection for all authenticated accounts, including on live hosting.</label>
                    <button type="submit" class="btn btn-primary">Disable Inactivity Protection</button>
                </form>
            <?php endif; ?>
        <?php endif; ?>
    </section>
    <p class="tech-help">Changes are recorded in the audit logs. Inactivity protection resumes automatically when the selected period expires.</p>
</main>
<?php require_once __DIR__ . '/../../app/views/layouts/footer.php'; ?>
