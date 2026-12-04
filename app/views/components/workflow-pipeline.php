<?php
require_once __DIR__ . '/../../helpers/workflow_status.php';
require_once __DIR__ . '/../../models/ApplicantNotification.php';
if (!empty($process)):
    $pipelineStatus = workflowActivityStatus($process);
    $pipelineSteps = workflowPipelineSteps($process);
?>
<div class="m5-card workflow-activity-card">
    <div class="m5-card-header">
        <div>
            <h3 class="m5-card-title">Current Hiring Activity</h3>
            <div class="workflow-section-subtitle">Who acts next and what is currently waiting</div>
        </div>
        <span class="m5-badge"><?= htmlspecialchars($pipelineStatus['activity']) ?></span>
    </div>
    <div class="m5-info-grid">
        <div class="m5-info-item"><span class="m5-info-label">Current Stage</span><span class="m5-info-value"><?= htmlspecialchars($pipelineStatus['stage_label']) ?></span></div>
        <div class="m5-info-item"><span class="m5-info-label">Responsible</span><span class="m5-info-value"><?= htmlspecialchars($pipelineStatus['responsible']) ?></span></div>
        <div class="m5-info-item"><span class="m5-info-label">Can Proceed</span><span class="m5-info-value"><?= $pipelineStatus['can_proceed'] ? 'Yes' : 'No — current activity is not complete' ?></span></div>
        <div class="m5-info-item"><span class="m5-info-label">Why / Next Requirement</span><span class="m5-info-value workflow-requirement-value"><?= htmlspecialchars($pipelineStatus['reason']) ?></span></div>
    </div>
    <div class="workflow-stage-rail">
        <?php foreach ($pipelineSteps as $step): ?>
            <div class="workflow-stage-step is-<?= htmlspecialchars($step['state']) ?>">
                <div class="workflow-stage-label"><?= htmlspecialchars($step['label']) ?></div>
                <div class="workflow-stage-detail"><?= htmlspecialchars($step['detail']) ?></div>
            </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>
