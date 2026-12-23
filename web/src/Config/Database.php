<?php

declare(strict_types=1);

namespace App\Config;

use PDO;
use PDOException;
use RuntimeException;

final class Database
{
    private static ?PDO $instance = null;

    /**
     * Strict PDO options enforced on all MySQL connections.
     *
     * @return array<int, mixed>
     */
    public static function getPdoOptions(): array
    {
        return [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci",
        ];
    }

    public static function getConnection(): PDO
    {
        if (self::$instance !== null) {
            return self::$instance;
        }

        $host = Env::getString('DB_HOST', '127.0.0.1');
        $port = Env::getInt('DB_PORT', 3306);
        $dbName = Env::getString('DB_NAME', 'opac_ai');
        $user = Env::getString('DB_USER', 'root');
        $pass = Env::get('DB_PASS', '') ?? '';
        $charset = Env::getString('DB_CHARSET', 'utf8mb4');

        // Whitelist charset identifier to prevent DSN manipulation
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $charset)) {
            $charset = 'utf8mb4';
        }

        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $host, $port, $dbName, $charset);

        try {
            $pdo = new PDO($dsn, $user, $pass, self::getPdoOptions());
            $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            self::$instance = $pdo;
            return self::$instance;
        } catch (PDOException $e) {
            throw new RuntimeException('Database connection failed: ' . $e->getMessage(), 0, $e);
        }
    }

    public static function setConnection(?PDO $pdo): void
    {
        self::$instance = $pdo;
    }

    public static function reset(): void
    {
        self::$instance = null;
    }

    public static function ping(?PDO $pdo = null): bool
    {
        try {
            $conn = $pdo ?? self::getConnection();
            $stmt = $conn->prepare('SELECT 1 AS ok');
            $stmt->execute();
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return is_array($row) && (int) ($row['ok'] ?? 0) === 1;
        } catch (\Throwable) {
            return false;
        }
    }
}
