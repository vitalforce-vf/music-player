<?php
/**
 * CSRF-защита.
 */

declare(strict_types=1);

final class Csrf
{
    public const TOKEN_KEY  = 'csrf_token';
    public const FIELD_NAME = '_csrf';

    public static function generate(): string
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        if (empty($_SESSION[self::TOKEN_KEY])) {
            $_SESSION[self::TOKEN_KEY] = bin2hex(random_bytes(32));
        }
        return $_SESSION[self::TOKEN_KEY];
    }

    public static function field(): string
    {
        $token = self::generate();
        return sprintf('<input type="hidden" name="%s" value="%s">', self::FIELD_NAME, htmlspecialchars($token, ENT_QUOTES));
    }

    public static function meta(): string
    {
        $token = self::generate();
        return '<meta name="csrf-token" content="' . htmlspecialchars($token, ENT_QUOTES) . '">';
    }

    /**
     * Проверить CSRF-токен, предъявленный клиентом.
     *
     * Порядок принятия (P1-3): сначала поле `_csrf` из POST-тела, затем
     * заголовок запроса `X-CSRF-Token`. GET-параметры НИКОГДА не принимаются —
     * токен в URL утекает в Referer-заголовки, историю браузера, логи прокси
     * и страницы ошибок.
     *
     * Вызывающий может передать явный токен для проверки кастомного канала,
     * но поведение по умолчанию — безопасное, описанное выше.
     */
    public static function verify(?string $token = null): bool
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        if ($token === null) {
            $token = $_POST[self::FIELD_NAME]
                ?? $_SERVER['HTTP_X_CSRF_TOKEN']
                ?? null;
        }
        if (empty($token) || empty($_SESSION[self::TOKEN_KEY])) {
            return false;
        }
        return hash_equals($_SESSION[self::TOKEN_KEY], (string)$token);
    }
}
