<?php
class Position {
    private PDO $db;

    public function __construct(?PDO $db = null) {
        $this->db = $db ?? Database::getConnection();
    }

    public function getAll() {
        $stmt = $this->db->prepare("SELECT p.*, d.name AS department_name, CONCAT(u.first_name, ' ', u.last_name) AS program_head_name FROM positions p INNER JOIN departments d ON p.department_id = d.id LEFT JOIN users u ON d.program_head_user_id = u.id ORDER BY d.name ASC, p.name ASC");
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getById($id) {
        $stmt = $this->db->prepare("SELECT p.*, d.name AS department_name, CONCAT(u.first_name, ' ', u.last_name) AS program_head_name FROM positions p INNER JOIN departments d ON p.department_id = d.id LEFT JOIN users u ON d.program_head_user_id = u.id WHERE p.id = :id");
        $stmt->execute([':id' => $id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function getByDepartment($departmentId) {
        $stmt = $this->db->prepare("SELECT * FROM positions WHERE department_id = :department_id AND is_active = 1 ORDER BY name ASC");
        $stmt->execute([':department_id' => $departmentId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Includes inactive records, so imports reuse existing positions without changing them. */
    public function findByDepartmentAndName(int $departmentId, string $name): ?array {
        $stmt = $this->db->prepare('SELECT id, department_id, name, is_active FROM positions WHERE department_id = :department_id AND name = :name LIMIT 1');
        $stmt->execute([':department_id' => $departmentId, ':name' => trim($name)]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function departmentExists(int $departmentId): bool {
        $stmt = $this->db->prepare("SELECT 1 FROM departments WHERE id = ?");
        $stmt->execute([$departmentId]);
        return (bool)$stmt->fetchColumn();
    }

    public function hasOperationalReferences(int $id): bool {
        foreach ([
            'applications' => 'position_id',
            'faculty' => 'position_id',
            'maq_criteria' => 'position_id'
        ] as $table => $column) {
            $stmt = $this->db->prepare("SELECT 1 FROM {$table} WHERE {$column} = ? LIMIT 1");
            $stmt->execute([$id]);
            if ($stmt->fetchColumn()) {
                return true;
            }
        }
        return false;
    }

    public function create($data) {
        $departmentId = (int)($data['department_id'] ?? 0);
        if ($departmentId <= 0 || !$this->departmentExists($departmentId) || trim((string)($data['name'] ?? '')) === '') {
            return false;
        }
        $stmt = $this->db->prepare("INSERT INTO positions (department_id, name, description, is_active) VALUES (:department_id, :name, :description, :is_active)");
        try {
            return $stmt->execute([
                ':department_id' => $departmentId,
                ':name' => trim($data['name']),
                ':description' => ($data['description'] ?? '') !== '' ? $data['description'] : null,
                ':is_active' => isset($data['is_active']) ? (int)$data['is_active'] : 1
            ]) ? $this->db->lastInsertId() : false;
        } catch (PDOException $e) {
            return false;
        }
    }

    public function update($id, $data) {
        $departmentId = (int)($data['department_id'] ?? 0);
        if ($departmentId <= 0 || !$this->departmentExists($departmentId) || trim((string)($data['name'] ?? '')) === '') {
            return false;
        }
        $stmt = $this->db->prepare("UPDATE positions SET department_id = :department_id, name = :name, description = :description, is_active = :is_active WHERE id = :id");
        try {
            return $stmt->execute([
                ':id' => $id,
                ':department_id' => $departmentId,
                ':name' => trim($data['name']),
                ':description' => ($data['description'] ?? '') !== '' ? $data['description'] : null,
                ':is_active' => isset($data['is_active']) ? (int)$data['is_active'] : 1
            ]);
        } catch (PDOException $e) {
            return false;
        }
    }

    public function toggleStatus($id, $status) {
        $stmt = $this->db->prepare("UPDATE positions SET is_active = :status WHERE id = :id");
        return $stmt->execute([':id' => $id, ':status' => (int)$status]);
    }
}
