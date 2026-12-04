<?php
/**
 * Reusable Modal Component
 * Expects:
 *   $modalId (string) - Unique HTML ID for the modal
 *   $modalTitle (string) - Title displayed in modal header
 *   $modalContent (string/HTML or callable) - Body content
 *   $modalFooter (string/HTML optional) - Footer actions
 */
$modalId = $modalId ?? 'appModal';
$modalTitle = $modalTitle ?? 'Notification';
?>
<div id="<?= htmlspecialchars($modalId) ?>" class="modal-backdrop" onclick="if(event.target===this) closeModal('<?= htmlspecialchars($modalId) ?>')">
    <div class="modal-dialog">
        <div class="modal-header">
            <h4 class="modal-title"><?= htmlspecialchars($modalTitle) ?></h4>
            <button type="button" class="modal-close-btn" onclick="closeModal('<?= htmlspecialchars($modalId) ?>')" aria-label="Close modal">&times;</button>
        </div>
        <div class="modal-body">
            <?= $modalContent ?? '' ?>
        </div>
        <?php if (!empty($modalFooter)): ?>
            <div class="modal-footer">
                <?= $modalFooter ?>
            </div>
        <?php endif; ?>
    </div>
</div>

