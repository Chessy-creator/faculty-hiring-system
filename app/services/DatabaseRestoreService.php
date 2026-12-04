<?php
/**
 * Local Developer-only FHS SQL restore. Data-only changes to an IDENTICAL
 * InnoDB schema run inside one transaction; no DROP/CREATE/ALTER operations.
 * A strict reader recognizes only the output of DatabaseBackupService.
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/DatabaseBackupService.php';

final class DatabaseRestoreService
{
    private PDO $db;
    public const MAX_IMPORT_BYTES = 268435456; // Corresponds to exporter limit (256 MiB).
    private const MAX_LINE_BYTES = 8388608; // Reject exceptionally large individual SQL rows.
    private const MAX_ROWS = 1000000;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /** Check current base tables against the backup without changing data. */
    public function validate(string $file): array
    {
        $meta = self::inspectFile($file, $this->currentTables());
        $meta['registered'] = $this->isRecordedBackup($meta['sha256']);
        return $meta;
    }

    /**
     * Pure, strict parser separated from the database connection for testing.
     * $expected indexed by table name; each has 'definition' and 'columns'.
     * The callback receives table name, ordered columns, and decoded values.
     */
    public static function inspectFile(string $file, array $expected, ?callable $onRow = null): array
    {
        if (!is_file($file) || !is_readable($file) || is_link($file)) {
            throw new RuntimeException('The SQL backup cannot be read.');
        }
        $bytes = filesize($file);
        if ($bytes === false || $bytes < 250 || $bytes > self::MAX_IMPORT_BYTES) {
            throw new RuntimeException('The SQL backup has an invalid size or exceeds 256 MiB.');
        }
        if (!$expected) throw new RuntimeException('The selected database has no tables.');
        $handle = fopen($file, 'rb');
        if ($handle === false) throw new RuntimeException('Unable to open the SQL backup.');
        $count = 0;
        try {
            self::expect($handle, "-- Faculty Hiring System database backup (PRIVATE: contains applicant records and tokens)\n");
            $generated = self::line($handle);
            if (!preg_match('/^-- Generated: (\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}) UTC\n$/D', (string)$generated, $match)) {
                throw new RuntimeException('Unrecognized FHS backup header.');
            }
            self::expect($handle, "-- Restore only into a NEW, EMPTY database. Never import directly into the working FHS.\n");
            self::expect($handle, "-- This dump contains base tables only; document files in /storage are NOT included.\n");
            self::expect($handle, "\n");
            foreach ([
                "SET NAMES utf8mb4;\n", "SET time_zone = '+00:00';\n",
                "SET @FHS_OLD_FK=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0;\n",
                "SET @FHS_OLD_UNIQUE=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0;\n",
                "SET @FHS_OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n",
                "\n",
            ] as $statement) self::expect($handle, $statement);

            foreach ($expected as $name => $table) {
                $identifier = self::identifier($name);
                self::expect($handle, '-- Table: ' . $name . "\n");
                $definition = '';
                do {
                    $line = self::line($handle);
                    if ($line === null) throw new RuntimeException('The backup ended during table definitions.');
                    $definition .= $line;
                    if (strlen($definition) > self::MAX_LINE_BYTES) {
                        throw new RuntimeException('A table definition exceeds the safety limit.');
                    }
                } while (!str_ends_with($line, ";\n"));
                if (self::normalizeDefinition(substr($definition, 0, -2)) !== self::normalizeDefinition($table['definition'])) {
                    throw new RuntimeException('The backup does not match the current database table structures.');
                }
                self::expect($handle, "\n");
                $columns = $table['columns'];
                $prefix = 'INSERT INTO ' . $identifier . ' (' . implode(', ', array_map([self::class, 'identifier'], $columns)) . ') VALUES (';
                while (true) {
                    $line = self::line($handle);
                    if ($line === "\n") break;
                    if ($line === null || !str_starts_with($line, $prefix) || !str_ends_with($line, ");\n")) {
                        throw new RuntimeException('Unrecognized or incomplete FHS row statement.');
                    }
                    $valueText = substr($line, strlen($prefix), -3);
                    $tokens = explode(', ', $valueText);
                    if (count($tokens) !== count($columns)) {
                        throw new RuntimeException('The backup contains an unexpected number of columns.');
                    }
                    $values = [];
                    foreach ($tokens as $token) $values[] = self::decodeValue($token);
                    $count++;
                    if ($count > self::MAX_ROWS) throw new RuntimeException('Backup exceeds the safe row limit.');
                    if ($onRow !== null) $onRow($name, $columns, $values);
                }
            }
            foreach ([
                "SET FOREIGN_KEY_CHECKS=@FHS_OLD_FK;\n",
                "SET UNIQUE_CHECKS=@FHS_OLD_UNIQUE;\n",
                "SET SQL_MODE=@FHS_OLD_SQL_MODE;\n",
                "-- END OF COMPLETE FHS TABLE BACKUP\n",
            ] as $footer) self::expect($handle, $footer);
            if (fgetc($handle) !== false) throw new RuntimeException('Unexpected content after the backup completion marker.');
        } finally {
            fclose($handle);
        }
        $hash = hash_file('sha256', $file);
        if ($hash === false) throw new RuntimeException('Unable to verify SQL file integrity.');
        return ['tables' => count($expected), 'rows' => $count, 'bytes' => $bytes,
            'sha256' => $hash, 'generated_utc' => $match[1]];
    }

    /**
     * Restores DATA ONLY, for a byte-compatible table schema. InnoDB transactional
     * DML is rolled back if even one statement or integrity check fails.
     * Do not use against an active shared database; callers enforce local-only.
     */
    public function restore(string $file, string $expectedHash): array
    {
        if (!DatabaseBackupService::localAccessAllowed()) {
            throw new RuntimeException('Restoration is disabled outside local XAMPP.');
        }
        $meta = $this->validate($file);
        if (!hash_equals($expectedHash, $meta['sha256'])) {
            throw new RuntimeException('The uploaded backup differs from the validated preview.');
        }
        if (!$meta['registered']) {
            throw new RuntimeException('The backup checksum is not recorded in FHS backup history.');
        }

        // A cooperative lock prevents two Developer restore operations running together.
        $lockName = 'fhs_database_restore';
        $acquired = (int)$this->db->query("SELECT GET_LOCK('fhs_database_restore', 3)")->fetchColumn();
        if ($acquired !== 1) throw new RuntimeException('Another database restore is already in progress.');
        $started = false;
        $fk = null;
        $mode = null;
        $timezone = null;
        try {
            $fk = (int)$this->db->query('SELECT @@SESSION.FOREIGN_KEY_CHECKS')->fetchColumn();
            $mode = (string)$this->db->query('SELECT @@SESSION.SQL_MODE')->fetchColumn();
            $timezone = (string)$this->db->query('SELECT @@SESSION.time_zone')->fetchColumn();
            $this->db->exec("SET SESSION time_zone='+00:00'");
            // Preserve strict SQL validation while allowing explicit zero IDs from exporter.
            $newMode = in_array('NO_AUTO_VALUE_ON_ZERO', explode(',', $mode), true)
                ? $mode : trim($mode . ',NO_AUTO_VALUE_ON_ZERO', ',');
            $this->db->exec('SET SESSION sql_mode=' . $this->db->quote($newMode));
            $this->db->exec('SET SESSION foreign_key_checks=0');
            $this->db->beginTransaction();
            $started = true;
            $tables = $this->currentTables();
            // These are DELETE statements, never TRUNCATE or DROP (both implicitly commit).
            foreach ($tables as $name => $_) {
                $this->db->exec('DELETE FROM ' . self::identifier($name));
            }
            $prepared = [];
            $restored = self::inspectFile($file, $tables, function (string $name, array $columns, array $values) use (&$prepared): void {
                if (!isset($prepared[$name])) {
                    $prepared[$name] = $this->db->prepare('INSERT INTO ' . self::identifier($name) .
                        ' (' . implode(', ', array_map([self::class, 'identifier'], $columns)) .
                        ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')');
                }
                $stmt = $prepared[$name];
                foreach ($values as $index => $value) {
                    $stmt->bindValue($index + 1, $value, $value === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
                }
                $stmt->execute();
                $stmt->closeCursor();
            });
            if (!hash_equals($expectedHash, $restored['sha256']) || $restored['rows'] !== $meta['rows']) {
                throw new RuntimeException('Backup integrity changed while restoration was running.');
            }
            $this->checkForeignKeys();
            $this->db->commit();
            $started = false;
            return $restored;
        } catch (Throwable $error) {
            if ($started && $this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        } finally {
            // Session switches are reverted even on SQL exceptions. Lock is released.
            try {
                if ($fk !== null) $this->db->exec('SET SESSION foreign_key_checks=' . $fk);
                if ($mode !== null) $this->db->exec('SET SESSION sql_mode=' . $this->db->quote($mode));
                if ($timezone !== null) $this->db->exec('SET SESSION time_zone=' . $this->db->quote($timezone));
            } catch (Throwable $resetError) { error_log('FHS database restore could not reset connection session settings.'); }
            try { $this->db->query("SELECT RELEASE_LOCK('fhs_database_restore')")->fetchColumn(); }
            catch (Throwable $lockError) { error_log('FHS database restore could not release session lock.'); }
        }
    }

    public function history(): array
    {
        $stmt = $this->db->query("SELECT a.created_at, a.action, a.description, u.first_name, u.last_name
            FROM audit_logs a LEFT JOIN users u ON a.user_id=u.id
            WHERE a.action IN ('DB_RESTORE_COMPLETED','DB_RESTORE_FAILED') ORDER BY a.id DESC LIMIT 15");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function currentTables(): array
    {
        $all = $this->db->query('SELECT TABLE_NAME AS name, TABLE_TYPE AS type, ENGINE AS engine
            FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME')->fetchAll(PDO::FETCH_ASSOC);
        $expected = [];
        foreach ($all as $info) {
            if ($info['type'] !== 'BASE TABLE' || strtoupper((string)$info['engine']) !== 'INNODB') {
                throw new RuntimeException('Only databases containing InnoDB base tables can be restored.');
            }
            $name = $info['name'];
            $row = $this->db->query('SHOW CREATE TABLE ' . self::identifier($name))->fetch(PDO::FETCH_ASSOC);
            $columns = $this->db->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');
            $columns->execute([$name]);
            $expected[$name] = ['definition' => $row['Create Table'] ?? '',
                'columns' => $columns->fetchAll(PDO::FETCH_COLUMN)];
            if (!$expected[$name]['columns'] || !$expected[$name]['definition']) {
                throw new RuntimeException('Unable to inspect the complete database schema.');
            }
        }
        foreach (['TRIGGERS' => 'TRIGGER_SCHEMA', 'ROUTINES' => 'ROUTINE_SCHEMA', 'EVENTS' => 'EVENT_SCHEMA'] as $object => $column) {
            $total = (int)$this->db->query("SELECT COUNT(*) FROM information_schema.$object WHERE $column=DATABASE()")->fetchColumn();
            if ($total !== 0) throw new RuntimeException('Unsupported database objects were found. Restoration was blocked.');
        }
        return $expected;
    }

    private function checkForeignKeys(): void
    {
        $refs = $this->db->query('SELECT TABLE_NAME, CONSTRAINT_NAME, COLUMN_NAME,
            REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME, REFERENCED_TABLE_SCHEMA
            FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE()
            AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION')
            ->fetchAll(PDO::FETCH_ASSOC);
        $groups = [];
        $database = (string)$this->db->query('SELECT DATABASE()')->fetchColumn();
        foreach ($refs as $ref) {
            if ($ref['REFERENCED_TABLE_SCHEMA'] !== $database) {
                throw new RuntimeException('Foreign keys to another database are not supported by local restoration.');
            }
            $groups[$ref['TABLE_NAME'] . '|' . $ref['CONSTRAINT_NAME']][] = $ref;
        }
        foreach ($groups as $parts) {
            $first = $parts[0];
            $joins = [];
            $present = [];
            foreach ($parts as $part) {
                $child = 'c.' . self::identifier($part['COLUMN_NAME']);
                $parent = 'p.' . self::identifier($part['REFERENCED_COLUMN_NAME']);
                $joins[] = $child . '=' . $parent;
                $present[] = $child . ' IS NOT NULL';
            }
            $sql = 'SELECT 1 FROM ' . self::identifier($first['TABLE_NAME']) . ' c LEFT JOIN ' .
                self::identifier($first['REFERENCED_TABLE_NAME']) . ' p ON ' . implode(' AND ', $joins) .
                ' WHERE ' . implode(' AND ', $present) . ' AND p.' .
                self::identifier($first['REFERENCED_COLUMN_NAME']) . ' IS NULL LIMIT 1';
            if ($this->db->query($sql)->fetchColumn() !== false) {
                throw new RuntimeException('The imported data contains invalid foreign-key references; restoration was rolled back.');
            }
        }
    }

    private function isRecordedBackup(string $sha): bool
    {
        $stmt = $this->db->prepare("SELECT 1 FROM audit_logs WHERE
            (action='DB_BACKUP_GENERATED' AND description LIKE ?) OR
            (action='DB_RESTORE_COMPLETED' AND (description LIKE ? OR description LIKE ? OR description LIKE ?)) LIMIT 1");
        $stmt->execute(['%;sha256=' . $sha, '%;sha256=' . $sha,
            '%;sha256=' . $sha . ';safety_sha256=%', '%;safety_sha256=' . $sha]);
        return $stmt->fetchColumn() !== false;
    }

    private static function decodeValue(string $token): ?string
    {
        if ($token === 'NULL') return null;
        if ($token === "''") return '';
        if (preg_match('/^CONVERT\(0x([0-9a-f]+) USING utf8mb4\)$/D', $token, $m)) {
            return hex2bin($m[1]);
        }
        if (preg_match('/^0x([0-9a-f]+)$/D', $token, $m)) {
            return hex2bin($m[1]);
        }
        throw new RuntimeException('The SQL backup contains unsupported value syntax.');
    }

    private static function expect($handle, string $expected): void
    {
        if (self::line($handle) !== $expected) throw new RuntimeException('The SQL backup contains an unexpected statement.');
    }

    private static function line($handle): ?string
    {
        $line = fgets($handle, self::MAX_LINE_BYTES + 1);
        if ($line === false) return null;
        if (!str_ends_with($line, "\n")) throw new RuntimeException('SQL backup contains an incomplete or oversized line.');
        return $line;
    }

    private static function normalizeDefinition(string $definition): string
    {
        return preg_replace('/ AUTO_INCREMENT=\d+\b/', '', $definition);
    }

    private static function identifier(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }
}
