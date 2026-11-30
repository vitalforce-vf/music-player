<?php
/**
 * GET /api/ping.php — lightweight session keep-alive.
 *
 * Вызывается фронтендом (player.js) каждые ~5 мин, чтобы продлить серверную
 * сессию: session_start() + запись $_SESSION сбрасывает mtime session-файла,
 * поэтому session.gc_maxlifetime не purg'нёт её, пока страница плеера открыта.
 *
 * Защищает от сценария «пауза > часа → сессия умерла → api/stream.php вернул
 * 401 → воспроизведение не возобновляется после паузы, приходится перезагружать
 * страницу и входить снова». Не зависит от хостинговых настроек gc_maxlifetime
 * (которые на shared-хостинге могут переопределять ini_set из auth.php).
 *
 * v7.97.11.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';

Auth::requireLogin(); // стартует сессию; guest-доступ OK (player без пароля)

// Обновляем last_ping — форсим write session-файла (сброс mtime → gc-таймер
// перезапущен). Даже без этой строки session_write_close() в конце запроса
// пишет файл, но явная запись гарантирует сброс mtime на любом handler'е.
$_SESSION['last_ping'] = time();

json_response(['success' => true, 'time' => time()]);
