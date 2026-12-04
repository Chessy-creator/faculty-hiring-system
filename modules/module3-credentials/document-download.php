<?php
require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers/auth.php';
require_once __DIR__ . '/../../app/helpers/access.php';
require_once __DIR__ . '/../../app/helpers/document-purpose.php';
require_once __DIR__ . '/../../app/middleware/RoleMiddleware.php';
require_once __DIR__ . '/../../app/models/Document.php';
require_once __DIR__ . '/../../app/services/DocumentService.php';

RoleMiddleware::allow('HR', 'Program Head', 'Academic Head', 'School Administrator');

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) {
    http_response_code(400);
    exit('Invalid document.');
}

$db = Database::getConnection();
$document = (new Document($db))->findById($id);
// RoleMiddleware above grants read access to documents for the four recruitment roles.
// Applicant workflow visibility restrictions do not apply to this shared repository.
if (!$document) {
    http_response_code(404);
    exit('Document not found.');
}

try {
    $path = (new DocumentService())->getAbsolutePath(
        $document['file_path'],
        isHRExaminationEvidenceType($document['document_type'] ?? '')
    );
} catch (Throwable $e) {
    http_response_code(404);
    exit('Document file not found.');
}

if (!is_file($path) || !is_readable($path)) {
    http_response_code(404);
    exit('Document file not found.');
}

$filename = preg_replace('/[^A-Za-z0-9._ -]/', '_', basename($document['display_filename'])) ?: 'document';
$type = (string)($document['mime_type'] ?: 'application/octet-stream');
$isPdf = $type === 'application/pdf';
$isExamImage = isHRExaminationEvidenceType($document['document_type'] ?? '') && in_array($type, ['image/jpeg','image/png','image/webp'], true);
$inline = ($isPdf || $isExamImage) && (($_GET['view'] ?? '') === '1');
$mime = $inline ? $type : ($document['mime_type'] ?: 'application/octet-stream');
header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($path));
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . addcslashes($filename, "\\\"") . '"');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
if ($inline && isHRExaminationEvidenceType($document['document_type'] ?? '')) header('Content-Security-Policy: sandbox');
readfile($path);
exit;
