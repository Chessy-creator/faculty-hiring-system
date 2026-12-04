<?php
// app/services/AuthService.php
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../models/AuditLog.php';

class AuthService {
    private User $userModel;
    private AuditLog $auditLog;

    public function __construct() {
        $this->userModel = new User();
        $this->auditLog = new AuditLog();
    }

    public function completeMicrosoftLogin(array $user): void {
        if (!(bool)$user['is_active']) throw new RuntimeException('This FHS account is inactive.');
        session_regenerate_id(true);
        $_SESSION['fhs_last_user_activity'] = time();
        unset($_SESSION['fhs_session_heartbeat']);
        // A Microsoft session must not inherit the marker from local test sign-in.
        unset($_SESSION['2fa_pending'], $_SESSION['ms_link'], $_SESSION['developer_login']);
        $_SESSION['user'] = [
            'id'=>$user['id'], 'username'=>$user['username'],
            'first_name'=>$user['first_name'], 'last_name'=>$user['last_name'],
            'email'=>$user['email'], 'role_id'=>$user['role_id'], 'role_name'=>$user['role_name']
        ];
        $this->auditLog->log($user['id'],'LOGIN_SUCCESS','users',$user['id'],'Microsoft SSO login');
    }

    public function completeDeveloperLogin(array $user): void {
        if (!fhsLocalDeveloperLoginEnabled()) throw new RuntimeException('Developer login is disabled.');
        if (!(bool)$user['is_active']) throw new RuntimeException('Account is inactive.');
        session_regenerate_id(true);
        $_SESSION['fhs_last_user_activity'] = time();
        unset($_SESSION['fhs_session_heartbeat']);
        unset($_SESSION['2fa_pending'], $_SESSION['ms_link'], $_SESSION['ms_link_csrf']);
        $_SESSION['user'] = [
            'id'=>$user['id'], 'username'=>$user['username'],
            'first_name'=>$user['first_name'], 'last_name'=>$user['last_name'],
            'email'=>$user['email'], 'role_id'=>$user['role_id'], 'role_name'=>$user['role_name']
        ];
        $_SESSION['developer_login'] = true;
        $this->auditLog->log($user['id'], 'LOGIN_SUCCESS', 'users', $user['id'], 'Local developer login');
    }

    public function logout(): void {
        if (isAuthenticated()) {
            $this->auditLog->log($_SESSION['user']['id'], 'LOGOUT', 'users', $_SESSION['user']['id'], 'User logged out');
        }
        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();

            setcookie(
                session_name(),
                '',
                time() - 42000,
                $params['path'],
                $params['domain'],
                (bool)$params['secure'],
                (bool)$params['httponly']
            );
        }

        session_destroy();
    }

}
