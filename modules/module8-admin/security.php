<?php
require_once __DIR__ . '/../../app/middleware/RoleMiddleware.php';
RoleMiddleware::allow('System Administrator');
require_once __DIR__ . '/../../app/services/OperationsService.php';
$summary = (new OperationsService())->securitySummary();
$e = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$pageTitle = 'Security Monitoring'; $extraCss = ['technical-module.css', 'system-admin.css'];
require_once __DIR__ . '/../../app/views/layouts/header.php';
require_once __DIR__ . '/../../app/views/layouts/navbar.php';
require_once __DIR__ . '/../../app/views/layouts/sidebar.php';
?>
<main class="app-content tech-page tech-dashboard">
    <header class="tech-heading"><div><h1>Security</h1><p>Read-only access and sign-in monitoring. HR remains responsible for creating, approving, updating and deactivating staff accounts.</p></div>
    <a class="btn btn-outline-primary btn-sm" href="<?= $e(BASE_URL) ?>/modules/module1-auth/audit-logs.php">Search Audit Logs</a></header>
    <section class="tech-grid tech-grid-three">
        <article class="tech-card"><span class="tech-label">Active staff accounts</span><strong class="tech-value"><?= $summary['users_active'] === null ? 'Unavailable' : (int)$summary['users_active'] ?></strong><small>Recorded FHS account states</small></article>
        <article class="tech-card"><span class="tech-label">Inactive staff accounts</span><strong class="tech-value"><?= $summary['users_inactive'] === null ? 'Unavailable' : (int)$summary['users_inactive'] ?></strong><small>No account modification access</small></article>
        <article class="tech-card"><span class="tech-label">Microsoft sign-in callback failures (7d)</span><strong class="tech-value"><?= $summary['sso_failures'] === null ? 'Unavailable' : (int)$summary['sso_failures'] ?></strong><small>Failures may reflect cancellation or configuration, not necessarily malicious access</small></article>
    </section>
    <section class="tech-panels">
        <div class="tech-panel"><h2>Recent Access and Account Activity</h2><p class="tech-help">Recorded successful sign-ins, sign-outs and selected HR account changes. Audit records show the actor, not necessarily the account affected.</p>
        <div class="tech-table-scroll"><table class="tech-table"><thead><tr><th>Action</th><th>Actor</th><th>Recorded at</th></tr></thead><tbody>
        <?php if (!$summary['access_actions']): ?><tr><td colspan="3">No matching activity recorded.</td></tr><?php endif; ?>
        <?php foreach ($summary['access_actions'] as $action): ?><tr><td><code><?= $e($action['action']) ?></code></td><td><?= $e(trim(($action['first_name'] ?? '').' '.($action['last_name'] ?? '')) ?: 'System / Guest') ?></td><td><?= $e($action['created_at']) ?></td></tr><?php endforeach; ?>
        </tbody></table></div></div>
        <div class="tech-panel"><h2>Microsoft Sign-In Events</h2><p class="tech-help">Diagnostic messages and codes are recorded with sensitive details withheld.</p>
        <div class="tech-table-scroll"><table class="tech-table"><thead><tr><th>Error message</th><th>Event code</th><th>Recorded at</th></tr></thead><tbody>
        <?php if (!$summary['latest_events']): ?><tr><td colspan="3">No sign-in callback errors recorded.</td></tr><?php endif; ?>
        <?php foreach ($summary['latest_events'] as $event): ?><tr><td><?= $e($event['error_message'] ?? 'Original error message was not recorded.') ?></td><td><code><?= $e($event['event_code']) ?></code></td><td><?= $e($event['created_at']) ?></td></tr><?php endforeach; ?>
        </tbody></table></div>
        <p class="tech-help">This is not a complete failed-login or intrusion-detection system. Local test-login failures and upstream Microsoft security events are not included.</p></div>
    </section>
</main>
<?php require_once __DIR__ . '/../../app/views/layouts/footer.php'; ?>
