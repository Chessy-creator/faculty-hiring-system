<?php
require_once __DIR__ . '/../../app/middleware/RoleMiddleware.php';
RoleMiddleware::allow('Developer');
require_once __DIR__ . '/../../app/helpers/csrf.php';
require_once __DIR__ . '/../../app/models/AuditLog.php';
require_once __DIR__ . '/../../app/services/DatabaseBackupService.php';
require_once __DIR__ . '/../../app/services/DatabaseRestoreService.php';

$backupAllowed = DatabaseBackupService::exportAccessAllowed();
$restoreAllowed = DatabaseBackupService::localAccessAllowed();
$service = new DatabaseBackupService();
$restoreService = new DatabaseRestoreService();
$error = '';
$notice = '';
$userId = (int)($_SESSION['user']['id'] ?? 0);
$preview = $_SESSION['fhs_db_restore_preview'] ?? null;
if (!is_array($preview) || (int)($preview['expires'] ?? 0) < time() || (int)($preview['user_id'] ?? 0) !== $userId) {
    unset($_SESSION['fhs_db_restore_preview']);
    $preview = null;
}
$recentBackup = $_SESSION['fhs_db_restore_safety_backup'] ?? null;
if (!is_array($recentBackup) || (int)($recentBackup['created'] ?? 0) < time() - 1800 ||
    (int)($recentBackup['user_id'] ?? 0) !== $userId) {
    unset($_SESSION['fhs_db_restore_safety_backup']);
    $recentBackup = null;
}

/** Uploads are PHP-managed temporary files, not retained after each request. */
$getUploadedSql = static function (): string {
    $file = $_FILES['restore_sql'] ?? null;
    if (!is_array($file) || !isset($file['error']) || is_array($file['error'])) {
        throw new RuntimeException('Select a valid .sql file first. PHP uploads must be enabled.');
    }
    if ((int)$file['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException('SQL upload failed. Check upload_max_filesize and post_max_size in XAMPP php.ini.');
    }
    $name = $file['name'] ?? '';
    $path = $file['tmp_name'] ?? '';
    $size = (int)($file['size'] ?? 0);
    if (!is_string($name) || !preg_match('/^fhs_database_\d{8}_\d{6}_utc\.sql$/D', $name)
        || !is_string($path) || !is_uploaded_file($path) || $size < 250
        || $size > DatabaseRestoreService::MAX_IMPORT_BYTES) {
        throw new RuntimeException('Use a complete FHS-generated .sql backup (maximum 256 MiB).');
    }
    $root = realpath(__DIR__ . '/../..');
    $actual = realpath($path);
    if ($root === false || $actual === false ||
        str_starts_with(strtolower($actual), strtolower($root . DIRECTORY_SEPARATOR))) {
        throw new RuntimeException('Secure PHP upload temporary storage outside the website is required.');
    }
    return $path;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken(is_string($_POST['_csrf_token'] ?? null) ? $_POST['_csrf_token'] : null);
    if (!$backupAllowed) {
        http_response_code(403);
        exit('Database export requires an authenticated Developer session.');
    }
    $action = is_string($_POST['db_action'] ?? null) ? $_POST['db_action'] : 'backup';
    if ($action !== 'backup' && !$restoreAllowed) {
        // Never allow validation or restoration of a live/hosted database.
        http_response_code(403);
        exit('Database restoration is available only on local XAMPP.');
    }
    if ($action === 'backup') {
        $nonce = is_string($_POST['backup_nonce'] ?? null) ? $_POST['backup_nonce'] : '';
        $expected = (string)($_SESSION['fhs_db_backup_nonce'] ?? '');
        unset($_SESSION['fhs_db_backup_nonce']);
        if ($nonce === '' || $expected === '' || !hash_equals($expected, $nonce)) {
            $error = 'The backup request has expired. Reload and try again.';
        } elseif (($_POST['acknowledge'] ?? '') !== 'yes') {
            $error = 'Confirm that you will store the sensitive SQL backup securely.';
        } else {
            $export = null;
            try {
                $export = $service->generate();
                $details = 'tables=' . $export['tables'] . ';rows=' . $export['rows'] . ';bytes=' . $export['bytes'] . ';sha256=' . $export['sha256'];
                (new AuditLog())->log($userId, 'DB_BACKUP_GENERATED', 'audit_logs', null, $details);
                if ($restoreAllowed) {
                    $_SESSION['fhs_db_restore_safety_backup'] = [
                        'sha256' => $export['sha256'], 'created' => time(),
                        'user_id' => $userId, 'database' => $service->overview()['name'],
                    ];
                }
                session_write_close();
                header('Content-Type: application/sql; charset=utf-8');
                header('Content-Disposition: attachment; filename="' . $export['filename'] . '"');
                header('Content-Length: ' . $export['bytes']);
                header('Cache-Control: private, no-store, no-cache, must-revalidate');
                header('Pragma: no-cache');
                header('X-Content-Type-Options: nosniff');
                header('X-Robots-Tag: noindex, nofollow, noarchive');
                header('Referrer-Policy: no-referrer');
                fpassthru($export['stream']);
                fclose($export['stream']);
                exit;
            } catch (Throwable $exception) {
                if (is_array($export) && isset($export['stream']) && is_resource($export['stream'])) fclose($export['stream']);
                $error = ($exception instanceof RuntimeException && !($exception instanceof PDOException))
                    ? $exception->getMessage()
                    : 'The SQL export could not be completed. Existing data was not changed. Check PHP/MySQL permissions or hosting limits.';
                error_log('FHS database export failed: ' . get_class($exception) . ' (code ' . (string)$exception->getCode() . ').');
            }
        }
    } elseif ($action === 'validate') {
        try {
            $meta = $restoreService->validate($getUploadedSql());
            if (!$meta['registered']) {
                throw new RuntimeException('This backup is not recorded in FHS Backup Activity History. Restoration is blocked.');
            }
            $preview = array_merge($meta, [
                'nonce' => bin2hex(random_bytes(20)), 'expires' => time() + 900,
                'database' => $service->overview()['name'], 'user_id' => $userId,
            ]);
            $_SESSION['fhs_db_restore_preview'] = $preview;
            $notice = 'Backup validated. Review the information below, then select the SAME SQL file again to confirm restoration.';
        } catch (Throwable $exception) {
            unset($_SESSION['fhs_db_restore_preview']);
            $failedHash = (string)($hash ?? $preview['sha256'] ?? '');
            $preview = null;
            $error = $exception instanceof PDOException ? 'Unable to inspect the SQL backup against the database.' : $exception->getMessage();
        }
    } elseif ($action === 'restore') {
        // Consume the preview; never allow a stale POST to repeat a restore.
        unset($_SESSION['fhs_db_restore_preview']);
        try {
            if (!$preview || !hash_equals((string)($preview['nonce'] ?? ''), (string)($_POST['restore_nonce'] ?? ''))
                || (int)$preview['expires'] < time() || $preview['database'] !== $service->overview()['name']) {
                throw new RuntimeException('The restore preview has expired. Validate the SQL backup again.');
            }
            if (!$recentBackup || $recentBackup['database'] !== $preview['database']) {
                throw new RuntimeException('Download a fresh safety backup through this page before restoring. Refresh this page afterward.');
            }
            if (($_POST['confirm_database'] ?? '') !== $preview['database'] ||
                ($_POST['ack_backup'] ?? '') !== 'yes' || ($_POST['ack_files'] ?? '') !== 'yes') {
                throw new RuntimeException('Confirm the database name, the saved safety backup, and the document-storage warning.');
            }
            $path = $getUploadedSql();
            $hash = hash_file('sha256', $path);
            if (!is_string($hash) || !hash_equals((string)$preview['sha256'], $hash)) {
                throw new RuntimeException('The selected SQL file does not match the validated backup preview.');
            }
            if (function_exists('set_time_limit')) @set_time_limit(120);
            $result = $restoreService->restore($path, $preview['sha256']);
            $auditDescription = 'tables=' . $result['tables'] . ';rows=' . $result['rows'] .
                ';bytes=' . $result['bytes'] . ';sha256=' . $result['sha256'] .
                ';safety_sha256=' . $recentBackup['sha256'];
            // The restored snapshot may not contain the current Developer account.
            try {
                $db = Database::getConnection();
                $check = $db->prepare('SELECT 1 FROM users WHERE id=?');
                $check->execute([$userId]);
                $actor = $check->fetchColumn() !== false ? $userId : null;
                (new AuditLog())->log($actor, 'DB_RESTORE_COMPLETED', 'audit_logs', null, $auditDescription);
            } catch (Throwable $logFailure) {
                error_log('FHS restore succeeded but the audit record could not be written.');
            }
            // Avoid retaining authentication tied to an identity that was just replaced.
            $_SESSION = [];
            session_regenerate_id(true);
            session_write_close();
            header('Cache-Control: no-store, no-cache');
            header('Content-Type: text/html; charset=utf-8');
            $loginUrl = htmlspecialchars(BASE_URL . '/modules/module1-auth/login.php', ENT_QUOTES, 'UTF-8');
            echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Database restored</title></head>' .
                '<body><main><h1>Database records restored</h1><p>The SQL backup was restored into the existing matching schema. ' .
                'Your session was cleared for security. Sign in again and verify the restored records.</p>' .
                '<p>Uploaded documents in /storage were not restored.</p><p><a href="' . $loginUrl . '">Sign in to FHS</a></p></main></body></html>';
            exit;
        } catch (Throwable $exception) {
            $failedHash = (string)($hash ?? $preview['sha256'] ?? '');
            $preview = null;
            $error = $exception instanceof PDOException
                ? 'Restoration failed due to a database error. Transactional data changes should have rolled back; verify your database before retrying.'
                : $exception->getMessage();
            error_log('FHS database restoration did not complete; confirm local database state before retry.');
            try {
                (new AuditLog())->log($userId, 'DB_RESTORE_FAILED', 'audit_logs', null,
                    'status=failed;sha256=' . substr($failedHash, 0, 64));
            } catch (Throwable $ignored) { /* Logging must not hide the original failure. */ }
        }
    } else {
        http_response_code(400);
        $error = 'Unrecognized database maintenance action.';
    }
}

$overview = null;
$history = [];
$restoreHistory = [];
if ($backupAllowed) {
    try {
        $overview = $service->overview();
        $history = $service->history();
        if ($restoreAllowed) {
            $restoreHistory = $restoreService->history();
        }
    } catch (Throwable $ignored) {
        $error = $error ?: 'Unable to read database status or maintenance history. Verify the database connection.';
    }
}
$_SESSION['fhs_db_backup_nonce'] = bin2hex(random_bytes(16));
$pageTitle = 'Database Backup & Restore';
$extraCss = ['technical-module.css'];
require_once __DIR__ . '/../../app/views/layouts/header.php';
require_once __DIR__ . '/../../app/views/layouts/navbar.php';
require_once __DIR__ . '/../../app/views/layouts/sidebar.php';
$e = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
$size = static function (int $bytes): string {
    return $bytes >= 1048576 ? number_format($bytes / 1048576, 2) . ' MiB'
        : ($bytes >= 1024 ? number_format($bytes / 1024, 2) . ' KiB' : $bytes . ' bytes');
};
?>
<main class="app-content tech-page tech-dashboard">
    <header class="tech-heading"><div><h1>Database Backup &amp; Restore</h1><p>Developer-only SQL exports are available locally and on hosted deployments. Restoration remains local-only.</p></div></header>
    <?php if ($error !== ''): ?><p class="tech-message tech-message-error" role="alert"><?= $e($error) ?></p><?php endif; ?>
    <?php if ($notice !== ''): ?><p class="tech-message" role="status"><?= $e($notice) ?></p><?php endif; ?>
    <?php if (!$backupAllowed): ?>
        <section class="tech-panel"><h2>Developer access required</h2><p class="tech-help">Database exports require an authenticated Developer account.</p></section>
    <?php else: ?>
        <section class="tech-grid" aria-label="Database information">
            <article class="tech-card"><span class="tech-label">Connection</span><strong class="tech-value"><?= $overview ? 'Available' : 'Unavailable' ?></strong><small>Existing application PDO connection</small></article>
            <article class="tech-card"><span class="tech-label">Database</span><strong class="tech-value"><?= $e($overview['name'] ?? 'Not available') ?></strong><small>Selected database (not credentials)</small></article>
            <article class="tech-card"><span class="tech-label">Tables</span><strong class="tech-value"><?= $overview ? (int)$overview['table_count'] : '—' ?></strong><small>Base tables in current schema</small></article>
            <article class="tech-card"><span class="tech-label">Estimated Size</span><strong class="tech-value"><?= $overview ? $e($size($overview['estimated_bytes'])) : '—' ?></strong><small>MySQL table and index estimate</small></article>
        </section>
        <section class="tech-panel tech-section"><h2>1. Create a SQL Safety Backup</h2>
            <p class="tech-help">Download a fresh copy before any restore. Backups contain confidential applicant and authentication records. Generated SQL files are never kept permanently by FHS.</p>
            <form method="post" class="tech-form">
                <input type="hidden" name="_csrf_token" value="<?= $e(csrfToken()) ?>">
                <input type="hidden" name="db_action" value="backup">
                <input type="hidden" name="backup_nonce" value="<?= $e($_SESSION['fhs_db_backup_nonce']) ?>">
                <div class="tech-form-wide"><label><input type="checkbox" name="acknowledge" value="yes" required> I understand that this export contains sensitive information and will store it securely.</label></div>
                <div><button class="btn btn-primary" type="submit" <?= $overview ? '' : 'disabled' ?>>Generate &amp; Download SQL</button></div>
            </form>
            <?php if ($recentBackup && $overview && $recentBackup['database'] === $overview['name']): ?>
                <p class="tech-help"><span class="tech-status tech-status-ok">Recent safety backup generated</span> <?= $e(date('Y-m-d H:i:s', $recentBackup['created'])) ?>. Confirm that it was actually saved to your computer. Refresh after downloading before using the restore form.</p>
            <?php endif; ?>
            <p class="tech-help">SQL excludes resumes, PIS workbooks, and other documents under <code>/storage</code>. Keep a protected copy of those files separately.</p>
        </section>
        <?php if ($restoreAllowed): ?>
        <section class="tech-panel tech-section"><h2>2. Validate a Backup for Restoration</h2>
            <p class="tech-help">Only unmodified FHS-generated SQL files recorded in Backup Activity History are accepted. All tables must match the current database structure. Validation is read-only.</p>
            <form method="post" enctype="multipart/form-data" class="tech-form">
                <input type="hidden" name="_csrf_token" value="<?= $e(csrfToken()) ?>">
                <input type="hidden" name="db_action" value="validate">
                <div class="tech-form-wide"><label for="validate-sql">FHS SQL backup</label><input id="validate-sql" type="file" name="restore_sql" accept=".sql" required></div>
                <div><button class="btn btn-primary" type="submit" <?= $overview ? '' : 'disabled' ?>>Validate Backup</button></div>
            </form>
            <p class="tech-help">Maximum: 256 MiB, with an 8 MiB limit per SQL row. PHP upload_max_filesize / post_max_size must also accommodate the file. A backup created under a different schema must be imported into an isolated database using phpMyAdmin.</p>
        </section>
        <?php if ($preview && $overview && $preview['database'] === $overview['name']): ?>
            <section class="tech-panel tech-section tech-restore-panel"><h2>3. Review &amp; Confirm Restoration</h2>
                <p class="tech-message tech-message-error"><strong>Warning:</strong> Restoring replaces all current table RECORDS with the selected backup's records. Tables are not dropped or rebuilt. Changes made after the backup will be lost. Close other FHS sessions before proceeding.</p>
                <dl class="tech-details">
                    <div><dt>Target database</dt><dd><?= $e($preview['database']) ?></dd></div>
                    <div><dt>Backup created (UTC)</dt><dd><?= $e($preview['generated_utc']) ?></dd></div>
                    <div><dt>Backup tables / rows</dt><dd><?= (int)$preview['tables'] ?> / <?= (int)$preview['rows'] ?></dd></div>
                    <div><dt>SQL size</dt><dd><?= $e($size($preview['bytes'])) ?></dd></div>
                    <div><dt>SHA-256</dt><dd><code><?= $e($preview['sha256']) ?></code></dd></div>
                    <div><dt>Backup history</dt><dd><span class="tech-status tech-status-ok">Checksum recorded</span></dd></div>
                    <div><dt>Fresh safety backup</dt><dd><?php if ($recentBackup && $recentBackup['database'] === $preview['database']): ?><span class="tech-status tech-status-ok">Generated; confirm download</span><?php else: ?><span class="tech-status tech-status-warning">Not yet generated — download one above</span><?php endif; ?></dd></div>
                </dl>
                <form method="post" enctype="multipart/form-data" class="tech-form tech-restore-form">
                    <input type="hidden" name="_csrf_token" value="<?= $e(csrfToken()) ?>">
                    <input type="hidden" name="db_action" value="restore">
                    <input type="hidden" name="restore_nonce" value="<?= $e($preview['nonce']) ?>">
                    <div class="tech-form-wide"><label for="restore-sql">Select the SAME SQL backup again</label><input id="restore-sql" type="file" name="restore_sql" accept=".sql" required></div>
                    <div class="tech-form-wide"><label for="confirm-database">Type the target database name exactly to confirm</label><input id="confirm-database" name="confirm_database" type="text" placeholder="<?= $e($preview['database']) ?>" autocomplete="off" required></div>
                    <div class="tech-form-wide"><label><input type="checkbox" name="ack_backup" value="yes" required> I have downloaded and securely saved a fresh safety backup of the current database.</label></div>
                    <div class="tech-form-wide"><label><input type="checkbox" name="ack_files" value="yes" required> I understand that SQL restoration does not restore document files or guarantee external Outlook/Graph state.</label></div>
                    <div><button class="btn btn-danger" type="submit" <?= $recentBackup ? '' : 'disabled' ?>>Restore Database Records</button></div>
                </form>
                <p class="tech-help">The preview expires after 15 minutes. A fresh safety backup remains valid for this confirmation for 30 minutes. On success the current session is cleared and you must sign in again.</p>
            </section>
        <?php endif; ?>
        <?php else: ?>
        <section class="tech-panel tech-section"><h2>Restoration restricted to local XAMPP</h2><p class="tech-help">Live hosting supports SQL export only. To restore a production database, use the hosting provider's protected administration tools after creating a separate safety backup and checking the import procedure.</p></section>
        <?php endif; ?>
        <section class="tech-panel"><h2>Backup Activity History</h2>
            <p class="tech-help">A record of generated exports, not archived backup files. Compare the downloaded file's SHA-256 checksum with the listed hash.</p>
            <div class="tech-table-scroll"><table class="tech-table"><thead><tr><th>Generated At</th><th>Developer</th><th>Tables / Rows</th><th>SQL Size</th><th>SHA-256</th></tr></thead><tbody>
                <?php if (!$history): ?><tr><td colspan="5">No database backups have been generated yet.</td></tr><?php endif; ?>
                <?php foreach ($history as $item): ?><tr><td><?= $e($item['created_at']) ?></td><td><?= $e($item['actor']) ?></td><td><?= (int)$item['tables'] ?> / <?= (int)$item['rows'] ?></td><td><?= $e($size($item['bytes'])) ?></td><td><code><?= $e($item['sha256']) ?></code></td></tr><?php endforeach; ?>
            </tbody></table></div>
        </section>
        <?php if ($restoreAllowed): ?>
        <section class="tech-panel"><h2>Restoration Activity History</h2>
            <div class="tech-table-scroll"><table class="tech-table"><thead><tr><th>Time</th><th>Outcome</th><th>Developer</th><th>Details</th></tr></thead><tbody>
                <?php if (!$restoreHistory): ?><tr><td colspan="4">No restoration attempts recorded yet.</td></tr><?php endif; ?>
                <?php foreach ($restoreHistory as $entry): ?><tr><td><?= $e($entry['created_at']) ?></td><td><span class="tech-status <?= $entry['action'] === 'DB_RESTORE_COMPLETED' ? 'tech-status-ok' : 'tech-status-error' ?>"><?= $entry['action'] === 'DB_RESTORE_COMPLETED' ? 'Completed' : 'Failed' ?></span></td><td><?= $e(trim(($entry['first_name'] ?? '') . ' ' . ($entry['last_name'] ?? '')) ?: 'Former user') ?></td><td><code><?= $e($entry['description']) ?></code></td></tr><?php endforeach; ?>
            </tbody></table></div>
        </section>
        <?php endif; ?>
    <?php endif; ?>
</main>
<?php require_once __DIR__ . '/../../app/views/layouts/footer.php'; ?>
