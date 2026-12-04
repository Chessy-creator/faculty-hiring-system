<?php
/** CLI-only mailbox poller. Invoke with PHP CLI using Task Scheduler or cPanel cron. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../app/services/OutlookAutoSyncService.php';
require_once __DIR__ . '/../app/services/OperationsService.php';
$startedAt = microtime(true);
$recordRun = static function (string $status, array $counts = [], ?string $reason = null) use ($startedAt): void {
    OperationsService::recordSyncRun($status, (int)((microtime(true) - $startedAt) * 1000), $counts, $reason, 'legacy_cron');
};
try {
    $run = (new OutlookAutoSyncService())->run();
    if (!empty($run['busy'])) { $recordRun('skipped', [], 'LOCK_BUSY'); echo "Outlook sync already running; skipped.\n"; exit(0); }
    if (!empty($run['not_connected'])) { $recordRun('skipped', [], 'NOT_CONNECTED'); echo "Outlook mailbox not connected; nothing to sync.\n"; exit(0); }
    $m = $run['mailbox'];
    $i = $run['intake'];
    echo sprintf("Outlook synced: %d new messages, %d pages, %d new intake drafts, %d imported drafts.\n",
        $m['new'], $m['pages'], $i['created'], $i['imported']);
    $counts = ['messages'=>(int)$m['new'], 'intake'=>(int)$i['created'], 'imported'=>(int)$i['imported']];
    if (!OutlookAutoSyncService::complete($m,$i)) {
        $recordRun('partial', $counts, 'PARTIAL_IMPORT');
        fwrite(STDERR, "One or more mailbox replies or intake imports need attention; check technical events.\n");
        exit(1);
    }
    $recordRun('success', $counts);
} catch (Throwable $e) {
    $recordRun('failed', [], 'SYNC_FAILED');
    error_log('Scheduled Outlook sync: ' . $e->getMessage());
    // Do not expose tokens, applicant data, or database details in cron email.
    fwrite(STDERR, "Scheduled Outlook sync failed. Check server error logs and the Outlook connection status.\n");
    exit(1);
}
