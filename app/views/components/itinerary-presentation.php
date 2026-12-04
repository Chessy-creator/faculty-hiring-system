<?php
/** Shared read-only appointment presentation. Scheduling and access checks stay in the callers. */
function fhsItineraryEscape($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function fhsItineraryDate($value, string $format = 'F j, Y · g:i A'): string {
    $timestamp = $value ? strtotime((string)$value) : false;
    return $timestamp === false ? 'Not scheduled' : date($format, $timestamp);
}
function fhsItineraryState($value): string {
    return ucfirst(str_replace('_', ' ', (string)($value ?: 'pending')));
}
function fhsItineraryAppointment(string $label, ?array $record, bool $showLocation = true, bool $showLink = false): void {
    $at = $record['scheduled_at'] ?? null;
    $status = (string)($record['arrangement_status'] ?? 'pending');
    if (!$at && $status === 'scheduled') $status = 'pending allocation';
    $tone = in_array($status, ['scheduled', 'completed', 'cancelled'], true) ? $status : 'pending';
    $location = $showLocation ? implode(' · ', array_filter([!empty($record['arrangement_mode']) ? ucfirst((string)$record['arrangement_mode']) : '', $record['venue'] ?? ''])) : '';
    ?>
    <div class="fhs-itinerary-appointment">
        <div class="fhs-itinerary-calendar" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18m-13 5h3m3 0h2"/></svg></div>
        <div class="fhs-itinerary-identity">
            <strong><?= fhsItineraryEscape($label) ?></strong>
            <?php if ($location !== ''): ?><span class="fhs-itinerary-meta"><?= fhsItineraryEscape($location) ?></span><?php endif; ?>
            <?php if ($showLink && !empty($record['meeting_url'])): ?><a class="fhs-itinerary-link" href="<?= fhsItineraryEscape($record['meeting_url']) ?>" target="_blank" rel="noopener noreferrer">Meeting details</a><?php endif; ?>
        </div>
        <div class="fhs-itinerary-when">
            <?php if ($at): ?><strong><?= fhsItineraryEscape(fhsItineraryDate($at, 'g:i A')) ?></strong><span class="fhs-itinerary-meta"><?= fhsItineraryEscape(fhsItineraryDate($at, 'M j, Y')) ?></span>
            <?php else: ?><span class="fhs-itinerary-meta">Not allocated</span><?php endif; ?>
        </div>
        <span class="fhs-itinerary-state fhs-itinerary-state--<?= $tone ?>"><?= fhsItineraryEscape(fhsItineraryState($status)) ?></span>
    </div>
    <?php
}
