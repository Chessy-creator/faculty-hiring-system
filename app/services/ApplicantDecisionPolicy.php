<?php
/** Shared decision policy for presentation and transactional workflow writes. */
require_once __DIR__.'/Phase2Policy.php';
require_once __DIR__.'/ExamEvaluatorPolicy.php';
require_once __DIR__.'/../helpers/workflow_screening.php';
final class ApplicantDecisionPolicy {
    public static function modes(PDO $db, array $process, int $uid): array {
        if ($uid <= 0) return [];
        $role = Phase2Policy::role($db, $uid);
        $stage = $process['current_stage'] ?? '';
        $status = $process['application_status'] ?? '';
        if ($status === 'dormant' && $stage === 'dormant') {
            return $role === 'HR' && empty($process['reactivated_application_id']) ? ['reactivate'] : [];
        }
        if ($status !== 'active') return [];
        if ($stage === 'pending_resumption') return $role === 'HR' ? ['resume','dormant'] : [];
        if ($stage === 'hr_processing') {
            if (!workflowScreeningComplete($db, (int)($process['application_id'] ?? 0))) return [];
            // The shared HR-processing state also includes pre-examination screening.
            $q = $db->prepare('SELECT 1 FROM hr_examinations WHERE hiring_process_id=? AND approved_at IS NOT NULL');
            $q->execute([(int)$process['id']]);
            if (!$q->fetchColumn()) return [];
            if ($role === 'HR') return ['dormant'];
            return $role === 'Program Head' && ExamEvaluatorPolicy::canEvaluate($db,(int)$process['id'],$uid) ? ['reject','dormant'] : [];
        }
        if (!in_array($stage,['teaching_demo','program_head_initial_interview','academic_head_interview','school_administration_interview','program_head_review','academic_head_review','admin_review'],true)) return [];
        if ($role === 'HR') return ['dormant'];
        if ($role === 'Program Head' && in_array($stage,['teaching_demo','program_head_initial_interview','program_head_review'],true)) {
            // Preserve departmental decision authority. A designated, authorized PH interviewer
            // may also act at the initial interview, even if from another department.
            $q = $db->prepare('SELECT 1 FROM departments WHERE id=? AND program_head_user_id=?');
            $q->execute([(int)($process['department_id'] ?? 0),$uid]);
            if ($q->fetchColumn()) return ['reject','dormant'];
            if ($stage === 'program_head_initial_interview' && (int)($process['program_head_interviewer_id'] ?? 0) === $uid && Phase2Policy::can($db,$uid,'initial_interview')) return ['reject','dormant'];
        }
        if ($role === 'Academic Head' && in_array($stage,['academic_head_interview','academic_head_review'],true)) return ['reject','dormant'];
        if ($role === 'School Administrator' && in_array($stage,['school_administration_interview','admin_review'],true)) return ['reject','dormant'];
        return [];
    }
}
