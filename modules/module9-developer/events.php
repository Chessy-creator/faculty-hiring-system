<?php
require_once __DIR__ . '/../../app/middleware/RoleMiddleware.php';
RoleMiddleware::allow('Developer');
require_once __DIR__ . '/../../app/services/TechnicalHealthService.php';
$events = (new TechnicalHealthService())->events();
$pageTitle = 'Technical Error Events';
$extraCss = ['technical-module.css'];
require_once __DIR__ . '/../../app/views/layouts/header.php';
require_once __DIR__ . '/../../app/views/layouts/navbar.php';
require_once __DIR__ . '/../../app/views/layouts/sidebar.php';
$e = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<main class="app-content tech-page tech-dashboard">
    <header class="tech-heading"><div><h1>Technical Error Events</h1><p>Application-level error messages from Microsoft SSO, Outlook, Gemini extraction, qualification extraction and intake. Sensitive details are withheld.</p></div></header>
    <section class="tech-panel"><div class="tech-table-scroll"><table class="tech-table"><thead><tr><th>Recorded at</th><th>Component</th><th>Error Message</th><th>Error Code</th></tr></thead><tbody>
    <?php if (!$events): ?><tr><td colspan="4">No recorded technical events. Import the migration to enable event storage. Other application errors may still be available only through protected server logs.</td></tr><?php endif; ?>
    <?php foreach ($events as $event): ?><tr><td><?= $e($event['created_at']) ?></td><td><?= $e($event['component']) ?></td><td><?= $e($event['error_message'] ?? 'Original error message was not recorded.') ?></td><td><code><?= $e($event['event_code']) ?></code></td></tr><?php endforeach; ?>
    </tbody></table></div><p class="tech-help">Latest 100 events. Older events retain their original codes; newly recorded events include safe diagnostic messages. Server logs remain outside the web application.</p></section>
</main>
<?php require_once __DIR__ . '/../../app/views/layouts/footer.php'; ?>
