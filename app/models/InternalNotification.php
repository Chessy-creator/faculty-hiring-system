<?php

class InternalNotification
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public function create(array $data): ?int
    {
        $stmt = $this->db->prepare("
            INSERT INTO internal_notifications
                (recipient_user_id, application_id, hiring_process_id, source_workflow_action_id,
                 notification_type, title, message, target_url, notification_key, is_read, created_at)
            VALUES
                (:recipient_user_id, :application_id, :hiring_process_id, :source_workflow_action_id,
                 :notification_type, :title, :message, :target_url, :notification_key, 0, NOW())
            ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)
        ");

        $stmt->execute([
            'recipient_user_id' => (int)$data['recipient_user_id'],
            'application_id' => $data['application_id'] !== null ? (int)$data['application_id'] : null,
            'hiring_process_id' => $data['hiring_process_id'] !== null ? (int)$data['hiring_process_id'] : null,
            'source_workflow_action_id' => $data['source_workflow_action_id'] !== null ? (int)$data['source_workflow_action_id'] : null,
            'notification_type' => (string)$data['notification_type'],
            'title' => (string)$data['title'],
            'message' => (string)$data['message'],
            'target_url' => $data['target_url'] !== null ? (string)$data['target_url'] : null,
            'notification_key' => (string)$data['notification_key'],
        ]);

        return (int)$this->db->lastInsertId();
    }

    /** Retrieve only a notification belonging to the authenticated recipient. */
    public function findForUser(int $notificationId, int $userId): ?array
    {
        if ($notificationId <= 0 || $userId <= 0) return null;
        $stmt = $this->db->prepare("
            SELECT id, application_id, hiring_process_id, notification_type, title, message,
                   target_url, is_read, read_at, created_at
            FROM internal_notifications
            WHERE id = :id AND recipient_user_id = :user_id
            LIMIT 1
        ");
        $stmt->execute(['id' => $notificationId, 'user_id' => $userId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function getUnreadCount(int $userId): int
    {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM internal_notifications WHERE recipient_user_id = :user_id AND is_read = 0");
        $stmt->execute(['user_id' => $userId]);
        return (int)$stmt->fetchColumn();
    }

    public function getRecentForUser(int $userId, int $limit = 8): array
    {
        $limit = max(1, min(25, $limit));
        $stmt = $this->db->prepare("
            SELECT id, application_id, hiring_process_id, notification_type, title, message,
                   target_url, is_read, read_at, created_at
            FROM internal_notifications
            WHERE recipient_user_id = :user_id
            ORDER BY is_read ASC, created_at DESC, id DESC
            LIMIT {$limit}
        ");
        $stmt->execute(['user_id' => $userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function getForUser(int $userId, int $limit = 50): array
    {
        $limit = max(1, min(100, $limit));
        $stmt = $this->db->prepare("
            SELECT id, application_id, hiring_process_id, notification_type, title, message,
                   target_url, is_read, read_at, created_at
            FROM internal_notifications
            WHERE recipient_user_id = :user_id
            ORDER BY created_at DESC, id DESC
            LIMIT {$limit}
        ");
        $stmt->execute(['user_id' => $userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function markRead(int $notificationId, int $userId): bool
    {
        $stmt = $this->db->prepare("
            UPDATE internal_notifications
            SET is_read = 1, read_at = COALESCE(read_at, NOW())
            WHERE id = :id AND recipient_user_id = :user_id
        ");
        $stmt->execute(['id' => $notificationId, 'user_id' => $userId]);
        return $stmt->rowCount() > 0;
    }

    public function markAllRead(int $userId): void
    {
        $stmt = $this->db->prepare("
            UPDATE internal_notifications
            SET is_read = 1, read_at = COALESCE(read_at, NOW())
            WHERE recipient_user_id = :user_id AND is_read = 0
        ");
        $stmt->execute(['user_id' => $userId]);
    }
}
