<?php
// Retired global assignment route. Existing bookmarks lead to applicant workflows.
require_once __DIR__.'/../../../app/config/app.php';
require_once __DIR__.'/../../../app/middleware/RoleMiddleware.php';
RoleMiddleware::allow('Academic Head');
if ($_SERVER['REQUEST_METHOD']==='POST') { http_response_code(405); exit('Examination evaluator assignment is now applicant-specific. Open the applicant workflow.'); }
header('Location: '.BASE_URL.'/modules/module5-workflow/hiring-process.php?stage=hr_processing',true,303);exit;
