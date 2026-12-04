<?php
require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers/auth.php';
require_once __DIR__ . '/../../app/middleware/RoleMiddleware.php';
RoleMiddleware::allow('HR', 'Program Head', 'Academic Head', 'School Administrator');
require_once __DIR__ . '/../../app/models/Applicant.php';
require_once __DIR__ . '/../../app/helpers/access.php';
require_once __DIR__ . '/repository-categories.php';
$db = Database::getConnection();
$applicants = (new Applicant($db))->getAll();
// All four recruitment roles share read access to the applicant document directory.
// Editing and verification permissions remain HR-only in their respective endpoints.
$canManageDocuments = hasRole('HR');
$search = trim((string)($_GET['search'] ?? ''));
$stats = [];
$stmt = $db->query("SELECT applicant_id,COUNT(*) AS total,SUM(verification_status='verified') AS verified, MAX(created_at) AS recent FROM documents WHERE archived_at IS NULL GROUP BY applicant_id");
foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $stats[(int)$row['applicant_id']] = $row;
$visible = [];
foreach ($applicants as $app) {
    $haystack = ($app['full_name'] ?? ($app['first_name'].' '.$app['last_name'])).' '.($app['email'] ?? '').' '.(string)$app['id'];
    if ($search !== '' && stripos($haystack, $search) === false) continue;
    $visible[] = $app;
}
include __DIR__ . '/../../app/views/layouts/header.php';
include __DIR__ . '/../../app/views/layouts/navbar.php';
include __DIR__ . '/../../app/views/layouts/sidebar.php';
?>
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/module3.css">
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/buttons.css">
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/credentials-repository.css">
<main class="main-content"><div class="m3-container">
  <div class="m3-header-action repo-page-heading">
    <div>
      <h2>Applicant Credentials &amp; Documents</h2>
      <p class="m3-subtitle">Browse applicant folders to view and manage their official documents.</p>
    </div>
  </div>

  <form method="get" class="repo-search" role="search">
    <label for="repo-search">Find an applicant</label>
    <div class="repo-search-row">
      <input id="repo-search" class="m3-input" type="search" name="search" value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>" placeholder="Search name, email, or applicant ID">
      <button class="m3-btn m3-btn-primary" type="submit">Search</button>
      <a class="m3-btn m3-btn-outline" href="documents.php">Reset</a>
    </div>
  </form>

  <div class="repo-section-title repo-directory-heading">
    <h3>Applicant folders <span class="repo-list-count"><?= count($visible) ?></span></h3>
    <span class="repo-directory-hint"><?= count($applicants) ?> registered applicants · Open a folder to view documents</span>
  </div>
  <div class="repo-directory" aria-label="Applicant document repositories">
    <?php if (!$visible): ?>
      <div class="repo-empty">No registered applicants match your search.</div>
    <?php endif; ?>
    <?php foreach ($visible as $app):
      $id = (int)$app['id'];
      $stat = $stats[$id] ?? [];
      $total = (int)($stat['total'] ?? 0);
      $verified = (int)($stat['verified'] ?? 0);
    ?>
      <a class="repo-person" href="<?= BASE_URL ?>/modules/module3-credentials/applicant-repository.php?applicant_id=<?= $id ?>">
        <span class="repo-folder" aria-hidden="true"></span>
        <span class="repo-person-meta">
          <strong><?= htmlspecialchars($app['full_name'] ?? ($app['first_name'].' '.$app['last_name']), ENT_QUOTES, 'UTF-8') ?></strong>
          <small>Applicant #<?= $id ?><?= !empty($app['email']) ? ' · '.htmlspecialchars($app['email'], ENT_QUOTES, 'UTF-8') : '' ?></small>
        </span>
        <span class="repo-count"><strong><?= $total ?> <?= $total === 1 ? 'file' : 'files' ?></strong><small><?= $verified ?> verified</small></span>
        <span class="repo-chevron" aria-hidden="true">›</span>
      </a>
    <?php endforeach; ?>
  </div>
</div></main>
<?php include __DIR__ . '/../../app/views/layouts/footer.php'; ?>
