<?php
// Hiring Process Monitoring View
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers/auth.php';
require_once __DIR__ . '/../../app/controllers/MonitoringController.php';
require_once __DIR__ . '/../../app/helpers/workflow_status.php';

$pdo = Database::getConnection();
$controller = new MonitoringController($pdo);

$data = $controller->getHiringMonitorData();
$processList = $data['processList'];
$metrics     = $data['metrics'];
$departments = $data['departments'] ?? [];

$baseUrl = BASE_URL;

// Display mapping dictionaries
$stageMap = [
    'hr_processing'        => 'Screening / Faculty Examination',
    'program_head_initial_interview' => 'Program Head Initial Interview',
    'teaching_demo'        => 'Teaching Demo',
    'academic_head_interview' => 'Academic Head Interview',
    'school_administration_interview' => 'School Administration Interview',
    'approved'             => 'Approved',
    'denied'               => 'Denied',
    'dormant'              => 'Dormant',
    'pending_resumption' => 'Pending Resumption',
    'pull'                 => 'PULL / Reserved'
];

$statusMap = [
    'active'    => ['label' => 'Active',    'class' => 'm6-status-active'],
    'hired'     => ['label' => 'Hired',     'class' => 'm6-status-hired'],
    'approved'  => ['label' => 'Approved',  'class' => 'm6-status-hired'],
    'rejected'  => ['label' => 'Rejected',  'class' => 'm6-status-rejected'],
    'denied'    => ['label' => 'Denied',    'class' => 'm6-status-rejected'],
    'pull'      => ['label' => 'PULL / Reserved', 'class' => 'm6-status-active'],
    'dormant'   => ['label' => 'Dormant', 'class' => 'm6-status-withdrawn'],
    'withdrawn' => ['label' => 'Withdrawn', 'class' => 'm6-status-withdrawn'],
    'pending'   => ['label' => 'Pending',   'class' => 'm6-status-active']
];

$pageTitle = "Hiring Process Monitoring";
$extraCss = ['module6.css'];

require_once __DIR__ . '/../../app/views/layouts/header.php';
require_once __DIR__ . '/../../app/views/layouts/navbar.php';
require_once __DIR__ . '/../../app/views/layouts/sidebar.php';
?>

<main class="main-content">
  <div class="m6-container">
    <div class="m6-header">
      <div>
        <h2>Hiring Process Monitoring</h2>
        <p class="m6-subtitle">Track applicant progress through the established institutional hiring pipeline.</p>
      </div>
    </div>

    <!-- Overview Metrics Cards -->
    <div class="m6-metrics-grid">
      <div class="m6-card m6-metric-card">
        <div class="m6-metric-val"><?= (int)($metrics['total_active'] ?? 0) ?></div>
        <div class="m6-metric-lbl">Total Active Applications</div>
      </div>
      <div class="m6-card m6-metric-card">
        <div class="m6-metric-val"><?= (int)($metrics['count_demo'] ?? 0) ?></div>
        <div class="m6-metric-lbl">In Teaching Demo</div>
      </div>
      <div class="m6-card m6-metric-card">
        <div class="m6-metric-val"><?= (int)($metrics['count_academic_head'] ?? 0) ?></div>
        <div class="m6-metric-lbl">Academic Head Review</div>
      </div>
      <div class="m6-card m6-metric-card">
        <div class="m6-metric-val"><?= (int)($metrics['count_admin_review'] ?? 0) ?></div>
        <div class="m6-metric-lbl">School Administrator Review</div>
      </div>
      <div class="m6-card m6-metric-card">
        <div class="m6-metric-val m6-text-success"><?= (int)($metrics['count_hired'] ?? 0) ?></div>
        <div class="m6-metric-lbl">Hired Candidates</div>
      </div>
      <div class="m6-card m6-metric-card">
        <div class="m6-metric-val"><?= (int)($metrics['count_pull'] ?? 0) ?></div>
        <div class="m6-metric-lbl">PULL / Reserved</div>
      </div>
    </div>

    <!-- Filter Form -->
    <div class="m6-card m6-filter-card">
      <form method="GET" action="<?= $baseUrl ?>/modules/module6-monitoring/hiring-monitor.php" class="m6-filter-form">
        <div class="m6-form-group">
          <input type="text" name="search" class="m6-input" placeholder="Search applicant name..." value="<?= htmlspecialchars($_GET['search'] ?? '') ?>">
        </div>
        <div class="m6-form-group">
          <select name="department_id" class="m6-select" aria-label="Filter by department">
            <option value="">All Departments</option>
            <?php foreach ($departments as $department): ?>
              <option value="<?= (int)$department['id'] ?>" <?= (string)($_GET['department_id'] ?? '') === (string)$department['id'] ? 'selected' : '' ?>><?= htmlspecialchars($department['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="m6-form-group">
          <select name="attention" class="m6-select" aria-label="Filter by action needed">
            <option value="" <?= ($_GET['attention'] ?? '') === '' ? 'selected' : '' ?>>All Applications</option>
            <option value="action_required" <?= ($_GET['attention'] ?? '') === 'action_required' ? 'selected' : '' ?>>Open — Action Required</option>
          </select>
        </div>
        <div class="m6-form-group">
          <select name="stage" class="m6-select">
            <option value="">All Workflow Stages</option>
            <option value="hr_processing" <?= ($_GET['stage'] ?? '') === 'hr_processing' ? 'selected' : '' ?>>Screening / Faculty Examination</option>
            <option value="teaching_demo" <?= ($_GET['stage'] ?? '') === 'teaching_demo' ? 'selected' : '' ?>>Teaching Demo</option>
            <option value="program_head_initial_interview" <?= ($_GET['stage'] ?? '') === 'program_head_initial_interview' ? 'selected' : '' ?>>Program Head Initial Interview</option>
            <option value="academic_head_interview" <?= ($_GET['stage'] ?? '') === 'academic_head_interview' ? 'selected' : '' ?>>Academic Head Interview</option>
            <option value="school_administration_interview" <?= ($_GET['stage'] ?? '') === 'school_administration_interview' ? 'selected' : '' ?>>School Administration Interview</option>
            <option value="approved" <?= ($_GET['stage'] ?? '') === 'approved' ? 'selected' : '' ?>>Approved</option>
            <option value="denied" <?= ($_GET['stage'] ?? '') === 'denied' ? 'selected' : '' ?>>Denied</option>
            <option value="dormant" <?= ($_GET['stage'] ?? '') === 'dormant' ? 'selected' : '' ?>>Dormant</option>
            <option value="pending_resumption" <?= ($_GET['stage'] ?? '') === 'pending_resumption' ? 'selected' : '' ?>>Pending Resumption</option>
            <option value="pull" <?= ($_GET['stage'] ?? '') === 'pull' ? 'selected' : '' ?>>PULL / Reserved</option>
          </select>
        </div>
        <div class="m6-form-group">
          <select name="status" class="m6-select">
            <option value="">All Statuses</option>
            <option value="active" <?= ($_GET['status'] ?? '') === 'active' ? 'selected' : '' ?>>Active</option>
            <option value="hired" <?= ($_GET['status'] ?? '') === 'hired' ? 'selected' : '' ?>>Hired</option>
            <option value="rejected" <?= ($_GET['status'] ?? '') === 'rejected' ? 'selected' : '' ?>>Rejected</option>
            <option value="dormant" <?= ($_GET['status'] ?? '') === 'dormant' ? 'selected' : '' ?>>Dormant</option>
            <option value="pull" <?= ($_GET['status'] ?? '') === 'pull' ? 'selected' : '' ?>>PULL / Reserved</option>
            <option value="withdrawn" <?= ($_GET['status'] ?? '') === 'withdrawn' ? 'selected' : '' ?>>Withdrawn</option>
          </select>
        </div>
        <button type="submit" class="m6-btn m6-btn-primary">Filter</button>
        <a href="<?= $baseUrl ?>/modules/module6-monitoring/hiring-monitor.php" class="m6-btn m6-btn-secondary">Reset</a>
      </form>
    </div>

    <!-- Monitoring Table -->
    <div class="m6-card">
      <div class="m6-table-container">
        <table class="m6-table">
          <thead>
            <tr>
              <th>Applicant</th>
              <th>Target Position</th>
              <th>Department</th>
              <th>Current Activity</th>
              <th>Next Responsible</th>
              <th>Next Action</th>
              <th>Time in Stage</th>
              <th>Last Activity</th>
              <th>MAQ Match %</th>
              <th>Demo Score</th>
              <th>Overall Status</th>
              <th>Action</th>
            </tr>
          </thead>
          <tbody>
            <?php if (empty($processList)): ?>
              <tr>
                <td colspan="12" class="m6-empty-cell">No hiring process records found. Try adjusting your search or filters.</td>
              </tr>
            <?php else: ?>
              <?php foreach ($processList as $item): ?>
                <?php 
                  $rawStatus = strtolower(trim($item['effective_status'] ?? $item['application_status'] ?? 'active'));
                  $activity = workflowActivityStatus([
                      'current_stage' => $item['current_stage'],
                      'application_status' => $item['application_status'],
                      'teaching_demo_status' => $item['demo_status'] ?? '',
                      'teaching_demo_scheduled_at' => $item['demo_date'] ?? null,
                      'latest_workflow_action' => $item['latest_workflow_action'] ?? ''
                  ]);
                  $statusMeta = $statusMap[$rawStatus] ?? ['label' => statusLabel($rawStatus), 'class' => 'm6-status-active'];
                  $stageEnteredAt = $item['stage_entered_at'] ?? $item['started_at'] ?? null;
                  $lastActivityAt = $item['latest_workflow_activity_at'] ?? null;
                  $stageAgeLabel = 'No timestamp';
                  if (!empty($stageEnteredAt)) {
                      try {
                          $stageEntered = new DateTime((string)$stageEnteredAt);
                          $now = new DateTime();
                          $elapsedSeconds = max(0, $now->getTimestamp() - $stageEntered->getTimestamp());
                          $elapsedDays = intdiv($elapsedSeconds, 86400);
                          $elapsedHours = intdiv($elapsedSeconds % 86400, 3600);
                          $stageAgeLabel = $elapsedDays > 0 ? $elapsedDays . 'd ' . $elapsedHours . 'h' : ($elapsedHours > 0 ? $elapsedHours . 'h' : '<1h');
                      } catch (Exception $e) {
                          $stageAgeLabel = 'Unavailable';
                      }
                  }
                  $lastActionLabel = !empty($item['latest_workflow_action'])
                      ? ucwords(strtolower(str_replace('_', ' ', (string)$item['latest_workflow_action'])))
                      : 'No recorded activity';
                ?>
                <tr>
                  <td>
                    <strong><?= htmlspecialchars($item['first_name'] . ' ' . $item['last_name']) ?></strong><br>
                    <small class="m6-text-muted"><?= htmlspecialchars($item['email']) ?></small>
                  </td>
                  <td><?= htmlspecialchars($item['position_title']) ?></td>
                  <td><?= htmlspecialchars($item['department_name']) ?></td>
                  <td>
                    <span class="m6-stage-badge"><?= htmlspecialchars($activity['activity']) ?></span><br>
                    <small class="m6-text-muted"><?= htmlspecialchars($activity['stage_label']) ?></small>
                  </td>
                  <td><?= htmlspecialchars($activity['responsible']) ?></td>
                  <td class="m6-next-action-cell"><?= htmlspecialchars($activity['reason']) ?></td>
                  <td>
                    <strong><?= htmlspecialchars($stageAgeLabel) ?></strong><br>
                    <small class="m6-text-muted">Since stage entry</small>
                  </td>
                  <td>
                    <strong><?= htmlspecialchars($lastActionLabel) ?></strong><br>
                    <small class="m6-text-muted">
                      <?php if (!empty($lastActivityAt)): ?>
                        <?= htmlspecialchars(date('M j, Y g:i A', strtotime((string)$lastActivityAt))) ?>
                      <?php else: ?>
                        No workflow history
                      <?php endif; ?>
                    </small>
                  </td>
                  <td>
                    <?php if ($item['alignment_percentage'] !== null): ?>
                      <strong><?= (int)($item['matched_required'] ?? 0) ?> / <?= (int)($item['total_required'] ?? 0) ?></strong>
                      <small class="m6-text-muted">MAQ subjects matched</small>
                    <?php else: ?>
                      <span class="m6-text-muted">Not assessed</span>
                    <?php endif; ?>
                  </td>
                  <td>
                    <?= $item['demo_score'] !== null ? htmlspecialchars($item['demo_score']) . '/100' : '<span class="m6-text-muted">Pending</span>' ?>
                  </td>
                  <td>
                    <span class="m6-status-chip <?= $statusMeta['class'] ?>"><?= htmlspecialchars($statusMeta['label']) ?></span>
                  </td>
                  <td>
                    <a href="<?= $baseUrl ?>/modules/module6-monitoring/qualification-monitor.php?hp_id=<?= $item['hiring_process_id'] ?>" class="m6-btn m6-btn-sm m6-btn-primary">
                      View Pipeline
                    </a>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</main>

<script src="<?= $baseUrl ?>/public/assets/js/module6.js"></script>
<?php require_once __DIR__ . '/../../app/views/layouts/footer.php'; ?>