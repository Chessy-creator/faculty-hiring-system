<?php
// modules/module8-admin/maq/maq-status.php
require_once __DIR__ . '/../../../app/config/app.php';
require_once __DIR__ . '/../../../app/config/database.php';
require_once __DIR__ . '/../../../app/helpers/auth.php';
require_once __DIR__ . '/../../../app/middleware/RoleMiddleware.php';
require_once __DIR__ . '/../../../app/models/MAQ.php';
require_once __DIR__ . '/../../../app/models/AuditLog.php';

RoleMiddleware::allow('Academic Head');

$maqModel   = new MAQ();
$auditModel = new AuditLog();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $_SESSION['flash_error'] = 'Invalid request method for MAQ status update.';
    header('Location: ' . BASE_URL . '/modules/module8-admin/maq/maq-list.php');
    exit;
}

$id     = (int)($_POST['id'] ?? 0);
$status = strtolower(trim($_POST['status'] ?? '')); 

$version = $maqModel->getVersionById($id);

if (!$version) {
    $_SESSION['flash_error'] = 'MAQ version not found.';
    header('Location: ' . BASE_URL . '/modules/module8-admin/maq/maq-list.php');
    exit;
}

if (in_array($status, ['active', 'archived', 'draft'], true)) {
    if ($status === 'active') {
        $success = $maqModel->activateVersion($id);
        $msg = "MAQ Version '{$version['version_name']}' is now ACTIVE. Any previously active MAQ standard has been archived.";
    } else {
        $success = $maqModel->updateStatus($id, $status);
        $msg = "MAQ Version '{$version['version_name']}' status updated to " . strtoupper($status) . ".";
    }

    if ($success) {
        $auditModel->log($_SESSION['user']['id'], 'UPDATE_MAQ_STATUS', 'maq_versions', $id, "Set MAQ status to {$status}: {$version['version_name']}");
        $_SESSION['flash_success'] = $msg;
    } else {
        $_SESSION['flash_error'] = 'Failed to update MAQ version status.';
    }
} else {
    $_SESSION['flash_error'] = 'Invalid status parameter provided.';
}

header('Location: ' . BASE_URL . '/modules/module8-admin/maq/maq-list.php');
exit;