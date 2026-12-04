<?php
/**
 * ReportService.php
 * Module 7 - Reports & Decision Support.
 *
 * All report datasets are read-only and use the existing schema.
 */
class ReportService
{
    private PDO $db;

    private const REPORT_ROLES = [
        'HR',
        'Program Head',
        'Academic Head',
        'School Administrator'
    ];

    public function __construct($databaseConnection)
    {
        $this->db = $databaseConnection;
    }

    private function roleAllowed(string $roleName): bool
    {
        return in_array($roleName, self::REPORT_ROLES, true);
    }

    /** Every report, legacy export and rubric lookup must honor Program Head
     * assignment restrictions. Never trust a department_id from the URL. */
    private function applyRoleScope(
        string $roleName,
        ?int $userDepartmentId,
        string $deptColumnAlias = 'p.department_id',
        array &$params = [],
        bool $facultyOnly = false
    ): string {
        if (!$this->roleAllowed($roleName)) {
            return ' AND 1=0';
        }

        if ($roleName === 'Program Head') {
            $params[':user_department_id'] = (int)($_SESSION['user']['id'] ?? 0);
            return " AND EXISTS (SELECT 1 FROM departments scope_department WHERE scope_department.id = {$deptColumnAlias} AND scope_department.program_head_user_id = :user_department_id)";
        }

        return '';
    }

    public function getQualificationSummaryReport(
        array $filters,
        string $roleName,
        ?int $userDepartmentId = null
    ): array {
        $where = ['1=1'];
        $params = [];
        $where[] = '1=1 ' . $this->applyRoleScope($roleName, $userDepartmentId, 'p.department_id', $params);

        if (!empty($filters['department_id'])) {
            $where[] = 'p.department_id = :dept_id';
            $params[':dept_id'] = (int)$filters['department_id'];
        }

        if (!empty($filters['position_id'])) {
            $where[] = 'p.id = :pos_id';
            $params[':pos_id'] = (int)$filters['position_id'];
        }

        if (isset($filters['min_alignment']) && $filters['min_alignment'] !== '') {
            $where[] = 'COALESCE(ast.alignment_percentage, 0) >= :min_align';
            $params[':min_align'] = (float)$filters['min_alignment'];
        }

        // Prefer the concrete matched-requirement count for the report UI.
        // Keep the legacy percentage filter supported for existing saved/bookmarked URLs.
        if (isset($filters['min_matched']) && $filters['min_matched'] !== '') {
            $where[] = 'COALESCE(ast.matched_count, 0) >= :min_matched';
            $params[':min_matched'] = (int)$filters['min_matched'];
        }

        if (!empty($filters['category'])) {
            $where[] = 'q.category = :category';
            $params[':category'] = $filters['category'];
        }

        if (!empty($filters['search'])) {
            $where[] = '(a.first_name LIKE :search_first OR a.last_name LIKE :search_last OR q.title LIKE :search_title)';
            $searchTerm = '%' . $filters['search'] . '%';
            $params[':search_first'] = $searchTerm;
            $params[':search_last'] = $searchTerm;
            $params[':search_title'] = $searchTerm;
        }

        $sql = "
            SELECT
                a.id AS applicant_id,
                CONCAT(a.first_name, ' ', IFNULL(CONCAT(a.middle_name, ' '), ''), a.last_name) AS applicant_name,
                a.email,
                p.name AS position_name,
                d.name AS department_name,
                app.status AS application_status,
                ast.alignment_percentage,
                ast.matched_count,
                ast.required_count,
                mv.version_name AS maq_version,
                COUNT(DISTINCT q.id) AS total_qualifications,
                SUM(CASE WHEN q.is_verified = 1 THEN 1 ELSE 0 END) AS verified_qualifications
            FROM applicants a
            INNER JOIN applications app ON a.id = app.applicant_id
            INNER JOIN positions p ON app.position_id = p.id
            INNER JOIN departments d ON p.department_id = d.id
            LEFT JOIN qualifications q ON a.id = q.applicant_id
            LEFT JOIN assessments ast
                ON ast.id = (
                    SELECT MAX(ast2.id)
                    FROM assessments ast2
                    WHERE ast2.application_id = app.id
                )
            LEFT JOIN maq_versions mv ON ast.maq_version_id = mv.id
            WHERE " . implode(' AND ', $where) . "
            GROUP BY a.id, app.id, ast.id, mv.id
            ORDER BY COALESCE(ast.alignment_percentage, 0) DESC, a.last_name ASC, a.first_name ASC
        ";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getQualificationGapReport(
        array $filters,
        string $roleName,
        ?int $userDepartmentId = null
    ): array {
        $where = ["ar.status = 'missing'", 'mc.is_required = 1'];
        $params = [];
        $roleCondition = $this->applyRoleScope($roleName, $userDepartmentId, 'p.department_id', $params);
        $where[] = '1=1 ' . $roleCondition;

        if (!empty($filters['department_id'])) {
            $where[] = 'p.department_id = :dept_id';
            $params[':dept_id'] = (int)$filters['department_id'];
        }

        if (!empty($filters['position_id'])) {
            $where[] = 'p.id = :pos_id';
            $params[':pos_id'] = (int)$filters['position_id'];
        }

        if (!empty($filters['category'])) {
            if ($filters['category'] === 'subject') {
                $where[] = 's.id IS NOT NULL';
            } else {
                $where[] = 'mc.category = :category';
                $params[':category'] = $filters['category'];
            }
        }

        if (!empty($filters['search'])) {
            $where[] = '(a.first_name LIKE :search_first OR a.last_name LIKE :search_last OR mc.criterion LIKE :search_criterion)';
            $searchTerm = '%' . $filters['search'] . '%';
            $params[':search_first'] = $searchTerm;
            $params[':search_last'] = $searchTerm;
            $params[':search_criterion'] = $searchTerm;
        }

        $sql = "
            SELECT
                a.id AS applicant_id,
                CONCAT(a.first_name, ' ', a.last_name) AS applicant_name,
                p.name AS position_name,
                d.name AS department_name,
                CASE WHEN s.id IS NOT NULL THEN 'subject' ELSE mc.category END AS category,
                COALESCE(s.subject_name, mc.criterion) AS missing_criterion,
                COALESCE(s.subject_name, mc.description) AS criterion_description,
                ar.notes AS gap_notes,
                ast.alignment_percentage
            FROM assessment_results ar
            INNER JOIN assessments ast ON ar.assessment_id = ast.id
            INNER JOIN applications app ON ast.application_id = app.id
            INNER JOIN applicants a ON app.applicant_id = a.id
            INNER JOIN positions p ON app.position_id = p.id
            INNER JOIN departments d ON p.department_id = d.id
            INNER JOIN maq_criteria mc ON ar.maq_criterion_id = mc.id
            LEFT JOIN maq_subjects s
              ON s.maq_version_id = ast.maq_version_id
             AND s.position_id = app.position_id
             AND s.subject_name = mc.criterion
            WHERE " . implode(' AND ', $where) . "
              AND ast.id = (
                  SELECT MAX(ast2.id)
                  FROM assessments ast2
                  WHERE ast2.application_id = app.id
              )
            ORDER BY d.name ASC, p.name ASC, a.last_name ASC, a.first_name ASC
        ";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getEvaluationSummaryReport(
        array $filters,
        string $roleName,
        ?int $userDepartmentId = null
    ): array {
        $where = ['1=1'];
        $params = [];
        $where[] = '1=1 ' . $this->applyRoleScope($roleName, $userDepartmentId, 'p.department_id', $params);

        if (!empty($filters['department_id'])) {
            $where[] = 'p.department_id = :dept_id';
            $params[':dept_id'] = (int)$filters['department_id'];
        }

        if (!empty($filters['recommendation'])) {
            $where[] = 'e.recommendation = :rec';
            $params[':rec'] = $filters['recommendation'];
        }

        if (!empty($filters['date_from'])) {
            $where[] = 'td.scheduled_at >= :date_from';
            $params[':date_from'] = $filters['date_from'] . ' 00:00:00';
        }

        if (!empty($filters['date_to'])) {
            $where[] = 'td.scheduled_at <= :date_to';
            $params[':date_to'] = $filters['date_to'] . ' 23:59:59';
        }

        $sql = "
            SELECT
                td.id AS teaching_demo_id,
                CONCAT(a.first_name, ' ', a.last_name) AS applicant_name,
                p.name AS position_name,
                d.name AS department_name,
                td.scheduled_at,
                td.status AS demo_status,
                COALESCE(e.guest_evaluator_name,CONCAT(u.first_name, ' ', u.last_name)) AS evaluator_name,
                e.overall_score,
                e.recommendation,
                e.remarks AS evaluator_remarks,
                hp.current_stage
            FROM teaching_demos td
            INNER JOIN hiring_processes hp ON td.hiring_process_id = hp.id
            INNER JOIN applications app ON hp.application_id = app.id
            INNER JOIN applicants a ON app.applicant_id = a.id
            INNER JOIN positions p ON app.position_id = p.id
            INNER JOIN departments d ON p.department_id = d.id
            LEFT JOIN evaluations e ON e.id = (
                SELECT e2.id
                FROM evaluations e2
                WHERE e2.teaching_demo_id = td.id
                ORDER BY e2.created_at DESC, e2.id DESC
                LIMIT 1
            )
            LEFT JOIN users u ON e.evaluator_id = u.id
            WHERE " . implode(' AND ', $where) . "
            ORDER BY td.scheduled_at DESC, td.id DESC
        ";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getDetailedRubricReport(
        int $teachingDemoId,
        string $roleName,
        ?int $userDepartmentId = null
    ): array {
        $params = [':demo_id' => $teachingDemoId];
        $scope = $this->applyRoleScope($roleName, $userDepartmentId, 'p.department_id', $params);

        $sql = "
            SELECT
                ec.name AS criterion_name,
                ec.max_score,
                es.score,
                es.remarks
            FROM evaluation_scores es
            INNER JOIN evaluation_criteria ec ON es.criterion_id = ec.id
            INNER JOIN evaluations e ON es.evaluation_id = e.id
            INNER JOIN teaching_demos td ON e.teaching_demo_id = td.id
            INNER JOIN hiring_processes hp ON td.hiring_process_id = hp.id
            INNER JOIN applications app ON hp.application_id = app.id
            INNER JOIN positions p ON app.position_id = p.id
            WHERE td.id = :demo_id
              {$scope}
            ORDER BY ec.id ASC
        ";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getHiringMonitoringReport(
        array $filters,
        string $roleName,
        ?int $userDepartmentId = null
    ): array {
        $where = ['1=1'];
        $params = [];
        $where[] = '1=1 ' . $this->applyRoleScope($roleName, $userDepartmentId, 'p.department_id', $params);

        if (!empty($filters['stage'])) {
            $where[] = 'hp.current_stage = :stage';
            $params[':stage'] = $filters['stage'];
        }

        if (!empty($filters['status'])) {
            $where[] = "(
                CASE
                    WHEN hp.current_stage = 'approved' THEN 'hired'
                    WHEN hp.current_stage = 'denied' THEN 'rejected'
                    WHEN hp.current_stage = 'pull' THEN 'pull'
                    ELSE app.status
                END
            ) = :status";
            $params[':status'] = $filters['status'];
        }

        if (!empty($filters['department_id'])) {
            $where[] = 'p.department_id = :dept_id';
            $params[':dept_id'] = (int)$filters['department_id'];
        }

        if (!empty($filters['search'])) {
            $where[] = '(a.first_name LIKE :search_first OR a.last_name LIKE :search_last OR a.email LIKE :search_email)';
            $searchTerm = '%' . $filters['search'] . '%';
            $params[':search_first'] = $searchTerm;
            $params[':search_last'] = $searchTerm;
            $params[':search_email'] = $searchTerm;
        }

        $sql = "
            SELECT
                hp.id AS process_id,
                CONCAT(a.first_name, ' ', a.last_name) AS applicant_name,
                p.name AS position_name,
                d.name AS department_name,
                hp.current_stage,
                app.status AS application_status,
                CASE
                    WHEN hp.current_stage = 'approved' THEN 'hired'
                    WHEN hp.current_stage = 'denied' THEN 'rejected'
                    WHEN hp.current_stage = 'pull' THEN 'pull'
                    ELSE app.status
                END AS effective_status,
                hp.started_at,
                hp.completed_at,
                DATEDIFF(IFNULL(hp.completed_at, NOW()), hp.started_at) AS total_days_in_pipeline,
                (
                    SELECT COUNT(*)
                    FROM workflow_actions wa
                    WHERE wa.hiring_process_id = hp.id
                ) AS action_count,
                (
                    SELECT wa.created_at
                    FROM workflow_actions wa
                    WHERE wa.hiring_process_id = hp.id
                    ORDER BY wa.id DESC
                    LIMIT 1
                ) AS last_activity_date
            FROM hiring_processes hp
            INNER JOIN applications app ON hp.application_id = app.id
            INNER JOIN applicants a ON app.applicant_id = a.id
            INNER JOIN positions p ON app.position_id = p.id
            INNER JOIN departments d ON p.department_id = d.id
            WHERE " . implode(' AND ', $where) . "
            ORDER BY hp.started_at DESC, hp.id DESC
        ";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getWorkflowHistory(int $hiringProcessId, string $roleName = '', ?int $userDepartmentId = null): array
    {
        $params = [':hp_id' => $hiringProcessId];
        $scope = $this->applyRoleScope($roleName, $userDepartmentId, 'p.department_id', $params);

        $sql = "
            SELECT
                wa.action,
                wa.from_stage,
                wa.to_stage,
                wa.remarks,
                wa.created_at,
                COALESCE(wa.guest_evaluator_name,CONCAT(u.first_name, ' ', u.last_name)) AS performed_by_user,
                COALESCE(r.name,'Guest Evaluator') AS role_name
            FROM workflow_actions wa
            LEFT JOIN users u ON wa.performed_by = u.id
            LEFT JOIN roles r ON u.role_id = r.id
            INNER JOIN hiring_processes hp ON wa.hiring_process_id = hp.id
            INNER JOIN applications app ON hp.application_id = app.id
            INNER JOIN positions p ON app.position_id = p.id
            WHERE wa.hiring_process_id = :hp_id
              {$scope}
            ORDER BY wa.created_at ASC, wa.id ASC
        ";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getFacultyQualificationReport(
        array $filters,
        string $roleName,
        ?int $userDepartmentId = null
    ): array {
        $where = ["f.status = 'active'"];
        $params = [];
        $where[] = '1=1 ' . $this->applyRoleScope($roleName, $userDepartmentId, 'p.department_id', $params, true);

        if (!empty($filters['department_id'])) {
            $where[] = 'p.department_id = :dept_id';
            $params[':dept_id'] = (int)$filters['department_id'];
        }

        if (!empty($filters['search'])) {
            $where[] = '(a.first_name LIKE :search_first OR a.last_name LIKE :search_last OR a.email LIKE :search_email)';
            $searchTerm = '%' . $filters['search'] . '%';
            $params[':search_first'] = $searchTerm;
            $params[':search_last'] = $searchTerm;
            $params[':search_email'] = $searchTerm;
        }

        $sql = "
            SELECT
                f.id AS faculty_id,
                CONCAT(a.first_name, ' ', a.last_name) AS faculty_name,
                a.email,
                p.name AS position_name,
                d.name AS department_name,
                f.employment_date,
                COUNT(q.id) AS total_qualifications,
                SUM(CASE WHEN q.is_verified = 1 THEN 1 ELSE 0 END) AS verified_credentials,
                (
                    SELECT COUNT(*)
                    FROM qualification_updates qu
                    WHERE qu.faculty_id = f.id
                ) AS recent_updates_count
            FROM faculty f
            INNER JOIN applicants a ON f.applicant_id = a.id
            INNER JOIN positions p ON f.position_id = p.id
            INNER JOIN departments d ON p.department_id = d.id
            LEFT JOIN qualifications q ON a.id = q.applicant_id
            WHERE " . implode(' AND ', $where) . "
            GROUP BY f.id, a.id, p.id, d.id
            ORDER BY d.name ASC, a.last_name ASC, a.first_name ASC
        ";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getStatisticalSummaries(string $roleName, ?int $userDepartmentId = null, ?int $filterDepartmentId = null): array
    {
        $params = [];
        $deptScope = $this->applyRoleScope($roleName, $userDepartmentId, 'p.department_id', $params);
        if ($filterDepartmentId !== null) {
            $deptScope .= ' AND p.department_id = :filter_department_id';
            $params[':filter_department_id'] = $filterDepartmentId;
        }

        $sql1 = "
            SELECT COUNT(*)
            FROM applications app
            INNER JOIN positions p ON app.position_id = p.id
            WHERE 1=1 {$deptScope}
        ";
        $stmt = $this->db->prepare($sql1);
        $stmt->execute($params);
        $totalApplications = $stmt->fetchColumn();

        $params = [];
        $deptScope = $this->applyRoleScope($roleName, $userDepartmentId, 'p.department_id', $params);
        if ($filterDepartmentId !== null) {
            $deptScope .= ' AND p.department_id = :filter_department_id';
            $params[':filter_department_id'] = $filterDepartmentId;
        }
        $sql2 = "
            SELECT hp.current_stage, COUNT(*) AS count
            FROM hiring_processes hp
            INNER JOIN applications app ON hp.application_id = app.id
            INNER JOIN positions p ON app.position_id = p.id
            WHERE 1=1 {$deptScope}
              AND NOT (hp.current_stage = 'dormant' AND EXISTS (
                  SELECT 1 FROM applications successor WHERE successor.previous_application_id = app.id
              ))
            GROUP BY hp.current_stage
        ";
        $stmt = $this->db->prepare($sql2);
        $stmt->execute($params);
        $stageDist = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

        $params = [];
        $deptScope = $this->applyRoleScope($roleName, $userDepartmentId, 'p.department_id', $params);
        if ($filterDepartmentId !== null) {
            $deptScope .= ' AND p.department_id = :filter_department_id';
            $params[':filter_department_id'] = $filterDepartmentId;
        }
        $sql3 = "
            SELECT AVG(ast.alignment_percentage)
            FROM assessments ast
            INNER JOIN applications app ON ast.application_id = app.id
            INNER JOIN positions p ON app.position_id = p.id
            WHERE ast.id = (
                SELECT MAX(ast2.id)
                FROM assessments ast2
                WHERE ast2.application_id = app.id
            )
            {$deptScope}
        ";
        $stmt = $this->db->prepare($sql3);
        $stmt->execute($params);
        $avgAlignment = $stmt->fetchColumn() ?: 0.00;

        $params = [];
        $deptScope = $this->applyRoleScope($roleName, $userDepartmentId, 'p.department_id', $params);
        if ($filterDepartmentId !== null) {
            $deptScope .= ' AND p.department_id = :filter_department_id';
            $params[':filter_department_id'] = $filterDepartmentId;
        }
        $sql4 = "
            SELECT COUNT(*)
            FROM faculty f
            INNER JOIN positions p ON f.position_id = p.id
            WHERE f.status = 'active' {$deptScope}
        ";
        $stmt = $this->db->prepare($sql4);
        $stmt->execute($params);
        $activeFaculty = $stmt->fetchColumn();

        $params = [];
        $deptScope = $this->applyRoleScope($roleName, $userDepartmentId, 'p.department_id', $params);
        if ($filterDepartmentId !== null) {
            $deptScope .= ' AND p.department_id = :filter_department_id';
            $params[':filter_department_id'] = $filterDepartmentId;
        }
        $sql5 = "
            SELECT d.name, COUNT(app.id) AS app_count
            FROM departments d
            INNER JOIN positions p ON d.id = p.department_id
            LEFT JOIN applications app ON p.id = app.position_id
            WHERE 1=1 {$deptScope}
            GROUP BY d.id, d.name
            ORDER BY d.name ASC
        ";
        $stmt = $this->db->prepare($sql5);
        $stmt->execute($params);
        $deptBreakdown = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'total_applications' => (int)$totalApplications,
            'stage_distribution' => $stageDist,
            'avg_alignment' => round((float)$avgAlignment, 2),
            'active_faculty' => (int)$activeFaculty,
            'department_breakdown' => $deptBreakdown
        ];
    }

    /**
     * Decision-support summaries calculated from existing application,
     * workflow, position, and department records. No schema changes required.
     */
    public function getRecruitmentDecisionSupportReport(
        array $filters,
        string $roleName,
        ?int $userDepartmentId = null
    ): array {
        $buildScope = function (string $alias = 'p') use ($roleName, $userDepartmentId, $filters): array {
            $params = [];
            $scope = $this->applyRoleScope($roleName, $userDepartmentId, $alias . '.department_id', $params);
            if (!empty($filters['department_id'])) {
                $scope .= ' AND ' . $alias . '.department_id = :filter_department_id';
                $params[':filter_department_id'] = (int)$filters['department_id'];
            }
            return [$scope, $params];
        };

        // Use the workflow's terminal stage as the strongest outcome signal;
        // otherwise retain the application's stored status. PULL stays distinct.
        $effectiveStatus = "CASE
            WHEN hp.current_stage = 'approved' THEN 'hired'
            WHEN hp.current_stage = 'denied' THEN 'rejected'
            WHEN hp.current_stage = 'pull' THEN 'pull'
            WHEN app.status IN ('hired', 'rejected', 'withdrawn', 'pull', 'dormant') THEN app.status
            ELSE 'active'
        END";

        [$scope, $params] = $buildScope();
        $sql = "SELECT d.name AS department_name, p.name AS position_name,
                       COUNT(app.id) AS application_count,
                       SUM(CASE WHEN app.id IS NOT NULL AND {$effectiveStatus} = 'hired' THEN 1 ELSE 0 END) AS hired_count,
                       SUM(CASE WHEN app.id IS NOT NULL AND {$effectiveStatus} = 'rejected' THEN 1 ELSE 0 END) AS rejected_count,
                       SUM(CASE WHEN app.id IS NOT NULL AND {$effectiveStatus} = 'pull' THEN 1 ELSE 0 END) AS pull_count,
                       SUM(CASE WHEN app.id IS NOT NULL AND {$effectiveStatus} = 'active' THEN 1 ELSE 0 END) AS active_count
                FROM positions p
                INNER JOIN departments d ON d.id = p.department_id
                LEFT JOIN applications app ON app.position_id = p.id
                LEFT JOIN hiring_processes hp ON hp.application_id = app.id
                WHERE 1=1 {$scope}
                GROUP BY d.id, d.name, p.id, p.name
                HAVING COUNT(app.id) > 0
                ORDER BY d.name ASC, p.name ASC";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $positionBreakdown = $stmt->fetchAll(PDO::FETCH_ASSOC);

        [$scope, $params] = $buildScope();
        $sql = "SELECT d.name AS department_name,
                       COUNT(app.id) AS application_count,
                       SUM(CASE WHEN app.id IS NOT NULL AND {$effectiveStatus} = 'hired' THEN 1 ELSE 0 END) AS hired_count,
                       SUM(CASE WHEN app.id IS NOT NULL AND {$effectiveStatus} = 'rejected' THEN 1 ELSE 0 END) AS rejected_count,
                       SUM(CASE WHEN app.id IS NOT NULL AND {$effectiveStatus} = 'pull' THEN 1 ELSE 0 END) AS pull_count,
                       SUM(CASE WHEN app.id IS NOT NULL AND {$effectiveStatus} = 'active' THEN 1 ELSE 0 END) AS active_count,
                       SUM(CASE WHEN app.id IS NOT NULL AND app.employment_type = 'full_time' THEN 1 ELSE 0 END) AS full_time_count,
                       SUM(CASE WHEN app.id IS NOT NULL AND app.employment_type = 'part_time' THEN 1 ELSE 0 END) AS part_time_count,
                       SUM(CASE WHEN app.id IS NOT NULL AND app.employment_type IS NULL THEN 1 ELSE 0 END) AS employment_type_unrecorded
                FROM departments d
                INNER JOIN positions p ON p.department_id = d.id
                LEFT JOIN applications app ON app.position_id = p.id
                LEFT JOIN hiring_processes hp ON hp.application_id = app.id
                WHERE 1=1 {$scope}
                GROUP BY d.id, d.name
                ORDER BY d.name ASC";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $departmentBreakdown = $stmt->fetchAll(PDO::FETCH_ASSOC);

        [$scope, $params] = $buildScope();
        $sql = "SELECT COALESCE(app.employment_type, 'not_recorded') AS employment_type,
                       COUNT(app.id) AS application_count
                FROM applications app
                INNER JOIN positions p ON p.id = app.position_id
                LEFT JOIN hiring_processes hp ON hp.application_id = app.id
                WHERE 1=1 {$scope}
                GROUP BY COALESCE(app.employment_type, 'not_recorded')
                ORDER BY employment_type ASC";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $employmentBreakdown = $stmt->fetchAll(PDO::FETCH_ASSOC);

        [$scope, $params] = $buildScope();
        $sql = "SELECT COALESCE(hp.current_stage, 'no_process_record') AS current_stage,
                       COUNT(app.id) AS application_count
                FROM applications app
                INNER JOIN positions p ON p.id = app.position_id
                LEFT JOIN hiring_processes hp ON hp.application_id = app.id
                WHERE 1=1 {$scope}
                  AND NOT (COALESCE(hp.current_stage, '') = 'dormant' AND EXISTS (
                      SELECT 1 FROM applications successor WHERE successor.previous_application_id = app.id
                  ))
                GROUP BY COALESCE(hp.current_stage, 'no_process_record')
                ORDER BY current_stage ASC";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $stageDistribution = $stmt->fetchAll(PDO::FETCH_ASSOC);

        [$scope, $params] = $buildScope();
        $sql = "SELECT {$effectiveStatus} AS effective_status, COUNT(app.id) AS application_count
                FROM applications app
                INNER JOIN positions p ON p.id = app.position_id
                LEFT JOIN hiring_processes hp ON hp.application_id = app.id
                WHERE 1=1 {$scope}
                GROUP BY effective_status
                ORDER BY effective_status ASC";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $outcomeBreakdown = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'position_breakdown' => $positionBreakdown,
            'department_breakdown' => $departmentBreakdown,
            'employment_breakdown' => $employmentBreakdown,
            'stage_distribution' => $stageDistribution,
            'outcome_breakdown' => $outcomeBreakdown,
        ];
    }

    public function getDepartments(): array
    {
        return $this->db->query('SELECT id, name FROM departments WHERE is_active = 1 ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getPositions(): array
    {
        return $this->db->query("
            SELECT id, name, department_id
            FROM positions
            WHERE is_active = 1
            ORDER BY name ASC
        ")->fetchAll(PDO::FETCH_ASSOC);
    }
}
