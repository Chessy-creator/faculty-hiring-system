<?php
// modules/module8-admin/maq/maq-list.php
require_once __DIR__ . '/../../../app/config/app.php';
require_once __DIR__ . '/../../../app/config/database.php';
require_once __DIR__ . '/../../../app/helpers/auth.php';
require_once __DIR__ . '/../../../app/middleware/RoleMiddleware.php';
require_once __DIR__ . '/../../../app/models/MAQ.php';
require_once __DIR__ . '/../../../app/services/MaqSourceFileService.php';

RoleMiddleware::allow('Academic Head');

$maqModel = new MAQ();
$versions = $maqModel->getAllVersions();
$sourceFiles = new MaqSourceFileService(Database::getConnection());
$sourceByVersion = [];
$sourceStorageReady = true;
try {
    foreach (Database::getConnection()->query('SELECT maq_version_id, file_extension FROM maq_source_files')->fetchAll(PDO::FETCH_ASSOC) as $source) {
        $sourceByVersion[(int)$source['maq_version_id']] = $source['file_extension'];
    }
} catch (PDOException $exception) {
    $sourceStorageReady = false;
}

$pageTitle = "MAQ Versions - Academic Oversight";
require_once __DIR__ . '/../../../app/views/layouts/header.php';
require_once __DIR__ . '/../../../app/views/layouts/navbar.php';
?>

<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/module8.css">

<div class="m8-layout">
    <?php require_once __DIR__ . '/../../../app/views/layouts/sidebar.php'; ?>
    <main class="m8-main-content">
        <div class="m8-header m8-flex-between">
            <div>
                <h1>Matrix of Academic Qualifications (MAQ)</h1>
                <p class="m8-subtitle">Maintain versioned, structured qualification matrix standards.</p>
            </div>
            <div class="m8-actions-cell">
                <a href="<?= BASE_URL ?>/modules/module8-admin/maq/maq-import.php" class="m8-btn m8-btn-secondary">Import Structured MAQ</a>
                <a href="<?= BASE_URL ?>/modules/module8-admin/maq/maq-create.php" class="m8-btn m8-btn-primary">+ Create New Version</a>
            </div>
        </div>

        <?php if (isset($_SESSION['flash_success'])): ?>
            <div class="m8-alert m8-alert-success"><?= htmlspecialchars($_SESSION['flash_success']); unset($_SESSION['flash_success']); ?></div>
        <?php endif; ?>

        <?php if (isset($_SESSION['flash_error'])): ?>
            <div class="m8-alert m8-alert-danger"><?= htmlspecialchars($_SESSION['flash_error']); unset($_SESSION['flash_error']); ?></div>
        <?php endif; ?>

        <?php if (!$sourceStorageReady): ?><div class="m8-alert m8-alert-info">MAQ original-file storage is not configured yet. Import the MAQ source-file database migration before using workbook attachments.</div><?php endif; ?>
        <div class="m8-card">
            <div class="m8-table-wrapper">
                <table class="m8-table">
                    <thead>
                        <tr>
                            <th>Version Name</th>
                            <th>Effective Date</th>
                            <th>Subject Count</th>
                            <th>Status</th>
                            <th>Created By</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($versions)): ?>
                            <tr><td colspan="6" class="m8-text-center">No MAQ versions defined yet.</td></tr>
                        <?php else: ?>
                            <?php foreach ($versions as $v): ?>
                                <tr>
                                    <td><strong><?= htmlspecialchars($v['version_name']) ?></strong></td>
                                    <td><?= htmlspecialchars($v['effective_date'] ?? 'N/A') ?></td>
                                    <td><span class="m8-badge m8-badge-neutral"><?= $v['subject_count'] ?> subjects</span></td>
                                    <td>
                                        <?php if ($v['status'] === 'active'): ?>
                                            <span class="m8-badge m8-badge-success">ACTIVE</span>
                                        <?php elseif ($v['status'] === 'draft'): ?>
                                            <span class="m8-badge m8-badge-warning">DRAFT</span>
                                        <?php else: ?>
                                            <span class="m8-badge m8-badge-muted">ARCHIVED</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= htmlspecialchars($v['creator_name']) ?></td>
                                    <td class="m8-actions-cell">
                                        <a href="<?= BASE_URL ?>/modules/module8-admin/maq/maq-criteria.php?version_id=<?= $v['id'] ?>" class="m8-btn-sm m8-btn-primary">Manage MAQ</a>
                                        <?php if ($sourceStorageReady): ?>
                                            <a href="<?= BASE_URL ?>/modules/module4-assessment/maq-reference.php?version_id=<?= (int)$v['id'] ?>" class="m8-btn-sm m8-btn-secondary">View Reference</a>
                                            <?php if (!isset($sourceByVersion[(int)$v['id']])): ?>
                                                <a href="<?= BASE_URL ?>/modules/module8-admin/maq/maq-attach.php?version_id=<?= (int)$v['id'] ?>" class="m8-btn-sm m8-btn-secondary">Attach Original</a>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                        
                                        <?php if ($v['status'] === 'draft'): ?>
                                            <a href="<?= BASE_URL ?>/modules/module8-admin/maq/maq-edit.php?id=<?= $v['id'] ?>" class="m8-btn-sm m8-btn-secondary">Edit</a>
                                            <form method="POST" action="<?= BASE_URL ?>/modules/module8-admin/maq/maq-status.php" class="u-ex-cccfa4560d" onsubmit="return confirm('Activating this version will automatically archive any currently active MAQ standard. Continue?');">
                                                <input type="hidden" name="id" value="<?= $v['id'] ?>">
                                                <input type="hidden" name="status" value="active">
                                                <button type="submit" class="m8-btn-sm m8-btn-success">Activate</button>
                                            </form>
                                        <?php elseif ($v['status'] === 'active'): ?>
                                            <form method="POST" action="<?= BASE_URL ?>/modules/module8-admin/maq/maq-status.php" class="u-ex-cccfa4560d" onsubmit="return confirm('Are you sure you want to archive this active MAQ version?');">
                                                <input type="hidden" name="id" value="<?= $v['id'] ?>">
                                                <input type="hidden" name="status" value="archived">
                                                <button type="submit" class="m8-btn-sm m8-btn-danger">Archive</button>
                                            </form>
                                        <?php elseif ($v['status'] === 'archived'): ?>
                                            <form method="POST" action="<?= BASE_URL ?>/modules/module8-admin/maq/maq-status.php" class="u-ex-cccfa4560d" onsubmit="return confirm('Re-activating this version will archive any currently active MAQ standard. Continue?');">
                                                <input type="hidden" name="id" value="<?= $v['id'] ?>">
                                                <input type="hidden" name="status" value="active">
                                                <button type="submit" class="m8-btn-sm m8-btn-success">Set Active</button>
                                            </form>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </main>
</div>

<?php require_once __DIR__ . '/../../../app/views/layouts/footer.php'; ?>