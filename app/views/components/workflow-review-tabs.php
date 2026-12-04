<?php
// Navigation only: existing workflow access, stage gates, forms, and POST handlers remain on their original pages.
$workflowTabs = $workflowTabs ?? ['overview' => 'Overview', 'history' => 'History'];
$workflowDefaultTab = $workflowDefaultTab ?? 'overview';
$workflowErrorTab = $workflowErrorTab ?? '';
$workflowTabsRenderPart = $workflowTabsRenderPart ?? 'all';
require_once __DIR__.'/../../helpers/applicant_decision.php';
$workflowDecisionModes = isset($db, $process['id']) ? applicantDecisionModes($db, $process) : [];
if ($workflowDecisionModes && ($workflowDecisionPageEnabled ?? false)) {
    $workflowTabs['applicant-decision'] = 'Applicant Decision';
    $workflowDecisionFlash = $_SESSION['applicant_decision_error'][(int)$process['id']] ?? null;
    if (is_array($workflowDecisionFlash) && in_array($workflowDecisionFlash['mode'] ?? '', $workflowDecisionModes, true) && ($workflowDecisionFlash['stage'] ?? '') === $process['current_stage']) {
        $workflowErrorTab = 'applicant-decision';
    }
} else {
    $workflowDecisionModes = [];
}
$workflowEsc = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
?>
<?php if ($workflowTabsRenderPart === 'all' || $workflowTabsRenderPart === 'context'): ?>
<div class="m5-workflow-context" aria-label="Applicant and hiring stage">
    <div class="m5-workflow-context-identity">
        <span class="m5-workflow-context-caption">Applicant #<?= (int)$process['applicant_id'] ?></span>
        <strong><?= $workflowEsc(trim(($process['first_name'] ?? '') . ' ' . ($process['last_name'] ?? ''))) ?></strong>
        <span><?= $workflowEsc($process['position_name'] ?? '') ?><?= !empty($process['department_name']) ? ' · ' . $workflowEsc($process['department_name']) : '' ?></span>
    </div>
    <span class="m5-badge"><?= $workflowEsc(statusLabel($process['current_stage'] ?? '')) ?></span>
</div>
<?php endif; ?>
<?php if ($workflowTabsRenderPart === 'all' || $workflowTabsRenderPart === 'tabs'): ?>
<nav class="m5-workflow-tabs" data-workflow-tabs data-default-tab="<?= $workflowEsc($workflowDefaultTab) ?>" data-error-tab="<?= $workflowEsc($workflowErrorTab) ?>" role="tablist" aria-label="Applicant workflow sections">
    <?php foreach ($workflowTabs as $workflowKey => $workflowLabel): ?>
        <button type="button" role="tab" class="m5-workflow-tab" id="m5-workflow-tab-<?= $workflowEsc($workflowKey) ?>" data-workflow-tab="<?= $workflowEsc($workflowKey) ?>" aria-controls="m5-workflow-panel-<?= $workflowEsc($workflowKey) ?>" aria-selected="false" tabindex="-1"><?= $workflowEsc($workflowLabel) ?></button>
    <?php endforeach; ?>
</nav>
<?php endif; ?>
<?php if (($workflowTabsRenderPart === 'decision') && $workflowDecisionModes): ?>
    <?php include __DIR__.'/applicant-decision-panel.php'; ?>
<?php endif; ?>
