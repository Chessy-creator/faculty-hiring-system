<?php
// modules/module8-admin/maq/maq-import.php
require_once __DIR__ . '/../../../app/config/app.php';
require_once __DIR__ . '/../../../app/config/database.php';
require_once __DIR__ . '/../../../app/helpers/auth.php';
require_once __DIR__ . '/../../../app/middleware/RoleMiddleware.php';
require_once __DIR__ . '/../../../app/models/MAQ.php';
require_once __DIR__ . '/../../../app/models/AuditLog.php';
require_once __DIR__ . '/../../../app/services/MaqExcelImportService.php';
require_once __DIR__ . '/../../../app/services/MaqSourceFileService.php';
require_once __DIR__ . '/../../../app/helpers/csrf.php';

RoleMiddleware::allow('Academic Head');

$maqModel       = new MAQ();
$auditModel     = new AuditLog();
$importService  = new MaqExcelImportService();
$sourceFiles = new MaqSourceFileService(Database::getConnection());

$step           = 1;
$parseResults   = null;
$errorMsg       = null;

// Handle Preview Step (Stage 1 POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_preview'])) {
    verifyCsrfToken($_POST['_csrf'] ?? null);
    if (isset($_SESSION['import_temp_data']['source_file'])) {
        $sourceFiles->discardPending($_SESSION['import_temp_data']['source_file']);
    }
    unset($_SESSION['import_temp_data']);
    $versionName   = trim($_POST['version_name'] ?? '');
    $effectiveDate = trim($_POST['effective_date'] ?? '');
    $description   = trim($_POST['description'] ?? '');

    if (empty($versionName)) {
        $errorMsg = "Version Name is required.";
    } elseif (!isset($_FILES['excel_file']) || $_FILES['excel_file']['error'] !== UPLOAD_ERR_OK) {
        $errorMsg = "Please select a valid Excel or CSV file to upload.";
    } else {
        try {
            $sourceFiles->validateUpload($_FILES['excel_file']);
            $parseResults = $importService->parseAndValidate($_FILES['excel_file']['tmp_name'], $_FILES['excel_file']['name']);
        } catch (Throwable $exception) {
            $parseResults = ['error' => $exception->getMessage()];
        }
        if (isset($parseResults['error'])) {
            $errorMsg = $parseResults['error'];
        } else {
            try {
                $stagedSource = $sourceFiles->stageUploadedFile($_FILES['excel_file']);
            } catch (Throwable $exception) {
                $errorMsg = $exception->getMessage();
            }
            if ($errorMsg === null) {
                $step = 2;
                $_SESSION['import_temp_data'] = [
                    'source_file'    => $stagedSource,
                    'version_name'   => $versionName,
                    'effective_date' => $effectiveDate,
                    'description'    => $description,
                    'records'        => $parseResults['records']
                ];
            }
        }
    }
}

// Handle Final Import Execution (Stage 2 POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_confirm_import'])) {
    verifyCsrfToken($_POST['_csrf'] ?? null);
    $tempData = $_SESSION['import_temp_data'] ?? null;

    if (!$tempData || empty($tempData['records'])) {
        $_SESSION['flash_error'] = "Import session expired. Please re-upload the file.";
        header('Location: ' . BASE_URL . '/modules/module8-admin/maq/maq-import.php');
        exit;
    }

    $hasInvalidRecords = false;
    foreach ($tempData['records'] as $rec) {
        $pendingPosition = $rec['position_create'] ?? null;
        $hasPendingPosition = is_array($pendingPosition)
            && (int)($pendingPosition['department_id'] ?? 0) > 0
            && trim((string)($pendingPosition['name'] ?? '')) !== '';
        if (($rec['status'] ?? '') !== 'valid' || (empty($rec['position_ids']) && !$hasPendingPosition)) {
            $hasInvalidRecords = true;
            break;
        }
    }

    if (!$hasInvalidRecords) {
        try {
            $sourceFiles->pendingPath($tempData['source_file'] ?? []);
        } catch (Throwable $exception) {
            $hasInvalidRecords = true;
            $errorMsg = $exception->getMessage();
        }
    }
    if ($hasInvalidRecords) {
        $errorMsg = $errorMsg ?: 'Import blocked because one or more rows are invalid. Re-upload a corrected file.';
        $step = 2;
        $parseResults = ['records' => $tempData['records'], 'has_errors' => true];
    } else {
        $result = $maqModel->importDraftVersion([
            'version_name'   => $tempData['version_name'],
            'description'    => $tempData['description'],
            'effective_date' => $tempData['effective_date']
        ], (int)$_SESSION['user']['id'], $tempData['records'],
           static function (int $versionId) use ($sourceFiles, $tempData): void {
               $sourceFiles->attachPendingFile($versionId, $tempData['source_file'], (int)$_SESSION['user']['id']);
           });
        if ($result) {
            $sourceFiles->markCommitted();
            $sourceFiles->discardPending($tempData['source_file']);
            $versionId = (int)$result['version_id'];
            $insertedCount = (int)$result['inserted_count'];
            $positionsCreated = (int)($result['positions_created'] ?? 0);
            $catalogSubjectsCreated = (int)($result['department_subjects_created'] ?? 0);
            $subjectLinksCreated = (int)($result['position_subject_links_created'] ?? 0);
            $auditModel->log($_SESSION['user']['id'], 'IMPORT_MAQ_EXCEL', 'maq_versions', $versionId, "Imported {$insertedCount} MAQ subjects, created {$positionsCreated} positions, {$catalogSubjectsCreated} department subjects, and {$subjectLinksCreated} position-subject links in MAQ version '{$tempData['version_name']}' with original workbook preserved");
            unset($_SESSION['import_temp_data']);
            $_SESSION['flash_success'] = "MAQ Version '{$tempData['version_name']}' imported: {$insertedCount} MAQ subjects, {$positionsCreated} new positions, {$catalogSubjectsCreated} new department subjects, and {$subjectLinksCreated} new subject links. Original workbook saved. Review credit units for new department subjects.";
            header('Location: ' . BASE_URL . '/modules/module8-admin/maq/maq-list.php');
            exit;
        }
        $sourceFiles->rollbackUncommittedFile();
        $errorMsg = 'Import failed. No partial MAQ version was saved. Ensure the MAQ source-file migration was imported and retry.';
        $step = 2;
        $parseResults = ['records' => $tempData['records'], 'has_errors' => false];
    }
}


$pageTitle = "Import MAQ from Excel - Academic Oversight";
require_once __DIR__ . '/../../../app/views/layouts/header.php';
require_once __DIR__ . '/../../../app/views/layouts/navbar.php';
?>

<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/module8.css">

<div class="m8-layout">
    <?php require_once __DIR__ . '/../../../app/views/layouts/sidebar.php'; ?>
    <main class="m8-main-content">
        <div class="m8-header m8-flex-between">
            <div>
                <h1>Import Structured MAQ from Excel</h1>
                <p class="m8-subtitle">Upload the MAQ matrix/catalog (.xlsx) or the legacy flat structured format (.csv/.xlsx).</p>
            </div>
            <a href="<?= BASE_URL ?>/modules/module8-admin/maq/maq-list.php" class="m8-btn m8-btn-secondary">&larr; Back to MAQ List</a>
        </div>

        <?php if (!empty($errorMsg)): ?>
            <div class="m8-alert m8-alert-danger"><?= htmlspecialchars($errorMsg) ?></div>
        <?php endif; ?>

        <?php if ($step === 1): ?>
            <!-- STEP 1: UPLOAD & VERSION DETAILS -->
            <div class="m8-card m8-form-container">
                <h3>Step 1: Version Details & File Upload</h3>
                <form method="POST" action="" enctype="multipart/form-data">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action_preview" value="1">

                    <div class="m8-form-group">
                        <label for="version_name">Target MAQ Version Name *</label>
                        <input type="text" id="version_name" name="version_name" required class="m8-input" placeholder="e.g., MAQ-2026-V1" value="<?= htmlspecialchars($_POST['version_name'] ?? '') ?>">
                    </div>

                    <div class="m8-form-group">
                        <label for="effective_date">Effective Date</label>
                        <input type="date" id="effective_date" name="effective_date" class="m8-input" value="<?= htmlspecialchars($_POST['effective_date'] ?? '') ?>">
                    </div>

                    <div class="m8-form-group">
                        <label for="description">Version Notes / Description</label>
                        <textarea id="description" name="description" rows="3" class="m8-input" placeholder="Imported from excel..."><?= htmlspecialchars($_POST['description'] ?? '') ?></textarea>
                    </div>

                    <div class="m8-alert m8-alert-info">
                        <strong>Matrix format:</strong> The importer reads the institutional hierarchy <strong>Position/Subject context → Academic Area → Qualification Group → Group Code → vertically listed Qualification Options</strong>. It also retains compatibility with the older flat format using <strong>Position, Subject/Course, Qualification Group, Qualification</strong> plus optional eligibility fields.
                    </div>

                    <div class="m8-form-group">
                        <label for="excel_file">Select Excel/CSV File * (.xlsx, .csv)</label>
                        <input type="file" id="excel_file" name="excel_file" accept=".xlsx,.csv" required class="m8-input">
                    </div>

                    <div class="m8-form-actions">
                        <button type="submit" class="m8-btn m8-btn-primary">Upload & Preview Records &rarr;</button>
                    </div>
                </form>
            </div>

        <?php elseif ($step === 2): ?>
            <!-- STEP 2: PREVIEW & VALIDATION RESULTS -->
            <div class="m8-card m8-mb-1">
                <h3>Step 2: Preview & Validation Results</h3>
                <p>Target Version: <strong><?= htmlspecialchars($_SESSION['import_temp_data']['version_name']) ?></strong></p>

                <?php if ($parseResults['has_errors']): ?>
                    <div class="m8-alert m8-alert-danger">
                        <strong>Validation Errors Found!</strong> Please resolve errors in your Excel file or remove invalid rows before importing.
                    </div>
                <?php else: ?>
                    <div class="m8-alert m8-alert-success">
                        All records are valid! Review the preview below and confirm import.
                    </div>
                <?php endif; ?>

                <?php
                // One line per unique position, not one per qualification option.
                $positionPreview = [];
                foreach ($_SESSION['import_temp_data']['records'] as $rec) {
                    if (($rec['status'] ?? '') !== 'valid') continue;
                    $department = trim((string)($rec['academic_area'] ?? ''));
                    $name = trim((string)($rec['position'] ?? ''));
                    $key = strtolower($department . '|' . $name);
                    $positionPreview[$key] = [
                        'department' => $department,
                        'name' => $name,
                        'create' => !empty($rec['position_create']),
                        'inactive' => !empty($rec['position_inactive'])
                    ];
                }
                $newPositionCount = count(array_filter($positionPreview, static fn(array $p): bool => $p['create']));
                ?>
                <?php if (!$parseResults['has_errors'] && $positionPreview): ?>
                    <div class="m8-alert m8-alert-info">
                        <strong>Positions and teaching subjects:</strong> <?= $newPositionCount ?> missing position(s) will be created after you confirm the import. Subjects from the MAQ will also be created or reused in the Department Teaching Subjects catalog and linked to their corresponding positions. Existing subject settings and faculty assignments will not be changed. New subjects start at 0.00 credit units; review their units after import.
                    </div>
                    <div class="m8-table-wrapper">
                        <table class="m8-table">
                            <thead><tr><th>Department</th><th>Faculty Position</th><th>Import Action</th></tr></thead>
                            <tbody>
                            <?php foreach ($positionPreview as $positionInfo): ?>
                                <tr>
                                    <td><?= htmlspecialchars($positionInfo['department'] !== '' ? $positionInfo['department'] : 'Not specified') ?></td>
                                    <td><?= htmlspecialchars($positionInfo['name']) ?></td>
                                    <td>
                                        <?php if ($positionInfo['create']): ?>
                                            <span class="m8-badge m8-badge-info">Create on import</span>
                                        <?php elseif ($positionInfo['inactive']): ?>
                                            <span class="m8-badge m8-badge-warning">Existing (inactive)</span>
                                        <?php else: ?>
                                            <span class="m8-badge m8-badge-success">Reuse existing</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>

                <div class="m8-table-wrapper">
                    <table class="m8-table">
                        <thead>
                            <tr>
                                <th>Row #</th>
                                <th>Position</th>
                                <th>Subject / Course</th>
                                <th>Academic Area</th>
                                <th>Qualification Group</th>
                                <th>Accepted Qualification</th>
                                <th>Eligibility</th>
                                <th>Type</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($_SESSION['import_temp_data']['records'] as $rec): ?>
                                <tr class="<?= $rec['status'] === 'invalid' ? 'm8-row-error' : '' ?>">
                                    <td><?= $rec['row_number'] ?></td>
                                    <td><?= htmlspecialchars($rec['position']) ?></td>
                                    <td><?= htmlspecialchars($rec['subject_name']) ?></td>
                                    <td><?= htmlspecialchars($rec['academic_area'] ?? '') ?></td>
                                    <td><?= htmlspecialchars($rec['group_name']) ?></td>
                                    <td><?= htmlspecialchars($rec['qualification_name']) ?></td>
                                    <td><?= htmlspecialchars($rec['eligibility_requirement'] ?? '') ?></td>
                                    <td><?= htmlspecialchars(ucfirst($rec['requirement_type'] ?? 'required')) ?></td>
                                    <td>
                                        <?php if ($rec['status'] === 'valid'): ?>
                                            <span class="m8-badge m8-badge-success">Valid</span>
                                        <?php else: ?>
                                            <span class="m8-badge m8-badge-danger">Invalid</span><br>
                                            <small class="m8-text-danger"><?= htmlspecialchars(implode(' ', $rec['errors'])) ?></small>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <form method="POST" action="" class="m8-mt-1">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action_confirm_import" value="1">
                    <div class="m8-form-actions">
                        <button type="submit" class="m8-btn m8-btn-success" <?= $parseResults['has_errors'] ? 'disabled' : '' ?>>Confirm & Save Import</button>
                        <a href="<?= BASE_URL ?>/modules/module8-admin/maq/maq-import.php" class="m8-btn m8-btn-secondary">Cancel / Re-upload</a>
                    </div>
                </form>
            </div>
        <?php endif; ?>
    </main>
</div>

<?php require_once __DIR__ . '/../../../app/views/layouts/footer.php'; ?>