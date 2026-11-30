<?php
/**
 * install.php — One-shot installer with an explicit «Установить» button.
 *
 * Flow:
 *   GET  — runs prerequisite checks (env, PHP-extensions, FFmpeg/FFprobe,
 *          writable dirs, config, DB connection, applies DB migrations via
 *          Migrator to verify the schema). Renders the check report and an
 *          «Установить» button that is ENABLED only when every check is OK.
 *          Does NOT create the admin account or the install lock.
 *   POST — (button clicked) re-runs the checks; if all OK, creates the admin
 *          account (random one-time password, must_change_pwd=1), seeds the
 *          default theme (orange), and writes data/install.lock. Renders the
 *          result with the admin credentials.
 *
 * The installer refuses to run if data/install.lock already exists.
 * After a successful install, delete this file (or protect it).
 *
 * Note: the `sockets` extension is NOT checked here — it is optional and only
 * needed for remote-MPD (api/remote.php). The admin can install it later.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/logger.php';
require_once __DIR__ . '/includes/migrations.php';

$lockFile = __DIR__ . '/data/install.lock';
if (is_file($lockFile)) {
    http_response_code(403);
    die('Установщик уже запущен. Удалите data/install.lock или install.php вручную.');
}

/**
 * Run all prerequisite checks. Idempotent — safe to call on both GET and POST.
 * Applies pending DB migrations (Migrator::migrate is idempotent) so the
 * «Схема БД применена» line reflects the real schema state.
 *
 * @return array{checks:list<array{name:string,ok:bool,detail:string}>, ok:bool, db:?PDO, schemaApplied:bool, dbError:string}
 */
function run_checks(): array
{
    $checks = [];
    $ok = true;

    $rec = static function (string $name, bool $cond, string $detail = '') use (&$checks, &$ok): void {
        $checks[] = ['name' => $name, 'ok' => $cond, 'detail' => $detail];
        if (!$cond) {
            $ok = false;
        }
    };

    // ---- environment ----
    $rec('PHP 8.0+', PHP_VERSION_ID >= 80000, 'PHP ' . PHP_VERSION);
    $rec('pdo_mysql', extension_loaded('pdo_mysql'));
    $rec('mbstring',  extension_loaded('mbstring'));
    $rec('fileinfo',  extension_loaded('fileinfo'));
    $rec('openssl',   extension_loaded('openssl'));
    // sockets — НЕ проверяем (опционально, только для remote-MPD).

    // ffmpeg / ffprobe
    $rec('FFmpeg в PATH',  shell_exec('command -v ffmpeg')  !== null);
    $rec('FFprobe в PATH', shell_exec('command -v ffprobe') !== null);

    // writable dirs + config
    $rec('data/ writable',           is_writable(__DIR__ . '/data'));
    $rec('uploads/covers/ writable', is_writable(__DIR__ . '/uploads/covers'));
    $rec('config/database.php exists', is_file(__DIR__ . '/config/database.php'));

    // DB connection
    $db = null;
    $dbError = '';
    try {
        $db = Database::conn();
        $rec('Соединение с БД', true);
    } catch (Throwable $e) {
        $rec('Соединение с БД', false, $e->getMessage());
        $dbError = $e->getMessage();
    }

    // migrations (idempotent — applies pending, reports count)
    $schemaApplied = false;
    if ($db) {
        try {
            $result = Migrator::migrate($db);
            $schemaApplied = ($result['total'] > 0 && empty($result['errors']));
            if ($schemaApplied) {
                $rec('Схема БД применена', true,
                    sprintf('применено миграций: %d (всего доступно: %d)',
                        count($result['applied']), $result['total']));
            } else {
                $rec('Схема БД применена', false,
                    'ошибки миграций: ' . implode(' | ', array_slice($result['errors'], 0, 3)));
            }
        } catch (Throwable $e) {
            $rec('Схема БД применена', false, $e->getMessage());
        }
    }

    // critical tables (belt-and-suspenders after migrations)
    if ($db && $schemaApplied) {
        $critical = ['users', 'sources', 'tracks', 'playlists', 'scan_status', 'settings', 'lyrics', 'schema_versions'];
        $missing = [];
        foreach ($critical as $tbl) {
            try {
                $db->query("SELECT 1 FROM `$tbl` LIMIT 1");
            } catch (Throwable $e) {
                $missing[] = $tbl;
            }
        }
        if ($missing) {
            $schemaApplied = false;
            foreach ($checks as &$c) {
                if ($c['name'] === 'Схема БД применена') {
                    $c['ok'] = false;
                    $c['detail'] = 'Отсутствуют таблицы: ' . implode(', ', $missing);
                    break;
                }
            }
            unset($c);
            $ok = false;
        }
    }

    return ['checks' => $checks, 'ok' => $ok, 'db' => $db, 'schemaApplied' => $schemaApplied, 'dbError' => $dbError];
}

// ---- route GET / POST ----
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['install']);

$state = run_checks();
$checks        = $state['checks'];
$allOk         = $state['ok'];
$db            = $state['db'];
$schemaApplied = $state['schemaApplied'];
$dbError       = $state['dbError'];

// POST = perform install
$installed = false;
$generatedPassword = null;
$installError = '';

if ($isPost) {
    if ($allOk && $db && $schemaApplied) {
        // create admin (if none)
        $cnt = (int) $db->query("SELECT COUNT(*) FROM `users` WHERE `role` = 'admin'")->fetchColumn();
        if ($cnt === 0) {
            $generatedPassword = random_password(16);
            $hash = password_hash($generatedPassword, PASSWORD_DEFAULT);
            $db->prepare(
                "INSERT INTO `users` (`username`,`password_hash`,`role`,`must_change_pwd`)
                 VALUES ('admin', ?, 'admin', 1)"
            )->execute([$hash]);
        }
        // else: admin already exists — skip creation, still finalize (lock)

        // seed default theme = orange (всегда — это дефолт по запросу пользователя;
        // setting_set делает INSERT ... ON DUPLICATE KEY UPDATE, так что существующее
        // значение 'dark' из старого baseline-сидера перезаписывается на 'orange')
        setting_set($db, 'default_theme', 'orange');

        // create install lock
        @file_put_contents($lockFile, json_encode([
            'installed_at' => date('c'),
            'php'          => PHP_VERSION,
            'ip'           => client_ip(),
        ], JSON_PRETTY_PRINT));
        @chmod($lockFile, 0640);

        $installed = true;

        // Self-delete: инсталлятор больше не нужен после успешной установки.
        // Файл уже загружен в память — ответ с паролем всё равно уйдёт пользователю.
        // Если unlink не удался (права FS), защиту продолжает выполнять install.lock (403 на re-run).
        $selfDeleted = @unlink(__FILE__);
        if (!$selfDeleted) {
            error_log('install.php: не удалось self-delete (права FS?). Удалите файл вручную.');
        }
    } else {
        $installError = 'Установка невозможна: есть непройденные проверки. Исправьте ошибки выше.';
    }
}

?><!DOCTYPE html>
<html lang="ru" data-theme="orange">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Установка — Music Player v4</title>
<link rel="icon" href="assets/favicon/favicon.ico" sizes="any">
<link rel="icon" href="assets/favicon/favicon.svg" type="image/svg+xml">
<link rel="apple-touch-icon" href="assets/favicon/apple-touch-icon.png">
<link rel="manifest" href="assets/favicon/site.webmanifest">
<style>
*{box-sizing:border-box}
body{font-family:-apple-system,Segoe UI,Roboto,sans-serif;background:#1a1a1a;color:#e6e6e6;margin:0;padding:40px 16px;line-height:1.5}
.wrap{max-width:720px;margin:0 auto;background:#242424;padding:28px 24px;border-radius:10px;box-shadow:0 4px 20px rgba(0,0,0,.4)}
h1{margin-top:0;color:#f60;font-size:24px}
h2{font-size:16px;color:#bbb;margin:24px 0 10px}
.checks{list-style:none;padding:0;margin:0}
.checks li{padding:10px 14px;border-radius:6px;margin:4px 0;display:flex;align-items:center;justify-content:space-between;background:#1d1d1d;gap:12px}
.checks li .name{flex:1;min-width:0}
.checks li em{color:#999;font-style:normal;font-size:13px}
.badge{font-weight:700;flex-shrink:0}
.ok{color:#4ade80}.fail{color:#f87171}
.pwd-box{background:#1d1d1d;border:1px solid #f60;padding:20px;border-radius:8px;margin-top:20px}
.pwd{font-family:monospace;font-size:18px;color:#f60;background:#000;padding:10px;border-radius:4px;word-break:break-all;margin:10px 0}
.warn{background:#3b1d1d;border:1px solid #f87171;padding:14px;border-radius:6px;margin-top:20px}
.summary{margin:18px 0 4px;padding:12px 14px;border-radius:6px;font-weight:600;font-size:14px}
.summary-ok{background:#14361f;color:#4ade80;border:1px solid #2d6a4f}
.summary-fail{background:#3b1d1d;color:#f87171;border:1px solid #7f1d1d}
form{margin:0}
.btn-install{display:block;width:100%;padding:15px;margin-top:14px;border:none;border-radius:8px;font-size:16px;font-weight:600;cursor:pointer;background:#f60;color:#fff;transition:background .15s,transform .05s;font-family:inherit}
.btn-install:hover:not(:disabled){background:#ff7a1a}
.btn-install:active:not(:disabled){transform:translateY(1px)}
.btn-install:disabled{background:#3a3a3a;color:#777;cursor:not-allowed}
.install-hint{margin-top:10px;font-size:13px;color:#888;text-align:center}
.btn-link{display:inline-block;padding:11px 22px;background:#f60;color:#fff;text-decoration:none;border-radius:6px;margin-top:18px;font-weight:600}
.btn-link:hover{background:#ff7a1a}
@media(max-width:480px){
  body{padding:16px 8px}
  .wrap{padding:20px 16px}
  .checks li{flex-direction:column;align-items:flex-start;gap:4px}
}
</style>
</head>
<body>
<div class="wrap">
<h1>🎵 Music Player v4 — Установка</h1>

<?php if ($installed): ?>
    <?php if ($generatedPassword !== null): ?>
    <div class="pwd-box">
        <h2 style="margin-top:0;color:#f60">Учётная запись администратора создана</h2>
        <p>Логин: <code>admin</code></p>
        <p>Пароль (показывается один раз):</p>
        <div class="pwd"><?= htmlspecialchars($generatedPassword) ?></div>
        <p>При первом входе будет затребована смена пароля.</p>
    </div>
    <?php else: ?>
    <div class="pwd-box">
        <p>Администратор уже существует в БД. Пароль не создан повторно.</p>
    </div>
    <?php endif; ?>

    <div class="warn">
        ⚠️ <strong>Важно:</strong> инсталлятор попытался самоудалиться<?php if (!$selfDeleted): ?>, но это не удалось (права FS) — удалите файл <code>install.php</code> вручную<?php else: ?> (успешно)<?php endif; ?>.
        Файл <code>data/install.lock</code> создан и блокирует повторный запуск (403).
    </div>

    <a class="btn-link" href="index.php">Открыть плеер →</a>

<?php else: ?>
    <?php /* GET, or POST that failed checks — show report + button */ ?>

    <?php if ($isPost && $installError !== ''): ?>
        <div class="summary summary-fail"><?= htmlspecialchars($installError) ?></div>
    <?php endif; ?>

    <h2>Проверки</h2>
    <ul class="checks">
    <?php foreach ($checks as $c): ?>
        <li>
            <span class="name"><?= htmlspecialchars($c['name']) ?><?= $c['detail'] !== '' ? ' — <em>' . htmlspecialchars($c['detail']) . '</em>' : '' ?></span>
            <strong class="badge <?= $c['ok'] ? 'ok' : 'fail' ?>"><?= $c['ok'] ? 'OK' : 'FAIL' ?></strong>
        </li>
    <?php endforeach; ?>
    </ul>

    <?php if ($allOk): ?>
        <div class="summary summary-ok">✓ Все проверки пройдены — можно устанавливать.</div>
    <?php else: ?>
        <div class="summary summary-fail">✗ Есть непройденные проверки — кнопка установки неактивна.</div>
    <?php endif; ?>

    <form method="post" action="install.php" autocomplete="off">
        <button type="submit" name="install" value="1" class="btn-install"<?= $allOk ? '' : ' disabled' ?>>Установить</button>
        <?php if ($allOk): ?>
            <p class="install-hint">Будет создана учётная запись <code>admin</code> со случайным паролем и файл <code>data/install.lock</code>.</p>
        <?php else: ?>
            <p class="install-hint">Исправьте ошибки выше и обновите страницу.</p>
        <?php endif; ?>
    </form>

    <?php if ($dbError !== ''): ?>
        <div class="warn"><em>Детали ошибки БД: <?= htmlspecialchars($dbError) ?></em></div>
    <?php endif; ?>
<?php endif; ?>
</div>
</body>
</html>
