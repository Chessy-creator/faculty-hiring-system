<?php
/**
 * AssessmentService
 * Persists immutable qualification-assessment snapshots and their criterion results.
 */
require_once __DIR__ . '/QualificationMatchingService.php';
require_once __DIR__ . '/../models/Assessment.php';
require_once __DIR__ . '/../models/AuditLog.php';

class AssessmentService {
    private PDO $db;
    private QualificationMatchingService $matchingService;

    public function __construct(PDO $db) {
        $this->db = $db;
        $this->matchingService = new QualificationMatchingService($db);
    }

    public function runAndSaveAssessment(int $applicationId, int $userId, ?int $maqVersionId = null): int {
        if ($userId <= 0) {
            throw new InvalidArgumentException('Authenticated assessor is required.');
        }

        $existing = $this->getApplicationHistory($applicationId);
        if (!empty($existing)) {
            throw new RuntimeException('An official qualification assessment already exists for this application. View the existing assessment history instead.');
        }

        $assessmentData = $this->matchingService->evaluateApplication($this->db, $applicationId, $maqVersionId);
        if (isset($assessmentData['error'])) {
            throw new RuntimeException($assessmentData['error']);
        }

        $this->db->beginTransaction();
        try {
            $assessmentModel = new Assessment($this->db);
            $assessmentId = $assessmentModel->createAssessment(
                $applicationId,
                (int)$assessmentData['maq_version_id'],
                (int)$assessmentData['matched_count'],
                (int)$assessmentData['required_count'],
                (float)$assessmentData['alignment_percentage'],
                $userId
            );

            foreach ($assessmentData['results'] as $result) {
                $assessmentModel->createAssessmentResult(
                    $assessmentId,
                    (int)$result['maq_criterion_id'],
                    $result['status'],
                    $result['notes']
                );
            }

            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }

        (new AuditLog())->log(
            $userId,
            'SAVE_ASSESSMENT',
            'assessments',
            $assessmentId,
            "Saved and locked official qualification assessment record for Application #{$applicationId} using MAQ version #{$assessmentData['maq_version_id']}: {$assessmentData['matched_count']} of {$assessmentData['required_count']} MAQ subjects matched."
        );

        return $assessmentId;
    }

    public function getAssessmentDetails(int $assessmentId): ?array {
        return (new Assessment($this->db))->getAssessmentById($assessmentId);
    }

    public function getApplicationHistory(int $applicationId): array {
        return (new Assessment($this->db))->getHistoryByApplication($applicationId);
    }
}
