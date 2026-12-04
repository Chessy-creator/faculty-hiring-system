<?php
/**
 * ReportController.php
 * Module 7 controller and the JSON endpoint used by the rubric modal.
 */
require_once __DIR__ . '/../services/ReportService.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../helpers/auth.php';

class ReportController
{
    private ReportService $reportService;
    private array $currentUser;

    private const REPORT_ROLES = [
        'HR',
        'Program Head',
        'Academic Head',
        'School Administrator'
    ];

    public function __construct($dbConnection, $currentUserSession = null)
    {
        $this->reportService = new ReportService($dbConnection);
        $this->currentUser = $currentUserSession ?: ($_SESSION['user'] ?? []);
    }

    private function enforceReportAccess(): void
    {
        checkAuth();

        $role = normalizeRoleName($this->currentUser['role_name'] ?? '');
        $allowed = array_map('normalizeRoleName', self::REPORT_ROLES);

        if (!in_array($role, $allowed, true)) {
            http_response_code(403);
            exit('Unauthorized access: Your role does not have permission for this report.');
        }
    }

    private function userDepartmentId(): ?int
    {
        return isset($this->currentUser['department_id'])
            ? (int)$this->currentUser['department_id']
            : null;
    }

    public function renderQualificationReports(): void
    {
        $this->enforceReportAccess();

        $filters = [
            'department_id' => $_GET['department_id'] ?? '',
            'position_id'   => $_GET['position_id'] ?? '',
            'min_alignment' => $_GET['min_alignment'] ?? '',
            'category'      => $_GET['category'] ?? '',
            'search'        => trim($_GET['search'] ?? '')
        ];

        $reportData = $this->reportService->getQualificationSummaryReport(
            $filters,
            $this->currentUser['role_name'],
            $this->userDepartmentId()
        );
        $gapData = $this->reportService->getQualificationGapReport(
            $filters,
            $this->currentUser['role_name'],
            $this->userDepartmentId()
        );
        $departments = $this->reportService->getDepartments();

        if (($_GET['export'] ?? '') === 'csv') {
            $this->exportToCsv('Qualification_Summary_Report.csv', $reportData);
        }

        require_once __DIR__ . '/../../modules/module7-reports/qualification-reports.php';
    }

    public function renderEvaluationReports(): void
    {
        $this->enforceReportAccess();

        $filters = [
            'department_id'  => $_GET['department_id'] ?? '',
            'recommendation' => $_GET['recommendation'] ?? '',
            'date_from'      => $_GET['date_from'] ?? '',
            'date_to'        => $_GET['date_to'] ?? ''
        ];

        $evaluations = $this->reportService->getEvaluationSummaryReport(
            $filters,
            $this->currentUser['role_name'],
            $this->userDepartmentId()
        );
        $departments = $this->reportService->getDepartments();

        if (($_GET['export'] ?? '') === 'csv') {
            $this->exportToCsv('Evaluation_And_Endorsement_Report.csv', $evaluations);
        }

        require_once __DIR__ . '/../../modules/module7-reports/evaluation-reports.php';
    }

    public function renderMonitoringReports(): void
    {
        $this->enforceReportAccess();

        $filters = [
            'stage'         => $_GET['stage'] ?? '',
            'status'        => $_GET['status'] ?? '',
            'department_id' => $_GET['department_id'] ?? '',
            'search'        => trim($_GET['search'] ?? '')
        ];

        $processes = $this->reportService->getHiringMonitoringReport(
            $filters,
            $this->currentUser['role_name'],
            $this->userDepartmentId()
        );
        $departments = $this->reportService->getDepartments();

        if (($_GET['export'] ?? '') === 'csv') {
            $this->exportToCsv('Hiring_Process_Monitoring_Report.csv', $processes);
        }

        require_once __DIR__ . '/../../modules/module7-reports/monitoring-reports.php';
    }

    public function renderStatisticalReports(): void
    {
        $this->enforceReportAccess();

        if (!in_array(
            normalizeRoleName($this->currentUser['role_name'] ?? ''),
            ['academic head', 'school administrator'],
            true
        )) {
            http_response_code(403);
            exit('Unauthorized access: Statistical & Executive Reports are restricted to Academic Head and School Administrator.');
        }

        $filters = [
            'department_id' => $_GET['department_id'] ?? ''
        ];

        $stats = $this->reportService->getStatisticalSummaries(
            $this->currentUser['role_name'],
            $this->userDepartmentId()
        );
        $facultyData = $this->reportService->getFacultyQualificationReport(
            $filters,
            $this->currentUser['role_name'],
            $this->userDepartmentId()
        );
        $departments = $this->reportService->getDepartments();

        if (($_GET['export'] ?? '') === 'csv') {
            $this->exportToCsv('Faculty_Qualification_Report.csv', $facultyData);
        }

        require_once __DIR__ . '/../../modules/module7-reports/statistical-reports.php';
    }

    public function rubricDetails(int $teachingDemoId): void
    {
        $this->enforceReportAccess();

        if ($teachingDemoId <= 0) {
            http_response_code(400);
            echo json_encode(['error' => 'Invalid teaching demonstration.']);
            return;
        }

        $data = $this->reportService->getDetailedRubricReport(
            $teachingDemoId,
            $this->currentUser['role_name'],
            $this->userDepartmentId()
        );

        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
    }

    private function exportToCsv(string $filename, array $data): void
    {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . basename($filename) . '"');
        header('X-Content-Type-Options: nosniff');

        $output = fopen('php://output', 'w');

        if (!empty($data)) {
            fputcsv($output, array_keys($data[0]));
            foreach ($data as $row) {
                fputcsv($output, $row);
            }
        } else {
            fputcsv($output, ['No data available for export']);
        }

        fclose($output);
        exit;
    }
}

/*
 * Direct JSON endpoint used by public/assets/js/module7.js.
 * It is intentionally kept in this existing controller rather than adding a
 * new route/table.
 */
if (PHP_SAPI !== 'cli' && basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    require_once __DIR__ . '/../config/app.php';

    $action = $_GET['action'] ?? '';
    if ($action === 'rubric_details') {
        $controller = new ReportController(
            Database::getConnection(),
            $_SESSION['user'] ?? null
        );
        $controller->rubricDetails(
            filter_input(INPUT_GET, 'demo_id', FILTER_VALIDATE_INT) ?: 0
        );
        exit;
    }

    http_response_code(404);
    echo 'Report endpoint not found.';
}
