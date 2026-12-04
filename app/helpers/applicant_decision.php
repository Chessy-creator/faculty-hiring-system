<?php
/** Presentation and endpoint use the same live role/stage policy as WorkflowService. */
require_once __DIR__.'/access.php';
require_once __DIR__.'/../services/ApplicantDecisionPolicy.php';
function applicantDecisionModes(PDO $db, array $process): array {
    if (!isAuthenticated()) return [];
    return ApplicantDecisionPolicy::modes($db,$process,(int)($_SESSION['user']['id'] ?? 0));
}
function applicantDecisionMode(PDO $db, array $process): ?string {
    return applicantDecisionModes($db, $process)[0] ?? null;
}
function applicantDecisionPage(array $process): string {
    // HR retains dormancy controls on its status page for later interviews.
    return match($process['current_stage'] ?? '') {
        'hr_processing' => 'hr-review.php',
        'teaching_demo','program_head_review' => 'teaching-demo-evaluation.php',
        'program_head_initial_interview' => 'program-head-interview.php',
        'academic_head_interview','academic_head_review' => hasRole('Academic Head') ? 'academic-head-review.php' : 'applicant-status.php',
        'school_administration_interview','admin_review' => hasRole('School Administrator') ? 'admin-review.php' : 'applicant-status.php',
        default => 'applicant-status.php',
    };
}
function applicantDecisionUrl(array $process): string {
    return applicantDecisionPage($process).'?id='.(int)$process['id'].'#workflow-applicant-decision';
}
