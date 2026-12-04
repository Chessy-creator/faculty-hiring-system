<?php
/**
 * Reusable Status Badge Component based on Sample UI
 * Expects: $status (string), optional $label (string)
 */
if (!isset($status)) {
    return;
}

$statusKey = strtolower(trim((string)$status));
$statusLabel = $label ?? ucwords(str_replace(['_', '-'], ' ', $statusKey));

$classMap = [
    'approved' => 'status-approved',
    'hired' => 'status-approved',
    'active' => 'status-approved',
    'verified' => 'status-approved',
    'completed' => 'status-approved',
    'highly_qualified' => 'status-approved',
    'confirmed' => 'status-approved',
    'recommended' => 'status-approved',

    'pending' => 'status-pending',
    'for_review' => 'status-pending',
    'hr_processing' => 'status-pending',
    'program_head_review' => 'status-pending',
    'program_head_initial_interview' => 'status-pending',
    'teaching_demo' => 'status-pending',
    'scheduled' => 'status-scheduled',
    'unverified' => 'status-pending',

    'teaching_demo' => 'status-teaching_demo',
    'academic_head_review' => 'status-academic_head_review',
    'academic_head_interview' => 'status-academic_head_review',
    'school_administration_interview' => 'status-admin_review',
    'admin_review' => 'status-admin_review',

    'denied' => 'status-denied',
    'pull' => 'status-pending',
    'rejected' => 'status-denied',
    'failed' => 'status-denied',
    'disqualified' => 'status-denied',
    'incomplete' => 'status-incomplete',
    'inactive' => 'status-inactive',
    'not_recommended' => 'status-not_recommended',
];

$badgeClass = $classMap[$statusKey] ?? 'status-info';
?>
<span class="badge <?= $badgeClass ?>">
    <?= htmlspecialchars($statusLabel) ?>
</span>
