<?php
require_once __DIR__.'/../../../app/config/app.php';
require_once __DIR__.'/../../../app/helpers/auth.php';
require_once __DIR__.'/../../../app/middleware/RoleMiddleware.php';
RoleMiddleware::allow('Academic Head');
header('Location: '.BASE_URL.'/modules/module8-admin/evaluation/rubric-list.php?type=demo',true,303);exit;
