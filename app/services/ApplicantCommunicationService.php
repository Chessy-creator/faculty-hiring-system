<?php

require_once __DIR__ . '/../models/ApplicantNotification.php';
require_once __DIR__ . '/EmailService.php';

class ApplicantCommunicationService
{
    private PDO $db;
    private ApplicantNotification $notificationModel;
    private EmailService $emailService;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->notificationModel = new ApplicantNotification($db);
        $this->emailService = new EmailService();
    }

    /**
     * Create one persistent applicant-facing communication event.
     *
     * The recipient is part of the deduplication key. This is important when
     * an applicant's registered email is corrected after a previous failed
     * attempt: the corrected address must not be suppressed by the old event.
     */
    public function queue(array $process, int $userId, string $stage, string $type, string $subject, string $message, string $eventKey, ?int $actionId): ?int
    {
        $email = $this->normalizeEmail((string)($process['email'] ?? ''));
        if ($email === '') {
            throw new RuntimeException('Applicant email address is required before sending applicant instructions.');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Applicant email address is invalid.');
        }

        $message = trim($message);
        if ($message === '') {
            throw new RuntimeException('Applicant-facing instructions are required for this workflow communication.');
        }

        $key = 'application:' . (int)$process['application_id']
            . ':event:' . $eventKey
            . ':recipient:' . sha1(strtolower($email));

        $existing = $this->notificationModel->findByKey($key);
        if ($existing) {
            if (strcasecmp(trim((string)$existing['recipient_email']), $email) === 0) {
                return (int)$existing['id'];
            }
        }

        return $this->notificationModel->createPending([
            'application_id' => (int)$process['application_id'],
            'hiring_process_id' => (int)$process['id'],
            'stage' => $stage,
            'notification_type' => $type,
            'recipient_email' => $email,
            'subject' => $subject,
            'message' => $message,
            'created_by' => $userId,
            'source_workflow_action_id' => $actionId,
            'notification_key' => $key,
        ]);
    }

    /**
     * Send a queued communication using the applicant's current registered
     * email address. This prevents a stale notification recipient from being
     * used after HR corrects an applicant's email address.
     */
    public function send(int $notificationId): bool
    {
        $stmt = $this->db->prepare("
            SELECT an.*, app.email AS current_applicant_email
            FROM applicant_notifications an
            JOIN applications a ON a.id = an.application_id
            JOIN applicants app ON app.id = a.applicant_id
            WHERE an.id = :id
            LIMIT 1
        ");
        $stmt->execute(['id' => $notificationId]);
        $notification = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$notification) {
            return false;
        }
        if ($notification['status'] === 'sent') {
            return true;
        }

        $recipient = $this->normalizeEmail((string)($notification['current_applicant_email'] ?? ''));
        if ($recipient === '' || !filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            $reason = 'Applicant does not have a valid registered email address.';
            try {
                $this->notificationModel->markFailed($notificationId, $reason);
            } catch (Throwable $e) {
                error_log('ApplicantCommunicationService status update failed: ' . $e->getMessage());
            }
            return false;
        }

        // Keep the persistent delivery record aligned with the current
        // applicant record before sending. No applicant data is exposed in
        // the internal remarks/workflow history.
        if (strcasecmp(trim((string)$notification['recipient_email']), $recipient) !== 0) {
            $updateRecipient = $this->db->prepare(
                "UPDATE applicant_notifications SET recipient_email=:email, updated_at=NOW() WHERE id=:id"
            );
            $updateRecipient->execute([
                'email' => $recipient,
                'id' => $notificationId,
            ]);
        }

        $result = $this->emailService->sendPlainText(
            $recipient,
            (string)$notification['subject'],
            (string)$notification['message']
        );

        try {
            if ($result['success']) {
                $this->notificationModel->markSent($notificationId);
                return true;
            }
            $this->notificationModel->markFailed(
                $notificationId,
                (string)($result['error'] ?? 'Email delivery failed.')
            );
        } catch (Throwable $e) {
            error_log('ApplicantCommunicationService status update failed: ' . $e->getMessage());
        }
        return false;
    }

    public function queueAndSend(array $process, int $userId, string $stage, string $type, string $subject, string $message, string $eventKey, ?int $actionId): array
    {
        $id = $this->queue($process, $userId, $stage, $type, $subject, $message, $eventKey, $actionId);
        $sent = $id !== null ? $this->send($id) : false;
        return ['notification_id' => $id, 'sent' => $sent];
    }

    private function normalizeEmail(string $email): string
    {
        return strtolower(trim($email));
    }
}
