<?php
// Detailed Applicant Hiring Workflow Monitor View
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers/auth.php';
require_once __DIR__ . '/../../app/controllers/MonitoringController.php';

$pdo = Database::getConnection();
$controller = new MonitoringController($pdo);
$details = $controller->getQualificationMonitorData();

$baseUrl = BASE_URL;

// Stage pipeline definition mapped to schema ENUM values
$stages = [
    'hr_processing'        => 'Screening / Faculty Examination',
    'teaching_demo'        => 'Teaching Demo',
    'program_head_initial_interview' => 'Program Head Initial Interview',
    'academic_head_interview' => 'Academic Head Interview',
    'school_administration_interview' => 'School Administration Interview',
    'approved'             => 'Approved',
    'denied'               => 'Denied',
    'pull'                 => 'PULL / Reserved'
];

$stageKeys = array_keys($stages);
$currentStage = $details['current_stage'] ?? 'hr_processing';
$currentStageIndex = array_search($currentStage, $stageKeys);
if ($currentStageIndex === false) {
    $currentStageIndex = 0;
}

$statusMap = [
    'active'    => ['label' => 'Active',    'class' => 'm6-status-active'],
    'hired'     => ['label' => 'Hired',     'class' => 'm6-status-hired'],
    'approved'  => ['label' => 'Approved',  'class' => 'm6-status-hired'],
    'rejected'  => ['label' => 'Rejected',  'class' => 'm6-status-rejected'],
    'denied'    => ['label' => 'Denied',    'class' => 'm6-status-rejected'],
    'withdrawn' => ['label' => 'Withdrawn', 'class' => 'm6-status-withdrawn'],
    'pull'      => ['label' => 'PULL / Reserved', 'class' => 'm6-status-active']
];

$rawStatus = strtolower(trim($details['effective_status'] ?? $details['application_status'] ?? 'active'));
$statusMeta = $statusMap[$rawStatus] ?? ['label' => ucfirst($rawStatus), 'class' => 'm6-status-active'];

$pageTitle = "Hiring Pipeline Detail";
$extraCss = ['module6.css'];

require_once __DIR__ . '/../../app/views/layouts/header.php';
require_once __DIR__ . '/../../app/views/layouts/navbar.php';
require_once __DIR__ . '/../../app/views/layouts/sidebar.php';
?>

<main class="main-content">
  <div class="m6-container">
    <div class="m6-header">
      <div>
        <a href="<?= $baseUrl ?>/modules/module6-monitoring/hiring-monitor.php" class="m6-back-link">&larr; Back to Hiring Monitoring</a>
        <h2>Pipeline Overview: <?= htmlspecialchars($details['first_name'] . ' ' . $details['last_name']) ?></h2>
        <p class="m6-subtitle">Applying for <?= htmlspecialchars($details['position_title']) ?> (<?= htmlspecialchars($details['department_name']) ?>)</p>
      </div>
      <div>
        <span class="m6-status-chip <?= $statusMeta['class'] ?>"><?= htmlspecialchars($statusMeta['label']) ?></span>
      </div>
    </div>

    <!-- Workflow Visual Progression -->
    <div class="m6-card m6-workflow-card">
      <h3>Workflow Progress</h3>
      <div class="m6-stepper-wrapper">
        <div class="m6-stepper">
          <?php $i = 0; foreach ($stages as $key => $label): ?>
            <?php 
              $stepClass = '';
              if ($currentStage === 'approved') {
                  $stepClass = 'completed';
              } elseif ($i < $currentStageIndex) {
                  $stepClass = 'completed';
              } elseif ($i === $currentStageIndex) {
                  $stepClass = 'active';
              }
            ?>
            <div class="m6-step <?= $stepClass ?>">
              <div class="m6-step-circle"><?= $i + 1 ?></div>
              <div class="m6-step-label"><?= htmlspecialchars($label) ?></div>
            </div>
          <?php $i++; endforeach; ?>
        </div>
      </div>
    </div>

    <!-- Detailed Assessment & Demo Summary -->
    <div class="m6-grid-2col">
      <div class="m6-card">
        <h3>MAQ Qualification Summary</h3>
        <div class="m6-detail-row">
          <span class="m6-detail-label">MAQ Comparison:</span>
          <span class="m6-detail-val">
            <?= $details['alignment_percentage'] !== null ? (int)($details['matched_required'] ?? 0) . ' / ' . (int)($details['total_required'] ?? 0) . ' matched' : 'Not Assessed' ?>
          </span>
        </div>
        <div class="m6-detail-row">
          <span class="m6-detail-label">Criteria Matched:</span>
          <span class="m6-detail-val"><?= (int)($details['matched_required'] ?? 0) ?> / <?= (int)($details['total_required'] ?? 0) ?></span>
        </div>
        <p class="m6-text-muted"><small>Assessed on: <?= htmlspecialchars($details['assessment_date'] ?? 'N/A') ?></small></p>
      </div>

      <div class="m6-card">
        <h3>Teaching Demo / Evaluation Summary</h3>
        <div class="m6-detail-row">
          <span class="m6-detail-label">Demo Status:</span>
          <span class="m6-detail-val"><?= htmlspecialchars(ucfirst($details['demo_status'] ?? 'Not Scheduled')) ?></span>
        </div>
        <div class="m6-detail-row">
          <span class="m6-detail-label">Evaluation Score:</span>
          <span class="m6-detail-val"><?= $details['demo_score'] !== null ? htmlspecialchars($details['demo_score']) . ' / 100' : 'N/A' ?></span>
        </div>
        <div class="m6-detail-row">
          <span class="m6-detail-label">Evaluator Remarks:</span>
          <span class="m6-detail-val"><?= htmlspecialchars($details['demo_remarks'] ?? 'No evaluation notes recorded.') ?></span>
        </div>
      </div>
    </div>

    <!-- Audit Log Timeline -->
    <div class="m6-card">
      <h3>Workflow Audit History</h3>
      <?php if (empty($details['history'])): ?>
        <p class="m6-text-muted">No historical actions logged yet for this hiring process.</p>
      <?php else: ?>
        <div class="m6-timeline">
          <?php foreach ($details['history'] as $act): ?>
            <?php 
              $displayStage = $act['to_stage'] ?? ($act['from_stage'] ?? 'Workflow Step');
              $displayAction = str_replace('_', ' ', $act['action']);
            ?>
            <div class="m6-timeline-item">
              <div class="m6-timeline-dot"></div>
              <div class="m6-timeline-content">
                <div class="m6-timeline-header">
                  <strong><?= htmlspecialchars(ucwords(strtolower($displayAction))) ?></strong>
                  <span class="m6-text-muted"><?= htmlspecialchars($act['created_at']) ?></span>
                </div>
                <p class="m6-timeline-body"><?= htmlspecialchars($act['comments'] ?? 'No remarks provided.') ?></p>
                <small class="m6-text-muted">Performed by: <?= htmlspecialchars($act['performed_by_user'] ?? 'System User') ?> (<?= htmlspecialchars($act['user_role'] ?? 'User') ?>)</small>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
  </div>
</main>

<?php require_once __DIR__ . '/../../app/views/layouts/footer.php'; ?>