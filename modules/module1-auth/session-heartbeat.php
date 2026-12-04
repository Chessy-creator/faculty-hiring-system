<?php
// Session-only endpoint. Never signs in, renews Microsoft tokens, or alters roles.
require_once __DIR__ . '/../../app/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../../app/helpers/csrf.php';
require_once __DIR__ . '/../../app/services/SessionInactivityGuard.php';
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST'); http_response_code(405); exit;
}
if (!isAuthenticated()) { http_response_code(401); exit; }
AuthMiddleware::check();
$token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
verifyCsrfToken(is_string($token) ? $token : null);
if (($_POST['activity'] ?? '') === '1') SessionInactivityGuard::recordActivity();
// During a valid bypass explicitly touch the native session; normal background
// checks never advance the actual user-activity timestamp.
if (!SessionInactivityPolicy::isEnforced()) $_SESSION['fhs_session_heartbeat'] = time();
session_write_close();
http_response_code(204);
