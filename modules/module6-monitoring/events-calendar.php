<?php
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers/auth.php';
require_once __DIR__ . '/../../app/helpers/access.php';
checkAuth();
checkRole(['HR', 'Human Resources', 'Program Head', 'Academic Head', 'School Administrator']);

$month = (string)($_GET['month'] ?? date('Y-m'));
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $month)) $month = date('Y-m');
$start = DateTimeImmutable::createFromFormat('!Y-m', $month);
$end = $start->modify('+1 month');
$requestedDay = (string)($_GET['day'] ?? '');
$selectedDay = '';
if (preg_match('/^\d{4}-(0[1-9]|1[0-2])-([0-2]\d|3[01])$/D', $requestedDay)) {
    $parsedDay = DateTimeImmutable::createFromFormat('!Y-m-d', $requestedDay);
    if ($parsedDay && $parsedDay->format('Y-m-d') === $requestedDay && str_starts_with($requestedDay, $month . '-')) {
        $selectedDay = $requestedDay;
    }
}
$db = Database::getConnection();
$events = [];
$error = null;
try {
    require_once __DIR__.'/../../app/services/RecruitmentCalendarRead.php';
    foreach (RecruitmentCalendarRead::rows($db,$start->format('Y-m-d H:i:s'),$end->format('Y-m-d H:i:s')) as $event) {
        $events[substr($event['scheduled_at'],0,10)][]=$event;
    }
} catch (PDOException $e) {
    error_log('Events calendar query: ' . $e->getMessage());
    $error = 'Unable to load scheduled events. Please check the database connection and scheduling tables.';
}
$labels = ['hr_examination' => 'Faculty Examination',
    'teaching_demo' => 'Teaching Demonstration',
    'program_head_initial_interview' => 'Program Head Interview',
    'academic_head_interview' => 'Academic Head Interview',
    'school_administration_interview' => 'School Administration Interview',
];
$escape = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
$pageTitle = 'Calendar of Events';
$extraCss = ['events-calendar.css'];
require_once __DIR__ . '/../../app/views/layouts/header.php';
require_once __DIR__ . '/../../app/views/layouts/navbar.php';
require_once __DIR__ . '/../../app/views/layouts/sidebar.php';
?>
<main class="main-content">
  <div class="events-page">
    <header class="events-header">
      <div><h1>Calendar of Events</h1><p>Teaching demonstrations and interviews scheduled across hiring processes.</p></div>
      <nav class="events-month-nav" aria-label="Calendar month navigation">
        <a href="?month=<?= $start->modify('-1 month')->format('Y-m') ?>" aria-label="Previous month">&larr;</a>
        <strong><?= $escape($start->format('F Y')) ?></strong>
        <a href="?month=<?= $end->format('Y-m') ?>" aria-label="Next month">&rarr;</a>
        <label class="events-date-jump" for="events-jump-date"><span>Jump to date</span><input type="date" id="events-jump-date" aria-label="Choose a calendar date" value="<?= $escape($selectedDay ?: $start->format('Y-m-d')) ?>"></label>
        <a class="events-today" href="?month=<?= date('Y-m') ?>&amp;day=<?= date('Y-m-d') ?>">Today</a>
      </nav>
    </header>
    <?php if ($error): ?><p class="events-error" role="alert"><?= $escape($error) ?></p><?php endif; ?>
    <section class="events-calendar" aria-label="Monthly events calendar">
      <div class="events-grid">
        <?php foreach (['Mon','Tue','Wed','Thu','Fri','Sat','Sun'] as $weekday): ?>
          <div class="events-weekday"><?= $weekday ?></div>
        <?php endforeach; ?>
        <?php for ($blank = 1; $blank < (int)$start->format('N'); $blank++): ?>
          <div class="events-day events-empty" aria-hidden="true"></div>
        <?php endfor; ?>
        <?php for ($day = 1; $day <= (int)$start->format('t'); $day++):
          $dayKey = $start->format('Y-m-') . str_pad((string)$day, 2, '0', STR_PAD_LEFT);
          $today = $dayKey === date('Y-m-d'); ?>
          <?php $dayEvents = $events[$dayKey] ?? []; ?>
          <div class="events-day <?= $today ? 'events-current' : '' ?><?= $dayKey === $selectedDay ? ' events-selected' : '' ?>">
            <button type="button" class="events-day-number events-day-open" data-day="<?= $escape($dayKey) ?>" aria-label="View events for <?= $escape($dayKey) ?>"><?= $day ?></button>
            <?php foreach (array_slice($dayEvents, 0, 2) as $event):
              $type = $labels[$event['stage']] ?? 'Hiring Event'; ?>
              <button type="button" class="events-item events-preview <?= $escape($event['stage']) ?>" data-day="<?= $escape($dayKey) ?>">
                <span class="events-time"><?= $escape(date('g:i A', strtotime($event['scheduled_at']))) ?></span>
                <strong><?= $escape($type) ?></strong>
              </button>
            <?php endforeach; ?>
            <?php if (count($dayEvents) > 2): ?>
              <button type="button" class="events-more" data-day="<?= $escape($dayKey) ?>">+<?= count($dayEvents) - 2 ?> more</button>
            <?php endif; ?>
            <div class="events-day-data" id="events-data-<?= $escape($dayKey) ?>" hidden>
              <?php if (!$dayEvents): ?><p class="events-no-items">No scheduled events for this date.</p><?php endif; ?>
              <?php foreach ($dayEvents as $event):
                $type = $labels[$event['stage']] ?? 'Hiring Event';
                $name = trim($event['first_name'] . ' ' . $event['last_name']); ?>
                <div class="events-item <?= $escape($event['stage']) ?>">
                  <span class="events-time"><?= $escape(date('g:i A', strtotime($event['scheduled_at']))) ?></span>
                  <strong><?= $escape($type) ?></strong>
                  <span><?= $escape($name) ?></span>
                  <span class="events-detail"><?= $escape(ucfirst($event['arrangement_mode'])) ?><?= !empty($event['venue']) ? ' · ' . $escape($event['venue']) : '' ?></span>
                </div>
              <?php endforeach; ?>
            </div>
          </div>
        <?php endfor; ?>
      </div>
    </section>
    <dialog class="events-dialog" id="events-day-dialog" aria-labelledby="events-dialog-title">
      <div class="events-dialog-header"><h2 id="events-dialog-title">Scheduled events</h2><button type="button" class="events-dialog-close" aria-label="Close event details">&times;</button></div>
      <div class="events-dialog-list" id="events-dialog-list"></div>
    </dialog>
    <p class="events-footnote">Only events marked as scheduled are shown. Manage event dates and arrangements in the existing hiring workflow pages.</p>
  </div>
</main>
<script src="<?= $escape(rtrim(BASE_URL, '/')) ?>/public/assets/js/events-calendar.js?v=2" defer></script>
<?php require_once __DIR__ . '/../../app/views/layouts/footer.php'; ?>
