<?php
/**
 * Derived V2 hiring-pipeline activity/status helpers.
 * These values are derived from existing workflow stages, teaching-demo data,
 * application status, and workflow history. No new business states are stored.
 */

function workflowActivityStatus(array $process): array
{
    $stage = (string)($process['current_stage'] ?? 'hr_processing');
    $applicationStatus = strtolower((string)($process['application_status'] ?? $process['status'] ?? 'active'));
    $demoStatus = strtolower((string)($process['teaching_demo_status'] ?? $process['demo_status'] ?? ''));
    $demoScheduledAt = $process['teaching_demo_scheduled_at'] ?? $process['demo_date'] ?? null;
    $latestAction = strtoupper((string)($process['latest_workflow_action'] ?? ''));

    if ($stage === 'approved' || $applicationStatus === 'hired') {
        return [
            'stage_label' => 'Final Decision',
            'activity' => 'Approved / Hired',
            'responsible' => 'Completed',
            'can_proceed' => false,
            'reason' => 'The hiring process is complete.',
            'terminal' => true,
            'state' => 'completed',
        ];
    }

    if ($stage === 'denied' || $applicationStatus === 'rejected') {
        $reason = match($latestAction) {
            'HR_EXAM_CHECKLIST_FAILED' => 'Faculty Examination was failed.',
            'HR_DIRECT_REJECTION' => 'HR directly rejected the applicant with a recorded justification.',
            'PROGRAM_HEAD_DIRECT_REJECTION' => 'The Program Head directly rejected the applicant with a recorded justification.',
            'ACADEMIC_HEAD_DIRECT_REJECTION' => 'The Academic Head directly rejected the applicant with a recorded justification.',
            'SCHOOL_ADMIN_DIRECT_REJECTION' => 'The School Administrator directly rejected the applicant with a recorded justification.',
            default => 'The applicant was denied and will not proceed to the next stage.',
        };
        return [
            'stage_label' => 'Hiring Process',
            'activity' => 'DENIED',
            'responsible' => 'No further action',
            'can_proceed' => false,
            'reason' => $reason,
            'terminal' => true,
            'state' => 'denied',
        ];
    }

    if ($stage === 'pending_resumption') return ['stage_label'=>'Hiring Process','activity'=>'Pending Resumption','responsible'=>'HR','can_proceed'=>false,'reason'=>'Awaiting re-invitation and confirmation of the remaining activities.','terminal'=>false,'state'=>'pending'];

    if ($stage === 'dormant' || $applicationStatus === 'dormant') {
        $restarted = !empty($process['reactivated_application_id']) || $latestAction === 'DORMANT_APPLICANT_REACTIVATED';
        return ['stage_label'=>'Hiring Process','activity'=>$restarted?'Dormant — reactivated':'Dormant','responsible'=>$restarted?'Historical attempt':'HR','can_proceed'=>false,'reason'=>$restarted?'A new hiring attempt was created.':'HR may reactivate and re-invite the applicant when they return.','terminal'=>true,'state'=>'dormant'];
    }

    if ($stage === 'pull' || $applicationStatus === 'pull') {
        return [
            'stage_label' => 'Hiring Process',
            'activity' => 'PULL / Reserved',
            'responsible' => 'No current workflow action',
            'can_proceed' => false,
            'reason' => 'The applicant is reserved and has not been hired.',
            'terminal' => true,
            'state' => 'pull',
        ];
    }

    switch ($stage) {
        case 'hr_processing':
            return [
                'stage_label' => 'Faculty Examination',
                'activity' => 'Examination pending',
                'responsible' => 'Assigned Program Head / HR initial scheduling',
                'can_proceed' => false,
                'reason' => 'The assigned Program Head must record the examination result before the applicant can proceed.',
                'terminal' => false,
                'state' => 'pending',
            ];

        case 'teaching_demo':
            if ($demoStatus === 'scheduled' && $demoScheduledAt) {
                return [
                    'stage_label' => 'Teaching Demo',
                    'activity' => 'Scheduled',
                    'responsible' => 'Assigned evaluators',
                    'can_proceed' => false,
                    'reason' => 'The teaching demo is scheduled; evaluation must be completed before the initial interview.',
                    'terminal' => false,
                    'state' => 'scheduled',
                ];
            }

            if ($demoStatus === 'cancelled') {
                return [
                    'stage_label' => 'Teaching Demo',
                    'activity' => 'Cancelled — scheduling required',
                    'responsible' => 'Program Head',
                    'can_proceed' => false,
                    'reason' => 'The existing teaching demo is cancelled and must be scheduled again.',
                    'terminal' => false,
                    'state' => 'blocked',
                ];
            }

            return [
                'stage_label' => 'Teaching Demo',
                'activity' => 'Pending scheduling',
                'responsible' => 'Program Head',
                'can_proceed' => false,
                'reason' => 'Program Head must assign the teaching demo schedule.',
                'terminal' => false,
                'state' => 'pending',
            ];

        case 'program_head_initial_interview':
            return [
                'stage_label' => 'Program Head Initial Interview',
                'activity' => 'Interview pending',
                'responsible' => 'Program Head',
                'can_proceed' => false,
                'reason' => 'The single Program Head initial interview has not yet been completed.',
                'terminal' => false,
                'state' => 'pending',
            ];

        case 'academic_head_interview':
            return [
                'stage_label' => 'Academic Head Interview',
                'activity' => 'Interview pending',
                'responsible' => 'Academic Head',
                'can_proceed' => false,
                'reason' => 'Academic Head must complete the interview before School Administration.',
                'terminal' => false,
                'state' => 'pending',
            ];

        case 'school_administration_interview':
            return [
                'stage_label' => 'School Administration Interview',
                'activity' => 'Final decision pending',
                'responsible' => 'School Administrator',
                'can_proceed' => false,
                'reason' => 'School Administration must record the final hiring decision.',
                'terminal' => false,
                'state' => 'pending',
            ];

        // Legacy V1 records remain readable, but are explicitly identified.
        case 'program_head_review':
            return [
                'stage_label' => 'Program Head Review (Legacy)',
                'activity' => 'Legacy record — review/scheduling',
                'responsible' => 'Program Head',
                'can_proceed' => false,
                'reason' => 'This record uses a retained V1 workflow stage.',
                'terminal' => false,
                'state' => 'legacy',
            ];

        case 'academic_head_review':
            return [
                'stage_label' => 'Academic Head Review (Legacy)',
                'activity' => 'Legacy record — review required',
                'responsible' => 'Academic Head',
                'can_proceed' => false,
                'reason' => 'This record uses a retained V1 workflow stage.',
                'terminal' => false,
                'state' => 'legacy',
            ];

        case 'admin_review':
            return [
                'stage_label' => 'School Administrator Review (Legacy)',
                'activity' => 'Legacy record — final review',
                'responsible' => 'School Administrator',
                'can_proceed' => false,
                'reason' => 'This record uses a retained V1 workflow stage.',
                'terminal' => false,
                'state' => 'legacy',
            ];

        default:
            return [
                'stage_label' => statusLabel($stage),
                'activity' => 'Workflow status requires review',
                'responsible' => 'System review',
                'can_proceed' => false,
                'reason' => 'The current workflow stage is not recognized by the V2 pipeline map.',
                'terminal' => false,
                'state' => 'unknown',
            ];
    }
}

function workflowPipelineSteps(array $process): array
{
    $stage = (string)($process['current_stage'] ?? 'hr_processing');
    $latestAction = strtoupper((string)($process['latest_workflow_action'] ?? ''));
    $demoStatus = strtolower((string)($process['teaching_demo_status'] ?? $process['demo_status'] ?? ''));

    $steps = [
        ['key' => 'hr_processing', 'label' => 'Faculty Examination'],
        ['key' => 'teaching_demo', 'label' => 'Teaching Demo'],
        ['key' => 'program_head_initial_interview', 'label' => 'Program Head Initial Interview'],
        ['key' => 'academic_head_interview', 'label' => 'Academic Head Interview'],
        ['key' => 'school_administration_interview', 'label' => 'School Administration Interview'],
        ['key' => 'approved', 'label' => 'Final Decision'],
    ];

    $order = array_column($steps, 'key');
    $currentIndex = array_search($stage, $order, true);
    $denied = $stage === 'denied' || $latestAction === 'HR_EXAM_CHECKLIST_FAILED';
    $pulled = $stage === 'pull';
    $closedStage = (string)($process['closed_from_stage']??'');
    $closedStage = ['program_head_review'=>'teaching_demo','academic_head_review'=>'academic_head_interview','admin_review'=>'school_administration_interview'][$closedStage] ?? $closedStage;
    $closedAt = array_search($closedStage,$order,true);

    foreach ($steps as $i => &$step) {
        $step['state'] = 'pending';
        $step['detail'] = 'Waiting';

        if ($stage === 'dormant' || $stage === 'pending_resumption') {
            if ($closedAt!==false && $i<$closedAt) { $step['state']='completed'; $step['detail']='Completed before dormancy'; }
            elseif ($closedAt!==false && $i===$closedAt) { $step['state']='current'; $step['detail']=$stage==='pending_resumption'?'Awaiting resumption':'Dormant — suspended'; }
            else { $step['detail']='Not reached in this attempt'; }
            continue;
        }
        if ($denied) {
            $deniedAt = match ($latestAction) {
                'HR_EXAM_CHECKLIST_FAILED', 'HR_DIRECT_REJECTION' => 0,
                'PROGRAM_HEAD_INTERVIEW_DENIED' => 2,
                'PROGRAM_HEAD_DIRECT_REJECTION' => $closedAt!==false?$closedAt:1,
                'ACADEMIC_HEAD_DIRECT_REJECTION' => $closedAt!==false?$closedAt:3,
                'SCHOOL_ADMIN_DIRECT_REJECTION' => $closedAt!==false?$closedAt:4,
                'ACADEMIC_HEAD_NOT_RECOMMENDED' => 3,
                'SCHOOL_ADMIN_DENIED' => 4,
                default => 0,
            };
            if ($i < $deniedAt) {
                $step['state'] = 'completed';
                $step['detail'] = 'Completed';
            } elseif ($i === $deniedAt) {
                $step['state'] = 'current';
                $step['detail'] = 'DENIED — process stopped';
            } else {
                $step['detail'] = 'Not reached';
            }
            continue;
        }

        if ($pulled) {
            $step['state'] = 'completed';
            $step['detail'] = 'Completed before PULL';
            continue;
        }

        if ($stage === 'approved') {
            $step['state'] = 'completed';
            $step['detail'] = $i === 5 ? 'Approved / Hired' : match ($i) {
                0 => 'Exam/checklist passed',
                1 => 'Demo evaluated',
                2 => 'Interview completed',
                3 => 'Interview completed',
                4 => 'Final decision completed',
                default => 'Completed',
            };
            continue;
        }

        if ($currentIndex !== false) {
            if ($i < $currentIndex) {
                $step['state'] = 'completed';
                $step['detail'] = match ($i) {
                    0 => 'Exam/checklist passed',
                    1 => 'Demo evaluated',
                    2 => 'Interview completed',
                    3 => 'Interview completed',
                    4 => 'Final decision recorded',
                    default => 'Completed',
                };
            } elseif ($i === $currentIndex) {
                $step['state'] = 'current';
                $activity = workflowActivityStatus($process);
                $step['detail'] = $activity['activity'];
            }
        }
    }
    unset($step);

    if ($stage === 'hr_processing') {
        $steps[0]['detail'] = 'Examination pending';
    }
    if ($stage === 'teaching_demo' && $demoStatus === 'scheduled') {
        $steps[1]['detail'] = 'Scheduled';
    }
    if ($stage === 'denied') {
        $steps[] = ['key' => 'denied', 'label' => 'DENIED', 'state' => 'current', 'detail' => 'Process stopped'];
    } elseif ($stage === 'dormant') {
        $steps[] = ['key'=>'dormant','label'=>'Dormant','state'=>'current','detail'=>'Attempt suspended'];
    } elseif ($stage === 'pending_resumption') {
        $steps[] = ['key'=>'pending_resumption','label'=>'Pending Resumption','state'=>'current','detail'=>'Awaiting new itinerary'];
    } elseif ($stage === 'pull') {
        $steps[] = ['key' => 'pull', 'label' => 'PULL / Reserved', 'state' => 'current', 'detail' => 'Reserved'];
    }

    $skipped=explode(',',(string)($process['bypassed_stages']??''));
    foreach($steps as &$step)if(in_array($step['key'],$skipped,true)){$step['state']='bypassed';$step['detail']='Bypassed — not evaluated';}unset($step);
    return $steps;
}
