<?php

require_once __DIR__ . '/../models/Document.php';
require_once __DIR__ . '/../models/Qualification.php';
require_once __DIR__ . '/../models/Applicant.php';
require_once __DIR__ . '/../services/DocumentService.php';
require_once __DIR__ . '/../services/QualificationExtractionService.php';

class QualificationController {
    private PDO $db;
    private Document $documentModel;
    private Qualification $qualificationModel;
    private DocumentService $documentService;
    private QualificationExtractionService $extractionService;

    public function __construct(PDO $db) {
        $this->db = $db;
        $this->documentModel = new Document($db);
        $this->qualificationModel = new Qualification($db);
        $this->documentService = new DocumentService();
        $this->extractionService = new QualificationExtractionService($db);
    }

    public function index(): void {
        $filters = [
            'applicant_id'        => $_GET['applicant_id'] ?? null,
            'document_type'       => $_GET['document_type'] ?? null,
            'verification_status' => $_GET['verification_status'] ?? null,
        ];

        $documents = $this->documentModel->getAll($filters);
        
        $applicantModel = new Applicant($this->db);
        $applicants = $applicantModel->getAll();

        require __DIR__ . '/../../modules/module3-credentials/documents.php';
    }

    public function upload(): void {
        RoleMiddleware::allow('HR');
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            verifyCsrfToken($_POST['_csrf'] ?? null);
            try {
                $applicantId  = (int)($_POST['applicant_id'] ?? 0);
                $documentType = trim($_POST['document_type'] ?? '');
                $userId       = getCurrentUserId();
                if ($userId === null) { throw new RuntimeException('Authenticated user not found.'); }

                if (!$applicantId || empty($documentType) || empty($_FILES['document_file'])) {
                    throw new Exception("All required fields must be filled out.");
                }

                $fileData = $this->documentService->uploadFile($_FILES['document_file'], $applicantId);

                $documentId = $this->documentModel->create([
                    'applicant_id'       => $applicantId,
                    'document_type'      => $documentType,
                    'original_filename' => $fileData['original_filename'],
                    'stored_filename'   => $fileData['stored_filename'],
                    'file_path'         => $fileData['file_path'],
                    'mime_type'         => $fileData['mime_type'],
                    'file_size'         => $fileData['file_size'],
                    'extraction_status'  => 'not_processed',
                    'verification_status'=> 'unverified',
                    'uploaded_by'        => $userId
                ]);

                // Redirect to document view with success message
                header("Location: index.php?page=document-view&id={$documentId}&uploaded=1");
                exit;

            } catch (Exception $e) {
                $errorMessage = $e->getMessage();
                $applicantModel = new Applicant($this->db);
                $applicants = $applicantModel->getAll();
                require __DIR__ . '/../../modules/module3-credentials/document-upload.php';
                return;
            }
        }

        $applicantModel = new Applicant($this->db);
        $applicants = $applicantModel->getAll();
        require __DIR__ . '/../../modules/module3-credentials/document-upload.php';
    }

    public function view(): void {
        $id = (int)($_GET['id'] ?? 0);
        $document = $this->documentModel->findById($id);

        if (!$document) {
            header("Location: index.php?page=documents&error=not_found");
            exit;
        }

        $qualifications = $this->qualificationModel->findByApplicantId($document['applicant_id']);

        require __DIR__ . '/../../modules/module3-credentials/document-view.php';
    }

    public function triggerExtraction(): void {
        RoleMiddleware::allow('HR');
        $documentId = (int)($_POST['document_id'] ?? $_GET['id'] ?? 0);
        $doc = $this->documentModel->findById($documentId);

        if (!$doc) {
            header("Location: index.php?page=documents&error=not_found");
            exit;
        }

        try {
            $extractedData = $this->extractionService->processDocument($documentId);
            $_SESSION['extracted_qualifications'] = $extractedData;
            $_SESSION['extraction_doc_id'] = $documentId;

            header("Location: index.php?page=extraction-review&id={$documentId}");
            exit;
        } catch (Exception $e) {
            header("Location: index.php?page=document-view&id={$documentId}&error=" . urlencode($e->getMessage()));
            exit;
        }
    }

    public function reviewExtraction(): void {
        $documentId = (int)($_GET['id'] ?? 0);
        $document = $this->documentModel->findById($documentId);
        
        $extractedItems = $_SESSION['extracted_qualifications'] ?? [];

        require __DIR__ . '/../../modules/module3-credentials/extraction.php';
    }

    public function saveExtractedQualifications(): void {
        RoleMiddleware::allow('HR');
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            verifyCsrfToken($_POST['_csrf'] ?? null);
            $applicantId = (int)$_POST['applicant_id'];
            $items = $_POST['qualifications'] ?? [];

            foreach ($items as $item) {
                if (!empty($item['include']) && !empty($item['title'])) {
                    $this->qualificationModel->create([
                        'applicant_id'  => $applicantId,
                        'category'      => $item['category'],
                        'title'         => $item['title'],
                        'institution'   => $item['institution'] ?? null,
                        'description'   => $item['description'] ?? null,
                        'date_obtained' => $item['date_obtained'] ?? null,
                        'expiry_date'   => $item['expiry_date'] ?? null,
                        'is_verified'    => 0
                    ]);
                }
            }

            unset($_SESSION['extracted_qualifications'], $_SESSION['extraction_doc_id']);

            header("Location: index.php?page=document-view&id=" . (int)$_POST['document_id'] . "&saved=1");
            exit;
        }
    }

    public function updateVerificationStatus(): void {
        RoleMiddleware::allow('HR');
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            verifyCsrfToken($_POST['_csrf'] ?? null);
            $documentId = (int)$_POST['document_id'];
            $status     = $_POST['verification_status'];

            if (in_array($status, ['unverified', 'verified'], true)) {
                $this->documentModel->updateVerificationStatus($documentId, $status);
            }

            header("Location: index.php?page=document-view&id={$documentId}&updated=1");
            exit;
        }
    }

    public function addQualificationManual(): void {
        RoleMiddleware::allow('HR');
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            verifyCsrfToken($_POST['_csrf'] ?? null);
            $this->qualificationModel->create([
                'applicant_id'  => (int)$_POST['applicant_id'],
                'category'      => $_POST['category'],
                'title'         => trim($_POST['title']),
                'institution'   => trim($_POST['institution'] ?? ''),
                'description'   => trim($_POST['description'] ?? ''),
                'date_obtained' => $_POST['date_obtained'] ?: null,
                'expiry_date'   => $_POST['expiry_date'] ?: null,
                'is_verified'    => 0
            ]);

            header("Location: " . $_SERVER['HTTP_REFERER']);
            exit;
        }
    }
}