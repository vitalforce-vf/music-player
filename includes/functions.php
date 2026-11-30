<?php
/**
 * Helper functions.
 */

declare(strict_types=1);

/**
 * Путь к системному CA-пакету (используется curl для TLS-верификации).
 *
 * libcurl на большинстве Linux-дистрибутивов подхватывает это автоматически,
 * но некоторые минимальные PHP-FPM-сборки поставляются с неправильным
 * дефолтом. Мы пробуем стандартные расположения и экспонируем результат через
 * константу MPM_CA_BUNDLE, чтобы каждый curl-вызов (lyrics, переводы,
 * MPD-over-TLS) мог делать:
 *
 *   if (defined('MPM_CA_BUNDLE') && is_file(MPM_CA_BUNDLE))
 *       curl_setopt($ch, CURLOPT_CAINFO, MPM_CA_BUNDLE);
 *   curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
 *   curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
 */
if (!defined('MPM_CA_BUNDLE')) {
    foreach ([
        '/etc/ssl/certs/ca-certificates.crt',   // Debian/Ubuntu/Alpine
        '/etc/pki/tls/certs/ca-bundle.crt',      // RHEL/CentOS/Fedora/Alma
        '/etc/ssl/cert.pem',                     // macOS / FreeBSD
        '/usr/local/share/certs/ca-root-nss.crt',// FreeBSD
        '/etc/openssl/certs/ca-certificates.crt',// некоторые BSD
    ] as $candidate) {
        if (@is_file($candidate)) {
            define('MPM_CA_BUNDLE', $candidate);
            break;
        }
    }
    if (!defined('MPM_CA_BUNDLE')) {
        define('MPM_CA_BUNDLE', '');
    }
}

if (!function_exists('json_response')) {
    function json_response($data, int $code = 200): void
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}

if (!function_exists('json_error')) {
    function json_error(string $message, int $code = 400, array $extra = []): void
    {
        json_response(array_merge(['success' => false, 'error' => $message, 'code' => $code], $extra), $code);
    }
}

if (!function_exists('require_post')) {
    function require_post(array $fields): ?string
    {
        foreach ($fields as $f) {
            if (!isset($_POST[$f]) || (is_string($_POST[$f]) && trim((string)$_POST[$f]) === '')) {
                return $f;
            }
        }
        return null;
    }
}

if (!function_exists('param')) {
    function param(string $key, $default = null)
    {
        return $_GET[$key] ?? $_POST[$key] ?? $default;
    }
}

if (!function_exists('ensure_safe_path')) {
    /**
     * Resolve a real path and ensure it stays inside the given base dir.
     * Returns the resolved realpath or null on traversal attempt.
     */
    function ensure_safe_path(string $base, string $candidate): ?string
    {
        $base = realpath($base);
        if ($base === false) {
            return null;
        }
        $resolved = realpath($candidate);
        if ($resolved === false) {
            // File may not exist yet (e.g., during scanning). Try strict normalization.
            // P2-fix: realpath(dirname()) может вернуть false → бывший concat давал
            // строку "false/basename" (bogus-путь, обход containment-проверки).
            $dirReal = realpath(dirname($candidate));
            if ($dirReal === false) {
                return null;  // родительская директория не существует/нечитаема — небезопасно
            }
            $resolved = $dirReal . DIRECTORY_SEPARATOR . basename($candidate);
        }
        if (strpos($resolved, $base . DIRECTORY_SEPARATOR) !== 0 && $resolved !== $base) {
            return null;
        }
        return $resolved;
    }
}

if (!function_exists('format_duration')) {
    function format_duration(?float $seconds): string
    {
        if ($seconds === null || $seconds <= 0) return '--:--';
        $s = (int)round($seconds);
        $h = intdiv($s, 3600);
        $m = intdiv($s % 3600, 60);
        $sec = $s % 60;
        if ($h > 0) {
            return sprintf('%d:%02d:%02d', $h, $m, $sec);
        }
        return sprintf('%d:%02d', $m, $sec);
    }
}

if (!function_exists('format_bytes')) {
    function format_bytes(?int $bytes): string
    {
        if ($bytes === null) return '';
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        $b = (float)$bytes;
        while ($b >= 1024 && $i < count($units) - 1) {
            $b /= 1024;
            $i++;
        }
        return round($b, $i === 0 ? 0 : 1) . ' ' . $units[$i];
    }
}

if (!function_exists('client_ip')) {
    function client_ip(): string
    {
        // Trust only direct REMOTE_ADDR for security.
        return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    }
}

if (!function_exists('random_password')) {
    function random_password(int $length = 16): string
    {
        $alphabet = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789!@#$%^&*()-_=+';
        $out = '';
        $max = strlen($alphabet) - 1;
        for ($i = 0; $i < $length; $i++) {
            $out .= $alphabet[random_int(0, $max)];
        }
        return $out;
    }
}

if (!function_exists('scan_log')) {
    function scan_log(string $message): void
    {
        $logDir = __DIR__ . '/../data';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0750, true);
        }
        $line = sprintf("[%s] %s\n", date('Y-m-d H:i:s'), $message);
        @file_put_contents($logDir . '/scan.log', $line, FILE_APPEND);
    }
}

if (!function_exists('setting_get')) {
    function setting_get(PDO $db, string $key, $default = null)
    {
        $stmt = $db->prepare('SELECT `value` FROM `settings` WHERE `key` = ?');
        $stmt->execute([$key]);
        $v = $stmt->fetchColumn();
        return $v === false ? $default : $v;
    }
}

if (!function_exists('setting_set')) {
    function setting_set(PDO $db, string $key, string $value): void
    {
        $stmt = $db->prepare(
            'INSERT INTO `settings` (`key`,`value`) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)'
        );
        $stmt->execute([$key, $value]);
    }
}

if (!function_exists('supported_audio_extensions')) {
    function supported_audio_extensions(): array
    {
        return ['mp3','flac','wav','ogg','opus','m4a','aac','wma','ape'];
    }
}

if (!function_exists('is_supported_audio')) {
    function is_supported_audio(string $filename): bool
    {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        return in_array($ext, supported_audio_extensions(), true);
    }
}
