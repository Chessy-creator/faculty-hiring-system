<?php
/** Secure original-workbook storage for versioned MAQ imports. */
final class MaqSourceFileService {
    private const MAX_BYTES = 15 * 1024 * 1024;
    private PDO $db;
    private string $root;
    private ?string $uncommittedFile = null;

    public function __construct(PDO $db) {
        $this->db = $db;
        $this->root = dirname(__DIR__, 2) . '/storage/maq';
    }

    public function getByVersion(int $versionId): ?array {
        $stmt = $this->db->prepare('SELECT * FROM maq_source_files WHERE maq_version_id = ?');
        $stmt->execute([$versionId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function validateUpload(array $file): array {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK ||
            !isset($file['tmp_name']) || !is_uploaded_file((string)$file['tmp_name'])) {
            throw new RuntimeException('Choose a valid uploaded MAQ workbook.');
        }
        $size = (int)filesize((string)$file['tmp_name']);
        if ($size <= 0 || $size > self::MAX_BYTES) {
            throw new RuntimeException('MAQ workbook must be 15 MB or smaller.');
        }
        $original = basename(str_replace('\\', '/', (string)($file['name'] ?? '')));
        $original = trim((string)preg_replace('/[\x00-\x1f\x7f]/', '', $original));
        $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
        if (!in_array($ext, ['xlsx', 'csv'], true)) {
            throw new RuntimeException('Only .xlsx or .csv MAQ files are accepted.');
        }
        if ($ext === 'xlsx') {
            $handle = fopen((string)$file['tmp_name'], 'rb');
            if (!$handle) throw new RuntimeException('Cannot inspect workbook.');
            $signature = fread($handle, 4);
            fclose($handle);
            if (!in_array($signature, ["PK\x03\x04", "PK\x05\x06", "PK\x07\x08"], true)) {
                throw new RuntimeException('The XLSX file is not a valid ZIP-based workbook.');
            }
        }
        return ['original_filename'=>mb_substr($original, 0, 255, 'UTF-8'), 'extension'=>$ext, 'size'=>$size];
    }

    public function stageUploadedFile(array $file): array {
        $info = $this->validateUpload($file);
        $this->ensureStorage();
        $this->expireAbandonedPending();
        $name = bin2hex(random_bytes(20)) . '.' . $info['extension'];
        $destination = $this->root . '/pending/' . $name;
        if (!move_uploaded_file((string)$file['tmp_name'], $destination)) {
            throw new RuntimeException('Cannot store the MAQ file securely for confirmation.');
        }
        @chmod($destination, 0600);
        $info['pending_name'] = $name;
        $info['staged_at'] = time();
        $info['sha256'] = hash_file('sha256', $destination);
        return $info;
    }

    public function pendingPath(array $info): string {
        $name = (string)($info['pending_name'] ?? '');
        if (!preg_match('/^[a-f0-9]{40}\.(xlsx|csv)$/D', $name)) {
            throw new RuntimeException('MAQ import session is invalid. Re-upload the file.');
        }
        if ((int)($info['staged_at'] ?? 0) < time() - 48 * 3600) {
            throw new RuntimeException('MAQ import session expired. Re-upload the file.');
        }
        $path = $this->root . '/pending/' . $name;
        if (!is_file($path) || !is_readable($path) ||
            !hash_equals((string)($info['sha256'] ?? ''), (string)hash_file('sha256', $path))) {
            throw new RuntimeException('MAQ source file was not found or has changed. Re-upload it.');
        }
        return $path;
    }

    /** Invoke while the version-insert transaction is still open. */
    public function attachPendingFile(int $versionId, array $info, int $userId): void {
        if ($versionId <= 0 || $userId <= 0) throw new RuntimeException('Invalid MAQ source association.');
        $this->ensureStorage();
        $source = $this->pendingPath($info);
        if ($this->getByVersion($versionId)) throw new RuntimeException('An original file is already attached to this version.');
        $filename = 'v' . $versionId . '-' . bin2hex(random_bytes(18)) . '.' . $info['extension'];
        $target = $this->root . '/' . $filename;
        if (!copy($source, $target)) throw new RuntimeException('Could not preserve the original MAQ workbook.');
        $this->uncommittedFile = $target;
        @chmod($target, 0600);
        if (filesize($target) !== (int)$info['size'] ||
            !hash_equals((string)$info['sha256'], (string)hash_file('sha256', $target))) {
            $this->rollbackUncommittedFile();
            throw new RuntimeException('Original workbook was not preserved correctly.');
        }
        try {
            $stmt = $this->db->prepare('INSERT INTO maq_source_files (maq_version_id,stored_filename,original_filename,file_extension,file_size,sha256,uploaded_by) VALUES (?,?,?,?,?,?,?)');
            $stmt->execute([$versionId, $filename, $info['original_filename'], $info['extension'],
                (int)$info['size'], $info['sha256'], $userId]);
        } catch (Throwable $e) {
            $this->rollbackUncommittedFile();
            throw $e;
        }
    }

    public function markCommitted(): void {
        $this->uncommittedFile = null;
    }

    public function rollbackUncommittedFile(): void {
        if ($this->uncommittedFile !== null && is_file($this->uncommittedFile)) {
            @unlink($this->uncommittedFile);
        }
        $this->uncommittedFile = null;
    }

    public function discardPending(array $info): void {
        try {
            $path = $this->pendingPath($info);
            @unlink($path);
        } catch (Throwable $ignored) {
            // Expired, absent, or invalid session paths must not be deleted.
        }
    }

    public function getDownloadPath(int $versionId, array $metadata): ?string {
        $name = (string)($metadata['stored_filename'] ?? '');
        if (!preg_match('/^v' . $versionId . '-[a-f0-9]{36}\.(xlsx|csv)$/D', $name)) return null;
        $root = realpath($this->root);
        $path = realpath($this->root . '/' . $name);
        if (!$root || !$path || dirname($path) !== $root || !is_readable($path)) return null;
        if (filesize($path) !== (int)$metadata['file_size']) return null;
        return $path;
    }

    /** Compare imported position/subject/qualification data before recovering an older file. */
    public function sourceMatchesVersion(array $records, array $subjects): bool {
        $normalize = static fn($v): string => mb_strtolower(trim((string)$v), 'UTF-8');
        $uploaded = [];
        foreach ($records as $row) {
            if (($row['status'] ?? '') !== 'valid') return false;
            foreach ($row['position_ids'] ?? [] as $positionId) {
                $base = (int)$positionId . '|' . $normalize($row['subject_name'] ?? '');
                $uploaded['subject:' . $base] = true;
                if (trim((string)($row['group_name'] ?? '')) !== '') {
                    $group = $base . '|' . $normalize($row['group_name']);
                    $uploaded['group:' . $group] = true;
                    if (trim((string)($row['group_code'] ?? '')) !== '') {
                        $uploaded['groupcode:' . $group . '|' . $normalize($row['group_code'])] = true;
                    }
                    if (trim((string)($row['qualification_name'] ?? '')) !== '') {
                        $uploaded['option:' . $group . '|' . $normalize($row['qualification_name'])] = true;
                    }
                }
                if (trim((string)($row['eligibility_requirement'] ?? '')) !== '') {
                    $uploaded['eligibility:' . $base . '|' . $normalize($row['requirement_type'] ?? 'required') . '|' . $normalize($row['eligibility_requirement'])] = true;
                }
            }
        }
        $stored = [];
        foreach ($subjects as $subject) {
            $base = (int)$subject['position_id'] . '|' . $normalize($subject['subject_name']);
            $stored['subject:' . $base] = true;
            foreach ($subject['qualification_groups'] as $group) {
                $groupKey = $base . '|' . $normalize($group['group_name']);
                $stored['group:' . $groupKey] = true;
                if (trim((string)($group['group_code'] ?? '')) !== '') {
                    $stored['groupcode:' . $groupKey . '|' . $normalize($group['group_code'])] = true;
                }
                foreach ($group['options'] as $option) {
                    $stored['option:' . $groupKey . '|' . $normalize($option['qualification_name'])] = true;
                }
            }
            foreach ($subject['eligibility_requirements'] as $req) {
                $stored['eligibility:' . $base . '|' . $normalize($req['requirement_type']) . '|' . $normalize($req['requirement'])] = true;
            }
        }
        ksort($uploaded);
        ksort($stored);
        return $uploaded !== [] && $uploaded === $stored;
    }

    private function ensureStorage(): void {
        if (!is_dir($this->root) && !mkdir($this->root, 0700, true) && !is_dir($this->root)) {
            throw new RuntimeException('MAQ source storage is not writable.');
        }
        $denial = $this->root . '/.htaccess';
        if (!is_file($denial) && file_put_contents($denial, "Options -Indexes\nRequire all denied\nDeny from all\n") === false) {
            throw new RuntimeException('Cannot secure MAQ source storage.');
        }
        if (!is_dir($this->root . '/pending') && !mkdir($this->root . '/pending', 0700, true) && !is_dir($this->root . '/pending')) {
            throw new RuntimeException('Cannot create MAQ import staging folder.');
        }
    }

    private function expireAbandonedPending(): void {
        foreach (glob($this->root . '/pending/*') ?: [] as $file) {
            if (is_file($file) && filemtime($file) < time() - 48 * 3600) @unlink($file);
        }
    }
}
