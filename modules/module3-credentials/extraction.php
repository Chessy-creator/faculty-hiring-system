<?php
require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers/auth.php';
require_once __DIR__ . '/../../app/helpers/csrf.php';
require_once __DIR__ . '/../../app/helpers/document-purpose.php';
require_once __DIR__ . '/../../app/middleware/RoleMiddleware.php';

RoleMiddleware::allow('HR');
require_once __DIR__ . '/../../app/models/Document.php';
require_once __DIR__ . '/../../app/models/Qualification.php';
require_once __DIR__ . '/../../app/models/AuditLog.php';

if (!isAuthenticated()) {
    header('Location: ' . BASE_URL . '/modules/module1-auth/login.php');
    exit;
}

$db = Database::getConnection();
$documentId = (int)($_GET['id'] ?? 0);
$documentModel = new Document($db);
$qualificationModel = new Qualification($db);
$auditModel = new AuditLog();

$document = $documentModel->findById($documentId);
if (!$document) {
    header('Location: ' . BASE_URL . '/modules/module3-credentials/documents.php?error=not_found');
    exit;
}

if (isNonQualificationDocumentType($document['document_type'] ?? '')) {
    http_response_code(400);
    exit('This document cannot be used as a source of qualifications.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken($_POST['_csrf'] ?? null);
    $applicantId = (int)$document['applicant_id'];
    $items = $_POST['qualifications'] ?? [];

    $savedCount = 0;
    foreach ($items as $item) {
        if (!empty($item['include']) && !empty($item['title'])) {
            $qualificationModel->create([
                'applicant_id'  => $applicantId,
                'category'      => $item['category'],
                'title'         => $item['title'],
                'institution'   => $item['institution'] ?? null,
                'description'   => $item['description'] ?? null,
                'date_obtained' => $item['date_obtained'] ?? null,
                'expiry_date'   => $item['expiry_date'] ?? null,
                'is_verified'    => 0,
                'source_document_id' => $documentId
            ]);
            $savedCount++;
        }
    }
    if ($savedCount > 0) {
        $auditModel->log(getCurrentUserId(), 'SAVE_EXTRACTED_QUALIFICATIONS', 'qualifications', $applicantId, "Confirmed {$savedCount} extracted qualification record(s) for Applicant #{$applicantId}.");
    }

    unset($_SESSION['extracted_qualifications'], $_SESSION['extraction_doc_id']);

    header('Location: ' . BASE_URL . "/modules/module3-credentials/document-view.php?id={$documentId}&saved=1");
    exit;
}

$extractedItems = ($_SESSION['extraction_doc_id'] ?? 0) === $documentId ? ($_SESSION['extracted_qualifications'] ?? []) : [];

$pageTitle = "Review Extracted Qualifications";
$extraCss = ['module3.css'];
include __DIR__ . '/../../app/views/layouts/header.php';
include __DIR__ . '/../../app/views/layouts/navbar.php';
include __DIR__ . '/../../app/views/layouts/sidebar.php';
?>

<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/extracted-inline.css?v=<?= time() ?>">
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/module3.css?v=<?= time() ?>">
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/buttons.css?v=<?= time() ?>">

<main class="main-content">
    <div class="m3-container">
        
        <!-- Header & Breadcrumb Context -->
        <div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-3">
            <div>
                <a href="<?= BASE_URL ?>/modules/module3-credentials/document-view.php?id=<?= $document['id'] ?>" class="btn btn-outline-secondary btn-sm d-inline-flex align-items-center gap-1 mb-2">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <line x1="19" y1="12" x2="5" y2="12"></line>
                        <polyline points="12 19 5 12 12 5"></polyline>
                    </svg>
                    <span>Back to Document Details</span>
                </a>
                <h1 class="h3 fw-bold text-dark mb-1">Review Extracted Qualifications</h1>
                <p class="text-muted mb-0">
                    File: <strong><?= htmlspecialchars($document['display_filename']) ?></strong> &bull; Candidate: <strong><?= htmlspecialchars($document['applicant_name'] ?? 'Candidate') ?></strong>
                </p>
            </div>
            <div class="d-flex align-items-center gap-2">
                <span class="badge status-approved fw-bold u-ex-9949fc6a8f">
                    <?= count($extractedItems) ?> Qualifications Extracted
                </span>
            </div>
        </div>

        <!-- Information / Duplicate Notice -->
        <div class="alert alert-info d-flex align-items-start gap-3 mb-4">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="flex-shrink-0 u-ex-46a7c4f733">
                <circle cx="12" cy="12" r="10"></circle>
                <line x1="12" y1="16" x2="12" y2="12"></line>
                <line x1="12" y1="8" x2="12.01" y2="8"></line>
            </svg>
            <div>
                <strong>Automated Analysis &amp; Duplicate Protection</strong>
                <p class="mb-0 u-ex-1600dd59f9">
                    The system parsed the qualification items below from the uploaded CV. Review, edit, or uncheck any item before adding them to the profile. Potential duplicates matching existing candidate records are automatically flagged and unchecked.
                </p>
            </div>
        </div>

        <?php if (empty($extractedItems)): ?>
            <div class="card p-5 text-center">
                <div class="mb-3">
                    <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="#94a3b8" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                        <circle cx="12" cy="13" r="3"></circle>
                    </svg>
                </div>
                <h4 class="fw-bold text-dark">No Qualifications Extracted</h4>
                <p class="text-muted mb-4">No new qualification entries could be parsed from this document session.</p>
                <div>
                    <a href="<?= BASE_URL ?>/modules/module3-credentials/document-view.php?id=<?= $document['id'] ?>" class="btn btn-primary">
                        Return to Document
                    </a>
                </div>
            </div>
        <?php else: ?>
            <form action="" method="POST" id="extractionForm">
                <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrfToken()) ?>">
                <input type="hidden" name="document_id" value="<?= $document['id'] ?>">
                <input type="hidden" name="applicant_id" value="<?= $document['applicant_id'] ?>">

                <!-- Selection Toolbar -->
                <div class="extraction-toolbar">
                    <div class="d-flex align-items-center gap-2">
                        <button type="button" class="btn btn-outline-secondary btn-sm" onclick="selectAllExtractions(true)">
                            Select All
                        </button>
                        <button type="button" class="btn btn-outline-secondary btn-sm" onclick="selectAllExtractions(false)">
                            Deselect All
                        </button>
                    </div>
                    <span class="text-muted u-ex-59700b7741">
                        Check the boxes for records you wish to confirm and attach to the profile.
                    </span>
                </div>

                <!-- Extracted Items Cards List -->
                <div class="extraction-list">
                    <?php foreach ($extractedItems as $index => $item): ?>
                        <?php 
                            $isDup = !empty($item['is_duplicate']); 
                            $category = strtolower($item['category'] ?? 'education');
                        ?>
                        <div class="extraction-item-card <?= $isDup ? 'is-duplicate' : '' ?>" id="card-<?= $index ?>">
                            
                            <!-- Card Header -->
                            <div class="extraction-card-header">
                                <div class="extraction-header-left">
                                    <label class="extraction-checkbox-label">
                                        <input type="checkbox" name="qualifications[<?= $index ?>][include]" value="1" <?= $isDup ? '' : 'checked' ?> class="extraction-checkbox" onchange="toggleCardState(this)">
                                        <span>Include this record</span>
                                    </label>
                                    <span class="badge badge-neutral u-ex-5484b7796c">Item #<?= $index + 1 ?></span>
                                    <span class="badge status-approved u-ex-5484b7796c"><?= ucfirst(str_replace('_', ' ', $category)) ?></span>
                                </div>
                                <div class="extraction-header-right">
                                    <?php if ($isDup): ?>
                                        <span class="badge status-warning d-inline-flex align-items-center gap-1 u-ex-5484b7796c">
                                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"></path><line x1="12" y1="9" x2="12" y2="13"></line><line x1="12" y1="17" x2="12.01" y2="17"></line></svg>
                                            Potential Duplicate
                                        </span>
                                    <?php else: ?>
                                        <span class="badge status-verified d-inline-flex align-items-center gap-1 u-ex-5484b7796c">
                                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"></polyline></svg>
                                            New Entry
                                        </span>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <!-- Card Body / Form Inputs -->
                            <div class="extraction-card-body">
                                <?php if ($isDup): ?>
                                    <div class="alert alert-warning d-flex align-items-center gap-2 mb-3 py-2 px-3 u-ex-e513087f3e">
                                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="flex-shrink-0"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>
                                        <span><strong>Similar profile entry found:</strong> &ldquo;<?= htmlspecialchars($item['duplicate_match']) ?>&rdquo; (left unchecked to prevent duplicates).</span>
                                    </div>
                                <?php endif; ?>

                                <div class="extraction-grid-2">
                                    <div class="form-group">
                                        <label>Category</label>
                                        <select name="qualifications[<?= $index ?>][category]" class="form-control">
                                            <?php
                                            $categories = ['education', 'license', 'certification', 'training', 'teaching_experience', 'industry_experience', 'research', 'other'];
                                            foreach ($categories as $cat):
                                            ?>
                                                <option value="<?= $cat ?>" <?= ($item['category'] ?? '') === $cat ? 'selected' : '' ?>>
                                                    <?= ucfirst(str_replace('_', ' ', $cat)) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>

                                    <div class="form-group">
                                        <label>Title / Degree / Certification <span class="text-danger">*</span></label>
                                        <input type="text" name="qualifications[<?= $index ?>][title]" value="<?= htmlspecialchars($item['title'] ?? '') ?>" class="form-control" required placeholder="e.g. Bachelor of Science in Information Technology">
                                    </div>
                                </div>

                                <div class="form-group">
                                    <label>Institution / Issuing Body</label>
                                    <input type="text" name="qualifications[<?= $index ?>][institution]" value="<?= htmlspecialchars($item['institution'] ?? '') ?>" class="form-control" placeholder="e.g. University, Polytechnic, or Certifying Body">
                                </div>

                                <div class="form-group">
                                    <label>Description / Details</label>
                                    <textarea name="qualifications[<?= $index ?>][description]" class="form-control u-ex-e1d4803aaf" rows="2" placeholder="Relevant honors, details, or notes"><?= htmlspecialchars($item['description'] ?? '') ?></textarea>
                                </div>

                                <div class="extraction-grid-2">
                                    <div class="form-group">
                                        <label>Date Obtained</label>
                                        <input type="date" name="qualifications[<?= $index ?>][date_obtained]" value="<?= htmlspecialchars($item['date_obtained'] ?? '') ?>" class="form-control">
                                    </div>
                                    <div class="form-group">
                                        <label>Expiry Date (If applicable)</label>
                                        <input type="date" name="qualifications[<?= $index ?>][expiry_date]" value="<?= htmlspecialchars($item['expiry_date'] ?? '') ?>" class="form-control">
                                    </div>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <!-- Bottom Action Controls -->
                <div class="extraction-actions-footer">
                    <a href="<?= BASE_URL ?>/modules/module3-credentials/document-view.php?id=<?= $document['id'] ?>" class="btn btn-outline-secondary">
                        Cancel &amp; Return
                    </a>
                    <button type="submit" class="btn btn-primary d-inline-flex align-items-center gap-2">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <polyline points="20 6 9 17 4 12"></polyline>
                        </svg>
                        <span>Confirm &amp; Save Qualifications</span>
                    </button>
                </div>
            </form>
        <?php endif; ?>
    </div>
</main>

<script>
function toggleCardState(checkbox) {
    const card = checkbox.closest('.extraction-item-card');
    if (card) {
        if (checkbox.checked) {
            card.classList.remove('ex-duplicate-muted');
            card.classList.toggle('ex-duplicate-border', card.classList.contains('is-duplicate'));
        } else {
            card.classList.add('ex-duplicate-muted');
            card.classList.remove('ex-duplicate-border');
        }
    }
}

function selectAllExtractions(checked) {
    document.querySelectorAll('.extraction-checkbox').forEach(cb => {
        cb.checked = checked;
        toggleCardState(cb);
    });
}

document.addEventListener('DOMContentLoaded', function() {
    document.querySelectorAll('.extraction-checkbox').forEach(toggleCardState);
});
</script>

<?php include __DIR__ . '/../../app/views/layouts/footer.php'; ?>
