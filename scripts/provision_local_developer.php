<?php
/**
 * Local XAMPP ONLY: provision a Developer test account for the existing local
 * username/password sign-in. This is not a Microsoft account and is never
 * provisioned on hosted installations.
 *
 * Usage: php scripts/provision_local_developer.php [--reset-password]
 * Requires the Developer role migration and active local login testing in the Developer module.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit('Not found');
}

require_once __DIR__ . '/../app/config/app.php';
require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/services/LocalLoginPolicy.php';

$hostname = strtolower((string)(parse_url(BASE_URL, PHP_URL_HOST) ?: ''));
$scheme = strtolower((string)(parse_url(BASE_URL, PHP_URL_SCHEME) ?: ''));
$connectionHost = trim((string)(getenv('DB_HOST') ?: ($localEnv['DB_HOST'] ?? '127.0.0.1')));
$allowedHosts = ['localhost', '127.0.0.1', '::1'];
if (!LocalLoginPolicy::isActive() || !in_array($hostname, $allowedHosts, true)
    || $scheme !== 'http' || !in_array($connectionHost, $allowedHosts, true)) {
    fwrite(STDERR, "Refusing to provision: localhost-only Developer login testing must first be enabled by a Microsoft-signed-in Developer.\n");
    exit(1);
}

$resetPassword = ($argc === 2 && $argv[1] === '--reset-password');
if ($argc > 2 || ($argc === 2 && !$resetPassword)) {
    fwrite(STDERR, "Usage: php scripts/provision_local_developer.php [--reset-password]\n");
    exit(1);
}

$username = 'testuser.developer@institution.edu.ph';
$password = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
$passwordHash = password_hash($password, PASSWORD_BCRYPT);

try {
    $db = Database::getConnection();
    $db->beginTransaction();
    $roleStmt = $db->prepare('SELECT id FROM roles WHERE name = ? LIMIT 1');
    $roleStmt->execute(['Developer']);
    $roleId = (int)$roleStmt->fetchColumn();
    if ($roleId <= 0) {
        throw new RuntimeException('Developer role not found. Import the Developer Module migration first.');
    }

    $userStmt = $db->prepare('SELECT id, role_id, email, sso_provisioned FROM users WHERE username = ? LIMIT 1 FOR UPDATE');
    $userStmt->execute([$username]);
    $user = $userStmt->fetch(PDO::FETCH_ASSOC);
    if ($user) {
        if ((int)$user['role_id'] !== $roleId || (int)$user['sso_provisioned'] !== 0
            || strcasecmp((string)$user['email'], $username) !== 0) {
            throw new RuntimeException('This username is already used by a different account. No changes made.');
        }
        $linkedStmt = $db->prepare('SELECT 1 FROM microsoft_identities WHERE user_id = ? LIMIT 1');
        $linkedStmt->execute([(int)$user['id']]);
        if ($linkedStmt->fetchColumn()) {
            throw new RuntimeException('This account is linked to Microsoft. No changes made.');
        }
        if (!$resetPassword) {
            $db->rollBack();
            echo "Local Developer test account already exists.\n";
            echo "To generate a replacement password, rerun with --reset-password.\n";
            exit(0);
        }
        $update = $db->prepare('UPDATE users SET password_hash = ?, is_active = 1 WHERE id = ?');
        $update->execute([$passwordHash, (int)$user['id']]);
    } else {
        if ($resetPassword) {
            throw new RuntimeException('No local Developer test account exists to reset. Run without --reset-password first.');
        }
        $collision = $db->prepare('SELECT 1 FROM users WHERE LOWER(email) = LOWER(?) LIMIT 1');
        $collision->execute([$username]);
        if ($collision->fetchColumn()) {
            throw new RuntimeException('The test email already belongs to another account. No changes made.');
        }
        $insert = $db->prepare('INSERT INTO users (role_id, username, password_hash, sso_provisioned, first_name, last_name, email, is_active) VALUES (?, ?, ?, 0, ?, ?, ?, 1)');
        $insert->execute([$roleId, $username, $passwordHash, 'Developer', 'TestUser', $username]);
    }
    $db->commit();
    echo "Local-only Developer test account is ready.\n";
    echo "Username: {$username}\n";
    echo "Password: {$password}\n";
    echo "Sign in using Local Testing Sign In at " . BASE_URL . "/modules/module1-auth/login.php\n";
    echo "Keep this password private. It is displayed only this time.\n";
} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, "Setup failed: " . $e->getMessage() . "\n");
    exit(1);
}
