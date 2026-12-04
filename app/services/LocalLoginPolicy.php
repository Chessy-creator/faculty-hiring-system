<?php
// Timed local test-credential access. Missing data/errors/expiry fail closed.
require_once __DIR__ . '/../config/database.php';

final class LocalLoginPolicy
{
    private static ?array $cachedState = null;

    public static function state(bool $refresh = false): array
    {
        if ($refresh || self::$cachedState === null) {
            try {
                $stmt = Database::getConnection()->query(
                    'SELECT enabled, expires_at, updated_at FROM local_login_controls WHERE id = 1 LIMIT 1'
                );
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                self::$cachedState = $row ? [
                    'available' => true,
                    'enabled' => (int)$row['enabled'] === 1,
                    'expires_at' => $row['expires_at'],
                    'updated_at' => $row['updated_at'],
                ] : [
                    'available' => false, 'enabled' => false, 'expires_at' => null, 'updated_at' => null,
                ];
            } catch (Throwable $e) {
                // This must never cause a bypass or interrupt Microsoft SSO.
                self::$cachedState = [
                    'available' => false, 'enabled' => false, 'expires_at' => null, 'updated_at' => null,
                ];
            }
        }

        $state = self::$cachedState;
        $expiresAt = $state['expires_at'] ? strtotime((string)$state['expires_at']) : false;
        $state['active'] = $state['available'] && $state['enabled']
            && $expiresAt !== false && $expiresAt > time();
        $state['expired'] = $state['available'] && $state['enabled'] && !$state['active'];
        return $state;
    }

    public static function isActive(): bool
    {
        return self::state()['active'];
    }

    /** Caller must be Microsoft-signed-in Developer, POST + CSRF checked. */
    public static function update(bool $enabled, int $hours, int $developerId): void
    {
        // Guard here as well as in the UI so this cannot enable production login.
        require_once __DIR__ . '/../config/app.php';
        if (!fhsLocalDeveloperLoginHostAllowed()) {
            throw new InvalidArgumentException('Local login testing can only be managed on localhost.');
        }
        if ($developerId < 1 || ($enabled && !in_array($hours, [1, 4, 8], true))) {
            throw new InvalidArgumentException('Invalid local login testing request.');
        }
        $db = Database::getConnection();
        $db->beginTransaction();
        try {
            $row = $db->query('SELECT id FROM local_login_controls WHERE id = 1 FOR UPDATE')->fetch();
            if (!$row) throw new RuntimeException('Local login settings are not installed.');
            $expiresAt = $enabled ? (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))
                ->modify('+' . $hours . ' hours')->format('Y-m-d H:i:s') : null;
            $stmt = $db->prepare(
                'UPDATE local_login_controls SET enabled = ?, expires_at = ?, updated_by = ?, updated_at = CURRENT_TIMESTAMP WHERE id = 1'
            );
            $stmt->execute([$enabled ? 1 : 0, $expiresAt, $developerId]);
            $audit = $db->prepare(
                'INSERT INTO audit_logs (user_id, action, table_name, record_id, description) VALUES (?, ?, ?, 1, ?)'
            );
            $audit->execute([
                $developerId,
                $enabled ? 'LOCAL_LOGIN_TESTING_ENABLED' : 'LOCAL_LOGIN_TESTING_DISABLED',
                'local_login_controls',
                $enabled
                    ? 'Developer enabled localhost test-credential login until ' . $expiresAt . ' (Asia/Manila).'
                    : 'Developer disabled localhost test-credential login.',
            ]);
            $db->commit();
            self::$cachedState = null;
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }
}
