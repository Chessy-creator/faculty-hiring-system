<?php
require_once __DIR__.'/../app/config/app.php';
require_once __DIR__.'/../app/helpers/auth.php';
require_once __DIR__.'/../app/services/OutlookMailboxService.php';
checkRole(['HR','Human Resources']);
$message=filter_input(INPUT_GET,'message',FILTER_VALIDATE_INT);
$attachment=filter_input(INPUT_GET,'attachment',FILTER_VALIDATE_INT);
if(!$message || !$attachment) { http_response_code(400); exit('Invalid attachment.'); }
$row=(new OutlookMailboxService())->download($message,$attachment);
if(!$row) { http_response_code(404); exit('Attachment unavailable.'); }
header('Content-Type: application/octet-stream');
header('X-Content-Type-Options: nosniff');
header('Content-Disposition: attachment; filename="attachment"; filename*=UTF-8\'\''.rawurlencode((string)$row['filename']));
header('Cache-Control: no-store');
header('Content-Length: '.strlen($row['content']));
echo $row['content'];
