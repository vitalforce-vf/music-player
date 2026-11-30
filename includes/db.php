<?php
/**
 * DB connection (PDO singleton).
 */

declare(strict_types=1);

final class Database
{
    private static ?PDO $pdo = null;

    public static function conn(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }

        // P2-fix: is_file-проверка — иначе require бросает fatal с утечкой абсолютного пути.
        $cfgFile = __DIR__ . '/../config/database.php';
        if (!is_file($cfgFile)) {
            throw new RuntimeException('config/database.php not found — run install.php');
        }
        $cfg = require $cfgFile;

        $dsn = sprintf(
            'mysql:host=%s;dbname=%s;charset=%s',
            $cfg['host'] ?? 'localhost',
            $cfg['dbname'] ?? 'music_player',
            $cfg['charset'] ?? 'utf8mb4'
        );

        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];

        try {
            self::$pdo = new PDO($dsn, $cfg['username'], $cfg['password'], $options);
        } catch (PDOException $e) {
            error_log('DB connection failed: ' . $e->getMessage());
            http_response_code(500);
            if (PHP_SAPI === 'cli') {
                fwrite(STDERR, "DB error: " . $e->getMessage() . "\n");
                exit(1);
            }
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error' => 'Database unavailable', 'code' => 500]);
            exit;
        }

        return self::$pdo;
    }

    /**
     * Свежее (не синглтон) PDO-соединение с auto-commit.
     *
     * Используется сканером для частых обновлений прогресса в scan_status
     * ВО ВРЕМЯ основной транзакции на $db: т.к. InnoDB default isolation =
     * REPEATABLE READ, polling-соединение (api/scanner.php) не видит
     * незакоммиченные writes из транзакции $db. Отдельное соединение с
     * auto-commit пишет прогресс мгновенно видимым для poller'а.
     */
    public static function freshConn(): PDO
    {
        // P2-fix: is_file-проверка — иначе require бросает fatal с утечкой абсолютного пути.
        $cfgFile = __DIR__ . '/../config/database.php';
        if (!is_file($cfgFile)) {
            throw new RuntimeException('config/database.php not found — run install.php');
        }
        $cfg = require $cfgFile;
        $dsn = sprintf(
            'mysql:host=%s;dbname=%s;charset=%s',
            $cfg['host'] ?? 'localhost',
            $cfg['dbname'] ?? 'music_player',
            $cfg['charset'] ?? 'utf8mb4'
        );
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_SILENT,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];
        return new PDO($dsn, $cfg['username'], $cfg['password'], $options);
    }
}
