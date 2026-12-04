<?php
// modules/module8-admin/maq/maq-create.php
require_once __DIR__ . '/../../../app/config/app.php';
require_once __DIR__ . '/../../../app/config/database.php';
require_once __DIR__ . '/../../../app/helpers/auth.php';
require_once __DIR__ . '/../../../app/middleware/RoleMiddleware.php';
require_once __DIR__ . '/../../../app/models/MAQ.php';
require_once __DIR__ . '/../../../app/models/AuditLog.php';

RoleMiddleware::allow('Academic Head');

$maqModel   = new MAQ();
$auditModel = new AuditLog();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $versionName   = trim($_POST['version_name'] ?? '');
    $description   = trim($_POST['description'] ?? '');
    $effectiveDate = trim($_POST['effective_date'] ?? '');

    if (empty($versionName)) {
        $_SESSION['flash_error'] = 'Version name is required.';
    } else {
        $id = $maqModel->createVersion([
            'version_name'   => $versionName,
            'description'    => $description,
            'effective_date' => $effectiveDate
        ], $_SESSION['user']['id']);

        if ($id) {
            $auditModel->log($_SESSION['user']['id'], 'CREATE_MAQ_VERSION', 'maq_versions', (int)$id, "Created MAQ version: {$versionName}");
            $_SESSION['flash_success'] = 'MAQ version created successfully. Configure subjects and qualifications below.';
            header('Location: ' . BASE_URL . "/modules/module8-admin/maq/maq-criteria.php?version_id={$id}");
            exit;
        } else {
            $_SESSION['flash_error'] = 'Failed to create MAQ version. Name must be unique.';
        }
    }
}

$pageTitle = "Create MAQ Version - Academic Oversight";
require_once __DIR__ . '/../../../app/views/layouts/header.php';
require_once __DIR__ . '/../../../app/views/layouts/navbar.php';
?>

<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/module8.css">

<div class="m8-layout">
    <?php require_once __DIR__ . '/../../../app/views/layouts/sidebar.php'; ?>
    <main class="m8-main-content">
        <div class="m8-header">
            <h1>Create MAQ Version</h1>
            <p class="m8-subtitle">Create a new draft Matrix of Academic Qualifications.</p>
        </div>

        <?php if (isset($_SESSION['flash_error'])): ?>
            <div class="m8-alert m8-alert-danger"><?= htmlspecialchars($_SESSION['flash_error']); unset($_SESSION['flash_error']); ?></div>
        <?php endif; ?>

        <div class="m8-card m8-form-container">
            <form method="POST" action="">
                <div class="m8-form-group">
                    <label for="version_name">Version Name *</label>
                    <input type="text" id="version_name" name="version_name" required class="m8-input" placeholder="e.g., MAQ-2026-V1">
                </div>

                <div class="m8-form-group">
                    <label for="effective_date">Effective Date</label>
                    <input type="date" id="effective_date" name="effective_date" class="m8-input">
                </div>

                <div class="m8-form-group">
                    <label for="description">Description / Revision Notes</label>
                    <textarea id="description" name="description" rows="4" class="m8-input"></textarea>
                </div>

                <div class="m8-form-actions">
                    <button type="submit" class="m8-btn m8-btn-primary">Create Draft & Manage Structured MAQ</button>
                    <a href="<?= BASE_URL ?>/modules/module8-admin/maq/maq-list.php" class="m8-btn m8-btn-secondary">Cancel</a>
                </div>
            </form>
        </div>
    </main>
</div>

<?php require_once __DIR__ . '/../../../app/views/layouts/footer.php'; ?>