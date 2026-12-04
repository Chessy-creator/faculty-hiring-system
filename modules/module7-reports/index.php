<?php
/** Recruitment Analytics — Module 7 landing page (read-only). */
require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers/auth.php';
require_once __DIR__ . '/../../app/services/RecruitmentAnalyticsService.php';
require_once __DIR__ . '/../../app/services/RecruitmentCsvService.php';
checkRole(['HR', 'Program Head', 'Academic Head', 'School Administrator']);

$role = normalizeRoleName($_SESSION['user']['role_name'] ?? '');
$userId = (int)($_SESSION['user']['id'] ?? 0);
$analyticsService = new RecruitmentAnalyticsService(Database::getConnection());
$departments = $analyticsService->departments($role, $userId);
$departmentsById = [];
foreach ($departments as $department) {
    $departmentsById[(int)$department['id']] = $department['name'];
}

$rawDepartment = $_GET['department_id'] ?? '';
if (!is_string($rawDepartment) || ($rawDepartment !== '' && (!ctype_digit($rawDepartment) || (int)$rawDepartment < 1))) {
    http_response_code(400);
    exit('Invalid department filter.');
}
$departmentId = $rawDepartment === '' ? null : (int)$rawDepartment;
if ($departmentId !== null && !isset($departmentsById[$departmentId])) {
    http_response_code(403);
    exit('You do not have access to the selected department.');
}

$timezone = new DateTimeZone(APP_TIMEZONE);
$today = new DateTimeImmutable('today', $timezone);
$preset = $_GET['period'] ?? 'year';
if (!is_string($preset) || !in_array($preset, ['today', 'week', 'month', 'year', 'custom'], true)) {
    $preset = 'year';
}
$dateError = '';
switch ($preset) {
    case 'today':
        $start = $today;
        $end = $today;
        break;
    case 'week':
        $start = $today->modify('monday this week');
        $end = $today;
        break;
    case 'month':
        $start = $today->modify('first day of this month');
        $end = $today;
        break;
    case 'custom':
        $from = $_GET['date_from'] ?? '';
        $to = $_GET['date_to'] ?? '';
        $parse = static function ($value) use ($timezone): ?DateTimeImmutable {
            if (!is_string($value)) {
                return null;
            }
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $timezone);
            return $date && $date->format('Y-m-d') === $value ? $date : null;
        };
        $start = $parse($from);
        $end = $parse($to);
        if ($start === null || $end === null || $end < $start || $start->diff($end)->days > 1095) {
            $dateError = 'Choose a valid start and end date, up to three years apart.';
            $start = $today->modify('first day of this year');
            $end = $today;
        }
        break;
    default:
        $start = $today->modify('first day of this year');
        $end = $today;
}
$startDate = $start->format('Y-m-d');
$endDate = $end->format('Y-m-d');
$endExclusive = $end->modify('+1 day')->format('Y-m-d 00:00:00');
$span = $start->diff($end)->days;
$granularity = $preset === 'year' || $span > 45 ? 'monthly' : 'daily';
$analytics = $dateError ? null : $analyticsService->summarize(
    $startDate . ' 00:00:00', $endExclusive, $role, $userId, $departmentId, $granularity
);

$escape = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$number = static fn($value): string => number_format((int)$value);
$prettyStage = static function (string $stage): string {
    $labels = [
        'hr_processing' => 'Faculty Examination',
        'teaching_demo' => 'Teaching Demonstration',
        'program_head_initial_interview' => 'Program Head Interview',
        'program_head_review' => 'Program Head Review',
        'academic_head_interview' => 'Academic Head Interview',
        'academic_head_review' => 'Academic Head Review',
        'school_administration_interview' => 'School Administrator Interview',
        'admin_review' => 'School Administrator Review',
        'not_started' => 'Not Yet Started',
    ];
    return $labels[$stage] ?? ucwords(str_replace('_', ' ', $stage));
};
$selectedQuery = [
    'period' => $preset,
    'department_id' => $departmentId ?? '',
    'date_from' => $preset === 'custom' ? $startDate : '',
    'date_to' => $preset === 'custom' ? $endDate : '',
];

if ($analytics !== null && ($_GET['export'] ?? '') === 'csv') {
    $reportScope = $departmentId === null
        ? ($role === 'program head' ? 'Assigned departments' : 'All departments')
        : $departmentsById[$departmentId];
    RecruitmentCsvService::send($analytics, $startDate, $endDate, $reportScope);
    exit;
}

$pageTitle = 'Recruitment Reports';
$extraCss = ['module7-analytics.css'];
require_once __DIR__ . '/../../app/views/layouts/header.php';
require_once __DIR__ . '/../../app/views/layouts/navbar.php';
require_once __DIR__ . '/../../app/views/layouts/sidebar.php';
?>
<main class="main-content analytics-page">
    <header class="analytics-header">
        <div>
            <span class="analytics-eyebrow">RECRUITMENT INSIGHTS</span>
            <h1>Recruitment Reports</h1>
            <p>Applications, hiring decisions, recruitment trends, and department performance.</p>
        </div>
        <div class="analytics-header-actions">
            <span class="analytics-scope"><?= $escape($start->format('M j, Y')) ?> – <?= $escape($end->format('M j, Y')) ?></span>
            <?php if ($analytics !== null): ?>
                <a class="btn btn-primary" href="?<?= $escape(http_build_query($selectedQuery + ['export' => 'csv'])) ?>">Export CSV</a>
                <button type="button" class="btn btn-secondary" id="analytics-print">Print</button>
            <?php endif; ?>
        </div>
    </header>

    <section class="analytics-filter-card" aria-label="Report filters">
        <form method="get" action="" class="analytics-filters<?= $preset === 'custom' ? ' analytics-show-custom' : '' ?>" id="analytics-filter-form">
            <div class="analytics-field">
                <label for="period">Reporting period</label>
                <select id="period" name="period">
                    <?php foreach (['today' => 'Today', 'week' => 'This week', 'month' => 'This month', 'year' => 'This year', 'custom' => 'Custom range'] as $key => $label): ?>
                        <option value="<?= $key ?>" <?= $preset === $key ? 'selected' : '' ?>><?= $label ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="analytics-field">
                <label for="department_id">Department</label>
                <select id="department_id" name="department_id">
                    <option value=""><?= $role === 'program head' ? 'My departments' : 'All departments' ?></option>
                    <?php foreach ($departments as $department): ?>
                        <option value="<?= (int)$department['id'] ?>" <?= $departmentId === (int)$department['id'] ? 'selected' : '' ?>><?= $escape($department['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="analytics-field analytics-custom-date">
                <label for="date_from">From</label>
                <input type="date" id="date_from" name="date_from" value="<?= $escape($preset === 'custom' ? (is_string($from ?? null) ? $from : '') : $startDate) ?>">
            </div>
            <div class="analytics-field analytics-custom-date">
                <label for="date_to">To</label>
                <input type="date" id="date_to" name="date_to" value="<?= $escape($preset === 'custom' ? (is_string($to ?? null) ? $to : '') : $endDate) ?>">
            </div>
            <div class="analytics-filter-actions">
                <button type="submit" class="btn btn-primary">Apply filters</button>
                <a href="index.php" class="btn btn-secondary">Reset</a>
            </div>
        </form>
    </section>

    <?php if ($dateError): ?>
        <div class="analytics-error" role="alert"><?= $escape($dateError) ?></div>
    <?php else: ?>
        <?php
            $registration = $analytics['registration'];
            $completed = $analytics['completed_decisions'];
            $received = $analytics['received'];
            $cohortTotal = max(1, $registration['registered']);
            $outcomeLabels = [
                'hired' => ['Hired', 'success'],
                'rejected' => ['Denied', 'danger'],
                'reserved' => ['PULL / Reserved', 'warning'],
                'withdrawn' => ['Withdrawn', 'neutral'],
                'active' => ['In progress', 'info'],
            ];
        ?>
        <section class="analytics-metrics" aria-label="Key recruitment statistics">
            <article class="analytics-metric"><span>Submissions received</span><strong><?= $number($received['total']) ?></strong><small>Outlook &amp; web intake records</small></article>
            <article class="analytics-metric"><span>Official registrations</span><strong><?= $number($registration['registered']) ?></strong><small><?= $number($registration['unique_applicants']) ?> unique applicants</small></article>
            <article class="analytics-metric"><span>Hired in period</span><strong class="analytics-value-success"><?= $number($completed['hired']) ?></strong><small>Completed hiring decisions</small></article>
            <article class="analytics-metric"><span>Denied in period</span><strong><?= $number($completed['rejected']) ?></strong><small>Completed rejection decisions</small></article>
            <article class="analytics-metric"><span>Reserved in period</span><strong><?= $number($completed['reserved']) ?></strong><small>Completed PULL decisions</small></article>
            <article class="analytics-metric"><span>Still in progress</span><strong class="analytics-value-info"><?= $number($registration['active']) ?></strong><small>Current status of period's registrants</small></article>
        </section>

        <div class="analytics-two-column">
            <section class="analytics-panel analytics-trend-panel">
                <div class="analytics-panel-heading">
                    <div><h2><?= $granularity === 'monthly' ? 'Monthly recruitment trend' : 'Daily recruitment trend' ?></h2>
                    <p>Incoming submissions versus official registrations, within the selected dates.</p></div>
                </div>
                <div class="analytics-legend"><span><i class="analytics-legend-received"></i>Submissions received</span><span><i class="analytics-legend-registered"></i>Registrations</span></div>
                <div class="analytics-chart" id="analytics-trend-chart" role="img" aria-label="Trend chart of received submissions and official registrations" data-series="<?= $escape(json_encode($analytics['trend'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)) ?>">
                    <p class="analytics-muted">Trend details are available in the table below.</p>
                </div>
                <details class="analytics-chart-details">
                    <summary>View trend data table</summary>
                    <div class="analytics-table-scroll"><table class="analytics-table"><thead><tr><th>Period</th><th>Received</th><th>Registered</th></tr></thead><tbody>
                        <?php foreach ($analytics['trend'] as $row): ?><tr><td><?= $escape($row['label']) ?></td><td><?= $number($row['received']) ?></td><td><?= $number($row['registered']) ?></td></tr><?php endforeach; ?>
                    </tbody></table></div>
                </details>
            </section>

            <section class="analytics-panel">
                <div class="analytics-panel-heading"><div><h2>Registration cohort outcomes</h2><p>Current outcomes for applications registered during the selected period.</p></div></div>
                <div class="analytics-outcomes">
                    <?php foreach ($outcomeLabels as $key => $details): ?>
                        <?php $value = $registration[$key]; $percent = $registration['registered'] > 0 ? round(100 * $value / $registration['registered'], 1) : 0; ?>
                        <div class="analytics-outcome">
                            <div class="analytics-outcome-head"><span><?= $escape($details[0]) ?></span><strong><?= $number($value) ?> <small><?= $percent ?>%</small></strong></div>
                            <progress class="analytics-progress analytics-progress-<?= $details[1] ?>" value="<?= $value ?>" max="<?= $cohortTotal ?>" aria-label="<?= $escape($details[0]) ?>: <?= $number($value) ?> out of <?= $number($registration['registered']) ?>"></progress>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div class="analytics-insights">
                    <div><strong><?= $registration['registered'] ? number_format($registration['hired'] / $registration['registered'] * 100, 1) : '0.0' ?>%</strong><span>Hired share of registered applications</span></div>
                    <div><strong><?= $registration['average_hours'] === null ? '—' : number_format($registration['average_hours'], 1) ?></strong><span>Avg. hours to final decision (recorded durations only)</span></div>
                </div>
            </section>
        </div>

        <div class="analytics-two-column analytics-secondary-grid">
            <section class="analytics-panel">
                <div class="analytics-panel-heading"><div><h2>Active recruitment pipeline</h2><p>Current stages of registrations still in progress.</p></div></div>
                <?php if (!$analytics['stages']): ?>
                    <p class="analytics-empty">No ongoing registrations in this period.</p>
                <?php else: ?>
                    <div class="analytics-pipeline">
                        <?php foreach ($analytics['stages'] as $stage): ?>
                            <div class="analytics-pipeline-row"><span><?= $escape($prettyStage((string)$stage['stage'])) ?></span><strong><?= $number($stage['total']) ?></strong></div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>
            <section class="analytics-panel">
                <div class="analytics-panel-heading"><div><h2>Intake channels</h2><p>Submissions received through each application channel.</p></div></div>
                <div class="analytics-channel"><span>Outlook email</span><strong><?= $number($received['outlook']) ?></strong></div>
                <progress class="analytics-progress analytics-progress-info" value="<?= $received['outlook'] ?>" max="<?= max(1, $received['total']) ?>" aria-label="Outlook submissions"></progress>
                <div class="analytics-channel"><span>Web application</span><strong><?= $number($received['web']) ?></strong></div>
                <progress class="analytics-progress analytics-progress-success" value="<?= $received['web'] ?>" max="<?= max(1, $received['total']) ?>" aria-label="Web submissions"></progress>
                <p class="analytics-footnote"><?= $number($received['excluded']) ?> submission(s) marked Excluded are included in the received total. Unassigned intake submissions do not appear when a department filter is applied.</p>
            </section>
        </div>

        <section class="analytics-panel analytics-departments-panel">
            <div class="analytics-panel-heading"><div><h2>Department recruitment breakdown</h2><p>Current outcomes of registrations made during the selected reporting period.</p></div></div>
            <div class="analytics-table-scroll">
                <table class="analytics-table">
                    <thead><tr><th>Department</th><th>Registered</th><th>Hired</th><th>Denied</th><th>PULL / Reserved</th><th>Withdrawn</th><th>In progress</th><th>Hired rate</th></tr></thead>
                    <tbody>
                        <?php if (!$analytics['departments']): ?><tr><td colspan="8" class="analytics-empty">No departments are assigned to your account.</td></tr><?php endif; ?>
                        <?php foreach ($analytics['departments'] as $row): ?>
                            <tr><th scope="row"><?= $escape($row['name']) ?></th><td><?= $number($row['registered']) ?></td><td><?= $number($row['hired']) ?></td><td><?= $number($row['rejected']) ?></td><td><?= $number($row['reserved']) ?></td><td><?= $number($row['withdrawn']) ?></td><td><?= $number($row['active']) ?></td><td><?= $row['registered'] ? number_format($row['hired'] / $row['registered'] * 100, 1) . '%' : '—' ?></td></tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <div class="analytics-two-column analytics-analysis-grid">
            <section class="analytics-panel" aria-label="One-day recruitment performance">
                <div class="analytics-panel-heading"><div><h2>One-day recruitment performance</h2><p>Based on completed hiring decisions within the reporting period.</p></div></div>
                <?php $timing = $analytics['timing']; ?>
                <div class="analytics-performance-metrics">
                    <div><strong><?= $timing['measurable'] ? number_format($timing['within_day'] * 100 / $timing['measurable'], 1) . '%' : '—' ?></strong><span>Completed within 24 hours (measurable cases only)</span></div>
                    <div><strong><?= $timing['average_hours'] === null ? '—' : number_format($timing['average_hours'], 1) . 'h' ?></strong><span>Average time to decision (measurable cases)</span></div>
                    <div><strong><?= $number($timing['unmeasurable']) ?></strong><span>Completed decisions without a usable duration</span></div>
                </div>
                <p class="analytics-footnote"><?= $number($timing['measurable']) ?> of <?= $number($timing['completed']) ?> completed decisions have a positive recorded duration. Same-timestamp records are excluded to avoid treating seeded/unknown durations as instantaneous hiring.</p>
            </section>
            <section class="analytics-panel" aria-label="Recruitment stage assessment activity">
                <div class="analytics-panel-heading"><div><h2>Recorded stage assessments</h2><p>Recorded examination results and individual evaluator forms from this registration cohort.</p></div></div>
                <div class="analytics-table-scroll"><table class="analytics-table analytics-assessment-table"><thead><tr><th>Assessment</th><th>Recorded</th><th>Positive</th><th>Negative</th><th>Other</th></tr></thead><tbody>
                    <?php foreach ($analytics['stage_activity'] as $activity): ?>
                        <tr><th scope="row"><?= $escape($activity['stage']) ?></th><td><?= $number($activity['recorded']) ?></td><td><?= $number($activity['positive']) ?></td><td><?= $number($activity['negative']) ?></td><td><?= $number($activity['other']) ?></td></tr>
                    <?php endforeach; ?>
                </tbody></table></div>
                <p class="analytics-footnote">Teaching demonstrations count individual evaluator forms (up to three per applicant); interview counts are recorded ratings. Positive/negative reflects explicit results or recommendation labels. Other includes pending, conditional or reserved assessments—not a pass/fail conclusion.</p>
            </section>
        </div>

        <section class="analytics-panel analytics-departments-panel" aria-label="Position recruitment breakdown">
            <div class="analytics-panel-heading"><div><h2>Position recruitment breakdown</h2><p>Current outcomes of applications registered in the selected period, grouped by position and department.</p></div></div>
            <div class="analytics-table-scroll"><table class="analytics-table"><thead><tr><th>Department</th><th>Position</th><th>Registered</th><th>Hired</th><th>Denied</th><th>PULL / Reserved</th><th>Withdrawn</th><th>In progress</th><th>Hired share</th></tr></thead><tbody>
                <?php if (!$analytics['positions']): ?><tr><td colspan="9" class="analytics-empty">No position registrations in the selected period.</td></tr><?php endif; ?>
                <?php foreach ($analytics['positions'] as $position): ?>
                    <tr><td><?= $escape($position['department']) ?></td><th scope="row"><?= $escape($position['position']) ?></th><td><?= $number($position['registered']) ?></td><td><?= $number($position['hired']) ?></td><td><?= $number($position['rejected']) ?></td><td><?= $number($position['reserved']) ?></td><td><?= $number($position['withdrawn']) ?></td><td><?= $number($position['active']) ?></td><td><?= $position['registered'] ? number_format($position['hired'] / $position['registered'] * 100, 1) . '%' : '—' ?></td></tr>
                <?php endforeach; ?>
            </tbody></table></div>
        </section>

        <footer class="analytics-report-footer">
            <div><h3>About these figures</h3><p>Received submissions are intake records (including excluded submissions); registrations are official application records. The outcome and department breakdowns show <strong>current statuses for applications registered within the selected dates</strong>. The “in period” decision cards count terminal decisions by their saved completion date. Applications without recorded completion dates cannot be assigned to a decision date. An applicant may submit through more than one channel; submissions are not unique-person counts.</p></div>
            <details class="analytics-exports"><summary>Additional existing report exports</summary>
                <div class="analytics-export-links">
                    <a href="evaluation-reports.php?export=csv">Evaluation records CSV</a>
                    <a href="monitoring-reports.php?export=csv">Hiring monitoring CSV</a>
                    <?php if (in_array($role, ['academic head', 'school administrator'], true)): ?>
                        <a href="statistical-reports.php?export=csv">Faculty qualifications CSV</a>
                        <a href="statistical-reports.php?export=recruitment_csv">Previous recruitment summary CSV</a>
                    <?php endif; ?>
                </div>
            </details>
        </footer>
    <?php endif; ?>
</main>
<script src="<?= $escape(BASE_URL) ?>/public/assets/js/module7-analytics.js" defer></script>
<?php require_once __DIR__ . '/../../app/views/layouts/footer.php'; ?>
