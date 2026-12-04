<?php
/**
 * Gemini API configuration for document qualification extraction.
 * Store credentials in the local .env file or process environment; never commit real keys.
 */
$envFile = __DIR__ . '/../../.env';
$envValues = [];
if (is_file($envFile) && is_readable($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') {
            continue;
        }
        $parts = explode('=', $line, 2);
        if (count($parts) === 2) {
            $envValues[trim($parts[0])] = trim(trim($parts[1]), "\"'");
        }
    }
}

$envKey = getenv('GEMINI_API_KEY');
$apiKey = is_string($envKey) && trim($envKey) !== ''
    ? trim($envKey)
    : ($envValues['GEMINI_API_KEY'] ?? '');

$envModel = getenv('GEMINI_MODEL');
$model = is_string($envModel) && trim($envModel) !== ''
    ? trim($envModel)
    : ($envValues['GEMINI_MODEL'] ?? 'gemini-3.5-flash-lite');

// Order matters. Choose different real model endpoints (not redirected aliases).
// Project/account-wide rate limits still affect both models. An empty setting disables failover.
$readSetting = static function (string $name, string $default = '') use ($envValues): string {
    $value = getenv($name);
    return is_string($value) ? trim($value) : ($envValues[$name] ?? $default);
};
$fallbackModels = array_values(array_filter(array_map('trim', explode(',',
    $readSetting('GEMINI_FALLBACK_MODELS', 'gemini-3.1-flash-lite')
))));
$timeout = filter_var($readSetting('GEMINI_REQUEST_TIMEOUT', '45'), FILTER_VALIDATE_INT);
$timeout = $timeout === false ? 45 : max(15, min(120, $timeout));

return [
    'fallback_models' => $fallbackModels,
    'api_key'  => $apiKey,
    'model'    => $model,
    'endpoint' => 'https://generativelanguage.googleapis.com/v1beta/models/',
    'timeout'  => $timeout,
];
