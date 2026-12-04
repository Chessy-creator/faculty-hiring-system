<?php
/** HR activity-triggered synchronization. Reuses the existing locked mailbox/import service. */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/OutlookAutoSyncService.php';
require_once __DIR__ . '/OperationsService.php';

final class OutlookActivitySyncService {
    private PDO $db;

    public function __construct() {
        $this->db = Database::getConnection();
    }

    /** Regular HR activity cannot bypass the cross-session database cooldown. */
    public function runActivity(): array { return $this->runThrottled('activity'); }

    public function runMaintenance(): array { return $this->runThrottled('maintenance'); }

    private function runThrottled(string $source): array {
        // Do not start the cooldown when HR has not connected the mailbox.
        if ((new OutlookMailboxService())->connection() === null) return ['not_connected' => true];
        // Restore the singleton even after a clean database import.
        $this->db->exec('INSERT IGNORE INTO outlook_sync_activity_state (id) VALUES (1)');
        $stmt = $this->db->prepare('UPDATE outlook_sync_activity_state
            SET last_attempt_at = NOW()
            WHERE id = 1 AND (last_attempt_at IS NULL OR last_attempt_at <= DATE_SUB(NOW(), INTERVAL 30 SECOND))');
        $stmt->execute();
        if ($stmt->rowCount() !== 1) {
            // Fail closed if the required migration has not populated the state row.
            $exists = $this->db->query('SELECT id FROM outlook_sync_activity_state WHERE id = 1')->fetchColumn();
            if ($exists === false) throw new RuntimeException('Outlook activity sync setup is incomplete. Import the activity-sync migration.');
            return ['cooldown' => true];
        }
        return $this->execute($source);
    }

    /** Existing HR Sync buttons remain immediate, independent of the cooldown. */
    public function runManual(): array {
        // A manual sync also delays redundant activity-triggered attempts.
        // An unapplied migration must never prevent an existing manual sync.
        try { $this->db->exec('UPDATE outlook_sync_activity_state SET last_attempt_at = NOW() WHERE id = 1'); }
        catch (Throwable $ignored) { /* Manual mailbox synchronization still works. */ }
        return $this->execute('manual');
    }

    public function runWebhook(): array {
        try { $this->db->exec('INSERT INTO outlook_sync_activity_state (id,last_attempt_at) VALUES (1,NOW()) ON DUPLICATE KEY UPDATE last_attempt_at=NOW()'); } catch (Throwable $ignored) {}
        return $this->execute('webhook');
    }

    private function execute(string $source): array {
        $started = microtime(true);
        try {
            $run = (new OutlookAutoSyncService())->run($source==='webhook');
            if (!empty($run['no_pending'])) return $run;
            $elapsed = (int)round((microtime(true) - $started) * 1000);
            if (!empty($run['busy'])) {
                OperationsService::recordSyncRun('skipped', $elapsed, [], 'LOCK_BUSY', $source);
            } elseif (!empty($run['not_connected'])) {
                OperationsService::recordSyncRun('skipped', $elapsed, [], 'NOT_CONNECTED', $source);
            } else {
                $mailbox = $run['mailbox'];
                $intake = $run['intake'];
                $counts = [
                    'messages' => (int)($mailbox['new'] ?? 0),
                    'intake' => (int)($intake['created'] ?? 0),
                    'imported' => (int)($intake['imported'] ?? 0),
                ];
                $partial = !OutlookAutoSyncService::complete($mailbox,$intake);
                OperationsService::recordSyncRun($partial ? 'partial' : 'success', $elapsed, $counts,
                    $partial ? 'PARTIAL_IMPORT' : null, $source);
            }
            return $run;
        } catch (Throwable $error) {
            TechnicalHealthService::recordEvent('outlook','OUTLOOK_TRIGGER_FAILED',$error);
            OperationsService::recordSyncRun('failed', (int)round((microtime(true) - $started) * 1000),
                [], 'SYNC_FAILED', $source);
            throw $error;
        }
    }
}
