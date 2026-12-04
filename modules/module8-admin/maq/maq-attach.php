<?php
/** Academic Head: attach the matching original workbook to an existing version. */
require_once __DIR__ . '/../../../app/config/app.php';
require_once __DIR__ . '/../../../app/config/database.php';
require_once __DIR__ . '/../../../app/middleware/RoleMiddleware.php';
require_once __DIR__ . '/../../../app/helpers/csrf.php';
require_once __DIR__ . '/../../../app/models/MAQ.php';
require_once __DIR__ . '/../../../app/models/AuditLog.php';
require_once __DIR__ . '/../../../app/services/MaqExcelImportService.php';
require_once __DIR__ . '/../../../app/services/MaqSourceFileService.php';

RoleMiddleware::allow('Academic Head');
$db = Database::getConnection();
$maq = new MAQ($db);
$sourceFiles = new MaqSourceFileService($db);
$versionId = (int)($_POST['version_id'] ?? $_GET['version_id'] ?? 0);
$version = $versionId > 0 ? $maq->getVersionById($versionId) : null;
if (!$version) { http_response_code(404); exit('MAQ version not found.'); }
$e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$error = null;
$existing = $sourceFiles->getByVersion($versionId);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken($_POST['_csrf'] ?? null);
    if ($existing) {
        $error = 'This MAQ version already has an original workbook. Its reference cannot be replaced.';
    } else {
        $staged = null;
        try {
            $file = $_FILES['excel_file'] ?? [];
            $sourceFiles->validateUpload($file);
            $parsed = (new MaqExcelImportService())->parseAndValidate((string)$file['tmp_name'], (string)$file['name']);
            if (isset($parsed['error']) || !empty($parsed['has_errors']) || empty($parsed['records'])) {
                throw new RuntimeException('Workbook could not be validated as a complete MAQ import. Check the file and retry.');
            }
            $structured = $maq->getStructuredByVersion($versionId);
            if (!$sourceFiles->sourceMatchesVersion($parsed['records'], $structured)) {
                throw new RuntimeException('This file does not match the subjects, accepted qualifications, and eligibility requirements stored in the selected MAQ version. No attachment was saved.');
            }
            $staged = $sourceFiles->stageUploadedFile($file);
            $db->beginTransaction();
            // Prevent a second attachment being inserted for the same version.
            $stmt = $db->prepare('SELECT id FROM maq_versions WHERE id = ? FOR UPDATE');
            $stmt->execute([$versionId]);
            if (!$stmt->fetchColumn() || $sourceFiles->getByVersion($versionId)) {
                throw new RuntimeException('This MAQ version is unavailable or already has an original workbook.');
            }
            $sourceFiles->attachPendingFile($versionId, $staged, (int)$_SESSION['user']['id']);
            $db->commit();
            $sourceFiles->markCommitted();
            $sourceFiles->discardPending($staged);
            (new AuditLog())->log((int)$_SESSION['user']['id'], 'ATTACH_MAQ_SOURCE', 'maq_versions', $versionId, 'Attached verified original workbook to existing MAQ version.');
            $_SESSION['flash_success'] = 'Original workbook attached to the MAQ version. Its requirements and status were not changed.';
            header('Location: ' . BASE_URL . '/modules/module8-admin/maq/maq-list.php');
            exit;
        } catch (Throwable $exception) {
            if ($db->inTransaction()) $db->rollBack();
            $sourceFiles->rollbackUncommittedFile();
            if ($staged !== null) $sourceFiles->discardPending($staged);
            $error = $exception->getMessage();
        }
    }
}
$pageTitle = 'Attach Original MAQ Source';
require_once __DIR__ . '/../../../app/views/layouts/header.php';
require_once __DIR__ . '/../../../app/views/layouts/navbar.php';
?>
<link rel="stylesheet" href="<?= $e(BASE_URL) ?>/public/assets/css/module8.css">
<div class="m8-layout">
    <?php require_once __DIR__ . '/../../../app/views/layouts/sidebar.php'; ?>
    <main class="m8-main-content">
        <div class="m8-header m8-flex-between">
            <div><h1>Attach Original MAQ File</h1><p class="m8-subtitle"><?= $e($version['version_name']) ?> &middot; Version #<?= $versionId ?></p></div>
            <a class="m8-btn m8-btn-secondary" href="<?= $e(BASE_URL) ?>/modules/module8-admin/maq/maq-list.php">&larr; Back to MAQ List</a>
        </div>
        <?php if ($error): ?><div class="m8-alert m8-alert-danger" role="alert"><?= $e($error) ?></div><?php endif; ?>
        <?php if ($existing): ?>
            <div class="m8-alert m8-alert-info">This MAQ version already has an original source. It cannot be overwritten.</div>
            <a class="m8-btn m8-btn-primary" href="<?= $e(BASE_URL) ?>/modules/module4-assessment/maq-reference.php?version_id=<?= $versionId ?>">View MAQ Reference</a>
        <?php else: ?>
            <div class="m8-card m8-form-container">
                <p class="m8-subtitle">Use this only for an existing version whose original workbook was not retained during import. The system validates that the uploaded file matches the saved MAQ structure. No qualification requirements will be re-imported or modified.</p>
                <form method="POST" enctype="multipart/form-data">
                    <input type="hidden" name="version_id" value="<?= $versionId ?>">
                    <input type="hidden" name="_csrf" value="<?= $e(csrfToken()) ?>">
                    <div class="m8-form-group"><label for="excel_file">Original MAQ workbook (.xlsx or .csv, up to 15 MB)</label><input type="file" name="excel_file" id="excel_file" class="m8-input" accept=".xlsx,.csv" required></div>
                    <div class="m8-form-actions"><button class="m8-btn m8-btn-primary" type="submit">Verify &amp; Attach Source File</button></div>
                </form>
            </div>
        <?php endif; ?>
    </main>
</div>
<?php require_once __DIR__ . '/../../../app/views/layouts/footer.php'; ?>
