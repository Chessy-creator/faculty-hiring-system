<?php
/**
 * Assessment Model
 * 
 * Interacts directly with 'assessments' and 'assessment_results' tables.
 */

class Assessment {

    private PDO $db;

    public function __construct(PDO $db) {
        $this->db = $db;
    }

    public function createAssessment(
        int $applicationId,
        int $maqVersionId,
        int $matchedCount,
        int $requiredCount,
        float $alignmentPercentage,
        int $assessedBy
    ): int {
        $stmt = $this->db->prepare("
            INSERT INTO assessments 
                (application_id, maq_version_id, matched_count, required_count, alignment_percentage, assessed_by, created_at)
            VALUES 
                (:application_id, :maq_version_id, :matched_count, :required_count, :alignment_percentage, :assessed_by, NOW())
        ");
        $stmt->execute([
            ':application_id'       => $applicationId,
            ':maq_version_id'       => $maqVersionId,
            ':matched_count'        => $matchedCount,
            ':required_count'       => $requiredCount,
            ':alignment_percentage' => $alignmentPercentage,
            ':assessed_by'          => $assessedBy
        ]);

        return (int)$this->db->lastInsertId();
    }

    public function createAssessmentResult(
        int $assessmentId,
        int $maqCriterionId,
        string $status,
        ?string $notes
    ): bool {
        $stmt = $this->db->prepare("
            INSERT INTO assessment_results 
                (assessment_id, maq_criterion_id, status, notes)
            VALUES 
                (:assessment_id, :maq_criterion_id, :status, :notes)
        ");
        return $stmt->execute([
            ':assessment_id'   => $assessmentId,
            ':maq_criterion_id' => $maqCriterionId,
            ':status'           => $status,
            ':notes'            => $notes
        ]);
    }

    public function getAssessmentById(int $assessmentId): ?array {
        $stmt = $this->db->prepare("
            SELECT a.*, 
                   mv.version_name AS maq_version_name,
                   app.applicant_id, app.position_id,
                   p.name AS position_name, d.name AS department_name,
                   ap.first_name, ap.middle_name, ap.last_name, ap.email,
                   u.first_name AS assessor_first, u.last_name AS assessor_last
            FROM assessments a
            JOIN maq_versions mv ON a.maq_version_id = mv.id
            JOIN applications app ON a.application_id = app.id
            JOIN positions p ON app.position_id = p.id
            JOIN departments d ON p.department_id = d.id
            JOIN applicants ap ON app.applicant_id = ap.id
            LEFT JOIN users u ON a.assessed_by = u.id
            WHERE a.id = :id
        ");
        $stmt->execute([':id' => $assessmentId]);
        $assessment = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$assessment) {
            return null;
        }

        $stmtResults = $this->db->prepare("
            SELECT ar.*,
                   CASE WHEN ms.id IS NOT NULL THEN 'subject' ELSE mc.category END AS category,
                   COALESCE(ms.subject_name, mc.criterion) AS criterion,
                   COALESCE(ms.subject_name, mc.description) AS description,
                   mc.is_required
            FROM assessment_results ar
            JOIN maq_criteria mc
              ON ar.maq_criterion_id = mc.id
             AND mc.maq_version_id = :maq_version_id
            JOIN assessments a2 ON a2.id = ar.assessment_id
            JOIN applications app2 ON app2.id = a2.application_id
            LEFT JOIN maq_subjects ms
              ON ms.maq_version_id = mc.maq_version_id
             AND ms.position_id = app2.position_id
             AND ms.subject_name = mc.criterion
            WHERE ar.assessment_id = :assessment_id
            ORDER BY mc.category ASC, mc.is_required DESC
        ");
        $stmtResults->execute([
            ':assessment_id' => $assessmentId,
            ':maq_version_id' => (int)$assessment['maq_version_id']
        ]);
        $assessment['results'] = $stmtResults->fetchAll(PDO::FETCH_ASSOC);

        return $assessment;
    }

    public function getHistoryByApplication(int $applicationId): array {
        $stmt = $this->db->prepare("
            SELECT a.*, mv.version_name AS maq_version_name,
                   u.first_name AS assessor_first, u.last_name AS assessor_last
            FROM assessments a
            JOIN maq_versions mv ON a.maq_version_id = mv.id
            LEFT JOIN users u ON a.assessed_by = u.id
            WHERE a.application_id = :application_id
            ORDER BY a.created_at DESC
        ");
        $stmt->execute([':application_id' => $applicationId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}