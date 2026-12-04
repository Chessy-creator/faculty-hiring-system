<?php
require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers/auth.php';
require_once __DIR__ . '/../../app/helpers/csrf.php';
require_once __DIR__ . '/../../app/helpers/document-purpose.php';
require_once __DIR__ . '/../../app/helpers/form-options.php';
require_once __DIR__ . '/../../app/middleware/RoleMiddleware.php';
require_once __DIR__ . '/../../app/models/Document.php';
require_once __DIR__ . '/../../app/models/Qualification.php';
require_once __DIR__ . '/../../app/models/AuditLog.php';
require_once __DIR__ . '/../../app/services/DocumentService.php';

RoleMiddleware::allow('HR');

$db = Database::getConnection();
$documentModel = new Document($db);
$qualificationModel = new Qualification($db);
$audit = new AuditLog();
$userId = getCurrentUserId();
$documentId = (int)($_GET['id'] ?? $_POST['document_id'] ?? 0);
$qualificationId = (int)($_GET['qualification_id'] ?? $_POST['qualification_id'] ?? 0);
$document = $documentModel->findById($documentId);

if (!$document) {
    $_SESSION['flash_error'] = 'Document record not found.';
    header('Location: ' . BASE_URL . '/modules/module3-credentials/documents.php');
    exit;
}

if (!empty($document['archived_at'])) {
    http_response_code(409);
    exit('Archived documents are retained as read-only history.');
}

if (isHRExaminationEvidenceType($document['document_type'] ?? '')) {
    http_response_code(403);
    exit('HR examination evidence cannot be edited or deleted from the document repository.');
}

if (isNonQualificationDocumentType($document['document_type'] ?? '') && $qualificationId > 0) {
    http_response_code(400);
    exit('This document cannot be used as a source of qualifications.');
}

$qualification = null;
if ($qualificationId > 0) {
    $qualification = $qualificationModel->findById($qualificationId);
    if (!$qualification || (int)$qualification['applicant_id'] !== (int)$document['applicant_id'] || (int)($qualification['source_document_id'] ?? 0) !== $documentId) {
        $_SESSION['flash_error'] = 'Qualification record not found for this applicant.';
        header('Location: ' . BASE_URL . '/modules/module3-credentials/document-view.php?id=' . $documentId);
        exit;
    }
}

$errorMessage = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken($_POST['_csrf'] ?? null);
    $action = $_POST['action'] ?? '';
    if (isNonQualificationDocumentType($document['document_type'] ?? '') &&
        in_array($action, ['add_qualification', 'update_qualification', 'delete_qualification'], true)) {
        http_response_code(400);
        exit('Qualifications cannot be linked to generated institutional records.');
    }

    try {
        if ($action === 'update_document') {
            $documentType = trim((string)($_POST['document_type'] ?? ''));
            if (!fhsChoiceAllowed($documentType,array_keys(fhsDocumentChoices()),(string)$document['document_type'])) throw new InvalidArgumentException('Select a valid document type.');
            $originalFilename = basename(trim((string)($_POST['original_filename'] ?? '')));
            if (isHRExaminationEvidenceType($documentType)) {
                throw new InvalidArgumentException('Examination evidence must be recorded through the HR examination workflow.');
            }
            if ($documentType === '' || strlen($documentType) > 100 || $originalFilename === '' || strlen($originalFilename) > 255) {
                throw new InvalidArgumentException('Document type and filename are required and must be within the allowed length.');
            }
            $documentModel->update($documentId, $documentType, $originalFilename);
            $audit->log($userId, 'UPDATE_DOCUMENT', 'documents', $documentId, "Updated document metadata for Applicant #{$document['applicant_id']}.");
            $_SESSION['flash_success'] = 'Document details updated.';
            header('Location: ' . BASE_URL . '/modules/module3-credentials/document-view.php?id=' . $documentId . '&updated=1');
            exit;
        }

        if ($action === 'delete_document') {
            $service = new DocumentService();
            $path = $document['file_path'];
            if (!$documentModel->delete($documentId)) {
                throw new RuntimeException('Unable to delete the document record.');
            }
            $service->deleteStoredFile($path);
            $audit->log($userId, 'DELETE_DOCUMENT', 'documents', $documentId, "Deleted document '{$document['original_filename']}' for Applicant #{$document['applicant_id']}.");
            $_SESSION['flash_success'] = 'Document deleted.';
            header('Location: ' . BASE_URL . '/modules/module3-credentials/documents.php?deleted=1');
            exit;
        }

        if ($action === 'add_qualification') {
            $categories = ['education', 'license', 'certification', 'training', 'teaching_experience', 'industry_experience', 'research', 'other'];
            $category = (string)($_POST['category'] ?? '');
            $title = trim((string)($_POST['title'] ?? ''));
            $institution = trim((string)($_POST['institution'] ?? ''));
            $description = trim((string)($_POST['description'] ?? ''));
            $dateObtained = trim((string)($_POST['date_obtained'] ?? ''));
            $expiryDate = trim((string)($_POST['expiry_date'] ?? ''));
            if (!in_array($category, $categories, true) || $title === '' || strlen($title) > 255) {
                throw new InvalidArgumentException('A valid qualification category and title are required.');
            }
            if ($dateObtained !== '' && $expiryDate !== '' && $expiryDate < $dateObtained) {
                throw new InvalidArgumentException('Expiry date cannot be earlier than the date obtained.');
            }
            $newId = $qualificationModel->create([
                'applicant_id' => (int)$document['applicant_id'],
                'category' => $category,
                'title' => $title,
                'institution' => $institution,
                'description' => $description,
                'date_obtained' => $dateObtained ?: null,
                'expiry_date' => $expiryDate ?: null,
                'is_verified' => 0,
                'source_document_id' => $documentId,
            ]);
            $audit->log($userId, 'CREATE_QUALIFICATION', 'qualifications', $newId, "Added manual qualification for Applicant #{$document['applicant_id']}.");
            $_SESSION['flash_success'] = 'Qualification record added.';
            header('Location: ' . BASE_URL . '/modules/module3-credentials/document-view.php?id=' . $documentId . '&updated=1');
            exit;
        }

        if ($action === 'update_qualification') {
            if (!$qualification) {
                throw new InvalidArgumentException('Qualification record not found.');
            }
            $categories = ['education', 'license', 'certification', 'training', 'teaching_experience', 'industry_experience', 'research', 'other'];
            $category = (string)($_POST['category'] ?? '');
            $title = trim((string)($_POST['title'] ?? ''));
            $institution = trim((string)($_POST['institution'] ?? ''));
            $description = trim((string)($_POST['description'] ?? ''));
            $dateObtained = trim((string)($_POST['date_obtained'] ?? ''));
            $expiryDate = trim((string)($_POST['expiry_date'] ?? ''));
            if (!in_array($category, $categories, true) || $title === '' || strlen($title) > 255) {
                throw new InvalidArgumentException('A valid qualification category and title are required.');
            }
            if ($dateObtained !== '' && !DateTime::createFromFormat('Y-m-d', $dateObtained)) {
                throw new InvalidArgumentException('Invalid date obtained.');
            }
            if ($expiryDate !== '' && !DateTime::createFromFormat('Y-m-d', $expiryDate)) {
                throw new InvalidArgumentException('Invalid expiry date.');
            }
            if ($dateObtained !== '' && $expiryDate !== '' && $expiryDate < $dateObtained) {
                throw new InvalidArgumentException('Expiry date cannot be earlier than the date obtained.');
            }
            $qualificationModel->update($qualificationId, [
                'category' => $category,
                'title' => $title,
                'institution' => $institution,
                'description' => $description,
                'date_obtained' => $dateObtained ?: null,
                'expiry_date' => $expiryDate ?: null,
                'is_verified' => !empty($_POST['is_verified']) ? 1 : 0,
            ]);
            $audit->log($userId, 'UPDATE_QUALIFICATION', 'qualifications', $qualificationId, "Updated qualification for Applicant #{$document['applicant_id']}.");
            $_SESSION['flash_success'] = 'Qualification record updated.';
            header('Location: ' . BASE_URL . '/modules/module3-credentials/document-view.php?id=' . $documentId . '&updated=1');
            exit;
        }

        if ($action === 'delete_qualification') {
            if (!$qualification) {
                throw new InvalidArgumentException('Qualification record not found.');
            }
            if (!$qualificationModel->delete($qualificationId)) {
                throw new RuntimeException('Unable to delete qualification record.');
            }
            $audit->log($userId, 'DELETE_QUALIFICATION', 'qualifications', $qualificationId, "Deleted qualification '{$qualification['title']}' for Applicant #{$document['applicant_id']}.");
            $_SESSION['flash_success'] = 'Qualification record deleted.';
            header('Location: ' . BASE_URL . '/modules/module3-credentials/document-view.php?id=' . $documentId . '&updated=1');
            exit;
        }

        throw new InvalidArgumentException('Unsupported action.');
    } catch (Throwable $e) {
        $errorMessage = $e->getMessage();
    }
}

$pageTitle = $qualification ? 'Edit Qualification - Module 3' : 'Edit Document - Module 3';
require_once __DIR__ . '/../../app/views/layouts/header.php';
require_once __DIR__ . '/../../app/views/layouts/navbar.php';
require_once __DIR__ . '/../../app/views/layouts/sidebar.php';
?>
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/extracted-inline.css?v=<?= time() ?>">
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/module3.css?v=5.0">
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/buttons.css?v=<?= time() ?>">
<main class="main-content">
    <div class="m3-container">
        <div class="m3-breadcrumb">
            <a href="<?= BASE_URL ?>/modules/module3-credentials/document-view.php?id=<?= $documentId ?>">← Back to Document</a>
        </div>
        <div class="m3-card">
            <h2><?= htmlspecialchars($qualification ? 'Edit Qualification' : 'Edit Document') ?></h2>
            <?php if ($errorMessage): ?><div class="m3-alert m3-alert-danger"><?= htmlspecialchars($errorMessage) ?></div><?php endif; ?>

            <?php if ($qualification): ?>
                <form method="POST">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrfToken()) ?>">
                    <input type="hidden" name="action" value="update_qualification">
                    <input type="hidden" name="document_id" value="<?= $documentId ?>">
                    <input type="hidden" name="qualification_id" value="<?= $qualificationId ?>">
                    <div class="m3-form-group"><label>Category</label><select name="category" class="m3-input" required><?php foreach (['education','license','certification','training','teaching_experience','industry_experience','research','other'] as $cat): ?><option value="<?= $cat ?>" <?= $qualification['category'] === $cat ? 'selected' : '' ?>><?= ucfirst(str_replace('_',' ',$cat)) ?></option><?php endforeach; ?></select></div>
                    <div class="m3-form-group"><label>Title</label><input name="title" class="m3-input" maxlength="255" required value="<?= htmlspecialchars($qualification['title']) ?>"></div>
                    <div class="m3-form-group"><label>Institution</label><input name="institution" class="m3-input" maxlength="255" value="<?= htmlspecialchars($qualification['institution'] ?? '') ?>"></div>
                    <div class="m3-form-group"><label>Description</label><textarea name="description" class="m3-input" rows="4"><?= htmlspecialchars($qualification['description'] ?? '') ?></textarea></div>
                    <div class="m3-grid m3-grid-2">
                        <div class="m3-form-group"><label>Date Obtained</label><input type="date" name="date_obtained" class="m3-input" value="<?= htmlspecialchars($qualification['date_obtained'] ?? '') ?>"></div>
                        <div class="m3-form-group"><label>Expiry Date</label><input type="date" name="expiry_date" class="m3-input" value="<?= htmlspecialchars($qualification['expiry_date'] ?? '') ?>"></div>
                    </div>
                    <label><input type="checkbox" name="is_verified" value="1" <?= !empty($qualification['is_verified']) ? 'checked' : '' ?>> Verified</label>
                    <div class="m3-filter-buttons u-ex-a26bda7d11"><button class="m3-btn m3-btn-primary">Save Changes</button><a class="m3-btn m3-btn-outline" href="<?= BASE_URL ?>/modules/module3-credentials/document-view.php?id=<?= $documentId ?>">Cancel</a></div>
                </form>
            <?php else: ?>
                <form method="POST">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrfToken()) ?>">
                    <input type="hidden" name="action" value="update_document">
                    <input type="hidden" name="document_id" value="<?= $documentId ?>">
                    <div class="m3-form-group"><label>Document Type</label><select name="document_type" class="m3-input" required><?= fhsChoiceOptions(fhsDocumentChoices(),(string)$document['document_type'],false) ?></select></div>
                    <div class="m3-form-group"><label>Original Filename</label><input name="original_filename" class="m3-input" maxlength="255" required value="<?= htmlspecialchars($document['original_filename']) ?>"></div>
                    <div class="m3-filter-buttons u-ex-a26bda7d11"><button class="m3-btn m3-btn-primary">Save Changes</button><a class="m3-btn m3-btn-outline" href="<?= BASE_URL ?>/modules/module3-credentials/document-view.php?id=<?= $documentId ?>">Cancel</a></div>
                </form>
                <hr class="m3-divider">
                <form method="POST" onsubmit="return confirm('Delete this document permanently? This cannot be undone.');">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrfToken()) ?>">
                    <input type="hidden" name="action" value="delete_document">
                    <input type="hidden" name="document_id" value="<?= $documentId ?>">
                    <button class="m3-btn m3-btn-outline" type="submit">Delete Document</button>
                </form>
            <?php endif; ?>
        </div>
    </div>
</main>
<?php require_once __DIR__ . '/../../app/views/layouts/footer.php'; ?>
