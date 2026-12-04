<?php
require_once __DIR__ . '/../../app/config/app.php';
unset($_SESSION['2fa_pending']);
header('Location: '.BASE_URL.'/modules/module1-auth/login.php');
exit;
