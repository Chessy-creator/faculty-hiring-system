<?php
require_once __DIR__ . '/SessionInactivityPolicy.php';

final class SessionInactivityGuard
{
    // Preserve the configured PHP idle lifetime as the application-level baseline.
    // Hosts may still terminate native sessions earlier for their own reasons.
    public static function timeoutSeconds(): int
    {
        $configured = (int)ini_get('session.gc_maxlifetime');
        return $configured > 0 ? $configured : 1440;
    }

    public static function isBackgroundRequest(string $script, array $query): bool
    {
        $script = str_replace('\\', '/', $script);
        return ($query['dashboard_fragment'] ?? '') === '1'
            || (str_ends_with($script, '/modules/module1-auth/notifications.php') && ($query['refresh'] ?? '') === '1')
            || (str_ends_with($script, '/outlook/index.php') && ($query['sync_snapshot'] ?? '') === '1')
            || str_ends_with($script, '/outlook/activity-sync.php')
            || str_ends_with($script, '/intake/queue-refresh.php')
            || str_ends_with($script, '/modules/module1-auth/session-heartbeat.php');
    }

    public static function hasExpired(int $lastActivity, int $now, int $timeout, bool $enforced): bool
    {
        return $enforced && $now - $lastActivity >= $timeout;
    }

    // Called once during application bootstrap, before any authenticated action.
    public static function check(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE || empty($_SESSION['user']['id'])) return;
        $script = (string)($_SERVER['SCRIPT_NAME'] ?? '');
        // Preserve the existing explicit logout audit + CSRF flow.
        if (str_ends_with(str_replace('\\', '/', $script), '/modules/module1-auth/logout.php')) return;
        $now = time();
        $last = (int)($_SESSION['fhs_last_user_activity'] ?? $now);
        if ($last <= 0 || $last > $now) $last = $now;
        if (self::hasExpired($last, $now, self::timeoutSeconds(), SessionInactivityPolicy::isEnforced())) {
            // Clear identity, CSRF and temporary authorization state together.
            $_SESSION = [];
            session_regenerate_id(true);
            $_SESSION['flash_error'] = 'Your session expired due to inactivity. Please sign in again.';
            return;
        }
        $_SESSION['fhs_last_user_activity'] = self::isBackgroundRequest($script, $_GET) ? $last : $now;
    }

    // Only after authentication and CSRF validation in the heartbeat endpoint.
    public static function recordActivity(): void
    {
        $_SESSION['fhs_last_user_activity'] = time();
    }
}
