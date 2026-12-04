<?php
// Microsoft SSO staff provisioning. HR manages staff accounts, including System Administrators.
require_once __DIR__ . '/../middleware/RoleMiddleware.php';
require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../models/Role.php';
require_once __DIR__ . '/../models/AuditLog.php';
require_once __DIR__ . '/../helpers/csrf.php';
require_once __DIR__ . '/../helpers/validation.php';

final class AccountController {
    private User $users;
    private Role $roles;
    private AuditLog $audit;

    public function __construct() {
        RoleMiddleware::allow('HR');
        $this->users = new User();
        $this->roles = new Role();
        $this->audit = new AuditLog();
    }

    public function rolesForActor(): array {
        // The existing HR-only middleware controls access to account provisioning.
        // Include System Administrator for registration and subsequent identity approval.
        return $this->roles->getAll();
    }

    public function canManage(array $target): bool {
        // Listed accounts come from the users/roles join; do not block administrator
        // accounts from HR's Microsoft identity verification and management screens.
        return !empty($target['role_name']);
    }

    private function validateRole(int $roleId): bool {
        foreach ($this->rolesForActor() as $role) {
            if ((int)$role['id'] === $roleId) return true;
        }
        return false;
    }

    private function inputs(): ?array {
        $first = trim((string)($_POST['first_name'] ?? ''));
        $last  = trim((string)($_POST['last_name'] ?? ''));
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $role  = filter_var($_POST['role_id'] ?? null, FILTER_VALIDATE_INT);
        if ($first === '' || $last === '' || !fhsValidPersonalName($first) || !fhsValidPersonalName($last) || strlen($first) > 100 || strlen($last) > 100 ||
            strlen($email) > 150 || !validateEmail($email) ||
            !$role || !$this->validateRole((int)$role)) {
            $_SESSION['flash_error'] = 'Enter valid names, a Microsoft sign-in email, and an allowed role.';
            return null;
        }
        return ['first_name' => $first, 'last_name' => $last, 'email' => $email, 'role_id' => (int)$role];
    }

    public function handleIdentityApproval(int $id): void {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['identity_action'])) return;
        verifyCsrfToken(is_string($_POST['_csrf_token'] ?? null) ? $_POST['_csrf_token'] : null);
        $target = $this->users->findById($id);
        if (!$target || !$this->canManage($target)) { http_response_code(403); exit('Access denied.'); }
        if (!in_array($_POST['identity_action'], ['approve', 'reject'], true)) {
            http_response_code(400); exit('Invalid action.');
        }
        $pending = $this->users->findPendingMicrosoftIdentity($id);
        if (!$pending || !empty($this->users->hasMicrosoftIdentity($id))) {
            $_SESSION['flash_error'] = 'No approvable Microsoft identity request was found.';
            return;
        }
        // Explicit confirmation is essential: Microsoft email claims are NOT proof of subject ownership.
        if ($_POST['identity_action'] === 'approve' && ($_POST['independently_verified'] ?? '') !== '1') {
            $_SESSION['flash_error'] = 'Independently verify the staff member and confirm the identity before approving.';
            return;
        }
        try {
            if ($_POST['identity_action'] === 'approve') $this->users->approveMicrosoftIdentity($id);
            else $this->users->rejectMicrosoftIdentity($id);
        } catch (Throwable $e) {
            error_log('Microsoft identity approval: ' . $e->getMessage());
            $_SESSION['flash_error'] = 'Unable to process this identity request. It may have been changed or linked already.';
            return;
        }
        $this->audit->log((int)$_SESSION['user']['id'],
            $_POST['identity_action'] === 'approve' ? 'MICROSOFT_IDENTITY_APPROVED' : 'MICROSOFT_IDENTITY_REJECTED',
            'users', $id, 'Microsoft identity request ' . $_POST['identity_action'] . 'd for ' . $target['email']);
        $_SESSION['flash_success'] = $_POST['identity_action'] === 'approve'
            ? 'Microsoft identity approved. The staff member can now sign in.'
            : 'Microsoft identity request rejected.';
        header('Location: '.BASE_URL.'/modules/module1-auth/user-edit.php?id='.$id); exit;
    }

    public function create(): void {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') return;
        verifyCsrfToken(is_string($_POST['_csrf_token'] ?? null) ? $_POST['_csrf_token'] : null);
        $data = $this->inputs();
        if (!$data) return;
        if ($this->users->emailExists($data['email'])) {
            $_SESSION['flash_error'] = 'This Microsoft email is already registered to an account.';
            return;
        }
        try {
            $id = $this->users->createMicrosoftProvisioned($data);
            $this->audit->log((int)$_SESSION['user']['id'], 'SSO_ACCOUNT_REGISTERED', 'users', $id,
                'Registered Microsoft sign-in email ' . $data['email']);
        } catch (PDOException $e) {
            error_log('AccountController::create: ' . $e->getMessage());
            $_SESSION['flash_error'] = 'Unable to register this Microsoft email. Check for an existing account.';
            return;
        }
        $_SESSION['flash_success'] = 'Microsoft account registered. The staff member may sign in with this Microsoft email; no FHS password is needed.';
        header('Location: ' . BASE_URL . '/modules/module1-auth/users.php');
        exit;
    }

    public function update(int $id): void {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') return;
        verifyCsrfToken(is_string($_POST['_csrf_token'] ?? null) ? $_POST['_csrf_token'] : null);
        $target = $this->users->findById($id);
        if (!$target || !$this->canManage($target)) {
            http_response_code(403);
            exit('Access denied.');
        }
        $data = $this->inputs();
        if (!$data) return;
        $data['is_active'] = (($_POST['status'] ?? '') === 'active') ? 1 : 0;
        if (!in_array($_POST['status'] ?? '', ['active', 'inactive'], true)) {
            $_SESSION['flash_error'] = 'Choose a valid account status.';
            return;
        }
        // An existing Microsoft subject remains linked to its original owner. Never silently reassign it by editing email.
        $linked = $this->users->hasMicrosoftIdentity($id);
        if ($linked && strcasecmp($data['email'], (string)$target['email']) !== 0) {
            $_SESSION['flash_error'] = 'A linked Microsoft email cannot be changed. Disable this account and register a separate one for the new person.';
            return;
        }
        if ($this->users->emailExists($data['email'], $id)) {
            $_SESSION['flash_error'] = 'This Microsoft email is already assigned to another account.';
            return;
        }
        if ($id === (int)$_SESSION['user']['id'] &&
            ($data['role_id'] !== (int)$target['role_id'] || !$data['is_active'])) {
            $_SESSION['flash_error'] = 'You cannot change your own role or disable your own account.';
            return;
        }
        // Explicit one-way conversion for legacy, unlinked users (no disclosure or resetting of legacy passwords).
        $convert = !$linked && !(bool)($target['sso_provisioned'] ?? false)
            && ($_POST['enable_sso_enrollment'] ?? '') === '1';
        $data['sso_provisioned'] = ((int)($target['sso_provisioned'] ?? 0)) || $convert ? 1 : 0;
        try {
            $this->users->updateMicrosoftAccount($id, $data);
            $actor = (int)$_SESSION['user']['id'];
            if ((int)$target['role_id'] !== $data['role_id']) {
                $newRole = $this->roles->findById($data['role_id']);
                $this->audit->log($actor, 'USER_ROLE_CHANGED', 'users', $id,
                    'Changed role from ' . $target['role_name'] . ' to ' . ($newRole['name'] ?? 'unknown'));
            }
            if ((int)$target['is_active'] !== $data['is_active']) {
                $this->audit->log($actor, $data['is_active'] ? 'USER_ENABLED' : 'USER_DISABLED', 'users', $id, 'Changed access status');
            }
            if ($convert) {
                $this->audit->log($actor, 'SSO_ENROLLMENT_ENABLED', 'users', $id,
                    'Enabled Microsoft-only first sign-in without an FHS password');
            }
            $this->audit->log($actor, 'USER_UPDATED', 'users', $id, 'Updated Microsoft account details');
        } catch (PDOException $e) {
            error_log('AccountController::update: ' . $e->getMessage());
            $_SESSION['flash_error'] = 'Account update failed. Please verify the email and role.';
            return;
        }
        $_SESSION['flash_success'] = 'Account updated successfully.';
        header('Location: ' . BASE_URL . '/modules/module1-auth/users.php');
        exit;
    }
}
