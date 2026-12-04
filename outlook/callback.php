<?php
require_once __DIR__ . '/../app/services/TechnicalHealthService.php';
require_once __DIR__.'/../app/config/app.php';
require_once __DIR__.'/../app/helpers/auth.php';
require_once __DIR__.'/../app/services/OutlookMailboxService.php';
checkRole(['HR','Human Resources']);
try {
    if(isset($_GET['error'])) throw new RuntimeException('Microsoft authorization was cancelled or denied.');
    (new OutlookMailboxService())->finish((string)($_GET['code']??''),(string)($_GET['state']??''));
    $_SESSION['outlook_success']='Outlook connected successfully.';
} catch(Throwable $e) {
    error_log('Outlook callback: '.$e->getMessage()); TechnicalHealthService::recordEvent('outlook', 'OUTLOOK_CALLBACK_FAILED', $e);
    $_SESSION['outlook_error']=$e->getMessage();
}
header('Location: '.BASE_URL.'/outlook/index.php',true,303); exit;
