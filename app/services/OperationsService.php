<?php
/** Operational metadata only: no mailbox contents, documents or credentials. */
require_once __DIR__ . '/../config/database.php';

final class OperationsService {
    private PDO $db;
    public const JOB = 'outlook_sync';

    public function __construct() { $this->db = Database::getConnection(); }

    public static function recordSyncRun(string $outcome, int $elapsedMs, array $counts = [], ?string $reason = null, string $source = 'activity'): void {
        if (!in_array($outcome, ['success','partial','failed','skipped'], true)) return;
        if ($reason !== null && !in_array($reason, ['LOCK_BUSY','NOT_CONNECTED','PARTIAL_IMPORT','SYNC_FAILED'], true)) return;
        if (!in_array($source, ['legacy_cron', 'manual', 'activity', 'webhook', 'maintenance'], true)) return;
        try {
            $db = Database::getConnection();
            $query = $db->prepare('INSERT INTO operational_job_runs (job_name, trigger_source, outcome, message_count, intake_count, imported_count, duration_ms, reason_code) VALUES (?,?,?,?,?,?,?,?)');
            $query->execute([self::JOB, $source, $outcome, max(0, (int)($counts['messages'] ?? 0)),
                max(0, (int)($counts['intake'] ?? 0)), max(0, (int)($counts['imported'] ?? 0)),
                max(0, min($elapsedMs, 2147483647)), $reason]);
        } catch (Throwable $ignored) {
            // An unapplied migration or monitoring outage must never break mailbox synchronization.
            error_log('FHS operational job metrics could not be recorded.');
        }
    }

    public function summary(): array {
        $summary = ['ready' => false, 'last' => null, 'recent_failures' => null];
        try {
            $stmt = $this->db->prepare('SELECT id, trigger_source, outcome, message_count, intake_count,
                imported_count, duration_ms, reason_code, completed_at
                FROM operational_job_runs WHERE job_name=? ORDER BY completed_at DESC, id DESC LIMIT 1');
            $stmt->execute([self::JOB]);
            $summary['last'] = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
            $stmt = $this->db->prepare("SELECT COUNT(*) FROM operational_job_runs WHERE job_name=?
                AND outcome IN ('failed','partial') AND completed_at >= NOW()-INTERVAL 7 DAY");
            $stmt->execute([self::JOB]);
            $summary['recent_failures'] = (int)$stmt->fetchColumn();
            $summary['ready'] = true;
        } catch (Throwable $ignored) { /* Show unavailable until migration, not a false success. */ }
        return $summary;
    }

    public function recentRuns(int $limit = 40): array {
        try {
            $stmt = $this->db->prepare('SELECT trigger_source, outcome, message_count, intake_count, imported_count,
                duration_ms, reason_code, completed_at FROM operational_job_runs
                WHERE job_name=? ORDER BY completed_at DESC, id DESC LIMIT ?');
            $stmt->bindValue(1, self::JOB);
            $stmt->bindValue(2, max(1, min($limit, 100)), PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $ignored) { return []; }
    }

    public function incidentCount(): ?int {
        try { return (int)$this->db->query("SELECT COUNT(*) FROM operational_incidents WHERE status<>'resolved'")->fetchColumn(); }
        catch (Throwable $ignored) { return null; }
    }

    public function incidents(?string $status = null): array {
        try {
            $sql = 'SELECT i.*, creator.first_name AS creator_first, creator.last_name AS creator_last FROM operational_incidents i LEFT JOIN users creator ON creator.id=i.created_by';
            $params = [];
            if ($status !== null && in_array($status, ['open','investigating','resolved'], true)) { $sql .= ' WHERE i.status=?'; $params[] = $status; }
            $sql .= ' ORDER BY CASE i.status WHEN \'open\' THEN 0 WHEN \'investigating\' THEN 1 ELSE 2 END, i.created_at DESC, i.id DESC LIMIT 100';
            $stmt = $this->db->prepare($sql);
            $stmt->execute($params);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $ignored) { return []; }
    }

    public function createIncident(string $title, string $category, string $severity, string $description, int $actor): int {
        $this->validate($title, $category, $severity, $description);
        $stmt = $this->db->prepare('INSERT INTO operational_incidents (title,category,severity,description,created_by,updated_by) VALUES (?,?,?,?,?,?)');
        $stmt->execute([$title,$category,$severity,$description,$actor,$actor]);
        return (int)$this->db->lastInsertId();
    }

    public function updateIncident(int $id, string $status, string $note, int $actor): bool {
        if ($id <= 0 || !in_array($status, ['open','investigating','resolved'], true) || strlen($note) > 1500) {
            throw new InvalidArgumentException('Invalid incident status or resolution note.');
        }
        if ($status === 'resolved' && trim($note) === '') throw new InvalidArgumentException('Add a resolution note before resolving an incident.');
        $stmt = $this->db->prepare('UPDATE operational_incidents SET status=?, resolution_note=?, updated_by=?, resolved_at=CASE WHEN ? = \'resolved\' THEN COALESCE(resolved_at, NOW()) ELSE NULL END WHERE id=?');
        $stmt->execute([$status, $note !== '' ? $note : null, $actor, $status, $id]);
        $exists = $this->db->prepare('SELECT 1 FROM operational_incidents WHERE id=?');
        $exists->execute([$id]);
        return (bool)$exists->fetchColumn();
    }

    private function validate(string $title, string $category, string $severity, string $description): void {
        if ($title === '' || strlen($title) > 160 || $description === '' || strlen($description) > 1500
            || !in_array($category, ['sync','access','database','other'], true)
            || !in_array($severity, ['low','medium','high'], true)) {
            throw new InvalidArgumentException('Provide a title, category, severity and a brief incident summary within the field limits.');
        }
    }

    public function securitySummary(): array {
        $result = ['users_active'=>null,'users_inactive'=>null,'sso_failures'=>null,'latest_events'=>[],'access_actions'=>[]];
        try {
            $users = $this->db->query('SELECT SUM(is_active=1) AS active, SUM(is_active=0) AS inactive FROM users')->fetch(PDO::FETCH_ASSOC);
            $result['users_active'] = (int)$users['active'];
            $result['users_inactive'] = (int)$users['inactive'];
        } catch (Throwable $ignored) {}
        try {
            $result['sso_failures'] = (int)$this->db->query("SELECT COUNT(*) FROM technical_events WHERE component='microsoft_sso' AND created_at>=NOW()-INTERVAL 7 DAY")->fetchColumn();
            $result['latest_events'] = $this->db->query("SELECT event_code, error_message, created_at FROM technical_events WHERE component='microsoft_sso' ORDER BY id DESC LIMIT 12")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $ignored) {
            try { $result['latest_events']=$this->db->query("SELECT event_code,NULL AS error_message,created_at FROM technical_events WHERE component='microsoft_sso' ORDER BY id DESC LIMIT 12")->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $ignoredAgain) {}
        }
        try {
            $result['access_actions'] = $this->db->query("SELECT a.action, a.created_at, u.first_name, u.last_name
                FROM audit_logs a LEFT JOIN users u ON u.id=a.user_id
                WHERE a.action IN ('LOGIN_SUCCESS','LOGOUT','USER_CREATED','USER_UPDATED','USER_DELETED','USER_ACTIVATED','USER_DEACTIVATED','SSO_ACCOUNT_REGISTERED')
                ORDER BY a.id DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $ignored) {}
        return $result;
    }
}
