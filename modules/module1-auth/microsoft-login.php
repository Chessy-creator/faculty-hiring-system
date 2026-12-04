<?php
require_once __DIR__ . '/../../app/services/TechnicalHealthService.php';
require_once __DIR__ . '/../../app/services/MicrosoftSSO.php';
require_once __DIR__ . '/../../app/helpers/permissions.php';
// Make an existing session visible instead of silently reusing it for a different Microsoft sign-in.
if (isAuthenticated()) { header('Location: '.BASE_URL.'/modules/module1-auth/login.php'); exit; }
try { MicrosoftSSO::begin(); }
catch (Throwable $e) { error_log($e->getMessage()); TechnicalHealthService::recordEvent('microsoft_sso', 'SSO_START_FAILED', $e); $_SESSION['flash_error']='Microsoft sign-in could not start. Contact the administrator.'; header('Location: '.BASE_URL.'/modules/module1-auth/login.php'); exit; }
