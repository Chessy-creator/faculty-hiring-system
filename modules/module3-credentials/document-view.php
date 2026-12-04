<?php
require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers/auth.php';
require_once __DIR__ . '/../../app/helpers/access.php';
require_once __DIR__ . '/../../app/helpers/csrf.php';
require_once __DIR__ . '/../../app/helpers/document-purpose.php';
require_once __DIR__ . '/../../app/middleware/RoleMiddleware.php';

RoleMiddleware::allow('HR', 'Program Head', 'Academic Head', 'School Administrator');
require_once __DIR__ . '/../../app/models/Document.php';
require_once __DIR__ . '/../../app/models/Qualification.php';
require_once __DIR__ . '/../../app/services/QualificationExtractionService.php';
require_once __DIR__ . '/../../app/models/AuditLog.php';

if (!isAuthenticated()) {
    header('Location: ' . BASE_URL . '/modules/module1-auth/login.php');
    exit;
}

$db = Database::getConnection();
$id = (int)($_GET['id'] ?? 0);
$documentModel = new Document($db);
$qualificationModel = new Qualification($db);
$auditModel = new AuditLog();

$document = $documentModel->findById($id);
// RoleMiddleware above grants read access to documents for the four recruitment roles.
// Applicant workflow visibility restrictions do not apply to this shared repository.
if (!$document) {
    header('Location: ' . BASE_URL . '/modules/module3-credentials/documents.php?error=not_found');
    exit;
}

$documentVerificationStatus = ($document['verification_status'] ?? 'unverified') === 'verified' ? 'verified' : 'unverified';
$canManageDocuments = hasRole('HR');
$isPisDocument = strtolower(trim((string)($document['document_type'] ?? ''))) === 'pis';
$isEvaluationDocument = isEvaluationDocumentType($document['document_type'] ?? '');
$isExamEvidence = isHRExaminationEvidenceType($document['document_type'] ?? '');
$isNonQualificationDocument = isNonQualificationDocumentType($document['document_type'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken($_POST['_csrf'] ?? null);
    if (!empty($document['archived_at'])) { http_response_code(409); exit('Archived documents are read only.'); }
    if ($isExamEvidence) {
        http_response_code(403);
        exit('Faculty examination evidence is a protected workflow record.');
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'extract') {
    try {
        if (!hasRole('HR')) {
            http_response_code(403); exit('Access denied.');
        }
        if ($isNonQualificationDocument) {
            http_response_code(400);
            exit('Qualification extraction is not available for internal generated records.');
        }
        $extractionService = new QualificationExtractionService($db);
        $extractedItems = $extractionService->processDocument($id);

        $auditModel->log(getCurrentUserId(), 'EXTRACT_DOCUMENT', 'documents', $id, "Extracted qualification data from document '{$document['original_filename']}'.");
        $_SESSION['extracted_qualifications'] = $extractedItems;
        $_SESSION['extraction_doc_id'] = $id;

        header('Location: ' . BASE_URL . "/modules/module3-credentials/extraction.php?id={$id}");
        exit;
    } catch (Exception $e) {
        $errorMessage = $e->getMessage();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'verify') {
    if (!hasRole('HR')) { http_response_code(403); exit('Access denied.'); }
    $status = $_POST['verification_status'] ?? 'unverified';
    if (!empty($document['archived_at'])) { http_response_code(409); exit('Archived documents are read only.'); }
    if (in_array($status, ['unverified', 'verified'], true)) {
        $documentModel->updateVerificationStatus($id, $status);
        if ($status === 'verified') {
            require_once __DIR__.'/../../app/services/DocumentRequestService.php';
            (new DocumentRequestService($db))->completeForDocument($id, (int)getCurrentUserId());
        }
        $auditModel->log(getCurrentUserId(), 'UPDATE_DOCUMENT_VERIFICATION', 'documents', $id, "Set verification status to {$status} for document '{$document['original_filename']}'.");
        header('Location: ' . BASE_URL . "/modules/module3-credentials/document-view.php?id={$id}&updated=1");
        exit;
    }
    http_response_code(400);
    exit('Invalid document verification status.');
}

$qualifications = $isNonQualificationDocument ? [] : $qualificationModel->findBySourceDocumentId($id, (int)$document['applicant_id']);

$pageTitle = "Document Details - " . APP_NAME;
$extraCss = ['module3.css'];
include __DIR__ . '/../../app/views/layouts/header.php';
include __DIR__ . '/../../app/views/layouts/navbar.php';
include __DIR__ . '/../../app/views/layouts/sidebar.php';
?>

<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/extracted-inline.css?v=<?= time() ?>">
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/module3.css?v=<?= time() ?>">
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/buttons.css?v=<?= time() ?>">
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/pis-document-view.css?v=1">

<main class="main-content m3-document-view">
    <div class="m3-container">
        
        <!-- Header & Breadcrumb Navigation -->
        <div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-3">
            <div>
                <a href="<?= BASE_URL ?>/modules/module3-credentials/documents.php" class="btn btn-outline-secondary btn-sm d-inline-flex align-items-center gap-1 mb-2">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <line x1="19" y1="12" x2="5" y2="12"></line>
                        <polyline points="12 19 5 12 12 5"></polyline>
                    </svg>
                    <span>Back to Documents</span>
                </a>
                <h1 class="h3 fw-bold text-dark mb-1"><?= htmlspecialchars($document['display_filename']) ?></h1>
                <p class="text-muted mb-0">
                    Applicant: <strong><?= htmlspecialchars($document['applicant_name']) ?></strong> &bull; Category: <span class="badge badge-role"><?= htmlspecialchars($document['document_type']) ?></span>
                </p>
            </div>
            <div class="d-flex align-items-center gap-2">
                <?php if (!empty($document['archived_at'])): ?><span class="status-badge">Archived / Replaced</span><?php endif; ?>
                <span class="status-badge status-<?= htmlspecialchars(statusClass($documentVerificationStatus)) ?>">
                    <?= htmlspecialchars(statusLabel($documentVerificationStatus)) ?>
                </span>
            </div>
        </div>

        <div class="mb-3"><a class="btn btn-outline-secondary btn-sm" href="<?= BASE_URL ?>/modules/module3-credentials/applicant-repository.php?applicant_id=<?= (int)$document['applicant_id'] ?>">← Applicant repository</a></div>

        <!-- Alert Notifications -->
        <?php if (isset($_GET['uploaded'])): ?>
            <div class="alert alert-success d-flex align-items-center gap-2 mb-4">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"></polyline></svg>
                <span>Document successfully uploaded and saved!</span>
            </div>
        <?php endif; ?>
        <?php if (isset($_GET['saved'])): ?>
            <div class="alert alert-success d-flex align-items-center gap-2 mb-4">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"></polyline></svg>
                <span>Extracted qualification records confirmed and successfully saved to profile.</span>
            </div>
        <?php endif; ?>
        <?php if (isset($_GET['updated'])): ?>
            <div class="alert alert-success d-flex align-items-center gap-2 mb-4">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"></polyline></svg>
                <span>Document verification status updated successfully.</span>
            </div>
        <?php endif; ?>
        <?php if (!empty($errorMessage)): ?>
            <div class="alert alert-danger d-flex align-items-center gap-2 mb-4">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>
                <span><?= htmlspecialchars($errorMessage) ?></span>
            </div>
        <?php endif; ?>

        <div class="m3-grid <?= $isNonQualificationDocument ? 'm3-pis-detail-grid' : 'm3-grid-2' ?> u-ex-46ce1b52ae">
            
            <!-- Left Card: Document Information & Management -->
            <div class="card mb-4 u-ex-50435ff286">
                <div class="card-header">
                    <div>
                        <h3 class="card-title">Document Information</h3>
                        <p class="card-subtitle"><?= $isNonQualificationDocument ? 'Generated institutional record and document details' : 'File metadata and verification lifecycle' ?></p>
                    </div>
                    <?php if ($isNonQualificationDocument): ?>
                        <span class="badge badge-role"><?= $isPisDocument ? 'Personnel Information Sheet' : ($isExamEvidence ? 'Faculty Examination Evidence' : 'Internal Evaluation Record') ?></span>
                    <?php else: ?>
                        <span class="status-badge status-<?= htmlspecialchars(statusClass($document['extraction_status'])) ?>">
                            <?= htmlspecialchars(statusLabel($document['extraction_status'])) ?>
                        </span>
                    <?php endif; ?>
                </div>

                <div class="table-responsive u-ex-e65a58ff95">
                    <table class="table u-ex-50435ff286">
                        <tbody>
                            <tr>
                                <td class="u-ex-21ff4d9536">Applicant</td>
                                <td>
                                    <strong><?= htmlspecialchars($document['applicant_name']) ?></strong>
                                    <?php if (!empty($document['applicant_email'])): ?>
                                        <br><small class="text-muted"><?= htmlspecialchars($document['applicant_email']) ?></small>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <tr>
                                <td class="u-ex-583240bdd2">Category</td>
                                <td><span class="badge badge-role"><?= htmlspecialchars($document['document_type']) ?></span></td>
                            </tr>
                            <?php if ($isEvaluationDocument): ?>
                                <tr><td class="u-ex-583240bdd2">Document Purpose</td><td>Internal staff evaluation record (not qualification evidence)</td></tr>
                            <?php endif; ?>
                            <?php if ($isExamEvidence): ?>
                                <tr><td class="u-ex-583240bdd2">Document Purpose</td><td>Faculty examination supporting evidence (not qualification evidence)</td></tr>
                            <?php endif; ?>
                            <?php if ($isPisDocument): ?>
                                <tr><td class="u-ex-583240bdd2">Document Purpose</td><td>HR-verified academic personnel information record</td></tr>
                                <tr><td class="u-ex-583240bdd2">File Format</td><td>Microsoft Excel (.xlsx)</td></tr>
                            <?php endif; ?>
                            <tr>
                                <td class="u-ex-583240bdd2">Filename</td>
                                <td><code class="u-ex-e06ba824b8"><?= htmlspecialchars($document['display_filename']) ?></code></td>
                            </tr>
                            <?php if ($document['display_filename'] !== $document['original_filename']): ?>
                            <tr>
                                <td class="u-ex-583240bdd2">Original Submitted / Archive Name</td>
                                <td><code><?= htmlspecialchars($document['original_filename'], ENT_QUOTES, 'UTF-8') ?></code></td>
                            </tr>
                            <?php endif; ?>
                            <tr>
                                <td class="u-ex-583240bdd2">File Size</td>
                                <td><?= $document['file_size'] === null ? 'Not recorded' : round($document['file_size'] / 1024, 2) . ' KB' ?></td>
                            </tr>
                            <tr>
                                <td class="u-ex-583240bdd2">Uploaded By</td>
                                <td>
                                    <?= htmlspecialchars($document['uploader_name']) ?>
                                    <span class="text-muted u-ex-e5a56220b2"><?= date('M d, Y', strtotime($document['created_at'])) ?> &bull; <?= date('h:i A', strtotime($document['created_at'])) ?></span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <!-- Verification Status Box -->
                <div class="u-ex-5f34df825c">
                    <label class="form-label u-ex-54f46edfcf">Verification Status</label>
                    <?php if ($canManageDocuments && !$isExamEvidence && empty($document['archived_at'])): ?>
                        <form action="" method="POST" class="d-flex align-items-center gap-2">
                            <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrfToken()) ?>">
                            <input type="hidden" name="action" value="verify">
                            <select name="verification_status" class="form-control u-ex-99b2da27e5">
                                <option value="unverified" <?= $documentVerificationStatus === 'unverified' ? 'selected' : '' ?>>Unverified</option>
                                <option value="verified" <?= $documentVerificationStatus === 'verified' ? 'selected' : '' ?>>Verified</option>
                            </select>
                            <button type="submit" class="btn btn-secondary btn-sm">Update Status</button>
                        </form>
                    <?php else: ?>
                        <span class="status-badge status-<?= htmlspecialchars(statusClass($documentVerificationStatus)) ?>">
                            <?= htmlspecialchars(statusLabel($documentVerificationStatus)) ?>
                        </span>
                    <?php endif; ?>
                </div>

                <!-- Document Action Buttons -->
                <div class="m3-document-actions">
                    <div class="m3-primary-actions">
                        <?php if ($canManageDocuments && !$isNonQualificationDocument && empty($document['archived_at'])): ?>
                            <form action="" method="POST" id="extractForm" class="m3-action-form">
                                <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrfToken()) ?>">
                                <input type="hidden" name="action" value="extract">
                                <button type="submit" class="btn btn-primary m3-action-btn m3-analyze-btn" onclick="return confirm('Analyze this document to extract qualifications?')">
                                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m12 3-1.9 5.8a2 2 0 0 1-1.3 1.3L3 12l5.8 1.9a2 2 0 0 1 1.3 1.3L12 21l1.9-5.8a2 2 0 0 1 1.3-1.3L21 12l-5.8-1.9a2 2 0 0 1-1.3-1.3L12 3Z"/></svg>
                                    <span>Analyze &amp; Extract Qualifications</span>
                                </button>
                            </form>
                        <?php endif; ?>

                        <?php if (($document['mime_type'] ?? '') === 'application/pdf' || ($isExamEvidence && in_array($document['mime_type'] ?? '', ['image/jpeg','image/png','image/webp'], true))): ?>
                            <a href="<?= BASE_URL ?>/modules/module3-credentials/document-download.php?id=<?= (int)$document['id'] ?>&amp;view=1" target="_blank" rel="noopener noreferrer" class="btn btn-outline-primary m3-action-btn">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>
                                <span><?= ($document['mime_type'] ?? '') === 'application/pdf' ? 'View PDF' : 'View Image' ?></span>
                            </a>
                        <?php endif; ?>
                        <a href="<?= BASE_URL ?>/modules/module3-credentials/document-download.php?id=<?= (int)$document['id'] ?>" class="btn btn-outline-primary m3-action-btn m3-download-btn">
                            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="7 10 12 15 17 10"></polyline><line x1="12" y1="15" x2="12" y2="3"></line></svg>
                            <span>Download File</span>
                        </a>
                    </div>

                    <?php if (hasRole('HR') && !$isExamEvidence && empty($document['archived_at'])): ?>
                        <div class="m3-admin-actions">
                            <a href="<?= BASE_URL ?>/modules/module3-credentials/document-edit.php?id=<?= (int)$document['id'] ?>" class="btn btn-outline-primary btn-sm m3-edit-details-btn">Edit Details</a>
                            <form action="<?= BASE_URL ?>/modules/module3-credentials/document-edit.php?id=<?= (int)$document['id'] ?>" method="POST" class="m3-action-form" onsubmit="return confirm('Delete this document permanently?');">
                                <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrfToken()) ?>">
                                <input type="hidden" name="action" value="delete_document">
                                <input type="hidden" name="document_id" value="<?= (int)$document['id'] ?>">
                                <button class="btn btn-outline-danger btn-sm m3-delete-document-btn" type="submit">Delete Document</button>
                            </form>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($isPisDocument): ?>
                <div class="card m3-pis-contents">
                    <div class="card-header">
                        <div>
                            <h3 class="card-title">PIS Contents</h3>
                            <p class="card-subtitle">The complete form is available in the Excel workbook.</p>
                        </div>
                    </div>
                    <div class="card-body">
                        <p class="text-muted">This document contains three worksheets based on the Academic Personnel Information Form:</p>
                        <ul class="m3-pis-section-list">
                            <li><strong>Personal Profile</strong><span>Personal details, family background and emergency contacts</span></li>
                            <li><strong>Education and Experience</strong><span>Education, employment history, professional exams, affiliations and skills</span></li>
                            <li><strong>Teaching and References</strong><span>Teaching subjects, training, character references and declaration</span></li>
                        </ul>
                        <p class="text-muted mb-0">Download the Excel file to view all fields. This generated record is not a source for qualification re-extraction.</p>
                    </div>
                </div>
            <?php elseif ($isEvaluationDocument): ?>
                <div class="card m3-pis-contents">
                    <div class="card-header"><div><h3 class="card-title">Internal Evaluation Record</h3><p class="card-subtitle">Saved staff assessment</p></div></div>
                    <div class="card-body">
                        <p class="text-muted mb-0">This document records a submitted evaluation. It is not applicant qualification evidence, so AI qualification extraction and manual qualification mapping are unavailable.</p>
                        <p class="text-muted mb-0">Use Download File to view the completed evaluation form.</p>
                    </div>
                </div>
            <?php elseif ($isExamEvidence): ?>
                <div class="card m3-pis-contents">
                    <div class="card-header"><div><h3 class="card-title">Faculty Examination Evidence</h3><p class="card-subtitle">Saved with the Faculty examination result</p></div></div>
                    <div class="card-body">
                        <p class="text-muted mb-0">This supporting file is managed through the Faculty examination workflow. It is available for viewing or download, but cannot be edited, deleted, or used for AI qualification extraction in the repository.</p>
                    </div>
                </div>
            <?php else: ?>
            <!-- Right Card: Candidate Qualifications List -->
            <div class="card u-ex-50435ff286">
                <div class="card-header">
                    <div>
                        <h3 class="card-title">Qualifications from This Document</h3>
                        <p class="card-subtitle">Qualifications linked to the selected document</p>
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <span class="badge status-approved fw-bold"><?= count($qualifications) ?> Recorded</span>
                        <?php if ($canManageDocuments && empty($document['archived_at'])): ?>
                            <button class="btn btn-primary btn-sm" onclick="toggleModal('addQualModal')">+ Add Manual</button>
                        <?php endif; ?>
                    </div>
                </div>

                <?php if (empty($qualifications)): ?>
                    <div class="card-body text-center p-5">
                        <div class="mb-3">
                            <svg width="42" height="42" viewBox="0 0 24 24" fill="none" stroke="#94a3b8" stroke-width="1.5"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"></path><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"></path></svg>
                        </div>
                        <p class="text-muted mb-2 fw-semibold">No qualifications linked to this document yet.</p>
                        <?php if ($canManageDocuments && empty($document['archived_at'])): ?>
                            <small class="text-muted">Click &ldquo;Analyze &amp; Extract Qualifications&rdquo; or &ldquo;+ Add Manual&rdquo; to add qualification items.</small>
                        <?php else: ?>
                            <small class="text-muted">No qualification records are linked to this document.</small>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <div class="m3-qual-list">
                        <?php foreach ($qualifications as $qual): ?>
                            <div class="m3-qual-item">
                                <div class="qual-card-header">
                                    <div class="qual-title-group">
                                        <div>
                                            <span class="badge status-approved m3-qual-category"><?= ucfirst(str_replace('_', ' ', $qual['category'])) ?></span>
                                        </div>
                                        <h4 class="qual-title"><?= htmlspecialchars($qual['title']) ?></h4>
                                    </div>
                                    <div class="qual-actions-group">
                                        <?php if (hasRole('HR') && empty($document['archived_at'])): ?>
                                            <a href="<?= BASE_URL ?>/modules/module3-credentials/document-edit.php?id=<?= (int)$document['id'] ?>&qualification_id=<?= (int)$qual['id'] ?>" class="btn btn-outline-secondary btn-sm m3-qual-edit">Edit</a>
                                            <form action="<?= BASE_URL ?>/modules/module3-credentials/document-edit.php?id=<?= (int)$document['id'] ?>&qualification_id=<?= (int)$qual['id'] ?>" method="POST" class="u-ex-27fa16757c" onsubmit="return confirm('Delete this qualification?');">
                                                <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrfToken()) ?>">
                                                <input type="hidden" name="action" value="delete_qualification">
                                                <input type="hidden" name="document_id" value="<?= (int)$document['id'] ?>">
                                                <input type="hidden" name="qualification_id" value="<?= (int)$qual['id'] ?>">
                                                <button class="btn btn-outline-danger btn-sm m3-qual-delete" type="submit">Delete</button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <div class="qual-card-body">
                                    <div class="qual-institution">
                                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="text-muted"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"></path><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"></path></svg>
                                        <span><strong>Institution:</strong> <?= htmlspecialchars($qual['institution'] ?? 'N/A') ?></span>
                                    </div>
                                    <?php if ($qual['description']): ?>
                                        <p class="qual-desc"><?= htmlspecialchars($qual['description']) ?></p>
                                    <?php endif; ?>
                                    <div class="qual-dates">
                                        <span class="qual-date-item">
                                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg>
                                            Obtained: <?= $qual['date_obtained'] ? date('M Y', strtotime($qual['date_obtained'])) : 'N/A' ?>
                                        </span>
                                        <?php if ($qual['expiry_date']): ?>
                                            <span class="qual-date-item">
                                                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg>
                                                Expiry: <?= date('M Y', strtotime($qual['expiry_date'])) ?>
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
    </div>
</main>

<?php if (!$isNonQualificationDocument && empty($document['archived_at'])): ?>
<div class="m3-modal u-ex-22dff83b7a" id="addQualModal">
    <div class="m3-modal-content u-ex-ebc6e87697">
        <div class="m3-modal-header u-ex-e772f57f55">
            <h3 class="card-title u-ex-2a0ca8350a">Add Qualification Manually</h3>
            <span class="m3-modal-close" onclick="toggleModal('addQualModal')">&times;</span>
        </div>
        <form action="<?= BASE_URL ?>/modules/module3-credentials/document-edit.php?id=<?= (int)$document['id'] ?>" method="POST">
            <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrfToken()) ?>">
            <input type="hidden" name="action" value="add_qualification">
            <input type="hidden" name="document_id" value="<?= (int)$document['id'] ?>">
            <input type="hidden" name="applicant_id" value="<?= (int)$document['applicant_id'] ?>">
            
            <div class="form-group mb-3">
                <label>Category</label>
                <select name="category" class="form-control" required>
                    <option value="education">Education / Degree</option>
                    <option value="license">Professional License</option>
                    <option value="certification">Certification</option>
                    <option value="training">Training / Seminar</option>
                    <option value="teaching_experience">Teaching Experience</option>
                    <option value="industry_experience">Industry Experience</option>
                    <option value="research">Research / Publication</option>
                    <option value="other">Other</option>
                </select>
            </div>
            <div class="form-group mb-3">
                <label>Title / Degree Name <span class="text-danger">*</span></label>
                <input type="text" name="title" class="form-control" placeholder="e.g. Master of Science in Computer Science" required>
            </div>
            <div class="form-group mb-3">
                <label>Institution / Issuing Body</label>
                <input type="text" name="institution" class="form-control" placeholder="e.g. Ateneo de Manila University">
            </div>
            <div class="form-group mb-3">
                <label>Description / Details</label>
                <textarea name="description" class="form-control" rows="2" placeholder="Honors, specializations, or remarks"></textarea>
            </div>
            <div class="m3-grid m3-grid-2 mb-3">
                <div class="form-group mb-0">
                    <label>Date Obtained</label>
                    <input type="date" name="date_obtained" class="form-control">
                </div>
                <div class="form-group mb-0">
                    <label>Expiry Date (If applicable)</label>
                    <input type="date" name="expiry_date" class="form-control">
                </div>
            </div>
            <div class="m3-modal-footer u-ex-2a451e6d4f">
                <button type="button" class="btn btn-outline-secondary" onclick="toggleModal('addQualModal')">Cancel</button>
                <button type="submit" class="btn btn-primary">Save Qualification</button>
            </div>
        </form>
    </div>
</div>

<?php endif; ?>
<!-- Extraction Loading Overlay -->
<div class="m3-loading-overlay" id="m3LoadingOverlay">
    <div class="m3-loading-card">
        <div class="m3-spinner"></div>
        <div class="m3-loading-title">Processing Document...</div>
        <div class="m3-loading-subtitle">Extracting qualification information. Please wait a moment...</div>
    </div>
</div>

<script src="<?= BASE_URL ?>/public/assets/js/module3.js?v=4.0"></script>
<?php include __DIR__ . '/../../app/views/layouts/footer.php'; ?>
