<?php
// app/config/database.php

class Database
{
    private static ?PDO $instance = null;

    public static function getConnection(): PDO
    {
        if (self::$instance === null) {
            $envValues = [];
            $envFile = __DIR__ . '/../../.env';
            if (is_file($envFile) && is_readable($envFile)) {
                foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                    $line = trim($line);
                    if ($line === '' || $line[0] === '#') {
                        continue;
                    }
                    $parts = explode('=', $line, 2);
                    if (count($parts) === 2) {
                        $envValues[trim($parts[0])] = trim(trim($parts[1]), "\"'");
                    }
                }
            }

            $readSetting = static function (string $name, string $default) use ($envValues): string {
                $environmentValue = getenv($name);
                if (is_string($environmentValue) && trim($environmentValue) !== '') {
                    return trim($environmentValue);
                }
                return array_key_exists($name, $envValues) ? $envValues[$name] : $default;
            };

            $host = $readSetting('DB_HOST', '127.0.0.1');
            $port = $readSetting('DB_PORT', '3306');
            $db = $readSetting('DB_NAME', 'db_faculty_hiring_system');
            $user = $readSetting('DB_USER', 'root');
            $pass = $readSetting('DB_PASS', '');
            $charset = 'utf8mb4';
            $dsn = "mysql:host={$host};port={$port};dbname={$db};charset={$charset}";

            $options = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ];

            try {
                self::$instance = new PDO($dsn, $user, $pass, $options);
            } catch (PDOException $e) {
                error_log('Database connection error: ' . $e->getMessage());
                throw new RuntimeException('The system is temporarily unable to connect to the database.');
            }
        }

        return self::$instance;
    }
}
