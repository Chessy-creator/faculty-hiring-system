<?php
/** AJAX-only Outlook synchronization for active HR pages. Never callable anonymously. */
require_once __DIR__ . '/../app/helpers/auth.php';
require_once __DIR__ . '/../app/helpers/csrf.php';
require_once __DIR__ . '/../app/services/OutlookActivitySyncService.php';

checkRole(['HR', 'Human Resources']);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Method not allowed.']);
    exit;
}

// Validate session-bound CSRF token before releasing the PHP session lock.
$token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
verifyCsrfToken(is_string($token) ? $token : null);
session_write_close(); // HR can navigate while a long Graph request is running.
ignore_user_abort(true); // A navigation away should not interrupt a started import.

try {
    $run = (new OutlookActivitySyncService())->runActivity();
    if (!empty($run['cooldown'])) {
        echo json_encode(['status' => 'cooldown']);
    } elseif (!empty($run['busy'])) {
        echo json_encode(['status' => 'busy']);
    } elseif (!empty($run['not_connected'])) {
        echo json_encode(['status' => 'not_connected']);
    } else {
        $m = $run['mailbox'];
        $i = $run['intake'];
        echo json_encode([
            'status' => (!OutlookAutoSyncService::complete($m,$i)) ? 'partial' : 'synced',
            'new_messages' => (int)($m['new'] ?? 0),
            'new_intake' => (int)($i['created'] ?? 0),
            'imported' => (int)($i['imported'] ?? 0),
            'invitation_replies' => (int)($m['replies'] ?? 0),
            'reschedule_replies' => (int)($m['reschedule_replies'] ?? 0),
        ], JSON_THROW_ON_ERROR);
    }
} catch (Throwable $error) {
    error_log('Outlook HR activity sync failed: ' . $error->getMessage());
    TechnicalHealthService::recordEvent('outlook','OUTLOOK_TRIGGER_FAILED',$error);
    http_response_code(503);
    echo json_encode(['status' => 'error', 'message' => 'Background Outlook sync did not complete. Use the manual Sync button or check monitoring.']);
}
