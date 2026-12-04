<?php
// System Administrator: operations, security and audit oversight only.
require_once __DIR__ . '/../../app/middleware/RoleMiddleware.php';
RoleMiddleware::allow('System Administrator');
require_once __DIR__.'/../../app/helpers/dashboard_refresh.php';
$dashboardFragment=dashboardFragmentRequested();
require_once __DIR__ . '/../../app/services/TechnicalHealthService.php';
require_once __DIR__ . '/../../app/services/OperationsService.php';
$health = (new TechnicalHealthService())->overview();
$opsService = new OperationsService();
$operations = $opsService->summary();
$incidents = $opsService->incidentCount();
$pageTitle = 'System Administration'; $extraCss = ['technical-module.css', 'system-admin.css'];
if(!$dashboardFragment){
    require_once __DIR__ . '/../../app/views/layouts/header.php';
    require_once __DIR__ . '/../../app/views/layouts/navbar.php';
    require_once __DIR__ . '/../../app/views/layouts/sidebar.php';
}
$e = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<main class="app-content tech-page tech-dashboard" data-dashboard-kind="system administrator">
    <p class="dashboard-refresh-status" data-dashboard-refresh-status role="status" hidden></p>
    <header class="tech-heading"><div><h1>System Administration</h1><p>System operations, Outlook sync monitoring, access monitoring and incident coordination. Hiring decisions, accounts and software maintenance remain with their assigned roles.</p></div>
        <a class="btn btn-outline-primary btn-sm" href="<?= $e(BASE_URL) ?>/modules/module1-auth/audit-logs.php">View Audit Logs</a></header>
    <section class="tech-grid" aria-label="Operational summary">
        <article class="tech-card"><span class="tech-label">Database</span><strong class="tech-value"><?= $health['database'] ? 'Available' : 'Unavailable' ?></strong><small>Read-only database connection check.</small></article>
        <article class="tech-card"><span class="tech-label">Outlook Sync Activity</span><strong class="tech-value"><?= $e(!$operations['ready'] ? 'Unavailable' : ($operations['last'] ? ucfirst($operations['last']['outcome']) : 'Not recorded')) ?></strong><small>Last sync: <?= $e($health['outlook_last_sync'] ?: 'Not recorded') ?>. <a href="<?= $e(BASE_URL) ?>/modules/module8-admin/operations.php">view operations</a>.</small></article>
        <article class="tech-card"><span class="tech-label">Unresolved Incidents</span><strong class="tech-value"><?= $incidents === null ? 'Unavailable' : number_format($incidents) ?></strong><small>Open or investigating items; <a href="<?= $e(BASE_URL) ?>/modules/module8-admin/incidents.php">open tracker</a>.</small></article>
        <article class="tech-card"><span class="tech-label">HR Mailbox Connection</span><strong class="tech-value"><?= $health['outlook_connected'] === null ? 'Unknown' : ($health['outlook_connected'] ? 'Recorded' : 'Not connected') ?></strong><small>Stored connection only; token validity not checked.</small></article>

        <article class="tech-card"><span class="tech-label">Audit Events (24h)</span><strong class="tech-value"><?= $health['audit_today'] === null ? 'Unavailable' : number_format($health['audit_today']) ?></strong><small>Staff and system audit events.</small></article>
        <article class="tech-card"><span class="tech-label">Technical Alerts (7d)</span><strong class="tech-value"><?= $health['technical_alerts'] === null ? 'Unavailable' : number_format($health['technical_alerts']) ?></strong><small>Curated event count; Developer owns diagnostics.</small></article>
    </section>
    <section class="tech-panels">
        <div class="tech-panel"><h2>Administration Tools</h2><div class="tech-action-list">
            <a href="<?= $e(BASE_URL) ?>/modules/module8-admin/operations.php"><strong>Operations</strong><small>Outlook sync history across HR activity and manual requests; read-only</small></a>
            <a href="<?= $e(BASE_URL) ?>/modules/module8-admin/security.php"><strong>Security</strong><small>Read-only staff account state, SSO event codes and recent access activity</small></a>
            <a href="<?= $e(BASE_URL) ?>/modules/module1-auth/audit-logs.php"><strong>Audit Logs</strong><small>Filter, paginate and export recorded system actions</small></a>
            <a href="<?= $e(BASE_URL) ?>/modules/module8-admin/incidents.php"><strong>Incidents</strong><small>Document operational problems, investigation and resolution without changing system settings</small></a>
        </div></div>
        <div class="tech-panel"><h2>Recent Audit Activity</h2><p class="tech-help">Last action: <?= $e($health['last_audit'] ?: 'None') ?>. Action codes and timestamps only. See Audit Logs for authorized details.</p>
            <div class="tech-table-scroll"><table class="tech-table"><thead><tr><th>Action</th><th>Recorded</th></tr></thead><tbody>
            <?php if (!$health['recent_actions']): ?><tr><td colspan="2">No audit events available.</td></tr><?php endif; ?>
            <?php foreach ($health['recent_actions'] as $entry): ?><tr><td><code><?= $e($entry['action']) ?></code></td><td><?= $e($entry['created_at']) ?></td></tr><?php endforeach; ?>
            </tbody></table></div>
            <p class="tech-help">Latest recorded release: <?= $e($health['release_tag'] ?: 'Not recorded') ?>. Deployment notes and technical investigation remain Developer-only.</p>
        </div>
    </section>
</main>
<?php if(!$dashboardFragment): ?>
<script src="<?= $e(BASE_URL) ?>/public/assets/js/dashboard-refresh.js?v=1" defer></script>
<?php require_once __DIR__ . '/../../app/views/layouts/footer.php'; endif; ?>
