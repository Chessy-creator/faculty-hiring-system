<?php
class EvaluationCriteria {
    private PDO $db;

    public function __construct(?PDO $db = null) {
        $this->db = $db ?? Database::getConnection();
    }

    public function getAll() {
        $stmt = $this->db->prepare("SELECT ec.*, (SELECT COUNT(*) FROM evaluation_scores es WHERE es.criterion_id = ec.id) AS usage_count FROM evaluation_criteria ec WHERE ec.is_active=1 ORDER BY ec.name ASC");
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getById($id) {
        $stmt = $this->db->prepare("SELECT ec.*, (SELECT COUNT(*) FROM evaluation_scores es WHERE es.criterion_id = ec.id) AS usage_count FROM evaluation_criteria ec WHERE ec.id = :id");
        $stmt->execute([':id' => $id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function create($data) {
        $stmt = $this->db->prepare("INSERT INTO evaluation_criteria (name, description, max_score, is_active) VALUES (:name, :description, :max_score, :is_active)");
        return $stmt->execute([
            ':name' => trim($data['name']),
            ':description' => ($data['description'] ?? '') !== '' ? $data['description'] : null,
            ':max_score' => $data['max_score'] ?? 5.00,
            ':is_active' => isset($data['is_active']) ? (int)$data['is_active'] : 1
        ]) ? $this->db->lastInsertId() : false;
    }

    public function update($id, $data) {
        $stmt = $this->db->prepare("UPDATE evaluation_criteria SET name = :name, description = :description, max_score = :max_score, is_active = :is_active WHERE id = :id");
        return $stmt->execute([
            ':id' => $id,
            ':name' => trim($data['name']),
            ':description' => ($data['description'] ?? '') !== '' ? $data['description'] : null,
            ':max_score' => $data['max_score'] ?? 5.00,
            ':is_active' => isset($data['is_active']) ? (int)$data['is_active'] : 1
        ]);
    }

    public function updateStatusOnly($id, $status) {
        $stmt = $this->db->prepare("UPDATE evaluation_criteria SET is_active = :status WHERE id = :id");
        return $stmt->execute([':id' => $id, ':status' => (int)$status]);
    }
}
