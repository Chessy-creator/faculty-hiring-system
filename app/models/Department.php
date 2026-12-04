<?php
require_once __DIR__ . '/../services/AcademicTermService.php';
class Department {
    private PDO $db;

    public function __construct(?PDO $db = null) {
        $this->db = $db ?? Database::getConnection();
    }

    public function getAll(): array {
        $stmt = $this->db->query("
            SELECT d.*,
                   (SELECT COUNT(*) FROM positions p WHERE p.department_id = d.id) AS position_count,
                   (SELECT COUNT(DISTINCT a.id)
                    FROM applications a JOIN positions p ON p.id = a.position_id
                    WHERE p.department_id = d.id) AS application_count,
                   (SELECT COUNT(*) FROM faculty f JOIN positions p ON p.id = f.position_id
                    WHERE p.department_id = d.id) AS faculty_count,
                   CONCAT(u.first_name, ' ', u.last_name) AS program_head_name
            FROM departments d
            LEFT JOIN users u ON d.program_head_user_id = u.id
            ORDER BY d.name ASC
        ");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getById(int $id): ?array {
        $stmt = $this->db->prepare("SELECT * FROM departments WHERE id = :id");
        $stmt->execute([':id' => $id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function getProgramHeads(): array {
        $stmt = $this->db->query("
            SELECT id, first_name, last_name, email
            FROM users
            WHERE role_id = (SELECT id FROM roles WHERE name = 'Program Head' LIMIT 1)
              AND is_active = 1
            ORDER BY first_name, last_name
        ");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Read-only leadership names for the organization-wide academic hierarchy. */
    public function getSchoolAdministrators(): array {
        $stmt = $this->db->query("
            SELECT u.first_name, u.last_name
            FROM users u
            JOIN roles r ON r.id = u.role_id
            WHERE r.name = 'School Administrator' AND u.is_active = 1
            ORDER BY u.last_name, u.first_name
        ");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Active academic heads appear at the top of the organizational view. */
    public function getAcademicHeads(): array {
        $stmt = $this->db->query("
            SELECT u.first_name, u.last_name
            FROM users u
            JOIN roles r ON r.id = u.role_id
            WHERE r.name = 'Academic Head' AND u.is_active = 1
            ORDER BY u.last_name, u.first_name
        ");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Read-only hierarchy: active departments and their active faculty members.
     * A Program Head's user ID scopes both queries at the database level.
     */
    public function getOrganizationHierarchy(?int $programHeadUserId = null): array {
        $scope = $programHeadUserId !== null ? ' AND d.program_head_user_id = :viewer_id' : '';
        $parameters = $programHeadUserId !== null ? [':viewer_id' => $programHeadUserId] : [];
        $stmt = $this->db->prepare("
            SELECT d.id, d.name, d.program_head_user_id,
                   u.first_name AS head_first_name, u.last_name AS head_last_name
            FROM departments d
            LEFT JOIN users u ON u.id = d.program_head_user_id AND u.is_active = 1
                AND u.role_id = (SELECT r.id FROM roles r WHERE r.name = 'Program Head' LIMIT 1)
            WHERE d.is_active = 1{$scope}
            ORDER BY d.name, d.id
        ");
        $stmt->execute($parameters);
        $departments = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$departments) return [];

        $indexById = [];
        foreach ($departments as $index => &$department) {
            $department['faculty'] = [];
            $indexById[(int)$department['id']] = $index;
        }
        unset($department);

        $facultyStmt = $this->db->prepare("
            SELECT d.id AS department_id, f.id AS faculty_id, p.name AS position_name,
                   a.title, a.first_name, a.middle_name, a.last_name, a.suffix
            FROM faculty f
            JOIN applicants a ON a.id = f.applicant_id
            JOIN positions p ON p.id = f.position_id
            JOIN departments d ON d.id = p.department_id
            WHERE d.is_active = 1 AND f.status = 'active'{$scope}
            ORDER BY d.id, a.last_name, a.first_name, f.id
        ");
        $facultyStmt->execute($parameters);
        foreach ($facultyStmt->fetchAll(PDO::FETCH_ASSOC) as $member) {
            $id = (int)$member['department_id'];
            if (isset($indexById[$id])) {
                $departments[$indexById[$id]]['faculty'][] = $member;
            }
        }
        return $departments;
    }

    private function validProgramHead(?int $userId): bool {
        if ($userId === null) return true;
        $stmt = $this->db->prepare("SELECT 1 FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ? AND u.is_active = 1 AND r.name = 'Program Head' LIMIT 1");
        $stmt->execute([$userId]);
        return (bool)$stmt->fetchColumn();
    }

    public function create(array $data) {
        $name = trim((string)($data['name'] ?? ''));
        $headId = isset($data['program_head_user_id']) && (int)$data['program_head_user_id'] > 0 ? (int)$data['program_head_user_id'] : null;
        if ($name === '' || !$this->validProgramHead($headId)) return false;

        $stmt = $this->db->prepare("INSERT INTO departments (name, description, program_head_user_id, is_active) VALUES (:name, :description, :head_id, :is_active)");
        $locked=false;
        try {
            AcademicTermService::lock($this->db);
            $locked=true;
            $this->db->beginTransaction();
            $stmt->execute([
                ':name' => $name,
                ':description' => trim((string)($data['description'] ?? '')) !== '' ? trim($data['description']) : null,
                ':head_id' => $headId,
                ':is_active' => isset($data['is_active']) ? (int)$data['is_active'] : 1
            ]);
            $id=(int)$this->db->lastInsertId();
            AcademicTermService::inheritActiveTerm($this->db,$id);
            $this->db->commit();
            return $id;
        } catch (Throwable $e) {
            if ($locked && $this->db->inTransaction()) $this->db->rollBack();
            error_log('Department::create: ' . $e->getMessage());
            return false;
        } finally {
            if ($locked) AcademicTermService::unlock($this->db);
        }
    }

    public function update(int $id, array $data): bool {
        $name = trim((string)($data['name'] ?? ''));
        $headId = isset($data['program_head_user_id']) && (int)$data['program_head_user_id'] > 0 ? (int)$data['program_head_user_id'] : null;
        if ($name === '' || !$this->validProgramHead($headId)) return false;

        $stmt = $this->db->prepare("UPDATE departments SET name = :name, description = :description, program_head_user_id = :head_id, is_active = :is_active WHERE id = :id");
        try {
            return $stmt->execute([
                ':id' => $id,
                ':name' => $name,
                ':description' => trim((string)($data['description'] ?? '')) !== '' ? trim($data['description']) : null,
                ':head_id' => $headId,
                ':is_active' => isset($data['is_active']) ? (int)$data['is_active'] : 1
            ]);
        } catch (PDOException $e) {
            error_log('Department::update: ' . $e->getMessage());
            return false;
        }
    }

    public function toggleStatus(int $id, int $status): bool {
        $stmt = $this->db->prepare("UPDATE departments SET is_active = :status WHERE id = :id");
        return $stmt->execute([':status' => $status, ':id' => $id]);
    }
}
