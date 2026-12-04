<?php
// app/helpers/formatting.php

function sanitize(?string $data): string {
    return htmlspecialchars(trim($data ?? ''), ENT_QUOTES, 'UTF-8');
}

function formatDate(?string $datetime, string $format = 'M d, Y h:i A'): string {
    if (!$datetime) return 'N/A';
    return date($format, strtotime($datetime));
}

/**
 * Shared status/stage labels for cross-module consistency.
 * Values are limited to statuses already defined by the application/schema.
 */
function statusLabel(?string $status): string
{
    $value = strtolower(trim((string)$status));
    $labels = [
        'active' => 'Active',
        'inactive' => 'Inactive',
        'hired' => 'Hired',
        'rejected' => 'Rejected',
        'withdrawn' => 'Withdrawn',
        'dormant' => 'Dormant',
        'pending_resumption' => 'Pending Resumption',
        'hr_processing' => 'Faculty Examination',
        'program_head_review' => 'Program Head Review (Legacy)',
        'teaching_demo' => 'Teaching Demonstration',
        'program_head_initial_interview' => 'Program Head Initial Interview',
        'academic_head_interview' => 'Academic Head Interview',
        'school_administration_interview' => 'School Administration Interview',
        'academic_head_review' => 'Academic Head Review (Legacy)',
        'admin_review' => 'School Administrator Review (Legacy)',
        'approved' => 'Approved',
        'denied' => 'Denied',
        'pull' => 'PULL / Reserved',
        'scheduled' => 'Scheduled',
        'completed' => 'Completed',
        'cancelled' => 'Cancelled',
        'not_processed' => 'Not Processed',
        'processing' => 'Processing',
        'failed' => 'Failed',
        'unverified' => 'Unverified',
        'verified' => 'Verified',
        'pending' => 'Pending',
        'recommended' => 'Recommended',
        'not_recommended' => 'Not Recommended',
    ];

    return $labels[$value] ?? ucwords(str_replace('_', ' ', $value));
}

function statusClass(?string $status): string
{
    $value = strtolower(trim((string)$status));
    $allowed = [
        'active', 'inactive', 'hired', 'rejected', 'withdrawn', 'dormant', 'pending_resumption',
        'hr_processing', 'program_head_review', 'teaching_demo',
        'program_head_initial_interview', 'academic_head_interview', 'school_administration_interview',
        'academic_head_review', 'admin_review', 'approved', 'denied', 'pull',
        'scheduled', 'completed', 'cancelled', 'not_processed',
        'processing', 'failed', 'unverified', 'verified', 'pending',
        'recommended', 'not_recommended'
    ];

    return in_array($value, $allowed, true) ? $value : 'pending';
}
