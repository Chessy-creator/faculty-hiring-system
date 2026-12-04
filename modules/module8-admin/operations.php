<?php
require_once __DIR__ . '/../../app/middleware/RoleMiddleware.php';
RoleMiddleware::allow('System Administrator');
require_once __DIR__ . '/../../app/services/OperationsService.php';
$service = new OperationsService();
$e = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$summary = $service->summary();
$runs = $service->recentRuns();
$sourceLabel = static function (string $source): string {
    return match ($source) { 'activity' => 'HR activity', 'manual' => 'HR manual', 'webhook' => 'Graph webhook', 'maintenance' => 'HTTP maintenance', default => 'Old scheduled run' };
};
$pageTitle = 'Operations Monitoring'; $extraCss = ['technical-module.css', 'system-admin.css'];
require_once __DIR__ . '/../../app/views/layouts/header.php';
require_once __DIR__ . '/../../app/views/layouts/navbar.php';
require_once __DIR__ . '/../../app/views/layouts/sidebar.php';
?>
<main class="app-content tech-page tech-dashboard">
    <header class="tech-heading"><div><h1>Operations</h1><p>Read-only Outlook synchronization history. Microsoft Graph events and HR activity trigger mailbox checks. Hosting cron is not required.</p></div></header>
    <?php if (!$summary['ready']): ?><p class="tech-message tech-message-error">Outlook sync monitoring is unavailable until the activity-sync migration is imported. Existing manual synchronization can still run.</p><?php endif; ?>
    <section class="tech-grid">
        <article class="tech-card"><span class="tech-label">Last synchronization attempt</span><strong class="tech-value"><?= $e($summary['last']['completed_at'] ?? 'Not recorded') ?></strong><small>All recorded sources, including historical runs.</small></article>
        <article class="tech-card"><span class="tech-label">Last result</span><strong class="tech-value"><?= $e($summary['last'] ? ucfirst($summary['last']['outcome']) : 'Unknown') ?></strong><small><?= $summary['last'] ? $e($sourceLabel((string)$summary['last']['trigger_source'])) : 'No recorded attempts' ?>.</small></article>
        <article class="tech-card"><span class="tech-label">Partial or failed (7d)</span><strong class="tech-value"><?= $summary['recent_failures'] === null ? '—' : (int)$summary['recent_failures'] ?></strong><small>Review errors in the history below.</small></article>
        <article class="tech-card"><span class="tech-label">Activity check cooldown</span><strong class="tech-value">5 min</strong><small>Shared across HR sessions. A manual sync remains available.</small></article>
    </section>
    <section class="tech-panels">
        <div class="tech-panel"><h2>Outlook Synchronization History</h2><p class="tech-help">Activity checks occur on HR Dashboard, Applicant Intake, Outlook and Communications, and periodically while a page stays active. History contains counts and status, not mailbox contents or credentials.</p>
            <div class="tech-table-scroll"><table class="tech-table"><thead><tr><th>Completed</th><th>Source</th><th>Status</th><th>Messages</th><th>Intake drafts</th><th>Imported</th><th>Duration</th><th>Reason</th></tr></thead><tbody>
            <?php if (!$runs): ?><tr><td colspan="8">No Outlook synchronization runs recorded yet.</td></tr><?php endif; ?>
            <?php foreach ($runs as $run): ?><tr>
                <td><?= $e($run['completed_at']) ?></td><td><?= $e($sourceLabel((string)$run['trigger_source'])) ?></td>
                <td><span class="tech-status tech-status-<?= $e(in_array($run['outcome'], ['success','skipped'], true) ? 'info' : 'warning') ?>"><?= $e(ucfirst($run['outcome'])) ?></span></td>
                <td><?= (int)$run['message_count'] ?></td><td><?= (int)$run['intake_count'] ?></td><td><?= (int)$run['imported_count'] ?></td><td><?= number_format((int)$run['duration_ms'] / 1000, 1) ?> s</td><td><?= $e($run['reason_code'] ?: '—') ?></td>
            </tr><?php endforeach; ?>
            </tbody></table></div>
            <p class="tech-help">Webhook delivery requires an active subscription. HR activity or optional external HTTP maintenance reconciles missed events and renews subscriptions.</p>
        </div>
    </section>
</main>
<?php require_once __DIR__ . '/../../app/views/layouts/footer.php'; ?>
