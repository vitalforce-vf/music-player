<?php
/**
 * Sources CRUD endpoint (admin only).
 *
 * GET    — list
 * POST   — create / update {id, name, type, path, mpd_host, mpd_port, mpd_password, is_active}
 * DELETE — {id}
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';

Auth::requireAdmin();
$db = Database::conn();

$method = $_SERVER['REQUEST_METHOD'];
if ($method === 'POST' && isset($_POST['_method'])) $method = strtoupper($_POST['_method']);

if ($method === 'GET') {
    // Don't return passwords.
    $rows = $db->query("SELECT `id`,`name`,`type`,`path`,`mpd_host`,`mpd_port`,
                               CASE WHEN `mpd_password` IS NULL OR `mpd_password` = '' THEN 0 ELSE 1 END AS has_password,
                               `is_active`,`created_at`
                          FROM `sources` ORDER BY `name`")->fetchAll();
    json_response(['success' => true, 'data' => $rows]);
}

if ($method === 'POST') {
    if (!Csrf::verify()) json_error('CSRF', 419);
    $id   = (int)($_POST['id'] ?? 0);
    $name = trim((string)($_POST['name'] ?? ''));
    $type = $_POST['type'] ?? 'local';
    $path = trim((string)($_POST['path'] ?? ''));
    $host = trim((string)($_POST['mpd_host'] ?? '')) ?: null;
    $port = (int)($_POST['mpd_port'] ?? 6600);
    $pwd  = (string)($_POST['mpd_password'] ?? '');
    $active = isset($_POST['is_active']) ? 1 : 0;
    $clearPwd = isset($_POST['mpd_password_clear']);

    if ($name === '' || $path === '') json_error('name/path', 400);
    if (!in_array($type, ['local','remote'], true)) json_error('type', 400);
    // P2-fix: валидация MPD host/port. host — hostname/IPv4/IPv6 без scheme;
    // port — 1-65535. (localhost/127.0.0.1 валидны — MPD часто локальный.)
    if ($host !== null) {
        $host = preg_replace('/^https?:\/\//i', '', $host);
        if (strlen($host) > 255 || !preg_match('/^[a-z0-9._:\[\]-]+$/i', $host)) {
            json_error('mpd_host: невалидный хост', 400);
        }
    }
    if ($port < 1 || $port > 65535) json_error('mpd_port: должно быть 1-65535', 400);

    // Шифруем MPD-пароль AES-256-GCM перед сохранением.
    // Пустой $pwd при update означает «сохранить существующий пароль».
    // Пустой $pwd при insert означает «без пароля» (хранить NULL).
    if ($pwd !== '') {
        $encPwd = mpd_encrypt($pwd);
        if ($encPwd === null) {
            json_error('Не удалось зашифровать пароль MPD: '
                . 'проверьте что в config/database.php задан корректный mpd_key '
                . '(64 hex-символа, см. config/database.example.php).', 500);
        }
        $pwdToStore = $encPwd;
    } else {
        $pwdToStore = null; // signal "keep existing" for update, "none" for insert
    }

    if ($id > 0) {
        if ($pwd !== '') {
            // новый пароль → зашифровать и сохранить
            $stmt = $db->prepare(
                "UPDATE `sources`
                    SET `name`=?,`type`=?,`path`=?,`mpd_host`=?,`mpd_port`=?,`mpd_password`=?,`is_active`=?
                  WHERE `id`=?"
            );
            $stmt->execute([$name, $type, $path, $host, $port, $pwdToStore, $active, $id]);
        } elseif ($clearPwd) {
            // явно очистить сохранённый пароль (NULL) — галка «Очистить пароль» в форме
            $stmt = $db->prepare(
                "UPDATE `sources`
                    SET `name`=?,`type`=?,`path`=?,`mpd_host`=?,`mpd_port`=?,`mpd_password`=NULL,`is_active`=?
                  WHERE `id`=?"
            );
            $stmt->execute([$name, $type, $path, $host, $port, $active, $id]);
        } else {
            // сохранить существующий пароль (не трогать mpd_password)
            $stmt = $db->prepare(
                "UPDATE `sources`
                    SET `name`=?,`type`=?,`path`=?,`mpd_host`=?,`mpd_port`=?,`is_active`=?
                  WHERE `id`=?"
            );
            $stmt->execute([$name, $type, $path, $host, $port, $active, $id]);
        }
    } else {
        $stmt = $db->prepare(
            "INSERT INTO `sources`
                (`name`,`type`,`path`,`mpd_host`,`mpd_port`,`mpd_password`,`is_active`)
             VALUES (?,?,?,?,?,?,?)"
        );
        $stmt->execute([$name, $type, $path, $host, $port, $pwdToStore, $active]);
        $id = (int)$db->lastInsertId();
    }
    json_response(['success' => true, 'id' => $id]);
}

if ($method === 'DELETE') {
    if (!Csrf::verify()) json_error('CSRF', 419);
    session_write_close(); // освободить session-lock — poller (GET scanner.php) работает во время удаления

    $id = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
    if ($id <= 0) json_error('id', 400);

    // Удаление и скан делят канал прогресса (scan_status) — не запускать одновременно.
    // НО: если state='running' висит, а scan_type='delete_source' — воркер удаления
    // умер (не выставил finished/error). Удаление быстрое (>5 мин = точно зависло),
    // поэтому АВТО-СБРАСЫВАЕМ и продолжаем — иначе пользователь навсегда блокирован
    // (каждый delete → 409). Сканы (full/quick/lyrics) автоматически не трогаем —
    // их воркер мог жить; для них 409 + ручной сброс через панель «Сканирование». v7.97.2.
    $st = $db->query("SELECT `state`, `scan_type`, `started_at` FROM `scan_status` WHERE `id` = 1")->fetch();
    if ($st && $st['state'] === 'running') {
        $ageMin = $st['started_at']
            ? max(0, (int)round((time() - strtotime($st['started_at'])) / 60))
            : 9999;
        $isStuckDelete = ($st['scan_type'] === 'delete_source' && $ageMin > 5);
        if (!$isStuckDelete) {
            json_error(
                'Идёт другая задача (скан/удаление, старт ' . $ageMin . ' мин назад). '
                . 'Дождитесь завершения или сбросьте состояние на панели «Сканирование».',
                409
            );
        }
        scan_log("Source delete: stuck delete_source (running {$ageMin}min), auto-reset to idle");
        $db->prepare(
            "UPDATE `scan_status`
                SET `state`='idle', `scan_type`=NULL, `processed`=0, `total`=0,
                    `current_file`=NULL, `finished_at`=NOW(),
                    `message`='Сброшено: зависшее удаление источника'
              WHERE `id`=1"
        )->execute();
    }

    $src = $db->prepare("SELECT `name` FROM `sources` WHERE `id` = ?");
    $src->execute([$id]);
    $name = $src->fetchColumn();
    if ($name === false) json_error('Источник не найден', 404);

    $total = (int)$db->query("SELECT COUNT(*) FROM `tracks` WHERE `source_id` = " . (int)$id)->fetchColumn();

    // Сразу отмечаем running — фронтенд-поллер увидит статус до старта воркера.
    $db->prepare(
        "UPDATE `scan_status`
            SET `state`='running', `scan_type`='delete_source', `processed`=0, `total`=?,
                `current_file`=NULL, `started_at`=NOW(), `finished_at`=NULL, `message`=?
          WHERE `id`=1"
    )->execute([$total, 'Запуск фонового удаления источника «' . $name . '»…']);

    scan_log("Source delete requested: id=$id (async)");

    // Запуск фонового воркера — по образцу api/scanner.php (bin/scan.php).
    $phpBin = PHP_BINARY ?: 'php';
    if (!is_executable($phpBin) || stripos($phpBin, 'apache') !== false || stripos($phpBin, 'php-fpm') !== false) {
        foreach (['/usr/bin/php','/usr/bin/php8.1','/usr/bin/php8.2','/usr/bin/php8.3','/usr/local/bin/php','/opt/php/bin/php'] as $c) {
            if (is_executable($c)) { $phpBin = $c; break; }
        }
    }
    $script  = escapeshellarg(__DIR__ . '/../bin/delete_source.php');
    $idArg   = escapeshellarg((string)$id);
    $logFile = escapeshellarg(__DIR__ . '/../data/delete_bg.log');
    $phpArg  = escapeshellarg($phpBin);

    $cmd = "nohup $phpArg $script $idArg > $logFile 2>&1 &";
    if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
        $cmd = "start /B $phpArg $script $idArg > $logFile 2>&1";
    }

    $execDisabled = in_array('exec', array_map('trim', explode(',', ini_get('disable_functions'))), true);
    $returnCode = 0;
    if (!$execDisabled) {
        @exec($cmd, $output, $returnCode);
        scan_log("Source delete exec: rc=$returnCode");
    }

    if ($execDisabled || $returnCode !== 0) {
        // Sync-fallback (exec отключён/сломан): батчами с прогрессом через freshConn.
        // Может превысить web-timeout → 504, но фронтенд всё равно поллит scan_status
        // и увидит finished/error (воркер здесь не нужен — пишем в том же запросе).
        scan_log("Source delete: falling back to synchronous (exec disabled or failed)");
        require_once __DIR__ . '/../includes/scanner_lib.php';
        require_once __DIR__ . '/../includes/source_lib.php';
        @set_time_limit(0);
        @ini_set('memory_limit', '512M');
        try {
            delete_source_async($db, $id);
        } catch (Throwable $e) {
            json_error('Не удалось удалить источник: ' . $e->getMessage(), 500);
        }
    }

    json_response(['success' => true, 'async' => true]);
}

json_error('Method not allowed', 405);
