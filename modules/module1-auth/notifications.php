<?php
require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers/auth.php';
require_once __DIR__ . '/../../app/helpers/csrf.php';
require_once __DIR__ . '/../../app/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../../app/services/NotificationService.php';

AuthMiddleware::check();

$db = Database::getConnection();
$notificationService = new NotificationService($db);
$userId = getCurrentUserId() ?? 0;

// Read-only AJAX snapshot; keep the existing role, recipient and link checks.
if (($_GET['refresh'] ?? '') === '1') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, private');
    header('X-Content-Type-Options: nosniff');
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        header('Allow: GET');
        http_response_code(405);
        echo json_encode(['status' => 'error']);
        exit;
    }
    if ($userId <= 0 || hasRole('System Administrator', 'Developer')) {
        http_response_code(403);
        echo json_encode(['status' => 'error']);
        exit;
    }
    // Do not hold the session lock while loading/rendering notifications;
    // mailbox sync and normal HR actions can continue in parallel.
    session_write_close();
    $bufferLevel = ob_get_level();
    try {
        $notificationCount = $notificationService->getUnreadCount($userId);
        $recentNotifications = $notificationService->getRecentForUser($userId, 6);
        ob_start();
        include __DIR__ . '/../../app/views/components/notification-menu-content.php';
        $payload = [
            'status' => 'ok',
            'unread_count' => $notificationCount,
            'menu_html' => ob_get_clean(),
        ];
        if (($_GET['full'] ?? '') === '1') {
            $notifications = $notificationService->getForUser($userId, 100);
            ob_start();
            include __DIR__ . '/../../app/views/components/notification-page-list.php';
            $payload['page_html'] = ob_get_clean();
        }
        echo json_encode($payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    } catch (Throwable $error) {
        while (ob_get_level() > $bufferLevel) ob_end_clean();
        error_log('Notification refresh failed: ' . $error->getMessage());
        http_response_code(503);
        echo json_encode(['status' => 'error']);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken($_POST['_csrf_token'] ?? null);
    if (($_POST['action'] ?? '') === 'mark_all_read') {
        $notificationService->markAllRead($userId);
        $_SESSION['flash_success'] = 'All notifications marked as read.';
    }
    header('Location: ' . BASE_URL . '/modules/module1-auth/notifications.php');
    exit;
}

if (isset($_GET['read'])) {
    $notificationId = (int)$_GET['read'];
    // Legacy ?redirect= links are still recognized as an "open" request,
    // but the supplied URL is ignored: the destination is resolved from the
    // recipient-owned notification and the live workflow stage instead.
    $openRequested = (($_GET['open'] ?? '') === '1') || isset($_GET['redirect']);
    $destination = $notificationId > 0 && $openRequested
        ? $notificationService->getDestinationForNotification($notificationId, $userId)
        : null;
    if ($notificationId > 0) {
        $notificationService->markRead($notificationId, $userId);
    }
    header('Location: ' . ($destination ?? BASE_URL . '/modules/module1-auth/notifications.php'));
    exit;
}

$notifications = $notificationService->getForUser($userId, 100);
$unreadCount = $notificationService->getUnreadCount($userId);
$pageTitle = 'Notifications';

include __DIR__ . '/../../app/views/layouts/header.php';
include __DIR__ . '/../../app/views/layouts/navbar.php';
include __DIR__ . '/../../app/views/layouts/sidebar.php';
?>

<main class="main-content">
<div class="container-fluid">
    <div class="section-toolbar">
        <div>
            <h2><?= htmlspecialchars($pageTitle) ?></h2>
            <p class="u-ex-e7450540b5">Workflow updates assigned to your system role.</p>
        </div>
        <form method="post" class="u-ex-1169661891" id="fhsNotificationMarkAll" <?= $unreadCount > 0 ? '' : 'hidden' ?>>
                <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
                <input type="hidden" name="action" value="mark_all_read">
                <button type="submit" class="btn btn-secondary btn-sm">Mark all as read</button>
        </form>
    </div>

    <?php if (!empty($_SESSION['flash_success'])): ?>
        <div class="alert alert-success"><?= htmlspecialchars($_SESSION['flash_success']); unset($_SESSION['flash_success']); ?></div>
    <?php endif; ?>

    <div class="card u-ex-22a267439b" id="fhsNotificationPageList">
        <?php include __DIR__ . '/../../app/views/components/notification-page-list.php'; ?>
    </div>
</div>
</main>

<?php include __DIR__ . '/../../app/views/layouts/footer.php'; ?>
