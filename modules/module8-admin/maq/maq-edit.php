<?php
// modules/module8-admin/maq/maq-edit.php
require_once __DIR__ . '/../../../app/config/app.php';
require_once __DIR__ . '/../../../app/config/database.php';
require_once __DIR__ . '/../../../app/helpers/auth.php';
require_once __DIR__ . '/../../../app/middleware/RoleMiddleware.php';
require_once __DIR__ . '/../../../app/models/MAQ.php';
require_once __DIR__ . '/../../../app/models/AuditLog.php';

RoleMiddleware::allow('Academic Head');

$maqModel   = new MAQ();
$auditModel = new AuditLog();

$id      = (int)($_GET['id'] ?? 0);
$version = $maqModel->getVersionById($id);

if (!$version || $version['status'] !== 'draft') {
    $_SESSION['flash_error'] = 'Only draft MAQ versions can be edited.';
    header('Location: ' . BASE_URL . '/modules/module8-admin/maq/maq-list.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $versionName   = trim($_POST['version_name'] ?? '');
    $description   = trim($_POST['description'] ?? '');
    $effectiveDate = trim($_POST['effective_date'] ?? '');

    if (empty($versionName)) {
        $_SESSION['flash_error'] = 'Version name is required.';
    } else {
        $updated = $maqModel->updateVersion($id, [
            'version_name'   => $versionName,
            'description'    => $description,
            'effective_date' => $effectiveDate
        ]);

        if ($updated) {
            $auditModel->log($_SESSION['user']['id'], 'UPDATE_MAQ_VERSION', 'maq_versions', $id, "Updated MAQ version: {$versionName}");
            $_SESSION['flash_success'] = 'MAQ version details updated successfully.';
            header('Location: ' . BASE_URL . '/modules/module8-admin/maq/maq-list.php');
            exit;
        } else {
            $_SESSION['flash_error'] = 'Failed to update MAQ version.';
        }
    }
}

$pageTitle = "Edit MAQ Version - Academic Oversight";
require_once __DIR__ . '/../../../app/views/layouts/header.php';
require_once __DIR__ . '/../../../app/views/layouts/navbar.php';
?>

<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/module8.css">

<div class="m8-layout">
    <?php require_once __DIR__ . '/../../../app/views/layouts/sidebar.php'; ?>
    <main class="m8-main-content">
        <div class="m8-header">
            <h1>Edit MAQ Version (Draft)</h1>
            <p class="m8-subtitle">Modify version information for <?= htmlspecialchars($version['version_name']) ?></p>
        </div>

        <?php if (isset($_SESSION['flash_error'])): ?>
            <div class="m8-alert m8-alert-danger"><?= htmlspecialchars($_SESSION['flash_error']); unset($_SESSION['flash_error']); ?></div>
        <?php endif; ?>

        <div class="m8-card m8-form-container">
            <form method="POST" action="">
                <div class="m8-form-group">
                    <label for="version_name">Version Name *</label>
                    <input type="text" id="version_name" name="version_name" required class="m8-input" value="<?= htmlspecialchars($version['version_name']) ?>">
                </div>

                <div class="m8-form-group">
                    <label for="effective_date">Effective Date</label>
                    <input type="date" id="effective_date" name="effective_date" class="m8-input" value="<?= htmlspecialchars($version['effective_date'] ?? '') ?>">
                </div>

                <div class="m8-form-group">
                    <label for="description">Description / Revision Notes</label>
                    <textarea id="description" name="description" rows="4" class="m8-input"><?= htmlspecialchars($version['description'] ?? '') ?></textarea>
                </div>

                <div class="m8-form-actions">
                    <button type="submit" class="m8-btn m8-btn-primary">Update Version Details</button>
                    <a href="<?= BASE_URL ?>/modules/module8-admin/maq/maq-list.php" class="m8-btn m8-btn-secondary">Cancel</a>
                </div>
            </form>
        </div>
    </main>
</div>

<?php require_once __DIR__ . '/../../../app/views/layouts/footer.php'; ?>