<?php
require_once __DIR__ . '/../../app/middleware/RoleMiddleware.php';
RoleMiddleware::allow('System Administrator');
require_once __DIR__ . '/../../app/helpers/csrf.php';
require_once __DIR__ . '/../../app/models/AuditLog.php';
require_once __DIR__ . '/../../app/services/OperationsService.php';
$service = new OperationsService();
$e = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken(is_string($_POST['_csrf_token'] ?? null) ? $_POST['_csrf_token'] : null);
    $actor = (int)$_SESSION['user']['id'];
    try {
        if (($_POST['incident_action'] ?? '') === 'create') {
            $id = $service->createIncident(trim((string)($_POST['title'] ?? '')),
                (string)($_POST['category'] ?? ''), (string)($_POST['severity'] ?? ''),
                trim((string)($_POST['description'] ?? '')), $actor);
            (new AuditLog())->log($actor, 'INCIDENT_CREATED', 'operational_incidents', $id, 'Operational incident recorded');
            $_SESSION['incident_notice'] = 'Incident recorded.';
        } elseif (($_POST['incident_action'] ?? '') === 'update') {
            $id = filter_var($_POST['incident_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
            if (!$id) throw new InvalidArgumentException('Select a valid incident.');
            $status = (string)($_POST['status'] ?? '');
            $note = trim((string)($_POST['resolution_note'] ?? ''));
            if (!$service->updateIncident($id, $status, $note, $actor)) throw new InvalidArgumentException('Incident was not found.');
            (new AuditLog())->log($actor, 'INCIDENT_UPDATED', 'operational_incidents', $id, 'Incident status changed to '.$status);
            $_SESSION['incident_notice'] = 'Incident status updated.';
        } else {
            throw new InvalidArgumentException('Invalid incident action.');
        }
        header('Location: '.BASE_URL.'/modules/module8-admin/incidents.php'); exit;
    } catch (InvalidArgumentException $exception) { $error = $exception->getMessage(); }
    catch (Throwable $ignored) { $error = 'Incident could not be saved. Check the database migration and try again.'; }
}
$notice = (string)($_SESSION['incident_notice'] ?? ''); unset($_SESSION['incident_notice']);
$statusFilter = is_string($_GET['status'] ?? null) && in_array($_GET['status'], ['open','investigating','resolved'], true) ? $_GET['status'] : null;
$incidents = $service->incidents($statusFilter);
$count = $service->incidentCount();
$pageTitle = 'Operational Incidents'; $extraCss = ['technical-module.css', 'system-admin.css'];
require_once __DIR__ . '/../../app/views/layouts/header.php';
require_once __DIR__ . '/../../app/views/layouts/navbar.php';
require_once __DIR__ . '/../../app/views/layouts/sidebar.php';
?>
<main class="app-content tech-page tech-dashboard">
    <header class="tech-heading"><div><h1>Incidents</h1><p>Document system issues, their investigation, and resolution. This tracker does not change system configuration, restart services, or contact the Developer automatically.</p></div></header>
    <?php if ($notice): ?><p class="tech-message" role="status"><?= $e($notice) ?></p><?php endif; ?>
    <?php if ($error): ?><p class="tech-message tech-message-error" role="alert"><?= $e($error) ?></p><?php endif; ?>
    <?php if ($count === null): ?><p class="tech-message tech-message-error">Incident tracking is not available until the System Administration database migration is imported.</p><?php endif; ?>
    <section class="tech-panels tech-incidents-layout">
        <div class="tech-panel"><h2>Recorded Incidents <?= $count !== null ? '· '.number_format($count).' unresolved' : '' ?></h2>
            <div class="tech-filter-pills"><a class="<?= $statusFilter === null ? 'is-current' : '' ?>" href="?">All</a>
                <?php foreach (['open'=>'Open','investigating'=>'Investigating','resolved'=>'Resolved'] as $state => $label): ?>
                    <a class="<?= $statusFilter === $state ? 'is-current' : '' ?>" href="?status=<?= $e($state) ?>"><?= $e($label) ?></a>
                <?php endforeach; ?>
            </div>
            <div class="tech-incident-list">
                <?php if (!$incidents): ?><p class="tech-help">No incidents found for this filter.</p><?php endif; ?>
                <?php foreach ($incidents as $incident): ?>
                    <article class="tech-incident">
                        <div class="tech-incident-title"><strong>#<?= (int)$incident['id'] ?> — <?= $e($incident['title']) ?></strong><span class="tech-status tech-status-<?= $incident['status'] === 'resolved' ? 'ok' : ($incident['severity'] === 'high' ? 'error' : 'warning') ?>"><?= $e(ucfirst($incident['status'])) ?></span></div>
                        <p class="tech-help"><?= $e(ucfirst($incident['category'])) ?> · <?= $e(ucfirst($incident['severity'])) ?> priority · Created <?= $e($incident['created_at']) ?></p>
                        <p class="tech-description"><?= nl2br($e($incident['description'])) ?></p>
                        <?php if ($incident['resolution_note']): ?><p class="tech-help"><strong>Update:</strong> <?= nl2br($e($incident['resolution_note'])) ?></p><?php endif; ?>
                        <details class="tech-incident-editor"><summary>Update incident</summary>
                            <form class="tech-form tech-form-single" method="post">
                                <input type="hidden" name="_csrf_token" value="<?= $e(csrfToken()) ?>">
                                <input type="hidden" name="incident_action" value="update"><input type="hidden" name="incident_id" value="<?= (int)$incident['id'] ?>">
                                <label>Status<select name="status" required>
                                    <?php foreach (['open'=>'Open','investigating'=>'Investigating','resolved'=>'Resolved'] as $state => $label): ?>
                                        <option value="<?= $e($state) ?>" <?= $incident['status'] === $state ? 'selected' : '' ?>><?= $e($label) ?></option>
                                    <?php endforeach; ?>
                                </select></label>
                                <label>Investigation / resolution note<textarea name="resolution_note" rows="3" maxlength="1500" placeholder="What was found or corrected? Never include credentials or applicant information."><?= $e($incident['resolution_note'] ?? '') ?></textarea></label>
                                <button type="submit" class="btn btn-primary btn-sm">Save update</button>
                            </form>
                        </details>
                    </article>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="tech-panel"><h2>Report an Incident</h2><p class="tech-help">Use neutral technical descriptions only. Do not include applicant details, personal email contents, access tokens, passwords or secrets.</p>
            <form class="tech-form tech-form-single" method="post">
                <input type="hidden" name="_csrf_token" value="<?= $e(csrfToken()) ?>">
                <input type="hidden" name="incident_action" value="create">
                <label>Title<input type="text" name="title" maxlength="160" required placeholder="e.g. Outlook scheduled sync failure"></label>
                <label>Category<select name="category" required><option value="sync">Mailbox / background sync</option><option value="access">Access / sign-in</option><option value="database">Database availability</option><option value="other">Other operational issue</option></select></label>
                <label>Priority<select name="severity" required><option value="medium">Medium</option><option value="low">Low</option><option value="high">High</option></select></label>
                <label>Summary<textarea name="description" rows="4" maxlength="1500" required placeholder="Describe the issue without including private data"></textarea></label>
                <button class="btn btn-primary btn-sm" type="submit">Record incident</button>
            </form>
        </div>
    </section>
</main>
<?php require_once __DIR__ . '/../../app/views/layouts/footer.php'; ?>
