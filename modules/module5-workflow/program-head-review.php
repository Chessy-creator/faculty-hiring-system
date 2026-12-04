<?php
// Compatibility route for historic notifications and saved links.
// HR schedules the initial itinerary; Program Heads use the unified evaluation page.
require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/helpers/auth.php';
require_once __DIR__ . '/../../app/middleware/RoleMiddleware.php';

RoleMiddleware::allow('Program Head');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit('This scheduling interface has been retired. Open the Teaching Demo workflow.');
}
$processId = (int)($_GET['id'] ?? 0);
if ($processId < 1) {
    header('Location: hiring-process.php', true, 302);
    exit;
}
// The destination enforces its own process-level viewing and evaluation permissions.
header('Location: teaching-demo-evaluation.php?id=' . $processId, true, 302);
exit;
