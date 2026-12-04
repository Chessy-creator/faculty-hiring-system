<?php
/**
 * One automatic examination-failure notice per finalized HR examination.
 * A workflow audit intent is committed with the decision before any Graph call.
 * Historical failed examinations without that intent are intentionally read-only.
 */
require_once __DIR__ . '/CommunicationCenter.php';

final class HRExamNotificationService {
    private PDO $db;
    private CommunicationCenter $communications;

    public function __construct(PDO $db) {
        $this->db = $db;
        $this->communications = new CommunicationCenter();
    }

    public static function eventKey(int $processId): string {
        return 'hr-exam-failed-' . $processId;
    }

    private static function matchesExamFailure(array $template): bool {
        return CommunicationTemplatePolicy::is($template,CommunicationTemplatePolicy::EXAM_FAILURE);
    }
    public function templateForFailure(): ?array {
        return CommunicationTemplatePolicy::active($this->db,CommunicationTemplatePolicy::EXAM_FAILURE);
    }

    public function intent(int $processId): ?array {
        $q = $this->db->prepare("SELECT remarks FROM workflow_actions WHERE hiring_process_id=? AND action='HR_EXAM_AUTO_NOTICE_INTENT' ORDER BY id DESC LIMIT 1");
        $q->execute([$processId]);
        $raw = $q->fetchColumn();
        if ($raw === false) return null;
        $intent = json_decode((string)$raw, true);
        return is_array($intent) ? $intent : ['template_id' => 0];
    }

    public function outgoing(int $processId): ?array {
        $q = $this->db->prepare('SELECT id,applicant_id,template_id,state,recipient,sent_at,created_at,last_error FROM applicant_communications WHERE event_key=? LIMIT 1');
        $q->execute([self::eventKey($processId)]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function canRecover(int $processId): bool {
        if ($this->intent($processId) === null) return false;
        $r = $this->outgoing($processId);
        return $r === null || $r['state'] === 'prepared';
    }

    public function sendPending(int $processId, int $userId): string {
        $role = $this->db->prepare('SELECT r.name FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=? AND u.is_active=1 LIMIT 1');
        $role->execute([$userId]);
        $actorRole=$role->fetchColumn();
        if ($actorRole !== 'HR') {
            $owner=$this->db->prepare("SELECT evaluator_id FROM hr_examinations WHERE hiring_process_id=? AND result='failed'");
            $owner->execute([$processId]);
            if ($actorRole!=='Program Head' || (int)$owner->fetchColumn()!==$userId) throw new RuntimeException('Only HR or the recorded examination evaluator may recover this official notice.');
        }
        $check = $this->db->prepare('SELECT a.applicant_id, hp.current_stage, a.status AS application_status, e.result FROM hiring_processes hp JOIN applications a ON a.id=hp.application_id JOIN hr_examinations e ON e.hiring_process_id=hp.id WHERE hp.id=?');
        $check->execute([$processId]);
        $process = $check->fetch(PDO::FETCH_ASSOC);
        if (!$process || $process['current_stage'] !== 'denied' || $process['application_status'] !== 'rejected' || $process['result'] !== 'failed') {
            throw new RuntimeException('Only finalized failed HR examinations can send this notification.');
        }
        $intent = $this->intent($processId);
        if ($intent === null) throw new RuntimeException('This is a historical examination record without an automatic notification intent. No email will be issued.');

        $existing = $this->outgoing($processId);
        if (!$existing) {
            $templateId = (int)($intent['template_id'] ?? 0);
            $template = $templateId ? $this->communications->template($templateId) : $this->templateForFailure();
            if (!$template || !(int)$template['active'] || (int)$template['archived'] || !self::matchesExamFailure($template)) {
                $template=$this->templateForFailure();
                if(!$template)throw new RuntimeException('Activate the official Faculty Examination – Unsuccessful template in Templates before recovering this notice.');
            }
            // A failed-exam notice must not introduce a new schedule, venue, or instructions.
            $unsupported = $this->communications->missing((string)$template['subject'], (string)$template['body']);
            foreach ($unsupported as $field) {
                if (!in_array($field, ['applicant_name', 'position'], true)) {
                    throw new RuntimeException('The exam-failure template has an unsupported placeholder {{'.$field.'}}. Correct the official template first.');
                }
            }
            try {
                $this->communications->prepare([
                    'applicant_id' => (int)$process['applicant_id'],
                    'template_id' => (int)$template['id'],
                    'event_key' => self::eventKey($processId),
                ], $userId);
            } catch (Throwable $e) {
                // A concurrent request may have prepared this exact event; never create a second.
                if (!$this->outgoing($processId)) throw $e;
            }
            $existing = $this->outgoing($processId);
            if (!$existing) throw new RuntimeException('Examination notice preparation not confirmed. Review outgoing history.');
        }

        if ($existing['state'] === 'sent_to_graph') {
            return 'Microsoft Graph already accepted examination-failure notification #'.$existing['id'].'. No duplicate was sent.';
        }
        if ($existing['state'] !== 'prepared') {
            throw new RuntimeException('Notification #'.$existing['id'].' is '.$existing['state'].'. Check Outlook Sent Items and Communications before taking any further action; no automatic resend was attempted.');
        }
        $this->communications->approveAndSend((int)$existing['id'], $userId);
        return 'Microsoft Graph accepted the examination-failure notification #'.$existing['id'].' (delivery is not guaranteed).';
    }
}
