<?php
require_once __DIR__ . '/../../app/middleware/RoleMiddleware.php';
RoleMiddleware::allow('Developer');
require_once __DIR__ . '/../../app/services/TechnicalHealthService.php';
$service = new TechnicalHealthService();
$checks = $service->checks();
$pageTitle = 'Developer Diagnostics';
$extraCss = ['technical-module.css'];
require_once __DIR__ . '/../../app/views/layouts/header.php';
require_once __DIR__ . '/../../app/views/layouts/navbar.php';
require_once __DIR__ . '/../../app/views/layouts/sidebar.php';
$e = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
?>
<main class="app-content tech-page tech-dashboard">
    <header class="tech-heading"><div><h1>Diagnostics &amp; Schema</h1><p>Read-only status checks. No email is sent, no AI tokens are consumed, and no database records are changed.</p></div><a class="btn btn-outline-primary btn-sm" href="<?= $e(BASE_URL) ?>/modules/module9-developer/diagnostics.php">Run Again</a></header>
    <?php foreach (['Runtime', 'Integrations', 'Schema'] as $group): ?>
    <section class="tech-panel tech-section"><h2><?= $e($group) ?></h2><div class="tech-table-scroll"><table class="tech-table"><thead><tr><th>Check</th><th>Status</th><th>Details</th></tr></thead><tbody>
        <?php foreach ($checks as $check): ?><?php if ($check['group'] === $group): ?>
        <tr><td><?= $e($check['name']) ?></td><td><span class="tech-status tech-status-<?= $e($check['state']) ?>"><?= $e(strtoupper($check['state'])) ?></span></td><td><?= $e($check['detail']) ?></td></tr>
        <?php endif; ?><?php endforeach; ?>
    </tbody></table></div></section>
    <?php endforeach; ?>
    <p class="tech-help">Live Microsoft and Gemini availability must still be tested through their authorized HR workflows. Table presence checks are not a substitute for migration validation or application tests.</p>
</main>
<?php require_once __DIR__ . '/../../app/views/layouts/footer.php'; ?>
