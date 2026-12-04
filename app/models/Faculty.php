<?php
/**
 * Faculty Model
 * Handles faculty roster, status updates, and applicant transitions.
 */

class Faculty {
    private $db;

    public function __construct($databaseConnection) {
        $this->db = $databaseConnection;
    }

    public function getAll($filters = []) {
        $sql = "SELECT f.*, 
                       a.first_name, a.middle_name, a.last_name, a.email, a.phone, a.address,
                       CONCAT(a.first_name, ' ', IFNULL(CONCAT(a.middle_name, ' '), ''), a.last_name) AS full_name,
                       p.name AS position_name,
                       d.id AS department_id, d.name AS department_name
                FROM faculty f
                JOIN applicants a ON f.applicant_id = a.id
                JOIN positions p ON f.position_id = p.id
                JOIN departments d ON p.department_id = d.id
                WHERE 1=1";

        $params = [];

        if (!empty($filters['search'])) {
            // Use distinct named placeholders for each occurrence. PDO can reject
            // repeated named parameters when emulated prepares are disabled.
            $sql .= " AND (a.first_name LIKE :search_first OR a.last_name LIKE :search_last OR a.email LIKE :search_email)";
            $search = '%' . $filters['search'] . '%';
            $params['search_first'] = $search;
            $params['search_last'] = $search;
            $params['search_email'] = $search;
        }

        if (!empty($filters['department_id'])) {
            $sql .= " AND p.department_id = :dept_id";
            $params['dept_id'] = $filters['department_id'];
        }

        if (!empty($filters['status'])) {
            $sql .= " AND f.status = :status";
            $params['status'] = $filters['status'];
        }

        $sql .= " ORDER BY f.created_at DESC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getById($id) {
        $sql = "SELECT f.*, 
                       a.first_name, a.middle_name, a.last_name, a.email, a.phone, a.address,
                       CONCAT(a.first_name, ' ', IFNULL(CONCAT(a.middle_name, ' '), ''), a.last_name) AS full_name,
                       p.name AS position_name,
                       d.id AS department_id, d.name AS department_name
                FROM faculty f
                JOIN applicants a ON f.applicant_id = a.id
                JOIN positions p ON f.position_id = p.id
                JOIN departments d ON p.department_id = d.id
                WHERE f.id = :id";
        $stmt = $this->db->prepare($sql);
        $stmt->execute(['id' => $id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function getByApplicantId($applicantId) {
        $sql = "SELECT * FROM faculty WHERE applicant_id = :applicant_id";
        $stmt = $this->db->prepare($sql);
        $stmt->execute(['applicant_id' => $applicantId]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function createFromApplicant($applicantId, $positionId, $employmentDate = null) {
        $date = $employmentDate ?: date('Y-m-d');
        $startedTransaction = false;

        try {
            if (!$this->db->inTransaction()) {
                $this->db->beginTransaction();
                $startedTransaction = true;
            }

            $facultyId = $this->createFromApplicantWithinTransaction(
                (int)$applicantId,
                (int)$positionId,
                $date
            );

            if ($facultyId === null) {
                if ($startedTransaction) {
                    $this->db->rollBack();
                }
                return false;
            }

            if ($startedTransaction) {
                $this->db->commit();
            }

            return $facultyId;
        } catch (Throwable $e) {
            if ($startedTransaction && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            error_log('Faculty::createFromApplicant: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Creates a faculty record while participating in an existing transaction.
     * Returns null when the applicant already has a faculty record.
     */
    public function createFromApplicantWithinTransaction(
        int $applicantId,
        int $positionId,
        ?string $employmentDate = null
    ): ?int {
        $lock = $this->db->prepare(
            "SELECT id FROM applicants WHERE id = :id FOR UPDATE"
        );
        $lock->execute(['id' => $applicantId]);

        if (!$lock->fetchColumn()) {
            throw new RuntimeException('Applicant record not found.');
        }

        if ($this->getByApplicantId($applicantId)) {
            return null;
        }

        $stmt = $this->db->prepare("
            INSERT INTO faculty (applicant_id, position_id, employment_date, status)
            VALUES (:applicant_id, :position_id, :employment_date, 'active')
        ");
        $stmt->execute([
            'applicant_id' => $applicantId,
            'position_id' => $positionId,
            'employment_date' => $employmentDate ?: date('Y-m-d'),
        ]);

        return (int)$this->db->lastInsertId();
    }

    public function updateStatus($id, $status) {
        $validStatuses = ['active', 'inactive'];
        if (!in_array($status, $validStatuses)) {
            return false;
        }
        $sql = "UPDATE faculty SET status = :status WHERE id = :id";
        $stmt = $this->db->prepare($sql);
        return $stmt->execute(['status' => $status, 'id' => $id]);
    }
}