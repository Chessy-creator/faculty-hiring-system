<?php
/** Applicant-facing communication history for a hiring process. */
?>
<?php
    try {
        $notificationModel = new ApplicantNotification(Database::getConnection());
        $applicantNotifications = $notificationModel->getByProcessId((int)$process['id']);
    } catch (Throwable $e) {
        $applicantNotifications = [];
    }
?>
<div class="m5-card workflow-communication-card">
    <div class="m5-card-header">
        <div><h3 class="m5-card-title">Applicant Communication</h3><div class="workflow-section-subtitle">Applicant-facing emails only. Internal workflow remarks are never sent automatically.</div></div>
        <span class="m5-sub-badge"><?= count($applicantNotifications) ?> <?= count($applicantNotifications) === 1 ? 'message' : 'messages' ?></span>
    </div>
    <?php if (empty($applicantNotifications)): ?>
        <div class="workflow-communication-empty">No applicant-facing communication has been recorded for this workflow yet.</div>
    <?php else: ?>
        <div class="workflow-communication-table-wrap">
            <table class="workflow-communication-table">
                <thead><tr><th>Stage</th><th>Subject</th><th>Status</th><th>Sent/Created</th></tr></thead>
                <tbody>
                <?php foreach ($applicantNotifications as $notification): ?>
                    <tr>
                        <td><?= htmlspecialchars(ucwords(str_replace('_',' ',$notification['stage']))) ?></td>
                        <td><?= htmlspecialchars($notification['subject']) ?></td>
                        <td><span class="m5-badge workflow-message-status is-<?= htmlspecialchars($notification['status']) ?>"><?= htmlspecialchars(ucfirst($notification['status'])) ?></span><?php if ($notification['status']==='failed' && $notification['failure_reason']): ?><div class="workflow-message-failure"><?= htmlspecialchars($notification['failure_reason']) ?></div><?php endif; ?></td>
                        <td class="workflow-message-date"><?= htmlspecialchars(date('M d, Y · h:i A', strtotime($notification['sent_at'] ?: $notification['created_at']))) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
