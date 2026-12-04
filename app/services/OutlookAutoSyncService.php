<?php
/** Shared sync entry point for HR buttons and scheduled CLI runs. */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/OutlookMailboxService.php';
require_once __DIR__ . '/ApplicantIntakeService.php';
require_once __DIR__ . '/OutlookWebhookService.php';

final class OutlookAutoSyncService {
    private PDO $db;
    private const LOCK_NAME = 'fhs_outlook_sync';

    public function __construct() {
        $this->db = Database::getConnection();
    }

    public static function complete(array $mailbox, array $intake): bool {
        return empty($mailbox['reply_error']) && empty($mailbox['reschedule_reply_error']) && empty($mailbox['document_request_error']) && empty($mailbox['attachment_error']) && empty($intake['failed']);
    }

    public function run(bool $webhookOnly = false): array {
        // MySQL advisory locks are connection-scoped, work across PHP processes,
        // and are automatically released if a running process crashes.
        $lock = $this->db->query("SELECT GET_LOCK('" . self::LOCK_NAME . "', 0)")->fetchColumn();
        if ($lock === false || $lock === null) throw new RuntimeException('Unable to acquire Outlook sync database lock.');
        if ((int)$lock !== 1) return ['busy' => true];
        try {
            $mailbox = new OutlookMailboxService();
            if ($mailbox->connection() === null) return ['not_connected' => true];
            $webhook = new OutlookWebhookService();
            $generation = $webhook->generation($webhookOnly);
            // A delayed public request can never sync a disconnected/replaced mailbox.
            if ($webhookOnly && (!$generation || $generation['pending'] <= $generation['processed'])) return ['no_pending'=>true];
            try { $webhook->maintain($mailbox); }
            catch (Throwable $e) { TechnicalHealthService::recordEvent('outlook','OUTLOOK_WEBHOOK_FAILED',$e); }
            $sync = $mailbox->sync();
            // Only scan the messages just imported; a busy mailbox containing older
            // unrelated emails cannot hide newly received applicant messages.
            $intakeService = new ApplicantIntakeService();
            $intake = $intakeService->scan($sync['new_message_ids']);
            // Reconcile any already-cached emails that missed classification in an
            // interrupted previous run, using the established bounded manual scan.
            $pending = $intakeService->scan();
            foreach (['created', 'unclassified', 'batch', 'imported', 'failed'] as $key) {
                $intake[$key] += $pending[$key];
            }
            if ($generation && self::complete($sync,$intake)) {
                try { $webhook->markProcessed($generation); }
                catch (Throwable $e) { TechnicalHealthService::recordEvent('outlook','OUTLOOK_WEBHOOK_FAILED',$e); }
            }
            unset($sync['new_message_ids']);
            return ['busy'=>false, 'mailbox'=>$sync, 'intake'=>$intake];
        } finally {
            try { $this->db->query("SELECT RELEASE_LOCK('" . self::LOCK_NAME . "')"); }
            catch (Throwable $ignored) { /* Connection shutdown also releases the lock. */ }
        }
    }
}
