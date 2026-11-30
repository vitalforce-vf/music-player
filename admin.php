<?php
/**
 * Admin panel.
 */

declare(strict_types=1);

// v7.97.9: bootstrap.php — global exception-handler (error_id + лог в data/error.log)
// + set_error_handler (notices→ErrorException). admin.php была единственной точкой
// входа без bootstrap: ошибки уходили в raw PHP без error_id/логирования.
require_once __DIR__ . '/includes/bootstrap.php';

Auth::requireAdmin();
$user = Auth::user();
$csrfMeta = Csrf::meta();

// Stats — обёрнуты в try/catch (v7.97.9): transient DB-сбой не должен ронять всю
// админ-страницу 500. Показываем страницу с нулевыми/пустыми данными + логируем.
$stats = ['tracks' => 0, 'albums' => 0, 'artists' => 0, 'covers' => 0, 'size' => 0];
$sources = [];
$scanStatus = ['state' => 'idle', 'processed' => 0, 'total' => 0, 'message' => ''];
$settings = [];
$dbError = null;
try {
    $db = Database::conn();
    $stats = [
        'tracks'    => (int)$db->query("SELECT COUNT(*) FROM `tracks`")->fetchColumn(),
        'albums'    => (int)$db->query("SELECT COUNT(DISTINCT `album`) FROM `tracks` WHERE `album` IS NOT NULL")->fetchColumn(),
        'artists'   => (int)$db->query("SELECT COUNT(DISTINCT `artist`) FROM `tracks` WHERE `artist` IS NOT NULL")->fetchColumn(),
        'covers'    => (int)$db->query("SELECT COUNT(*) FROM `tracks` WHERE `cover_hash` IS NOT NULL")->fetchColumn(),
        'size'      => (int)$db->query("SELECT COALESCE(SUM(`file_size`),0) FROM `tracks`")->fetchColumn(),
    ];
    $sources = $db->query("SELECT * FROM `sources` ORDER BY `name`")->fetchAll();
    $row = $db->query("SELECT * FROM `scan_status` WHERE `id` = 1")->fetch();
    if ($row) $scanStatus = $row;
    $settings = $db->query("SELECT `key`,`value` FROM `settings`")->fetchAll(PDO::FETCH_KEY_PAIR);
} catch (Throwable $e) {
    $dbError = $e;
    Logger::error('admin', 'stats query failed', ['err' => $e->getMessage()]);
}
$theme = $settings['default_theme'] ?? 'orange';
?><!DOCTYPE html>
<html lang="ru" data-theme="<?= htmlspecialchars($theme) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?= $csrfMeta ?>
<title>Админка — Music Player</title>
<link rel="stylesheet" href="assets/css/style.css?v=<?= time() ?>">
<link rel="stylesheet" href="assets/css/admin.css?v=<?= time() ?>">
<link rel="icon" href="assets/favicon/favicon.ico" sizes="any">
<link rel="icon" href="assets/favicon/favicon.svg" type="image/svg+xml">
<link rel="apple-touch-icon" href="assets/favicon/apple-touch-icon.png">
<link rel="manifest" href="assets/favicon/site.webmanifest">
</head>
<body class="admin-page">

<header class="admin-header">
    <h1>🛠️ Админка</h1>
    <div class="admin-header-actions">
        <a href="index.php" class="btn btn-ghost">← В плеер</a>
    </div>
</header>

<?php if ($dbError): ?>
<div style="margin:12px 20px;padding:10px 14px;background:#3a1a1a;border:1px solid #a33;color:#ffd0d0;border-radius:6px;font-size:14px">
    ⚠️ Не удалось загрузить часть данных админки (статы/источники/статус скана). Подробности в журнале <code>data/error.log</code>.
</div>
<?php endif; ?>

<main class="admin-main">

<section class="admin-card">
    <h2>📊 Статистика библиотеки</h2>
    <div class="stat-grid">
        <div class="stat"><span class="num"><?= $stats['tracks'] ?></span><span class="lbl">треков</span></div>
        <div class="stat"><span class="num"><?= $stats['covers'] ?></span><span class="lbl">обложек</span></div>
        <div class="stat"><span class="num"><?= $stats['albums'] ?></span><span class="lbl">альбомов</span></div>
        <div class="stat"><span class="num"><?= $stats['artists'] ?></span><span class="lbl">исполнителей</span></div>
        <div class="stat"><span class="num"><?= format_bytes($stats['size']) ?></span><span class="lbl">размер библиотеки</span></div>
    </div>
</section>

<section class="admin-card">
    <h2>📁 Источники</h2>
    <div class="hint">
        💡 <strong>Сканер ищет музыку по путям из источников ниже.</strong><br>
        Для добавления музыки создайте источник с правильным путём к папке (например, <code>/opt/VF-1</code>).
        Поддерживаемые форматы: mp3, flac, wav, ogg, opus, m4a, aac, wma, ape.
    </div>
    <?php if (empty($sources)): ?>
        <div class="hint" style="border-left-color:#ef4444;background:rgba(239,68,68,.1);color:#f87171">
            ⚠️ Нет ни одного источника. Добавьте первый источник с путём <code>/opt/VF-1</code> ниже,
            затем запустите сканирование.
        </div>
    <?php endif; ?>
    <table class="admin-table">
        <thead><tr><th>ID</th><th>Имя</th><th>Тип</th><th>Путь</th><th>MPD</th><th>Активен</th><th>Действия</th></tr></thead>
        <tbody>
        <?php foreach ($sources as $s): ?>
            <?php $isLocal = ($s['type'] === 'local'); ?>
            <tr>
                <td><?= (int)$s['id'] ?></td>
                <td><?= htmlspecialchars($s['name']) ?></td>
                <td><?= htmlspecialchars($s['type']) ?></td>
                <td><code><?= htmlspecialchars($s['path']) ?></code><?php
                    // v7.97.1: видимая проверка пути прямо в таблице — чтобы Windows-путь
                    // или несуществующий каталог бросались в глаза ДО скана (а не «0 файлов»).
                    if ($isLocal) {
                        if (@is_dir($s['path'])) {
                            echo ' <span style="color:#22c55e;font-weight:600" title="Каталог существует на сервере">✓</span>';
                        } else {
                            echo ' <span style="color:#ef4444;font-weight:600" title="Путь НЕ существует на сервере (Linux). Сканер его пропустит. Укажите Linux-путь (напр. /opt/VF-1) или примонтируйте сетевой ресурс под Linux.">✗ нет каталога</span>';
                        }
                    }
                ?></td>
                <td><?php
                    if ($isLocal) {
                        echo '<span class="mpd-none" title="Локальный источник — браузер играет файлы напрямую через stream.php, MPD не требуется">браузер</span>';
                    } elseif ($s['mpd_host']) {
                        echo htmlspecialchars($s['mpd_host'] . ':' . $s['mpd_port']);
                    } else {
                        echo '—';
                    }
                ?></td>
                <td><?= $s['is_active'] ? '✅' : '⏸' ?></td>
                <td>
                    <?php if (!$isLocal): ?>
                    <button type="button" class="btn btn-small" onclick="mpdPing(<?= (int)$s['id'] ?>)">ping</button>
                    <?php endif; ?>
                    <button type="button" class="btn btn-small" onclick="sourceEdit(<?= (int)$s['id'] ?>)">✎</button>
                    <button type="button" class="btn btn-small btn-danger" onclick="sourceDelete(<?= (int)$s['id'] ?>)">🗑</button>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <button type="button" class="btn btn-primary" onclick="sourceEdit(0)">+ Добавить источник</button>

    <details class="source-form">
        <summary>Форма источника (быстрое добавление)</summary>
        <form id="source-form" class="inline-form">
            <input type="hidden" name="id" value="0">
            <p class="hint" style="grid-column:1 / -1;margin:0 0 8px">
                💡 Для типа <code>local</code> поля MPD ниже <strong>не нужны</strong> — браузер играет
                файлы напрямую через <code>stream.php</code>. Поля MPD host/port/password заполняются
                только для типа <code>remote</code> (playback через внешний MPD-сервер).
            </p>
            <label>Имя <input type="text" name="name" placeholder="Моя музыка" required></label>
            <label>Тип
                <select name="type">
                    <option value="local">local (браузер)</option>
                    <option value="remote">remote (MPD)</option>
                </select>
            </label>
            <label>Путь к папке с музыкой <input type="text" name="path" placeholder="/opt/VF-1" required></label>
            <label>MPD host <input type="text" name="mpd_host" placeholder="192.168.1.50"></label>
            <label>MPD port <input type="number" name="mpd_port" value="6600" min="1" max="65535"></label>
            <label>MPD password
                <input type="password" name="mpd_password" placeholder="пусто = без изменений">
                <small id="mpd-pwd-state" style="color:var(--text-muted);font-size:11px"></small>
            </label>
            <label style="flex-direction:row;align-items:center;gap:8px;font-size:12px"><input type="checkbox" name="mpd_password_clear" value="1"> Очистить сохранённый пароль</label>
            <label>Активен <input type="checkbox" name="is_active" value="1" checked></label>
            <button type="submit" class="btn btn-primary">Сохранить</button>
        </form>
    </details>
</section>

<section class="admin-card">
    <h2>🔍 Сканирование</h2>
    <div class="scan-status">
        Текущий статус: <strong id="scan-state"><?= htmlspecialchars($scanStatus['state']) ?></strong>
        — обработано <span id="scan-processed"><?= (int)$scanStatus['processed'] ?></span> / <span id="scan-total"><?= (int)$scanStatus['total'] ?></span><br>
        <span id="scan-message"><?= htmlspecialchars($scanStatus['message'] ?? '') ?></span>
    </div>

    <div class="scan-progress" id="scan-progress-bar">
        <div class="scan-progress-fill" id="scan-progress-fill"></div>
        <span class="scan-progress-text" id="scan-progress-pct">0%</span>
    </div>

    <div class="scan-buttons">
        <button type="button" class="btn btn-primary" onclick="scanStart('quick')">🎵 Быстрое</button>
        <button type="button" class="btn btn-primary" onclick="scanStart('full')">📷 Полное</button>
        <button type="button" class="btn btn-primary" onclick="scanStart('covers')">🖼️ Обложки</button>
        <button type="button" class="btn btn-primary" onclick="scanStart('lyrics')">📝 Тексты</button>
        <button type="button" class="btn btn-danger" onclick="scanStop()">⏹ Остановить</button>
        <button type="button" class="btn btn-ghost" onclick="scanReset()">🔄 Сбросить</button>
    </div>
    <pre id="scan-log" class="log-pane"></pre>
    <div class="scan-log-actions">
        <button type="button" class="btn btn-small btn-ghost" onclick="clearScanLog()">🗑 Очистить лог</button>
    </div>
</section>

<section class="admin-card">
    <h2>⚙️ Настройки</h2>
    <div class="hint">
        💡 Путь к музыке задаётся в разделе «Источники» выше.
        «Размер страницы» — количество треков/карточек на одной странице в плеере.
    </div>
    <form id="settings-form" class="settings-form">
        <label>Размер страницы (треков/карточек)
            <input type="number" name="page_size" value="<?= htmlspecialchars($settings['page_size'] ?? 50) ?>" min="10" max="500">
        </label>
        <label>Тема по умолчанию
            <select name="default_theme">
                <option value="dark"  <?= $theme==='dark'?'selected':'' ?>>🌙 dark</option>
                <option value="light" <?= $theme==='light'?'selected':'' ?>>☀️ light</option>
                <option value="orange" <?= $theme==='orange'?'selected':'' ?>>🔥 orange</option>
            </select>
        </label>
        <label>Вид по умолчанию
            <select name="default_view">
                <option value="list"  <?= ($settings['default_view']??'')==='list'?'selected':'' ?>>📋 list</option>
                <option value="cards" <?= ($settings['default_view']??'')==='cards'?'selected':'' ?>>🗂️ cards</option>
            </select>
        </label>
        <label>Crossfade (сек)
            <input type="number" name="crossfade_duration" value="<?= htmlspecialchars($settings['crossfade_duration'] ?? 3) ?>" min="0" max="30">
        </label>
        <button type="submit" class="btn btn-primary">Сохранить</button>
    </form>
</section>

<section class="admin-card">
    <h2>👥 Пользователи и доступ</h2>
    <div class="hint">
        💡 <strong>Учётные записи для входа в плеер.</strong>
        «✎» — изменить имя входа и/или пароль любой учётной записи (включая администратора).
        «🗑» — удалить пользователя (нельзя удалить себя или последнего администратора; связанные плейлисты удаляются каскадно).
        Нового пользователя можно создать в форме ниже.
    </div>
    <table class="admin-table">
        <thead><tr><th>ID</th><th>Имя входа</th><th>Роль</th><th>Последний вход</th><th>Смена пароля</th><th>Действия</th></tr></thead>
        <tbody id="users-tbody"><tr><td colspan="6" style="color:var(--text-muted)">Загрузка…</td></tr></tbody>
    </table>

    <details class="source-form">
        <summary>+ Создать пользователя</summary>
        <form id="user-create-form" class="inline-form">
            <input type="hidden" name="action" value="create">
            <label>Имя входа <input type="text" name="username" placeholder="newuser" required minlength="3" maxlength="64" pattern="[A-Za-z0-9_\-@.]{3,64}"></label>
            <label>Пароль <input type="password" name="password" required minlength="8" autocomplete="new-password"></label>
            <label>Роль
                <select name="role">
                    <option value="user">👤 user</option>
                    <option value="admin">🛡️ admin</option>
                </select>
            </label>
            <label style="flex-direction:row;align-items:center;gap:8px;font-size:12px"><input type="checkbox" name="must_change_pwd" value="1" checked> Потребовать смену пароля при первом входе</label>
            <button type="submit" class="btn btn-primary">Создать</button>
        </form>
    </details>
</section>

<!-- Модальное окно редактирования пользователя (имя + пароль) -->
<div class="modal-overlay" id="user-edit-modal" onclick="if(event.target===this)userEditClose()">
    <div class="modal" style="max-width:460px">
        <h3 style="margin-top:0;color:var(--accent)">✎ Редактировать пользователя</h3>
        <form id="user-edit-form" class="settings-form">
            <input type="hidden" name="user_id" value="0">
            <label>Имя входа
                <input type="text" name="new_username" minlength="3" maxlength="64" pattern="[A-Za-z0-9_\-@.]{3,64}" autocomplete="off">
            </label>
            <label>Новый пароль
                <input type="password" name="new_password" minlength="8" autocomplete="new-password" placeholder="оставьте пустым — без изменений">
            </label>
            <label style="flex-direction:row;align-items:center;gap:8px;font-size:12px"><input type="checkbox" name="force_change" value="1"> Потребовать смену пароля при следующем входе</label>
            <div style="display:flex;gap:10px;justify-content:flex-end;margin-top:8px">
                <button type="button" class="btn btn-ghost" onclick="userEditClose()">Отмена</button>
                <button type="submit" class="btn btn-primary">Сохранить</button>
            </div>
        </form>
    </div>
</div>

<section class="admin-card">
    <h2>⚠️ Опасные операции</h2>
    <div class="danger-row">
        <button type="button" class="btn btn-danger" onclick="dbClear('history')">Очистить историю</button>
        <button type="button" class="btn btn-danger" onclick="dbClear('covers')">Очистить кэш обложек</button>
        <button type="button" class="btn btn-danger" onclick="dbClear('playlists')">Очистить плейлисты</button>
        <button type="button" class="btn btn-danger" onclick="dbClear('library')">Очистить библиотеку</button>
    </div>
    <div class="hint" style="border-left-color:#fbbf24">
        Все операции требуют подтверждения и необратимы. Сделайте бэкап перед очисткой.
    </div>
</section>

</main>

<?php
// P1-7: предпочтение Vite-собранному admin.js-бандлу если есть, иначе legacy.
$adminJsPath = is_file(__DIR__ . '/assets/dist/admin.js')
    ? 'assets/dist/admin.js?v=' . time()
    : 'assets/js/admin.js?v=' . time();
?>
<script src="assets/js/auth-guard.js?v=<?= time() ?>"></script>
<script src="assets/js/dialog.js?v=<?= time() ?>"></script>
<script src="<?= $adminJsPath ?>"></script>
</body>
</html>
