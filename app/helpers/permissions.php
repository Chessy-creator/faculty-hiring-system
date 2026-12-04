<?php
// app/helpers/permissions.php

function normalizeRoleName(?string $role): string
{
    $role = strtolower(trim((string)$role));
    $role = str_replace(['_', '-'], ' ', $role);

    return preg_replace('/\s+/', ' ', $role) ?? '';
}

function currentUser(): ?array
{
    return isAuthenticated() ? ($_SESSION['user'] ?? null) : null;
}

function isAuthenticated(): bool
{
    // Also protect endpoints that check authentication without AuthMiddleware.
    // Revoking the local test policy must never leave an authenticated session.
    if (!empty($_SESSION['developer_login'])
        && (!function_exists('fhsLocalDeveloperLoginEnabled') || !fhsLocalDeveloperLoginEnabled())) {
        unset($_SESSION['user'], $_SESSION['developer_login']);
        $_SESSION['flash_error'] = 'Local testing login has ended. Please sign in again.';
        return false;
    }
    return isset($_SESSION['user'])
        && is_array($_SESSION['user'])
        && !empty($_SESSION['user']['id'])
        && !empty($_SESSION['user']['role_name']);
}

function hasRole(string ...$allowedRoles): bool
{
    if (!isAuthenticated()) {
        return false;
    }

    $currentRole = normalizeRoleName(
        $_SESSION['user']['role_name'] ?? ''
    );

    foreach ($allowedRoles as $allowedRole) {
        if ($currentRole === normalizeRoleName($allowedRole)) {
            return true;
        }
    }

    return false;
}