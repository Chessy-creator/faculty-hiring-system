<?php
// app/controllers/AuthController.php
require_once __DIR__ . '/../services/AuthService.php';
require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../models/AuditLog.php';
require_once __DIR__ . '/../helpers/validation.php';

class AuthController {
    private AuthService $authService;
    private User $userModel;
    private AuditLog $auditLog;

    public function __construct() {
        $this->authService = new AuthService();
        $this->userModel = new User();
        $this->auditLog = new AuditLog();
    }

    // Local password and email OTP login retired in Microsoft SSO mode.
    public function handleLogin(): void { $_SESSION['flash_error']='Use Microsoft sign-in.'; }
    public function handleOTP(): void { $_SESSION['flash_error']='Use Microsoft sign-in.'; }

    public function handleLogout(): void {
        $this->authService->logout();
        header('Location: ' . BASE_URL . '/modules/module1-auth/login.php');
        exit;
    }

    /** JSON responses are reserved for the shared modal; classic form requests keep existing flash behavior. */
    private function profileResult(bool $modal, bool $success, string $message, int $errorStatus = 422): void {
        if ($modal) {
            // Drop any incidental PHP output so modal requests always produce valid JSON.
            // This buffer is created only by the profile endpoint for JSON requests.
            if (isset($GLOBALS['fhsProfileJsonBufferBase'])) {
                while (ob_get_level() > (int)$GLOBALS['fhsProfileJsonBufferBase']) {
                    ob_end_clean();
                }
            }
            http_response_code($success ? 200 : $errorStatus);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            echo json_encode(['success' => $success, 'message' => $message]);
            exit;
        }
        $_SESSION[$success ? 'flash_success' : 'flash_error'] = $message;
        if ($success) {
            header('Location: ' . BASE_URL . '/modules/module1-auth/profile.php');
            exit;
        }
    }

    public function handleProfileUpdate(): void {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') return;

        require_once __DIR__ . '/../helpers/csrf.php';
        // Also accept the request's expected response type. This avoids an HTML
        // fallback if the browser or PHP omits a modal-only form field.
        $modal = ($_POST['_modal'] ?? '') === '1'
            || str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json')
            || strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
        if (!isset($_POST['action']) || !is_string($_POST['action'])) {
            $this->profileResult($modal, false, 'The profile request was incomplete. Reopen My Profile and try again.', 400);
            return;
        }
        $token = is_string($_POST['_csrf_token'] ?? null) ? $_POST['_csrf_token'] : null;
        // Modal requests must return JSON even for an expired CSRF token.
        if ($modal) {
            $expected = (string)($_SESSION['_csrf_token'] ?? '');
            if (!$token || !$expected || !hash_equals($expected, $token)) {
                $this->profileResult(true, false, 'Your security token expired. Close and reopen My Profile, then try again.', 403);
                return;
            }
        } else {
            verifyCsrfToken($token);
        }
        $userId = (int)$_SESSION['user']['id'];
        $user = $this->userModel->findById($userId);

        if ($_POST['action'] === 'update_info') {
            $firstName = is_string($_POST['first_name'] ?? null) ? trim($_POST['first_name']) : '';
            $lastName = is_string($_POST['last_name'] ?? null) ? trim($_POST['last_name']) : '';
            // Account identity and role are not editable in profile management.
            if ($firstName === '' || $lastName === '' || !fhsValidPersonalName($firstName) || !fhsValidPersonalName($lastName) || strlen($firstName) > 100 || strlen($lastName) > 100) {
                $this->profileResult($modal, false, 'Please enter a valid first and last name.');
                return;
            }

            $firstName=PersonnelFormatting::field('first_name',$firstName);
            $lastName=PersonnelFormatting::field('last_name',$lastName);
            try {
                // Do not report success unless both the account update and audit are stored.
                $db = Database::getConnection();
                $db->beginTransaction();
                if (!$this->userModel->updateProfile($userId, $firstName, $lastName)) {
                    throw new RuntimeException('Profile update did not complete.');
                }
                $this->auditLog->log($userId, 'PROFILE_UPDATED', 'users', $userId, 'Updated personal profile details');
                $db->commit();
            } catch (Throwable $e) {
                if (isset($db) && $db->inTransaction()) $db->rollBack();
                error_log('Profile update failed for user ID ' . $userId . ': ' . $e->getMessage());
                $this->profileResult($modal, false, 'Unable to save your profile. Please try again or contact your administrator.', 500);
                return;
            }
            $_SESSION['user']['first_name'] = $firstName;
            $_SESSION['user']['last_name'] = $lastName;
            $this->profileResult($modal, true, 'Profile information updated successfully.');
            return;
        }

        if ($_POST['action'] === 'change_password') {
            if (!empty($user['sso_provisioned']) || $this->userModel->hasMicrosoftIdentity($userId)) {
                $this->profileResult($modal, false, 'Use Microsoft account recovery to change your Microsoft password.');
                return;
            }
            $currentPassword = (is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : '');
            $newPassword = (is_string($_POST['new_password'] ?? null) ? $_POST['new_password'] : '');
            $confirmPassword = (is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '');
            if ($currentPassword === '' || $newPassword === '' || $confirmPassword === '') {
                $this->profileResult($modal, false, 'All password fields are required.');
                return;
            }
            if (!$user || !password_verify($currentPassword, $user['password_hash'])) {
                $this->profileResult($modal, false, 'Your current password was entered incorrectly.');
                return;
            }
            if ($newPassword !== $confirmPassword) {
                $this->profileResult($modal, false, 'New password and confirmation do not match.');
                return;
            }
            if (!validatePasswordStrength($newPassword)) {
                $this->profileResult($modal, false, 'New password must be at least 8 characters long and include uppercase, lowercase, and numbers.');
                return;
            }
            $this->userModel->updatePassword($userId, $newPassword);
            $this->auditLog->log($userId, 'PASSWORD_CHANGED', 'users', $userId, 'User changed their account password');
            $this->profileResult($modal, true, 'Password changed successfully.');
            return;
        }

        $this->profileResult($modal, false, 'Invalid profile action.');
    }

}