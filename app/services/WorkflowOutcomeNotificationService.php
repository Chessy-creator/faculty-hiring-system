<?php
/**
 * Outlook notifications for terminal interview outcomes.
 * One intent is written in the SAME transaction as the final workflow decision.
 * No notification is sent for historical decisions without this intent.
 * This deliberately does not replace the legacy service used by manual registration.
 */
require_once __DIR__ . '/CommunicationCenter.php';

final class WorkflowOutcomeNotificationService
{
    private PDO $db;
    private CommunicationCenter $communications;

    private const PURPOSES = [
        'hr_direct_denied' => 'workflow_hr_direct_denied',
        'direct_denied' => 'workflow_direct_denied',
        'program_head_denied' => 'workflow_program_head_denied',
        'academic_head_denied' => 'workflow_academic_head_denied',
        'final_approved' => 'workflow_final_approved',
        'final_denied' => 'workflow_final_denied',
        'final_pull' => 'workflow_final_reserved',
    ];

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->communications = new CommunicationCenter();
    }

    public static function eventKey(int $processId): string
    {
        return 'workflow-outcome-' . $processId;
    }

    /** Called only inside the authorized workflow transaction. */
    public static function recordIntent(PDO $db, int $processId, int $userId, string $outcome, int $decisionActionId): void
    {
        if (!isset(self::PURPOSES[$outcome]) || !$db->inTransaction()) {
            throw new RuntimeException('Invalid workflow outcome notification transaction.');
        }
        $details = json_encode([
            'outcome' => $outcome,
            'purpose' => self::PURPOSES[$outcome],
            'decision_action_id' => $decisionActionId,
        ], JSON_THROW_ON_ERROR);
        $stmt = $db->prepare("INSERT INTO workflow_actions(hiring_process_id,performed_by,action,from_stage,to_stage,remarks,created_at) VALUES(?,?,'WORKFLOW_OUTCOME_NOTICE_INTENT',NULL,NULL,?,NOW())");
        $stmt->execute([$processId, $userId, $details]);
    }

    public function intent(int $processId): ?array
    {
        $q = $this->db->prepare("SELECT performed_by,remarks FROM workflow_actions WHERE hiring_process_id=? AND action='WORKFLOW_OUTCOME_NOTICE_INTENT' ORDER BY id DESC LIMIT 1");
        $q->execute([$processId]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        $data = json_decode((string)$row['remarks'], true);
        if (!is_array($data) || !isset(self::PURPOSES[$data['outcome'] ?? ''])) return null;
        $data['performed_by'] = (int)$row['performed_by'];
        return $data;
    }

    public function outgoing(int $processId): ?array
    {
        $q = $this->db->prepare('SELECT id,state,sent_at,last_error FROM applicant_communications WHERE event_key=? LIMIT 1');
        $q->execute([self::eventKey($processId)]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function canRecover(int $processId): bool
    {
        if ($this->intent($processId) === null) return false;
        $out = $this->outgoing($processId);
        return $out === null || $out['state'] === 'prepared';
    }

    public function templateFor(string $purpose): ?array
    {
        return CommunicationTemplatePolicy::active($this->db,$purpose);
    }

    /** Does not re-open a completed decision, and never silently retries an uncertain Graph call. */
    public function sendPending(int $processId, int $userId): string
    {
        $role = $this->db->prepare('SELECT r.name FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=? AND u.is_active=1 LIMIT 1');
        $role->execute([$userId]);
        $roleName = (string)($role->fetchColumn() ?: '');
        $intent = $this->intent($processId);
        if (!$intent) throw new RuntimeException('No automatic notification was authorized for this workflow. Historical decisions will not be emailed.');
        if ($roleName !== 'HR' && (int)$intent['performed_by'] !== $userId) {
            throw new RuntimeException('Only HR or the person who finalized this outcome may recover its notification.');
        }
        $q = $this->db->prepare('SELECT hp.current_stage,a.applicant_id,a.status AS application_status,p.name AS position_name FROM hiring_processes hp JOIN applications a ON a.id=hp.application_id JOIN positions p ON p.id=a.position_id WHERE hp.id=?');
        $q->execute([$processId]);
        $record = $q->fetch(PDO::FETCH_ASSOC);
        $expected = match($intent['outcome']) {
            'direct_denied', 'hr_direct_denied', 'program_head_denied', 'academic_head_denied', 'final_denied' => ['denied','rejected'],
            'final_approved' => ['approved','hired'],
            'final_pull' => ['pull','pull'],
        };
        if (!$record || $record['current_stage'] !== $expected[0] || $record['application_status'] !== $expected[1]) {
            throw new RuntimeException('The hiring decision does not match the notification intent. No email was sent.');
        }
        $existing = $this->outgoing($processId);
        if (!$existing) {
            $template = $this->templateFor((string)$intent['purpose']);
            if (!$template) {
                throw new RuntimeException('No active official template for '.$intent['purpose'].'. Ask HR to review and activate the matching template in Templates, then retry the pending notice.');
            }
            foreach ($this->communications->missing((string)$template['subject'], (string)$template['body']) as $field) {
                if (!in_array($field, ['applicant_name', 'position'], true)) {
                    throw new RuntimeException('The outcome template contains an unsupported placeholder {{'.$field.'}}. Review it in Templates before retrying.');
                }
            }
            try {
                $this->communications->prepare([
                    'applicant_id' => (int)$record['applicant_id'],
                    'template_id' => (int)$template['id'],
                    'event_key' => self::eventKey($processId),
                    // Distinguish separate application attempts while preserving existing exact-content duplicate checks.
                    'body' => in_array($intent['outcome'], ['academic_head_denied','direct_denied'], true) ? rtrim((string)$template['body'])."\n\nApplication reference: #".$processId : '',
                    // For direct HR and Academic Head rejection, use this attempt's position, not the latest profile application.
                    'position' => in_array($intent['outcome'], ['hr_direct_denied','academic_head_denied','direct_denied'], true) ? (string)$record['position_name'] : '',
                ], $userId);
            } catch (Throwable $e) {
                if (!$this->outgoing($processId)) throw $e;
            }
            $existing = $this->outgoing($processId);
        }
        if (!$existing) throw new RuntimeException('Unable to verify the outgoing notice. Review Communications history.');
        if ($existing['state'] === 'sent_to_graph') {
            return 'Outlook already accepted notification #'.$existing['id'].'. No duplicate was sent.';
        }
        if ($existing['state'] !== 'prepared') {
            throw new RuntimeException('Notification #'.$existing['id'].' is '.$existing['state'].'. Check Outlook Sent Items and Communications before any further action; no automatic resend was attempted.');
        }
        $this->communications->approveAndSend((int)$existing['id'], $userId);
        return 'Microsoft Graph accepted notification #'.$existing['id'].' (delivery is not guaranteed).';
    }
}
