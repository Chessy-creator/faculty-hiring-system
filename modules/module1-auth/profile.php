<?php
// The shared profile modal expects JSON for both reads and updates.
// Keep the existing profile page and authentication checks for normal requests.
$fhsProfileMethod = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
$fhsProfileWantsJson = ($fhsProfileMethod === 'GET' && ($_GET['modal'] ?? '') === '1')
    || ($fhsProfileMethod === 'POST' && (
        ($_POST['_modal'] ?? '') === '1'
        || str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json')
        || strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
    ));
if ($fhsProfileWantsJson) {
    $GLOBALS['fhsProfileJsonBufferBase'] = ob_get_level();
    ob_start(); // Prevent PHP warnings/notices from corrupting a JSON response.
}
try {
    require_once __DIR__ . '/../../app/middleware/AuthMiddleware.php';
    AuthMiddleware::check();
    require_once __DIR__ . '/../../app/models/User.php';
    require_once __DIR__ . '/../../app/controllers/AuthController.php';
    require_once __DIR__ . '/../../app/helpers/csrf.php';
    $userModel = new User();
    if ($fhsProfileMethod === 'POST') {
        (new AuthController())->handleProfileUpdate();
        // Normal form errors may intentionally return without redirecting.
        // A JSON request must never fall through into the HTML profile page.
        if ($fhsProfileWantsJson) {
            http_response_code(400);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            while (ob_get_level() > (int)$GLOBALS['fhsProfileJsonBufferBase']) ob_end_clean();
            echo json_encode(['success' => false, 'message' => 'The profile request could not be processed. Please reopen My Profile.']);
            exit;
        }
    }
    $currentUserData = $userModel->findById((int)$_SESSION['user']['id']);
    $legacyWithoutLink = empty($currentUserData['sso_provisioned']) && !$userModel->hasMicrosoftIdentity((int)$_SESSION['user']['id']);
    if ($fhsProfileMethod === 'GET' && ($_GET['modal'] ?? '') === '1') {
        while (ob_get_level() > (int)$GLOBALS['fhsProfileJsonBufferBase']) ob_end_clean();
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode([
            'first_name' => $currentUserData['first_name'] ?? '',
            'last_name' => $currentUserData['last_name'] ?? '',
            'email' => $currentUserData['email'] ?? '',
            'role_name' => $currentUserData['role_name'] ?? '',
            'legacy_password' => $legacyWithoutLink,
            'csrf_token' => csrfToken(),
        ]);
        exit;
    }
} catch (Throwable $e) {
    error_log('Profile request failed: ' . $e->getMessage());
    if (!$fhsProfileWantsJson) throw $e;
    while (ob_get_level() > (int)$GLOBALS['fhsProfileJsonBufferBase']) ob_end_clean();
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['success' => false, 'message' => 'The server could not process your profile. Please contact your administrator if this continues.']);
    exit;
}
$pageTitle = 'My Account';
include __DIR__ . '/../../app/views/layouts/header.php';
include __DIR__ . '/../../app/views/layouts/navbar.php';
include __DIR__ . '/../../app/views/layouts/sidebar.php';
?>
<main class="app-content">
    <div class="content-header"><h1>My Account</h1></div>
    <?php include __DIR__ . '/../../app/views/components/alerts.php'; ?>
    <div class="card form-card">
        <h3>Profile Information</h3>
        <form method="post" autocomplete="off">
            <input type="hidden" name="_csrf_token" value="<?= sanitize(csrfToken()) ?>">
            <input type="hidden" name="action" value="update_info">
            <div class="form-row">
                <div class="form-group col"><label for="first_name">First Name *</label><input type="text" class="form-control" id="first_name" name="first_name" maxlength="100" value="<?= sanitize($currentUserData['first_name']) ?>" required></div>
                <div class="form-group col"><label for="last_name">Last Name *</label><input type="text" class="form-control" id="last_name" name="last_name" maxlength="100" value="<?= sanitize($currentUserData['last_name']) ?>" required></div>
            </div>
            <div class="form-row">
                <div class="form-group col"><label>Registered Microsoft Email</label><input type="email" class="form-control" value="<?= sanitize($currentUserData['email']) ?>" readonly><small>To change your sign-in email, contact HR.</small></div>
                <div class="form-group col"><label>Assigned Role</label><input type="text" class="form-control" value="<?= sanitize($currentUserData['role_name']) ?>" readonly></div>
            </div>
            <button type="submit" class="btn btn-primary">Save Profile</button>
        </form>
    </div>
    <?php if ($legacyWithoutLink): ?>
    <div class="card form-card">
        <h3>Legacy FHS Password</h3>
        <p>Only needed to link an existing legacy account to Microsoft. New Microsoft-only staff accounts do not require this.</p>
        <form method="post" autocomplete="off">
            <input type="hidden" name="_csrf_token" value="<?= sanitize(csrfToken()) ?>">
            <input type="hidden" name="action" value="change_password">
            <div class="form-group"><label for="current_password">Current FHS Password</label><input type="password" name="current_password" id="current_password" class="form-control" required></div>
            <div class="form-group"><label for="new_password">New FHS Password</label><input type="password" name="new_password" id="new_password" class="form-control" required></div>
            <div class="form-group"><label for="confirm_password">Confirm New Password</label><input type="password" name="confirm_password" id="confirm_password" class="form-control" required></div>
            <button class="btn btn-primary" type="submit">Update Legacy Password</button>
        </form>
    </div>
    <?php endif; ?>
</main>
<?php include __DIR__ . '/../../app/views/layouts/footer.php'; ?>
