<?php
// app/views/layouts/footer.php
?>
    <footer class="app-footer">
        <p>&copy; <?= date('Y') ?> Faculty Hiring System &bull; Institutional Academic Portal &bull; Internal Use Only</p>
    </footer>
</div> <!-- .app-layout -->

<?php if (isAuthenticated()): ?>
<?php include __DIR__ . '/../components/account-profile-modal.php'; ?>
<?php include __DIR__ . '/../components/logout-confirmation.php'; ?>
<?php require_once __DIR__ . '/../../helpers/csrf.php'; ?>
<div id="fhs-session-heartbeat" hidden
     data-endpoint="<?= htmlspecialchars(BASE_URL . '/modules/module1-auth/session-heartbeat.php', ENT_QUOTES, 'UTF-8') ?>"
     data-login-url="<?= htmlspecialchars(BASE_URL . '/modules/module1-auth/login.php', ENT_QUOTES, 'UTF-8') ?>"
     data-csrf-token="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>"></div>
<script src="<?= BASE_URL ?>/public/assets/js/session-heartbeat.js?v=1" defer></script>
<?php endif; ?>

<?php if (!empty($fhsOutlookActivityEnabled)): ?>
<?php require_once __DIR__ . '/../../helpers/csrf.php'; ?>
<div id="fhs-outlook-activity-sync"
     data-endpoint="<?= htmlspecialchars(BASE_URL . '/outlook/activity-sync.php', ENT_QUOTES, 'UTF-8') ?>"
     data-csrf-token="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>"
     data-page="<?= str_ends_with($fhsScript, '/intake/index.php') ? 'intake' : 'other' ?>"
     data-intake-url="<?= htmlspecialchars(BASE_URL . '/intake/index.php', ENT_QUOTES, 'UTF-8') ?>"
     data-outlook-url="<?= htmlspecialchars(BASE_URL . '/outlook/index.php', ENT_QUOTES, 'UTF-8') ?>" hidden></div>
<div id="fhs-outlook-activity-notice" class="fhs-outlook-activity-notice" role="status" aria-live="polite" hidden>
    <p data-activity-message></p>
    <a data-activity-link href="<?= htmlspecialchars(BASE_URL . '/intake/index.php', ENT_QUOTES, 'UTF-8') ?>">Open Applicant Intake</a>
    <button type="button" data-activity-dismiss>Dismiss</button>
</div>
<script src="<?= BASE_URL ?>/public/assets/js/outlook-activity-sync.js?v=7" defer></script>
<?php endif; ?>
<?php if (isAuthenticated() && !hasRole('System Administrator', 'Developer')): ?>
<script src="<?= BASE_URL ?>/public/assets/js/notification-refresh.js?v=1" defer></script>
<?php endif; ?>
<script src="<?= BASE_URL ?>/public/assets/js/global.js"></script>
<script src="<?= BASE_URL ?>/public/assets/js/navigation-controls.js?v=<?= time() ?>"></script>
<script src="<?= BASE_URL ?>/public/assets/js/module1.js"></script>
<script src="<?= BASE_URL ?>/public/assets/js/account-dialogs.js?v=4" defer></script>
<script src="<?= BASE_URL ?>/public/assets/js/recruitment-schedule-picker.js?v=2" defer></script>



</body>
</html>