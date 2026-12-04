<?php

require_once __DIR__ . '/../services/DocumentNamingService.php';

class Document {
    private PDO $db;

    public function __construct(PDO $db) {
        $this->db = $db;
    }

    public function create(array $data): int {
        $stmt = $this->db->prepare("
            INSERT INTO documents (
                applicant_id, document_type, original_filename, stored_filename,
                file_path, mime_type, file_size, extraction_status, verification_status, uploaded_by, guest_evaluator_name
            ) VALUES (
                :applicant_id, :document_type, :original_filename, :stored_filename,
                :file_path, :mime_type, :file_size, :extraction_status, :verification_status, :uploaded_by, :guest_evaluator_name
            )
        ");

        $stmt->execute([
            ':applicant_id'        => $data['applicant_id'],
            ':document_type'       => $data['document_type'],
            ':original_filename'   => $data['original_filename'],
            ':stored_filename'     => $data['stored_filename'],
            ':file_path'           => $data['file_path'],
            ':mime_type'           => $data['mime_type'] ?? null,
            ':file_size'           => $data['file_size'] ?? null,
            ':extraction_status'   => $data['extraction_status'] ?? 'not_processed',
            ':verification_status' => $data['verification_status'] ?? 'unverified',
            ':uploaded_by'         => $data['uploaded_by'] ?? null,
            ':guest_evaluator_name' => $data['guest_evaluator_name'] ?? null
        ]);

        return (int)$this->db->lastInsertId();
    }

    public function findById(int $id): ?array {
        $stmt = $this->db->prepare("
            SELECT d.*,
                   CONCAT(a.first_name, ' ', COALESCE(a.middle_name, ''), ' ', a.last_name) AS applicant_name,
                   a.email AS applicant_email,
                   COALESCE(d.guest_evaluator_name,NULLIF(TRIM(CONCAT_WS(' ', u.first_name, u.last_name)), ''), 'Applicant (online)') AS uploader_name
            FROM documents d
            JOIN applicants a ON d.applicant_id = a.id
            LEFT JOIN users u ON d.uploaded_by = u.id
            WHERE d.id = :id
        ");
        $stmt->execute([':id' => $id]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return $result ? DocumentNamingService::decorate($this->db, [$result])[0] : null;
    }

    public function findByApplicantId(int $applicantId): array {
        $stmt = $this->db->prepare("
            SELECT d.*, COALESCE(d.guest_evaluator_name,NULLIF(TRIM(CONCAT_WS(' ', u.first_name, u.last_name)), ''), 'Applicant (online)') AS uploader_name
            FROM documents d
            LEFT JOIN users u ON d.uploaded_by = u.id
            WHERE d.applicant_id = :applicant_id AND d.archived_at IS NULL
            ORDER BY d.created_at DESC
        ");
        $stmt->execute([':applicant_id' => $applicantId]);
        return DocumentNamingService::decorate($this->db, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function getAll(array $filters = []): array {
        $sql = "
            SELECT d.*,
                   CONCAT(a.first_name, ' ', a.last_name) AS applicant_name,
                   COALESCE(d.guest_evaluator_name,NULLIF(TRIM(CONCAT_WS(' ', u.first_name, u.last_name)), ''), 'Applicant (online)') AS uploader_name
            FROM documents d
            JOIN applicants a ON d.applicant_id = a.id
            LEFT JOIN users u ON d.uploaded_by = u.id
            WHERE d.archived_at IS NULL
        ";
        $params = [];

        if (!empty($filters['applicant_id'])) {
            $sql .= " AND d.applicant_id = :applicant_id";
            $params[':applicant_id'] = (int)$filters['applicant_id'];
        }
        if (!empty($filters['document_type'])) {
            $sql .= " AND d.document_type = :document_type";
            $params[':document_type'] = trim($filters['document_type']);
        }
        if (!empty($filters['verification_status'])) {
            $sql .= " AND d.verification_status = :verification_status";
            $params[':verification_status'] = trim($filters['verification_status']);
        }

        $sql .= " ORDER BY d.created_at DESC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return DocumentNamingService::decorate($this->db, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function update(int $id, string $documentType, string $originalFilename): bool {
        $stmt = $this->db->prepare("
            UPDATE documents
            SET document_type = :document_type,
                original_filename = :original_filename,
                updated_at = CURRENT_TIMESTAMP
            WHERE id = :id AND archived_at IS NULL
        ");
        return $stmt->execute([
            ':id' => $id,
            ':document_type' => $documentType,
            ':original_filename' => $originalFilename
        ]);
    }

    public function updateExtractionStatus(int $id, string $status): bool {
        if (!in_array($status, ['not_processed', 'processing', 'completed', 'failed'], true)) {
            throw new InvalidArgumentException('Invalid extraction status.');
        }
        $stmt = $this->db->prepare("UPDATE documents SET extraction_status = :status, updated_at = CURRENT_TIMESTAMP WHERE id = :id AND archived_at IS NULL");
        return $stmt->execute([':status' => $status, ':id' => $id]);
    }

    public function updateVerificationStatus(int $id, string $status): bool {
        if (!in_array($status, ['unverified', 'verified'], true)) {
            throw new InvalidArgumentException('Invalid verification status.');
        }
        $stmt = $this->db->prepare("UPDATE documents SET verification_status = :status, updated_at = CURRENT_TIMESTAMP WHERE id = :id AND archived_at IS NULL");
        return $stmt->execute([':status' => $status, ':id' => $id]);
    }

    public function delete(int $id): bool {
        $stmt = $this->db->prepare("DELETE FROM documents WHERE id = :id AND archived_at IS NULL");
        return $stmt->execute([':id' => $id]);
    }
}
