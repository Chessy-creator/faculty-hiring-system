<?php
// app/helpers/auth.php

require_once __DIR__ . '/permissions.php';

function checkAuth(): void
{
    require_once __DIR__ . '/../middleware/AuthMiddleware.php';
    AuthMiddleware::check();
    if (!isAuthenticated()) {
        $_SESSION['flash_error'] =
            'Please log in to access this page.';

        header(
            'Location: ' .
            BASE_URL .
            '/modules/module1-auth/login.php'
        );
        exit;
    }
}

function getCurrentUser(): ?array
{
    return currentUser();
}

function getCurrentUserId(): ?int
{
    $id = $_SESSION['user']['id'] ?? null;

    if ($id === null || !ctype_digit((string)$id)) {
        return null;
    }

    return (int)$id;
}

function checkRole(array $allowedRoles): void
{
    checkAuth();

    $roles = array_map(
        'normalizeRoleName',
        $allowedRoles
    );

    $currentRole = normalizeRoleName(
        $_SESSION['user']['role_name'] ?? ''
    );

    if (!in_array($currentRole, $roles, true)) {
        $_SESSION['flash_error'] =
            'Access denied: You do not have permission for this resource.';

        header(
            'Location: ' .
            BASE_URL .
            '/public/index.php'
        );
        exit;
    }
}