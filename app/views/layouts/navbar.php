<?php
// app/views/layouts/navbar.php
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../services/NotificationService.php';
$currentUser = currentUser();
$notificationCount = 0;
$recentNotifications = [];
$isTechnicalAccount = hasRole('System Administrator', 'Developer');
if ($currentUser && !empty($currentUser['id']) && !$isTechnicalAccount) {
    $notificationService = new NotificationService(Database::getConnection());
    $notificationCount = $notificationService->getUnreadCount((int)$currentUser['id']);
    $recentNotifications = $notificationService->getRecentForUser((int)$currentUser['id'], 6);
}
$currentPageTitle = sanitize($pageTitle ?? 'Dashboard');
?>
<div class="app-layout">
<header class="app-navbar">
    <div class="d-flex align-items-center gap-3">
        <!-- Mobile Sidebar Toggle -->
        <button type="button" class="btn-icon sidebar-toggle-btn" id="sidebarToggleBtn" aria-label="Toggle Navigation" aria-expanded="false" aria-controls="appSidebar">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <line x1="3" y1="12" x2="21" y2="12"></line>
                <line x1="3" y1="6" x2="21" y2="6"></line>
                <line x1="3" y1="18" x2="21" y2="18"></line>
            </svg>
        </button>

        <!-- Breadcrumb / Section context (as in Sample UI) -->
        <nav class="breadcrumb-wrap" aria-label="Breadcrumb">
            <a href="<?= BASE_URL ?>/public/index.php"><?= APP_NAME ?></a>
            <span class="separator">/</span>
            <span class="current"><?= $currentPageTitle ?></span>
        </nav>
    </div>

    <div class="d-flex align-items-center gap-3">
        <?php
        require_once __DIR__ . '/../../services/WorkflowDatePolicy.php';
        $workflowTesting = WorkflowDatePolicy::state();
        if ($workflowTesting['testing_active']): ?>
            <span class="workflow-testing-alert" role="status" title="Scheduled date/time checks are temporarily suspended; other workflow restrictions remain active.">Testing mode · Date check off until <?= htmlspecialchars(date('M j, g:i A', strtotime($workflowTesting['until'])), ENT_QUOTES, 'UTF-8') ?></span>
        <?php endif; ?>
        <!-- Global Search Applicants Pill (restricted to recruitment roles) -->
        <?php if (!$isTechnicalAccount): ?>
        <form action="<?= BASE_URL ?>/modules/module2-profile/applicants.php" method="GET" class="search-pill-wrap">
            <svg class="search-pill-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="11" cy="11" r="8"></circle>
                <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
            </svg>
            <input type="text" name="search" class="search-pill-input" placeholder="Search applicants...">
        </form>

        <?php endif; ?>

        <!-- Internal System Notifications -->
        <?php if (!$isTechnicalAccount): ?>
        <div class="notification-area" data-notification-refresh-url="<?= htmlspecialchars(BASE_URL . '/modules/module1-auth/notifications.php?refresh=1', ENT_QUOTES, 'UTF-8') ?>">
            <button type="button" aria-label="Notifications" title="Notifications" id="notificationToggle" aria-expanded="false" aria-controls="notificationMenu" class="btn-icon notification-toggle">
                <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path>
                    <path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
                </svg>
                <?php if ($notificationCount > 0): ?>
                    <span class="notification-count"><?= $notificationCount > 99 ? '99+' : $notificationCount ?></span>
                <?php endif; ?>
            </button>
            <div id="notificationMenu" class="notification-menu" hidden>
                <?php include __DIR__ . '/../components/notification-menu-content.php'; ?>
            </div>
        </div>

        <?php endif; ?>

        <?php if ($currentUser): ?>
            <!-- Quick User role badge on topbar -->
            <button type="button" class="d-flex align-items-center gap-2 account-link fhs-navbar-profile-trigger" data-fhs-profile-open aria-haspopup="dialog" aria-controls="fhsProfileDialog" title="My Profile">
                <span class="badge badge-role"><?= sanitize($currentUser['role_name'] ?? 'User') ?></span>
            </button>
        <?php else: ?>
            <a href="<?= BASE_URL ?>/modules/module1-auth/login.php" class="btn btn-primary btn-sm">Log In</a>
        <?php endif; ?>
    </div>
</header>