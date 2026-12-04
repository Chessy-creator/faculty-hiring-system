<?php
/**
 * Read-only recruitment analytics. Dates are half-open [start, end) in the app timezone.
 * Submission counts use intake_drafts; registration cohorts use applications.
 */
final class RecruitmentAnalyticsService
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /** Scope Program Heads by the department's actual assigned user, not a client-supplied ID. */
    public function departments(string $role, int $userId): array
    {
        if ($role === 'program head') {
            $stmt = $this->db->prepare('SELECT id, name FROM departments WHERE program_head_user_id = :user_id ORDER BY name');
            $stmt->execute(['user_id' => $userId]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        return $this->db->query('SELECT id, name FROM departments ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
    }

    private function scope(string $alias, string $role, int $userId, ?int $departmentId, array &$params): string
    {
        $where = '';
        if ($role === 'program head') {
            $where .= " AND EXISTS (SELECT 1 FROM departments report_scope WHERE report_scope.id = {$alias}.department_id AND report_scope.program_head_user_id = :scope_user_id)";
            $params['scope_user_id'] = $userId;
        }
        if ($departmentId !== null) {
            $where .= " AND {$alias}.department_id = :filter_department_id";
            $params['filter_department_id'] = $departmentId;
        }
        return $where;
    }

    private function rows(string $sql, array $params): array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * A decision for a registration cohort is its current effective status.
     * A completed decision counts by completed_at, independently of registration date.
     */
    public function summarize(
        string $start, string $endExclusive, string $role, int $userId,
        ?int $departmentId, string $granularity
    ): array {
        $base = ['start_at' => $start, 'end_at' => $endExclusive];
        $appParams = $base;
        $appScope = $this->scope('p', $role, $userId, $departmentId, $appParams);
        // Web drafts begin before email confirmation. Only submitted web records
        // count as received, on the date submitted (not preparation date).
        $intakeParams = [
            'outlook_start' => $start, 'outlook_end' => $endExclusive,
            'web_start' => $start, 'web_end' => $endExclusive,
        ];
        $intakeDate = "CASE WHEN d.source = 'web' THEN w.submitted_at ELSE d.received_at END";
        $intakeRange = "((d.source = 'outlook' AND d.received_at >= :outlook_start AND d.received_at < :outlook_end)
            OR (d.source = 'web' AND w.status = 'submitted' AND w.submitted_at >= :web_start AND w.submitted_at < :web_end))";
        // A submission without a selected position is not attributed to any department.
        $intakeScope = $this->scope('p', $role, $userId, $departmentId, $intakeParams);
        $status = "CASE
            WHEN hp.current_stage = 'approved' THEN 'hired'
            WHEN hp.current_stage = 'denied' THEN 'rejected'
            WHEN hp.current_stage = 'pull' THEN 'pull'
            WHEN app.status IN ('hired', 'rejected', 'withdrawn', 'pull', 'dormant') THEN app.status
            ELSE 'active' END";

        $registration = $this->rows("SELECT
            COUNT(*) AS registered, COUNT(DISTINCT app.applicant_id) AS unique_applicants,
            COALESCE(SUM(CASE WHEN {$status} = 'hired' THEN 1 ELSE 0 END),0) AS hired,
            COALESCE(SUM(CASE WHEN {$status} = 'rejected' THEN 1 ELSE 0 END),0) AS rejected,
            COALESCE(SUM(CASE WHEN {$status} = 'pull' THEN 1 ELSE 0 END),0) AS reserved,
            COALESCE(SUM(CASE WHEN {$status} = 'withdrawn' THEN 1 ELSE 0 END),0) AS withdrawn,
            COALESCE(SUM(CASE WHEN {$status} = 'active' THEN 1 ELSE 0 END),0) AS active,
            AVG(CASE WHEN hp.completed_at IS NOT NULL AND {$status} IN ('hired','rejected','pull')
                AND TIMESTAMPDIFF(SECOND, hp.started_at, hp.completed_at) > 0
                THEN TIMESTAMPDIFF(SECOND, hp.started_at, hp.completed_at) / 3600.0 ELSE NULL END) AS average_hours
            FROM applications app
            INNER JOIN positions p ON p.id = app.position_id
            LEFT JOIN hiring_processes hp ON hp.application_id = app.id
            WHERE app.applied_at >= :start_at AND app.applied_at < :end_at {$appScope}", $appParams)[0];

        $received = $this->rows("SELECT COUNT(*) AS total,
            COALESCE(SUM(CASE WHEN d.source = 'outlook' THEN 1 ELSE 0 END),0) AS outlook,
            COALESCE(SUM(CASE WHEN d.source = 'web' THEN 1 ELSE 0 END),0) AS web,
            COALESCE(SUM(CASE WHEN d.status = 'Excluded' THEN 1 ELSE 0 END),0) AS excluded
            FROM intake_drafts d
            LEFT JOIN web_application_submissions w ON w.draft_id = d.id AND d.source = 'web'
            LEFT JOIN positions p ON p.id = d.position_id
            WHERE {$intakeRange} {$intakeScope}", $intakeParams)[0];

        // Decision counts are based on the actual completion timestamp, not the
        // registration cohort. Records without completed_at are not assigned an invented date.
        $decisions = $this->rows("SELECT
            COALESCE(SUM(CASE WHEN {$status} = 'hired' THEN 1 ELSE 0 END),0) AS hired,
            COALESCE(SUM(CASE WHEN {$status} = 'rejected' THEN 1 ELSE 0 END),0) AS rejected,
            COALESCE(SUM(CASE WHEN {$status} = 'pull' THEN 1 ELSE 0 END),0) AS reserved
            FROM applications app
            INNER JOIN positions p ON p.id = app.position_id
            INNER JOIN hiring_processes hp ON hp.application_id = app.id
            WHERE hp.completed_at >= :start_at AND hp.completed_at < :end_at
              AND hp.current_stage IN ('approved', 'denied', 'pull') {$appScope}", $appParams)[0];

        // The chart's bucket size is selected from a fixed whitelist to avoid SQL injection.
        $format = $granularity === 'daily' ? '%Y-%m-%d' : '%Y-%m';
        $regSeries = $this->rows("SELECT DATE_FORMAT(app.applied_at, '{$format}') AS bucket, COUNT(*) AS total
            FROM applications app INNER JOIN positions p ON p.id = app.position_id
            WHERE app.applied_at >= :start_at AND app.applied_at < :end_at {$appScope}
            GROUP BY bucket ORDER BY bucket", $appParams);
        $intakeSeries = $this->rows("SELECT DATE_FORMAT({$intakeDate}, '{$format}') AS bucket, COUNT(*) AS total
            FROM intake_drafts d
            LEFT JOIN web_application_submissions w ON w.draft_id = d.id AND d.source = 'web'
            LEFT JOIN positions p ON p.id = d.position_id
            WHERE {$intakeRange} {$intakeScope}
            GROUP BY bucket ORDER BY bucket", $intakeParams);

        $stageRows = $this->rows("SELECT COALESCE(hp.current_stage, 'not_started') AS stage, COUNT(*) AS total
            FROM applications app INNER JOIN positions p ON p.id = app.position_id
            LEFT JOIN hiring_processes hp ON hp.application_id = app.id
            WHERE app.applied_at >= :start_at AND app.applied_at < :end_at
              AND {$status} = 'active' {$appScope}
            GROUP BY stage ORDER BY total DESC, stage", $appParams);

        $departmentRows = $this->rows("SELECT p.department_id AS id,
            COUNT(*) AS registered,
            COALESCE(SUM(CASE WHEN {$status} = 'hired' THEN 1 ELSE 0 END),0) AS hired,
            COALESCE(SUM(CASE WHEN {$status} = 'rejected' THEN 1 ELSE 0 END),0) AS rejected,
            COALESCE(SUM(CASE WHEN {$status} = 'pull' THEN 1 ELSE 0 END),0) AS reserved,
            COALESCE(SUM(CASE WHEN {$status} = 'withdrawn' THEN 1 ELSE 0 END),0) AS withdrawn,
            COALESCE(SUM(CASE WHEN {$status} = 'active' THEN 1 ELSE 0 END),0) AS active
            FROM applications app INNER JOIN positions p ON p.id = app.position_id
            LEFT JOIN hiring_processes hp ON hp.application_id = app.id
            WHERE app.applied_at >= :start_at AND app.applied_at < :end_at {$appScope}
            GROUP BY p.department_id", $appParams);

        $byDepartment = [];
        foreach ($departmentRows as $row) {
            $byDepartment[(int)$row['id']] = $row;
        }
        $departments = [];
        foreach ($this->departments($role, $userId) as $department) {
            if ($departmentId !== null && (int)$department['id'] !== $departmentId) {
                continue;
            }
            $row = $byDepartment[(int)$department['id']] ?? [];
            $departments[] = [
                'name' => $department['name'],
                'registered' => (int)($row['registered'] ?? 0),
                'hired' => (int)($row['hired'] ?? 0),
                'rejected' => (int)($row['rejected'] ?? 0),
                'reserved' => (int)($row['reserved'] ?? 0),
                'withdrawn' => (int)($row['withdrawn'] ?? 0),
                'active' => (int)($row['active'] ?? 0),
            ];
        }

        // A position breakdown uses the same registration cohort and effective outcome
        // as the summary cards. Names come from the database, never from request input.
        $positionRows = $this->rows("SELECT d.name AS department, p.name AS position,
            COUNT(*) AS registered,
            COALESCE(SUM(CASE WHEN {$status} = 'hired' THEN 1 ELSE 0 END),0) AS hired,
            COALESCE(SUM(CASE WHEN {$status} = 'rejected' THEN 1 ELSE 0 END),0) AS rejected,
            COALESCE(SUM(CASE WHEN {$status} = 'pull' THEN 1 ELSE 0 END),0) AS reserved,
            COALESCE(SUM(CASE WHEN {$status} = 'withdrawn' THEN 1 ELSE 0 END),0) AS withdrawn,
            COALESCE(SUM(CASE WHEN {$status} = 'active' THEN 1 ELSE 0 END),0) AS active
            FROM applications app
            INNER JOIN positions p ON p.id = app.position_id
            INNER JOIN departments d ON d.id = p.department_id
            LEFT JOIN hiring_processes hp ON hp.application_id = app.id
            WHERE app.applied_at >= :start_at AND app.applied_at < :end_at {$appScope}
            GROUP BY d.id, d.name, p.id, p.name ORDER BY d.name, p.name", $appParams);
        $positions = [];
        foreach ($positionRows as $row) {
            $positions[] = [
                'department' => $row['department'], 'position' => $row['position'],
                'registered' => (int)$row['registered'], 'hired' => (int)$row['hired'],
                'rejected' => (int)$row['rejected'], 'reserved' => (int)$row['reserved'],
                'withdrawn' => (int)$row['withdrawn'], 'active' => (int)$row['active'],
            ];
        }

        // Duration is measured only when both timestamps exist and completed_at
        // is later than started_at. Zero-length seeded records are UNMEASURABLE,
        // not proof that recruitment took zero hours.
        $duration = 'TIMESTAMPDIFF(SECOND, hp.started_at, hp.completed_at)';
        $timingRow = $this->rows("SELECT COUNT(*) AS completed,
            COALESCE(SUM(CASE WHEN {$duration} > 0 THEN 1 ELSE 0 END),0) AS measurable,
            COALESCE(SUM(CASE WHEN {$duration} > 0 AND {$duration} <= 86400 THEN 1 ELSE 0 END),0) AS within_day,
            AVG(CASE WHEN {$duration} > 0 THEN {$duration} / 3600.0 ELSE NULL END) AS average_hours
            FROM hiring_processes hp
            INNER JOIN applications app ON app.id = hp.application_id
            INNER JOIN positions p ON p.id = app.position_id
            WHERE hp.completed_at >= :start_at AND hp.completed_at < :end_at
              AND hp.current_stage IN ('approved','denied','pull') {$appScope}", $appParams)[0];
        $timing = [
            'completed' => (int)$timingRow['completed'],
            'measurable' => (int)$timingRow['measurable'],
            'within_day' => (int)$timingRow['within_day'],
            'unmeasurable' => (int)$timingRow['completed'] - (int)$timingRow['measurable'],
            'average_hours' => $timingRow['average_hours'] === null ? null : round((float)$timingRow['average_hours'], 1),
        ];

        // These are ACTUAL recorded assessments, not inferred pass/fail outcomes
        // based on an application's current stage. Demo counts are per evaluator.
        $assessmentParams = $appParams;
        $stageActivity = [];
        $stageSources = [
            ['Faculty examination', "SELECT
                COALESCE(SUM(CASE WHEN he.result = 'passed' THEN 1 ELSE 0 END),0) AS positive,
                COALESCE(SUM(CASE WHEN he.result = 'failed' THEN 1 ELSE 0 END),0) AS negative,
                COUNT(*) AS recorded
                FROM hr_examinations he
                INNER JOIN hiring_processes hp ON hp.id = he.hiring_process_id
                INNER JOIN applications app ON app.id = hp.application_id
                INNER JOIN positions p ON p.id = app.position_id
                WHERE he.result IS NOT NULL AND app.applied_at >= :start_at AND app.applied_at < :end_at {$appScope}"],
            ['Teaching demonstration (evaluator forms)', "SELECT
                COALESCE(SUM(CASE WHEN e.recommendation = 'recommended' THEN 1 ELSE 0 END),0) AS positive,
                COALESCE(SUM(CASE WHEN e.recommendation = 'not_recommended' THEN 1 ELSE 0 END),0) AS negative,
                COUNT(*) AS recorded
                FROM evaluations e
                INNER JOIN teaching_demos td ON td.id = e.teaching_demo_id
                INNER JOIN hiring_processes hp ON hp.id = td.hiring_process_id
                INNER JOIN applications app ON app.id = hp.application_id
                INNER JOIN positions p ON p.id = app.position_id
                WHERE app.applied_at >= :start_at AND app.applied_at < :end_at {$appScope}"],
        ];
        foreach ($stageSources as $definition) {
            $row = $this->rows($definition[1], $assessmentParams)[0];
            $stageActivity[] = [
                'stage' => $definition[0], 'recorded' => (int)$row['recorded'],
                'positive' => (int)$row['positive'], 'negative' => (int)$row['negative'],
                'other' => (int)$row['recorded'] - (int)$row['positive'] - (int)$row['negative'],
            ];
        }
        foreach ([
            'program_head_initial_interview' => 'Program Head interview',
            'academic_head_interview' => 'Academic Head interview',
            'school_administration_interview' => 'School Administrator interview',
        ] as $stageKey => $stageLabel) {
            $ratingParams = $appParams;
            $ratingParams['rating_stage'] = $stageKey;
            $row = $this->rows("SELECT COUNT(*) AS recorded,
                COALESCE(SUM(CASE WHEN ir.recommendation IN ('approved','Recommended','Recommended for School Administration Interview','Recommended with Reservation','Highly Recommended') THEN 1 ELSE 0 END),0) AS positive,
                COALESCE(SUM(CASE WHEN ir.recommendation IN ('denied','Not Recommended') THEN 1 ELSE 0 END),0) AS negative
                FROM interview_ratings ir
                INNER JOIN hiring_processes hp ON hp.id = ir.hiring_process_id
                INNER JOIN applications app ON app.id = hp.application_id
                INNER JOIN positions p ON p.id = app.position_id
                WHERE ir.stage = :rating_stage AND app.applied_at >= :start_at AND app.applied_at < :end_at {$appScope}", $ratingParams)[0];
            $stageActivity[] = [
                'stage' => $stageLabel, 'recorded' => (int)$row['recorded'],
                'positive' => (int)$row['positive'], 'negative' => (int)$row['negative'],
                'other' => (int)$row['recorded'] - (int)$row['positive'] - (int)$row['negative'],
            ];
        }

        $index = [];
        foreach ($regSeries as $row) {
            $index[(string)$row['bucket']]['registered'] = (int)$row['total'];
        }
        foreach ($intakeSeries as $row) {
            $index[(string)$row['bucket']]['received'] = (int)$row['total'];
        }
        $cursor = new DateTimeImmutable(substr($start, 0, 10));
        $last = new DateTimeImmutable(substr($endExclusive, 0, 10));
        $step = $granularity === 'daily' ? '+1 day' : '+1 month';
        if ($granularity !== 'daily') {
            $cursor = $cursor->modify('first day of this month');
        }
        $trend = [];
        for ($i = 0; $cursor < $last && $i < 120; $i++, $cursor = $cursor->modify($step)) {
            $key = $cursor->format($granularity === 'daily' ? 'Y-m-d' : 'Y-m');
            $trend[] = [
                'key' => $key,
                'label' => $cursor->format($granularity === 'daily' ? 'M j' : 'M Y'),
                'received' => (int)($index[$key]['received'] ?? 0),
                'registered' => (int)($index[$key]['registered'] ?? 0),
            ];
        }

        return [
            'received' => array_map('intval', $received),
            'registration' => [
                'registered' => (int)$registration['registered'],
                'unique_applicants' => (int)$registration['unique_applicants'],
                'hired' => (int)$registration['hired'],
                'rejected' => (int)$registration['rejected'],
                'reserved' => (int)$registration['reserved'],
                'withdrawn' => (int)$registration['withdrawn'],
                'active' => (int)$registration['active'],
                'average_hours' => $registration['average_hours'] === null ? null : round((float)$registration['average_hours'], 1),
            ],
            'completed_decisions' => array_map('intval', $decisions),
            'trend' => $trend,
            'stages' => $stageRows,
            'departments' => $departments,
            'positions' => $positions,
            'timing' => $timing,
            'stage_activity' => $stageActivity,
        ];
    }
}
