<?php
require_once __DIR__."/../services/Phase2Policy.php";

require_once __DIR__."/../services/Phase2Rubrics.php";

class TeachingDemo
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public function getByProcessId(int $processId): ?array
    {
        $stmt = $this->db->prepare("
            SELECT td.*, ds.subject_name, u.first_name AS creator_fname, u.last_name AS creator_lname
            FROM teaching_demos td
            LEFT JOIN department_subjects ds ON ds.id = td.subject_id
            JOIN users u ON td.created_by = u.id
            WHERE td.hiring_process_id = :process_id
            LIMIT 1
        ");
        $stmt->execute(['process_id' => $processId]);
        $res = $stmt->fetch(PDO::FETCH_ASSOC);
        return $res ?: null;
    }

    /** With no duration field in the current schema, reserve a documented 60-minute slot. */
    public function findScheduleConflict(string $scheduledAt, int $excludeProcessId = 0): ?array
    {
        $start = new DateTimeImmutable($scheduledAt);
        $stmt = $this->db->prepare("SELECT td.scheduled_at, td.hiring_process_id, ds.subject_name
            FROM teaching_demos td
            LEFT JOIN department_subjects ds ON ds.id = td.subject_id
            WHERE td.status IN ('scheduled','tentative') AND td.hiring_process_id <> :excluded
              AND td.scheduled_at < :end_time
              AND td.scheduled_at > :start_before
            ORDER BY td.scheduled_at LIMIT 1");
        $stmt->execute([
            'excluded' => $excludeProcessId,
            'end_time' => $start->modify('+60 minutes')->format('Y-m-d H:i:s'),
            'start_before' => $start->modify('-60 minutes')->format('Y-m-d H:i:s'),
        ]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function createOrUpdateSchedule(int $processId, string $scheduledAt, int $createdBy, ?int $subjectId = null): int
    {
        $existing = $this->getByProcessId($processId);
        if ($existing) {
            $stmt = $this->db->prepare("
                UPDATE teaching_demos 
                SET scheduled_at = :scheduled_at, subject_id = :subject_id, status = 'scheduled'
                WHERE id = :id
            ");
            $stmt->execute([
                'scheduled_at' => $scheduledAt,
                'subject_id' => $subjectId,
                'id' => $existing['id']
            ]);
            return (int)$existing['id'];
        } else {
            $stmt = $this->db->prepare("
                INSERT INTO teaching_demos (hiring_process_id, subject_id, scheduled_at, status, created_by)
                VALUES (:hiring_process_id, :subject_id, :scheduled_at, 'scheduled', :created_by)
            ");
            $stmt->execute([
                'hiring_process_id' => $processId,
                'subject_id'        => $subjectId,
                'scheduled_at'      => $scheduledAt,
                'created_by'        => $createdBy
            ]);
            return (int)$this->db->lastInsertId();
        }
    }

    public function updateDemoStatus(int $demoId, string $status): bool
    {
        $stmt = $this->db->prepare("UPDATE teaching_demos SET status = :status WHERE id = :id");
        return $stmt->execute(['status' => $status, 'id' => $demoId]);
    }


    /** Return the active Program Head accounts expected to evaluate every demo. */
    public function getActiveProgramHeads(): array
    {
        $stmt = $this->db->query("
            SELECT u.id, u.first_name, u.last_name, u.email
            FROM users u
            JOIN roles r ON r.id = u.role_id
            WHERE r.name = 'Program Head' AND u.is_active = 1
            ORDER BY u.first_name, u.last_name, u.id
        ");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Recorded panel evaluations, retained even if an evaluator is later inactive or reassigned. */
    public function getProgramHeadEvaluations(int $demoId): array
    {
        $stmt = $this->db->prepare("
            SELECT e.*, COALESCE(e.guest_evaluator_name,u.first_name) AS evaluator_fname, COALESCE(u.last_name,'') AS evaluator_lname
            FROM evaluations e
            LEFT JOIN users u ON u.id = e.evaluator_id
            WHERE e.teaching_demo_id = :demo_id
            ORDER BY e.created_at ASC, e.id ASC
        ");
        $stmt->execute(['demo_id' => $demoId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function countProgramHeadEvaluations(int $demoId): int
    {
        $stmt = $this->db->prepare("
            SELECT COUNT(*)
            FROM evaluations e
            LEFT JOIN users u ON u.id = e.evaluator_id
            WHERE e.teaching_demo_id = :demo_id
        ");
        $stmt->execute(['demo_id' => $demoId]);
        return (int)$stmt->fetchColumn();
    }

    /** Average rubric score per criterion, available for consolidated review. */
    public function getConsolidatedCriterionScores(int $demoId): array
    {
        $stmt = $this->db->prepare("
            SELECT ec.id AS criterion_id, ec.name AS criterion_name, ec.max_score,
                   AVG(es.score) AS average_score, COUNT(DISTINCT e.id) AS evaluator_count
            FROM evaluations e
            LEFT JOIN users u ON u.id = e.evaluator_id
            JOIN evaluation_scores es ON es.evaluation_id = e.id
            JOIN evaluation_criteria ec ON ec.id = es.criterion_id
            WHERE e.teaching_demo_id = :demo_id
            GROUP BY ec.id, ec.name, ec.max_score
            ORDER BY ec.id
        ");
        $stmt->execute(['demo_id' => $demoId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getActiveCriteria(?int $demoId = null, bool $lock = false): array
    {
        if ($lock) Phase2Rubrics::state($this->db, 'demo', true);
        $suffix = $lock ? ' FOR UPDATE' : '';
        if ($demoId) {
            // A partially evaluated panel must finish using its original criterion IDs.
            $q=$this->db->prepare('SELECT id FROM evaluations WHERE teaching_demo_id=? ORDER BY id LIMIT 1'.$suffix);
            $q->execute([$demoId]);$first=$q->fetchColumn();
            if($first){
                $q=$this->db->prepare('SELECT c.*,g.category AS rubric_category FROM evaluation_scores s JOIN evaluation_criteria c ON c.id=s.criterion_id LEFT JOIN phase2_demo_criterion_groups g ON g.criterion_id=c.id WHERE s.evaluation_id=? ORDER BY c.id'.$suffix);
                $q->execute([$first]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);if($rows)return $rows;
            }
        }
        $stmt=$this->db->query('SELECT c.*,g.category AS rubric_category FROM evaluation_criteria c LEFT JOIN phase2_demo_criterion_groups g ON g.criterion_id=c.id WHERE c.is_active=1 ORDER BY c.id'.$suffix);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getEvaluation(int $demoId, int $evaluatorId): ?array
    {
        $stmt = $this->db->prepare("
            SELECT * FROM evaluations 
            WHERE teaching_demo_id = :demo_id AND evaluator_id = :evaluator_id
            LIMIT 1
        ");
        $stmt->execute(['demo_id' => $demoId, 'evaluator_id' => $evaluatorId]);
        $res = $stmt->fetch(PDO::FETCH_ASSOC);
        return $res ?: null;
    }

    public function getLatestEvaluationByProcess(int $processId): ?array
    {
        $stmt = $this->db->prepare("
            SELECT e.*, COALESCE(e.guest_evaluator_name,u.first_name) AS evaluator_fname, COALESCE(u.last_name,'') AS evaluator_lname
            FROM evaluations e
            JOIN teaching_demos td ON e.teaching_demo_id = td.id
            LEFT JOIN users u ON e.evaluator_id = u.id
            WHERE td.hiring_process_id = :process_id
            ORDER BY e.created_at DESC
            LIMIT 1
        ");
        $stmt->execute(['process_id' => $processId]);
        $res = $stmt->fetch(PDO::FETCH_ASSOC);
        return $res ?: null;
    }

    public function saveEvaluation(int $demoId, int $evaluatorId, float $overallScore, string $recommendation, ?string $remarks): int
    {
        $existing = $this->getEvaluation($demoId, $evaluatorId);
        if ($existing) {
            $stmt = $this->db->prepare("
                UPDATE evaluations 
                SET overall_score = :overall_score, recommendation = :recommendation, remarks = :remarks
                WHERE id = :id
            ");
            $stmt->execute([
                'overall_score'  => $overallScore,
                'recommendation' => $recommendation,
                'remarks'        => $remarks,
                'id'             => $existing['id']
            ]);
            return (int)$existing['id'];
        } else {
            $stmt = $this->db->prepare("
                INSERT INTO evaluations (teaching_demo_id, evaluator_id, overall_score, recommendation, remarks)
                VALUES (:demo_id, :evaluator_id, :overall_score, :recommendation, :remarks)
            ");
            $stmt->execute([
                'demo_id'        => $demoId,
                'evaluator_id'   => $evaluatorId,
                'overall_score'  => $overallScore,
                'recommendation' => $recommendation,
                'remarks'        => $remarks
            ]);
            return (int)$this->db->lastInsertId();
        }
    }

    public function saveGuestEvaluation(int $demoId,int $slotId,string $name,float $overallScore,string $recommendation,?string $remarks): int
    {
        $stmt=$this->db->prepare('INSERT INTO evaluations (teaching_demo_id,evaluator_id,guest_slot_id,guest_evaluator_name,overall_score,recommendation,remarks) VALUES (?,NULL,?,?,?,?,?)');
        $stmt->execute([$demoId,$slotId,$name,$overallScore,$recommendation,$remarks]);
        return (int)$this->db->lastInsertId();
    }

    public function saveScore(int $evaluationId, int $criterionId, ?float $score, ?string $remarks): bool
    {
        $stmt = $this->db->prepare("
            INSERT INTO evaluation_scores (evaluation_id, criterion_id, score, remarks)
            VALUES (:evaluation_id, :criterion_id, :score, :remarks)
            ON DUPLICATE KEY UPDATE score = VALUES(score), remarks = VALUES(remarks)
        ");
        return $stmt->execute([
            'evaluation_id' => $evaluationId,
            'criterion_id'  => $criterionId,
            'score'         => $score,
            'remarks'       => $remarks
        ]);
    }

    public function getEvaluationScores(int $evaluationId): array
    {
        $stmt = $this->db->prepare("
            SELECT es.*, ec.name AS criterion_name, ec.max_score, ec.description
            FROM evaluation_scores es
            JOIN evaluation_criteria ec ON es.criterion_id = ec.id
            WHERE es.evaluation_id = :evaluation_id
        ");
        $stmt->execute(['evaluation_id' => $evaluationId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}