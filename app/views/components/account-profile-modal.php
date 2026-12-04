<?php
require_once __DIR__ . '/../../helpers/csrf.php';
?>
<div class="modal-backdrop fhs-account-overlay" id="fhsProfileDialog" role="presentation" aria-hidden="true" data-profile-endpoint="<?= htmlspecialchars(BASE_URL . '/modules/module1-auth/profile.php', ENT_QUOTES, 'UTF-8') ?>">
    <section class="modal-dialog fhs-account-dialog fhs-profile-dialog" role="dialog" aria-modal="true" aria-labelledby="fhsProfileTitle" tabindex="-1">
        <div class="modal-header">
            <h2 class="modal-title" id="fhsProfileTitle">My Profile</h2>
            <button type="button" class="modal-close-btn" data-fhs-dialog-close aria-label="Close profile">&times;</button>
        </div>
        <div class="modal-body">
            <div class="fhs-profile-message" role="status" aria-live="polite" hidden></div>
            <form id="fhsProfileForm" method="post" action="<?= htmlspecialchars(BASE_URL . '/modules/module1-auth/profile.php', ENT_QUOTES, 'UTF-8') ?>" autocomplete="off">
                <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="_modal" value="1">
                <input type="hidden" name="action" value="update_info">
                <div class="fhs-profile-grid">
                    <div class="form-group">
                        <label for="fhsFirstName">First Name *</label>
                        <input type="text" class="form-control" name="first_name" id="fhsFirstName" maxlength="100" required autocomplete="given-name">
                    </div>
                    <div class="form-group">
                        <label for="fhsLastName">Last Name *</label>
                        <input type="text" class="form-control" name="last_name" id="fhsLastName" maxlength="100" required autocomplete="family-name">
                    </div>
                    <div class="form-group">
                        <label for="fhsEmail">Registered Microsoft Email</label>
                        <input type="email" class="form-control" id="fhsEmail" readonly tabindex="-1">
                        <small>To change your sign-in email, contact HR.</small>
                    </div>
                    <div class="form-group">
                        <label for="fhsRole">Assigned Role</label>
                        <input type="text" class="form-control" id="fhsRole" readonly tabindex="-1">
                    </div>
                </div>
                <div class="fhs-profile-actions">
                    <button type="button" class="btn btn-secondary" data-fhs-dialog-close>Cancel</button>
                    <button type="submit" class="btn btn-primary">Save Profile</button>
                </div>
            </form>
            <div class="fhs-legacy-password" id="fhsLegacyPassword" hidden>
                <h3>Legacy FHS Password</h3>
                <p>Only needed to link an existing legacy account to Microsoft. New Microsoft-only staff accounts do not require this.</p>
                <form id="fhsLegacyPasswordForm" method="post" action="<?= htmlspecialchars(BASE_URL . '/modules/module1-auth/profile.php', ENT_QUOTES, 'UTF-8') ?>" autocomplete="off">
                    <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="_modal" value="1">
                    <input type="hidden" name="action" value="change_password">
                    <div class="form-group"><label for="fhsCurrentPassword">Current FHS Password</label><input type="password" class="form-control" name="current_password" id="fhsCurrentPassword" required autocomplete="current-password"></div>
                    <div class="form-group"><label for="fhsNewPassword">New FHS Password</label><input type="password" class="form-control" name="new_password" id="fhsNewPassword" required autocomplete="new-password"></div>
                    <div class="form-group"><label for="fhsConfirmPassword">Confirm New Password</label><input type="password" class="form-control" name="confirm_password" id="fhsConfirmPassword" required autocomplete="new-password"></div>
                    <div class="fhs-profile-actions"><button class="btn btn-primary" type="submit">Update Legacy Password</button></div>
                </form>
            </div>
        </div>
    </section>
</div>
