<?php
require_once __DIR__.'/../../helpers/remaining_schedule.php';
require_once __DIR__.'/itinerary-presentation.php';
$remainingContext = remainingScheduleContext($db, $process);
if ($remainingContext === null) return;
$remainingId = (int)$process['id'];
$remainingStage = $process['current_stage'];
$remainingExisting = $remainingContext['existing'];
$remainingEsc = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$remainingFlash = $_SESSION['remaining_schedule_flash'][$remainingId] ?? null;
unset($_SESSION['remaining_schedule_flash'][$remainingId]);
if (($remainingFlash['stage'] ?? '') !== $remainingStage) $remainingFlash = null;
// The Program Head page already displays the current arrangement; the HR status view does not.
$remainingShowOverview = ($remainingScheduleShowOverview ?? false);
if (!$remainingShowOverview && !$remainingContext['can_allocate'] && !$remainingFlash) return;
?>
<section class="m5-card fhs-itinerary-panel">
    <div class="m5-card-header"><h3 class="m5-card-title"><?= $remainingEsc($remainingShowOverview ? statusLabel($remainingStage).' — Recruitment Itinerary' : 'Schedule Remaining Activity') ?></h3></div>
    <?php if ($remainingFlash): ?><div class="m5-alert <?= ($remainingFlash['success'] ?? false) ? 'm5-alert-success' : 'm5-alert-danger' ?>" role="status"><?= $remainingEsc($remainingFlash['message']) ?></div><?php endif; ?>
    <?php if ($remainingShowOverview): ?>
        <div class="fhs-itinerary-current"><?php fhsItineraryAppointment(statusLabel($remainingStage), $remainingExisting); ?></div>
        <?php if ($remainingExisting && !empty($remainingExisting['scheduled_at'])): ?><p class="fhs-itinerary-note">Use the existing rescheduling workflow for changes to an allocated appointment.</p>
        <?php else: ?><p class="fhs-itinerary-note">No appointment time is currently allocated for this activity.</p><?php endif; ?>
        <?php if ($remainingContext['pending']): ?><p>A schedule proposal is awaiting resolution. No new appointment can be recorded until it is resolved.</p><?php endif; ?>
    <?php endif; ?>
    <?php if ($remainingContext['can_allocate']): ?>
        <p>Record the missing appointment only after coordinating the time with the applicant and responsible personnel. No email is sent automatically.</p>
        <form method="post" action="phase2-schedule.php?id=<?= $remainingId ?>" class="m5-form fhs-itinerary-form">
            <input type="hidden" name="_csrf_token" value="<?= $remainingEsc(csrfToken()) ?>">
            <input type="hidden" name="expected_stage" value="<?= $remainingEsc($remainingStage) ?>">
            <div class="m5-form-group"><label class="m5-label" for="p2-time">Date and time (Philippine time)</label><input class="m5-input" id="p2-time" type="datetime-local" name="scheduled_at" min="<?= date('Y-m-d\TH:i') ?>" value="<?= $remainingEsc($remainingFlash['scheduled_at'] ?? '') ?>" required></div>
            <div class="m5-form-group"><label class="m5-label" for="p2-venue">Venue</label><input class="m5-input" id="p2-venue" name="venue" maxlength="255" value="<?= $remainingEsc($remainingFlash['venue'] ?? '') ?>" required></div>
            <label><input type="checkbox" name="confirmed" value="1" required> The applicant and personnel have confirmed this appointment.</label>
            <div class="fhs-itinerary-actions"><button class="m5-btn m5-btn-primary" type="submit">Save Appointment</button></div>
        </form>
    <?php endif; ?>
</section>
