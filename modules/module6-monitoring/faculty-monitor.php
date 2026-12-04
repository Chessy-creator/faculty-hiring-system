<?php
// Faculty Qualification Monitoring View
require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers/auth.php';
require_once __DIR__ . '/../../app/controllers/MonitoringController.php';

$pdo = Database::getConnection();
$controller = new MonitoringController($pdo);
$facultyList = $controller->getFacultyMonitorData();

$pageTitle = "Faculty Qualification Monitoring";
$extraCss = ['module6.css'];
$baseUrl = BASE_URL;

require_once __DIR__ . '/../../app/views/layouts/header.php';
require_once __DIR__ . '/../../app/views/layouts/navbar.php';
require_once __DIR__ . '/../../app/views/layouts/sidebar.php';
?>

<main class="main-content">
  <div class="m6-container">
    <!-- Page Header -->
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
      <div>
        <h2 class="u-ex-b1b3c5a00e">Faculty Qualification Monitoring</h2>
        <p class="u-ex-3a8d051297">Review recorded education, certifications, research, and other qualifications of faculty members.</p>
      </div>
      <div class="d-flex align-items-center gap-2">
        <span class="badge u-ex-db4c8016cf">
          <?= count($facultyList) ?> <?= count($facultyList) === 1 ? 'Faculty Member' : 'Faculty Members' ?>
        </span>
        <a href="<?= $baseUrl ?>/modules/module6-monitoring/hiring-monitor.php" class="btn btn-outline-primary btn-sm d-inline-flex align-items-center gap-1">
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <polyline points="22 12 18 12 15 21 9 3 6 12 2 12"></polyline>
          </svg>
          Hiring Pipeline
        </a>
      </div>
    </div>

    <!-- Filter Card -->
    <div class="card mb-4 u-ex-68650c870e">
      <form method="GET" class="d-flex align-items-center gap-3 flex-wrap">
        <div class="u-ex-39014734bb">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="u-ex-e0532358b0">
            <circle cx="11" cy="11" r="8"></circle>
            <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
          </svg>
          <input type="text" name="search" class="form-control u-ex-bec7b467cd" placeholder="Search faculty by name or email..." value="<?= htmlspecialchars($_GET['search'] ?? '') ?>">
        </div>
        <button type="submit" class="btn btn-primary d-inline-flex align-items-center gap-2 u-ex-510263c044">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <circle cx="11" cy="11" r="8"></circle>
            <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
          </svg>
          Search
        </button>
        <?php if (!empty($_GET['search'])): ?>
          <a href="<?= $baseUrl ?>/modules/module6-monitoring/faculty-monitor.php" class="btn btn-secondary d-inline-flex align-items-center gap-1 u-ex-29784ab876">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <line x1="18" y1="6" x2="6" y2="18"></line>
              <line x1="6" y1="6" x2="18" y2="18"></line>
            </svg>
            Reset
          </a>
        <?php endif; ?>
      </form>
    </div>

    <!-- Faculty Grid / Empty State -->
    <?php if (empty($facultyList)): ?>
      <div class="card text-center p-5 u-ex-2ea81a1294">
        <div class="u-ex-b4ac084a1d">
          <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
            <path d="M22 10v6M2 10l10-5 10 5-10 5z"></path>
            <path d="M6 12v5c3 3 9 3 12 0v-5"></path>
          </svg>
        </div>
        <h3 class="u-ex-05024f0b0d">No Faculty Members Found</h3>
        <?php if (!empty($_GET['search'])): ?>
          <p class="u-ex-55947780aa">
            No faculty members match the search term "<strong><?= htmlspecialchars($_GET['search']) ?></strong>". Try checking for typos or clear the search.
          </p>
          <div>
            <a href="<?= $baseUrl ?>/modules/module6-monitoring/faculty-monitor.php" class="btn btn-outline-primary btn-sm">
              Clear Search Filter
            </a>
          </div>
        <?php else: ?>
          <p class="u-ex-5afecb60e1">
            There are currently no active faculty members registered in the system. When applicants complete the hiring process and are approved into faculty positions, their qualification records, certifications, and research will be tracked here.
          </p>
          <div class="d-flex justify-content-center gap-2">
            <a href="<?= $baseUrl ?>/modules/module6-monitoring/hiring-monitor.php" class="btn btn-primary btn-sm d-inline-flex align-items-center gap-1">
              View Hiring Pipeline &rarr;
            </a>
            <a href="<?= $baseUrl ?>/modules/module2-profile/applicants.php" class="btn btn-secondary btn-sm">
              Applicant Records
            </a>
          </div>
        <?php endif; ?>
      </div>
    <?php else: ?>
      <div class="m6-faculty-grid">
        <?php foreach ($facultyList as $fac): 
          $initials = strtoupper(substr($fac['first_name'] ?? 'F', 0, 1) . substr($fac['last_name'] ?? 'M', 0, 1));
        ?>
          <a class="m6-faculty-card m6-faculty-card-link" href="<?= $baseUrl ?>/modules/module6-monitoring/qualification-updates.php?faculty_id=<?= (int)$fac['faculty_id'] ?>" aria-label="View qualifications for <?= htmlspecialchars($fac['first_name'] . ' ' . $fac['last_name'], ENT_QUOTES, 'UTF-8') ?>">
            <div class="d-flex align-items-center justify-content-between mb-3">
              <div class="d-flex align-items-center gap-3">
                <div class="u-ex-2997080dfb">
                  <?= $initials ?>
                </div>
                <div>
                  <h3 class="u-ex-3041e2207d">
                    <?= htmlspecialchars($fac['first_name'] . ' ' . $fac['last_name']) ?>
                  </h3>
                  <span class="u-ex-96675181b3">
                    ID: #FAC-<?= str_pad((string)$fac['faculty_id'], 4, '0', STR_PAD_LEFT) ?>
                  </span>
                </div>
              </div>
              <span class="badge u-ex-d1eb2fa0c0">
                <?= htmlspecialchars($fac['faculty_status'] ?? 'Active') ?>
              </span>
            </div>

            <div class="u-ex-8ab07ff338">
              <div class="u-ex-428a1447c2">
                <?= htmlspecialchars($fac['position_title'] ?? 'Faculty Member') ?>
              </div>
              <div class="u-ex-66915e8ed9">
                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                  <path d="M3 21h18"></path>
                  <path d="M9 8h1"></path>
                  <path d="M9 12h1"></path>
                  <path d="M9 16h1"></path>
                  <path d="M14 8h1"></path>
                  <path d="M14 12h1"></path>
                  <path d="M14 16h1"></path>
                  <path d="M5 21V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2v16"></path>
                </svg>
                <?= htmlspecialchars($fac['department_name'] ?? 'Department Unassigned') ?>
              </div>
            </div>

            <div class="m6-fac-counts mb-3">
              <div class="m6-count-box">
                <span class="m6-count-num u-ex-518b095cee"><?= (int)$fac['count_education'] ?></span>
                <span class="m6-count-lbl">Degrees</span>
              </div>
              <div class="m6-count-box">
                <span class="m6-count-num u-ex-7aa3c9f6f4"><?= (int)$fac['count_certifications'] ?></span>
                <span class="m6-count-lbl">Certs / Licenses</span>
              </div>
              <div class="m6-count-box">
                <span class="m6-count-num u-ex-277c7e4cb0"><?= (int)$fac['count_research'] ?></span>
                <span class="m6-count-lbl">Research</span>
              </div>
              <div class="m6-count-box">
                <span class="m6-count-num u-ex-f24f64ee6e"><?= (int)$fac['count_training'] ?></span>
                <span class="m6-count-lbl">Trainings</span>
              </div>
            </div>

            <div class="m6-fac-actions mt-auto">
              <span class="btn btn-outline-primary btn-sm w-100 d-inline-flex align-items-center justify-content-center gap-1 u-ex-209cbf8563">
                <span>View Qualifications</span>
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                  <polyline points="9 18 15 12 9 6"></polyline>
                </svg>
              </span>
            </div>
          </a>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</main>

<?php require_once __DIR__ . '/../../app/views/layouts/footer.php'; ?>