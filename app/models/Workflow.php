<?php

class Workflow
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public function getHiringProcessByApplicationId(int $applicationId): ?array
    {
        $stmt = $this->db->prepare("
            SELECT hp.*, a.status AS application_status, app.first_name, app.last_name, 
                   p.name AS position_name, d.id AS department_id, d.name AS department_name,
                   td.scheduled_at AS teaching_demo_scheduled_at, td.status AS teaching_demo_status,
                   (SELECT wa.action FROM workflow_actions wa WHERE wa.hiring_process_id = hp.id AND wa.action NOT IN ('WORKFLOW_OUTCOME_NOTICE_INTENT','HR_EXAM_SCHEDULE_CANCELLED') ORDER BY wa.created_at DESC, wa.id DESC LIMIT 1) AS latest_workflow_action,
                   (SELECT wa.from_stage FROM workflow_actions wa WHERE wa.hiring_process_id=hp.id AND wa.action IN ('HR_DIRECT_REJECTION','PROGRAM_HEAD_DIRECT_REJECTION','ACADEMIC_HEAD_DIRECT_REJECTION','SCHOOL_ADMIN_DIRECT_REJECTION','APPLICANT_MARKED_DORMANT') ORDER BY wa.id DESC LIMIT 1) AS closed_from_stage,
                   a.attempt_number, (SELECT id FROM applications successor WHERE successor.previous_application_id=a.id) AS reactivated_application_id,
                   (SELECT GROUP_CONCAT(wa.from_stage) FROM workflow_actions wa WHERE wa.hiring_process_id=hp.id AND wa.action='STAGE_BYPASSED') AS bypassed_stages
            FROM hiring_processes hp
            JOIN applications a ON hp.application_id = a.id
            JOIN applicants app ON a.applicant_id = app.id
            JOIN positions p ON a.position_id = p.id
            JOIN departments d ON p.department_id = d.id
            LEFT JOIN teaching_demos td ON td.hiring_process_id = hp.id
            WHERE hp.application_id = :app_id
            LIMIT 1
        ");
        $stmt->execute(['app_id' => $applicationId]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return $result ?: null;
    }

    public function getHiringProcessById(int $processId): ?array
    {
        $stmt = $this->db->prepare("
            SELECT hp.*, a.id AS application_id, a.applicant_id, a.position_id, a.status AS application_status,
                   app.first_name, app.middle_name, app.last_name, app.email, app.phone,
                   p.name AS position_name, d.id AS department_id, d.name AS department_name,
                   td.scheduled_at AS teaching_demo_scheduled_at, td.status AS teaching_demo_status,
                   (SELECT wa.action FROM workflow_actions wa WHERE wa.hiring_process_id = hp.id AND wa.action NOT IN ('WORKFLOW_OUTCOME_NOTICE_INTENT','HR_EXAM_SCHEDULE_CANCELLED') ORDER BY wa.created_at DESC, wa.id DESC LIMIT 1) AS latest_workflow_action,
                   (SELECT wa.from_stage FROM workflow_actions wa WHERE wa.hiring_process_id=hp.id AND wa.action IN ('HR_DIRECT_REJECTION','PROGRAM_HEAD_DIRECT_REJECTION','ACADEMIC_HEAD_DIRECT_REJECTION','SCHOOL_ADMIN_DIRECT_REJECTION','APPLICANT_MARKED_DORMANT') ORDER BY wa.id DESC LIMIT 1) AS closed_from_stage,
                   a.attempt_number, (SELECT id FROM applications successor WHERE successor.previous_application_id=a.id) AS reactivated_application_id,
                   (SELECT GROUP_CONCAT(wa.from_stage) FROM workflow_actions wa WHERE wa.hiring_process_id=hp.id AND wa.action='STAGE_BYPASSED') AS bypassed_stages
            FROM hiring_processes hp
            JOIN applications a ON hp.application_id = a.id
            JOIN applicants app ON a.applicant_id = app.id
            JOIN positions p ON a.position_id = p.id
            JOIN departments d ON p.department_id = d.id
            LEFT JOIN teaching_demos td ON td.hiring_process_id = hp.id
            WHERE hp.id = :id
            LIMIT 1
        ");
        $stmt->execute(['id' => $processId]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return $result ?: null;
    }

    public function getFilteredProcesses(?string $stage = null, ?int $departmentId = null, bool $summaryOnly = false): array
    {
        // Dashboard stage totals need only authoritative workflow/application rows.
        // A missing evaluation or history table must not break all stage counts.
        $detailColumns = $summaryOnly ? '' : ",
                   td.scheduled_at AS teaching_demo_scheduled_at,
                   td.status AS teaching_demo_status,
                   (SELECT wa.action FROM workflow_actions wa WHERE wa.hiring_process_id = hp.id AND wa.action NOT IN ('WORKFLOW_OUTCOME_NOTICE_INTENT','HR_EXAM_SCHEDULE_CANCELLED') ORDER BY wa.created_at DESC, wa.id DESC LIMIT 1) AS latest_workflow_action,
                   (SELECT wa.from_stage FROM workflow_actions wa WHERE wa.hiring_process_id=hp.id AND wa.action IN ('HR_DIRECT_REJECTION','PROGRAM_HEAD_DIRECT_REJECTION','ACADEMIC_HEAD_DIRECT_REJECTION','SCHOOL_ADMIN_DIRECT_REJECTION','APPLICANT_MARKED_DORMANT') ORDER BY wa.id DESC LIMIT 1) AS closed_from_stage,
                   (SELECT GROUP_CONCAT(wa.from_stage) FROM workflow_actions wa WHERE wa.hiring_process_id=hp.id AND wa.action='STAGE_BYPASSED') AS bypassed_stages";
        $demoJoin = $summaryOnly ? '' : ' LEFT JOIN teaching_demos td ON td.hiring_process_id = hp.id';
        $sql = "
            SELECT hp.*, a.applicant_id, app.first_name, app.last_name, p.name AS position_name, d.id AS department_id, d.name AS department_name,
                   a.status AS application_status, a.attempt_number,
                   (SELECT MAX(id) FROM applications successor WHERE successor.previous_application_id=a.id) AS reactivated_application_id
                   {$detailColumns}
            FROM hiring_processes hp
            JOIN applications a ON hp.application_id = a.id
            JOIN applicants app ON a.applicant_id = app.id
            JOIN positions p ON a.position_id = p.id
            JOIN departments d ON p.department_id = d.id
            {$demoJoin}
            WHERE NOT (hp.current_stage = 'dormant' AND EXISTS (
                SELECT 1 FROM applications successor WHERE successor.previous_application_id = a.id
            ))
        ";
        $params = [];

        if (!empty($stage)) {
            $sql .= " AND hp.current_stage = :stage";
            $params['stage'] = $stage;
        }

        if ($departmentId !== null) {
            $sql .= " AND d.id = :department_id";
            $params['department_id'] = $departmentId;
        }

        $sql .= " ORDER BY hp.started_at DESC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function updateStage(int $processId, string $newStage, bool $isCompleted = false): bool
    {
        $sql = "UPDATE hiring_processes SET current_stage = :new_stage";
        if ($isCompleted) {
            $sql .= ", completed_at = CURRENT_TIMESTAMP";
        }
        $sql .= " WHERE id = :id";

        $stmt = $this->db->prepare($sql);
        return $stmt->execute([
            'new_stage' => $newStage,
            'id' => $processId
        ]);
    }

    public function recordAction(int $processId, int $userId, string $action, ?string $fromStage, ?string $toStage, ?string $remarks): bool
    {
        $stmt = $this->db->prepare("
            INSERT INTO workflow_actions (hiring_process_id, performed_by, action, from_stage, to_stage, remarks)
            VALUES (:hiring_process_id, :performed_by, :action, :from_stage, :to_stage, :remarks)
        ");
        return $stmt->execute([
            'hiring_process_id' => $processId,
            'performed_by'      => $userId,
            'action'            => $action,
            'from_stage'        => $fromStage,
            'to_stage'          => $toStage,
            'remarks'           => $remarks
        ]);
    }

    public function getWorkflowHistory(int $processId): array
    {
        $stmt = $this->db->prepare("
            SELECT wa.*, COALESCE(wa.guest_evaluator_name,u.first_name) AS first_name, COALESCE(u.last_name,'') AS last_name, u.email
            FROM workflow_actions wa
            LEFT JOIN users u ON wa.performed_by = u.id
            WHERE wa.hiring_process_id = :process_id
            ORDER BY wa.created_at DESC
        ");
        $stmt->execute(['process_id' => $processId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function updateApplicationStatus(int $applicationId, string $status): bool
    {
        $stmt = $this->db->prepare("UPDATE applications SET status = :status WHERE id = :id");
        return $stmt->execute(['status' => $status, 'id' => $applicationId]);
    }
    public function getLatestAssessmentByApplicationId(int $applicationId): ?array
    {
        $stmt = $this->db->prepare("
            SELECT a.*, mv.version_name AS maq_version_name,
                   u.first_name AS assessor_first, u.last_name AS assessor_last
            FROM assessments a
            JOIN maq_versions mv ON a.maq_version_id = mv.id
            LEFT JOIN users u ON a.assessed_by = u.id
            WHERE a.application_id = :application_id
            ORDER BY a.created_at DESC
            LIMIT 1
        ");
        $stmt->execute(['application_id' => $applicationId]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return $result ?: null;
    }

    public function getDocumentSummaryByApplicantId(int $applicantId): array
    {
        $stmt = $this->db->prepare("
            SELECT
                COUNT(*) AS total_documents,
                SUM(CASE WHEN verification_status = 'verified' THEN 1 ELSE 0 END) AS verified_documents,
                SUM(CASE WHEN verification_status <> 'verified' THEN 1 ELSE 0 END) AS unverified_documents
            FROM documents
            WHERE applicant_id = :applicant_id AND archived_at IS NULL
        ");
        $stmt->execute(['applicant_id' => $applicantId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: [
            'total_documents' => 0,
            'verified_documents' => 0,
            'unverified_documents' => 0,
        ];
    }


}