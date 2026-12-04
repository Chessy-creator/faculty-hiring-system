<?php
/**
 * AssessmentController
 * 
 * Controller for managing Module 4 actions and routing.
 */

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../helpers/auth.php';
require_once __DIR__ . '/../helpers/csrf.php';
require_once __DIR__ . '/../middleware/RoleMiddleware.php';
require_once __DIR__ . '/../services/AssessmentService.php';

class AssessmentController {

    private PDO $db;
    private AssessmentService $assessmentService;

    public function __construct() {
        // Enforce Authentication
        if (!function_exists('is_authenticated') || !is_authenticated()) {
            header('Location: ' . BASE_URL . '/modules/module1-auth/login.php');
            exit;
        }

        $database = new Database();
        $this->db = $database->getConnection();
        $this->assessmentService = new AssessmentService($this->db);
    }

    /**
     * Action: Execute assessment and redirect to gap analysis
     */
    public function runAssessment(): void {
        RoleMiddleware::allow('HR');
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            verifyCsrfToken($_POST['_csrf'] ?? null);
            $applicationId = isset($_POST['application_id']) ? (int)$_POST['application_id'] : 0;
            $maqVersionId = !empty($_POST['maq_version_id']) ? (int)$_POST['maq_version_id'] : null;
            $userId = getCurrentUserId();
            if ($userId === null) { throw new RuntimeException('Authenticated assessor not found.'); }

            if ($applicationId > 0) {
                try {
                    $assessmentId = $this->assessmentService->runAndSaveAssessment($applicationId, $userId, $maqVersionId);
                    header("Location: " . BASE_URL . "/modules/module4-assessment/gap-analysis.php?id={$assessmentId}&success=1");
                    exit;
                } catch (Exception $e) {
                    header("Location: " . BASE_URL . "/modules/module4-assessment/qualification-match.php?application_id={$applicationId}&error=" . urlencode($e->getMessage()));
                    exit;
                }
            }
        }
    }
}

// Router execution when endpoint is called directly via form POST
if (basename($_SERVER['PHP_SELF']) === 'AssessmentController.php') {
    $controller = new AssessmentController();
    $action = $_GET['action'] ?? 'run';
    if ($action === 'run') {
        $controller->runAssessment();
    }
}