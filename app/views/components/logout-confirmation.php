<?php
require_once __DIR__ . '/../../helpers/csrf.php';
?>
<div class="modal-backdrop fhs-account-overlay" id="fhsLogoutDialog" role="presentation" aria-hidden="true">
    <section class="modal-dialog fhs-account-dialog fhs-logout-dialog" role="dialog" aria-modal="true" aria-labelledby="fhsLogoutTitle" tabindex="-1">
        <div class="modal-header">
            <h2 class="modal-title" id="fhsLogoutTitle">Confirm Logout</h2>
            <button type="button" class="modal-close-btn" data-fhs-dialog-close aria-label="Close logout confirmation">&times;</button>
        </div>
        <div class="modal-body">
            <p>Are you sure you want to log out of the Faculty Hiring System?</p>
        </div>
        <form method="post" action="<?= htmlspecialchars(BASE_URL . '/modules/module1-auth/logout.php', ENT_QUOTES, 'UTF-8') ?>" class="modal-footer">
            <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
            <button type="button" class="btn btn-secondary fhs-cancel-action" data-fhs-dialog-close>Cancel</button>
            <button type="submit" class="btn fhs-logout-confirm">Yes, Log Out</button>
        </form>
    </section>
</div>
