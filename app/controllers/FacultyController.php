<?php
/**
 * Faculty Controller
 * Handles faculty roster viewing and active/inactive status management.
 */

require_once __DIR__ . '/../models/Faculty.php';
require_once __DIR__ . '/../models/Applicant.php';
require_once __DIR__ . '/../helpers/access.php';

class FacultyController {
    private $db;
    private $facultyModel;
    private $applicantModel;

    public function __construct($dbConnection) {
        $this->db = $dbConnection;
        $this->facultyModel = new Faculty($dbConnection);
        $this->applicantModel = new Applicant($dbConnection);
    }

    private function getActiveRole() {
        $role = $_SESSION['user_role'] 
            ?? $_SESSION['role'] 
            ?? $_SESSION['role_name'] 
            ?? $_SESSION['user']['role'] 
            ?? $_SESSION['user']['role_name'] 
            ?? $_SESSION['user']['user_role'] 
            ?? '';
        return strtoupper(is_string($role) ? $role : '');
    }

    private function authorize(array $allowedRoles): void {
        if (!in_array(accessRole(),array_map('normalizeRoleName',$allowedRoles),true)) {
            http_response_code(403); exit('Access denied.');
        }
    }

    public function index() {
        AuthMiddleware::check();

        $userRole = strtoupper(accessRole());
        // Department ownership is loaded from the departments table, not an unpopulated session value.

        $filters = [
            'search' => $_GET['search'] ?? '',
            'department_id' => $_GET['department_id'] ?? '',
            'status' => $_GET['status'] ?? ''
        ];

        $this->authorize(['HR', 'Program Head','Academic Head']);
        $facultyList = $this->facultyModel->getAll($filters);
        if ($userRole === 'PROGRAM HEAD') $facultyList = array_values(array_filter($facultyList, fn($f) => canViewFaculty($this->db,(int)$f['id'])));

        $stmt = $this->db->query("SELECT id, name FROM departments WHERE is_active = 1 ORDER BY name ASC");
        $departments = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($userRole === 'PROGRAM HEAD') {
            $ids=assignedDepartmentIds($this->db);
            $departments=array_values(array_filter($departments,fn($d)=>in_array((int)$d['id'],$ids,true)));
        }

        return [
            'facultyList' => $facultyList,
            'departments' => $departments,
            'filters'     => $filters
        ];
    }

    public function view($id) {
        AuthMiddleware::check();

        $faculty = $this->facultyModel->getById($id);
        if (!$faculty) {
            $_SESSION['flash_error'] = "Faculty record not found.";
            $basePath = str_replace($_SERVER['DOCUMENT_ROOT'], '', str_replace('\\', '/', dirname(__DIR__, 2)));
            header("Location: " . $basePath . "/modules/module2-profile/faculty.php");
            exit;
        }

        // Faculty profiles are readable by all recruitment decision-makers,
        // including the School Administrator. Editing stays HR-only.
        $this->authorize(['HR', 'Program Head', 'Academic Head', 'School Administrator']);
        requireRecordAccess(canViewFaculty($this->db, (int)$id));

        return ['faculty' => $faculty];
    }

    /**
     * Programmatically transitions an applicant to a faculty record.
     * Invoked upon official approval within Module 5 (Workflow Decision).
     */
    public function convertFromApplicant($applicantId, $positionId, $employmentDate = null) {
        return $this->facultyModel->createFromApplicant($applicantId, $positionId, $employmentDate);
    }

    public function updateStatus() {
        AuthMiddleware::check();
        $this->authorize(['HR']);

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $id = $_POST['id'] ?? null;
            $status = $_POST['status'] ?? 'active';

            if ($id) {
                $this->facultyModel->updateStatus($id, $status);
                $_SESSION['flash_success'] = "Faculty status updated.";
            }
            $basePath = str_replace($_SERVER['DOCUMENT_ROOT'], '', str_replace('\\', '/', dirname(__DIR__, 2)));
            header("Location: " . $basePath . "/modules/module2-profile/faculty-view.php?id=" . $id);
            exit;
        }
    }
}