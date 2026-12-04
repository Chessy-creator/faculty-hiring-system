<?php
/**
 * Monitoring Model
 * Module 6 - Faculty Qualification & Hiring Process Monitoring
 *
 * Read-only monitoring queries and preserved historical qualification records.
 * Uses only fields/tables from the authoritative schema.
 */
class Monitoring
{
    private PDO $db;

    public function __construct($databaseConnection)
    {
        $this->db = $databaseConnection;
    }

    private function applyDepartmentScope(
        string $userRole,
        ?int $userDepartmentId,
        string $departmentColumn,
        array &$params,
        string $paramName = ':user_department_id',
        bool $facultyOnly = false
    ): string {
        // Hiring records/metrics are shared; only faculty monitoring is owned.
        if ($facultyOnly && strcasecmp($userRole, 'Program Head') === 0) {
            $params[$paramName] = (int)($_SESSION['user']['id'] ?? 0);
            return " AND EXISTS (SELECT 1 FROM departments scope_department WHERE scope_department.id = {$departmentColumn} AND scope_department.program_head_user_id = {$paramName})";
        }

        return '';
    }

    /**
     * Hiring-process overview. Effective status is derived from the authoritative
     * hiring stage for final states so approved/denied cannot display as active.
     */
    public function getHiringProcessOverview(
        array $filters = [],
        ?int $userDepartmentId = null,
        ?string $userRole = null
    ): array {
        $sql = "
            SELECT
                hp.id AS hiring_process_id,
                hp.application_id,
                hp.current_stage,
                hp.started_at,
                hp.completed_at,
                apl.status AS application_status,
                CASE
                    WHEN hp.current_stage = 'approved' THEN 'hired'
                    WHEN hp.current_stage = 'denied' THEN 'rejected'
                    WHEN hp.current_stage = 'pull' THEN 'pull'
                    ELSE apl.status
                END AS effective_status,
                app.id AS applicant_id,
                app.first_name,
                app.last_name,
                app.email,
                p.id AS position_id,
                p.name AS position_title,
                d.id AS department_id,
                d.name AS department_name,
                ast.alignment_percentage,
                ev.overall_score AS demo_score,
                td.status AS demo_status,
                td.scheduled_at AS demo_date,
                (SELECT wa.action FROM workflow_actions wa WHERE wa.hiring_process_id = hp.id AND wa.action NOT IN ('WORKFLOW_OUTCOME_NOTICE_INTENT','HR_EXAM_SCHEDULE_CANCELLED') ORDER BY wa.created_at DESC, wa.id DESC LIMIT 1) AS latest_workflow_action,
                (SELECT wa.created_at FROM workflow_actions wa WHERE wa.hiring_process_id = hp.id ORDER BY wa.created_at DESC, wa.id DESC LIMIT 1) AS latest_workflow_activity_at,
                COALESCE(
                    (SELECT wa.created_at FROM workflow_actions wa WHERE wa.hiring_process_id = hp.id
                      AND wa.to_stage = hp.current_stage
                      AND (wa.from_stage IS NULL OR wa.from_stage <> wa.to_stage)
                    ORDER BY wa.created_at DESC, wa.id DESC LIMIT 1),
                    hp.started_at
                ) AS stage_entered_at
            FROM hiring_processes hp
            INNER JOIN applications apl ON hp.application_id = apl.id
            INNER JOIN applicants app ON apl.applicant_id = app.id
            INNER JOIN positions p ON apl.position_id = p.id
            INNER JOIN departments d ON p.department_id = d.id
            LEFT JOIN assessments ast ON ast.application_id = apl.id
            LEFT JOIN teaching_demos td ON td.hiring_process_id = hp.id
            LEFT JOIN evaluations ev ON ev.teaching_demo_id = td.id
            WHERE NOT (hp.current_stage = 'dormant' AND EXISTS (
                SELECT 1 FROM applications successor WHERE successor.previous_application_id = apl.id
            ))
        ";

        $params = [];
        $sql .= $this->applyDepartmentScope(
            (string)$userRole,
            $userDepartmentId,
            'p.department_id',
            $params
        );

        if (!empty($filters['department_id'])) {
            $sql .= " AND p.department_id = :dept_id";
            $params[':dept_id'] = (int)$filters['department_id'];
        }

        if (($filters['attention'] ?? '') === 'action_required') {
            $sql .= " AND hp.current_stage NOT IN ('approved', 'denied', 'pull', 'dormant')
                      AND apl.status = 'active'
                      AND NOT (
                          hp.current_stage = 'teaching_demo'
                          AND EXISTS (
                              SELECT 1 FROM teaching_demos td_waiting
                              WHERE td_waiting.hiring_process_id = hp.id
                                AND td_waiting.status = 'scheduled'
                                AND td_waiting.scheduled_at IS NOT NULL
                                AND td_waiting.scheduled_at > :monitor_now
                          )
                      )";
            $params[':monitor_now'] = date('Y-m-d H:i:s');
        }

        if (!empty($filters['stage'])) {
            $sql .= " AND hp.current_stage = :stage";
            $params[':stage'] = $filters['stage'];
        }

        if (!empty($filters['status'])) {
            $sql .= " AND (
                CASE
                    WHEN hp.current_stage = 'approved' THEN 'hired'
                    WHEN hp.current_stage = 'denied' THEN 'rejected'
                    WHEN hp.current_stage = 'pull' THEN 'pull'
                    ELSE apl.status
                END
            ) = :status";
            $params[':status'] = $filters['status'];
        }

        if (!empty($filters['search'])) {
            $sql .= " AND (
                app.first_name LIKE :search_first
                OR app.last_name LIKE :search_last
                OR app.email LIKE :search_email
            )";
            $searchTerm = '%' . $filters['search'] . '%';
            $params[':search_first'] = $searchTerm;
            $params[':search_last'] = $searchTerm;
            $params[':search_email'] = $searchTerm;
        }

        $sql .= " ORDER BY hp.started_at DESC, hp.id DESC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Department options for the institution-wide hiring monitor. */
    public function getMonitoringDepartments(?int $userDepartmentId = null, ?string $userRole = null): array
    {
        $params = [];
        $sql = "SELECT d.id, d.name FROM departments d WHERE 1=1";
        $sql .= $this->applyDepartmentScope(
            (string)$userRole,
            $userDepartmentId,
            'd.id',
            $params
        );
        $sql .= " ORDER BY d.name ASC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Metrics reflect the actual enum stages in hiring_processes.
     * total_active counts non-final workflow stages only.
     */
    public function getHiringMetrics(
        ?int $userDepartmentId = null,
        ?string $userRole = null
    ): array {
        $params = [];
        $deptClause = $this->applyDepartmentScope(
            (string)$userRole,
            $userDepartmentId,
            'p.department_id',
            $params
        );

        $sql = "
            SELECT
                SUM(CASE WHEN hp.current_stage NOT IN ('approved', 'denied', 'pull', 'dormant')
                         AND apl.status = 'active' THEN 1 ELSE 0 END) AS total_active,
                SUM(CASE WHEN hp.current_stage = 'hr_processing' THEN 1 ELSE 0 END) AS count_hr,
                SUM(CASE WHEN hp.current_stage = 'program_head_initial_interview' THEN 1 ELSE 0 END) AS count_program_head,
                SUM(CASE WHEN hp.current_stage = 'teaching_demo' THEN 1 ELSE 0 END) AS count_demo,
                SUM(CASE WHEN hp.current_stage = 'academic_head_interview' THEN 1 ELSE 0 END) AS count_academic_head,
                SUM(CASE WHEN hp.current_stage = 'school_administration_interview' THEN 1 ELSE 0 END) AS count_admin_review,
                SUM(CASE WHEN hp.current_stage = 'approved' THEN 1 ELSE 0 END) AS count_hired,
                SUM(CASE WHEN hp.current_stage = 'denied' THEN 1 ELSE 0 END) AS count_denied,
                SUM(CASE WHEN hp.current_stage = 'pull' THEN 1 ELSE 0 END) AS count_pull
            FROM hiring_processes hp
            INNER JOIN applications apl ON hp.application_id = apl.id
            INNER JOIN positions p ON apl.position_id = p.id
            WHERE 1=1 {$deptClause}
        ";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    /** Detailed hiring process, using the same role visibility as the overview. */
    public function getHiringProcessDetails(
        int $hiringProcessId,
        ?int $userDepartmentId = null,
        ?string $userRole = null
    ): ?array {
        $params = [':hp_id' => $hiringProcessId];

        $sql = "
            SELECT
                hp.id AS hiring_process_id,
                hp.current_stage,
                hp.started_at AS process_started_at,
                hp.completed_at,
                apl.id AS application_id,
                apl.status AS application_status,
                CASE
                    WHEN hp.current_stage = 'approved' THEN 'hired'
                    WHEN hp.current_stage = 'denied' THEN 'rejected'
                    WHEN hp.current_stage = 'pull' THEN 'pull'
                    ELSE apl.status
                END AS effective_status,
                app.id AS applicant_id,
                app.first_name,
                app.last_name,
                app.email,
                app.phone,
                p.id AS position_id,
                p.name AS position_title,
                d.id AS department_id,
                d.name AS department_name,
                ast.id AS assessment_id,
                ast.alignment_percentage,
                ast.required_count AS total_required,
                ast.matched_count AS matched_required,
                ast.created_at AS assessment_date,
                td.id AS teaching_demo_id,
                td.scheduled_at AS demo_date,
                td.status AS demo_status,
                (SELECT wa.action FROM workflow_actions wa WHERE wa.hiring_process_id = hp.id AND wa.action NOT IN ('WORKFLOW_OUTCOME_NOTICE_INTENT','HR_EXAM_SCHEDULE_CANCELLED') ORDER BY wa.created_at DESC, wa.id DESC LIMIT 1) AS latest_workflow_action,
                ev.overall_score AS demo_score,
                ev.remarks AS demo_remarks
            FROM hiring_processes hp
            INNER JOIN applications apl ON hp.application_id = apl.id
            INNER JOIN applicants app ON apl.applicant_id = app.id
            INNER JOIN positions p ON apl.position_id = p.id
            INNER JOIN departments d ON p.department_id = d.id
            LEFT JOIN assessments ast ON ast.application_id = apl.id
            LEFT JOIN teaching_demos td ON td.hiring_process_id = hp.id
            LEFT JOIN evaluations ev ON ev.id = (
                SELECT e2.id
                FROM evaluations e2
                WHERE e2.teaching_demo_id = td.id
                ORDER BY e2.created_at DESC, e2.id DESC
                LIMIT 1
            )
            WHERE hp.id = :hp_id
        ";

        $sql .= $this->applyDepartmentScope(
            (string)$userRole,
            $userDepartmentId,
            'p.department_id',
            $params
        );
        $sql .= " LIMIT 1";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $details = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$details) {
            return null;
        }

        $actionStmt = $this->db->prepare("
            SELECT
                wa.id,
                wa.action,
                wa.from_stage,
                wa.to_stage,
                wa.remarks AS comments,
                wa.created_at,
                COALESCE(wa.guest_evaluator_name,CONCAT(u.first_name, ' ', u.last_name)) AS performed_by_user,
                COALESCE(r.name,'Guest Evaluator') AS user_role
            FROM workflow_actions wa
            LEFT JOIN users u ON wa.performed_by = u.id
            LEFT JOIN roles r ON u.role_id = r.id
            WHERE wa.hiring_process_id = :hp_id
            ORDER BY wa.created_at ASC, wa.id ASC
        ");
        $actionStmt->execute([':hp_id' => $hiringProcessId]);
        $details['history'] = $actionStmt->fetchAll(PDO::FETCH_ASSOC);

        return $details;
    }

    /**
     * Active faculty monitoring. The schema has no employee_id field, so the
     * query intentionally exposes only real faculty/applicant fields.
     */
    public function getFacultyMonitoringOverview(
        array $filters = [],
        ?int $userDepartmentId = null,
        ?string $userRole = null
    ): array {
        $params = [];

        $sql = "
            SELECT
                f.id AS faculty_id,
                f.applicant_id,
                f.employment_date AS hire_date,
                f.status AS faculty_status,
                app.first_name,
                app.last_name,
                app.email,
                p.name AS position_title,
                d.name AS department_name,
                d.id AS department_id,
                COUNT(DISTINCT CASE WHEN q.category = 'education' THEN q.id END) AS count_education,
                COUNT(DISTINCT CASE WHEN q.category IN ('certification', 'license') THEN q.id END) AS count_certifications,
                COUNT(DISTINCT CASE WHEN q.category = 'research' THEN q.id END) AS count_research,
                COUNT(DISTINCT CASE WHEN q.category = 'training' THEN q.id END) AS count_training
            FROM faculty f
            INNER JOIN applicants app ON f.applicant_id = app.id
            INNER JOIN positions p ON f.position_id = p.id
            INNER JOIN departments d ON p.department_id = d.id
            LEFT JOIN qualifications q ON q.applicant_id = f.applicant_id
            WHERE 1=1
        ";

        $sql .= $this->applyDepartmentScope(
            (string)$userRole,
            $userDepartmentId,
            'p.department_id',
            $params,
            ':user_department_id',
            true
        );

        if (!empty($filters['department_id'])) {
            $sql .= " AND p.department_id = :dept_id";
            $params[':dept_id'] = (int)$filters['department_id'];
        }

        if (!empty($filters['search'])) {
            $sql .= " AND (
                app.first_name LIKE :search_first
                OR app.last_name LIKE :search_last
                OR app.email LIKE :search_email
            )";
            $searchTerm = '%' . $filters['search'] . '%';
            $params[':search_first'] = $searchTerm;
            $params[':search_last'] = $searchTerm;
            $params[':search_email'] = $searchTerm;
        }

        $sql .= " GROUP BY f.id ORDER BY app.last_name ASC, app.first_name ASC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Faculty qualification details remain department-scoped. */
    public function getFacultyQualificationDetails(
        int $facultyId,
        ?int $userDepartmentId = null,
        ?string $userRole = null
    ): ?array {
        $params = [':faculty_id' => $facultyId];

        $sql = "
            SELECT
                f.id AS faculty_id,
                f.applicant_id,
                f.employment_date AS hire_date,
                f.status AS faculty_status,
                app.first_name,
                app.last_name,
                app.email,
                p.id AS position_id,
                p.name AS position_title,
                d.id AS department_id,
                d.name AS department_name
            FROM faculty f
            INNER JOIN applicants app ON f.applicant_id = app.id
            INNER JOIN positions p ON f.position_id = p.id
            INNER JOIN departments d ON p.department_id = d.id
            WHERE f.id = :faculty_id
        ";

        $sql .= $this->applyDepartmentScope(
            (string)$userRole,
            $userDepartmentId,
            'p.department_id',
            $params,
            ':user_department_id',
            true
        );
        $sql .= " LIMIT 1";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $faculty = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$faculty) {
            return null;
        }

        $qStmt = $this->db->prepare("
            SELECT id, category, title, description, institution,
                   date_obtained, expiry_date, is_verified
            FROM qualifications
            WHERE applicant_id = :applicant_id
            ORDER BY category ASC, date_obtained DESC, id DESC
        ");
        $qStmt->execute([':applicant_id' => $faculty['applicant_id']]);
        $faculty['qualifications'] = $qStmt->fetchAll(PDO::FETCH_ASSOC);

        $uStmt = $this->db->prepare("
            SELECT
                qu.id,
                qu.update_type,
                qu.remarks AS description,
                qu.created_at AS date_logged,
                q.category AS qualification_category,
                q.title AS qualification_title,
                q.institution AS qualification_institution,
                q.is_verified AS qualification_verified,
                CONCAT(u.first_name, ' ', u.last_name) AS logged_by_user
            FROM qualification_updates qu
            INNER JOIN qualifications q ON qu.qualification_id = q.id
            LEFT JOIN users u ON qu.recorded_by = u.id
            WHERE qu.faculty_id = :faculty_id
            ORDER BY qu.created_at DESC, qu.id DESC
        ");
        $uStmt->execute([':faculty_id' => $facultyId]);
        $faculty['updates'] = $uStmt->fetchAll(PDO::FETCH_ASSOC);

        return $faculty;
    }

}
