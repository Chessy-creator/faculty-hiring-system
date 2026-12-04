<?php
/**
 * Cross-module applicant context links.
 * Expects: $process with applicant_id, application_id, id, and role context.
 */
if (hasRole('Seasoned Faculty')) return;
if (empty($process) || empty($process['applicant_id'])) {
    return;
}

$contextApplicantId = (int)$process['applicant_id'];
$contextApplicationId = (int)($process['application_id'] ?? 0);
$contextProcessId = (int)($process['id'] ?? 0);
$contextRole = normalizeRoleName(currentUser()['role_name'] ?? '');
?>
<div class="m5-context-nav" aria-label="Applicant context">
    <span class="m5-context-label">
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path>
            <circle cx="12" cy="7" r="4"></circle>
        </svg>
        Applicant Context:
    </span>
    <a href="<?= BASE_URL ?>/modules/module2-profile/applicant-view.php?id=<?= $contextApplicantId ?>" title="View complete applicant profile">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
            <polyline points="14 2 14 8 20 8"></polyline>
            <line x1="16" y1="13" x2="8" y2="13"></line>
            <line x1="16" y1="17" x2="8" y2="17"></line>
        </svg>
        Profile
    </a>
    <?php if (in_array($contextRole, ['system administrator', 'hr', 'program head', 'academic head'], true)): ?>
        <a href="<?= BASE_URL ?>/modules/module3-credentials/documents.php?applicant_id=<?= $contextApplicantId ?>" title="View uploaded documents and credentials">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M13 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"></path>
                <polyline points="13 2 13 9 20 9"></polyline>
            </svg>
            Documents
        </a>
    <?php endif; ?>
    <?php if ($contextApplicationId > 0): ?>
        <a href="<?= BASE_URL ?>/modules/module4-assessment/qualification-match.php?application_id=<?= $contextApplicationId ?>" title="View automated qualification match score">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="12" cy="8" r="7"></circle>
                <polyline points="8.21 13.89 7 23 12 20 17 23 15.79 13.88"></polyline>
            </svg>
            Qualification Assessment
        </a>
    <?php endif; ?>
    <?php if ($contextProcessId > 0 && in_array($contextRole, ['hr', 'program head', 'academic head', 'school administrator'], true)): ?>
        <a href="<?= BASE_URL ?>/modules/module6-monitoring/qualification-monitor.php?hp_id=<?= $contextProcessId ?>" title="View hiring process pipeline monitor">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <polyline points="22 12 18 12 15 21 9 3 6 12 2 12"></polyline>
            </svg>
            Pipeline Monitor
        </a>
    <?php endif; ?>
</div>
