<?php
/** Registration authorizes an invitation; attendance and examination results remain separate. */
final class ExamInvitationEligibilityService {
 public static function ensure(PDO $db, int $processId, int $userId): void {
  if ($userId <= 0) throw new RuntimeException('A valid staff account is required.');
  $q=$db->prepare("SELECT hp.current_stage,a.status FROM hiring_processes hp JOIN applications a ON a.id=hp.application_id WHERE hp.id=?");
  $q->execute([$processId]); $row=$q->fetch(PDO::FETCH_ASSOC);
  if (!$row || $row['current_stage']!=='hr_processing' || $row['status']!=='active') throw new RuntimeException('Only active, officially registered applicants at HR processing may receive an examination invitation.');
  // Unique hiring_process_id prevents duplicate exam records. Never modify existing results.
  $q=$db->prepare('INSERT INTO hr_examinations (hiring_process_id,approval_by,approved_at,updated_by) VALUES (?, ?, NOW(), ?) ON DUPLICATE KEY UPDATE id=id');
  $q->execute([$processId,$userId,$userId]);
 }
}
