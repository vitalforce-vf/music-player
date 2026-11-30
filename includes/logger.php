<?php
/**
 * Централизованный логгер — P2-2.
 *
 * Единый сток для логов приложения: auth-события, state-changing API-операции,
 * ошибки внешних интеграций (MPD, lyrics), медленные запросы. Пишет в
 * data/app.log с ротацией по размеру (лимит 10 МиБ по умолчанию, хранить
 * 5 архивов).
 *
 * Использование:
 *   Logger::info('auth', 'user admin logged in', ['ip' => '1.2.3.4']);
 *   Logger::error('mpd', 'connect failed', ['host' => $h]);
 *
 * Уровни: debug < info < warning < error. Минимальный уровень задаётся через
 * env-переменную MPM_LOG_LEVEL (по умолчанию: info). debug также включается,
 * если DB-setting 'debug' равно '1' (запрашивается лениво один раз за запрос).
 */

declare(strict_types=1);

final class Logger
{
    public const LEVELS = ['debug' => 0, 'info' => 1, 'warning' => 2, 'error' => 3];

    private static ?int $minLevel = null;
    private static ?bool $debugFromDb = null;
    private static string $logFile;
    private static int $maxSize  = 10 * 1024 * 1024; // 10 MiB
    private static int $maxFiles = 5;

    public static function logFile(): string
    {
        return self::$logFile ??= (rtrim(__DIR__ . '/../data', '/') . '/app.log');
    }

    private static function minLevel(): int
    {
        if (self::$minLevel !== null) return self::$minLevel;
        $env = strtoupper((string)($_ENV['MPM_LOG_LEVEL'] ?? getenv('MPM_LOG_LEVEL') ?: 'INFO'));
        $lvl = self::LEVELS[strtolower($env)] ?? 1;
        // Если DB-setting 'debug' включён — опускаемся до debug.
        if (self::$debugFromDb === null) {
            self::$debugFromDb = false;
            try {
                $cfgFile = __DIR__ . '/../config/database.php';
                if (is_file($cfgFile)) {
                    $cfg = require $cfgFile;
                    $dsn = sprintf('mysql:host=%s;dbname=%s;charset=%s',
                        $cfg['host'] ?? 'localhost', $cfg['dbname'] ?? 'music_player', $cfg['charset'] ?? 'utf8mb4');
                    $pdo = new PDO($dsn, $cfg['username'] ?? '', $cfg['password'] ?? '',
                        [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
                    $stmt = $pdo->prepare('SELECT `value` FROM `settings` WHERE `key` = ?');
                    $stmt->execute(['debug']);
                    $v = $stmt->fetchColumn();
                    self::$debugFromDb = ($v === '1' || $v === 'true');
                }
            } catch (Throwable $e) { self::$debugFromDb = false; }
        }
        if (self::$debugFromDb) $lvl = 0;
        return self::$minLevel = $lvl;
    }

    public static function debug(string $category, string $message, array $context = []): void
    {
        self::write('debug', $category, $message, $context);
    }
    public static function info(string $category, string $message, array $context = []): void
    {
        self::write('info', $category, $message, $context);
    }
    public static function warning(string $category, string $message, array $context = []): void
    {
        self::write('warning', $category, $message, $context);
    }
    public static function error(string $category, string $message, array $context = []): void
    {
        self::write('error', $category, $message, $context);
    }

    private static function write(string $level, string $category, string $message, array $context): void
    {
        try {
            if (self::LEVELS[$level] < self::minLevel()) return;

            $logFile = self::logFile();
            $dir = dirname($logFile);
            if (!is_dir($dir)) @mkdir($dir, 0750, true);

            // Ротация при необходимости
            if (is_file($logFile) && filesize($logFile) > self::$maxSize) {
                self::rotate($logFile);
            }

            $line = sprintf(
                "[%s] [%s] [%s] %s%s\n",
                date('Y-m-d\\TH:i:sP'),
                strtoupper($level),
                $category,
                $message,
                $context ? ' ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : ''
            );
            @file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
        } catch (Throwable $e) {
            // Логирование никогда не должно бросать исключение.
            error_log('[Logger] failed: ' . $e->getMessage());
        }
    }

    private static function rotate(string $logFile): void
    {
        for ($i = self::$maxFiles - 1; $i >= 1; $i--) {
            $old = $logFile . '.' . $i;
            $new = $logFile . '.' . ($i + 1);
            if (is_file($old)) {
                if ($i + 1 > self::$maxFiles) @unlink($old);
                else @rename($old, $new);
            }
        }
        if (is_file($logFile)) @rename($logFile, $logFile . '.1');
    }

    /** Хелпер логирования медленных запросов — вызвать после замера ms. */
    public static function slowQuery(float $ms, string $sqlPreview): void
    {
        if ($ms >= 500.0) {
            self::warning('db.slow', sprintf('%.1f ms', $ms), ['sql' => mb_substr($sqlPreview, 0, 200)]);
        }
    }
}
