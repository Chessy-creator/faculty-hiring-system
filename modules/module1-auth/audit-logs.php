<?php
require_once __DIR__ . '/../../app/middleware/RoleMiddleware.php';
RoleMiddleware::allow('System Administrator');
require_once __DIR__ . '/../../app/models/AuditLog.php';

$e = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$validDate = static function ($value): string {
    if (!is_string($value)) return '';
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date && $date->format('Y-m-d') === $value ? $value : '';
};
$filters = [
    'user'=>substr(trim(is_string($_GET['user'] ?? null) ? $_GET['user'] : ''), 0, 100),
    'action'=>substr(trim(is_string($_GET['action'] ?? null) ? $_GET['action'] : ''), 0, 100),
    'from'=>$validDate($_GET['from'] ?? null), 'to'=>$validDate($_GET['to'] ?? null),
];
$page = max(1, min(100000, (int)(is_scalar($_GET['page'] ?? null) ? $_GET['page'] : 1))); 
$model = new AuditLog();
$error = '';
$total = 0;
$logs = [];
try {
    if (($_GET['export'] ?? '') === 'csv') {
        // Bounded export; avoid spreadsheet formula execution from log text.
        $export = $model->getFiltered($filters, 5000);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="fhs_audit_'.date('Ymd_His').'.csv"');
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Content-Type-Options: nosniff');
        $out = fopen('php://output', 'wb');
        fputcsv($out, ['Log ID','User','Action','Target','Record ID','Description','Recorded at']);
        foreach ($export as $row) {
            $cells = [$row['id'], $row['username'] ?? '', $row['action'], $row['table_name'] ?? '', $row['record_id'] ?? '', $row['description'] ?? '', $row['created_at']];
            foreach ($cells as &$cell) {
                $cell = preg_replace('/[\x00-\x1F\x7F]/u', ' ', (string)$cell) ?? '';
                if (preg_match('/^\\s*[=+@-]/u', $cell)) $cell = "'" . $cell;
            }
            unset($cell);
            fputcsv($out, $cells);
        }
        fclose($out);
        exit;
    }
    $total = $model->countFiltered($filters);
    $perPage = 30;
    $pages = max(1, (int)ceil($total/$perPage));
    $page = min($page, $pages);
    $logs = $model->getFiltered($filters, $perPage, ($page - 1)*$perPage);
} catch (Throwable $ignored) { $error = 'Audit records could not be loaded. Check the database connection.'; }
$query = static function (array $overrides = []) use ($filters): string {
    return http_build_query(array_filter(array_merge($filters, $overrides), static fn($v) => $v !== '' && $v !== null));
};
$pageTitle = 'Audit Logs';
$extraCss = ['technical-module.css', 'system-admin.css'];
require_once __DIR__ . '/../../app/views/layouts/header.php';
require_once __DIR__ . '/../../app/views/layouts/navbar.php';
require_once __DIR__ . '/../../app/views/layouts/sidebar.php';
?>
<main class="app-content tech-page tech-dashboard">
    <header class="tech-heading"><div><h1>Audit Logs</h1><p>Search recorded system actions by staff member, action and date. Audit data is read-only.</p></div>
        <a class="btn btn-outline-primary btn-sm" href="<?= $e(BASE_URL) ?>/modules/module1-auth/audit-logs.php?<?= $e($query(['export'=>'csv'])) ?>">Export CSV (up to 5,000)</a>
    </header>
    <?php if ($error): ?><p class="tech-message tech-message-error" role="alert"><?= $e($error) ?></p><?php endif; ?>
    <section class="tech-panel">
        <form class="tech-filter-form" method="get">
            <label>Staff username or name <input name="user" maxlength="100" value="<?= $e($filters['user']) ?>" placeholder="Search staff"></label>
            <label>Action <input name="action" maxlength="100" value="<?= $e($filters['action']) ?>" placeholder="e.g. LOGIN_SUCCESS"></label>
            <label>From <input type="date" name="from" value="<?= $e($filters['from']) ?>"></label>
            <label>To <input type="date" name="to" value="<?= $e($filters['to']) ?>"></label>
            <button class="btn btn-primary btn-sm" type="submit">Filter</button>
            <a class="btn btn-outline-primary btn-sm" href="<?= $e(BASE_URL) ?>/modules/module1-auth/audit-logs.php">Clear</a>
        </form>
        <p class="tech-help"><?= number_format($total) ?> matching event(s). Export is capped at the most recent 5,000 matches.</p>
        <div class="tech-table-scroll"><table class="tech-table tech-audit-table"><thead><tr><th>ID</th><th>Staff</th><th>Action</th><th>Target</th><th>Record</th><th>Description</th><th>Recorded at</th></tr></thead><tbody>
        <?php if (!$logs): ?><tr><td colspan="7">No matching audit records.</td></tr><?php endif; ?>
        <?php foreach ($logs as $log): ?>
            <tr><td>#<?= (int)$log['id'] ?></td>
                <td><?= $e(trim(($log['first_name'] ?? '').' '.($log['last_name'] ?? '')) ?: 'System / Guest') ?><small class="tech-cell-note"><?= $e($log['username'] ?? '') ?></small></td>
                <td><code><?= $e($log['action']) ?></code></td><td><?= $e($log['table_name'] ?? '—') ?></td><td><?= $log['record_id'] !== null ? '#'.(int)$log['record_id'] : '—' ?></td>
                <td><?= $e($log['description'] ?? '—') ?></td><td><?= $e($log['created_at']) ?></td></tr>
        <?php endforeach; ?>
        </tbody></table></div>
        <?php if (($pages ?? 1) > 1): ?>
        <nav class="tech-pagination" aria-label="Audit pages">
            <?php if ($page > 1): ?><a href="?<?= $e($query(['page'=>$page-1])) ?>">Previous</a><?php endif; ?>
            <span>Page <?= $page ?> of <?= $pages ?></span>
            <?php if ($page < $pages): ?><a href="?<?= $e($query(['page'=>$page+1])) ?>">Next</a><?php endif; ?>
        </nav>
        <?php endif; ?>
    </section>
</main>
<?php require_once __DIR__ . '/../../app/views/layouts/footer.php'; ?>
