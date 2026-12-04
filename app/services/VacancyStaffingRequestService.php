<?php
/** Program Head staffing proposals, separate from HR-authorized recruitment vacancies. */
final class VacancyStaffingRequestService
{
    public function __construct(private PDO $db) {}

    public function submit(int $positionId, int $subjectId, int $slots, string $priority, string $reason, int $userId): int
    {
        if ($positionId <= 0 || $subjectId <= 0 || $slots < 1 || $slots > 999
            || !in_array($priority, ['high', 'medium', 'low'], true)
            || strlen($reason) < 10 || strlen($reason) > 2800 || $userId <= 0) {
            throw new DomainException('Provide a valid subject, total required slots (1–999), priority and reason (10–2800 bytes).');
        }
        $this->db->beginTransaction();
        try {
            // Lock the position to prevent concurrent duplicate pending requests for its subjects.
            $lock = $this->db->prepare('SELECT id FROM positions WHERE id = ? FOR UPDATE');
            $lock->execute([$positionId]);
            if (!$lock->fetchColumn()) {
                throw new DomainException('Selected position is unavailable.');
            }
            $validate = $this->db->prepare('SELECT p.department_id FROM position_subjects ps
                JOIN positions p ON p.id=ps.position_id AND p.is_active=1
                JOIN departments d ON d.id=p.department_id AND d.is_active=1 AND d.program_head_user_id=?
                JOIN department_subjects ds ON ds.id=ps.subject_id AND ds.department_id=d.id AND ds.is_active=1
                WHERE ps.position_id=? AND ps.subject_id=? LIMIT 1');
            $validate->execute([$userId, $positionId, $subjectId]);
            $departmentId = (int)$validate->fetchColumn();
            if (!$departmentId) {
                throw new DomainException('This position/subject is not assigned to your active department.');
            }
            $exists = $this->db->prepare("SELECT id FROM vacancy_staffing_requests
                WHERE position_id=? AND subject_id=? AND status='pending' LIMIT 1");
            $exists->execute([$positionId, $subjectId]);
            if ($exists->fetchColumn()) {
                throw new DomainException('A staffing request for this position and subject is already awaiting HR review.');
            }
            $stmt = $this->db->prepare("INSERT INTO vacancy_staffing_requests
                (department_id,position_id,subject_id,requested_slots,priority,reason,requested_by,status)
                VALUES (?,?,?,?,?,?,?,'pending')");
            $stmt->execute([$departmentId, $positionId, $subjectId, $slots, $priority, $reason, $userId]);
            $requestId = (int)$this->db->lastInsertId();
            $this->db->commit();
            return $requestId;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    /** Approved requests create (or link to) an official vacancy. Rejections never create one. */
    public function review(int $requestId, string $decision, string $note, int $reviewerId): array
    {
        if ($requestId <= 0 || $reviewerId <= 0 || !in_array($decision, ['approve', 'reject'], true)
            || strlen($note) > 3000 || ($decision === 'reject' && strlen($note) < 5)) {
            throw new DomainException('Select a valid pending request. Rejections require a reason (5–3000 characters).');
        }
        $this->db->beginTransaction();
        try {
            // Consistent locking order for requests on the same position.
            $idStmt = $this->db->prepare('SELECT position_id FROM vacancy_staffing_requests WHERE id=?');
            $idStmt->execute([$requestId]);
            $positionId = (int)$idStmt->fetchColumn();
            if (!$positionId) throw new DomainException('Staffing request not found.');
            $positionLock = $this->db->prepare('SELECT id FROM positions WHERE id=? FOR UPDATE');
            $positionLock->execute([$positionId]);
            if (!$positionLock->fetchColumn()) throw new DomainException('Position is unavailable.');
            $get = $this->db->prepare('SELECT * FROM vacancy_staffing_requests WHERE id=? FOR UPDATE');
            $get->execute([$requestId]);
            $request = $get->fetch(PDO::FETCH_ASSOC);
            if (!$request || $request['status'] !== 'pending') {
                throw new DomainException('This request has already been reviewed. Refresh the page to see its status.');
            }
            $vacancyId = null;
            if ($decision === 'approve') {
                $valid = $this->db->prepare('SELECT 1 FROM position_subjects ps
                    JOIN positions p ON p.id=ps.position_id AND p.is_active=1 AND p.department_id=?
                    JOIN departments d ON d.id=p.department_id AND d.is_active=1
                    JOIN department_subjects ds ON ds.id=ps.subject_id AND ds.is_active=1 AND ds.department_id=p.department_id
                    WHERE ps.position_id=? AND ps.subject_id=? LIMIT 1');
                $valid->execute([(int)$request['department_id'], (int)$request['position_id'], (int)$request['subject_id']]);
                if (!$valid->fetchColumn()) {
                    throw new DomainException('The subject/position link is no longer active. Update the department setup before approval.');
                }
                $existing = $this->db->prepare("SELECT id,required_slots,status FROM recruitment_vacancies
                    WHERE position_id=? AND subject_id=?
                    ORDER BY CASE WHEN status IN ('open','in_progress') AND required_slots >= ? THEN 0 ELSE 1 END, FIELD(status,'open','in_progress','on_hold','filled'),id LIMIT 1 FOR UPDATE");
                $existing->execute([(int)$request['position_id'], (int)$request['subject_id'], (int)$request['requested_slots']]);
                $vacancy = $existing->fetch(PDO::FETCH_ASSOC);
                if ($vacancy) {
                    // Do not silently alter HR's slots or reopen a held/filled vacancy.
                    if (!in_array($vacancy['status'], ['open', 'in_progress'], true)
                        || (int)$vacancy['required_slots'] < (int)$request['requested_slots']) {
                        throw new DomainException('An official vacancy already exists for this subject. HR must first edit it to Open/In Progress with at least the requested total slots, then approve this request.');
                    }
                    $vacancyId = (int)$vacancy['id'];
                } else {
                    $notes = 'Approved from Program Head staffing request #' . $requestId . '. ' . $request['reason'];
                    $insert = $this->db->prepare("INSERT INTO recruitment_vacancies
                        (position_id,subject_id,required_slots,priority,status,notes,created_by)
                        VALUES (?,?,?,?,'open',?,?)");
                    $insert->execute([(int)$request['position_id'], (int)$request['subject_id'],
                        (int)$request['requested_slots'], $request['priority'], $notes, $reviewerId]);
                    $vacancyId = (int)$this->db->lastInsertId();
                }
            }
            $update = $this->db->prepare('UPDATE vacancy_staffing_requests
                SET status=?, reviewed_by=?, review_note=?, reviewed_at=NOW(), vacancy_id=? WHERE id=? AND status=\'pending\'');
            $update->execute([$decision === 'approve' ? 'approved' : 'rejected', $reviewerId, $note ?: null, $vacancyId, $requestId]);
            $this->db->commit();
            return ['request_id' => $requestId, 'requested_by' => (int)$request['requested_by'],
                'decision' => $decision, 'vacancy_id' => $vacancyId];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }
}
