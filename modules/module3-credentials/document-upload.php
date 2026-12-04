<?php
require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers/auth.php';
require_once __DIR__ . '/../../app/helpers/csrf.php';
require_once __DIR__ . '/../../app/helpers/document-purpose.php';
require_once __DIR__ . '/../../app/helpers/form-options.php';
require_once __DIR__ . '/../../app/middleware/RoleMiddleware.php';

RoleMiddleware::allow('HR');
require_once __DIR__ . '/../../app/models/Applicant.php';
require_once __DIR__ . '/../../app/models/Document.php';
require_once __DIR__ . '/../../app/services/DocumentService.php';
require_once __DIR__ . '/../../app/services/QualificationExtractionService.php';
require_once __DIR__ . '/../../app/models/AuditLog.php';

if (!isAuthenticated()) {
    header('Location: ' . BASE_URL . '/modules/module1-auth/login.php');
    exit;
}

$db = Database::getConnection();
$applicantModel = new Applicant($db);
$documentModel = new Document($db);
$auditModel = new AuditLog();

$uploadApplicantId = (int)($_GET['applicant_id'] ?? 0);
$uploadApplicant = $uploadApplicantId > 0 ? $applicantModel->getById($uploadApplicantId) : null;
if (!$uploadApplicant) {
    header('Location: ' . BASE_URL . '/modules/module3-credentials/documents.php');
    exit;
}

$errorMessage = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $applicantId  = (int)($_POST['applicant_id'] ?? 0);
        $documentType = trim($_POST['document_type'] ?? '');
        $autoExtract  = !empty($_POST['auto_extract']);
        $userId       = getCurrentUserId();
        verifyCsrfToken($_POST['_csrf'] ?? null);
        if ($userId === null) { throw new RuntimeException('Authenticated user not found.'); }

        if ($applicantId !== $uploadApplicantId) {
            throw new RuntimeException('The upload applicant does not match the opened repository.');
        }
        if (!$applicantId || empty($documentType) || empty($_FILES['document_file']['name'])) {
            throw new Exception("Please select an applicant, document type, and a valid file.");
        }
        if (!in_array($documentType,array_keys(fhsDocumentChoices()),true)) throw new RuntimeException('Select a valid document category.');
        if (isHRExaminationEvidenceType($documentType)) {
            throw new RuntimeException('Examination evidence must be attached through the HR examination workflow.');
        }

        $documentService = new DocumentService();
        $fileData = $documentService->uploadFile($_FILES['document_file'], $applicantId);

        $documentId = $documentModel->create([
            'applicant_id'        => $applicantId,
            'document_type'       => $documentType,
            'original_filename'  => $fileData['original_filename'],
            'stored_filename'    => $fileData['stored_filename'],
            'file_path'          => $fileData['file_path'],
            'mime_type'          => $fileData['mime_type'],
            'file_size'          => $fileData['file_size'],
            'extraction_status'   => 'not_processed',
            'verification_status' => 'unverified',
            'uploaded_by'         => $userId
        ]);

        $auditModel->log($userId, 'UPLOAD_DOCUMENT', 'documents', $documentId, "Uploaded document '{$fileData['original_filename']}' for Applicant #{$applicantId}.");

        if ($autoExtract) {
            $extractionService = new QualificationExtractionService($db);
            // Browser-side text/OCR is only used for validated PDF uploads.
            $browserExtractedText = ($fileData['mime_type'] ?? '') === 'application/pdf'
                ? (string)($_POST['browser_extracted_text'] ?? '')
                : '';
            $extractedItems = $extractionService->processDocument(
                $documentId,
                $browserExtractedText !== '' ? $browserExtractedText : null
            );
            
            $_SESSION['extracted_qualifications'] = $extractedItems;
            $_SESSION['extraction_doc_id'] = $documentId;

            header('Location: ' . BASE_URL . "/modules/module3-credentials/extraction.php?id={$documentId}");
            exit;
        }

        header('Location: ' . BASE_URL . "/modules/module3-credentials/document-view.php?id={$documentId}&uploaded=1");
        exit;

    } catch (Exception $e) {
        $errorMessage = $e->getMessage();
    }
}



include __DIR__ . '/../../app/views/layouts/header.php';
include __DIR__ . '/../../app/views/layouts/navbar.php';
include __DIR__ . '/../../app/views/layouts/sidebar.php';
?>

<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/extracted-inline.css?v=<?= time() ?>">
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/module3.css?v=4.0">
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/buttons.css?v=<?= time() ?>">
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/credentials-repository.css">

<main class="main-content">
    <div class="m3-container">
        <div class="m3-breadcrumb u-ex-47e3b7d252">
            <a href="<?= BASE_URL ?>/modules/module3-credentials/applicant-repository.php?applicant_id=<?= $uploadApplicantId ?>" class="m3-btn m3-btn-sm m3-btn-outline">← Back to Repository</a>
        </div>

        <div class="m3-card">
            <h2>Upload Applicant Document</h2>
            <p class="m3-subtitle">Add a credential to the selected applicant’s dedicated repository.</p>
            <div class="repo-upload-context"><span class="repo-folder" aria-hidden="true">▣</span><span><strong><?= htmlspecialchars($uploadApplicant['full_name'] ?? (($uploadApplicant['first_name'] ?? '') . ' ' . ($uploadApplicant['last_name'] ?? '')), ENT_QUOTES, 'UTF-8') ?></strong><small>Applicant #<?= $uploadApplicantId ?> · Selected repository</small></span></div>

            <?php if (!empty($errorMessage)): ?>
                <div class="m3-alert m3-alert-danger"><?= htmlspecialchars($errorMessage) ?></div>
            <?php endif; ?>

            <form action="" method="POST" enctype="multipart/form-data" id="uploadForm">
                <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrfToken()) ?>">
                <input type="hidden" name="browser_extracted_text" id="browser_extracted_text" value="">
                <div class="m3-grid repo-upload-fields">
                    <input type="hidden" name="applicant_id" value="<?= $uploadApplicantId ?>">
                    <div class="m3-form-group">
                        <label for="document_type">Document Category / Type <span class="u-ex-90ad96210e">*</span></label>
                        <select name="document_type" id="document_type" class="m3-input" required>
                            <?= fhsChoiceOptions(fhsDocumentChoices(), in_array($_POST['document_type'] ?? '',array_keys(fhsDocumentChoices()),true) ? $_POST['document_type'] : '') ?>
                        </select>
                    </div>
                </div>

                <div class="m3-form-group">
                    <label>Document File <span class="u-ex-90ad96210e">*</span></label>
                    <div class="m3-dropzone u-ex-24dcb0a6ee" id="dropzone">
                        
                        <input type="file" name="document_file" id="document_file" accept=".pdf,.png,.jpg,.jpeg,.doc,.docx" class="m3-file-input u-ex-52560159e5" required>
                        
                        <div class="m3-dropzone-prompt u-ex-68643178ed">
                            <span class="u-ex-355e22aa1d">📄</span>
                            <p class="u-ex-d5945cb32c"><strong>Click to browse</strong> or drag & drop file here</p>
                            <small class="u-ex-d9d6c7db80">Supported formats: PDF, PNG, JPG, DOC, DOCX (Max: 10MB)</small>
                        </div>
                        <div class="m3-file-preview u-ex-8d106d8420" id="filePreview"></div>
                    </div>
                </div>

                <div class="m3-form-group u-ex-71da5d701a">
                    <label class="u-ex-5e3d539d0f">
                        <input type="checkbox" name="auto_extract" value="1" class="u-ex-ffa791acbc">
                        <span>✨ <strong>Automatically analyze and extract qualification details after upload</strong></span>
                    </label>
                    <small class="u-ex-0d82999637">
                        Parses educational, professional, and experience records from the document for your review.
                    </small>
                </div>

                <div class="m3-filter-buttons u-ex-4f7f1ad5d8">
                    <button type="submit" class="m3-btn m3-btn-primary">Upload Document</button>
                    <a href="<?= BASE_URL ?>/modules/module3-credentials/applicant-repository.php?applicant_id=<?= $uploadApplicantId ?>" class="m3-btn m3-btn-outline">Cancel</a>
                </div>
            </form>
        </div>
    </div>
</main>

<!-- Extraction Loading Overlay -->
<div class="m3-loading-overlay" id="m3LoadingOverlay">
    <div class="m3-loading-card">
        <div class="m3-spinner"></div>
        <div class="m3-loading-title">Processing Document...</div>
        <div class="m3-loading-subtitle">Extracting qualification information. Please wait a moment...</div>
    </div>
</div>

<!-- Browser-side PDF text extraction and OCR; server fallback remains available if a CDN/library fails. -->
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.min.js" defer></script>
<script src="https://cdn.jsdelivr.net/npm/tesseract.js@5.1.1/dist/tesseract.min.js" defer></script>
<script src="<?= BASE_URL ?>/public/assets/js/module3.js?v=5.0" defer></script>
<?php include __DIR__ . '/../../app/views/layouts/footer.php'; ?>
