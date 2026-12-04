<?php if (empty($notifications)): ?>
    <div class="u-ex-c02828d880">No notifications yet.</div>
<?php else: ?>
    <div>
        <?php foreach ($notifications as $notification): ?>
            <div class="notification-extracted-row <?= (int)$notification['is_read'] === 0 ? 'is-unread' : '' ?>">
                <div class="u-ex-4f5d432f94">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path><path d="M13.73 21a2 2 0 0 1-3.46 0"></path></svg>
                </div>
                <div class="u-ex-59eddc679e">
                    <div class="u-ex-8a84800a49">
                        <div class="u-ex-0baa1b40ae"><?= htmlspecialchars($notification['title']) ?><?php if ((int)$notification['is_read'] === 0): ?><span class="u-ex-437d866583"></span><?php endif; ?></div>
                        <span class="u-ex-a06623b0b8"><?= htmlspecialchars(date('M d, Y · h:i A', strtotime($notification['created_at']))) ?></span>
                    </div>
                    <div class="u-ex-f4e2bdb952"><?= nl2br(htmlspecialchars($notification['message'])) ?></div>
                    <div class="u-ex-d2c171b18b">
                        <?php if (!empty($notification['target_url'])): ?>
                            <a href="<?= htmlspecialchars(BASE_URL . '/modules/module1-auth/notifications.php?read=' . (int)$notification['id']) ?>" class="u-ex-4cc7b7d59b">Mark read</a>
                            <a href="<?= htmlspecialchars(BASE_URL . '/modules/module1-auth/notifications.php?read=' . (int)$notification['id'] . '&open=1') ?>" class="u-ex-25439412c0">Open related workflow</a>
                        <?php elseif ((int)$notification['is_read'] === 0): ?>
                            <a href="<?= htmlspecialchars(BASE_URL . '/modules/module1-auth/notifications.php?read=' . (int)$notification['id']) ?>" class="u-ex-ff7075e8fa">Mark read</a>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
