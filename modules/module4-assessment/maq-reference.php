<?php
/** Read-only MAQ version reference; no assessment or configuration writes. */
require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/middleware/RoleMiddleware.php';
require_once __DIR__ . '/../../app/models/MAQ.php';
require_once __DIR__ . '/../../app/services/MaqSourceFileService.php';

RoleMiddleware::allow('HR', 'Program Head', 'Academic Head', 'School Administrator');
$e = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$versionId = filter_input(INPUT_GET, 'version_id', FILTER_VALIDATE_INT) ?: 0;
$maq = new MAQ();
$version = $versionId > 0 ? $maq->getVersionById($versionId) : null;
if (!$version || ($version['status'] === 'draft' && !hasRole('Academic Head'))) {
    http_response_code(404);
    exit('MAQ version not found.');
}
$sourceService = new MaqSourceFileService(Database::getConnection());
$sourceFile = $sourceService->getByVersion($versionId);

if (isset($_GET['download'])) {
    if ($_GET['download'] !== 'original' || !$sourceFile) {
        http_response_code(404);
        exit('Original MAQ workbook is unavailable.');
    }
    $path = $sourceService->getDownloadPath($versionId, $sourceFile);
    if (!$path) {
        http_response_code(404);
        exit('The stored MAQ workbook could not be found.');
    }
    $filename = (string)$sourceFile['original_filename'];
    $filename = preg_replace('/[^\x20-\x7E]/', '_', $filename) ?: 'MAQ-source.' . $sourceFile['file_extension'];
    $filename = str_replace(['"', '\\'], '_', $filename);
    session_write_close();
    header('Content-Type: ' . ($sourceFile['file_extension'] === 'xlsx'
        ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' : 'text/csv'));
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: private, no-store');
    readfile($path);
    exit;
}

// Only established pages can be used as return destinations; never accept an arbitrary URL.
$returnUrl = BASE_URL . '/modules/module4-assessment/assessment.php';
$returnLabel = 'Back to Assessments';
$origin = is_string($_GET['from'] ?? null) ? $_GET['from'] : '';
if ($origin === 'intake' && hasRole('HR')) {
    $intakeId = filter_input(INPUT_GET, 'intake_id', FILTER_VALIDATE_INT) ?: 0;
    if ($intakeId > 0) {
        $returnParams = ['id' => $intakeId];
        $sourceFile = $_GET['source_file'] ?? null;
        if (is_string($sourceFile) && preg_match('/\A(?:[1-9][0-9]*|other)\z/', $sourceFile)) {
            $returnParams['source_file'] = $sourceFile;
        }
        $returnUrl = BASE_URL . '/intake/index.php?' . http_build_query($returnParams, '', '&', PHP_QUERY_RFC3986) . '#review-maq';
        $returnLabel = 'Back to Applicant Intake';
    }
} elseif ($origin === 'assessment') {
    $applicationId = filter_input(INPUT_GET, 'application_id', FILTER_VALIDATE_INT) ?: 0;
    if ($applicationId > 0) {
        $returnUrl = BASE_URL . '/modules/module4-assessment/qualification-match.php?application_id=' . $applicationId;
        $returnLabel = 'Back to Qualification Assessment';
    }
} elseif (hasRole('Academic Head')) {
    $returnUrl = BASE_URL . '/modules/module8-admin/maq/maq-list.php';
    $returnLabel = 'Back to MAQ Management';
}

$subjects = $maq->getStructuredByVersion($versionId);
$pageTitle = 'MAQ Reference - ' . $version['version_name'];
$extraCss = ['maq-reference.css'];
require_once __DIR__ . '/../../app/views/layouts/header.php';
require_once __DIR__ . '/../../app/views/layouts/navbar.php';
require_once __DIR__ . '/../../app/views/layouts/sidebar.php';
?>
<main class="main-content">
    <div class="maq-ref-page">
        <a class="maq-ref-return" href="<?= $e($returnUrl) ?>">&larr; <?= $e($returnLabel) ?></a>
        <header class="maq-ref-header">
            <div>
                <span class="maq-ref-eyebrow">Read-only MAQ reference</span>
                <h1><?= $e($version['version_name']) ?></h1>
                <p>Version #<?= $versionId ?> &middot; <?= $e(ucfirst($version['status'])) ?><?php if (!empty($version['effective_date'])): ?> &middot; Effective <?= $e($version['effective_date']) ?><?php endif; ?></p>
            </div>
            <?php if ($sourceFile): ?>
                <a class="maq-ref-download" href="?version_id=<?= $versionId ?>&amp;download=original">Download original <?= strtoupper($e($sourceFile['file_extension'])) ?></a>
            <?php endif; ?>
        </header>
        <section class="maq-ref-info">
            <p>Showing the stored qualification requirements for this specific MAQ version. This is not an applicant assessment, and no records are changed.</p>
            <?php if ($sourceFile): ?>
                <p><strong>Original file:</strong> <?= $e($sourceFile['original_filename']) ?> &middot; Available through the download link above.</p>
            <?php else: ?>
                <p><strong>Original workbook unavailable:</strong> This version was created before original-file retention or entered manually. The imported MAQ requirements remain viewable below.</p>
                <?php if (hasRole('Academic Head')): ?>
                    <a class="maq-ref-small-link" href="<?= $e(BASE_URL) ?>/modules/module8-admin/maq/maq-attach.php?version_id=<?= $versionId ?>">Attach matching original MAQ file</a>
                <?php endif; ?>
            <?php endif; ?>
        </section>
        <h2 class="maq-ref-section-title">Qualification requirements <span>(<?= count($subjects) ?> subjects)</span></h2>
        <?php if (!$subjects): ?><p class="maq-ref-empty">No requirements have been configured for this version.</p><?php endif; ?>
        <?php foreach ($subjects as $subject): ?>
            <details class="maq-ref-subject">
                <summary>
                    <span><strong><?= $e($subject['subject_name']) ?></strong><small><?= $e($subject['department_name']) ?> &middot; <?= $e($subject['position_name']) ?></small></span>
                    <span class="maq-ref-expand"><span class="maq-ref-expand-closed">View requirements</span><span class="maq-ref-expand-open">Hide requirements</span></span>
                </summary>
                <div class="maq-ref-detail">
                    <h3>Qualification groups and accepted alternatives</h3>
                    <?php if (empty($subject['qualification_groups'])): ?><p>No qualification groups recorded.</p><?php endif; ?>
                    <?php foreach ($subject['qualification_groups'] as $group): ?>
                        <div class="maq-ref-group">
                            <h4><?= $e($group['group_name']) ?><?php if (!empty($group['group_code'])): ?> <span>(<?= $e($group['group_code']) ?>)</span><?php endif; ?></h4>
                            <?php if ($group['options']): ?>
                                <ul><?php foreach ($group['options'] as $option): ?><li><?= $e($option['qualification_name']) ?></li><?php endforeach; ?></ul>
                            <?php else: ?><p>No alternatives recorded.</p><?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                    <h3>Eligibility requirements</h3>
                    <?php if (!empty($subject['eligibility_requirements'])): ?>
                        <ul class="maq-ref-eligibility">
                            <?php foreach ($subject['eligibility_requirements'] as $requirement): ?>
                                <li><span><?= $e(ucfirst($requirement['requirement_type'])) ?></span><?= $e($requirement['requirement']) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php else: ?><p>No separate eligibility conditions recorded.</p><?php endif; ?>
                </div>
            </details>
        <?php endforeach; ?>
    </div>
</main>
<?php require_once __DIR__ . '/../../app/views/layouts/footer.php'; ?>
