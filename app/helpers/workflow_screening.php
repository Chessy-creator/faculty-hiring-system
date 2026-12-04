<?php
/** Online registration creates an active HR process before HR approves screening.
 * Other sources enter the hiring workflow directly; returning dormant applicants
 * have a new application ID and do not repeat the original screening.
 */
function workflowScreeningComplete(PDO $db, int $applicationId): bool
{
    if ($applicationId <= 0) return false;
    $stmt = $db->prepare("SELECT 1 FROM intake_drafts d
        LEFT JOIN web_application_submissions w ON w.draft_id = d.id
        WHERE d.official_application_id = ? AND d.source = 'web'
          AND (w.id IS NULL OR w.status <> 'submitted' OR w.review_status <> 'invited')
        LIMIT 1");
    $stmt->execute([$applicationId]);
    return $stmt->fetchColumn() === false;
}
