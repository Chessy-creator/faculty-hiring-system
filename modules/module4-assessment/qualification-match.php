<?php
require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers/auth.php';
require_once __DIR__ . '/../../app/helpers/access.php';
require_once __DIR__ . '/../../app/helpers/csrf.php';
require_once __DIR__ . '/../../app/middleware/RoleMiddleware.php';
require_once __DIR__ . '/../../app/services/QualificationMatchingService.php';
require_once __DIR__ . '/../../app/services/AssessmentService.php';

RoleMiddleware::allow('HR', 'Program Head', 'Academic Head', 'School Administrator');

$db = Database::getConnection();
$matchingService = new QualificationMatchingService($db);
$assessmentService = new AssessmentService($db);
$applicationId = (int)($_GET['application_id'] ?? 0);

if ($applicationId <= 0) {
    $_SESSION['flash_error'] = 'Invalid application selected.';
    header('Location: ' . BASE_URL . '/modules/module4-assessment/assessment.php');
    exit;
}

requireRecordAccess(canViewApplication($db,$applicationId));

// Load existing official assessment history before deciding whether this page is locked.
$history = $assessmentService->getApplicationHistory($applicationId);
$latestAssessment = $history[0] ?? null;
$isLocked = $latestAssessment !== null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_save_assessment'])) {
    if (!hasRole('HR')) { http_response_code(403); exit('Only HR can save assessments.'); }
    verifyCsrfToken($_POST['_csrf'] ?? null);
    $userId = getCurrentUserId();
    if ($userId === null) {
        http_response_code(403);
        exit('Authenticated assessor not found.');
    }

    try {
        $assessmentId = $assessmentService->runAndSaveAssessment($applicationId, $userId);
        $_SESSION['flash_success'] = 'Qualification assessment officially saved and locked.';
        header('Location: ' . BASE_URL . "/modules/module4-assessment/gap-analysis.php?id={$assessmentId}");
        exit;
    } catch (Throwable $e) {
        $_SESSION['flash_error'] = 'Failed to save assessment record: ' . $e->getMessage();
        header('Location: ' . BASE_URL . "/modules/module4-assessment/qualification-match.php?application_id={$applicationId}");
        exit;
    }
}

if ($isLocked) {
    $locked = $assessmentService->getAssessmentDetails((int)$latestAssessment['id']);
    if (!$locked) {
        $_SESSION['flash_error'] = 'The latest assessment snapshot could not be loaded.';
        header('Location: ' . BASE_URL . '/modules/module4-assessment/assessment.php');
        exit;
    }
    $applicantName = trim($locked['first_name'] . ' ' . ($locked['middle_name'] ? $locked['middle_name'] . ' ' : '') . $locked['last_name']);
    $positionName = $locked['position_name'];
    $maqVersionId = (int)$locked['maq_version_id'];
    $maqVersionName = $locked['maq_version_name'];
    $matchedCount = (int)$locked['matched_count'];
    $requiredCount = (int)$locked['required_count'];
    $breakdownRows = $locked['results'];
    // Display the full alternatives from the MAQ version attached to this
    // assessment, rather than whichever version is currently active.
    // The saved assessment result and notes remain authoritative; only
    // the read-only requirement structure is enriched for presentation.
    $versionStructure = $matchingService->getRequirementStructureForVersion(
        $applicationId,
        $maqVersionId
    );
    foreach ($breakdownRows as &$savedRow) {
        $subjectKey = mb_strtolower(trim((string)($savedRow['criterion'] ?? '')));
        if (isset($versionStructure[$subjectKey])) {
            $savedRow['requirement_structure'] = $versionStructure[$subjectKey];
        }
    }
    unset($savedRow);
} else {
    $liveData = $matchingService->evaluateApplication($applicationId);
    if (isset($liveData['error'])) {
        $_SESSION['flash_error'] = $liveData['error'];
        header('Location: ' . BASE_URL . '/modules/module4-assessment/assessment.php');
        exit;
    }
    $applicantName = $liveData['applicant_name'];
    $positionName = $liveData['position_name'];
    $maqVersionId = $liveData['maq_version_id'];
    $maqVersionName = $liveData['maq_version_name'];
    $matchedCount = $liveData['matched_count'];
    $requiredCount = $liveData['required_count'];
    $breakdownRows = $liveData['criteria'];
}

$pageTitle = 'Qualification Assessment - ' . $applicantName;
require_once __DIR__ . '/../../app/views/layouts/header.php';
require_once __DIR__ . '/../../app/views/layouts/navbar.php';
require_once __DIR__ . '/../../app/views/layouts/sidebar.php';

// Filter matched and missing items
$matchedList = [];
$missingList = [];
foreach ($breakdownRows as $row) {
    if (($row['status'] ?? '') === 'matched') {
        $matchedList[] = $row;
    } else {
        $missingList[] = $row;
    }
}
?>
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/extracted-inline.css?v=<?= time() ?>">
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/module4.css?v=<?= time() ?>">
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/maq-reference.css">
<!-- Print styles are maintained in the external module4.css stylesheet. -->
<!--
@page { size: A4 portrait; margin: 12mm; }
html, body { background: #fff !important; }
.app-navbar, .app-sidebar, .app-footer { display: none !important; }
.app-layout { display: block !important; min-height: 0 !important; width: 100% !important; background: #fff !important; }
.main-content { display: block !important; width: 100% !important; margin: 0 !important; padding: 0 !important; background: #fff !important; }
.m4-container { width: 100% !important; max-width: none !important; margin: 0 !important; padding: 0 !important; }
.m4-breadcrumb { display: none !important; }
.m4-header > .d-flex { display: none !important; }
.m4-assessment-status-bar { display: none !important; }
.m4-container .alert { display: none !important; }
.m4-card, .m4-summary-card, .m4-summary-grid > * { break-inside: avoid; page-break-inside: avoid; }
-->

<main class="main-content">
<div class="m4-container">
    <?php if (isset($_SESSION['flash_success'])): ?>
        <div class="alert alert-success"><?= htmlspecialchars($_SESSION['flash_success']); unset($_SESSION['flash_success']); ?></div>
    <?php endif; ?>
    <?php if (isset($_SESSION['flash_error'])): ?>
        <div class="alert alert-danger"><?= htmlspecialchars($_SESSION['flash_error']); unset($_SESSION['flash_error']); ?></div>
    <?php endif; ?>

    <!-- Breadcrumb (Sample UI Page 4) -->
    <div class="m4-breadcrumb">
        <a href="<?= BASE_URL ?>/modules/module4-assessment/assessment.php">&larr; Back to Assessment Directory</a>
    </div>

    <!-- Page Header with Actions (Sample UI Page 4) -->
    <div class="m4-header">
        <div>
            <h2>Qualification Assessment</h2>
            <p class="m4-subtitle">
                <strong><?= htmlspecialchars($applicantName) ?></strong> &bull; <?= htmlspecialchars($positionName) ?> &bull; MAQ <?= htmlspecialchars($maqVersionName) ?>
            </p>
            <a class="maq-reference-link" href="<?= htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8') ?>/modules/module4-assessment/maq-reference.php?version_id=<?= (int)$maqVersionId ?>&amp;from=assessment&amp;application_id=<?= (int)$applicationId ?>" target="_blank" rel="noopener noreferrer">&#128196; View MAQ reference &nearr;</a>
        </div>
        <div class="d-flex align-items-center gap-2">
            <button type="button" class="btn btn-secondary btn-sm" onclick="window.print()">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path>
                    <polyline points="7 10 12 15 17 10"></polyline>
                    <line x1="12" y1="15" x2="12" y2="3"></line>
                </svg>
                <span>Export Report</span>
            </button>

            <?php if (!$isLocked && hasRole('HR')): ?>
                <form method="POST" action="" class="m4-action-form">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrfToken()) ?>">
                    <input type="hidden" name="action_save_assessment" value="1">
                    <button type="submit" class="btn btn-primary btn-sm">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <polyline points="9 11 12 14 22 4"></polyline>
                            <path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"></path>
                        </svg>
                        <span>Save &amp; Lock Assessment</span>
                    </button>
                </form>
            <?php else: ?>
                <a href="<?= BASE_URL ?>/modules/module5-workflow/hiring-process.php" class="btn btn-primary btn-sm">
                    <span>Proceed to Workflow &rarr;</span>
                </a>
            <?php endif; ?>
        </div>
    </div>

    <!-- MAQ Comparison Summary -->
    <section class="m4-summary-grid">
        <div class="m4-gauge-card">
            <span class="m4-gauge-card-title">MAQ Comparison</span>
            <div class="m4-match-count">
                <?= (int)$matchedCount ?> / <?= (int)$requiredCount ?>
            </div>
            <div class="m4-match-caption">MAQ subjects matched</div>
            <p class="m4-gauge-note u-ex-4bb90035c3">
                <?= empty($missingList) ? 'No missing MAQ subjects identified from recorded qualification evidence. Verification is separate.' : count($missingList) . ' subject requirement(s) require attention.' ?>
            </p>
        </div>

        <!-- Matched Qualifications -->
        <div class="m4-qual-card">
            <div class="m4-qual-card-header">
                <span class="m4-qual-card-title">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#059669" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <polyline points="20 6 9 17 4 12"></polyline>
                    </svg>
                    <span>Matched Requirements</span>
                </span>
                <span class="m4-points-tag points-positive"><?= count($matchedList) ?> matched</span>
            </div>
            <div class="m4-qual-list">
                <?php if (empty($matchedList)): ?>
                    <p class="text-muted u-ex-ae1d0eaee6">No matched MAQ subject requirements found.</p>
                <?php else: ?>
                    <?php foreach (array_slice($matchedList, 0, 5) as $m): ?>
                        <div class="m4-qual-item">
                            <span class="m4-qual-icon match">&check;</span>
                            <div>
                                <div class="m4-qual-text"><?= htmlspecialchars($m['criterion']) ?></div>
                                <div class="m4-qual-sub"><?= htmlspecialchars($m['notes'] ?: 'Matched against the configured MAQ requirement') ?></div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>

        <!-- Missing / Gaps -->
        <div class="m4-qual-card">
            <div class="m4-qual-card-header">
                <span class="m4-qual-card-title">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#dc2626" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="12" cy="12" r="10"></circle>
                        <line x1="12" y1="8" x2="12" y2="12"></line>
                        <line x1="12" y1="16" x2="12.01" y2="16"></line>
                    </svg>
                    <span>Missing / Gaps</span>
                </span>
                <span class="m4-points-tag points-negative"><?= count($missingList) ?> missing</span>
            </div>
            <div class="m4-qual-list">
                <?php if (empty($missingList)): ?>
                    <div class="m4-qual-item">
                        <span class="m4-qual-icon match">&check;</span>
                        <div class="m4-qual-text">No missing MAQ subject requirements identified by the deterministic comparison.</div>
                    </div>
                <?php else: ?>
                    <?php foreach (array_slice($missingList, 0, 5) as $g): ?>
                        <div class="m4-qual-item">
                            <span class="m4-qual-icon gap">&excl;</span>
                            <div>
                                <div class="m4-qual-text"><?= htmlspecialchars($g['criterion']) ?></div>
                                <div class="m4-qual-sub"><?= htmlspecialchars($g['notes'] ?: 'Requirement not evidenced in the applicant qualification records') ?></div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </section>

    <!-- Detailed Criteria Breakdown Table Card (Sample UI Page 4) -->
    <section class="m4-breakdown-card">
        <div class="m4-breakdown-header">
            <h3>MAQ Requirement Structure</h3>
            <p class="m4-text-muted u-ex-a6ba6e1d4a">Accepted qualifications are alternatives within a qualification group. An applicant does not need every listed alternative.</p>
            <?php foreach ($breakdownRows as $row): ?>
                <div class="u-ex-8b38e0ca38">
                    <div class="u-ex-8a84800a49">
                        <div><strong><?= htmlspecialchars($row['criterion']) ?></strong><?php if (!empty($row['description'])): ?><div class="m4-text-muted u-ex-96ad6099e2"><?= htmlspecialchars($row['description']) ?></div><?php endif; ?></div>
                        <span class="m4-badge <?= ($row['status'] ?? '') === 'matched' ? 'm4-badge-success' : 'm4-badge-danger' ?>"><?= ($row['status'] ?? '') === 'matched' ? '&check; Subject satisfied' : '&excl; Subject not satisfied' ?></span>
                    </div>
                    <?php $structure = $row['requirement_structure'] ?? []; ?>
                    <?php if ($isLocked && !empty($structure)): ?><p class="m4-text-muted">Accepted alternatives are shown from the saved assessment's MAQ version. The locked finding and evidence are preserved; alternative options are not additional required degrees.</p><?php endif; ?>
                    <?php if (!empty($structure['qualification_groups'])): ?>
                        <div class="u-ex-d6f2af6e0a"><strong>Qualification groups / accepted alternatives</strong></div>
                        <?php foreach ($structure['qualification_groups'] as $group): ?>
                            <?php $groupMatched = $isLocked ? str_contains((string)($row['notes'] ?? ''), 'Matched qualification group: "' . $group['group_name'] . '"') : !empty($group['matched']); ?>
                            <div class="u-ex-f4c6c7991b">
                                <div><strong><?= htmlspecialchars($group['group_name']) ?></strong><?php if (!empty($group['group_code'])): ?> <small class="m4-text-muted">(<?= htmlspecialchars($group['group_code']) ?>)</small><?php endif; ?>
                                    <span class="m4-badge <?= $groupMatched ? 'm4-badge-success' : 'm4-badge-info' ?> u-ex-391ef1246f"><?= $groupMatched ? '&check; Group satisfied' : 'Alternative group' ?></span>
                                </div>
                                <ul class="u-ex-dde21ad915">
                                    <?php foreach ($group['options'] as $option): ?>
                                        <?php $optionMatched = $isLocked ? ($groupMatched && str_contains((string)($row['notes'] ?? ''), 'accepted option: "' . $option['qualification_name'] . '"')) : !empty($option['matched']); ?>
                                        <li class="u-ex-fdf33f2304">
                                            <?= htmlspecialchars($option['qualification_name']) ?>
                                            <?php if ($optionMatched): ?>
                                                <span class="m4-badge m4-badge-success">&check; Applicant evidence matched</span>
                                                <?php if (!$isLocked && !empty($option['evidence'])): ?>
                                                    <div class="m4-text-muted u-ex-f909033378">Evidence: <?= htmlspecialchars($option['evidence']) ?></div>
                                                <?php endif; ?>
                                            <?php else: ?>
                                                <span class="m4-badge m4-badge-info">Accepted alternative</span>
                                            <?php endif; ?>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    <?php if (!empty($structure['eligibility_requirements'])): ?>
                        <div class="u-ex-d6f2af6e0a"><strong>Eligibility / requirement context</strong></div>
                        <ul class="u-ex-dde21ad915">
                            <?php foreach ($structure['eligibility_requirements'] as $req): ?>
                                <li class="u-ex-2e00326881"><span class="m4-badge <?= ($req['requirement_type'] ?? '') === 'required' ? 'm4-badge-danger' : 'm4-badge-warning' ?>"><?= strtoupper(htmlspecialchars($req['requirement_type'] ?? 'required')) ?></span> <?= htmlspecialchars($req['requirement']) ?> <?php if (!empty($req['matched'])): ?><span class="m4-badge m4-badge-success">&check; Satisfied</span><?php elseif ($isLocked): ?><span class="m4-badge m4-badge-info">See saved assessment finding</span><?php else: ?><span class="m4-badge m4-badge-danger">&excl; Not evidenced</span><?php endif; ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>

            <h3 class="u-ex-49fcd855ce">MAQ Subject Qualification Breakdown</h3>
            <p>Based on the configured MAQ version. A recorded qualification match is not proof of document verification or a final hiring decision.</p>
        </div>
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>MAQ Subject</th>
                        <th>Assessment finding</th>
                        <th>Remarks / Notes</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($breakdownRows as $row): 
                        $isMatched = ($row['status'] ?? '') === 'matched';
                    ?>
                        <tr>
                            <td>
                                <strong><?= htmlspecialchars($row['criterion']) ?></strong>
                                <?php if (!empty($row['description'])): ?>
                                    <br><small class="text-muted"><?= htmlspecialchars($row['description']) ?></small>
                                <?php endif; ?>
                            </td>
                            <td><span class="badge <?= $isMatched ? 'status-approved' : 'status-danger' ?>"><?= $isMatched ? 'Matched MAQ subject' : 'MAQ subject requires attention' ?></span></td>
                            <td><?= htmlspecialchars($row['notes'] ?? '—') ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- Bottom Assessment Status Bar (Sample UI Page 4) -->
    <div class="m4-assessment-status-bar">
        <div class="m4-status-meta">
            <span class="m4-status-title">Assessment Status: <?= $isLocked ? 'Locked Official Record' : 'Live Evaluation Preview' ?></span>
            <span class="m4-status-assessor">Engine: Rule-Based Deterministic MAQ Evaluator &bull; MAQ Version: #<?= (int)$maqVersionId ?></span>
        </div>
        <div class="m4-status-actions">
            <a href="<?= BASE_URL ?>/modules/module4-assessment/assessment-history.php?application_id=<?= $applicationId ?>" class="btn btn-secondary btn-sm">
                View History (<?= count($history) ?>)
            </a>
            <?php if (!$isLocked && hasRole('HR')): ?>
                <form method="POST" action="" class="m4-action-form">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrfToken()) ?>">
                    <input type="hidden" name="action_save_assessment" value="1">
                    <button type="submit" class="btn btn-primary btn-sm">Save &amp; Lock Record &rarr;</button>
                </form>
            <?php endif; ?>
        </div>
    </div>
</div>
</main>
<?php require_once __DIR__ . '/../../app/views/layouts/footer.php'; ?>
