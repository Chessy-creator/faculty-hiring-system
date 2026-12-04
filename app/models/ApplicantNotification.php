<?php

class ApplicantNotification
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public function createPending(array $data): int
    {
        $stmt = $this->db->prepare("
            INSERT INTO applicant_notifications
                (application_id, hiring_process_id, stage, notification_type, recipient_email, subject, message, status, created_by, source_workflow_action_id, notification_key, created_at, updated_at)
            VALUES
                (:application_id, :hiring_process_id, :stage, :notification_type, :recipient_email, :subject, :message, 'pending', :created_by, :source_workflow_action_id, :notification_key, NOW(), NOW())
        ");
        $stmt->execute([
            'application_id' => $data['application_id'],
            'hiring_process_id' => $data['hiring_process_id'],
            'stage' => $data['stage'],
            'notification_type' => $data['notification_type'],
            'recipient_email' => $data['recipient_email'],
            'subject' => $data['subject'],
            'message' => $data['message'],
            'created_by' => $data['created_by'] ?? null,
            'source_workflow_action_id' => $data['source_workflow_action_id'] ?? null,
            'notification_key' => $data['notification_key'],
        ]);
        return (int)$this->db->lastInsertId();
    }

    public function markSent(int $id): void
    {
        $stmt = $this->db->prepare("UPDATE applicant_notifications SET status='sent', sent_at=NOW(), failure_reason=NULL, updated_at=NOW() WHERE id=:id");
        $stmt->execute(['id' => $id]);
    }

    public function markFailed(int $id, string $reason): void
    {
        $stmt = $this->db->prepare("UPDATE applicant_notifications SET status='failed', failure_reason=:reason, updated_at=NOW() WHERE id=:id");
        $stmt->execute(['id' => $id, 'reason' => mb_substr($reason, 0, 2000)]);
    }

    public function getByProcessId(int $processId): array
    {
        $stmt = $this->db->prepare("
            SELECT an.*, u.first_name AS creator_first_name, u.last_name AS creator_last_name
            FROM applicant_notifications an
            LEFT JOIN users u ON u.id = an.created_by
            WHERE an.hiring_process_id = :process_id
            ORDER BY an.created_at DESC, an.id DESC
        ");
        $stmt->execute(['process_id' => $processId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findByKey(string $key): ?array
    {
        $stmt = $this->db->prepare("SELECT * FROM applicant_notifications WHERE notification_key=:key LIMIT 1");
        $stmt->execute(['key' => $key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }
}
