<div class="notification-menu-header">
    <strong class="notification-heading">Notifications</strong>
    <?php if ($notificationCount > 0): ?><span class="notification-unread-count"><?= $notificationCount ?> unread</span><?php endif; ?>
</div>
<?php if (empty($recentNotifications)): ?>
    <div class="notification-empty">No notifications yet.</div>
<?php else: ?>
    <div class="notification-list">
        <?php foreach ($recentNotifications as $notification): ?>
            <a href="<?= htmlspecialchars(BASE_URL . '/modules/module1-auth/notifications.php?read=' . (int)$notification['id'] . (!empty($notification['target_url']) ? '&open=1' : '')) ?>" class="notification-item <?= (int)$notification['is_read'] === 0 ? 'is-unread' : '' ?>">
                <div class="notification-item-inner">
                    <?php if ((int)$notification['is_read'] === 0): ?><span class="notification-dot is-unread"></span><?php else: ?><span class="notification-dot"></span><?php endif; ?>
                    <div class="notification-copy">
                        <div class="notification-title"><?= htmlspecialchars($notification['title']) ?></div>
                        <div class="notification-message"><?= htmlspecialchars($notification['message']) ?></div>
                        <div class="notification-date"><?= htmlspecialchars(date('M d, Y · h:i A', strtotime($notification['created_at']))) ?></div>
                    </div>
                </div>
            </a>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
<div class="notification-menu-footer">
    <a href="<?= BASE_URL ?>/modules/module1-auth/notifications.php" class="notification-view-all">View all notifications</a>
</div>
