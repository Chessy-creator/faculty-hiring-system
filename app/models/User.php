<?php
require_once __DIR__.'/../helpers/PersonnelFormatting.php';
// app/models/User.php
require_once __DIR__ . '/../config/database.php';

class User {
    private PDO $db;

    public function __construct() {
        $this->db = Database::getConnection();
    }

    public function findByUsername(string $username): ?array {
        $stmt = $this->db->prepare("
            SELECT u.*, r.name as role_name
            FROM users u
            JOIN roles r ON u.role_id = r.id
            WHERE u.username = ?
        ");
        $stmt->execute([$username]);
        return $stmt->fetch() ?: null;
    }

    public function findById(int $id): ?array {
        $stmt = $this->db->prepare("
            SELECT u.*, r.name as role_name
            FROM users u
            JOIN roles r ON u.role_id = r.id
            WHERE u.id = ?
        ");
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    public function findByMicrosoftIdentity(string $tenant, string $subject): ?array {
        $stmt=$this->db->prepare("SELECT u.*, r.name AS role_name FROM users u JOIN roles r ON r.id=u.role_id JOIN microsoft_identities m ON m.user_id=u.id WHERE m.tenant_id=? AND m.subject_id=? LIMIT 1");
        $stmt->execute([$tenant,$subject]); return $stmt->fetch() ?: null;
    }
    public function findUniqueByEmail(string $email): ?array {
        if (!filter_var($email,FILTER_VALIDATE_EMAIL)) return null;
        $stmt=$this->db->prepare("SELECT u.*, r.name AS role_name FROM users u JOIN roles r ON r.id=u.role_id WHERE LOWER(u.email)=LOWER(?) LIMIT 2");
        $stmt->execute([$email]); $rows=$stmt->fetchAll(); return count($rows)===1 ? $rows[0] : null;
    }
    public function hasMicrosoftIdentity(int $userId): bool {
        $stmt=$this->db->prepare('SELECT 1 FROM microsoft_identities WHERE user_id=?'); $stmt->execute([$userId]); return (bool)$stmt->fetchColumn();
    }
    public function linkMicrosoftIdentity(int $userId, string $tenant, string $subject): void {
        $stmt=$this->db->prepare('INSERT INTO microsoft_identities (user_id,tenant_id,subject_id) VALUES (?,?,?)');
        $stmt->execute([$userId,$tenant,$subject]);
    }
    public function getAll(): array {
        $stmt = $this->db->query("
            SELECT u.*, r.name as role_name, (m.user_id IS NOT NULL) AS microsoft_linked,
                req.subject_id AS pending_subject, req.tenant_id AS pending_tenant,
                req.claimed_email AS pending_email, req.requested_at AS pending_since
            FROM users u
            JOIN roles r ON u.role_id = r.id
            LEFT JOIN microsoft_identities m ON m.user_id = u.id
            LEFT JOIN microsoft_identity_requests req ON req.user_id = u.id
            ORDER BY u.id DESC
        ");
        return $stmt->fetchAll();
    }

    /** No password or human-selected username is created for a Microsoft-only staff registration. */
    /** Request only: email claims must NEVER grant access. HR must verify and explicitly approve a stable Microsoft subject. */
    public function requestMicrosoftIdentity(int $userId, string $tenant, string $subject, string $claimedEmail): void {
        $stmt = $this->db->prepare('SELECT tenant_id, subject_id FROM microsoft_identity_requests WHERE user_id=?');
        $stmt->execute([$userId]);
        $prior = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($prior && ($prior['tenant_id'] !== $tenant || $prior['subject_id'] !== $subject)) {
            throw new RuntimeException('A different Microsoft identity is already awaiting approval for this account.');
        }
        if ($prior) {
            $stmt = $this->db->prepare('UPDATE microsoft_identity_requests SET claimed_email=?, requested_at=CURRENT_TIMESTAMP WHERE user_id=?');
            $stmt->execute([$claimedEmail, $userId]);
            return;
        }
        $stmt = $this->db->prepare('INSERT INTO microsoft_identity_requests (user_id,tenant_id,subject_id,claimed_email) VALUES (?,?,?,?)');
        $stmt->execute([$userId, $tenant, $subject, $claimedEmail]);
    }

    public function findPendingMicrosoftIdentity(int $userId): ?array {
        $stmt = $this->db->prepare('SELECT * FROM microsoft_identity_requests WHERE user_id=?');
        $stmt->execute([$userId]);
        return $stmt->fetch() ?: null;
    }

    public function approveMicrosoftIdentity(int $userId): void {
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare('SELECT id, sso_provisioned, is_active FROM users WHERE id=? FOR UPDATE');
            $stmt->execute([$userId]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            $pending = $this->findPendingMicrosoftIdentity($userId);
            if (!$user || !(int)$user['is_active'] || !(int)$user['sso_provisioned'] || !$pending || $this->hasMicrosoftIdentity($userId)) {
                throw new RuntimeException('This account cannot be approved for Microsoft sign-in.');
            }
            $this->linkMicrosoftIdentity($userId, $pending['tenant_id'], $pending['subject_id']);
            $stmt = $this->db->prepare('DELETE FROM microsoft_identity_requests WHERE user_id=?');
            $stmt->execute([$userId]);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function rejectMicrosoftIdentity(int $userId): void {
        $stmt = $this->db->prepare('DELETE FROM microsoft_identity_requests WHERE user_id=?');
        $stmt->execute([$userId]);
    }

    public function createMicrosoftProvisioned(array $data): int {
        foreach (['first_name','last_name'] as $key) if (isset($data[$key])) $data[$key]=PersonnelFormatting::field($key,(string)$data[$key]);
        $stmt = $this->db->prepare("INSERT INTO users
            (role_id, username, password_hash, sso_provisioned, first_name, last_name, email, is_active)
            VALUES (?, ?, ?, 1, ?, ?, ?, 1)");
        $username = 'ms_' . bin2hex(random_bytes(16)); // Internal legacy column; never exposed as credentials.
        $unusableHash = password_hash(bin2hex(random_bytes(48)), PASSWORD_BCRYPT);
        $stmt->execute([$data['role_id'], $username, $unusableHash,
            $data['first_name'], $data['last_name'], $data['email']]);
        return (int)$this->db->lastInsertId();
    }

    public function updateMicrosoftAccount(int $id, array $data): bool {
        foreach (['first_name','last_name'] as $key) if (isset($data[$key])) $data[$key]=PersonnelFormatting::field($key,(string)$data[$key]);
        $stmt = $this->db->prepare('UPDATE users SET role_id=?, first_name=?, last_name=?,
            email=?, is_active=?, sso_provisioned=? WHERE id=?');
        return $stmt->execute([$data['role_id'], $data['first_name'], $data['last_name'],
            $data['email'], $data['is_active'], $data['sso_provisioned'], $id]);
    }

    public function create(array $data): int {
        foreach (['first_name','last_name'] as $key) if (isset($data[$key])) $data[$key]=PersonnelFormatting::field($key,(string)$data[$key]);
        $stmt = $this->db->prepare("
            INSERT INTO users (role_id, username, password_hash, first_name, last_name, email, is_active)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $data['role_id'],
            $data['username'],
            password_hash($data['password'], PASSWORD_BCRYPT),
            $data['first_name'],
            $data['last_name'],
            $data['email'],
            $data['is_active'] ?? 1
        ]);
        return (int)$this->db->lastInsertId();
    }

    public function update(int $id, array $data): bool {
        foreach (['first_name','last_name'] as $key) if (isset($data[$key])) $data[$key]=PersonnelFormatting::field($key,(string)$data[$key]);
        $stmt = $this->db->prepare("
            UPDATE users
            SET role_id = ?, first_name = ?, last_name = ?, email = ?, is_active = ?
            WHERE id = ?
        ");
        return $stmt->execute([
            $data['role_id'],
            $data['first_name'],
            $data['last_name'],
            $data['email'],
            $data['is_active'],
            $id
        ]);
    }

    public function updatePassword(int $id, string $newPassword): bool {
        $stmt = $this->db->prepare("UPDATE users SET password_hash = ? WHERE id = ?");
        return $stmt->execute([
            password_hash($newPassword, PASSWORD_BCRYPT),
            $id
        ]);
    }

    public function toggleStatus(int $id, bool $status): bool {
        $stmt = $this->db->prepare("UPDATE users SET is_active = ? WHERE id = ?");
        return $stmt->execute([(int)$status, $id]);
    }

    public function usernameExists(string $username, int $excludeId = 0): bool {
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM users WHERE username = ? AND id != ?"
        );
        $stmt->execute([$username, $excludeId]);
        return (int)$stmt->fetchColumn() > 0;
    }

    public function emailExists(string $email, int $excludeId = 0): bool {
        if ($email === '') {
            return false;
        }

        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM users WHERE email = ? AND id != ?"
        );
        $stmt->execute([$email, $excludeId]);
        return (int)$stmt->fetchColumn() > 0;
    }

    public function roleExists(int $roleId): bool {
        $stmt = $this->db->prepare("SELECT 1 FROM roles WHERE id = ? LIMIT 1");
        $stmt->execute([$roleId]);
        return (bool)$stmt->fetchColumn();
    }

    /**
     * Self-service profile update for logged-in users.
     */
    public function updateProfile(int $id, string $firstName, string $lastName): bool {
        // Microsoft sign-in email, username, and role must not change through the profile modal.
        $stmt = $this->db->prepare('UPDATE users SET first_name = ?, last_name = ? WHERE id = ?');
        return $stmt->execute([PersonnelFormatting::field('first_name',$firstName), PersonnelFormatting::field('last_name',$lastName), $id]);
    }
}
