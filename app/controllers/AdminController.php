<?php
// app/controllers/AdminController.php
require_once __DIR__ . '/../middleware/RoleMiddleware.php';
require_once __DIR__ . '/../models/Department.php';
require_once __DIR__ . '/../models/Position.php';
require_once __DIR__ . '/../models/MAQ.php';
require_once __DIR__ . '/../models/EvaluationCriteria.php';
require_once __DIR__ . '/../models/AuditLog.php';
require_once __DIR__ . '/../helpers/validation.php';

class AdminController {
    private AuditLog $auditLog;
    private Department $departmentModel;
    private Position $positionModel;
    private MAQ $maqModel;
    private EvaluationCriteria $evaluationModel;

    public function __construct() {
        RoleMiddleware::allow('Academic Head');
        $this->auditLog = new AuditLog();
        $this->departmentModel = new Department();
        $this->positionModel = new Position();
        $this->maqModel = new MAQ();
        $this->evaluationModel = new EvaluationCriteria();
    }

    // ==========================================
    // MODULE 8: SYSTEM ADMIN & CONTENT MANAGEMENT
    // ==========================================

    public function dashboard(): void {
        $departments = $this->departmentModel->getAll();
        $positions = $this->positionModel->getAll();
        $maqVersions = $this->maqModel->getAllVersions();
        $evalCriteria = $this->evaluationModel->getAll();
        $recentLogs = $this->auditLog->getRecent(8);

        require_once __DIR__ . '/../../modules/module8-admin/dashboard.php';
    }

    // --- DEPARTMENTS ---
    public function departmentList(): void {
        $departments = $this->departmentModel->getAll();
        require_once __DIR__ . '/../../modules/module8-admin/departments/department-list.php';
    }

    public function departmentCreate(): void {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $name = trim($_POST['name'] ?? '');
            $description = trim($_POST['description'] ?? '');
            $isActive = isset($_POST['is_active']) ? 1 : 0;
            $programHeadId = (int)($_POST['program_head_user_id'] ?? 0);

            if ($name === '') {
                $_SESSION['flash_error'] = 'Department name is required.';
            } else {
                $id = $this->departmentModel->create([
                    'name' => $name,
                    'description' => $description,
                    'program_head_user_id' => $programHeadId,
                    'is_active' => $isActive
                ]);
                if ($id) {
                    $this->auditLog->log($_SESSION['user']['id'], 'CREATE_DEPARTMENT', 'departments', (int)$id, "Created department: {$name}");
                    $_SESSION['flash_success'] = 'Department created successfully.';
                    header('Location: ' . BASE_URL . '/modules/module8-admin/departments/department-list.php');
                    exit;
                }
                $_SESSION['flash_error'] = 'Failed to create department. Name may already exist.';
            }
        }
        require_once __DIR__ . '/../../modules/module8-admin/departments/department-create.php';
    }

    public function departmentEdit(int $id): void {
        $department = $this->departmentModel->getById($id);
        if (!$department) {
            $_SESSION['flash_error'] = 'Department not found.';
            header('Location: ' . BASE_URL . '/modules/module8-admin/departments/department-list.php');
            exit;
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $name = trim($_POST['name'] ?? '');
            $description = trim($_POST['description'] ?? '');
            $isActive = isset($_POST['is_active']) ? 1 : 0;
            $programHeadId = (int)($_POST['program_head_user_id'] ?? 0);

            if ($name === '') {
                $_SESSION['flash_error'] = 'Department name is required.';
            } else {
                $updated = $this->departmentModel->update($id, [
                    'name' => $name,
                    'description' => $description,
                    'program_head_user_id' => $programHeadId,
                    'is_active' => $isActive
                ]);
                if ($updated) {
                    $this->auditLog->log($_SESSION['user']['id'], 'UPDATE_DEPARTMENT', 'departments', $id, "Updated department: {$name}");
                    $_SESSION['flash_success'] = 'Department updated successfully.';
                    header('Location: ' . BASE_URL . '/modules/module8-admin/departments/department-list.php');
                    exit;
                }
                $_SESSION['flash_error'] = 'Failed to update department.';
            }
        }
        require_once __DIR__ . '/../../modules/module8-admin/departments/department-edit.php';
    }

    // --- POSITIONS ---
    public function positionList(): void {
        $positions = $this->positionModel->getAll();
        require_once __DIR__ . '/../../modules/module8-admin/positions/position-list.php';
    }

    public function positionCreate(): void {
        $departments = $this->departmentModel->getAll();

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $departmentId = (int)($_POST['department_id'] ?? 0);
            $name = trim($_POST['name'] ?? '');
            $description = trim($_POST['description'] ?? '');
            $isActive = isset($_POST['is_active']) ? 1 : 0;

            if (empty($name) || $departmentId <= 0) {
                $_SESSION['flash_error'] = 'Department and Position Title are required.';
            } else {
                $id = $this->positionModel->create([
                    'department_id' => $departmentId,
                    'name' => $name,
                    'description' => $description,
                    'is_active' => $isActive
                ]);
                if ($id) {
                    $this->auditLog->log($_SESSION['user']['id'], 'CREATE_POSITION', 'positions', (int)$id, "Created position: {$name}");
                    $_SESSION['flash_success'] = 'Position created successfully.';
                    header('Location: ' . BASE_URL . '/modules/module8-admin/positions/position-list.php');
                    exit;
                }
                $_SESSION['flash_error'] = 'Failed to create position. Name may exist in the selected department.';
            }
        }
        require_once __DIR__ . '/../../modules/module8-admin/positions/position-create.php';
    }

    public function positionEdit(int $id): void {
        $position = $this->positionModel->getById($id);
        if (!$position) {
            $_SESSION['flash_error'] = 'Position not found.';
            header('Location: ' . BASE_URL . '/modules/module8-admin/positions/position-list.php');
            exit;
        }

        $departments = $this->departmentModel->getAll();

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $departmentId = (int)($_POST['department_id'] ?? 0);
            $name = trim($_POST['name'] ?? '');
            $description = trim($_POST['description'] ?? '');
            $isActive = isset($_POST['is_active']) ? 1 : 0;

            if (empty($name) || $departmentId <= 0) {
                $_SESSION['flash_error'] = 'Department and Position Title are required.';
            } else {
                $updated = $this->positionModel->update($id, [
                    'department_id' => $departmentId,
                    'name' => $name,
                    'description' => $description,
                    'is_active' => $isActive
                ]);
                if ($updated) {
                    $this->auditLog->log($_SESSION['user']['id'], 'UPDATE_POSITION', 'positions', $id, "Updated position: {$name}");
                    $_SESSION['flash_success'] = 'Position updated successfully.';
                    header('Location: ' . BASE_URL . '/modules/module8-admin/positions/position-list.php');
                    exit;
                }
                $_SESSION['flash_error'] = 'Failed to update position.';
            }
        }
        require_once __DIR__ . '/../../modules/module8-admin/positions/position-edit.php';
    }

    // --- MAQ MANAGEMENT ---
    public function maqList(): void {
        $versions = $this->maqModel->getAllVersions();
        require_once __DIR__ . '/../../modules/module8-admin/maq/maq-list.php';
    }

    public function maqCreate(): void {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $versionName = trim($_POST['version_name'] ?? '');
            $description = trim($_POST['description'] ?? '');
            $effectiveDate = trim($_POST['effective_date'] ?? '');

            if (empty($versionName)) {
                $_SESSION['flash_error'] = 'Version name is required.';
            } else {
                $id = $this->maqModel->createVersion([
                    'version_name' => $versionName,
                    'description' => $description,
                    'effective_date' => $effectiveDate
                ], $_SESSION['user']['id']);

                if ($id) {
                    $this->auditLog->log($_SESSION['user']['id'], 'CREATE_MAQ_VERSION', 'maq_versions', (int)$id, "Created MAQ version: {$versionName}");
                    $_SESSION['flash_success'] = 'MAQ version created. Add criteria below.';
                    header('Location: ' . BASE_URL . "/modules/module8-admin/maq/maq-criteria.php?version_id={$id}");
                    exit;
                }
                $_SESSION['flash_error'] = 'Failed to create MAQ version. Version name must be unique.';
            }
        }
        require_once __DIR__ . '/../../modules/module8-admin/maq/maq-create.php';
    }

    public function maqEdit(int $id): void {
        $version = $this->maqModel->getVersionById($id);
        if (!$version || $version['status'] !== 'draft') {
            $_SESSION['flash_error'] = 'Only draft MAQ versions can be edited.';
            header('Location: ' . BASE_URL . '/modules/module8-admin/maq/maq-list.php');
            exit;
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $versionName = trim($_POST['version_name'] ?? '');
            $description = trim($_POST['description'] ?? '');
            $effectiveDate = trim($_POST['effective_date'] ?? '');

            if (empty($versionName)) {
                $_SESSION['flash_error'] = 'Version name is required.';
            } else {
                $updated = $this->maqModel->updateVersion($id, [
                    'version_name' => $versionName,
                    'description' => $description,
                    'effective_date' => $effectiveDate
                ]);

                if ($updated) {
                    $this->auditLog->log($_SESSION['user']['id'], 'UPDATE_MAQ_VERSION', 'maq_versions', $id, "Updated MAQ version: {$versionName}");
                    $_SESSION['flash_success'] = 'MAQ version details updated.';
                    header('Location: ' . BASE_URL . '/modules/module8-admin/maq/maq-list.php');
                    exit;
                }
                $_SESSION['flash_error'] = 'Failed to update MAQ version.';
            }
        }
        require_once __DIR__ . '/../../modules/module8-admin/maq/maq-edit.php';
    }

    public function setMaqStatus(int $id, string $status): void {
        if (in_array($status, ['active', 'archived'], true)) {
            $success = $this->maqModel->setStatus($id, $status);
            if ($success) {
                $this->auditLog->log($_SESSION['user']['id'], 'CHANGE_MAQ_STATUS', 'maq_versions', $id, "Changed MAQ version status to {$status}");
                $_SESSION['flash_success'] = "MAQ status set to '{$status}'.";
            } else {
                $_SESSION['flash_error'] = 'Failed to update MAQ status.';
            }
        }
        header('Location: ' . BASE_URL . '/modules/module8-admin/maq/maq-list.php');
        exit;
    }

    public function maqCriteria(int $versionId): void {
        $version = $this->maqModel->getVersionById($versionId);
        if (!$version) {
            $_SESSION['flash_error'] = 'MAQ version not found.';
            header('Location: ' . BASE_URL . '/modules/module8-admin/maq/maq-list.php');
            exit;
        }

        $positions = $this->positionModel->getAll();
        $selectedPosition = isset($_GET['position_id']) ? (int)$_GET['position_id'] : null;

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_criterion'])) {
            if ($version['status'] !== 'draft') {
                $_SESSION['flash_error'] = 'Cannot modify criteria for active or archived MAQ versions.';
            } else {
                $this->maqModel->addCriterion([
                    'maq_version_id' => $versionId,
                    'position_id' => (int)$_POST['position_id'],
                    'category' => $_POST['category'],
                    'criterion' => trim($_POST['criterion']),
                    'description' => trim($_POST['description'] ?? ''),
                    'is_required' => isset($_POST['is_required']) ? 1 : 0
                ]);
                $this->auditLog->log($_SESSION['user']['id'], 'ADD_MAQ_CRITERION', 'maq_criteria', $versionId, "Added criterion for position #{$_POST['position_id']}");
                $_SESSION['flash_success'] = 'Criterion added.';
                header('Location: ' . BASE_URL . "/modules/module8-admin/maq/maq-criteria.php?version_id={$versionId}&position_id={$_POST['position_id']}");
                exit;
            }
        }

        if (isset($_GET['action']) && $_GET['action'] === 'delete_criterion' && isset($_GET['criterion_id'])) {
            if ($version['status'] === 'draft') {
                $criterionId = (int)$_GET['criterion_id'];
                $this->maqModel->deleteCriterion($criterionId);
                $this->auditLog->log($_SESSION['user']['id'], 'DELETE_MAQ_CRITERION', 'maq_criteria', $criterionId, "Deleted criterion ID {$criterionId}");
                $_SESSION['flash_success'] = 'Criterion removed.';
            }
            header('Location: ' . BASE_URL . "/modules/module8-admin/maq/maq-criteria.php?version_id={$versionId}" . ($selectedPosition ? "&position_id={$selectedPosition}" : ''));
            exit;
        }

        $criteria = $this->maqModel->getCriteriaByVersion($versionId, $selectedPosition);
        require_once __DIR__ . '/../../modules/module8-admin/maq/maq-criteria.php';
    }

    // --- EVALUATION CRITERIA (RUBRICS) ---
    public function rubricList(): void {
        $rubrics = $this->evaluationModel->getAll();
        require_once __DIR__ . '/../../modules/module8-admin/evaluation/rubric-list.php';
    }

    public function rubricCreate(): void {
        header('Location: '.BASE_URL.'/modules/module8-admin/evaluation/rubric-list.php?type=demo',true,303);exit;
    }
    public function rubricEdit(int $id): void {
        header('Location: '.BASE_URL.'/modules/module8-admin/evaluation/rubric-list.php?type=demo',true,303);exit;
    }
}
