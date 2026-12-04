<?php
/** Read-only HR Intake queue snapshot. No Graph calls, sync locks, or database writes. */
require_once __DIR__ . '/../app/helpers/auth.php';
require_once __DIR__ . '/../app/services/ApplicantIntakeService.php';
require_once __DIR__ . '/../app/services/ApplicantDuplicateService.php';

checkRole(['HR', 'Human Resources']);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Method not allowed.']);
    exit;
}
// A queue refresh should not block a concurrent HR sync or navigation.
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
try {
    $intake = new ApplicantIntakeService();
    $search = $_GET['q'] ?? '';
    $status = $_GET['status'] ?? '';
    $search = is_string($search) ? trim(substr($search, 0, 150)) : '';
    $status = is_string($status) && in_array($status, ApplicantIntakeService::statuses(), true) ? $status : '';
    $inbox = $intake->inbox($search, $status);
    $matches = [];
    try {$matches = (new ApplicantDuplicateService())->forDraftIds(array_column($inbox,'id'));}
    catch (Throwable $e) {error_log('Intake duplicate queue advisory: '.$e->getMessage());}
    $rows = [];
    foreach ($inbox as $draft) {
        $firstMatch = $matches[(int)$draft['id']][0] ?? null;
        $rows[] = [
            'id' => (int)$draft['id'],
            'received_at' => (string)$draft['received_at'],
            'sender_email' => (string)$draft['sender_email'],
            'subject' => (string)$draft['subject'],
            'file_count' => (int)$draft['file_count'],
            'status' => (string)$draft['status'],
            'duplicate_source' => $firstMatch ? ($firstMatch['source']==='web' ? 'Online registration' : ($firstMatch['source']==='outlook' ? 'Outlook intake' : 'Applicant record')) : null,
        ];
    }
    $stats = $intake->queueStats();
    echo json_encode([
        'status' => 'ok',
        'latest_draft_id' => $intake->latestDraftId(),
        'needs_review' => (int)$stats['needs_review'],
        'processed' => (int)$stats['processed'],
        'rows' => $rows,
    ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $error) {
    error_log('Applicant Intake queue refresh failed: ' . $error->getMessage());
    http_response_code(503);
    echo json_encode(['status' => 'error', 'message' => 'Intake could not update its queue.']);
}
