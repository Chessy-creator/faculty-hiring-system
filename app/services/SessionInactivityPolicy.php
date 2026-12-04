<?php
// Central timed session inactivity policy, independent of workflow and local login testing.
require_once __DIR__ . '/../config/database.php';

final class SessionInactivityPolicy
{
    private static ?array $cachedState = null;

    /** An expired bypass is enforced immediately at read-time; no cron is needed. */
    public static function state(bool $refresh = false): array
    {
        // Expiry must be recalculated even if a state was read earlier in a long request.
        if ($refresh || self::$cachedState === null) {
            try {
                $stmt = Database::getConnection()->query(
                    'SELECT enforce_inactivity, bypass_until, updated_at FROM session_inactivity_controls WHERE id = 1 LIMIT 1'
                );
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$row) {
                    self::$cachedState = ['available' => false, 'enforce' => true, 'until' => null, 'updated_at' => null];
                } else {
                    self::$cachedState = [
                        'available' => true,
                        'enforce' => ((int)$row['enforce_inactivity'] !== 0),
                        'until' => $row['bypass_until'],
                        'updated_at' => $row['updated_at'],
                    ];
                }
            } catch (Throwable $e) {
                // Fail closed: an outage or missing migration must NEVER disable enforcement.
                self::$cachedState = ['available' => false, 'enforce' => true, 'until' => null, 'updated_at' => null];
            }
        }

        $state = self::$cachedState;
        $until = $state['until'] ? strtotime((string)$state['until']) : false;
        $state['testing_active'] = $state['available'] && !$state['enforce']
            && $until !== false && $until > time();
        $state['inactivity_enforced'] = !$state['testing_active'];
        $state['expired'] = $state['available'] && !$state['enforce'] && !$state['testing_active'];
        return $state;
    }

    public static function isEnforced(): bool
    {
        return self::state()['inactivity_enforced'];
    }

    /** Only call from a POST endpoint with Developer authorization + CSRF verification. */
    public static function update(bool $enforce, int $durationHours, int $developerId): void
    {
        if ($developerId < 1 || (!$enforce && !in_array($durationHours, [1, 4, 8], true))) {
            throw new InvalidArgumentException('Invalid session inactivity control request.');
        }
        $db = Database::getConnection();
        $db->beginTransaction();
        try {
            $row = $db->query('SELECT id FROM session_inactivity_controls WHERE id = 1 FOR UPDATE')->fetch();
            if (!$row) {
                throw new RuntimeException('Session inactivity settings are not installed.');
            }
            $until = $enforce ? null : (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))
                ->modify('+' . $durationHours . ' hours')->format('Y-m-d H:i:s');
            $stmt = $db->prepare(
                'UPDATE session_inactivity_controls SET enforce_inactivity = ?, bypass_until = ?, updated_by = ?, updated_at = CURRENT_TIMESTAMP WHERE id = 1'
            );
            $stmt->execute([$enforce ? 1 : 0, $until, $developerId]);
            $audit = $db->prepare(
                'INSERT INTO audit_logs (user_id, action, table_name, record_id, description) VALUES (?, ?, ?, 1, ?)'
            );
            $audit->execute([
                $developerId,
                $enforce ? 'SESSION_INACTIVITY_ENFORCED' : 'SESSION_INACTIVITY_BYPASS_ENABLED',
                'session_inactivity_controls',
                $enforce
                    ? 'Developer restored session inactivity protection.'
                    : 'Developer suspended session inactivity protection until ' . $until . ' (Asia/Manila).',
            ]);
            $db->commit();
            self::$cachedState = null;
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }
}
