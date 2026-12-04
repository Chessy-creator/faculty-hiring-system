<?php
require_once __DIR__ . '/../../app/services/AuthService.php';
require_once __DIR__ . '/../../app/helpers/permissions.php';
$loginUrl = BASE_URL . '/modules/module1-auth/login.php';
if (!fhsLocalDeveloperLoginEnabled()) { http_response_code(404); exit('Not found'); }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: '.$loginUrl); exit; }
// Never replace an existing authenticated account without an explicit sign-out.
if (isAuthenticated()) { header('Location: '.$loginUrl); exit; }
$csrf = (string)($_SESSION['developer_login_csrf'] ?? '');
if ($csrf === '' || !hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
    $_SESSION['flash_error'] = 'Invalid login request.';
    header('Location: '.$loginUrl); exit;
}
// Small session-based attempt limit; nothing is exposed outside localhost.
$rate = $_SESSION['developer_login_rate'] ?? ['start'=>time(), 'attempts'=>0];
if (time() - (int)$rate['start'] > 300) $rate = ['start'=>time(), 'attempts'=>0];
$rate['attempts']++;
$_SESSION['developer_login_rate'] = $rate;
if ($rate['attempts'] > 10) {
    $_SESSION['flash_error'] = 'Too many attempts. Try again after five minutes.';
    header('Location: '.$loginUrl); exit;
}
$username = trim((string)($_POST['username'] ?? ''));
$password = (string)($_POST['password'] ?? '');
try {
    $user = (new User())->findByUsername($username);
    // Preserve legacy local test sign-in for other roles. Only the dedicated
    // Developer test username is strictly bound to the Developer role.
    $developerTestAccount = strcasecmp($username, 'testuser.developer@institution.edu.ph') === 0;
    if (!$user || !(bool)$user['is_active'] || !empty($user['sso_provisioned'])
        || ($developerTestAccount && normalizeRoleName((string)$user['role_name']) !== 'developer')
        || !password_verify($password, (string)$user['password_hash'])) {
        $_SESSION['flash_error'] = 'Invalid developer credentials.';
        header('Location: '.$loginUrl); exit;
    }
    (new AuthService())->completeDeveloperLogin($user);
    header('Location: '.BASE_URL.'/public/index.php'); exit;
} catch (Throwable $e) {
    error_log('FHS developer login: '.$e->getMessage());
    $_SESSION['flash_error'] = 'Developer login failed.';
    header('Location: '.$loginUrl); exit;
}
