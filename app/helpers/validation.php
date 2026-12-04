<?php
// app/helpers/validation.php

function validateEmail(string $email): bool {
    return filter_var($email, FILTER_VALIDATE_EMAIL) !== false && str_contains(substr(strrchr($email, '@'), 1), '.');
}

function validatePasswordStrength(string $password): bool {
    // Minimum 8 chars, 1 uppercase, 1 lowercase, 1 number
    return strlen($password) >= 8 
        && preg_match('/[A-Z]/', $password) 
        && preg_match('/[a-z]/', $password) 
        && preg_match('/[0-9]/', $password);
}

/** Personal names only; titles, suffixes and organization names are separate fields. */
function fhsValidPersonalName(string $value): bool {
    return $value === '' || (preg_match("/\\A[\\p{L}\\p{M} .’'ʼ\\p{Pd}]+\\z/u", $value) === 1 && preg_match('/\p{L}/u', $value) === 1);
}

/** Return a canonical number; never silently discard invalid characters. */
function fhsNormalizeContactNumber(string $value, bool $mobileOnly = true): ?string {
    $value = trim($value);
    if ($value === '') return '';
    if (!preg_match('/^\+?[0-9 ]+$/D', $value)) return null;
    $digits = str_replace(['+', ' '], '', $value);
    if (!str_starts_with($value, '+') && preg_match('/^09[0-9]{9}$/D', $digits)) return '+63'.substr($digits, 1);
    if (!str_starts_with($value, '+') && preg_match('/^9[0-9]{9}$/D', $digits)) return '+63'.$digits;
    if (preg_match('/^639[0-9]{9}$/D', $digits)) return '+'.$digits;
    if ($mobileOnly) return null;
    // Secondary/landline and work contacts may legitimately be non-mobile.
    if (!preg_match('/^[0-9]{7,15}$/D', $digits)) return null;
    // Do not treat incomplete Philippine mobile numbers as landlines.
    if (preg_match('/^(?:09|639)/', $digits) || (!str_starts_with($value, '+') && str_starts_with($digits, '9'))) return null;
    if (str_starts_with($value, '+') && $digits[0] === '0') return null;
    return (str_starts_with($value, '+') ? '+' : '').$digits;
}

/** Validate only named personal/contact fields provided by the caller. */
function fhsValidateContactFields(array &$values, bool $publicMobile = false): array {
    $errors = [];
    foreach (['first_name','middle_name','last_name','former_name','nickname','spouse_name','emergency_name','full_name','contact_name'] as $key) {
        if (!array_key_exists($key, $values)) continue;
        $raw = $values[$key];
        if (!is_scalar($raw) || !fhsValidPersonalName(trim((string)$raw))) $errors[] = ucfirst(str_replace('_',' ',$key)).': use letters, spaces, hyphens, apostrophes or periods only.';
    }
    foreach (['phone','secondary_phone','emergency_phone','work_phone','spouse_contact','mobile','mobile_number','phone_number'] as $key) {
        if (!array_key_exists($key, $values)) continue;
        $mobile = in_array($key, ['phone','emergency_phone','mobile','mobile_number','phone_number'], true) || ($publicMobile && $key === 'secondary_phone');
        $number = is_scalar($values[$key]) ? fhsNormalizeContactNumber((string)$values[$key], $mobile) : null;
        if ($number === null) $errors[] = ucfirst(str_replace('_',' ',$key)).': '.($mobile ? 'enter a Philippine mobile number (e.g., +63 923 443 4362).' : 'enter a valid contact number using digits only and an optional country code.');
        else $values[$key] = $number;
    }
    foreach (['email','official_email','sender_email'] as $key) {
        if (!array_key_exists($key, $values)) continue;
        $raw = $values[$key];
        if (!is_scalar($raw) || (trim((string)$raw) !== '' && !validateEmail(trim((string)$raw)))) $errors[] = ucfirst(str_replace('_',' ',$key)).': enter a valid email address (e.g., name@gmail.com).';
    }
    return $errors;
}
