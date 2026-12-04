<?php

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../models/Workflow.php';
require_once __DIR__ . '/../models/TeachingDemo.php';
require_once __DIR__ . '/../services/WorkflowService.php';
require_once __DIR__ . '/../helpers/auth.php';

class WorkflowController
{
    private PDO $db;
    private Workflow $workflowModel;
    private TeachingDemo $demoModel;
    private WorkflowService $service;

    public function __construct()
    {
        $this->db =
            Database::getConnection();

        $this->workflowModel =
            new Workflow($this->db);

        $this->demoModel =
            new TeachingDemo($this->db);

        $this->service =
            new WorkflowService($this->db);
    }

    public function index(): void
    {
        checkAuth();

        $user =
            getCurrentUser() ?? [];

        $userRole =
            normalizeRoleName(
                $user['role_name'] ?? ''
            );

        $userDept =
            $user['department_id'] ?? null;

        $deptFilter =
            (
                $userRole === 'program head'
                &&
                $userDept !== null
            )
                ? (int)$userDept
                : null;

        $stageFilter =
            $_GET['stage'] ?? null;

        $query = $stageFilter !== null && $stageFilter !== ''
            ? '?stage=' . rawurlencode($stageFilter)
            : '';

        header(
            'Location: ' .
            BASE_URL .
            '/modules/module5-workflow/hiring-process.php' .
            $query
        );
        exit;
    }

    public function hrReview(): void
    {
        checkRole(['HR']);

        $processId =
            (int)($_GET['id'] ?? 0);

        $process =
            $this->workflowModel
                ->getHiringProcessById(
                    $processId
                );

        if (!$process) {
            $_SESSION['flash_error'] =
                'Hiring process record not found.';

            header(
                'Location: ' .
                BASE_URL .
                '/modules/module5-workflow/hiring-process.php'
            );
            exit;
        }

        $error = null;

        if (
            $_SERVER['REQUEST_METHOD'] ===
            'POST'
        ) {
            verifyCsrfToken($_POST['_csrf_token'] ?? null);
            $result =
                $this->service->endorseFromHR(
                    $processId,
                    getCurrentUserId() ?? 0,
                    trim(
                        $_POST['remarks'] ?? ''
                    ),
                    trim($_POST['exam_result'] ?? 'passed'),
                    ''
                );

            if ($result['success']) {
                header(
                    'Location: ' .
                    BASE_URL .
                    '/modules/module5-workflow/hiring-process.php?msg=HREndorsed'
                );
                exit;
            }

            $error =
                $result['message'];
        }

        $history =
            $this->workflowModel
                ->getWorkflowHistory(
                    $processId
                );

        require __DIR__ .
            '/../../modules/module5-workflow/hr-review.php';
    }

    /** Legacy controller entry point: use the shared Teaching Demo workflow. */
    public function programHeadReview(): void
    {
        checkRole(['Program Head']);
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
            header('Allow: GET');
            http_response_code(405);
            exit('Initial Program Head scheduling has been retired.');
        }
        $processId = (int)($_GET['id'] ?? 0);
        $target = $processId > 0
            ? '/modules/module5-workflow/teaching-demo-evaluation.php?id=' . $processId
            : '/modules/module5-workflow/hiring-process.php';
        header('Location: ' . BASE_URL . $target, true, 302);
        exit;
    }

    public function programHeadInitialInterview(): void
    {
        checkRole(['Program Head']);
        // Delegate to the canonical page, which handles CSRF, assignments and evaluation once.
        require __DIR__.'/../../modules/module5-workflow/program-head-interview.php';
    }

    public function teachingDemoEvaluation(): void
    {
        checkRole(['Program Head']);

        $processId =
            (int)($_GET['id'] ?? 0);

        $process =
            $this->workflowModel
                ->getHiringProcessById(
                    $processId
                );

        if (!$process) {
            $_SESSION['flash_error'] =
                'Hiring process record not found.';

            header(
                'Location: ' .
                BASE_URL .
                '/modules/module5-workflow/hiring-process.php'
            );
            exit;
        }

        $error = null;

        if (
            $_SERVER['REQUEST_METHOD'] ===
            'POST'
        ) {
            verifyCsrfToken($_POST['_csrf_token'] ?? null);
            $result =
                $this->service
                    ->submitTeachingDemoEvaluation(
                        $processId,
                        getCurrentUserId() ?? 0,
                        $_POST['scores'] ?? [],
                        trim(
                            $_POST['recommendation']
                                ?? 'pending'
                        ),
                        trim(
                            $_POST['remarks'] ?? ''
                        ),
                        ''
                    );

            if ($result['success']) {
                header(
                    'Location: ' .
                    BASE_URL .
                    '/modules/module5-workflow/hiring-process.php?msg=Evaluated'
                );
                exit;
            }

            $error =
                $result['message'];
        }

        $criteria =
            $this->demoModel
                ->getActiveCriteria();

        $demo =
            $this->demoModel
                ->getByProcessId(
                    $processId
                );

        $history =
            $this->workflowModel
                ->getWorkflowHistory(
                    $processId
                );

        require __DIR__ .
            '/../../modules/module5-workflow/teaching-demo-evaluation.php';
    }

    public function academicHeadReview(): void
    {
        checkRole(['Academic Head']);
        $processId=(int)($_GET['id']??0);
        $process=$this->workflowModel->getHiringProcessById($processId);
        if (!$process) { $_SESSION['flash_error']='Hiring process record not found.'; header('Location: '.BASE_URL.'/modules/module5-workflow/hiring-process.php'); exit; }
        $error=null;
        if ($_SERVER['REQUEST_METHOD']==='POST') {
            verifyCsrfToken($_POST['_csrf_token']??null);
            $result=$this->service->submitAcademicHeadInterview($processId,getCurrentUserId()??0,trim($_POST['recommendation']??''),trim($_POST['remarks']??''),'');
            if ($result['success']) { header('Location: '.BASE_URL.'/modules/module5-workflow/hiring-process.php?msg=AcademicInterview'); exit; }
            $error=$result['message'];
        }
        $assessment=$this->workflowModel->getLatestAssessmentByApplicationId((int)$process['application_id']);
        $history=$this->workflowModel->getWorkflowHistory($processId);
        require __DIR__.'/../../modules/module5-workflow/academic-head-review.php';
    }

    public function adminReview(): void
    {
        checkRole(['School Administrator']);

        $processId = (int)($_GET['id'] ?? 0);
        $process = $this->workflowModel->getHiringProcessById($processId);

        if (!$process) {
            $_SESSION['flash_error'] = 'Hiring process record not found.';
            header('Location: ' . BASE_URL . '/modules/module5-workflow/hiring-process.php');
            exit;
        }

        $error = null;

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            require_once __DIR__ . '/../helpers/csrf.php';
            verifyCsrfToken($_POST['_csrf_token'] ?? null);

            $result = $this->service->submitAdminFinalDecision(
                $processId,
                getCurrentUserId() ?? 0,
                trim($_POST['decision'] ?? ''),
                trim($_POST['remarks'] ?? ''),
                ''
            );

            if ($result['success']) {
                $decision = trim($_POST['decision'] ?? '');
                $_SESSION['flash_success'] = $decision === 'approved'
                    ? 'Applicant approved and converted to faculty.'
                    : ($decision === 'pull' ? 'Applicant placed on PULL/reserved status.' : 'Applicant denied.');
                header('Location: ' . BASE_URL . '/modules/module5-workflow/hiring-process.php');
                exit;
            }

            $error = $result['message'];
        }

        $history = $this->workflowModel->getWorkflowHistory($processId);
        require __DIR__ . '/../../modules/module5-workflow/admin-review.php';
    }

}