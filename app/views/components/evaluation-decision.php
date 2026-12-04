<?php
/** Shared decision UI only. Each caller supplies its existing server-side field names and values. */
(static function (array $config): void {
    $esc = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    $id = $config['id'];
    $field = $config['field'];
    $options = $config['options'];
    $selected = is_string($_POST[$field] ?? null) ? trim($_POST[$field]) : '';
    $remarks = is_string($_POST['remarks'] ?? null) ? $_POST['remarks'] : '';
    ?>
    <section class="fhs-evaluation-decision" aria-labelledby="<?= $esc($id) ?>-heading">
        <h4 id="<?= $esc($id) ?>-heading"><?= $esc($config['title']) ?></h4>
        <div class="m5-form-group fhs-evaluation-decision-choice">
            <label class="m5-label" for="<?= $esc($id) ?>-choice"><?= $esc($config['label']) ?></label>
            <select name="<?= $esc($field) ?>" id="<?= $esc($id) ?>-choice" class="m5-input" required aria-describedby="<?= $esc($id) ?>-outcomes">
                <option value="" <?= !array_key_exists($selected, $options) ? 'selected' : '' ?> disabled><?= $esc($config['placeholder']) ?></option>
                <?php foreach ($options as $value => $label): ?>
                    <option value="<?= $esc($value) ?>" <?= $selected === $value ? 'selected' : '' ?>><?= $esc($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="m5-form-group">
            <label class="m5-label" for="<?= $esc($id) ?>-remarks"><?= $esc($config['remarks_label']) ?></label>
            <textarea name="remarks" id="<?= $esc($id) ?>-remarks" rows="3" class="m5-input" <?= $config['remarks_required'] ? 'required' : '' ?> placeholder="<?= $esc($config['remarks_placeholder']) ?>"><?= $esc($remarks) ?></textarea>
        </div>
        <div class="fhs-evaluation-decision-footer">
            <div id="<?= $esc($id) ?>-outcomes" class="fhs-evaluation-decision-outcomes">
                <?php foreach ($config['outcomes'] as $label => $description): ?>
                    <p><?php if ($label !== ''): ?><strong><?= $esc($label) ?>:</strong> <?php endif; ?><?= $esc($description) ?></p>
                <?php endforeach; ?>
            </div>
            <button class="m5-btn m5-btn-primary" type="submit"><?= $esc($config['submit']) ?></button>
        </div>
    </section>
    <?php
})($evaluationDecision);
unset($evaluationDecision);
