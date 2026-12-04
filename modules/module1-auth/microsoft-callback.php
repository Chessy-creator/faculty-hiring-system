<?php
/**
 * FHS Microsoft SSO callback.
 * Keep OAuth/OIDC validation in MicrosoftSSO and require HR's existing identity
 * approval. Never reuse an inactive account's Microsoft identity or assign a
 * new role from an email claim.
 */
require_once __DIR__ . '/../../app/services/TechnicalHealthService.php';
require_once __DIR__ . '/../../app/services/MicrosoftSSO.php';
require_once __DIR__ . '/../../app/services/AuthService.php';
require_once __DIR__ . '/../../app/helpers/permissions.php';

$stage = 'start';
try {
    if (isAuthenticated()) {
        header('Location: ' . BASE_URL . '/public/index.php');
        exit;
    }
    if (isset($_GET['error'])) {
        throw new RuntimeException('Microsoft sign-in was cancelled or declined.');
    }

    $stage = 'microsoft_verification';
    $identity = MicrosoftSSO::finish();

    $stage = 'linked_identity_lookup';
    $model = new User();
    $linkedUser = $model->findByMicrosoftIdentity($identity['tenant'], $identity['subject']);
    if ($linkedUser) {
        // Previously this fell through to a generic "callback failed" message.
        if (!(bool)$linkedUser['is_active']) {
            throw new RuntimeException('FHS_SSO_LINKED_ACCOUNT_INACTIVE');
        }
        $stage = 'session';
        (new AuthService())->completeMicrosoftLogin($linkedUser);
        header('Location: ' . BASE_URL . '/public/index.php');
        exit;
    }

    $stage = 'registration_lookup';
    $user = $model->findUniqueByEmail($identity['email']);
    if (!$user) {
        throw new RuntimeException('FHS_SSO_EMAIL_NOT_REGISTERED');
    }
    if (!(bool)$user['is_active']) {
        throw new RuntimeException('FHS_SSO_EMAIL_ACCOUNT_INACTIVE');
    }
    if ($model->hasMicrosoftIdentity((int)$user['id'])) {
        throw new RuntimeException('FHS_SSO_ACCOUNT_ALREADY_LINKED');
    }

    if (!empty($user['sso_provisioned'])) {
        $stage = 'identity_approval_request';
        // Microsoft email claims are not authentication or role authorization.
        // HR must verify and approve the tenant+subject before first access.
        $model->requestMicrosoftIdentity(
            (int)$user['id'],
            $identity['tenant'],
            $identity['subject'],
            $identity['email']
        );
        $_SESSION['flash_success'] = 'Microsoft sign-in confirmed. Your identity is awaiting HR verification. Once approved, sign in with Microsoft again.';
        header('Location: ' . BASE_URL . '/modules/module1-auth/login.php');
        exit;
    }

    // Preserve the original one-time password link for legacy, unlinked staff.
    $stage = 'legacy_link';
    $_SESSION['ms_link'] = [
        'uid' => (int)$user['id'],
        'tenant' => $identity['tenant'],
        'subject' => $identity['subject'],
        'time' => time(),
        'attempts' => 0,
    ];
    header('Location: ' . BASE_URL . '/modules/module1-auth/microsoft-link.php');
    exit;
} catch (Throwable $e) {
    $reason = $e->getMessage();
    $messages = [
        'FHS_SSO_LINKED_ACCOUNT_INACTIVE' => 'This Microsoft identity is still linked to an inactive FHS account. Ask HR to verify and release the old link before registering it for a different role.',
        'FHS_SSO_EMAIL_NOT_REGISTERED' => 'Microsoft sign-in succeeded, but this Microsoft email is not registered in FHS. Ask HR to register the exact Microsoft email and its correct role first.',
        'FHS_SSO_EMAIL_ACCOUNT_INACTIVE' => 'This Microsoft email is still assigned to an inactive FHS account. Ask HR to resolve the old registration before creating a new one.',
        'FHS_SSO_ACCOUNT_ALREADY_LINKED' => 'This FHS account is already linked to a different Microsoft identity. Ask HR to verify its existing link; it will not be replaced automatically.',
        'Your Microsoft identity has not been provisioned for FHS. Contact your system administrator.' => 'Microsoft sign-in succeeded, but no eligible active FHS registration was found. Ask HR to check the exact registered Microsoft email.',
        'A different Microsoft identity is already awaiting approval for this account.' => 'Another Microsoft identity request is awaiting HR approval for this account. Ask HR to review or reject the old request before trying again.',
        'This FHS account is inactive.' => 'This Microsoft identity is linked to an inactive FHS account. Contact HR before trying to register the identity again.',
        'Sign-in session expired. Please try again.' => 'Microsoft sign-in session expired or the session cookie was lost. Start sign-in again in the same browser window.',
        'Microsoft did not return a sign-in code.' => 'Microsoft did not return a valid sign-in response. Start Microsoft sign-in again.',
        'Microsoft sign-in was cancelled or declined.' => 'Microsoft sign-in was cancelled or declined.',
        'Microsoft authentication service could not be reached.' => 'FHS could not complete Microsoft verification. Check the PHP error log and Microsoft app settings, then try again.',
        'Microsoft login is not configured. Contact the system administrator.' => 'Microsoft SSO configuration is incomplete. Ask the administrator to check the configured client ID, secret and callback URL.',
        'PHP cURL extension is required.' => 'Microsoft SSO requires the PHP cURL extension. Ask the administrator to enable it.',
        'Microsoft identity token signature could not be verified.' => 'Microsoft identity verification failed. Start a new sign-in; if it persists, check the PHP error log.',
        'Microsoft identity token verification failed.' => 'Microsoft identity verification failed. Start a new sign-in; if it persists, check the PHP error log.',
        'Invalid Microsoft token issuer.' => 'Microsoft identity verification failed. Start a new sign-in; if it persists, check the PHP error log.',
        'Invalid identity token.' => 'Microsoft returned an invalid identity response. Retry Microsoft sign-in.',
        'Unsupported identity token.' => 'Microsoft returned an unsupported identity response. Ask the administrator to check Microsoft SSO configuration.',
        'Microsoft account identifier missing.' => 'Microsoft did not supply a valid account identifier. Ask the administrator to check the Microsoft SSO setup.',
    ];

    // Do not display raw SQL errors, tokens, tenant/subject IDs, or stack traces.
    if (isset($messages[$reason])) {
        $_SESSION['flash_error'] = $messages[$reason];
    } elseif ($e instanceof PDOException) {
        $_SESSION['flash_error'] = 'FHS could not verify the account against the database (SSO-DB). Check the PHP error log; no identity link was created.';
    } else {
        $safeStage = in_array($stage, [
            'start', 'microsoft_verification', 'linked_identity_lookup',
            'registration_lookup', 'identity_approval_request', 'session', 'legacy_link',
        ], true) ? $stage : 'unknown';
        $_SESSION['flash_error'] = 'Microsoft sign-in could not complete (SSO-' . strtoupper($safeStage) . '). Check the FHS SSO callback entry in the PHP error log.';
    }
    error_log('FHS SSO callback [' . $stage . '] ' . get_class($e) . ': ' . $reason);
    TechnicalHealthService::recordEvent('microsoft_sso', 'SSO_CALLBACK_FAILED', $e instanceof PDOException ? $e : (string)$_SESSION['flash_error']);
    header('Location: ' . BASE_URL . '/modules/module1-auth/login.php');
    exit;
}
