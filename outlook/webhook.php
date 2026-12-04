<?php
/** Microsoft Graph calls this URL without an HR session. No user data is returned. */
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if (($_SERVER['REQUEST_METHOD']??'')!=='POST') { header('Allow: POST'); http_response_code(405); exit; }
// Graph subscription validation: plain text, decoded query parameter, no session or database access.
if (isset($_GET['validationToken'])) {
    $token=$_GET['validationToken'];
    if (!is_string($token) || $token==='' || strlen($token)>4096 || preg_match('/[\x00-\x1F\x7F]/',$token)) { http_response_code(400); exit; }
    header('Content-Type: text/plain; charset=utf-8'); http_response_code(200); echo $token; exit;
}
define('FHS_STATELESS_REQUEST', true);
require_once __DIR__.'/../app/services/OutlookActivitySyncService.php';
if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
header('Content-Type: application/json; charset=utf-8');
// Bound request size regardless of Content-Length. Basic notifications contain no message body.
$raw=file_get_contents('php://input',false,null,0,262145);
if (!is_string($raw) || strlen($raw)>262144) { http_response_code(413); exit; }
$data=json_decode($raw,true,16);
if (!is_array($data) || !is_array($data['value']??null) || count($data['value'])>1000) { http_response_code(400); exit; }
try {
    $service=new OutlookWebhookService();
    if (!$service->accept($data['value'])) { http_response_code(403); exit; }
} catch (Throwable $e) { http_response_code(503); exit; }
ignore_user_abort(true);
$finished=false;
// FastCGI/LiteSpeed can acknowledge a durable notification before importing. On other SAPIs,
// process in the request and use a retryable status on failure rather than pretending it ran.
if (function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request')) {
    http_response_code(202); header('Content-Length: 0');
    $finished=function_exists('fastcgi_finish_request') ? fastcgi_finish_request() : litespeed_finish_request();
}
try {
    $sync=new OutlookActivitySyncService();
    $run=$sync->runWebhook();
    // A second bounded pass catches a change received during the first import.
    if (empty($run['busy']) && empty($run['not_connected']) && empty($run['no_pending']) && OutlookAutoSyncService::complete($run['mailbox'],$run['intake'])) {
        $state=$service->generation(true);
        if ($state && $state['pending']>$state['processed']) $run=$sync->runWebhook();
    }
    $state=$service->generation(true);
    $pending=$state && $state['pending']>$state['processed'];
    if (!$finished) http_response_code($pending || !empty($run['busy']) ? 503 : 202);
} catch (Throwable $e) { if (!$finished) http_response_code(503); }
