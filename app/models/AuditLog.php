<?php
// app/models/AuditLog.php
require_once __DIR__ . '/../config/database.php';

class AuditLog {
    private PDO $db;

    public function __construct() {
        $this->db = Database::getConnection();
    }

    public function log(?int $userId, string $action, ?string $tableName = null, ?int $recordId = null, ?string $description = null): bool {
        $stmt = $this->db->prepare("
            INSERT INTO audit_logs (user_id, action, table_name, record_id, description)
            VALUES (?, ?, ?, ?, ?)
        ");
        return $stmt->execute([$userId, $action, $tableName, $recordId, $description]);
    }

    public function getRecent(int $limit = 50): array {
        $stmt = $this->db->prepare("
            SELECT a.*, u.username, u.first_name, u.last_name
            FROM audit_logs a
            LEFT JOIN users u ON a.user_id = u.id
            ORDER BY a.created_at DESC
            LIMIT ?
        ");
        $stmt->bindValue(1, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /** Paginated, read-only audit inquiry used by System Administration. */
    private function filterSql(array $filters, array &$params): string {
        $where = [];
        $user = trim((string)($filters['user'] ?? ''));
        $action = trim((string)($filters['action'] ?? ''));
        if ($user !== '') {
            $where[] = "(u.username LIKE ? OR u.first_name LIKE ? OR u.last_name LIKE ?)";
            $term = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $user) . '%';
            array_push($params, $term, $term, $term);
        }
        if ($action !== '') {
            $where[] = 'a.action LIKE ?';
            $params[] = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $action) . '%';
        }
        if (!empty($filters['from'])) { $where[] = 'a.created_at >= ?'; $params[] = $filters['from'] . ' 00:00:00'; }
        if (!empty($filters['to'])) { $where[] = 'a.created_at < DATE_ADD(?, INTERVAL 1 DAY)'; $params[] = $filters['to'] . ' 00:00:00'; }
        return $where ? ' WHERE ' . implode(' AND ', $where) : '';
    }

    public function countFiltered(array $filters): int {
        $params = [];
        $where = $this->filterSql($filters, $params);
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM audit_logs a LEFT JOIN users u ON u.id=a.user_id' . $where);
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    }

    public function getFiltered(array $filters, int $limit, int $offset = 0): array {
        $params = [];
        $where = $this->filterSql($filters, $params);
        $stmt = $this->db->prepare('SELECT a.*, u.username, u.first_name, u.last_name FROM audit_logs a LEFT JOIN users u ON a.user_id=u.id'
            . $where . ' ORDER BY a.created_at DESC, a.id DESC LIMIT ? OFFSET ?');
        foreach ($params as $index => $value) $stmt->bindValue($index + 1, $value);
        $stmt->bindValue(count($params) + 1, max(1, min(5000, $limit)), PDO::PARAM_INT);
        $stmt->bindValue(count($params) + 2, max(0, $offset), PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}