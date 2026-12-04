<?php
// app/helpers/csrf.php

function csrfToken(): string
{
    if (empty($_SESSION['_csrf_token'])) {
        $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['_csrf_token'];
}

function verifyCsrfToken(?string $token): void
{
    $expected = $_SESSION['_csrf_token'] ?? '';

    if (!$token || !$expected || !hash_equals($expected, $token)) {
        http_response_code(403);
        exit('Invalid security token. Please reload the page and try again.');
    }
}
