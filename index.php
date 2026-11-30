<?php
/**
 * Музыкальный плеер — Главная страница
 * PHP backend uses our API endpoints (api/tracks.php, etc.)
 * HTML/CSS layout is from user's original design.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

Auth::requireLogin();
$user = Auth::user();
// v7.97.9: defensive — requireLogin обязан гарантировать пользователя (реальный
// или guest), но если guest-создание не удалось и deny не сработал, не падать
// с null-deref на $user['id'] ниже — корректный redirect на login + лог.
if (!$user) {
    Logger::error('auth', 'index.php: user null after requireLogin');
    header('Location: login.php');
    exit;
}
try {
    $db = Database::conn();
} catch (Throwable $e) {
    // P1-fix: не течь DSN/SQLSTATE пользователю — логируем, отдаём generic.
    Logger::error('db', 'Database connection failed', ['msg' => $e->getMessage()]);
    http_response_code(500);
    die('Не удалось подключиться к базе данных. Подробности записаны в журнал.<br><br>'
        . 'Запустите <a href="install.php">install.php</a> или проверьте config/database.php.');
}

$csrfMeta = Csrf::meta();
$pageSize = (int)setting_get($db, 'page_size', 50);
$defaultView = setting_get($db, 'default_view', 'list');
$defaultTheme = setting_get($db, 'default_theme', 'orange');
$defaultVis  = setting_get($db, 'default_visualizer', 'bars');

$sources = $db->query("SELECT `id`,`name`,`type` FROM `sources` WHERE `is_active` = 1 ORDER BY `name`")->fetchAll();

$stmt = $db->prepare("SELECT `id`,`name`,`is_system`,`system_type` FROM `playlists`
                      WHERE `user_id` = ? ORDER BY `is_system` DESC, `name`");
$stmt->execute([$user['id']]);
$playlists = $stmt->fetchAll();
?><!DOCTYPE html>
<html lang="ru" data-theme="<?= htmlspecialchars($defaultTheme) ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Музыкальный веб-плеер с поддержкой библиотеки, плейлистов и визуализации">
    <meta name="theme-color" content="#1a1a2e">
    <?= $csrfMeta ?>

    <title>Моя музыкальная библиотека</title>

    <!-- Иконки -->
    <link rel="icon" type="image/svg+xml" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='%23e94560'><path d='M12 3v10.55c-.59-.34-1.27-.55-2-.55-2.21 0-4 1.79-4 4s1.79 4 4 4 4-1.79 4-4V7h4V3h-6z'/></svg>">

    <!-- Стили -->
    <link rel="stylesheet" href="assets/css/style.css?v=<?= time() ?>">
    <link rel="stylesheet" href="assets/css/mobile.css?v=<?= time() ?>">
    <link rel="icon" href="assets/favicon/favicon.ico" sizes="any">
    <link rel="icon" href="assets/favicon/favicon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="assets/favicon/apple-touch-icon.png">
    <link rel="manifest" href="assets/favicon/site.webmanifest">
</head>
<body>
    <!-- Визуализация -->
    <div class="visualizer" id="visualizer">
        <canvas id="visualizer-canvas" style="display:none"></canvas>
        <canvas id="visualizer-webgl" style="display:none"></canvas>
    </div>

    <!-- Основной контейнер -->
    <div class="app-container">
        <!-- ========== ШАПКА ========== -->
        <header class="header">
            <div class="header-left">
                <button class="theme-toggle" id="theme-toggle" title="Сменить тему">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor">
                        <path d="M20 8.69V4h-4.69L12 .69 8.69 4H4v4.69L.69 12 4 15.31V20h4.69L12 23.31 15.31 20H20v-4.69L23.31 12 20 8.69zM12 18c-3.31 0-6-2.69-6-6s2.69-6 6-6 6 2.69 6 6-2.69 6-6 6zm0-10c-2.21 0-4 1.79-4 4s1.79 4 4 4 4-1.79 4-4-1.79-4-4-4z"/>
                    </svg>
                </button>
                <h1 class="header-title">Моя музыкальная библиотека</h1>
            </div>

            <div class="header-actions">
                <select id="source-select" class="source-select" title="Источник воспроизведения">
                    <?php if (empty($sources)): ?>
                        <option value="" disabled selected>— нет источников —</option>
                    <?php else: ?>
                        <?php foreach ($sources as $s): ?>
                            <option value="<?= (int)$s['id'] ?>" data-type="<?= htmlspecialchars($s['type']) ?>">
                                📡 <?= htmlspecialchars($s['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </select>

                <button class="btn btn-secondary select-all-btn" id="select-all-btn" title="Выделить все">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor">
                        <path d="M3 5h2V3c-1.1 0-2 .9-2 2zm0 8h2v-2H3v2zm4 8h2v-2H7v2zM3 9h2V7H3v2zm10-6h-2v2h2V3zm6 0v2h2c0-1.1-.9-2-2-2zM5 21v-2H3c0 1.1.9 2 2 2zm-2-4h2v-2H3v2zM9 3H7v2h2V3zm2 18h2v-2h-2v2zm8-8h2v-2h-2v2zm0 8c1.1 0 2-.9 2-2h-2v2zm0-12h2V7h-2v2zm0 8h2v-2h-2v2zm-4 4h2v-2h-2v2zm0-16h2V3h-2v2zM7 17h10V7H7v10zm2-8h6v6H9V9z"/>
                    </svg>
                    <span>Выбрать все</span>
                </button>
                <button class="btn btn-secondary shuffle-all-btn" id="shuffle-all-btn" title="Перемешать все">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor">
                        <path d="M10.59 9.17L5.41 4 4 5.41l5.17 5.17 1.42-1.41zM14.5 4l2.04 2.04L4 18.59 5.41 20 17.96 7.46 20 9.5V4h-5.5zm.33 9.41l-1.41 1.41 3.13 3.13L14.5 20H20v-5.5l-2.04 2.04-3.13-3.13z"/>
                    </svg>
                    <span>Перемешать все</span>
                </button>
                <button class="btn btn-primary to-playlist-btn" id="to-playlist-btn" title="Добавить в плейлист">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor">
                        <path d="M14 10H2v2h12v-2zm0-4H2v2h12V6zm4 8v-4h-2v4h-4v2h4v4h2v-4h4v-2h-4zM2 16h8v-2H2v2z"/>
                    </svg>
                    <span>В плейлист</span>
                </button>
                <?php if (($user['role'] ?? '') === 'guest'): ?>
                <a href="login.php" class="btn btn-secondary" title="Вход для администратора">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor">
                        <path d="M10 17v-3H3v-4h7V7l5 5-5 5z"/>
                    </svg>
                    <span>Вход</span>
                </a>
                <?php endif; ?>
                <?php if (Auth::isAdmin()): ?>
                <a href="admin.php" class="btn btn-secondary" title="Админка">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor">
                        <path d="M19.14 12.94c.04-.31.06-.63.06-.94 0-.31-.02-.63-.06-.94l2.03-1.58c.18-.14.23-.41.12-.61l-1.92-3.32c-.12-.22-.37-.29-.59-.22l-2.39.96c-.5-.38-1.03-.7-1.62-.94l-.36-2.54c-.04-.24-.24-.41-.48-.41h-3.84c-.24 0-.43.17-.47.41l-.36 2.54c-.59.24-1.13.57-1.62.94l-2.39-.96c-.22-.08-.47 0-.59.22L2.74 8.87c-.12.21-.08.47.12.61l2.03 1.58c-.04.31-.06.63-.06.94s.02.63.06.94l-2.03 1.58c-.18.14-.23.41-.12.61l1.92 3.32c.12.22.37.29.59.22l2.39-.96c.5.38 1.03.7 1.62.94l.36 2.54c.05.24.24.41.48.41h3.84c.24 0 .44-.17.47-.41l.36-2.54c.59-.24 1.13-.56 1.62-.94l2.39.96c.22.08.47 0 .59-.22l1.92-3.32c.12-.22.07-.47-.12-.61l-2.01-1.58zM12 15.6c-1.98 0-3.6-1.62-3.6-3.6s1.62-3.6 3.6-3.6 3.6 1.62 3.6 3.6-1.62 3.6-3.6 3.6z"/>
                    </svg>
                    <span>Админка</span>
                </a>
                <?php endif; ?>
            </div>
        </header>

        <!-- ========== БОКОВАЯ ПАНЕЛЬ ========== -->
        <aside class="sidebar">
            <nav class="sidebar-nav">
                <div class="nav-item active" data-section="library">
                    <svg viewBox="0 0 24 24" fill="currentColor">
                        <path d="M20 2H8c-1.1 0-2 .9-2 2v12c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2zm-2 5h-3v5.5c0 1.38-1.12 2.5-2.5 2.5S10 13.88 10 12.5s1.12-2.5 2.5-2.5c.57 0 1.08.19 1.5.51V5h4v2zM4 6H2v14c0 1.1.9 2 2 2h14v-2H4V6z"/>
                    </svg>
                    <span>Библиотека</span>
                </div>
                <div class="nav-item" data-section="favorites" data-playlist="favorites">
                    <svg viewBox="0 0 24 24" fill="currentColor">
                        <path d="M12 21.35l-1.45-1.32C5.4 15.36 2 12.28 2 8.5 2 5.42 4.42 3 7.5 3c1.74 0 3.41.81 4.5 2.09C13.09 3.81 14.76 3 16.5 3 19.58 3 22 5.42 22 8.5c0 3.78-3.4 6.86-8.55 11.54L12 21.35z"/>
                    </svg>
                    <span>Избранное</span>
                </div>
                <div class="nav-item" data-section="recent" data-playlist="recent">
                    <svg viewBox="0 0 24 24" fill="currentColor">
                        <path d="M11.99 2C6.47 2 2 6.48 2 12s4.47 10 9.99 10C17.52 22 22 17.52 22 12S17.52 2 11.99 2zM12 20c-4.42 0-8-3.58-8-8s3.58-8 8-8 8 3.58 8 8-3.58 8-8 8zm.5-13H11v6l5.25 3.15.75-1.23-4.5-2.67z"/>
                    </svg>
                    <span>Недавно прослушанные</span>
                </div>
                <div class="nav-item" data-section="frequent" data-playlist="frequent">
                    <svg viewBox="0 0 24 24" fill="currentColor">
                        <path d="M5 9.2h3V19H5zM10.6 5h2.8v14h-2.8zm5.6 8H19v6h-2.8z"/>
                    </svg>
                    <span>Часто прослушиваемые</span>
                </div>
                <a href="playlists_manager.php" class="nav-item">
                    <svg viewBox="0 0 24 24" fill="currentColor">
                        <path d="M15 6H3v2h12V6zm0 4H3v2h12v-2zM3 16h8v-2H3v2zM17 6v8.18c-.31-.11-.65-.18-1-.18-1.66 0-3 1.34-3 3s1.34 3 3 3 3-1.34 3-3V8h3V6h-5z"/>
                    </svg>
                    <span>Плейлисты</span>
                </a>
            </nav>

            <!-- Список плейлистов -->
            <div class="playlists-section">
                <div class="section-title">Мои плейлисты</div>
                <div class="playlists-list" id="playlists-list">
                    <?php foreach ($playlists as $p): ?>
                        <?php if (!$p['is_system']): ?>
                            <div class="playlist-item" data-playlist="<?= (int)$p['id'] ?>">
                                <svg class="playlist-cover" width="40" height="40" viewBox="0 0 24 24" fill="currentColor" style="background:var(--bg-tertiary);border-radius:4px;padding:8px">
                                    <path d="M15 6H3v2h12V6zm0 4H3v2h12v-2zM3 16h8v-2H3v2zM17 6v8.18c-.31-.11-.65-.18-1-.18-1.66 0-3 1.34-3 3s1.34 3 3 3 3-1.34 3-3V8h3V6h-5z"/>
                                </svg>
                                <div class="playlist-info">
                                    <div class="playlist-name"><?= htmlspecialchars($p['name']) ?></div>
                                    <div class="playlist-count">плейлист</div>
                                </div>
                            </div>
                        <?php endif; ?>
                    <?php endforeach; ?>
                    <?php if (empty($playlists) || !array_filter($playlists, fn($p) => !$p['is_system'])): ?>
                        <div style="padding: 10px 20px; color: var(--text-muted); font-size: 0.8rem;">
                            Нет плейлистов.<br>
                            <a href="playlists_manager.php" style="color: var(--accent);">Создать →</a>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Текущий трек -->
            <div class="current-cover-section">
                <img class="current-cover" id="sidebar-cover" src="assets/img/plast.svg" alt="Обложка">
                <div class="current-track-info">
                    <div class="current-track-title" id="sidebar-title">Выберите трек</div>
                    <div class="current-track-artist" id="sidebar-artist">для воспроизведения</div>
                </div>
            </div>
        </aside>

        <!-- ========== ОСНОВНОЙ КОНТЕНТ ========== -->
        <main class="main-content">
            <div class="content-header">
                <h2 class="content-title">
                    <span id="content-title-text">Треки</span>
                    <span class="playlist-track-count" id="result-count-wrap">(<span id="result-count">—</span>)</span>
                </h2>
                <div class="search-wrapper">
                    <div class="search-bar">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor">
                            <path d="M15.5 14h-.79l-.28-.27C15.41 12.59 16 11.11 16 9.5 16 5.91 13.09 3 9.5 3S3 5.91 3 9.5 5.91 16 9.5 16c1.61 0 3.09-.59 4.23-1.57l.27.28v.79l5 4.99L20.49 19l-4.99-5zm-6 0C7.01 14 5 11.99 5 9.5S7.01 5 9.5 5 14 7.01 14 9.5 11.99 14 9.5 14z"/>
                        </svg>
                        <input type="text" id="search-input" placeholder="Поиск по названию или исполнителю..." autocomplete="off">
                    </div>
                    <select id="sort-select" class="sort-select" title="Сортировка">
                        <option value="title">По названию</option>
                        <option value="artist">По исполнителю</option>
                        <option value="album">По альбому</option>
                        <option value="added_at">По дате добавления</option>
                        <option value="play_count">По кол-ву проигрываний</option>
                        <option value="duration">По длительности</option>
                    </select>
                    <button class="btn btn-secondary sort-order-btn" id="sort-order-btn" title="Порядок сортировки">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor" id="sort-order-icon">
                            <path d="M3 6h18v2H3V6zm0 5h12v2H3v-2zm0 5h6v2H3v-2z"/>
                        </svg>
                    </button>
                    <div class="view-toggle">
                        <button class="view-btn list-view-btn active" data-view="list" title="Список">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor">
                                <path d="M3 13h2v-2H3v2zm0 4h2v-2H3v2zm0-8h2V7H3v2zm4 4h14v-2H7v2zm0 4h14v-2H7v2zM7 7v2h14V7H7z"/>
                            </svg>
                        </button>
                        <button class="view-btn grid-view-btn" data-view="cards" title="Карточки">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor">
                                <path d="M4 8h4V4H4v4zm6 12h4v-4h-4v4zm-6 0h4v-4H4v4zm0-6h4v-4H4v4zm6 0h4v-4h-4v4zm6-10v4h4V4h-4zm-6 4h4V4h-4v4zm6 6h4v-4h-4v4zm0 6h4v-4h-4v4z"/>
                            </svg>
                        </button>
                    </div>
                </div>
            </div>

            <!-- Заголовок таблицы (только для вида списка) -->
            <div class="tracks-header" id="tracks-header">
                <div class="th-checkbox"></div>
                <div>#</div>
                <div></div>
                <div>Название</div>
                <div>Альбом</div>
                <div>Длительность</div>
            </div>

            <!-- Контейнер треков -->
            <div class="tracks-container" id="library">
                <div class="tracks-list">
                    <div class="loading">
                        <div class="spinner"></div>
                    </div>
                </div>
            </div>

            <!-- Пагинация -->
            <div class="pagination" id="pager"></div>
        </main>

        <!-- ========== ПАНЕЛЬ ПЛЕЕРА ========== -->
        <footer class="player">
            <!-- Информация о треке -->
            <div class="player-track-info">
                <img class="player-cover" id="now-cover" src="assets/img/plast.svg" alt="Обложка">
                <div class="player-details">
                    <div class="player-title" id="now-title">Выберите трек</div>
                    <div class="player-artist" id="now-artist">для воспроизведения</div>
                </div>
            </div>

            <!-- Контролы -->
            <div class="player-controls">
                <div class="control-buttons">
                    <button class="control-btn shuffle-btn" id="btn-shuffle" title="Перемешать (S)" aria-label="Перемешать">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor">
                            <path d="M10.59 9.17L5.41 4 4 5.41l5.17 5.17 1.42-1.41zM14.5 4l2.04 2.04L4 18.59 5.41 20 17.96 7.46 20 9.5V4h-5.5zm.33 9.41l-1.41 1.41 3.13 3.13L14.5 20H20v-5.5l-2.04 2.04-3.13-3.13z"/>
                        </svg>
                    </button>
                    <button class="control-btn prev-btn" id="btn-prev" title="Предыдущий (←)" aria-label="Предыдущий">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor">
                            <path d="M6 6h2v12H6zm3.5 6l8.5 6V6z"/>
                        </svg>
                    </button>
                    <button class="control-btn play-btn" id="btn-play" title="Воспроизвести (Space)" aria-label="Воспроизвести или поставить на паузу">
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="currentColor">
                            <polygon points="5,3 19,12 5,21"/>
                        </svg>
                    </button>
                    <button class="control-btn next-btn" id="btn-next" title="Следующий (→)" aria-label="Следующий трек">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor">
                            <path d="M6 18l8.5-6L6 6v12zM16 6v12h2V6h-2z"/>
                        </svg>
                    </button>
                    <button class="control-btn repeat-btn" id="btn-repeat" title="Повтор (R)" aria-label="Повтор">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor">
                            <path d="M7 7h10v3l4-4-4-4v3H5v6h2V7zm10 10H7v-3l-4 4 4 4v-3h12v-6h-2v4z"/>
                        </svg>
                    </button>
                </div>

                <div class="progress-container">
                    <span class="progress-time start" id="elapsed">0:00</span>
                    <div class="progress-bar" id="progress-bar">
                        <div class="progress-fill" id="progress-fill"></div>
                    </div>
                    <span class="progress-time end" id="duration">0:00</span>
                </div>
            </div>

            <!-- Дополнительно -->
            <div class="player-extras">
                <div class="volume-control">
                    <button class="control-btn volume-btn" id="btn-mute" title="Громкость (M)" aria-label="Громкость">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor">
                            <path d="M3 9v6h4l5 5V4L7 9H3zm13.5 3c0-1.77-1.02-3.29-2.5-4.03v8.05c1.48-.73 2.5-2.25 2.5-4.02zM14 3.23v2.06c2.89.86 5 3.54 5 6.71s-2.11 5.85-5 6.71v2.06c4.01-.91 7-4.49 7-8.77s-2.99-7.86-7-8.77z"/>
                        </svg>
                    </button>
                    <div class="volume-slider" id="volume-slider">
                        <div class="volume-fill" id="volume-fill" style="width: <?= (int)setting_get($db,'volume',80) ?>%"></div>
                    </div>
                </div>

                <div class="viz-wrapper" style="position:relative">
                    <button class="viz-toggle" id="viz-toggle" title="Визуализация">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor">
                            <path d="M4 9h4v11H4V9zm6-5h4v16h-4V4zm6 8h4v8h-4v-8z"/>
                        </svg>
                    </button>
                    <div class="viz-dropdown" id="viz-dropdown" style="display:none"></div>
                </div>
            </div>
        </footer>
    </div>

    <!-- ========== УВЕДОМЛЕНИЯ ========== -->
    <div id="notifications" class="notifications"></div>

    <!-- Контекстное меню перемешивания -->
    <div id="shuffle-context-menu" class="context-menu" style="display: none;">
        <div class="context-menu-item" data-mode="combined">🎯 Комбинированное (рекомендуется)</div>
        <div class="context-menu-item" data-mode="simple">🎲 Простое</div>
        <div class="context-menu-item" data-mode="smart">🧠 Умное</div>
        <div class="context-menu-item" data-mode="fair">⚖️ Справедливое</div>
        <div class="context-menu-item" data-mode="weighted">📊 Взвешенное</div>
        <div class="context-menu-item" data-mode="artist">🎤 По исполнителям</div>
    </div>

    <!-- ========== МОБИЛЬНЫЙ ПЛЕЕР ========== -->
    <div class="mobile-player" id="mobile-player" style="display: none;">
        <!-- Верхняя панель -->
        <div class="mobile-header">
            <button class="mobile-header-btn mobile-menu-btn" id="m-menu-btn" title="Меню">
                <svg viewBox="0 0 24 24" fill="currentColor">
                    <path d="M3 18h18v-2H3v2zm0-5h18v-2H3v2zm0-7v2h18V6H3z"/>
                </svg>
            </button>
            <button class="mobile-header-btn mobile-theme-btn" id="m-theme-btn" title="Тема">
                <svg viewBox="0 0 24 24" fill="currentColor">
                    <path d="M20 8.69V4h-4.69L12 .69 8.69 4H4v4.69L.69 12 4 15.31V20h4.69L12 23.31 15.31 20H20v-4.69L23.31 12 20 8.69zM12 18c-3.31 0-6-2.69-6-6s2.69-6 6-6 6 2.69 6 6-2.69 6-6 6zm0-10c-2.21 0-4 1.79-4 4s1.79 4 4 4 4-1.79 4-4-1.79-4-4-4z"/>
                </svg>
            </button>
        </div>

        <!-- Выпадающее меню -->
        <div class="mobile-menu" id="m-menu">
            <div class="mobile-menu-item mobile-shuffle-btn" data-m-section="library">
                <svg viewBox="0 0 24 24" fill="currentColor"><path d="M20 2H8c-1.1 0-2 .9-2 2v12c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2z"/></svg>
                <span>Библиотека</span>
            </div>
            <div class="mobile-menu-item mobile-tracks-btn" data-m-section="tracks">
                <svg viewBox="0 0 24 24" fill="currentColor"><path d="M3 13h2v-2H3v2zm0 4h2v-2H3v2zm0-8h2V7H3v2zm4 4h14v-2H7v2zm0 4h14v-2H7v2zM7 7v2h14V7H7z"/></svg>
                <span>Треки</span>
            </div>
            <div class="mobile-menu-item mobile-playlists-btn" data-m-section="playlists">
                <svg viewBox="0 0 24 24" fill="currentColor"><path d="M15 6H3v2h12V6zm0 4H3v2h12v-2zM3 16h8v-2H3v2zM17 6v8.18c-.31-.11-.65-.18-1-.18-1.66 0-3 1.34-3 3s1.34 3 3 3 3-1.34 3-3V8h3V6h-5z"/></svg>
                <span>Плейлисты</span>
            </div>
            <?php if (($user['role'] ?? '') === 'guest'): ?>
            <div class="mobile-menu-item" data-m-section="login">
                <svg viewBox="0 0 24 24" fill="currentColor"><path d="M10 17v-3H3v-4h7V7l5 5-5 5z"/></svg>
                <span>Вход для админа</span>
            </div>
            <?php endif; ?>
            <?php if (Auth::isAdmin()): ?>
            <div class="mobile-menu-item" data-m-section="admin">
                <svg viewBox="0 0 24 24" fill="currentColor"><path d="M19.14 12.94c.04-.31.06-.63.06-.94 0-.31-.02-.63-.06-.94l2.03-1.58c.18-.14.23-.41.12-.61l-1.92-3.32c-.12-.22-.37-.29-.59-.22l-2.39.96c-.5-.38-1.03-.7-1.62-.94l-.36-2.54c-.04-.24-.24-.41-.48-.41h-3.84c-.24 0-.43.17-.47.41l-.36 2.54c-.59.24-1.13.57-1.62.94l-2.39-.96c-.22-.08-.47 0-.59.22L2.74 8.87c-.12.21-.08.47.12.61l2.03 1.58c-.04.31-.06.63-.06.94s.02.63.06.94l-2.03 1.58c-.18.14-.23.41-.12.61l1.92 3.32c.12.22.37.29.59.22l2.39-.96c.5.38 1.03.7 1.62.94l.36 2.54c.05.24.24.41.48.41h3.84c.24 0 .44-.17.47-.41l.36-2.54c.59-.24 1.13-.56 1.62-.94l2.39.96c.22.08.47 0 .59-.22l1.92-3.32c.12-.22.07-.47-.12-.61l-2.01-1.58zM12 15.6c-1.98 0-3.6-1.62-3.6-3.6s1.62-3.6 3.6-3.6 3.6 1.62 3.6 3.6-1.62 3.6-3.6 3.6z"/></svg>
                <span>Админка</span>
            </div>
            <?php endif; ?>
        </div>

        <!-- Основной контент -->
        <div class="mobile-content">
            <img class="mobile-cover" id="m-cover" src="assets/img/plast.svg" alt="Обложка">
            <div class="mobile-track-info">
                <div class="mobile-track-title" id="m-title">Выберите трек</div>
                <div class="mobile-track-artist" id="m-artist">для воспроизведения</div>
            </div>
        </div>

        <!-- Нижняя панель -->
        <div class="mobile-controls">
            <div class="mobile-progress">
                <span class="mobile-progress-time start" id="m-elapsed">0:00</span>
                <div class="mobile-progress-bar" id="m-progress-bar">
                    <div class="mobile-progress-fill" id="m-progress-fill" style="width: 0%"></div>
                </div>
                <span class="mobile-progress-time end" id="m-duration">0:00</span>
            </div>
            <div class="mobile-buttons">
                <button class="mobile-btn mobile-shuffle-btn" id="m-shuffle" title="Перемешать">
                    <svg viewBox="0 0 24 24" fill="currentColor"><path d="M10.59 9.17L5.41 4 4 5.41l5.17 5.17 1.42-1.41zM14.5 4l2.04 2.04L4 18.59 5.41 20 17.96 7.46 20 9.5V4h-5.5zm.33 9.41l-1.41 1.41 3.13 3.13L14.5 20H20v-5.5l-2.04 2.04-3.13-3.13z"/></svg>
                </button>
                <button class="mobile-btn prev-btn" id="m-prev" title="Предыдущий">
                    <svg viewBox="0 0 24 24" fill="currentColor"><path d="M6 6h2v12H6zm3.5 6l8.5 6V6z"/></svg>
                </button>
                <button class="mobile-btn play-btn" id="m-play" title="Воспроизвести">
                    <svg viewBox="0 0 24 24" fill="currentColor"><polygon points="5,3 19,12 5,21"/></svg>
                </button>
                <button class="mobile-btn next-btn" id="m-next" title="Следующий">
                    <svg viewBox="0 0 24 24" fill="currentColor"><path d="M6 18l8.5-6L6 6v12zM16 6v12h2V6h-2z"/></svg>
                </button>
                <button class="mobile-btn mobile-repeat-btn" id="m-repeat" title="Повтор">
                    <svg viewBox="0 0 24 24" fill="currentColor"><path d="M7 7h10v3l4-4-4-4v3H5v6h2V7zm10 10H7v-3l-4 4 4 4v-3h12v-6h-2v4z"/></svg>
                </button>
            </div>
        </div>

        <!-- Модальное окно со списком треков -->
        <div class="mobile-tracks-modal" id="m-tracks-modal">
            <div class="mobile-tracks-header">
                <button class="mobile-header-btn mobile-tracks-close" id="m-tracks-close">
                    <svg viewBox="0 0 24 24" fill="currentColor"><path d="M19 6.41L17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z"/></svg>
                </button>
                <h3>Треки</h3>
                <div class="mobile-view-toggle">
                    <button class="mobile-view-btn mobile-list-view-btn active" data-m-view="list" title="Список">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor"><path d="M3 13h2v-2H3v2zm0 4h2v-2H3v2zm0-8h2V7H3v2zm4 4h14v-2H7v2zm0 4h14v-2H7v2zM7 7v2h14V7H7z"/></svg>
                    </button>
                    <button class="mobile-view-btn mobile-grid-view-btn" data-m-view="cards" title="Карточки">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor"><path d="M4 8h4V4H4v4zm6 12h4v-4h-4v4zm-6 0h4v-4H4v4zm0-6h4v-4H4v4zm6 0h4v-4h-4v4zm6-10v4h4V4h-4zm-6 4h4V4h-4v4zm6 6h4v-4h-4v4zm0 6h4v-4h-4v4z"/></svg>
                    </button>
                </div>
            </div>
            <div class="mobile-tracks-list" id="m-tracks-list"></div>
        </div>

        <!-- Модальное окно со списком плейлистов -->
        <div class="mobile-playlists-modal" id="m-playlists-modal">
            <div class="mobile-tracks-header">
                <button class="mobile-header-btn mobile-playlists-close" id="m-playlists-close">
                    <svg viewBox="0 0 24 24" fill="currentColor"><path d="M19 6.41L17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z"/></svg>
                </button>
                <h3>Плейлисты</h3>
            </div>
            <div class="mobile-playlists-list" id="m-playlists-list"></div>
        </div>
    </div>

    <!-- ========== МОДАЛЬНЫЕ ОКНА ========== -->
    <!-- Добавление в плейлист -->
    <div id="add-to-playlist-modal" class="modal-overlay">
        <div class="modal">
            <div class="modal-header">
                <h3 class="modal-title">Добавить в плейлист</h3>
                <button class="modal-close" data-close-modal>
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor">
                        <path d="M19 6.41L17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z"/>
                    </svg>
                </button>
            </div>
            <div class="playlist-select" id="playlist-select-list">
                <!-- Загружается динамически -->
            </div>
        </div>
    </div>

    <!-- ========== МОДАЛЬНОЕ ОКНО: ТЕКСТ ПЕСНИ ========== -->
    <div id="lyrics-modal" class="modal-overlay">
        <div class="modal" style="max-width:700px;max-height:85vh;">
            <div class="modal-header">
                <h3 class="modal-title">📝 Текст песни</h3>
                <button class="modal-close" data-close-modal>
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor">
                        <path d="M19 6.41L17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z"/>
                    </svg>
                </button>
            </div>
            <div id="lyrics-content" style="overflow-y:auto;max-height:60vh;">
                <div style="text-align:center;padding:40px;color:var(--text-muted)">
                    Выберите трек для отображения текста
                </div>
            </div>
            <div style="margin-top:16px;display:flex;gap:10px;flex-wrap:wrap;">
                <button type="button" class="btn btn-primary" id="lyrics-search-btn" style="display:none;">🔍 Найти текст</button>
                <button type="button" class="btn btn-secondary" id="lyrics-translate-btn" style="display:none;">🌐 Перевести</button>
                <button type="button" class="btn btn-danger" id="lyrics-clear-btn" style="display:none;">🗑️ Очистить</button>
            </div>
        </div>
    </div>

    <audio id="audio" preload="metadata"></audio>

    <?php
    // Конфиг приложения как JSON-блок данных (НЕ выполняемый JS) —
    // CSP-friendly под script-src 'self'. Парсится assets/js/bootstrap-data.js.
    $appConfig = [
        'user'          => $user,
        'page_size'     => $pageSize,
        'source'        => $sources ? (string)$sources[0]['id'] : '',
        'source_type'   => $sources ? $sources[0]['type'] : 'local',
        'default_view'  => $defaultView,
        'default_theme' => $defaultTheme,
        'default_vis'   => $defaultVis,
        'shuffle_mode'  => setting_get($db, 'shuffle_mode', 'combined'),
        'auto_shuffle'  => setting_get($db, 'auto_shuffle', '1'),
        'csrf_token'    => $_SESSION['csrf_token'] ?? '',
    ];
    ?>
    <!-- P1-fix XSS: JSON_HEX_TAG/AMP/APOS/QUOT экранируют <>&'" как \u00XX —
         безопасно внутри <script>, даже если значение содержит </script>. -->
    <script type="application/json" id="app-config"><?= json_encode($appConfig, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
    <?php
    // P1-7: prefer the Vite-built bundle in assets/dist/ if present, else
    // fall back to the legacy source files. The dist files are minified +
    // tree-shaken (~30–40% smaller). Run `npm run build` to produce them.
    $jsDist = static fn(string $name): string =>
        (is_file(__DIR__ . '/assets/dist/' . $name . '.js') ? 'assets/dist/' : 'assets/js/') . $name . '.js?v=' . time();
    ?>
    <script src="assets/js/auth-guard.js?v=<?= time() ?>"></script>
    <script src="assets/js/bootstrap-data.js?v=<?= time() ?>"></script>
    <script src="assets/js/visualizer-loader.js?v=<?= time() ?>"></script>
    <script src="assets/js/dialog.js?v=<?= time() ?>"></script>
    <script src="<?= $jsDist('player') ?>"></script>
    <script src="<?= $jsDist('remote') ?>"></script>
    <script src="<?= $jsDist('mobile') ?>"></script>
</body>
</html>
