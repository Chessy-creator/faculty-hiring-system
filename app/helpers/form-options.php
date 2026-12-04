<?php
/** Fixed choices shared by HR form rendering and validation. Existing record
 * values can be kept, but arbitrary new values cannot be introduced. */
function fhsPersonnelChoices(string $field): array {
    return match ($field) {
        'gender' => ['Male', 'Female', 'Non-binary', 'Other', 'Prefer not to say'],
        'civil_status' => ['Single', 'Married', 'Separated', 'Widowed', 'Divorced', 'Annulled', 'Other', 'Prefer not to say'],
        default => [],
    };
}
function fhsChoiceAllowed($value, array $choices, string $existing = '', bool $caseInsensitive = false): bool {
    if (!is_string($value)) return false;
    $value = trim($value);
    if ($value === '') return true;
    foreach (array_merge($choices, [$existing]) as $choice) {
        if ($caseInsensitive ? strcasecmp($value, $choice) === 0 : $value === $choice) return true;
    }
    return false;
}
function fhsChoiceOptions(array $choices, string $value, bool $allowBlank = true): string {
    $escape = static fn($v) => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $html = $allowBlank ? '<option value="">Select / Not provided</option>' : '';
    if ($value !== '' && !array_key_exists($value, $choices)) $choices[$value] = $value . ' (existing value)';
    foreach ($choices as $key => $label) {
        $key = (string)$key;
        $html .= '<option value="'.$escape($key).'"'.($value === $key ? ' selected' : '').'>'.$escape($label).'</option>';
    }
    return $html;
}
function fhsDocumentChoices(): array {
    return [
        'CV/Resume'=>'CV / Curriculum Vitae / Resume',
        'Transcript of Records'=>'Transcript of Records (TOR)',
        'Diploma/Degree'=>'Diploma / Degree Certificate',
        'Professional License'=>'Professional License (PRC / Board)',
        'Certificate'=>'Certificate of Training / Seminar',
        'Employment Certificate'=>'Certificate of Employment',
        'Research/Publication'=>'Research Paper / Publication Proof',
        'Personnel Information Sheet'=>'Personnel Information Sheet (PIS)',
        'Other'=>'Other Credentials',
    ];
}
