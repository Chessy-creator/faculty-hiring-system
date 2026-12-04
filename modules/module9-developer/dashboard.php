<?php
require_once __DIR__ . '/../../app/middleware/RoleMiddleware.php';
RoleMiddleware::allow('Developer');
require_once __DIR__.'/../../app/helpers/dashboard_refresh.php';
$dashboardFragment=dashboardFragmentRequested();
require_once __DIR__ . '/../../app/services/TechnicalHealthService.php';
$service = new TechnicalHealthService();
$overview = $service->overview();
$checks = $service->checks();
$ok = count(array_filter($checks, static fn($c) => $c['state'] === 'ok'));
$issues = count(array_filter($checks, static fn($c) => $c['state'] === 'warning' || $c['state'] === 'error'));
require_once __DIR__ . '/../../app/services/WorkflowDatePolicy.php';
require_once __DIR__ . '/../../app/services/LocalLoginPolicy.php';
require_once __DIR__ . '/../../app/services/SessionInactivityPolicy.php';
$sessionPolicy=SessionInactivityPolicy::state();
$workflowPolicy=WorkflowDatePolicy::state();
$loginPolicy=LocalLoginPolicy::state();
$localHost=fhsLocalDeveloperLoginHostAllowed();
$schema=array_values(array_filter($checks,static fn($c)=>$c['group']==='Schema'));
$schemaOk=count(array_filter($schema,static fn($c)=>$c['state']==='ok'));
$pageTitle = 'Developer Dashboard';
$extraCss = ['technical-module.css'];
if(!$dashboardFragment){
    require_once __DIR__ . '/../../app/views/layouts/header.php';
    require_once __DIR__ . '/../../app/views/layouts/navbar.php';
    require_once __DIR__ . '/../../app/views/layouts/sidebar.php';
}
$e = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
?>
<main class="app-content tech-page tech-dashboard" data-dashboard-kind="developer">
    <p class="dashboard-refresh-status" data-dashboard-refresh-status role="status" hidden></p>
    <header class="tech-heading"><div><h1>Developer Module</h1><p>Non-destructive system diagnostics, sanitized error events, schema readiness, and release records.</p></div><a class="btn btn-primary btn-sm" href="<?= $e(BASE_URL) ?>/modules/module9-developer/diagnostics.php">View Diagnostics</a></header>
    <section class="tech-grid" aria-label="Developer summary">
        <article class="tech-card"><span class="tech-label">Checks Passing</span><strong class="tech-value"><?= $ok ?> / <?= count($checks) ?></strong><small>Local and database readiness checks</small></article>
        <article class="tech-card"><span class="tech-label">Warnings &amp; Errors</span><strong class="tech-value"><?= $issues ?></strong><small>Requires verification where applicable</small></article>
        <article class="tech-card"><span class="tech-label">Error Events (7d)</span><strong class="tech-value"><?= $overview['technical_alerts'] === null ? 'Unavailable' : (int)$overview['technical_alerts'] ?></strong><small>Sanitized application error codes</small></article>
        <article class="tech-card"><span class="tech-label">Workflow Testing</span><strong class="tech-value"><?= !$workflowPolicy['available']?'Unavailable':($workflowPolicy['testing_active']?'Enabled':'Disabled') ?></strong><small><?= $workflowPolicy['testing_active']?'Date checks suspended until '.$e($workflowPolicy['until']):'Scheduled date safeguards enforced.' ?> <a href="<?= $e(BASE_URL) ?>/modules/module9-developer/workflow-testing.php">View setting</a>.</small></article>
        <article class="tech-card"><span class="tech-label">Inactivity Protection</span><strong class="tech-value"><?= !$sessionPolicy['available']?'Unavailable':($sessionPolicy['testing_active']?'Suspended':'Enforced') ?></strong><small><?= $sessionPolicy['testing_active']?'Until '.$e($sessionPolicy['until']):'Normal session protection active.' ?> <a href="<?= $e(BASE_URL) ?>/modules/module9-developer/session-inactivity.php">View setting</a>.</small></article>
        <article class="tech-card"><span class="tech-label">Local Login Testing</span><strong class="tech-value"><?= !$localHost?'Not available':(!$loginPolicy['available']?'Unavailable':($loginPolicy['active']?'Enabled':'Disabled')) ?></strong><small><?= $localHost&&$loginPolicy['active']?'Expires '.$e($loginPolicy['expires_at']):'Localhost access only.' ?> <a href="<?= $e(BASE_URL) ?>/modules/module9-developer/local-login-testing.php">View setting</a>.</small></article>
        <article class="tech-card"><span class="tech-label">Database Readiness</span><strong class="tech-value"><?= $overview['database']?$schemaOk.' / '.count($schema):'Unavailable' ?></strong><small>Required tables checked by Diagnostics. <a href="<?= $e(BASE_URL) ?>/modules/module9-developer/diagnostics.php">View checks</a>.</small></article>
    </section>
    <section class="tech-panels">
        <div class="tech-panel"><h2>Technical Tools</h2><div class="tech-action-list">
            <a href="<?= $e(BASE_URL) ?>/modules/module9-developer/diagnostics.php"><strong>Diagnostics and Schema</strong><small>Inspect runtime, integration settings and required database tables without changing data</small></a>
            <a href="<?= $e(BASE_URL) ?>/modules/module9-developer/events.php"><strong>Error Events</strong><small>Inspect curated failure codes; no raw PHP error logs or applicant information</small></a>
            <a href="<?= $e(BASE_URL) ?>/modules/module9-developer/workflow-testing.php"><strong>Workflow Testing</strong><small>Temporarily suspend scheduled-date enforcement for evaluation testing</small></a>
            <a href="<?= $e(BASE_URL) ?>/modules/module9-developer/session-inactivity.php"><strong>Session Inactivity Control</strong><small>Temporarily suspend inactivity logout during demonstrations</small></a>
            <a href="<?= $e(BASE_URL) ?>/modules/module9-developer/local-login-testing.php"><strong>Local Login</strong><small>Control timed localhost sign-in for existing test accounts</small></a>
            <a href="<?= $e(BASE_URL) ?>/modules/module9-developer/database.php"><strong>Database</strong><small>Developer-only SQL backup and restoration controls, checksums and audit history</small></a>
            <a href="<?= $e(BASE_URL) ?>/modules/module9-developer/releases.php"><strong>Release History</strong><small>Record deployment notes manually; this does not deploy code or apply SQL</small></a>
        </div></div>
        <div class="tech-panel"><h2>Current Environment</h2><dl class="tech-details">
            <div><dt>PHP runtime</dt><dd>PHP <?= $e(PHP_VERSION) ?></dd></div>
            <div><dt>Database read</dt><dd><?= $overview['database'] ? 'Available' : 'Unavailable' ?></dd></div>
            <div><dt>Database server</dt><dd><?= $e($service->versionOfDatabase() ?: 'Not available') ?></dd></div>
            <div><dt>Mailbox connection record</dt><dd><?= $overview['outlook_connected'] === null ? 'Unavailable' : ($overview['outlook_connected'] ? 'Present' : 'Not present') ?></dd></div>
            <div><dt>Recorded release</dt><dd><?= $e($overview['release_tag'] ?: 'None') ?></dd></div>
        </dl><p class="tech-help">Checks indicate local readiness, not successful live Graph/Gemini requests.</p></div>
    </section>
</main>
<?php if(!$dashboardFragment): ?>
<script src="<?= $e(BASE_URL) ?>/public/assets/js/dashboard-refresh.js?v=1" defer></script>
<?php require_once __DIR__ . '/../../app/views/layouts/footer.php'; endif; ?>
