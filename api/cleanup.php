<?php
/**
 * Database cleanup API (admin only).
 * POST /api/cleanup.php { what: history|covers|playlists|library }
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';

Auth::requireAdmin();
$db = Database::conn();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Method not allowed', 405);
}

if (!Csrf::verify()) json_error('CSRF', 419);

$what = $_POST['what'] ?? '';
$allowed = ['history', 'covers', 'playlists', 'library'];
if (!in_array($what, $allowed, true)) {
    json_error('Invalid what parameter', 400);
}

if ($what === 'library') {
    $db->exec('SET FOREIGN_KEY_CHECKS = 0');
}

try {
    switch ($what) {
        case 'history':
            $cnt = (int)$db->query("SELECT COUNT(*) FROM `play_history`")->fetchColumn();
            $db->exec("TRUNCATE TABLE `play_history`");
            $db->exec("UPDATE `tracks` SET `play_count` = 0, `last_played` = NULL");
            json_response(['success' => true, 'cleared' => $cnt, 'message' => "История очищена ($cnt записей)"]);
            break;

        case 'covers':
            $coversDir = __DIR__ . '/../uploads/covers';
            $filesCleared = 0;
            if (is_dir($coversDir)) {
                foreach (glob($coversDir . '/*.{jpg,png,webp}', GLOB_BRACE) as $f) {
                    if (is_file($f)) { @unlink($f); $filesCleared++; }
                }
            }
            $stmt = $db->query("UPDATE `tracks` SET `cover_hash` = NULL");
            $rowsAffected = $stmt->rowCount();
            json_response(['success' => true, 'cleared' => $filesCleared, 'rows' => $rowsAffected, 'message' => "Удалено $filesCleared файлов обложек, сброшено $rowsAffected записей"]);
            break;

        case 'playlists':
            $cnt = (int)$db->query("SELECT COUNT(*) FROM `playlists` WHERE `is_system` = 0")->fetchColumn();
            $db->exec("DELETE FROM `playlists` WHERE `is_system` = 0");
            json_response(['success' => true, 'cleared' => $cnt, 'message' => "Удалено $cnt пользовательских плейлистов"]);
            break;

        case 'library':
            $db->exec("TRUNCATE TABLE `play_history`");
            $db->exec("TRUNCATE TABLE `favorites`");
            $db->exec("TRUNCATE TABLE `playlist_tracks`");
            $db->exec("DELETE FROM `playlists` WHERE `is_system` = 0");
            $db->exec("TRUNCATE TABLE `tracks`");
            // P1-fix: TRUNCATE tracks с FK_CHECKS=0 обходит ON DELETE CASCADE —
            // очищаем lyrics явно, иначе остаются orphan-строки (track_id без трека),
            // которые могут воскресить устаревшие переводы при реcайкле track_id.
            $db->exec("TRUNCATE TABLE `lyrics`");
            $coversDir = __DIR__ . '/../uploads/covers';
            if (is_dir($coversDir)) {
                foreach (glob($coversDir . '/*.{jpg,png,webp}', GLOB_BRACE) as $f) {
                    if (is_file($f)) @unlink($f);
                }
            }
            $db->exec("UPDATE `scan_status` SET `state`='idle', `processed`=0, `total`=0, `current_file`=NULL, `started_at`=NULL, `finished_at`=NULL, `message`=NULL, `scan_type`=NULL WHERE `id`=1");
            json_response(['success' => true, 'message' => 'Библиотека полностью очищена']);
            break;
    }
} catch (Throwable $e) {
    // P1-fix: не течь SQL-внутренности (SQLSTATE/таблицы) клиенту — логируем, generic.
    Logger::error('cleanup', $e->getMessage(), ['what' => $what]);
    json_error('Ошибка очистки. Подробности записаны в журнал.', 500);
} finally {
    if ($what === 'library') {
        $db->exec('SET FOREIGN_KEY_CHECKS = 1');
    }
}

json_error('Unknown action', 400);
