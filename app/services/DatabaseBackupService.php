<?php
/**
 * Developer-only SQL export for local XAMPP and hosted deployments.
 * SQL exports use a PHP temporary file outside the site root, are streamed to
 * the requesting browser, and discarded; never stored in /storage.
 * Database restoration remains local-only in DatabaseRestoreService.
 * This is not a filesystem/document backup or a scheduled backup facility.
 */
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';

final class DatabaseBackupService
{
    private PDO $db;
    private const MAX_EXPORT_BYTES = 268435456; // 256 MiB safeguard for browser exports.

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /** Backup exports are permitted to signed-in Developers from either environment. */
    public static function exportAccessAllowed(): bool
    {
        // Backup files contain personal data and authentication tokens. Even
        // a direct service caller must not bypass the authenticated role check.
        return PHP_SAPI !== 'cli' && hasRole('Developer');
    }

    /** Database restoration must never become available on a hosted server. */
    public static function localAccessAllowed(): bool
    {
        if (PHP_SAPI === 'cli') return false;
        $remote = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
        $baseHost = strtolower((string)(parse_url(BASE_URL, PHP_URL_HOST) ?: ''));
        return in_array($remote, ['127.0.0.1', '::1'], true)
            && (bool)preg_match('/^(localhost|127\.0\.0\.1)(:\d{1,5})?$/D', $host)
            && in_array($baseHost, ['localhost', '127.0.0.1'], true);
    }

    public function overview(): array
    {
        $dbName = $this->db->query('SELECT DATABASE()')->fetchColumn();
        if (!is_string($dbName) || $dbName === '') {
            throw new RuntimeException('No database is selected.');
        }
        $summary = $this->db->query("SELECT COUNT(*) AS table_count,
            COALESCE(SUM(DATA_LENGTH + INDEX_LENGTH), 0) AS estimated_bytes
            FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'")->fetch(PDO::FETCH_ASSOC);
        return [
            'name' => $dbName,
            'table_count' => (int)($summary['table_count'] ?? 0),
            'estimated_bytes' => (int)($summary['estimated_bytes'] ?? 0),
        ];
    }

    /** Audit history describes generated exports; it does NOT mean a file is stored on the server. */
    public function history(): array
    {
        $statement = $this->db->prepare("SELECT a.created_at, a.description, u.first_name, u.last_name
            FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id
            WHERE a.action = 'DB_BACKUP_GENERATED'
            ORDER BY a.id DESC LIMIT 15");
        $statement->execute();
        $rows = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!preg_match('/^tables=(\d+);rows=(\d+);bytes=(\d+);sha256=([a-f0-9]{64})$/D', (string)$row['description'], $m)) {
                continue;
            }
            $rows[] = [
                'created_at' => $row['created_at'],
                'actor' => trim((string)($row['first_name'] ?? '') . ' ' . (string)($row['last_name'] ?? '')) ?: 'Former user',
                'tables' => (int)$m[1], 'rows' => (int)$m[2],
                'bytes' => (int)$m[3], 'sha256' => $m[4],
            ];
        }
        return $rows;
    }

    /**
     * Produces a complete table-only SQL snapshot. The caller owns and must close
     * the returned stream. Aborts rather than silently omitting unsupported objects.
     * Requires InnoDB tables for a consistent transactional data snapshot.
     *
     * @return array{stream:resource, bytes:int, sha256:string, tables:int, rows:int, filename:string}
     */
    public function generate(): array
    {
        if (!self::exportAccessAllowed()) {
            throw new RuntimeException('Database export requires an authenticated Developer session.');
        }
        $tables = $this->tablesForExport();
        if (!$tables) throw new RuntimeException('The database contains no tables to export.');
        $this->ensureSupportedSchema($tables);

        // Acquire all schema definitions and column metadata before using unbuffered row queries.
        foreach ($tables as &$table) {
            $quoted = self::identifier($table['name']);
            $row = $this->db->query('SHOW CREATE TABLE ' . $quoted)->fetch(PDO::FETCH_ASSOC);
            $definition = $row['Create Table'] ?? null;
            if (!is_string($definition) || $definition === '') {
                throw new RuntimeException('Unable to read a table definition.');
            }
            $columns = $this->db->prepare('SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION');
            $columns->execute([$table['name']]);
            $table['definition'] = $definition;
            $table['columns'] = $columns->fetchAll(PDO::FETCH_ASSOC);
            if (!$table['columns']) throw new RuntimeException('Unable to read table columns.');
        }
        unset($table);

        $tempDir = realpath(sys_get_temp_dir());
        $siteRoot = realpath(__DIR__ . '/../..');
        if ($tempDir === false || $siteRoot === false || $tempDir === $siteRoot ||
            strncmp($tempDir, $siteRoot . DIRECTORY_SEPARATOR, strlen($siteRoot) + 1) === 0) {
            throw new RuntimeException('Secure temporary storage outside the web root is unavailable.');
        }
        $stream = tmpfile();
        if ($stream === false) throw new RuntimeException('A secure temporary export file could not be created.');
        $hash = hash_init('sha256');
        $bytes = 0;
        $rows = 0;
        $snapshotActive = false;
        $unbuffered = false;
        $previousTimeZone = null;
        try {
            $previousTimeZone = (string)$this->db->query('SELECT @@session.time_zone')->fetchColumn();
            // TIMESTAMP values are read and restored at UTC to avoid timezone conversion.
            $this->db->exec("SET SESSION time_zone = '+00:00'");
            $this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $this->db->beginTransaction();
            $snapshotActive = true;
            // Force a non-locking consistent snapshot across all InnoDB row reads.
            $this->db->query('SELECT COUNT(*) FROM ' . self::identifier($tables[0]['name']))->fetchColumn();

            $this->write($stream, $hash, $bytes,
                "-- Faculty Hiring System database backup (PRIVATE: contains applicant records and tokens)\n" .
                '-- Generated: ' . gmdate('Y-m-d H:i:s') . " UTC\n" .
                "-- Restore only into a NEW, EMPTY database. Never import directly into the working FHS.\n" .
                "-- This dump contains base tables only; document files in /storage are NOT included.\n\n" .
                "SET NAMES utf8mb4;\nSET time_zone = '+00:00';\n" .
                "SET @FHS_OLD_FK=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0;\n" .
                "SET @FHS_OLD_UNIQUE=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0;\n" .
                "SET @FHS_OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n");

            // Unbuffered queries avoid loading the entire database into PHP memory.
            if (!defined('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY')) {
                throw new RuntimeException('This PHP installation does not support MySQL streaming exports.');
            }
            $this->db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
            $unbuffered = true;
            foreach ($tables as $table) {
                $name = self::identifier($table['name']);
                $columnNames = array_map(static fn($column) => self::identifier($column['COLUMN_NAME']), $table['columns']);
                $this->write($stream, $hash, $bytes, '-- Table: ' . str_replace(["\r", "\n"], ' ', $table['name']) . "\n" . $table['definition'] . ";\n\n");
                $select = $this->db->query('SELECT ' . implode(', ', $columnNames) . ' FROM ' . $name);
                try {
                    while (($row = $select->fetch(PDO::FETCH_NUM)) !== false) {
                        $values = [];
                        foreach ($row as $index => $value) {
                            $type = strtolower((string)$table['columns'][$index]['DATA_TYPE']);
                            $values[] = self::sqlValue($value, $type);
                        }
                        $this->write($stream, $hash, $bytes,
                            'INSERT INTO ' . $name . ' (' . implode(', ', $columnNames) . ') VALUES (' . implode(', ', $values) . ");\n");
                        $rows++;
                    }
                } finally {
                    $select->closeCursor();
                }
                $this->write($stream, $hash, $bytes, "\n");
            }
            $this->write($stream, $hash, $bytes,
                "SET FOREIGN_KEY_CHECKS=@FHS_OLD_FK;\nSET UNIQUE_CHECKS=@FHS_OLD_UNIQUE;\n" .
                "SET SQL_MODE=@FHS_OLD_SQL_MODE;\n-- END OF COMPLETE FHS TABLE BACKUP\n");
            $this->db->commit();
            $snapshotActive = false;
            $digest = hash_final($hash);
            rewind($stream);
            $contentsDigest = hash_init('sha256');
            hash_update_stream($contentsDigest, $stream);
            if (!hash_equals($digest, hash_final($contentsDigest))) {
                throw new RuntimeException('Backup checksum verification failed.');
            }
            rewind($stream);
            return [
                'stream' => $stream, 'bytes' => $bytes, 'sha256' => $digest,
                'tables' => count($tables), 'rows' => $rows,
                'filename' => 'fhs_database_' . gmdate('Ymd_His') . '_utc.sql',
            ];
        } catch (Throwable $error) {
            fclose($stream); // Discard any incomplete SQL dump.
            throw $error;
        } finally {
            if ($snapshotActive && $this->db->inTransaction()) $this->db->rollBack();
            if ($unbuffered) $this->db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
            if ($previousTimeZone !== null) {
                // The original timezone comes from the server, never user input.
                try {
                    $this->db->exec('SET SESSION time_zone = ' . $this->db->quote($previousTimeZone));
                } catch (Throwable $ignored) {
                    error_log('FHS database export: unable to reset database session timezone.');
                }
            }
        }
    }

    private function tablesForExport(): array
    {
        $rows = $this->db->query("SELECT TABLE_NAME AS name, ENGINE AS engine
            FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
            ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            if (strtoupper((string)$row['engine']) !== 'INNODB') {
                throw new RuntimeException('This exporter requires InnoDB base tables only. Use phpMyAdmin for other database objects.');
            }
        }
        return $rows;
    }

    private function ensureSupportedSchema(array $tables): void
    {
        // Fail closed rather than produce an incomplete backup that omits database objects.
        foreach (['TRIGGERS' => 'TRIGGER_SCHEMA', 'ROUTINES' => 'ROUTINE_SCHEMA', 'EVENTS' => 'EVENT_SCHEMA'] as $objects => $schemaField) {
            $found = $this->db->query("SELECT COUNT(*) FROM information_schema.$objects WHERE $schemaField = DATABASE()")->fetchColumn();
            if ((int)$found > 0) {
                throw new RuntimeException('Database routines, events or triggers were found. Use phpMyAdmin for a complete export.');
            }
        }
    }

    private static function identifier(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    private static function sqlValue($value, string $type): string
    {
        if ($value === null) return 'NULL';
        if (is_resource($value)) $value = stream_get_contents($value);
        $data = (string)$value;
        if ($data === '') return "''";
        $hex = '0x' . bin2hex($data);
        // Keep raw bytes for BLOB/BINARY/BIT types; preserve Unicode text via UTF-8.
        if (in_array($type, ['binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob', 'bit'], true)) {
            return $hex;
        }
        return 'CONVERT(' . $hex . ' USING utf8mb4)';
    }

    private function write($stream, $hash, int &$bytes, string $chunk): void
    {
        $length = strlen($chunk);
        if ($bytes + $length > self::MAX_EXPORT_BYTES) {
            throw new RuntimeException('Backup exceeds the 256 MiB safety limit. Use protected hosting database export tools for a larger backup.');
        }
        $written = 0;
        while ($written < $length) {
            $n = fwrite($stream, substr($chunk, $written));
            if ($n === false || $n === 0) throw new RuntimeException('Unable to write the temporary database backup.');
            $written += $n;
        }
        hash_update($hash, $chunk);
        $bytes += $length;
    }
}
