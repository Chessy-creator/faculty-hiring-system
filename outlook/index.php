<?php
require_once __DIR__ . '/../app/services/TechnicalHealthService.php';
require_once __DIR__.'/../app/config/app.php';
require_once __DIR__.'/../app/config/database.php';
require_once __DIR__.'/../app/helpers/auth.php';
require_once __DIR__.'/../app/helpers/csrf.php';
require_once __DIR__.'/../app/services/OutlookMailboxService.php';
require_once __DIR__.'/../app/services/OutlookActivitySyncService.php';
checkRole(['HR','Human Resources']);
$snapshot=$_SERVER['REQUEST_METHOD']==='GET' && ($_GET['sync_snapshot']??null)==='1';
if ($snapshot) { session_write_close(); header('Cache-Control: no-store, private'); header('Content-Type: text/html; charset=UTF-8'); }
$service=new OutlookMailboxService(); $notice=(string)($_SESSION['outlook_success']??''); $error=(string)($_SESSION['outlook_error']??''); if (!$snapshot) unset($_SESSION['outlook_success'],$_SESSION['outlook_error']);
try {
    if($_SERVER['REQUEST_METHOD']==='POST') {
        verifyCsrfToken($_POST['_csrf_token']??null);
        $action=(string)($_POST['action']??'');
        if($action==='connect') $service->begin();
        if($action==='disconnect') { $service->disconnect(); $notice='Outlook disconnected; stored mailbox copies removed.'; }
        if($action==='sync') {
            $run=(new OutlookActivitySyncService())->runManual();
            if(!empty($run['busy'])) $notice='Outlook synchronization is already running. Refresh shortly.';
            elseif(!empty($run['not_connected'])) throw new RuntimeException('Connect Outlook before synchronizing.');
            else {
                $counts=$run['mailbox'];$drafts=$run['intake'];
                $notice='Sync complete: '.$counts['new'].' new messages, '.$counts['existing'].' already stored, '.$counts['attachments'].' attachments cached, '.$counts['skipped'].' attachments not cached, '.$drafts['created'].' intake drafts, '.($counts['replies']??0).' invitation replies and '.($counts['reschedule_replies']??0).' rescheduling replies processed.'.(!empty($counts['reply_error'])?' Invitation reply processing failed; check server logs.':'').(!empty($counts['reschedule_reply_error'])?' Rescheduling reply processing failed; check server logs.':'');
            }
        }
    }
    $connection=$service->connection();
    $messages=$connection?$service->messages():[];
    $message=null; $attachments=[];
    if(!$snapshot && $connection && isset($_GET['message']) && ctype_digit((string)$_GET['message'])) {
        $message=$service->message((int)$_GET['message']);
        if($message) $attachments=$service->attachments((int)$message['id']);
    }
} catch(Throwable $e) { $error=$e->getMessage(); error_log('Outlook page error: '.$e->getMessage()); TechnicalHealthService::recordEvent('outlook', 'OUTLOOK_PAGE_FAILED', $e); if ($snapshot) { http_response_code(503); exit; } $connection=$service->connection(); $messages=[]; $message=null; $attachments=[]; }
$e=static fn($s)=>htmlspecialchars((string)$s,ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8');
$syncStatus=$connection ? (new OutlookWebhookService())->status() : ['mode'=>'polling'];
if ($snapshot) {
    if (!$connection) { http_response_code(204); exit; }
    require __DIR__.'/../app/views/components/outlook-sync-status.php';
    require __DIR__.'/../app/views/components/outlook-inbox-list.php';
    exit;
}
$pageTitle='Outlook Inbox'; $extraCss=['outlook.css'];
require_once __DIR__.'/../app/views/layouts/header.php';
require_once __DIR__.'/../app/views/layouts/navbar.php';
require_once __DIR__.'/../app/views/layouts/sidebar.php';
?>
<main class="main-content"><section class="outlook-page">
<header class="outlook-heading"><div><h1>Outlook Inbox</h1><p>Manage the HR mailbox connection and synchronize incoming messages. Applicant registration and outbound email remain in their dedicated modules.</p></div><?php if($connection): ?><span class="outlook-status outlook-connected"><span class="outlook-status-dot" aria-hidden="true"></span>Connected</span><?php else: ?><span class="outlook-status outlook-disconnected">Not connected</span><?php endif; ?></header>
<?php if($notice): ?><p class="outlook-notice" role="status"><?= $e($notice) ?></p><?php endif; ?>
<?php if($error): ?><p class="outlook-error" role="alert"><?= $e($error) ?></p><?php endif; ?>
<section class="outlook-panel outlook-connection" aria-labelledby="outlook-connection-heading"><h2 id="outlook-connection-heading">Mailbox connection</h2>
<?php if($connection): ?>
<?php require __DIR__.'/../app/views/components/outlook-sync-status.php'; ?>
<form method="post" class="outlook-actions"><input type="hidden" name="_csrf_token" value="<?= $e(csrfToken()) ?>"><button type="submit" class="btn btn-primary" name="action" value="sync">Sync Inbox</button><button type="submit" class="btn btn-secondary" name="action" value="connect">Reconnect Outlook</button><button type="submit" class="btn btn-danger outlook-disconnect" name="action" value="disconnect" data-confirm-disconnect>Disconnect</button></form>
<?php else: ?><p class="outlook-muted">Connect a Microsoft Outlook mailbox to synchronize received messages.</p><form method="post" class="outlook-actions"><input type="hidden" name="_csrf_token" value="<?= $e(csrfToken()) ?>"><button type="submit" class="btn btn-primary" name="action" value="connect">Connect Outlook</button></form><?php endif; ?>
</section>
<?php if($connection): ?>
<?php require __DIR__.'/../app/views/components/outlook-inbox-list.php'; ?>
<?php if($message): ?><section class="outlook-panel" aria-labelledby="outlook-detail-heading"><div class="outlook-section-heading"><div><h2 id="outlook-detail-heading"><?= $e($message['subject']?:'(no subject)') ?></h2><p class="outlook-muted">From: <?= $e($message['sender']) ?></p></div><a class="outlook-back-link" href="index.php">Back to inbox</a></div><pre class="outlook-body"><?= $e($message['body_text']) ?></pre><h3>Attachments</h3>
<?php if(!$attachments): ?><p class="outlook-muted">None cached.</p><?php endif; ?>
<?php foreach($attachments as $a): ?><p class="outlook-attachment-item"><span><?= $e($a['filename']) ?> (<?= (int)$a['bytes'] ?> bytes) — <?= $e($a['status']) ?></span><?php if($a['stored']): ?> <a href="download.php?message=<?= (int)$message['id'] ?>&amp;attachment=<?= (int)$a['id'] ?>">Download</a><?php endif; ?></p><?php endforeach; ?></section><?php endif; ?>
<?php endif; ?>
</section></main>
<script src="<?= $e(BASE_URL) ?>/public/assets/js/outlook.js?v=6" defer></script>
<?php require_once __DIR__.'/../app/views/layouts/footer.php'; ?>
