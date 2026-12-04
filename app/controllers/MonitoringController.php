<?php
/**
 * Monitoring Controller
 * Module 6 - Faculty Qualification & Hiring Process Monitoring
 */
require_once __DIR__ . '/../models/Monitoring.php';
require_once __DIR__ . '/../helpers/auth.php';
require_once __DIR__ . '/../helpers/permissions.php';

class MonitoringController
{
    private Monitoring $monitoringModel;

    public function __construct($databaseConnection)
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $this->monitoringModel = new Monitoring($databaseConnection);
    }

    private function enforceAuthentication(): void
    {
        checkAuth();
    }

    private function enforceRoleAccess(array $allowedRoles): array
    {
        $this->enforceAuthentication();

        $user = getCurrentUser() ?? [];
        $role = normalizeRoleName($user['role_name'] ?? '');

        $normalized = array_map('normalizeRoleName', $allowedRoles);
        if (!in_array($role, $normalized, true)) {
            http_response_code(403);
            exit('Unauthorized access: Your role does not have permission for this monitoring resource.');
        }

        return $user;
    }

    public function getHiringMonitorData(): array
    {
        $user = $this->enforceRoleAccess([
            'HR',
            'Program Head',
            'Academic Head',
            'School Administrator'
        ]);

        $filters = [
            'department_id' => $_GET['department_id'] ?? '',
            'stage'         => $_GET['stage'] ?? '',
            'status'        => $_GET['status'] ?? '',
            'attention'     => ($_GET['attention'] ?? '') === 'action_required' ? 'action_required' : '',
            'search'        => trim($_GET['search'] ?? '')
        ];

        return [
            'processList' => $this->monitoringModel->getHiringProcessOverview(
                $filters,
                isset($user['department_id']) ? (int)$user['department_id'] : null,
                $user['role_name'] ?? ''
            ),
            'metrics' => $this->monitoringModel->getHiringMetrics(
                isset($user['department_id']) ? (int)$user['department_id'] : null,
                $user['role_name'] ?? ''
            ),
            'departments' => $this->monitoringModel->getMonitoringDepartments(
                isset($user['department_id']) ? (int)$user['department_id'] : null,
                $user['role_name'] ?? ''
            )
        ];
    }

    public function getQualificationMonitorData(): array
    {
        $user = $this->enforceRoleAccess([
            'HR',
            'Program Head',
            'Academic Head',
            'School Administrator'
        ]);

        $hiringProcessId = filter_input(INPUT_GET, 'hp_id', FILTER_VALIDATE_INT) ?: 0;
        $baseUrl = defined('BASE_URL') ? BASE_URL : '/faculty_hiring_system';

        if ($hiringProcessId <= 0) {
            header('Location: ' . $baseUrl . '/modules/module6-monitoring/hiring-monitor.php');
            exit;
        }

        $details = $this->monitoringModel->getHiringProcessDetails(
            $hiringProcessId,
            isset($user['department_id']) ? (int)$user['department_id'] : null,
            $user['role_name'] ?? ''
        );

        // Do not reveal whether an out-of-scope process exists.
        if (!$details) {
            http_response_code(404);
            exit('Hiring process record not found.');
        }

        return $details;
    }

    public function getFacultyMonitorData(): array
    {
        $user = $this->enforceRoleAccess([
            'HR',
            'Program Head',
            'Academic Head',
            'School Administrator'
        ]);

        $filters = [
            'department_id' => $_GET['department_id'] ?? '',
            'search'        => trim($_GET['search'] ?? '')
        ];

        return $this->monitoringModel->getFacultyMonitoringOverview(
            $filters,
            isset($user['department_id']) ? (int)$user['department_id'] : null,
            $user['role_name'] ?? ''
        );
    }

    /** Read-only faculty qualification profile, with the same role and department scope as the overview. */
    public function getFacultyQualificationProfile(): array
    {
        $user = $this->enforceRoleAccess([
            'HR',
            'Program Head',
            'Academic Head',
            'School Administrator'
        ]);

        // Old bookmarks still use qualification-updates.php; never accept its former write operation.
        if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
            header('Allow: GET, HEAD');
            http_response_code(405);
            exit('This faculty monitoring page is read-only.');
        }

        $facultyId = filter_input(INPUT_GET, 'faculty_id', FILTER_VALIDATE_INT) ?: 0;
        $departmentId = isset($user['department_id']) ? (int)$user['department_id'] : null;
        $role = $user['role_name'] ?? '';

        if ($facultyId > 0) {
            $details = $this->monitoringModel->getFacultyQualificationDetails($facultyId, $departmentId, $role);
            if (!$details) {
                http_response_code(404);
                exit('Faculty record not found.');
            }
            return $details;
        }

        return ['facultyList' => $this->monitoringModel->getFacultyMonitoringOverview([], $departmentId, $role)];
    }

}
