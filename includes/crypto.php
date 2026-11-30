<?php
/**
 * Криптографические хелперы уровня приложения.
 *
 * Используются для шифрования паролей MPD, хранящихся в таблице `sources`,
 * чтобы дамп БД не раскрывал их. Ключ живёт в config/database.php (константа
 * `mpd_key`, 32 байта hex-кодированные) и НИКОГДА не хранится в БД.
 *
 * Шифр: AES-256-GCM (authenticated). Каждый ciphertext несёт свежий 96-битный
 * IV и 128-битный тег аутентификации. Формат вывода (текст, безопасный для
 * VARCHAR-колонки):
 *
 *     "gcm1:" . base64(IV ‖ ciphertext ‖ tag)
 *
 * Префикс "gcm1:" позволяет обнаружить legacy plaintext-значения и
 * мигрировать их при следующем сохранении. `mpd_decrypt()` возвращает null
 * для всего, что не декодируется или не проходит аутентификацию — вызывающий
 * код должен трактовать null как «нет пароля».
 */

declare(strict_types=1);

if (!function_exists('mpd_key')) {
    /**
     * Получить сырой 32-байтовый AES-ключ из конфига. Возвращает null, если
     * ключ отсутствует или malformed — вызывающий код должен отказать в
     * шифровании/расшифровке, а не молча использовать неправильный ключ.
     */
    function mpd_key(): ?string
    {
        $cfgFile = __DIR__ . '/../config/database.php';
        if (!is_file($cfgFile)) return null;
        $cfg = require $cfgFile;
        $hex = $cfg['mpd_key'] ?? '';
        if (!is_string($hex) || !preg_match('/^[0-9a-f]{64}$/i', $hex)) return null;
        return hex2bin($hex);
    }
}

if (!function_exists('mpd_encrypt')) {
    /**
     * Зашифровать plaintext-пароль AES-256-GCM.
     * Возвращает "gcm1:" . base64(IV ‖ ciphertext ‖ tag) или null при ошибке
     * (нет ключа, нет openssl, GCM недоступен).
     */
    function mpd_encrypt(string $plaintext): ?string
    {
        if ($plaintext === '') return null;
        $key = mpd_key();
        if ($key === null) return null;
        if (!function_exists('openssl_encrypt')) return null;
        $iv  = random_bytes(12); // 96-битный IV — рекомендуется для GCM
        $tag = '';
        $ct  = @openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($ct === false) return null;
        return 'gcm1:' . base64_encode($iv . $ct . $tag);
    }
}

if (!function_exists('mpd_decrypt')) {
    /**
     * Расшифровать значение, созданное mpd_encrypt(). Возвращает plaintext
     * или null, если вход пустой, не в формате gcm1, не проходит аутентификацию
     * или ключ недоступен.
     *
     * ВАЖНО: вызывающий код должен затереть возвращаемую строку из памяти
     * после использования (присвоить null, перезаписать). PHP-строки
     * неизменяемы, поэтому истинная zeroisation невозможна, но мы
     * ограничиваем окно — plaintext живёт только в локальной области видимости.
     */
    function mpd_decrypt(?string $blob): ?string
    {
        if ($blob === null || $blob === '') return null;
        if (!str_starts_with($blob, 'gcm1:')) {
            // Legacy plaintext-значение (доэра шифрования). Возвращаем как есть,
            // чтобы существующие источники продолжали работать до пересохранения
            // через админку, которое перешифрует. Это намеренный migration-shim.
            // P2-fix: логируем для наблюдаемости — админ должен пересохранить источник
            // и перешифровать пароль. После полной миграции этот fallback следует удалить.
            Logger::error('crypto', 'legacy plaintext MPD password decrypted — re-save source to re-encrypt', ['len' => strlen($blob)]);
            return $blob;
        }
        $key = mpd_key();
        if ($key === null) return null;
        if (!function_exists('openssl_decrypt')) return null;

        $raw = base64_decode(substr($blob, 5), true);
        if ($raw === false || strlen($raw) < 12 + 16) return null;

        $iv  = substr($raw, 0, 12);
        $tag = substr($raw, -16);
        $ct  = substr($raw, 12, strlen($raw) - 12 - 16);
        $pt  = @openssl_decrypt($ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        return $pt === false ? null : $pt;
    }
}

if (!function_exists('mpd_password_is_encrypted')) {
    /** True, если хранимое значение в формате envelope gcm1. */
    function mpd_password_is_encrypted(?string $blob): bool
    {
        return $blob !== null && $blob !== '' && str_starts_with($blob, 'gcm1:');
    }
}
