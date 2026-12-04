<?php
// app/middleware/AuthMiddleware.php
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../helpers/permissions.php';

class AuthMiddleware {
    public static function check(): void {
        // Revoke existing local-test sessions as soon as access is disabled,
        // expired, migrated without its settings table, or accessed off localhost.
        // Microsoft sessions do not carry this marker and remain unaffected.
        if (!empty($_SESSION['developer_login']) && !fhsLocalDeveloperLoginEnabled()) {
            unset($_SESSION['user'], $_SESSION['developer_login']);
            session_regenerate_id(true);
            $_SESSION['flash_error'] = 'Local testing login has ended. Sign in with Microsoft or ask the Developer to enable a new testing period.';
            header('Location: ' . BASE_URL . '/modules/module1-auth/login.php');
            exit;
        }
        if (!isAuthenticated()) {
            $_SESSION['flash_error'] ??= 'Please log in to access this page.';
            header('Location: ' . BASE_URL . '/modules/module1-auth/login.php');
            exit;
        }
        // Refresh role and activation so account changes are enforced on subsequent protected requests.
        require_once __DIR__ . '/../models/User.php';
        $row = (new User())->findById((int)$_SESSION['user']['id']);
        if (!$row || !(bool)$row['is_active']) {
            unset($_SESSION['user'], $_SESSION['developer_login']);
            $_SESSION['flash_error'] = 'Your account is no longer active. Contact HR or the System Administrator.';
            header('Location: ' . BASE_URL . '/modules/module1-auth/login.php');
            exit;
        }
        // A dedicated local Developer test identity may never become a System
        // Administrator merely because its database role was edited mid-session.
        // Other existing local test roles remain supported.
        if (!empty($_SESSION['developer_login'])
            && strcasecmp((string)($row['username'] ?? ''), 'testuser.developer@institution.edu.ph') === 0
            && normalizeRoleName((string)$row['role_name']) !== 'developer') {
            unset($_SESSION['user'], $_SESSION['developer_login']);
            $_SESSION['flash_error'] = 'The local Developer test account is not assigned the Developer role. Ask HR to correct its role before signing in.';
            header('Location: ' . BASE_URL . '/modules/module1-auth/login.php');
            exit;
        }
        $_SESSION['user']['role_id'] = $row['role_id'];
        $_SESSION['user']['role_name'] = $row['role_name'];
        $_SESSION['user']['email'] = $row['email'];
        $_SESSION['user']['first_name'] = $row['first_name'];
        $_SESSION['user']['last_name'] = $row['last_name'];
        // System Administrators are operational observers, not recruitment operators.
        // Apply the same deny-by-default principle as the Developer gate to legacy
        // endpoints that would otherwise only require an authenticated session.
        if (hasRole('System Administrator')) {
            $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
            $allowed = str_ends_with($script, '/modules/module8-admin/dashboard.php')
                || str_ends_with($script, '/modules/module8-admin/operations.php')
                || str_ends_with($script, '/modules/module8-admin/security.php')
                || str_ends_with($script, '/modules/module8-admin/incidents.php')
                || str_ends_with($script, '/modules/module1-auth/audit-logs.php')
                || str_ends_with($script, '/modules/module1-auth/session-heartbeat.php')
                || str_ends_with($script, '/modules/module1-auth/profile.php')
                || str_ends_with($script, '/modules/module1-auth/logout.php')
                || str_ends_with($script, '/public/index.php');
            if (!$allowed) {
                http_response_code(403);
                exit('Access denied: System Administrator accounts cannot use recruitment or developer modules.');
            }
        }
        if (hasRole('Seasoned Faculty')) {
            $script=str_replace('\\','/',(string)($_SERVER['SCRIPT_NAME']??''));
            $allowed=['/public/index.php','/modules/module5-workflow/hiring-process.php','/modules/module5-workflow/teaching-demo-evaluation.php','/modules/module8-admin/evaluation/tool-download.php','/modules/module1-auth/notifications.php','/modules/module1-auth/session-heartbeat.php','/modules/module1-auth/profile.php','/modules/module1-auth/logout.php'];
            if (!array_filter($allowed,fn($path)=>str_ends_with($script,$path))) {http_response_code(403);exit('Access denied: assigned demonstration work only.');}
        }
        // Preserve Developer's separate deny-by-default route gate.
        if (hasRole('Developer')) {
            $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
            $allowed = str_contains($script, '/modules/module9-developer/')
                || str_ends_with($script, '/modules/module1-auth/session-heartbeat.php')
                || str_ends_with($script, '/modules/module1-auth/profile.php')
                || str_ends_with($script, '/modules/module1-auth/logout.php')
                || str_ends_with($script, '/public/index.php');
            if (!$allowed) {
                http_response_code(403);
                exit('Access denied: Developer accounts cannot use recruitment modules.');
            }
        }
    }
}