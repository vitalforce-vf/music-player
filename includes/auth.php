<?php
/**
 * Слой аутентификации (P0-2 / P1-6).
 *
 * Настоящий bcrypt-логин вместо режима «LAN без пароля»:
 *   - rate-limiting через существующую таблицу `login_attempts`
 *     (5 попыток / 15 мин на пару username+IP; lockout до истечения окна);
 *   - серверные сессии, привязанные к user_id + role (регенерация ID при входе);
 *   - принудительная смена пароля через существующую колонку `users.must_change_pwd`
 *     (устанавливается в 1 install.php для начального admin-аккаунта);
 *   - жёсткое разделение между HTML-страницами (редирект на login.php) и
 *     API-эндпоинтами (возврат 401 JSON).
 *
 * Legacy-путь «LAN mode — авто-создаваемый local user» удалён: каждый запрос
 * должен предъявлять валидную session-cookie, полученную через login.php.
 */

declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/crypto.php';
require_once __DIR__ . '/logger.php';

final class Auth
{
    public const SESSION_LIFETIME    = 60 * 60 * 24 * 7; // 7 days
    public const RATE_LIMIT_WINDOW   = 900;              // 15 minutes
    public const RATE_LIMIT_MAX      = 5;                // 5 attempts per window
    public const RATE_LIMIT_LOCKOUT  = 900;              // locked for 15 min after threshold
    public const GUEST_ACCESS        = true;             // v7.97.5: player без пароля (guest); admin защищён requireAdmin()
    public const GUEST_USERNAME      = 'guest';          // системная guest-учётка (role='guest')
    public const REMEMBER_LIFETIME   = 60 * 60 * 24 * 30; // 30 days — remember-me cookie TTL
    public const REMEMBER_COOKIE     = 'mp_remember';     // v7.97.12: split-token cookie name

    private static ?array $user = null;
    private static bool $sessionStarted = false;

    public static function startSession(): void
    {
        if (self::$sessionStarted || session_status() === PHP_SESSION_ACTIVE) {
            self::$sessionStarted = true;
            return;
        }

        session_set_cookie_params([
            'lifetime' => self::SESSION_LIFETIME,
            'path'     => '/',
            'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        // v7.97.9: выравниваем TTL серверных данных сессии под cookie (7 дней).
        // Раньше gc_maxlifetime брался из php.ini (часто 1440с = 24мин) — серверные
        // данные сессии чистились задолго до истечения 7-дневного cookie. После
        // ~24мин простоя сессия пуста при валидной cookie → requireLogin падал в
        // guest-ветку, а при недоступности БД (ensureGuestSession ловит Throwable и
        // return) self::$user оставался null → вызывающая страница разыменовывала
        // $user['id'] → null-offset → ErrorException → 500 с error_id.
        ini_set('session.gc_maxlifetime', (string)self::SESSION_LIFETIME);
        ini_set('session.cookie_lifetime', (string)self::SESSION_LIFETIME);
        session_name('mp_sid');
        session_start();
        self::$sessionStarted = true;
    }

    /**
     * True if the current request is an API call (vs an HTML page).
     * Used to decide between JSON 401 and a redirect to login.php.
     */
    private static function isApiRequest(): bool
    {
        $uri = $_SERVER['REQUEST_URI'] ?? '';
        if (strpos($uri, '/api/') !== false) return true;
        $accept = strtolower($_SERVER['HTTP_ACCEPT'] ?? '');
        if (strpos($accept, 'application/json') !== false && strpos($accept, 'text/html') === false) return true;
        if (isset($_SERVER['HTTP_X_REQUESTED_WITH'])
            && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') return true;
        return false;
    }

    /**
     * Verify credentials, enforce rate-limiting, start a session on success.
     * Returns:
     *   ['ok' => true,  'must_change' => bool]
     *   ['ok' => false, 'error' => string, 'retry_after' => ?int]
     */
    public static function attempt(string $username, string $password, bool $remember = false): array
    {
        self::startSession();
        $username = trim($username);
        $ip = client_ip();

        if ($username === '' || $password === '') {
            self::recordAttempt($username, $ip, false);
            return ['ok' => false, 'error' => 'Неверный логин или пароль.'];
        }

        // Rate-limit check (per username+IP).
        $lockRemaining = self::lockoutRemaining($username, $ip);
        if ($lockRemaining > 0) {
            return [
                'ok' => false,
                'error' => sprintf('Слишком много попыток входа. Повторите через %d мин.', (int)ceil($lockRemaining / 60)),
                'retry_after' => $lockRemaining,
            ];
        }

        try {
            $db = Database::conn();
            $stmt = $db->prepare("SELECT * FROM `users` WHERE `username` = ? LIMIT 1");
            $stmt->execute([$username]);
            $row = $stmt->fetch();
        } catch (Throwable $e) {
            Logger::error('auth', 'DB lookup failed', ['user' => $username, 'err' => $e->getMessage()]);
            return ['ok' => false, 'error' => 'Внутренняя ошибка сервера. Попробуйте позже.'];
        }

        // Use a constant-time path whether or not the user exists, so timing
        // cannot reveal which usernames are present.
        $dummyHash = '$2y$10$' . str_repeat('a', 53);
        $hash = $row['password_hash'] ?? $dummyHash;
        $verified = password_verify($password, $hash);

        if (!$row || !$verified) {
            self::recordAttempt($username, $ip, false);
            Logger::warning('auth', 'login failed', ['user' => $username, 'ip' => $ip]);
            return ['ok' => false, 'error' => 'Неверный логин или пароль.'];
        }

        // Success — record, regenerate session, bind user.
        self::recordAttempt($username, $ip, true);

        session_regenerate_id(true);
        $_SESSION['user_id']    = (int)$row['id'];
        $_SESSION['username']   = $row['username'];
        $_SESSION['role']       = $row['role'];
        $_SESSION['login_at']   = time();
        $_SESSION['must_change'] = !empty($row['must_change_pwd']);
        unset($_SESSION['is_guest']); // v7.97.5: реальный вход снимает guest-флаг

        try {
            $db->prepare("UPDATE `users` SET `last_login_at` = NOW() WHERE `id` = ?")
               ->execute([(int)$row['id']]);
        } catch (Throwable $e) {
            // P2-fix: логируем проглоченное исключение (раньше — пустой catch).
            Logger::error('auth', 'last_login_at update failed', ['err' => $e->getMessage()]);
        }

        Logger::info('auth', 'login ok', ['user' => $username, 'ip' => $ip]);

        // v7.97.12: «Запомнить устройство» — выдать long-lived split-token + cookie.
        // Для must_change_pwd не выдаём (пользователь всё равно меняет пароль).
        if ($remember && empty($row['must_change_pwd'])) {
            self::issueRememberToken((int)$row['id']);
        }

        self::$user = null; // force reload
        return [
            'ok' => true,
            'must_change' => !empty($row['must_change_pwd']),
        ];
    }

    /**
     * True if a valid session exists and the bound user still exists in the DB.
     */
    public static function check(): bool
    {
        self::startSession();
        if (empty($_SESSION['user_id'])) return false;
        if (self::$user !== null) return true;
        return self::loadUser() !== null;
    }

    /**
     * v7.97.5: Создать guest-сессию для неавторизованного запроса.
     * Player (index.php, tracks/stream/cover/playlists/...) доступен без пароля;
     * admin (requireAdmin) гостю запрещён (role='guest' !== 'admin').
     *
     * Гостю соответствует реальная строка users (role='guest') — миграция 010 —
     * чтобы FK user_id→users.id в play_history/favorites/playlists не нарушались
     * при записях гостя. Если строку удалили — пересоздаём. Войти как 'guest'
     * через login.php нельзя (пароль — неизвестный хеш).
     */
    public static function ensureGuestSession(): void
    {
        self::startSession();
        // Уже есть сессия (гость или реальный пользователь) — ничего не делаем.
        if (!empty($_SESSION['user_id'])) return;

        try {
            $db = Database::conn();
            $g = $db->prepare("SELECT `id` FROM `users` WHERE `role` = 'guest' ORDER BY `id` ASC LIMIT 1");
            $g->execute();
            $gid = (int)$g->fetchColumn();
            if ($gid <= 0) {
                // Миграция 010 не выполнена или гостя удалили — создаём на лету.
                $hash = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
                $ins = $db->prepare(
                    "INSERT IGNORE INTO `users` (`username`,`password_hash`,`role`,`must_change_pwd`)
                     VALUES (?, ?, 'guest', 0)"
                );
                $ins->execute([self::GUEST_USERNAME, $hash]);
                $gid = (int)$db->lastInsertId();
                if ($gid <= 0) {
                    $g->execute();
                    $gid = (int)$g->fetchColumn();
                }
            }
        } catch (Throwable $e) {
            Logger::error('auth', 'ensureGuestSession failed', ['err' => $e->getMessage()]);
            return; // не ломаем запрос — останется 401-режим
        }
        if ($gid <= 0) return;

        session_regenerate_id(true);
        $_SESSION['is_guest']    = true;
        $_SESSION['user_id']     = $gid;
        $_SESSION['username']    = 'Гость';
        $_SESSION['role']        = 'guest';
        $_SESSION['login_at']    = time();
        $_SESSION['must_change'] = false;
        self::$user = [
            'id'          => $gid,
            'username'    => 'Гость',
            'role'        => 'guest',
            'must_change' => false,
        ];
        Logger::info('auth', 'guest session created', ['ip' => client_ip(), 'guest_id' => $gid]);
    }

    private static function loadUser(): ?array
    {
        if (empty($_SESSION['user_id'])) return null;
        try {
            $db = Database::conn();
            $stmt = $db->prepare("SELECT `id`,`username`,`role`,`must_change_pwd` FROM `users` WHERE `id` = ? LIMIT 1");
            $stmt->execute([(int)$_SESSION['user_id']]);
            $row = $stmt->fetch();
        } catch (Throwable $e) {
            return null;
        }
        if (!$row) {
            // User was deleted while session was alive — destroy.
            self::logout();
            return null;
        }
        self::$user = [
            'id'          => (int)$row['id'],
            'username'    => $row['username'],
            'role'        => $row['role'],
            'must_change' => !empty($row['must_change_pwd']),
        ];
        $_SESSION['must_change'] = self::$user['must_change'];
        return self::$user;
    }

    public static function user(): ?array
    {
        if (!self::check()) return null;
        return self::$user;
    }

    public static function userId(): int
    {
        $u = self::user();
        return $u ? (int)$u['id'] : 0;
    }

    /**
     * Require a logged-in session. If $allowMustChange is false (default),
     * users flagged must_change_pwd are redirected/403'd to force the change
     * flow — except login.php itself which passes true.
     */
    public static function requireLogin(bool $allowMustChange = false): void
    {
        if (!self::check()) {
            // v7.97.12: сначала — remember-me cookie (если сессия истекла, но устройство
            // запомнено). Восстанавливаем реального пользователя, не падая в guest.
            if (self::tryRememberLogin() && self::check()) {
                // вошли по remember-токену — продолжаем
            } elseif (self::GUEST_ACCESS) {
                // v7.97.5: вместо редиректа на login — авто-guest-сессия (player без пароля).
                // admin-страницы используют requireAdmin() — гостю там 403.
                self::ensureGuestSession();
                // v7.97.9: ensureGuestSession может тихо не справиться (DB-сбой — ловит
                // Throwable и return), оставив $_SESSION без user_id и self::$user = null.
                // Раньше requireLogin тихо проваливался, и вызывающая страница (напр.
                // index.php: $user['id']) разыменовывала null → ErrorException → 500.
                // Теперь — корректный отказ (redirect на login / 401 JSON), а не null-deref.
                if (!self::check()) {
                    self::denyUnauthenticated();
                }
            } else {
                self::denyUnauthenticated();
            }
        }
        if (!$allowMustChange && !empty(self::$user['must_change'])) {
            self::denyMustChange();
        }
    }

    public static function requireAdmin(): void
    {
        self::requireLogin();
        if ((self::$user['role'] ?? '') !== 'admin') {
            if (self::isApiRequest()) {
                json_error('Требуются права администратора', 403);
            }
            http_response_code(403);
            die('Доступ запрещён: требуются права администратора.');
        }
    }

    public static function isAdmin(): bool
    {
        $u = self::user();
        return $u !== null && $u['role'] === 'admin';
    }

    public static function logout(): void
    {
        self::startSession();
        $u = self::$user;
        if ($u) Logger::info('auth', 'logout', ['user' => $u['username']]);
        self::clearRememberToken(); // v7.97.12: убрать remember-токен этого устройства

        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000,
                $p['path'], $p['domain'] ?? '', $p['secure'] ?? false, $p['httponly'] ?? false);
        }
        @session_destroy();
        self::$user = null;
        self::$sessionStarted = false;
    }

    // ====================================================================
    // v7.97.12 — Remember-me (persistent login, split-token).
    // Cookie mp_remember = selectorB64 '.' validatorB64, TTL 30 дней.
    // В БД — selector (plaintext) + sha256(validator). validator не хранится.
    // ====================================================================

    /** base64url-кодирование без padding (для selector/validator в cookie). */
    private static function b64uEncode(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    /** base64url-декодирование. */
    private static function b64uDecode(string $s): string
    {
        $pad = strlen($s) % 4;
        if ($pad) {
            $s .= str_repeat('=', 4 - $pad);
        }
        $bin = base64_decode(strtr($s, '-_', '+/'), true);
        return $bin === false ? '' : $bin;
    }

    /** Поставить remember-cookie с правильными параметрами (httponly/secure/Lax). */
    private static function setRememberCookie(string $value): void
    {
        setcookie(self::REMEMBER_COOKIE, $value, [
            'expires'  => time() + self::REMEMBER_LIFETIME,
            'path'     => '/',
            'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        $_COOKIE[self::REMEMBER_COOKIE] = $value; // виден в текущем запросе
    }

    /** Стереть remember-cookie (истёкшая дата). */
    private static function clearRememberCookie(): void
    {
        setcookie(self::REMEMBER_COOKIE, '', [
            'expires'  => time() - 3600,
            'path'     => '/',
            'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        unset($_COOKIE[self::REMEMBER_COOKIE]);
    }

    /**
     * Выдать remember-me token (split-token) и поставить long-lived cookie.
     * Вызывается из attempt() при успешном входе с галочкой «Запомнить устройство».
     *
     * selector (12 bytes → base64url, 16 символов) — хранится plaintext, для поиска
     * строки в БД. validator (32 bytes) — секрет; в БД только sha256(validator).
     * Cookie mp_remember = selectorB64 '.' validatorB64, TTL 30 дней.
     */
    public static function issueRememberToken(int $userId): void
    {
        if ($userId <= 0) {
            return;
        }
        try {
            $selectorB64  = self::b64uEncode(random_bytes(12));
            $validator    = random_bytes(32);
            $validatorB64 = self::b64uEncode($validator);
            $tokenHash    = hash('sha256', $validator);
            $expSec       = (int) self::REMEMBER_LIFETIME;
            $ua           = mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
            $db = Database::conn();
            $db->prepare(
                "INSERT INTO `auth_remember_tokens`
                    (`user_id`,`selector`,`token_hash`,`expires_at`,`user_agent`,`ip`)
                 VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL $expSec SECOND), ?, ?)"
            )->execute([$userId, $selectorB64, $tokenHash, $ua, client_ip()]);
        } catch (Throwable $e) {
            Logger::error('auth', 'issueRememberToken failed', ['err' => $e->getMessage()]);
            return; // не ломаем вход — просто без remember
        }
        self::setRememberCookie($selectorB64 . '.' . $validatorB64);
    }

    /**
     * Попытаться войти по remember-me cookie (если сессия истекла, но устройство
     * запомнено). Cookie mp_remember = selectorB64 '.' validatorB64. По selector —
     * строка в БД, сверяем sha256(validator) с token_hash (hash_equals), проверяем
     * expires_at. На успехе — session_regenerate_id + бинд user_id, обновляем
     * last_used_at. Возвращает true, если вход выполнен.
     *
     * Защита: validator в БД не хранится (только sha256) → утечка БД не даёт войти.
     * На неверном/просроченном токене — строка удаляется + cookie стирается
     * (защита от подбора/кражи). На успехе validator НЕ ротируется (упрощение:
     * украденный cookie валиден до 30 дней — приемлемо для муз. плеера; last_used_at
     * обновляется для аудита).
     */
    public static function tryRememberLogin(): bool
    {
        if (!empty($_SESSION['user_id'])) {
            return false; // уже в сессии — не нужно
        }
        $cookie = $_COOKIE[self::REMEMBER_COOKIE] ?? '';
        if ($cookie === '') {
            return false;
        }
        $parts = explode('.', $cookie, 2);
        if (count($parts) !== 2) {
            return false;
        }
        [$selectorB64, $validatorB64] = $parts;
        $validator = self::b64uDecode($validatorB64);
        if (strlen($validator) !== 32) {
            return false;
        }

        try {
            $db = Database::conn();
            $stmt = $db->prepare(
                "SELECT `id`,`user_id`,`token_hash`,`expires_at`
                 FROM `auth_remember_tokens`
                 WHERE `selector` = ? LIMIT 1"
            );
            $stmt->execute([$selectorB64]);
            $row = $stmt->fetch();
        } catch (Throwable $e) {
            Logger::error('auth', 'tryRememberLogin DB failed', ['err' => $e->getMessage()]);
            return false;
        }

        if (!$row) {
            return false; // selector не найден — cookie невалиден
        }

        $hashOk  = hash_equals($row['token_hash'], hash('sha256', $validator));
        $expired = strtotime((string) $row['expires_at']) < time();

        if (!$hashOk || $expired) {
            // Неверный validator или просрочен — удаляем строку + стираем cookie
            // (защита от подбора/кражи: после неудачи токен больше не работает).
            try {
                $db->prepare("DELETE FROM `auth_remember_tokens` WHERE `id` = ?")
                   ->execute([(int) $row['id']]);
            } catch (Throwable $e) {}
            self::clearRememberCookie();
            Logger::warning('auth', 'remember token invalid/expired', ['user_id' => $row['user_id']]);
            return false;
        }

        // Пользователь всё ещё существует?
        try {
            $u = $db->prepare("SELECT `id`,`username`,`role`,`must_change_pwd` FROM `users` WHERE `id` = ? LIMIT 1");
            $u->execute([(int) $row['user_id']]);
            $user = $u->fetch();
        } catch (Throwable $e) {
            return false;
        }
        if (!$user) {
            // Пользователь удалён (FK CASCADE уже почистил токены, но подстрахуемся).
            self::clearRememberCookie();
            return false;
        }

        // Успех — восстанавливаем сессию (regenerate_id — защита от фиксации).
        self::startSession();
        session_regenerate_id(true);
        $_SESSION['user_id']     = (int) $user['id'];
        $_SESSION['username']    = $user['username'];
        $_SESSION['role']        = $user['role'];
        $_SESSION['login_at']    = time();
        $_SESSION['must_change'] = !empty($user['must_change_pwd']);
        unset($_SESSION['is_guest']);
        self::$user = null; // перезагрузится через loadUser() при следующем check()

        try {
            $db->prepare("UPDATE `auth_remember_tokens` SET `last_used_at` = NOW() WHERE `id` = ?")
               ->execute([(int) $row['id']]);
        } catch (Throwable $e) {}

        Logger::info('auth', 'remember login ok', ['user' => $user['username'], 'ip' => client_ip()]);
        return true;
    }

    /**
     * Удалить remember-токен текущего устройства (по cookie) + стереть cookie.
     * Вызывается из logout(). Токены ДРУГИХ устройств не трогает — на них вход
     * сохраняется. Идемпотентна (нет cookie → no-op).
     */
    public static function clearRememberToken(): void
    {
        $cookie = $_COOKIE[self::REMEMBER_COOKIE] ?? '';
        if ($cookie !== '') {
            $parts = explode('.', $cookie, 2);
            if (count($parts) === 2) {
                try {
                    Database::conn()
                        ->prepare("DELETE FROM `auth_remember_tokens` WHERE `selector` = ?")
                        ->execute([$parts[0]]);
                } catch (Throwable $e) {
                    Logger::error('auth', 'clearRememberToken DB failed', ['err' => $e->getMessage()]);
                }
            }
        }
        self::clearRememberCookie();
    }

    /**
     * Удалить ВСЕ remember-токены пользователя (на всех устройствах). Возвращает
     * количество удалённых строк. Утилита для будущей админки «выйти везде».
     */
    public static function clearAllRememberTokens(int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }
        try {
            $stmt = Database::conn()
                ->prepare("DELETE FROM `auth_remember_tokens` WHERE `user_id` = ?");
            $stmt->execute([$userId]);
            return (int) $stmt->rowCount();
        } catch (Throwable $e) {
            Logger::error('auth', 'clearAllRememberTokens failed', ['err' => $e->getMessage()]);
            return 0;
        }
    }

    /**
     * Change the password of the currently authenticated user.
     * Hashes with bcrypt, clears must_change_pwd, refreshes the session flag.
     */
    public static function changePassword(string $newPassword): bool
    {
        self::startSession();
        if (empty($_SESSION['user_id'])) return false;
        if (strlen($newPassword) < 8) return false;

        try {
            $db = Database::conn();
            $hash = password_hash($newPassword, PASSWORD_DEFAULT);
            $db->prepare("UPDATE `users` SET `password_hash` = ?, `must_change_pwd` = 0 WHERE `id` = ?")
               ->execute([$hash, (int)$_SESSION['user_id']]);
            $_SESSION['must_change'] = false;
            self::$user['must_change'] = false;
            Logger::info('auth', 'password changed', ['user' => $_SESSION['username'] ?? '']);
            return true;
        } catch (Throwable $e) {
            Logger::error('auth', 'password change failed', ['err' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Создать нового пользователя (вызывается администратором из админки).
     * Валидирует имя входа и пароль, хеширует bcrypt'ем, проверяет уникальность.
     * $mustChange=true заставит пользователя сменить пароль при первом входе
     * (флаг must_change_pwd), как у стартового admin-аккаунта.
     *
     * Возвращает ['ok'=>bool, 'error'=>string?, 'id'=>int?].
     */
    public static function createUser(string $username, string $password, string $role, bool $mustChange): array
    {
        $username = trim($username);
        if (strlen($username) < 3 || strlen($username) > 64) {
            return ['ok' => false, 'error' => 'Имя входа должно быть от 3 до 64 символов.'];
        }
        if (!preg_match('/^[A-Za-z0-9_\\-@.]+$/u', $username)) {
            return ['ok' => false, 'error' => 'Имя входа может содержать только латиницу, цифры и символы _ - @ .'];
        }
        if (strlen($password) < 8) {
            return ['ok' => false, 'error' => 'Пароль должен быть не короче 8 символов.'];
        }
        $role = ($role === 'admin') ? 'admin' : 'user';

        try {
            $db = Database::conn();
            $dup = $db->prepare("SELECT 1 FROM `users` WHERE `username` = ? LIMIT 1");
            $dup->execute([$username]);
            if ($dup->fetchColumn()) {
                return ['ok' => false, 'error' => 'Такое имя входа уже занято.'];
            }
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $stmt = $db->prepare(
                "INSERT INTO `users` (`username`,`password_hash`,`role`,`must_change_pwd`)
                 VALUES (?, ?, ?, ?)"
            );
            $stmt->execute([$username, $hash, $role, $mustChange ? 1 : 0]);
            $id = (int)$db->lastInsertId();
            Logger::info('auth', 'user created', [
                'by'   => $_SESSION['username'] ?? '',
                'user' => $username,
                'role' => $role,
            ]);
            return ['ok' => true, 'id' => $id, 'username' => $username];
        } catch (Throwable $e) {
            Logger::error('auth', 'user create failed', ['err' => $e->getMessage()]);
            return ['ok' => false, 'error' => 'Не удалось создать пользователя.'];
        }
    }

    /**
     * Переименовать учётную запись (любую, включая администратора).
     * Проверяет уникальность нового имени; если переименовывается сам
     * текущий пользователь — обновляет $_SESSION['username'], чтобы
     * отображаемое в шапке имя и логи сразу стали актуальными.
     *
     * Возвращает ['ok'=>bool, 'error'=>string?, 'username'=>string?].
     */
    public static function renameUser(int $userId, string $newName): array
    {
        $newName = trim($newName);
        if (strlen($newName) < 3 || strlen($newName) > 64) {
            return ['ok' => false, 'error' => 'Имя входа должно быть от 3 до 64 символов.'];
        }
        if (!preg_match('/^[A-Za-z0-9_\\-@.]+$/u', $newName)) {
            return ['ok' => false, 'error' => 'Имя входа может содержать только латиницу, цифры и символы _ - @ .'];
        }
        if ($userId <= 0) {
            return ['ok' => false, 'error' => 'Не указан пользователь.'];
        }

        try {
            $db = Database::conn();
            $cur = $db->prepare("SELECT `username` FROM `users` WHERE `id` = ? LIMIT 1");
            $cur->execute([$userId]);
            $row = $cur->fetch();
            if (!$row) {
                return ['ok' => false, 'error' => 'Пользователь не найден.'];
            }
            // No-op rename (тот же логин, без учёта регистра) — считаем успехом.
            if (mb_strtolower($row['username']) === mb_strtolower($newName)) {
                return ['ok' => true, 'username' => $row['username'], 'noop' => true];
            }
            $dup = $db->prepare("SELECT 1 FROM `users` WHERE `username` = ? AND `id` <> ? LIMIT 1");
            $dup->execute([$newName, $userId]);
            if ($dup->fetchColumn()) {
                return ['ok' => false, 'error' => 'Такое имя входа уже занято.'];
            }
            $db->prepare("UPDATE `users` SET `username` = ? WHERE `id` = ?")
               ->execute([$newName, $userId]);

            // Если переименовали себя — обновляем сессию и кэш, чтобы шапка/логи
            // сразу показывали новое имя без повторного входа.
            if ((int)($_SESSION['user_id'] ?? 0) === $userId) {
                $_SESSION['username'] = $newName;
                if (self::$user !== null) {
                    self::$user['username'] = $newName;
                }
            }
            Logger::info('auth', 'user renamed', [
                'id'   => $userId,
                'from' => $row['username'],
                'to'   => $newName,
                'by'   => $_SESSION['username'] ?? '',
            ]);
            return ['ok' => true, 'username' => $newName];
        } catch (Throwable $e) {
            Logger::error('auth', 'rename failed', ['err' => $e->getMessage()]);
            return ['ok' => false, 'error' => 'Не удалось переименовать пользователя.'];
        }
    }

    /**
     * Задать пароль произвольной учётной записи (вызывается администратором
     * из модального окна редактирования пользователя). Хеширует bcrypt'ем.
     * $forceChange=true поставит must_change_pwd=1 — пользователь будет должен
     * сменить пароль при следующем входе (как при создании стартового admin).
     *
     * Возвращает ['ok'=>bool, 'error'=>string?].
     */
    public static function setUserPassword(int $userId, string $newPassword, bool $forceChange = false): array
    {
        if ($userId <= 0) {
            return ['ok' => false, 'error' => 'Не указан пользователь.'];
        }
        if (strlen($newPassword) < 8) {
            return ['ok' => false, 'error' => 'Пароль должен быть не короче 8 символов.'];
        }
        try {
            $db = Database::conn();
            $cur = $db->prepare("SELECT 1 FROM `users` WHERE `id` = ? LIMIT 1");
            $cur->execute([$userId]);
            if (!$cur->fetch()) {
                return ['ok' => false, 'error' => 'Пользователь не найден.'];
            }
            $hash = password_hash($newPassword, PASSWORD_DEFAULT);
            // forceChange=false очищает must_change_pwd (админ задал известный пароль);
            // forceChange=true — пользователь сменит пароль при следующем входе.
            $db->prepare("UPDATE `users` SET `password_hash` = ?, `must_change_pwd` = ? WHERE `id` = ?")
               ->execute([$hash, $forceChange ? 1 : 0, $userId]);
            Logger::info('auth', 'user password set by admin', [
                'id'           => $userId,
                'by'           => $_SESSION['username'] ?? '',
                'force_change' => $forceChange,
            ]);
            return ['ok' => true];
        } catch (Throwable $e) {
            Logger::error('auth', 'set password failed', ['err' => $e->getMessage()]);
            return ['ok' => false, 'error' => 'Не удалось сохранить пароль.'];
        }
    }

    /**
     * Удалить пользователя. Запрещает удаление себя и последнего администратора
     * (чтобы не остаться без единого admin-аккаунта). Связанные плейлисты и
     * история удаляются каскадно (ON DELETE CASCADE в схеме).
     *
     * Возвращает ['ok'=>bool, 'error'=>string?].
     */
    public static function deleteUser(int $userId): array
    {
        $me = (int)($_SESSION['user_id'] ?? 0);
        if ($userId <= 0) {
            return ['ok' => false, 'error' => 'Не указан пользователь.'];
        }
        if ($userId === $me) {
            return ['ok' => false, 'error' => 'Нельзя удалить самого себя.'];
        }

        try {
            $db = Database::conn();
            // P1-fix TOCTOU: транзакция + FOR UPDATE сериализуют concurrent admin-deletes.
            // Иначе два админа могут одновременно удалить последних двух → 0 admins.
            $db->beginTransaction();
            $cur = $db->prepare("SELECT `role`,`username` FROM `users` WHERE `id` = ? FOR UPDATE");
            $cur->execute([$userId]);
            $row = $cur->fetch();
            if (!$row) {
                $db->rollBack();
                return ['ok' => false, 'error' => 'Пользователь не найден.'];
            }
            if ($row['role'] === 'guest') {
                $db->rollBack();
                return ['ok' => false, 'error' => 'Нельзя удалить системную гостевую учётную запись.'];
            }
            if ($row['role'] === 'admin') {
                // FOR UPDATE blocks all admin rows → second concurrent delete waits commit of first.
                $cnt = (int)$db->query("SELECT COUNT(*) FROM `users` WHERE `role` = 'admin' FOR UPDATE")->fetchColumn();
                if ($cnt <= 1) {
                    $db->rollBack();
                    return ['ok' => false, 'error' => 'Нельзя удалить последнего администратора.'];
                }
            }
            $db->prepare("DELETE FROM `users` WHERE `id` = ?")->execute([$userId]);
            $db->commit();
            Logger::info('auth', 'user deleted', [
                'id'   => $userId,
                'user' => $row['username'],
                'by'   => $_SESSION['username'] ?? '',
            ]);
            return ['ok' => true];
        } catch (Throwable $e) {
            if (isset($db) && $db->inTransaction()) {
                try { $db->rollBack(); } catch (Throwable $_) {}
            }
            Logger::error('auth', 'delete failed', ['err' => $e->getMessage()]);
            return ['ok' => false, 'error' => 'Не удалось удалить пользователя.'];
        }
    }

    // ---------------- Rate limiting ----------------

    private static function recordAttempt(string $username, string $ip, bool $success): void
    {
        try {
            $db = Database::conn();
            $db->prepare(
                "INSERT INTO `login_attempts` (`username`,`ip`,`success`) VALUES (?, ?, ?)"
            )->execute([$username, $ip, $success ? 1 : 0]);
        } catch (Throwable $e) {
            // P2-fix: логируем проглоченное исключение для наблюдаемости (раньше — пустой catch).
            Logger::error('auth', 'recordAttempt failed', ['err' => $e->getMessage()]);
        }
    }

    /**
     * Seconds remaining until the lockout window for this (username, ip) expires.
     * Returns 0 if not locked.
     */
    private static function lockoutRemaining(string $username, string $ip): int
    {
        try {
            $db = Database::conn();
            // P2-fix: класс-константы → плейсхолдеры (дисциплина prepared-запросов;
            // сегодня это int, но интерполяция ломает конвенцию). INTERVAL ? SECOND и
            // LIMIT ... OFFSET ? поддерживаются MySQL PDO с EMULATE_PREPARES=false.
            $stmt = $db->prepare(
                "SELECT COUNT(*) FROM `login_attempts`
                  WHERE `username` = ? AND `ip` = ? AND `success` = 0
                    AND `created_at` >= (NOW() - INTERVAL ? SECOND)"
            );
            $stmt->execute([$username, $ip, self::RATE_LIMIT_WINDOW]);
            $fails = (int)$stmt->fetchColumn();
            if ($fails < self::RATE_LIMIT_MAX) return 0;

            // Timestamp неудачи, перевалившей за порог — lockout истекает через RATE_LIMIT_LOCKOUT сек.
            $stmt = $db->prepare(
                "SELECT `created_at` FROM `login_attempts`
                  WHERE `username` = ? AND `ip` = ? AND `success` = 0
                    AND `created_at` >= (NOW() - INTERVAL ? SECOND)
                  ORDER BY `created_at` DESC
                  LIMIT 1 OFFSET ?"
            );
            $stmt->execute([$username, $ip, self::RATE_LIMIT_WINDOW, self::RATE_LIMIT_MAX - 1]);
            $ts = $stmt->fetchColumn();
            if (!$ts) return 0;
            $expires = strtotime($ts) + self::RATE_LIMIT_LOCKOUT;
            $remaining = $expires - time();
            return $remaining > 0 ? $remaining : 0;
        } catch (Throwable $e) {
            // P2-fix: логируем для наблюдаемости, но остаёмся fail-open (DoS-by-lockout хуже).
            Logger::error('auth', 'lockoutRemaining failed (fail-open)', ['err' => $e->getMessage()]);
            return 0;
        }
    }

    private static function denyUnauthenticated(): void
    {
        if (self::isApiRequest()) {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code(401);
            echo json_encode([
                'success' => false,
                'error'   => 'Требуется вход в систему.',
                'code'    => 401,
                'login_url' => 'login.php',
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
        // HTML page — redirect to login, remember where to come back.
        $here = $_SERVER['REQUEST_URI'] ?? '/';
        header('Location: login.php?redirect=' . rawurlencode($here));
        exit;
    }

    private static function denyMustChange(): void
    {
        if (self::isApiRequest()) {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'error'   => 'Требуется смена пароля перед продолжением.',
                'code'    => 403,
                'must_change' => true,
                'change_url' => 'login.php?action=change',
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
        header('Location: login.php?action=change');
        exit;
    }
}
