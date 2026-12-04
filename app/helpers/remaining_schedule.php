<?php
/** HR may allocate only a missing current interview appointment after a bypass. */
require_once __DIR__.'/access.php';
require_once __DIR__.'/../services/StageRescheduleAutomationService.php';

function remainingScheduleVisible(array $process): bool {
    return hasRole('HR') && ($process['application_status'] ?? '') === 'active'
        && in_array($process['current_stage'] ?? '', ['program_head_initial_interview','academic_head_interview','school_administration_interview'], true);
}

function remainingScheduleCanAllocate(array $process, ?array $existing, bool $pending, bool $skipped): bool {
    return remainingScheduleVisible($process) && !empty($process['bypassed_stages']) && !$pending && !$skipped
        && ($existing === null || (empty($existing['scheduled_at']) && ($existing['arrangement_status'] ?? '') === 'scheduled'));
}

function remainingScheduleContext(PDO $db, array $process): ?array {
    if (!remainingScheduleVisible($process)) return null;
    $id = (int)$process['id']; $stage = $process['current_stage'];
    $existing = (new RecruitmentItineraryService($db))->stage($id, $stage);
    $pending = StageRescheduleAutomationService::pendingForStage($db, $id, $stage);
    $skipped = Phase2Policy::skipped($db, $id, $stage);
    return ['existing'=>$existing, 'pending'=>$pending, 'skipped'=>$skipped,
        'can_allocate'=>remainingScheduleCanAllocate($process, $existing, $pending, $skipped)];
}

function remainingScheduleUrl(array $process): string {
    return ($process['current_stage'] === 'program_head_initial_interview' ? 'program-head-interview.php' : 'applicant-status.php')
        .'?id='.(int)$process['id'].'#workflow-schedule';
}
