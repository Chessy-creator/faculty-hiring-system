<?php
require_once __DIR__.'/../app/config/app.php';
require_once __DIR__.'/../app/helpers/auth.php';
require_once __DIR__.'/../app/config/database.php';
checkRole(['HR','Human Resources']);

$draft = filter_input(INPUT_GET, 'draft', FILTER_VALIDATE_INT);
$file = filter_input(INPUT_GET, 'file', FILTER_VALIDATE_INT);
if (!$draft || !$file) {
    http_response_code(400);
    exit('Invalid request.');
}
$q = Database::getConnection()->prepare("SELECT * FROM intake_files WHERE id=? AND draft_id=? AND status='stored'");
$q->execute([$file, $draft]);
$a = $q->fetch();
if (!$a) {
    http_response_code(404);
    exit('File not found.');
}
$base = realpath(__DIR__.'/../storage/intake');
$path = realpath(__DIR__.'/../'.$a['storage_path']);
if (!$base || !$path || !str_starts_with($path, $base.DIRECTORY_SEPARATOR) || !is_file($path)) {
    http_response_code(404);
    exit('File unavailable.');
}

// Only browser-preview formats are permitted inline, and only if the actual bytes match.
$extension = strtolower(pathinfo((string)$a['original_filename'], PATHINFO_EXTENSION));
$previewMime = ['pdf'=>'application/pdf', 'jpg'=>'image/jpeg', 'jpeg'=>'image/jpeg', 'png'=>'image/png'];
$actualMime = function_exists('finfo_open') ? (new finfo(FILEINFO_MIME_TYPE))->file($path) : '';
$canPreview = isset($previewMime[$extension]) && $actualMime === $previewMime[$extension];
$mode = (string)($_GET['mode'] ?? '');
// Same-origin iframe access is granted only to an authenticated, verified PDF.
// All other inline views and downloads retain the original frame restrictions.
$embed = $mode === 'embed' && $extension === 'pdf' && $actualMime === 'application/pdf';
if ($mode === 'embed' && !$embed) {
    http_response_code(415);
    exit('PDF preview unavailable.');
}
$inline = $canPreview && ($mode === 'view' || $embed);

header('Content-Type: '.($inline ? $actualMime : 'application/octet-stream'));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, max-age=0');
if ($embed) {
    header('X-Frame-Options: SAMEORIGIN');
    header("Content-Security-Policy: frame-ancestors 'self'");
} else {
    header('X-Frame-Options: DENY');
    header('Content-Security-Policy: sandbox');
}
$disposition = $inline ? 'inline' : 'attachment';
header('Content-Disposition: '.$disposition.'; filename="document"; filename*=UTF-8\'\''.rawurlencode((string)$a['original_filename']));
header('Content-Length: '.filesize($path));
readfile($path);
