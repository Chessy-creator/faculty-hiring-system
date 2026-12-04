<?php
// Legacy URL retained for bookmarks; faculty qualification monitoring is now read-only.
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers/auth.php';
require_once __DIR__ . '/../../app/controllers/MonitoringController.php';

$controller = new MonitoringController(Database::getConnection());
$facultyData = $controller->getFacultyQualificationProfile();

$baseUrl = BASE_URL;
$pageTitle = 'Faculty Qualification Profile';
$extraCss = ['module6.css'];

$categories = [
    'education' => 'Educational Attainment',
    'license' => 'Professional Licenses',
    'certification' => 'Certifications',
    'training' => 'Training & Seminars',
    'research' => 'Research',
    'teaching_experience' => 'Teaching Experience',
    'industry_experience' => 'Industry Experience',
    'other' => 'Other Qualifications',
];
$escape = static fn($value): string => htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
$qualificationGroups = [];
$verifiedCount = 0;
$unverifiedCount = 0;
if (isset($facultyData['faculty_id'])) {
    foreach ($facultyData['qualifications'] as $qualification) {
        $category = (string)($qualification['category'] ?? 'other');
        $qualificationGroups[$category][] = $qualification;
        if (!empty($qualification['is_verified'])) {
            $verifiedCount++;
        } else {
            $unverifiedCount++;
        }
    }
}

require_once __DIR__ . '/../../app/views/layouts/header.php';
require_once __DIR__ . '/../../app/views/layouts/navbar.php';
require_once __DIR__ . '/../../app/views/layouts/sidebar.php';
?>

<main class="main-content">
  <div class="m6-container">
    <div class="m6-header">
      <div>
        <a href="<?= $baseUrl ?>/modules/module6-monitoring/faculty-monitor.php" class="m6-back-link">&larr; Back to Faculty Monitoring</a>
        <h2>Faculty Qualification Profile</h2>
        <?php if (isset($facultyData['faculty_id'])): ?>
          <p class="m6-subtitle">
            <?= $escape($facultyData['first_name'] . ' ' . $facultyData['last_name']) ?>
            &middot; <?= $escape($facultyData['position_title'] ?? 'Faculty Member') ?>
            &middot; <?= $escape($facultyData['department_name'] ?? 'Department') ?>
          </p>
        <?php else: ?>
          <p class="m6-subtitle">Select a faculty member to review their recorded qualifications.</p>
        <?php endif; ?>
      </div>
    </div>

    <?php if (isset($facultyData['faculty_id'])): ?>
      <div class="m6-profile-summary m6-card">
        <div>
          <h3>Recorded Qualifications</h3>
          <p class="m6-text-muted">Read-only information from the existing applicant qualification records. Verification is managed in the Qualifications module.</p>
        </div>
        <div class="m6-profile-totals" aria-label="Qualification totals">
          <div><strong><?= count($facultyData['qualifications']) ?></strong><span>Total</span></div>
          <div><strong><?= $verifiedCount ?></strong><span>Verified</span></div>
          <div><strong><?= $unverifiedCount ?></strong><span>Unverified</span></div>
        </div>
      </div>

      <?php if (empty($facultyData['qualifications'])): ?>
        <div class="m6-card">
          <p class="m6-text-muted m6-profile-empty">No qualifications are currently recorded for this faculty member.</p>
        </div>
      <?php else: ?>
        <div class="m6-profile-categories">
          <?php foreach ($categories as $key => $label): ?>
            <?php if (empty($qualificationGroups[$key])) continue; ?>
            <section class="m6-card m6-profile-category" aria-label="<?= $escape($label) ?>">
              <div class="m6-profile-category-header">
                <h3><?= $escape($label) ?></h3>
                <span class="m6-profile-count"><?= count($qualificationGroups[$key]) ?> recorded</span>
              </div>
              <ul class="m6-qual-list">
                <?php foreach ($qualificationGroups[$key] as $q): ?>
                  <?php $expired = !empty($q['expiry_date']) && $q['expiry_date'] < date('Y-m-d'); ?>
                  <li class="m6-qual-item m6-profile-item">
                    <div class="m6-profile-item-heading">
                      <strong><?= $escape($q['title']) ?></strong>
                      <div class="m6-profile-badges">
                        <span class="m6-profile-status <?= !empty($q['is_verified']) ? 'm6-profile-verified' : 'm6-profile-unverified' ?>"><?= !empty($q['is_verified']) ? 'Verified' : 'Unverified' ?></span>
                        <?php if ($expired): ?><span class="m6-profile-status m6-profile-expired">Expired</span><?php endif; ?>
                      </div>
                    </div>
                    <?php if (!empty($q['institution'])): ?>
                      <div class="m6-profile-meta"><span>Institution / Organization:</span> <?= $escape($q['institution']) ?></div>
                    <?php endif; ?>
                    <?php if (!empty($q['date_obtained']) || !empty($q['expiry_date'])): ?>
                      <div class="m6-profile-meta">
                        <?php if (!empty($q['date_obtained'])): ?><span>Date obtained:</span> <?= $escape($q['date_obtained']) ?><?php endif; ?>
                        <?php if (!empty($q['date_obtained']) && !empty($q['expiry_date'])): ?> &middot; <?php endif; ?>
                        <?php if (!empty($q['expiry_date'])): ?><span>Expiry:</span> <?= $escape($q['expiry_date']) ?><?php endif; ?>
                      </div>
                    <?php endif; ?>
                    <?php if (trim((string)($q['description'] ?? '')) !== ''): ?>
                      <p class="m6-profile-description"><?= nl2br($escape($q['description'])) ?></p>
                    <?php endif; ?>
                  </li>
                <?php endforeach; ?>
              </ul>
            </section>
          <?php endforeach; ?>
          <?php foreach ($qualificationGroups as $key => $items): ?>
            <?php if (isset($categories[$key])) continue; ?>
            <section class="m6-card m6-profile-category">
              <div class="m6-profile-category-header"><h3><?= $escape(ucwords(str_replace('_', ' ', $key))) ?></h3><span class="m6-profile-count"><?= count($items) ?> recorded</span></div>
              <ul class="m6-qual-list">
                <?php foreach ($items as $q): ?>
                  <li class="m6-qual-item m6-profile-item">
                    <div class="m6-profile-item-heading"><strong><?= $escape($q['title']) ?></strong><span class="m6-profile-status <?= !empty($q['is_verified']) ? 'm6-profile-verified' : 'm6-profile-unverified' ?>"><?= !empty($q['is_verified']) ? 'Verified' : 'Unverified' ?></span></div>
                    <?php if (!empty($q['institution'])): ?><div class="m6-profile-meta"><?= $escape($q['institution']) ?></div><?php endif; ?>
                    <?php if (!empty($q['date_obtained'])): ?><div class="m6-profile-meta">Obtained: <?= $escape($q['date_obtained']) ?></div><?php endif; ?>
                    <?php if (!empty($q['description'])): ?><p class="m6-profile-description"><?= nl2br($escape($q['description'])) ?></p><?php endif; ?>
                  </li>
                <?php endforeach; ?>
              </ul>
            </section>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

      <?php if (!empty($facultyData['updates'])): ?>
        <section class="m6-card">
          <h3>Previous Qualification Log Entries</h3>
          <p class="m6-text-muted">Historical notes retained for reference. This page no longer accepts manual qualification logs.</p>
          <div class="m6-profile-history-scroll">
            <table class="m6-table">
              <thead><tr><th>Date Logged</th><th>Qualification</th><th>Recorded Action</th><th>Remarks</th><th>Recorded By</th></tr></thead>
              <tbody>
              <?php foreach ($facultyData['updates'] as $update): ?>
                <tr>
                  <td><?= $escape($update['date_logged']) ?></td>
                  <td><?= $escape($update['qualification_title'] ?? 'Qualification') ?></td>
                  <td><?= $escape(ucfirst($update['update_type'])) ?></td>
                  <td><?= $escape($update['description']) ?></td>
                  <td><?= $escape($update['logged_by_user'] ?? 'System User') ?></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </section>
      <?php endif; ?>

    <?php elseif (isset($facultyData['facultyList'])): ?>
      <div class="m6-card m6-selection-card">
        <div class="m6-card-heading">
          <div>
            <h3>Select Faculty Member</h3>
            <p class="m6-text-muted">Choose a faculty record to view its existing qualifications.</p>
          </div>
          <a href="<?= $baseUrl ?>/modules/module6-monitoring/faculty-monitor.php" class="m6-btn m6-btn-secondary">Open Faculty Monitoring</a>
        </div>
        <?php if (empty($facultyData['facultyList'])): ?>
          <p class="m6-text-muted">No faculty records available.</p>
        <?php else: ?>
          <div class="m6-faculty-picker">
            <?php foreach ($facultyData['facultyList'] as $fac): ?>
              <a class="m6-faculty-picker-item" href="<?= $baseUrl ?>/modules/module6-monitoring/qualification-updates.php?faculty_id=<?= (int)$fac['faculty_id'] ?>">
                <div>
                  <strong><?= $escape($fac['first_name'] . ' ' . $fac['last_name']) ?></strong>
                  <span><?= $escape($fac['position_title'] ?? 'Faculty Member') ?></span>
                  <small><?= $escape($fac['department_name'] ?? 'Department') ?></small>
                </div>
                <div class="m6-picker-stats"><span><?= (int)$fac['count_education'] ?> education</span><span><?= (int)$fac['count_certifications'] ?> certs/licenses</span><span><?= (int)$fac['count_research'] ?> research</span></div>
                <span class="m6-picker-arrow" aria-hidden="true">&rarr;</span>
              </a>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </div>
</main>

<?php require_once __DIR__ . '/../../app/views/layouts/footer.php'; ?>
