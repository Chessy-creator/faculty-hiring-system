<?php
/**
 * The Developer's timed date-check bypass normally still requires an itinerary.
 * Exceptional manual registrations do not always have an Outlook-confirmed
 * itinerary; permit their unscheduled School Administration evaluation ONLY
 * while the Developer testing mode is active. Never infer registration origin
 * from the absence of an invitation alone.
 */
require_once __DIR__ . '/WorkflowDatePolicy.php';
require_once __DIR__ . '/StageRescheduleAutomationService.php';

final class ExceptionalManualEvaluationGate
{
    private const STAGE = 'school_administration_interview';

    public static function available(PDO $db, int $processId, ?array $arrangement): bool
    {
        // Preserve the existing scheduled-interview behavior for all applicants.
        if ($arrangement && !empty($arrangement['scheduled_at'])
            && ($arrangement['arrangement_status'] ?? '') !== 'cancelled'
            && fhsScheduledActivityTimeAllowed((string)$arrangement['scheduled_at'])) {
            return true;
        }

        return self::manualTestingException($db, $processId, $arrangement);
    }

    public static function manualTestingException(PDO $db, int $processId, ?array $arrangement): bool
    {
        if ($processId < 1 || WorkflowDatePolicy::isEnforced()) {
            return false;
        }

        // A cancelled/completed or future scheduled appointment is not an
        // unscheduled manual case; don't override an explicit arrangement.
        if ($arrangement !== null && (
            ($arrangement['arrangement_status'] ?? '') !== 'scheduled'
            || !empty($arrangement['scheduled_at'])
        )) {
            return false;
        }

        // Only this explicit registration route has the audit marker. Intake,
        // web applications, imported records, and unmarked cases fail closed.
        $q = $db->prepare("SELECT 1
            FROM hiring_processes hp
            JOIN applications a ON a.id = hp.application_id
            JOIN audit_logs l ON l.table_name = 'applicants'
                AND l.record_id = a.applicant_id
                AND l.action = 'APPLICANT_CREATED'
                AND l.description LIKE 'Exceptional manual registration (%'
            WHERE hp.id = ? AND hp.current_stage = ? LIMIT 1");
        $q->execute([$processId, self::STAGE]);
        if (!$q->fetchColumn()) {
            return false;
        }

        // Never bypass a proposed, pending, or confirmed applicant itinerary.
        $q = $db->prepare('SELECT 1 FROM recruitment_invitation_confirmations WHERE hiring_process_id = ? LIMIT 1');
        $q->execute([$processId]);
        if ($q->fetchColumn()) {
            return false;
        }

        // The date switch must not override a pending applicant reschedule.
        return !StageRescheduleAutomationService::pendingForStage($db, $processId, self::STAGE);
    }
}
