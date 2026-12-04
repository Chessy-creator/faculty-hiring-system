<?php
require_once __DIR__ . '/../../app/middleware/RoleMiddleware.php';
RoleMiddleware::allow('Developer');
require_once __DIR__ . '/../../app/helpers/csrf.php';
require_once __DIR__ . '/../../app/models/AuditLog.php';
require_once __DIR__ . '/../../app/services/TechnicalHealthService.php';
$service = new TechnicalHealthService();
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken(is_string($_POST['_csrf_token'] ?? null) ? $_POST['_csrf_token'] : null);
    try {
        $tag = (string)($_POST['release_tag'] ?? '');
        $date = (string)($_POST['deployed_on'] ?? '');
        $summary = (string)($_POST['summary'] ?? '');
        $service->addRelease($tag, $date, $summary, (int)($_SESSION['user']['id'] ?? 0));
        (new AuditLog())->log((int)$_SESSION['user']['id'], 'TECH_RELEASE_RECORDED', 'technical_release_history', null, 'Developer recorded maintenance release');
        $_SESSION['flash_success'] = 'Release record saved. This did not deploy code or apply a migration.';
        header('Location: ' . BASE_URL . '/modules/module9-developer/releases.php');
        exit;
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
    } catch (Throwable $ignored) {
        $error = 'Unable to record the release. Verify the technical module database migration.';
    }
}
$releases = $service->releases();
$pageTitle = 'Release History';
$extraCss = ['technical-module.css'];
require_once __DIR__ . '/../../app/views/layouts/header.php';
require_once __DIR__ . '/../../app/views/layouts/navbar.php';
require_once __DIR__ . '/../../app/views/layouts/sidebar.php';
$e = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
?>
<main class="app-content tech-page tech-dashboard">
    <header class="tech-heading"><div><h1>Release &amp; Maintenance History</h1><p>Append-only notes about code or database changes already applied through your normal deployment process.</p></div></header>
    <?php if ($error): ?><p class="tech-message tech-message-error" role="alert"><?= $e($error) ?></p><?php endif; ?>
    <?php if (!empty($_SESSION['flash_success'])): ?><p class="tech-message" role="status"><?= $e($_SESSION['flash_success']) ?></p><?php unset($_SESSION['flash_success']); endif; ?>
    <section class="tech-panel tech-section"><h2>Record a completed deployment</h2><p class="tech-help">This form only records history; it cannot modify source files, upload code, apply SQL, or start background work. Do not include secrets or applicant data.</p>
        <form method="post" class="tech-form">
            <input type="hidden" name="_csrf_token" value="<?= $e(csrfToken()) ?>">
            <div><label for="release-tag">Version / reference</label><input id="release-tag" name="release_tag" type="text" maxlength="60" pattern="[A-Za-z0-9][A-Za-z0-9._-]*" placeholder="v1.2.0" required value="<?= $e($_POST['release_tag'] ?? '') ?>"></div>
            <div><label for="release-date">Deployment date</label><input id="release-date" name="deployed_on" type="date" max="<?= $e(date('Y-m-d')) ?>" required value="<?= $e($_POST['deployed_on'] ?? date('Y-m-d')) ?>"></div>
            <div class="tech-form-wide"><label for="release-summary">What changed?</label><textarea id="release-summary" name="summary" maxlength="500" rows="3" required placeholder="Brief non-sensitive maintenance summary"><?= $e($_POST['summary'] ?? '') ?></textarea></div>
            <div><button type="submit" class="btn btn-primary">Record Release</button></div>
        </form>
    </section>
    <section class="tech-panel"><h2>Recorded Releases</h2><div class="tech-table-scroll"><table class="tech-table"><thead><tr><th>Deployment Date</th><th>Version</th><th>Summary</th><th>Recorded By</th></tr></thead><tbody>
        <?php if (!$releases): ?><tr><td colspan="4">No release records found.</td></tr><?php endif; ?>
        <?php foreach ($releases as $release): ?><tr><td><?= $e($release['deployed_on']) ?></td><td><code><?= $e($release['release_tag']) ?></code></td><td><?= $e($release['summary']) ?></td><td><?= $e(trim(($release['first_name'] ?? '') . ' ' . ($release['last_name'] ?? '')) ?: 'Former user') ?></td></tr><?php endforeach; ?>
    </tbody></table></div></section>
</main>
<?php require_once __DIR__ . '/../../app/views/layouts/footer.php'; ?>
