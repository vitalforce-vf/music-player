<?php
/**
 * Playlist editor.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

try {
    Auth::requireLogin();
    $user = Auth::user();
    if (!$user) {
        http_response_code(500);
        die('Auth failed — user is null');
    }
    $db = Database::conn();
    $csrfMeta = Csrf::meta();

    $stmt = $db->prepare(
        "SELECT `id`,`name`,`is_system`,`system_type`,
                (SELECT COUNT(*) FROM `playlist_tracks` pt WHERE pt.`playlist_id` = p.`id`) AS tracks_count,
                (SELECT COALESCE(SUM(t.`duration`),0) FROM `playlist_tracks` pt
                  JOIN `tracks` t ON t.`id` = pt.`track_id`
                  WHERE pt.`playlist_id` = p.`id`) AS total_duration
           FROM `playlists` p
          WHERE p.`user_id` = ?
          ORDER BY p.`is_system` DESC, p.`name`"
    );
    $stmt->execute([$user['id']]);
    $playlists = $stmt->fetchAll();

    $activeId = isset($_GET['id']) ? (int)$_GET['id'] : (isset($playlists[0]) ? (int)$playlists[0]['id'] : 0);

    $settings = $db->query("SELECT `key`,`value` FROM `settings`")->fetchAll(PDO::FETCH_KEY_PAIR);
    $theme = $settings['default_theme'] ?? 'orange';
} catch (Throwable $e) {
    // P1-fix: не течь file:line + raw message пользователю — логируем, отдаём generic.
    Logger::error('playlists_manager', $e->getMessage(), ['file' => $e->getFile(), 'line' => $e->getLine()]);
    http_response_code(500);
    die('Внутренняя ошибка сервера. Подробности записаны в журнал (data/error.log).');
}
?><!DOCTYPE html>
<html lang="ru" data-theme="<?= htmlspecialchars($theme) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?= $csrfMeta ?>
<title>Плейлисты — Music Player</title>
<link rel="stylesheet" href="assets/css/style.css?v=<?= time() ?>">
<link rel="icon" href="assets/favicon/favicon.ico" sizes="any">
<link rel="icon" href="assets/favicon/favicon.svg" type="image/svg+xml">
<link rel="apple-touch-icon" href="assets/favicon/apple-touch-icon.png">
<link rel="manifest" href="assets/favicon/site.webmanifest">
<style>
/* Playlists manager styles — same look as admin */
body.playlists-page {
    background: var(--bg-primary);
    color: var(--text-primary);
    font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
    font-size: 14px;
    line-height: 1.5;
    overflow: auto;
    margin: 0;
    padding: 0;
}
.pl-header {
    background: var(--bg-secondary);
    border-bottom: 1px solid var(--border-color);
    padding: 16px 32px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    position: sticky;
    top: 0;
    z-index: 100;
}
.pl-header h1 {
    margin: 0;
    font-size: 1.25rem;
    font-weight: 600;
    display: flex;
    align-items: center;
    gap: 10px;
}
.pl-header-actions { display: flex; gap: 10px; align-items: center; }

.pl-main {
    max-width: 1200px;
    margin: 0 auto;
    padding: 32px 32px 80px;
    display: grid;
    grid-template-columns: 340px 1fr;
    gap: 24px;
}
@media (max-width: 900px) {
    .pl-main { grid-template-columns: 1fr; }
}

.pl-card {
    background: var(--bg-secondary);
    border: 1px solid var(--border-color);
    border-radius: 12px;
    padding: 24px 28px;
}
.pl-card h2 {
    margin: 0 0 20px 0;
    font-size: 16px;
    font-weight: 600;
    color: var(--text-primary);
    padding-bottom: 12px;
    border-bottom: 1px solid var(--border-color);
}

/* Buttons */
.btn {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 9px 16px;
    border: none;
    border-radius: 8px;
    font-size: 13px;
    font-weight: 500;
    cursor: pointer;
    transition: background 0.2s, transform 0.1s;
    text-decoration: none;
    color: var(--text-primary);
    font-family: inherit;
}
.btn:hover { transform: translateY(-1px); }
.btn-primary { background: var(--accent); color: white; }
.btn-primary:hover { background: var(--accent-hover); }
.btn-secondary { background: var(--bg-tertiary); color: var(--text-primary); border: 1px solid var(--border-color); }
.btn-secondary:hover { background: var(--bg-hover); }
.btn-danger { background: #ef4444; color: white; }
.btn-danger:hover { background: #dc2626; }
.btn-ghost { background: transparent; color: var(--text-secondary); }
.btn-ghost:hover { background: var(--bg-hover); color: var(--text-primary); }
.btn-small { padding: 5px 10px; font-size: 12px; background: var(--bg-tertiary); color: var(--text-primary); border: 1px solid var(--border-color); }
.btn-small:hover { background: var(--accent); color: white; border-color: var(--accent); }

/* Playlists list (left column) */
.pl-toolbar {
    display: flex;
    gap: 10px;
    margin-bottom: 16px;
    flex-wrap: wrap;
}
.pl-list {
    list-style: none;
    padding: 0;
    margin: 0;
    display: flex;
    flex-direction: column;
    gap: 6px;
    max-height: 60vh;
    overflow-y: auto;
}
.pl-item {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 12px 14px;
    border-radius: 8px;
    cursor: pointer;
    transition: background 0.15s, border-color 0.15s;
    border: 1px solid var(--border-color);
    background: var(--bg-tertiary);
}
.pl-item:hover { background: var(--bg-hover); }
.pl-item.active {
    border-color: var(--accent);
    background: var(--bg-hover);
}
.pl-item-icon {
    width: 36px;
    height: 36px;
    border-radius: 6px;
    background: var(--bg-primary);
    display: flex;
    align-items: center;
    justify-content: center;
    color: var(--accent);
    flex-shrink: 0;
}
.pl-item-info { flex: 1; min-width: 0; }
.pl-item-name {
    font-size: 14px;
    font-weight: 500;
    color: var(--text-primary);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.pl-item.active .pl-item-name { color: var(--accent); }
.pl-item-meta {
    font-size: 11px;
    color: var(--text-muted);
    margin-top: 2px;
}
.pl-item-actions {
    display: flex;
    gap: 4px;
    opacity: 0;
    transition: opacity 0.15s;
}
.pl-item:hover .pl-item-actions { opacity: 1; }
.pl-empty {
    padding: 30px 20px;
    text-align: center;
    color: var(--text-muted);
    font-size: 13px;
}
.pl-empty a { color: var(--accent); }

/* Playlist detail (right column) */
.pl-detail-header {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 16px;
    margin-bottom: 20px;
}
.pl-detail-title {
    font-size: 22px;
    font-weight: 700;
    color: var(--text-primary);
    margin: 0;
}
.pl-detail-meta {
    color: var(--text-muted);
    font-size: 13px;
    margin-top: 4px;
}

/* Tracks list inside playlist */
.pl-tracks {
    list-style: none;
    padding: 0;
    margin: 0;
    display: flex;
    flex-direction: column;
    gap: 4px;
}
.pl-track {
    display: grid;
    grid-template-columns: 32px 40px 1fr auto;
    align-items: center;
    gap: 12px;
    padding: 10px 12px;
    border-radius: 6px;
    cursor: grab;
    transition: background 0.15s;
    background: var(--bg-tertiary);
    border: 1px solid transparent;
}
.pl-track:hover { background: var(--bg-hover); border-color: var(--border-color); }
.pl-track.dragging { opacity: 0.5; }
.pl-track.drag-over { border-color: var(--accent); border-style: dashed; }
.pl-track-num {
    color: var(--text-muted);
    font-size: 12px;
    text-align: center;
}
.pl-track-cover {
    width: 40px; height: 40px;
    border-radius: 4px;
    object-fit: cover;
    background: var(--bg-primary);
}
.pl-track-info { min-width: 0; }
.pl-track-title {
    font-size: 13px;
    font-weight: 500;
    color: var(--text-primary);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.pl-track-artist {
    font-size: 12px;
    color: var(--text-muted);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.pl-track-actions {
    display: flex;
    gap: 4px;
}
.pl-track-empty {
    padding: 60px 20px;
    text-align: center;
    color: var(--text-muted);
    font-size: 14px;
}
.pl-track-empty svg {
    width: 64px;
    height: 64px;
    margin-bottom: 16px;
    opacity: 0.3;
}

/* Toast messages */
#pl-msg {
    position: fixed;
    top: 80px;
    right: 32px;
    z-index: 200;
    max-width: 380px;
    padding: 14px 20px;
    border-radius: 8px;
    background: var(--bg-secondary);
    border: 1px solid var(--border-color);
    box-shadow: 0 8px 24px rgba(0,0,0,0.3);
    font-size: 13px;
    font-weight: 500;
    transition: opacity 0.3s;
    opacity: 0;
    pointer-events: none;
}
#pl-msg.error { border-left: 4px solid #ef4444; color: #f87171; }
#pl-msg.ok    { border-left: 4px solid #10b981; color: #4ade80; }
#pl-msg.info  { border-left: 4px solid var(--accent); color: var(--text-primary); }

.spinner {
    width: 32px;
    height: 32px;
    border: 3px solid var(--bg-tertiary);
    border-top-color: var(--accent);
    border-radius: 50%;
    animation: spin 1s linear infinite;
    display: inline-block;
    margin: 0 auto;
}
@keyframes spin { to { transform: rotate(360deg); } }
</style>
</head>
<body class="playlists-page">

<header class="pl-header">
    <h1>📝 Плейлисты</h1>
    <div class="pl-header-actions">
        <a href="index.php" class="btn btn-ghost">← В плеер</a>
        <a href="admin.php" class="btn btn-ghost">🛠️ Админка</a>
    </div>
</header>

<main class="pl-main">

    <!-- LEFT: playlists list -->
    <section class="pl-card">
        <h2>Мои плейлисты</h2>
        <div class="pl-toolbar">
            <button type="button" class="btn btn-primary" onclick="plCreate()" style="flex:1">+ Новый плейлист</button>
        </div>
        <ul class="pl-list" id="playlists-ul">
            <?php foreach ($playlists as $p): ?>
                <li class="pl-item <?= $activeId === (int)$p['id'] ? 'active' : '' ?>" data-id="<?= (int)$p['id'] ?>">
                    <div class="pl-item-icon">
                        <?php if ($p['is_system']): ?>
                            <?php if ($p['system_type'] === 'favorites'): ?>
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor"><path d="M12 21.35l-1.45-1.32C5.4 15.36 2 12.28 2 8.5 2 5.42 4.42 3 7.5 3c1.74 0 3.41.81 4.5 2.09C13.09 3.81 14.76 3 16.5 3 19.58 3 22 5.42 22 8.5c0 3.78-3.4 6.86-8.55 11.54L12 21.35z"/></svg>
                            <?php elseif ($p['system_type'] === 'recent'): ?>
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor"><path d="M11.99 2C6.47 2 2 6.48 2 12s4.47 10 9.99 10C17.52 22 22 17.52 22 12S17.52 2 11.99 2zM12 20c-4.42 0-8-3.58-8-8s3.58-8 8-8 8 3.58 8 8-3.58 8-8 8zm.5-13H11v6l5.25 3.15.75-1.23-4.5-2.67z"/></svg>
                            <?php else: ?>
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor"><path d="M5 9.2h3V19H5zM10.6 5h2.8v14h-2.8zm5.6 8H19v6h-2.8z"/></svg>
                            <?php endif; ?>
                        <?php else: ?>
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor"><path d="M15 6H3v2h12V6zm0 4H3v2h12v-2zM3 16h8v-2H3v2zM17 6v8.18c-.31-.11-.65-.18-1-.18-1.66 0-3 1.34-3 3s1.34 3 3 3 3-1.34 3-3V8h3V6h-5z"/></svg>
                        <?php endif; ?>
                    </div>
                    <div class="pl-item-info">
                        <div class="pl-item-name"><?= htmlspecialchars($p['name']) ?></div>
                        <div class="pl-item-meta"><?= (int)$p['tracks_count'] ?> треков · <?= format_duration((float)$p['total_duration']) ?></div>
                    </div>
                    <?php if (!$p['is_system']): ?>
                        <div class="pl-item-actions">
                            <button type="button" class="btn btn-small" onclick="event.stopPropagation(); plRename(<?= (int)$p['id'] ?>)" title="Переименовать">✎</button>
                            <button type="button" class="btn btn-small btn-danger" onclick="event.stopPropagation(); plDelete(<?= (int)$p['id'] ?>)" title="Удалить">🗑</button>
                        </div>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
            <?php if (empty($playlists)): ?>
                <div class="pl-empty">
                    Нет плейлистов.<br>
                    Нажмите «+ Новый плейлист» чтобы создать.
                </div>
            <?php endif; ?>
        </ul>
    </section>

    <!-- RIGHT: tracks of selected playlist -->
    <section class="pl-card">
        <div class="pl-detail-header">
            <div>
                <h2 class="pl-detail-title" id="active-pl-name">Выберите плейлист</h2>
                <div class="pl-detail-meta" id="active-pl-meta"></div>
            </div>
        </div>
        <ul class="pl-tracks" id="playlist-tracks">
            <li class="pl-track-empty">
                <svg viewBox="0 0 24 24" fill="currentColor"><path d="M15 6H3v2h12V6zm0 4H3v2h12v-2zM3 16h8v-2H3v2zM17 6v8.18c-.31-.11-.65-.18-1-.18-1.66 0-3 1.34-3 3s1.34 3 3 3 3-1.34 3-3V8h3V6h-5z"/></svg>
                <div>Выберите плейлист слева,<br>чтобы увидеть его треки</div>
            </li>
        </ul>
    </section>

</main>

<div id="pl-msg"></div>

<!-- P1-fix: inline <script> заменён на app-config JSON (CSP-ready). CSRF читается
     playlists.js из meta[name=csrf-token], active_id — из #app-config.
     dialog.js грузится перед playlists.js — customDialog берётся из shared-модуля. -->
<script type="application/json" id="app-config"><?= json_encode(['active_id' => $activeId], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script src="assets/js/dialog.js?v=<?= time() ?>"></script>
<script src="assets/js/playlists.js?v=<?= time() ?>"></script>
</body>
</html>
