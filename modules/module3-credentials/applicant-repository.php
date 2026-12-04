<?php
require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers/auth.php';
require_once __DIR__ . '/../../app/middleware/RoleMiddleware.php';
RoleMiddleware::allow('HR', 'Program Head', 'Academic Head', 'School Administrator');
require_once __DIR__ . '/../../app/models/Applicant.php';
require_once __DIR__ . '/../../app/helpers/access.php';
require_once __DIR__ . '/../../app/models/Document.php';
require_once __DIR__ . '/repository-categories.php';
$db = Database::getConnection();
$applicantId=(int)($_GET['applicant_id']??0);
// The role middleware grants equal repository read access to all four recruitment roles.
// Do not apply hiring-stage/department filters here; those apply to workflow records.
$applicant=$applicantId>0?(new Applicant($db))->getById($applicantId):null;
if (!$applicant) { http_response_code(404); exit('Applicant not found.'); }
$canManageDocuments=hasRole('HR');
$documents=(new Document($db))->findByApplicantId($applicantId);
$archivedQuery=$db->prepare('SELECT * FROM documents WHERE applicant_id=? AND archived_at IS NOT NULL ORDER BY archived_at DESC');
$archivedQuery->execute([$applicantId]);$archivedDocuments=$archivedQuery->fetchAll(PDO::FETCH_ASSOC);
$categories=repositoryCategories();
$groups=array_fill_keys(array_keys($categories),[]);
$verified=0;
foreach($documents as $doc) {
    $groups[repositoryCategory((string)$doc['document_type'])][]=$doc;
    if($doc['verification_status']==='verified') $verified++;
}
$selected=(string)($_GET['category']??'');
if(!isset($categories[$selected]))$selected='';
include __DIR__ . '/../../app/views/layouts/header.php';
include __DIR__ . '/../../app/views/layouts/navbar.php';
include __DIR__ . '/../../app/views/layouts/sidebar.php';
?>
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/module3.css">
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/buttons.css">
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/credentials-repository.css">
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/document-requests.css?v=1">
<main class="main-content"><div class="m3-container">
  <div class="repo-back"><a href="<?= BASE_URL ?>/modules/module3-credentials/documents.php">← All applicant folders</a></div>
  <div class="m3-header-action repo-page-heading">
    <div>
      <h2><?= htmlspecialchars($applicant['full_name'], ENT_QUOTES, 'UTF-8') ?></h2>
      <p class="m3-subtitle">Applicant #<?= $applicantId ?> · Official Credentials Repository</p>
    </div>
    <?php if ($canManageDocuments): ?>
      <div class="document-request-header-actions">
        <a class="m3-btn m3-btn-primary" href="<?= BASE_URL ?>/modules/module3-credentials/document-upload.php?applicant_id=<?= $applicantId ?>">+ Add Document</a>
        <button type="button" class="m3-btn m3-btn-outline document-request-button" data-request-open="request-document-modal-official-<?= $applicantId ?>">✉ Request Document</button>
      </div>
    <?php endif; ?>
  </div>

  <div class="repo-metrics" aria-label="Document summary">
    <span class="repo-metric"><strong><?= count($documents) ?></strong><span>Total documents</span></span>
    <span class="repo-metric"><strong><?= $verified ?></strong><span>Verified</span></span>
    <span class="repo-metric"><strong><?= count($documents) - $verified ?></strong><span>Unverified</span></span>
  </div>

  <div class="repo-section-title repo-categories-heading">
    <div>
      <h3>Document folders</h3>
      <p class="repo-category-help">Select a folder to see its documents below.</p>
    </div>
    <a class="repo-view-all <?= $selected === '' ? 'repo-current' : '' ?>" href="?applicant_id=<?= $applicantId ?>#repo-documents" <?= $selected === '' ? 'aria-current="page"' : '' ?>>All documents</a>
  </div>
  <nav class="repo-categories" aria-label="Document categories">
    <?php foreach ($categories as $key => $label): ?>
      <a class="repo-category <?= $selected === $key ? 'repo-selected' : '' ?>" href="?applicant_id=<?= $applicantId ?>&amp;category=<?= urlencode($key) ?>#repo-documents" <?= $selected === $key ? 'aria-current="page"' : '' ?>>
        <span class="repo-folder" aria-hidden="true"></span>
        <span class="repo-category-text">
          <strong><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></strong>
          <small><?= count($groups[$key]) ?> <?= count($groups[$key]) === 1 ? 'file' : 'files' ?></small>
        </span>
      </a>
    <?php endforeach; ?>
  </nav>

  <div id="repo-documents" class="repo-section-title repo-documents-heading">
    <h3><?= $selected ? htmlspecialchars($categories[$selected], ENT_QUOTES, 'UTF-8') : 'All documents' ?> <span class="repo-list-count"><?= $selected ? count($groups[$selected]) : count($documents) ?></span></h3>
    <?php if ($selected): ?><a href="?applicant_id=<?= $applicantId ?>#repo-documents">Show all documents</a><?php endif; ?>
  </div>
  <div class="repo-table-wrap">
    <table class="m3-table">
      <thead><tr><th>Document</th><th>Category / Type</th><th>AI extraction</th><th>Verification</th><th>Added</th><th>Action</th></tr></thead>
      <tbody>
        <?php $shown = 0; foreach ($documents as $doc):
          if ($selected && repositoryCategory((string)$doc['document_type']) !== $selected) continue;
          $shown++;
        ?>
          <tr>
            <td class="repo-document-name"><?= htmlspecialchars($doc['display_filename'], ENT_QUOTES, 'UTF-8') ?></td>
            <td><?= htmlspecialchars($doc['document_type'], ENT_QUOTES, 'UTF-8') ?></td>
            <td><span class="status-badge status-<?= htmlspecialchars(statusClass($doc['extraction_status'])) ?>"><?= htmlspecialchars(statusLabel($doc['extraction_status'])) ?></span></td>
            <td><span class="status-badge status-<?= htmlspecialchars(statusClass(($doc['verification_status'] ?? '') === 'verified' ? 'verified' : 'unverified')) ?>"><?= htmlspecialchars(statusLabel(($doc['verification_status'] ?? '') === 'verified' ? 'verified' : 'unverified')) ?></span></td>
            <td><?= htmlspecialchars(date('M d, Y', strtotime($doc['created_at']))) ?></td>
            <td><a class="m3-btn m3-btn-sm m3-btn-outline" href="<?= BASE_URL ?>/modules/module3-credentials/document-view.php?id=<?= (int)$doc['id'] ?>">View Details</a></td>
          </tr>
        <?php endforeach; if (!$shown): ?>
          <tr><td colspan="6" class="m3-empty">No documents found here. Select another folder or add a document.</td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
  <?php
  $documentRequestScope='official';$documentRequestScopeId=$applicantId;
  $documentRequestFiles=$documents;$documentRequestCanEdit=$canManageDocuments;
  $documentRequestHeaderButton=true;
  include __DIR__.'/document-request-panel.php';
  ?>
  <section class="document-request-section" aria-labelledby="archived-documents-title">
    <div class="document-request-heading">
      <h3 id="archived-documents-title">Archived / Replaced Documents <span class="repo-list-count"><?= count($archivedDocuments) ?></span></h3>
    </div>
    <p class="document-request-help">Previous versions are retained here after HR verifies their replacements. Archived documents are read-only.</p>
    <?php if($archivedDocuments): ?>
      <div class="intake-table">
        <table class="document-request-table">
          <thead><tr><th>Document</th><th>Category / Type</th><th>Archived on</th><th>Action</th></tr></thead>
          <tbody>
            <?php foreach($archivedDocuments as $ad): ?>
              <tr>
                <td><?= htmlspecialchars((string)($ad['original_filename'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                <td><?= htmlspecialchars((string)($ad['document_type'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                <td><?= htmlspecialchars(date('M d, Y h:i A', strtotime((string)$ad['archived_at'])), ENT_QUOTES, 'UTF-8') ?></td>
                <td><a class="m3-btn m3-btn-sm m3-btn-outline" href="<?= BASE_URL ?>/modules/module3-credentials/document-view.php?id=<?= (int)$ad['id'] ?>">View Archived</a></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php else: ?>
      <p class="document-request-help">No archived documents yet.</p>
    <?php endif; ?>
  </section>
</div></main>
<script src="<?= BASE_URL ?>/public/assets/js/document-requests.js?v=1" defer></script>
<?php include __DIR__ . '/../../app/views/layouts/footer.php'; ?>
