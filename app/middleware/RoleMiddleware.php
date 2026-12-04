<?php
// app/middleware/RoleMiddleware.php

require_once __DIR__ . '/AuthMiddleware.php';
require_once __DIR__ . '/../helpers/permissions.php';

class RoleMiddleware
{
    public static function allow(string ...$roles): void
    {
        AuthMiddleware::check();

        if (!hasRole(...$roles)) {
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
}