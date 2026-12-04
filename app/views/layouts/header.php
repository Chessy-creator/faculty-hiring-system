<?php
// app/views/layouts/header.php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../helpers/permissions.php';
require_once __DIR__ . '/../../helpers/formatting.php';
// Any authenticated HR layout can provide the existing fallback; other roles remain excluded.
$fhsScript = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
$fhsOutlookActivityEnabled = hasRole('HR', 'Human Resources');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= sanitize($pageTitle ?? APP_NAME) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/global.css?v=<?= time() ?>">
    <link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/components.css?v=<?= time() ?>">
    <link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/forms.css?v=<?= time() ?>">
    <link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/tables.css?v=<?= time() ?>">
    <link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/module1.css?v=<?= time() ?>">
    <link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/dashboard.css?v=<?= time() ?>">
    <link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/app-polish.css?v=<?= time() ?>">
    <?php if (!empty($extraCss)): ?>
        <?php foreach ((array)$extraCss as $cssFile): ?>
            <link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/<?= htmlspecialchars($cssFile) ?>?v=<?= time() ?>">
        <?php endforeach; ?>
    <?php endif; ?>
    <link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/buttons.css?v=<?= time() ?>">
    <link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/typography.css?v=<?= time() ?>">
    <link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/extracted-inline.css?v=<?= time() ?>">
    <link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/navigation-controls.css?v=<?= time() ?>">
    <link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/account-dialogs.css?v=1">
    <link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/recruitment-schedule-picker.css?v=2">
    <?php if ($fhsOutlookActivityEnabled): ?>
    <link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/outlook-activity-sync.css?v=1">
    <?php endif; ?>
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/form-validation.css?v=2">
<script src="<?= BASE_URL ?>/public/assets/js/form-validation.js?v=6" defer></script>
<script src="<?= BASE_URL ?>/public/assets/js/personnel-formatting.js?v=1" defer></script>
</head>
<body class="app-body">