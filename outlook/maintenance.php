<?php
/** Optional externally scheduled HTTPS POST, used for subscription renewal and missed-event recovery. */
define('FHS_STATELESS_REQUEST', true);
require_once __DIR__.'/../app/services/OutlookActivitySyncService.php';
header('Cache-Control: no-store'); header('Content-Type: application/json; charset=utf-8');
if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
if (($_SERVER['REQUEST_METHOD']??'')!=='POST') { header('Allow: POST'); http_response_code(405); exit; }
$env=loadLocalEnv(__DIR__.'/../.env');
$secret=trim((string)(getenv('OUTLOOK_MAINTENANCE_SECRET') ?: ($env['OUTLOOK_MAINTENANCE_SECRET']??'')));
$provided=$_SERVER['HTTP_X_FHS_MAINTENANCE_KEY']??'';
if (!OutlookWebhookService::supported() || empty($_SERVER['HTTPS']) || strtolower((string)$_SERVER['HTTPS'])==='off'
    || !preg_match('/^[a-f0-9]{64}$/D',$secret) || !is_string($provided) || !hash_equals($secret,$provided)) { http_response_code(403); exit; }
ignore_user_abort(true);
try {
    $run=(new OutlookActivitySyncService())->runMaintenance();
    echo json_encode(['status'=>!empty($run['cooldown'])?'cooldown':(!empty($run['busy'])?'busy':(!empty($run['not_connected'])?'not_connected':(OutlookAutoSyncService::complete($run['mailbox'],$run['intake'])?'synced':'partial')))]);
} catch (Throwable $e) { http_response_code(503); echo '{"status":"error"}'; }
