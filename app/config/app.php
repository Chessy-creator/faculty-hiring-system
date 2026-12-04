<?php
// app/config/app.php

if (!defined('FHS_STATELESS_REQUEST') && session_status() === PHP_SESSION_NONE) {
    ini_set('session.cookie_httponly', 1);
    ini_set('session.use_only_cookies', 1);
    ini_set('session.cookie_samesite', 'Lax');
    session_start();
}

define('APP_NAME', 'Faculty Hiring & Qualification System');
define('APP_TIMEZONE', 'Asia/Manila');

date_default_timezone_set(APP_TIMEZONE);


// SMTP configuration. Keep credentials outside the source code.
// Put these values in the local .env file (never commit real credentials):
// SMTP_HOST=smtp.gmail.com
// SMTP_PORT=587
// SMTP_USER=your-gmail@gmail.com
// SMTP_PASS=your-16-character-google-app-password
// SMTP_SECURITY=tls
function loadLocalEnv(string $file): array {
    if (!is_file($file)) {
        return [];
    }

    $values = [];
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') {
            continue;
        }
        $parts = explode('=', $line, 2);
        if (count($parts) !== 2) {
            continue;
        }
        $key = trim($parts[0]);
        $value = trim($parts[1]);
        if ($value !== '' && (($value[0] ?? '') === '"' || ($value[0] ?? '') === "'")) {
            $value = trim($value, "\"'");
        }
        $values[$key] = $value;
    }
    return $values;
}

$localEnv = loadLocalEnv(__DIR__ . '/../../.env');
// Local test-credential login is controlled by the Developer's timed database setting.
// The former DEV_MODE .env switch is intentionally ignored.
$configuredBaseUrl = $localEnv['APP_BASE_URL'] ?? getenv('APP_BASE_URL') ?: 'http://localhost/faculty_hiring_system';
// A deployment with an unfilled URL must not send users or OAuth callbacks elsewhere.
if (stripos((string)$configuredBaseUrl, 'YOUR-SUBDOMAIN') !== false) {
    http_response_code(503);
    exit('Deployment setup required: configure APP_BASE_URL in the server .env file.');
}
define('BASE_URL', rtrim((string)$configuredBaseUrl, '/'));
// InfinityFree browser security blocks external Graph callbacks; use existing HR polling.
$webhookSetting = $localEnv['OUTLOOK_WEBHOOK_ENABLED'] ?? getenv('OUTLOOK_WEBHOOK_ENABLED');
define('OUTLOOK_WEBHOOK_ENABLED', $webhookSetting === false || $webhookSetting === ''
    ? true : filter_var($webhookSetting, FILTER_VALIDATE_BOOLEAN));
// Scheduled-activity date checks are controlled centrally by a Developer-only database
// setting. Missing/unavailable settings fail closed (date enforcement stays on).
// The former ENFORCE_SCHEDULE_DATE .env switch is deliberately no longer read.
function fhsScheduledActivityTimeAllowed(?string $scheduledAt): bool {
    if ($scheduledAt === null || trim($scheduledAt) === '') return false;
    $timestamp = strtotime($scheduledAt);
    if ($timestamp === false) return false;
    require_once __DIR__ . '/../services/WorkflowDatePolicy.php';
    return !WorkflowDatePolicy::isEnforced() || $timestamp <= time();
}
$smtpHost = $localEnv['SMTP_HOST'] ?? getenv('SMTP_HOST') ?: 'smtp.gmail.com';
$smtpPort = (int)($localEnv['SMTP_PORT'] ?? getenv('SMTP_PORT') ?: 587);
$smtpUser = $localEnv['SMTP_USER'] ?? getenv('SMTP_USER') ?: '';
$smtpPass = $localEnv['SMTP_PASS'] ?? getenv('SMTP_PASS') ?: '';
$smtpPass = preg_replace('/\s+/', '', (string)$smtpPass) ?? (string)$smtpPass;
$smtpSecurity = strtolower($localEnv['SMTP_SECURITY'] ?? getenv('SMTP_SECURITY') ?: 'tls');

define('SMTP_HOST', $smtpHost);
define('SMTP_PORT', $smtpPort > 0 ? $smtpPort : 587);
define('SMTP_USER', $smtpUser);
define('SMTP_PASS', $smtpPass);
define('SMTP_SECURITY', in_array($smtpSecurity, ['tls', 'ssl'], true) ? $smtpSecurity : 'tls');
define('SMTP_FROM_NAME', APP_NAME);
define('OTP_EXPIRY_SECONDS', 300);           // 5 minutes

// Autoload Core Helpers
require_once __DIR__ . '/../helpers/permissions.php';
require_once __DIR__ . '/../helpers/formatting.php';
require_once __DIR__ . '/../helpers/validation.php';
// Microsoft SSO credentials: keep the secret only in server .env.
define('MS_CLIENT_ID', trim((string)($localEnv['MS_CLIENT_ID'] ?? getenv('MS_CLIENT_ID') ?: '')));
define('MS_CLIENT_SECRET', trim((string)($localEnv['MS_CLIENT_SECRET'] ?? getenv('MS_CLIENT_SECRET') ?: '')));

// Enforce session inactivity before protected endpoints use the session identity.
// Never start or touch sessions for stateless Graph webhook/maintenance requests.
if (!defined('FHS_STATELESS_REQUEST') && session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['user']['id'])) {
    require_once __DIR__ . '/../services/SessionInactivityGuard.php';
    SessionInactivityGuard::check();
}

// Keep the existing strict loopback restrictions for local testing credentials.
// Never trust forwarded headers or make this login available on live hosting.
function fhsLocalDeveloperLoginHostAllowed(): bool {
    if (PHP_SAPI === 'cli') return false;
    $remote = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    $baseHost = strtolower((string)(parse_url(BASE_URL, PHP_URL_HOST) ?: ''));
    return in_array($remote, ['127.0.0.1', '::1'], true)
        && in_array($host, ['localhost', 'localhost:80', '127.0.0.1', '127.0.0.1:80'], true)
        && in_array($baseHost, ['localhost', '127.0.0.1'], true);
}

function fhsLocalDeveloperLoginEnabled(): bool {
    if (!fhsLocalDeveloperLoginHostAllowed()) return false;
    require_once __DIR__ . '/../services/LocalLoginPolicy.php';
    return LocalLoginPolicy::isActive();
}
