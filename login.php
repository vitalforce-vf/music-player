<?php
/**
 * Вход + принудительная смена пароля (P0-2 / P1-6).
 *
 * Два режима через ?action=login (по умолчанию) или ?action=change:
 *   - login:  проверить учётные данные, стартовать сессию, редирект обратно к ?redirect или index.php
 *   - change: принудительная смена пароля для пользователей с must_change_pwd
 *
 * Auth::attempt() реализует bcrypt + rate-limiting через login_attempts.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

Auth::startSession();

$action = $_GET['action'] ?? '';
$redirect = $_GET['redirect'] ?? '';

/**
 * Безопасный target редиректа: только same-origin абсолютные пути.
 * Отсекает protocol-relative (//evil.com) и любые scheme/host — защита от open redirect.
 */
function safe_redirect_target(string $redirect): string {
    if ($redirect === '' || !str_starts_with($redirect, '/')) {
        return 'index.php';
    }
    if (str_starts_with($redirect, '//')) {
        return 'index.php';  // protocol-relative → внешний хост
    }
    // на всякий случай: scheme или host не допускаются
    if (parse_url($redirect, PHP_URL_SCHEME) !== null || parse_url($redirect, PHP_URL_HOST) !== null) {
        return 'index.php';
    }
    return $redirect;
}

// v7.97.12: если устройство запомнено (remember-me cookie) — войти без формы
// и редиректнуть на index.php (не показываем форму входа запомненному юзеру).
if (!Auth::check()) {
    Auth::tryRememberLogin();
}

// Already logged in? (v7.97.5: гостя не редиректим — пусть войдёт админом)
if (Auth::check() && empty($_SESSION['is_guest'])) {
    // If forced change is pending AND we're not on the change form, force it.
    if (!empty($_SESSION['must_change']) && $action !== 'change') {
        header('Location: login.php?action=change');
        exit;
    }
    // If logged in and no pending change, go home.
    if (empty($_SESSION['must_change']) && $action !== 'change') {
        $target = safe_redirect_target($redirect);
        header('Location: ' . $target);
        exit;
    }
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Csrf::verify()) {
        $error = 'Неверный CSRF-токен. Обновите страницу.';
    } elseif ($action === 'change') {
        // Change-password requires a valid session (must_change user).
        Auth::requireLogin(allowMustChange: true);

        $new  = (string)($_POST['new_password'] ?? '');
        $new2 = (string)($_POST['new_password2'] ?? '');
        if (strlen($new) < 8) {
            $error = 'Пароль должен быть не менее 8 символов.';
        } elseif ($new !== $new2) {
            $error = 'Пароли не совпадают.';
        } else {
            if (Auth::changePassword($new)) {
                $target = safe_redirect_target($redirect);
                header('Location: ' . $target);
                exit;
            }
            $error = 'Не удалось изменить пароль. Попробуйте снова.';
        }
    } else {
        $u = trim((string)($_POST['username'] ?? ''));
        $p = (string)($_POST['password'] ?? '');
        $remember = !empty($_POST['remember']);
        $r = Auth::attempt($u, $p, $remember);
        if ($r['ok']) {
            if (!empty($r['must_change'])) {
                header('Location: login.php?action=change' . ($redirect !== '' ? '&redirect=' . rawurlencode($redirect) : ''));
            } else {
                $target = safe_redirect_target($redirect);
                header('Location: ' . $target);
            }
            exit;
        }
        $error = $r['error'] ?? 'Ошибка входа.';
    }
}

// Тема по умолчанию из настроек (как в index.php). Без data-theme на <html>
// CSS падает на :root = dark. migration 008 выставляет default_theme='orange'.
// ВАЖНО: $db НЕ экспортируется bootstrap.php — index.php получает его через
// Database::conn() явно. Здесь так же: если БД недоступна, рендерим в orange
// (логин всё равно не сработает — Auth::attempt упадёт), но не падаем в 500.
try {
    $db = Database::conn();
    $defaultTheme = setting_get($db, 'default_theme', 'orange');
} catch (Throwable $e) {
    $defaultTheme = 'orange';
}
?><!DOCTYPE html>
<html lang="ru" data-theme="<?= htmlspecialchars($defaultTheme) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Вход — Music Player</title>
<link rel="stylesheet" href="assets/css/style.css">
<link rel="icon" href="assets/favicon/favicon.ico" sizes="any">
<link rel="icon" href="assets/favicon/favicon.svg" type="image/svg+xml">
<link rel="apple-touch-icon" href="assets/favicon/apple-touch-icon.png">
<link rel="manifest" href="assets/favicon/site.webmanifest">
<style>
/* Центрированная карточка входа. Изолирована от общих стилей index.php/admin.php,
   использует тему (data-theme на <html>) через CSS-переменные — корректно
   выглядит в dark/light/orange. Крупные поля (height:52px, font:16px — без
   авто-zoom на iOS), читаемый шрифт, акцентная подсветка. */
body.login-page {
    margin: 0;
    min-height: 100vh;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 24px;
    box-sizing: border-box;
    background-color: var(--bg-primary);
    background-image: radial-gradient(820px circle at 50% -8%,
        color-mix(in srgb, var(--accent) 20%, transparent), transparent 58%);
    font-family: system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
    color: var(--text-primary);
    -webkit-font-smoothing: antialiased;
}
.login-card {
    width: 100%;
    max-width: 420px;
    box-sizing: border-box;
    background: var(--bg-secondary);
    border: 1px solid var(--border-color);
    border-radius: 16px;
    padding: clamp(28px, 6vw, 44px);
    box-shadow: 0 24px 70px rgba(0, 0, 0, .45);
}
.login-brand {
    width: 72px;
    height: 72px;
    margin: 0 auto 18px;
    border-radius: 50%;
    display: grid;
    place-items: center;
    font-size: 34px;
    line-height: 1;
    background: linear-gradient(135deg, var(--accent), var(--accent-hover));
    box-shadow: 0 10px 28px color-mix(in srgb, var(--accent) 38%, transparent);
}
.login-card h1 {
    margin: 0 0 4px;
    text-align: center;
    font-size: clamp(20px, 5vw, 24px);
    font-weight: 700;
    letter-spacing: .2px;
}
.login-subtitle {
    margin: 0 0 28px;
    text-align: center;
    color: var(--text-secondary);
    font-size: 15px;
}
.login-card .alert {
    margin: 0 0 20px;
    padding: 12px 14px;
    border-radius: 10px;
    font-size: 14px;
    line-height: 1.4;
}
.login-card .alert-error {
    background: color-mix(in srgb, #ef4444 16%, var(--bg-primary));
    border: 1px solid color-mix(in srgb, #ef4444 42%, transparent);
    color: #ffb4b4;
}
.login-card form {
    display: grid;
    gap: 18px;
    margin: 0;
}
.login-field { display: block; }
.login-field > span {
    display: block;
    font-size: 14px;
    font-weight: 600;
    color: var(--text-secondary);
    margin-bottom: 8px;
}
.login-card input[type="text"],
.login-card input[type="password"] {
    width: 100%;
    box-sizing: border-box;
    height: 52px;
    padding: 0 16px;
    font-size: 16px; /* >=16px — предотвращает авто-zoom при фокусе на iOS */
    font-family: inherit;
    color: var(--text-primary);
    background: var(--bg-primary);
    border: 1px solid var(--border-color);
    border-radius: 10px;
    transition: border-color .15s, box-shadow .15s;
}
.login-card input[type="text"]:focus,
.login-card input[type="password"]:focus {
    outline: none;
    border-color: var(--accent);
    box-shadow: 0 0 0 3px color-mix(in srgb, var(--accent) 26%, transparent);
}
.login-card .muted {
    margin: 0;
    text-align: center;
    color: var(--text-muted);
    font-size: 14px;
}
.login-remember {
    display: flex;
    align-items: center;
    gap: 10px;
    cursor: pointer;
    user-select: none;
    color: var(--text-secondary);
    font-size: 14px;
}
.login-remember input[type="checkbox"] {
    width: 18px;
    height: 18px;
    flex: 0 0 auto;
    accent-color: var(--accent);
    cursor: pointer;
}
.login-remember span { line-height: 1.3; }
.login-submit {
    width: 100%;
    height: 52px;
    margin-top: 4px;
    border: none;
    border-radius: 10px;
    font-size: 17px;
    font-weight: 600;
    font-family: inherit;
    color: #fff;
    cursor: pointer;
    background: linear-gradient(180deg, var(--accent), var(--accent-hover));
    box-shadow: 0 8px 22px color-mix(in srgb, var(--accent) 32%, transparent);
    transition: transform .12s ease, filter .12s ease;
}
.login-submit:hover { transform: translateY(-1px); filter: brightness(1.06); }
.login-submit:active { transform: translateY(0); filter: brightness(.98); }
@media (max-width: 480px) {
    body.login-page { padding: 16px; }
    .login-card { border-radius: 14px; }
}
</style>
</head>
<body class="login-page">
<div class="login-card">
    <div class="login-brand" aria-hidden="true">🎵</div>
    <h1>Music Player</h1>
    <?php if ($action === 'change'): ?>
        <p class="login-subtitle">Смена пароля · минимум 8 символов</p>
    <?php else: ?>
        <p class="login-subtitle">Войдите в свою медиатеку</p>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="alert alert-error" role="alert"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <?php if ($action === 'change'): ?>
        <form method="post" action="login.php?action=change<?= $redirect !== '' ? '&redirect=' . rawurlencode($redirect) : '' ?>">
            <?= Csrf::field() ?>
            <label class="login-field"><span>Новый пароль</span>
                <input type="password" name="new_password" required minlength="8" autocomplete="new-password" autofocus>
            </label>
            <label class="login-field"><span>Повтор пароля</span>
                <input type="password" name="new_password2" required minlength="8" autocomplete="new-password">
            </label>
            <button type="submit" class="login-submit">Сменить пароль</button>
        </form>
    <?php else: ?>
        <form method="post" action="login.php<?= $redirect !== '' ? '?redirect=' . rawurlencode($redirect) : '' ?>">
            <?= Csrf::field() ?>
            <label class="login-field"><span>Логин</span>
                <input type="text" name="username" required autocomplete="username" autofocus>
            </label>
            <label class="login-field"><span>Пароль</span>
                <input type="password" name="password" required autocomplete="current-password">
            </label>
            <label class="login-remember">
                <input type="checkbox" name="remember" value="1">
                <span>Запомнить для этого устройства</span>
            </label>
            <button type="submit" class="login-submit">Войти</button>
        </form>
    <?php endif; ?>
</div>
</body>
</html>
