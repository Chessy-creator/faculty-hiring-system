<?php
require_once __DIR__.'/../helpers/PersonnelFormatting.php';

class Qualification {
    private PDO $db;

    public function __construct(PDO $db) {
        $this->db = $db;
    }

    public function create(array $data): int {
        $data = PersonnelFormatting::qualificationFields($data);
        $stmt = $this->db->prepare("
            INSERT INTO qualifications (
                applicant_id, category, title, institution, description, 
                date_obtained, expiry_date, is_verified, source_document_id
            ) VALUES (
                :applicant_id, :category, :title, :institution, :description, 
                :date_obtained, :expiry_date, :is_verified, :source_document_id
            )
        ");

        $stmt->execute([
            ':applicant_id' => $data['applicant_id'],
            ':category'     => $data['category'],
            ':title'        => $data['title'],
            ':institution'  => $data['institution'] ?? null,
            ':description'  => $data['description'] ?? null,
            ':date_obtained'=> !empty($data['date_obtained']) ? $data['date_obtained'] : null,
            ':expiry_date'  => !empty($data['expiry_date']) ? $data['expiry_date'] : null,
            ':is_verified'   => !empty($data['is_verified']) ? 1 : 0,
            ':source_document_id' => $data['source_document_id'] ?? null
        ]);

        return (int)$this->db->lastInsertId();
    }

    public function findById(int $id): ?array {
        $stmt = $this->db->prepare("SELECT * FROM qualifications WHERE id = :id");
        $stmt->execute([':id' => $id]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return $result ?: null;
    }

    public function findByApplicantId(int $applicantId): array {
        $stmt = $this->db->prepare("
            SELECT * FROM qualifications 
            WHERE applicant_id = :applicant_id 
            ORDER BY category ASC, date_obtained DESC
        ");
        $stmt->execute([':applicant_id' => $applicantId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Only qualifications explicitly linked to this document are shown here. */
    public function findBySourceDocumentId(int $documentId, int $applicantId): array {
        $stmt = $this->db->prepare("SELECT * FROM qualifications WHERE source_document_id = :doc AND applicant_id = :app ORDER BY category ASC, date_obtained DESC");
        $stmt->execute([':doc' => $documentId, ':app' => $applicantId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function update(int $id, array $data): bool {
        $data = PersonnelFormatting::qualificationFields($data);
        $stmt = $this->db->prepare("
            UPDATE qualifications SET
                category = :category,
                title = :title,
                institution = :institution,
                description = :description,
                date_obtained = :date_obtained,
                expiry_date = :expiry_date,
                is_verified = :is_verified,
                updated_at = CURRENT_TIMESTAMP
            WHERE id = :id
        ");

        return $stmt->execute([
            ':id'           => $id,
            ':category'     => $data['category'],
            ':title'        => $data['title'],
            ':institution'  => $data['institution'] ?? null,
            ':description'  => $data['description'] ?? null,
            ':date_obtained'=> !empty($data['date_obtained']) ? $data['date_obtained'] : null,
            ':expiry_date'  => !empty($data['expiry_date']) ? $data['expiry_date'] : null,
            ':is_verified'   => !empty($data['is_verified']) ? 1 : 0
        ]);
    }

    public function setVerification(int $id, bool $isVerified): bool {
        $stmt = $this->db->prepare("
            UPDATE qualifications 
            SET is_verified = :is_verified, updated_at = CURRENT_TIMESTAMP 
            WHERE id = :id
        ");
        return $stmt->execute([':is_verified' => $isVerified ? 1 : 0, ':id' => $id]);
    }

    public function delete(int $id): bool {
        $stmt = $this->db->prepare("DELETE FROM qualifications WHERE id = :id");
        return $stmt->execute([':id' => $id]);
    }
}