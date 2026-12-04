<?php
/**
 * Matches a hiring application to an open, genuinely unfilled staffing vacancy.
 * A vacancy is never inferred merely from the position's name; its subject and
 * approved position/subject link must also be valid. This service does not
 * change the administrative vacancy status.
 */
final class VacancyAutoAssignmentService
{
    /** @return array<int, array<string, mixed>> */
    public static function availableForPosition(PDO $db, int $positionId, bool $lock = false): array
    {
        if ($positionId <= 0) return [];
        if ($lock && !$db->inTransaction()) {
            throw new LogicException('Vacancy locking requires a transaction.');
        }

        $sql = "SELECT v.id, v.position_id, v.subject_id, v.required_slots, v.priority,
                       v.status, ds.subject_name
                FROM recruitment_vacancies v
                JOIN positions p ON p.id = v.position_id AND p.is_active = 1
                JOIN department_subjects ds ON ds.id = v.subject_id
                     AND ds.department_id = p.department_id AND ds.is_active = 1
                JOIN position_subjects ps ON ps.position_id = v.position_id
                     AND ps.subject_id = v.subject_id
                WHERE v.position_id = :position_id
                  AND v.status IN ('open', 'in_progress')
                  AND v.required_slots > 0
                ORDER BY v.id";
        if ($lock) $sql .= ' FOR UPDATE';
        $stmt = $db->prepare($sql);
        $stmt->execute(['position_id' => $positionId]);
        $vacancies = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $coverage = [];
        $available = [];
        foreach ($vacancies as $vacancy) {
            $subjectId = (int)$vacancy['subject_id'];
            if (!isset($coverage[$subjectId])) {
                // Lock coverage rows on hiring to avoid stale, snapshot-only reads.
                $coverageSql = "SELECT fsa.faculty_id
                    FROM faculty_subject_assignments fsa
                    JOIN faculty f ON f.id = fsa.faculty_id
                    WHERE fsa.subject_id = :subject_id AND fsa.status = 'active'
                      AND f.status = 'active' AND f.position_id = :position_id";
                if ($lock) $coverageSql .= ' FOR UPDATE';
                $coveredStmt = $db->prepare($coverageSql);
                $coveredStmt->execute(['subject_id' => $subjectId, 'position_id' => $positionId]);
                $coverage[$subjectId] = count(array_unique(array_map('intval', $coveredStmt->fetchAll(PDO::FETCH_COLUMN))));
            }
            $vacancy['assigned_faculty'] = $coverage[$subjectId];
            $vacancy['remaining_slots'] = max(0, (int)$vacancy['required_slots'] - $coverage[$subjectId]);
            if ($vacancy['remaining_slots'] > 0) $available[] = $vacancy;
        }
        // Preserve priority ordering for display. Priority is NOT used as a
        // tie breaker when there are multiple valid vacancies.
        $priority = ['high' => 0, 'medium' => 1, 'low' => 2];
        usort($available, static fn(array $a, array $b): int =>
            ($priority[$a['priority']] ?? 9) <=> ($priority[$b['priority']] ?? 9)
            ?: ((int)$a['id'] <=> (int)$b['id']));
        return $available;
    }

    /** Pure helper: useful for the read-only UI and for regression testing. */
    public static function assess(array $available, ?int $linkedVacancyId): string
    {
        if ($linkedVacancyId !== null) {
            foreach ($available as $vacancy) {
                if ((int)$vacancy['id'] === $linkedVacancyId) return 'selected';
            }
            return 'invalid';
        }
        if (count($available) === 1) return 'automatic';
        if (count($available) > 1) return 'selection_required';
        return 'no_vacancy';
    }

    /**
     * Called *inside* the existing School Administrator approval transaction,
     * before converting the applicant to faculty. Returns the vacancy to use,
     * if any, and whether the link was created automatically.
     *
     * @return array{vacancy:?array,automatic:bool}
     */
    public static function resolveOnApproval(PDO $db, int $applicationId): array
    {
        if (!$db->inTransaction()) throw new LogicException('Hiring approval must be transactional.');
        $stmt = $db->prepare('SELECT id, position_id, vacancy_id, status FROM applications WHERE id = ? FOR UPDATE');
        $stmt->execute([$applicationId]);
        $application = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$application || $application['status'] !== 'active') {
            throw new RuntimeException('The application is not available for final hiring approval.');
        }
        $available = self::availableForPosition($db, (int)$application['position_id'], true);
        $linkedId = !empty($application['vacancy_id']) ? (int)$application['vacancy_id'] : null;
        $decision = self::assess($available, $linkedId);

        if ($decision === 'invalid') {
            throw new RuntimeException('The previously selected staffing vacancy is no longer available or has no unfilled slots. HR must select an available vacancy or clear the link before approval.');
        }
        if ($decision === 'selection_required') {
            throw new RuntimeException('Several eligible staffing vacancies match this position. HR must select the correct vacancy in the applicant profile before final hiring approval.');
        }
        if ($decision === 'no_vacancy') return ['vacancy' => null, 'automatic' => false];

        foreach ($available as $vacancy) {
            if ($decision === 'automatic' || (int)$vacancy['id'] === $linkedId) {
                if ($decision === 'automatic') {
                    $save = $db->prepare("UPDATE applications SET vacancy_id = ? WHERE id = ? AND status = 'active' AND vacancy_id IS NULL");
                    $save->execute([(int)$vacancy['id'], $applicationId]);
                    if ($save->rowCount() !== 1) {
                        throw new RuntimeException('The vacancy association changed during approval. Please retry.');
                    }
                }
                return ['vacancy' => $vacancy, 'automatic' => $decision === 'automatic'];
            }
        }
        throw new RuntimeException('The selected staffing vacancy is unavailable.');
    }
}
