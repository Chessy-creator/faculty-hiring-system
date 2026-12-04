<?php
// Confirmed logout must be an intentional, CSRF-validated form submission.
require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/helpers/permissions.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    // Old bookmarks and direct GETs must not silently end an active session.
    header('Location: ' . BASE_URL . (isAuthenticated() ? '/public/index.php' : '/modules/module1-auth/login.php'));
    exit;
}
require_once __DIR__ . '/../../app/helpers/csrf.php';
verifyCsrfToken(is_string($_POST['_csrf_token'] ?? null) ? $_POST['_csrf_token'] : null);
require_once __DIR__ . '/../../app/controllers/AuthController.php';
(new AuthController())->handleLogout();
