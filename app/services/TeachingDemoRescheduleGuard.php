<?php
require_once __DIR__.'/Phase2Policy.php';
/**
 * Shared teaching-demo reschedule safeguard. Submitted evaluations permanently
 * lock the existing session, even if an evaluator account is later deactivated.
 * Scheduled start times are not used to lock rescheduling; time discrepancies
 * must not prevent a legitimate change when no evaluation is submitted.
 */
final class TeachingDemoRescheduleGuard {
    public static function lockReason(PDO $db, int $processId): ?string {
        $q = $db->prepare('SELECT td.id, td.status, td.scheduled_at,
                (SELECT COUNT(*) FROM evaluations e WHERE e.teaching_demo_id=td.id) AS submitted_count
            FROM teaching_demos td WHERE td.hiring_process_id=? LIMIT 1');
        $q->execute([$processId]);
        $demo = $q->fetch(PDO::FETCH_ASSOC);
        if (!$demo) return 'The teaching demonstration has not been scheduled.';

        $submitted = (int)$demo['submitted_count'];
        if ($submitted > 0) {
            return 'Teaching Demo rescheduling is locked: '.$submitted.'/'.Phase2Policy::count($db,(int)$demo['id']).' assigned evaluations have been submitted. Complete the required evaluations to proceed to the Program Head Interview.';
        }
        if (!in_array($demo['status'], ['tentative', 'scheduled'], true)) {
            return 'This teaching demonstration is no longer active for rescheduling.';
        }
        if (empty($demo['scheduled_at'])) return 'The teaching demonstration has no scheduled date and time.';
        return null;
    }

    public static function assertUnlocked(PDO $db, int $processId): void {
        $reason = self::lockReason($db, $processId);
        if ($reason !== null) throw new RuntimeException($reason);
    }
}
