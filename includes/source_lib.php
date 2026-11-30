<?php

declare(strict_types=1);
/**
 * Source library — асинхронное удаление источника (v7.97.0).
 *
 * Проблема: `DELETE FROM sources` синхронно в HTTP-запросе → FK CASCADE
 * (tracks.source_id → sources.id ON DELETE CASCADE, плюс playlist_tracks/
 * favorites/play_history/lyrics по tracks.id) удалял тысячи строк одним
 * гигантским InnoDB-tx → превышал nginx/FPM timeout (~60с) → 504 Gateway
 * Time-out. PHP/FPM при этом дорабатывал, и источник в итоге пропадал, но
 * пользователь видел 504 и думал, что «зависло / не работает».
 *
 * Решение: удаляем треки источника БАТЧАМИ по 500 (каждая партия — отдельный
 * auto-commit tx, не превышает timeout) с обновлением прогресса через ОТДЕЛЬНОЕ
 * соединение (freshConn, auto-commit) — poller (api/scanner.php GET) видит
 * updates мгновенно. Канал прогресса — scan_status (переиспользуем как сканер;
 * scan_type='delete_source'). В конце — DELETE sources + cleanup_cover_orphans
 * (файлы обложек не чистятся CASCADE, только БД-строки).
 *
 * Вызывается из bin/delete_source.php (фон) и sync-fallback в api/sources.php.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/scanner_lib.php';   // cleanup_cover_orphans()

/**
 * Асинхронно (с прогрессом в scan_status) удалить источник и все его треки.
 *
 * @param PDO  $db       основное соединение (auto-commit; батчи коммитят сами)
 * @param int  $sourceId id источника
 * @return array {deleted_tracks, source, orphan_covers}
 */
function delete_source_async(PDO $db, int $sourceId): array
{
    $coversDir = __DIR__ . '/../uploads/covers';

    // Имя источника для сообщений (до удаления).
    $st = $db->prepare("SELECT `name` FROM `sources` WHERE `id` = ?");
    $st->execute([$sourceId]);
    $name = (string)$st->fetchColumn();
    if ($name === '') {
        $name = '#' . $sourceId;
    }

    $total = (int)$db->query(
        "SELECT COUNT(*) FROM `tracks` WHERE `source_id` = " . (int)$sourceId
    )->fetchColumn();

    // Отдельное auto-commit соединение для прогресса — poller видит updates
    // мгновенно, не дожидаясь коммита основного соединения.
    $progressDb = Database::freshConn();

    $db->prepare(
        "UPDATE `scan_status`
            SET `state`='running', `scan_type`='delete_source', `processed`=0, `total`=?,
                `current_file`=NULL, `started_at`=NOW(), `finished_at`=NULL, `message`=?
          WHERE `id`=1"
    )->execute([
        $total,
        'Удаляем источник «' . $name . '»' . ($total ? ' и ' . $total . ' треков…' : '…'),
    ]);

    $delStmt       = $db->prepare("DELETE FROM `tracks` WHERE `source_id` = ? ORDER BY `id` LIMIT 500");
    $progressStmt  = $progressDb->prepare("UPDATE `scan_status` SET `processed` = ?, `message` = ? WHERE `id` = 1");

    $processed = 0;
    try {
        // Батчами по 500: каждая партия — отдельный tx (auto-commit), CASCADE
        // чистит playlist_tracks/favorites/play_history/lyrics для этих 500.
        while (true) {
            $delStmt->execute([$sourceId]);
            $n = $delStmt->rowCount();
            if ($n === 0) {
                break;
            }
            $processed += $n;
            $progressStmt->execute([
                $processed,
                'Удаляю треки: ' . $processed . '/' . ($total ?: $processed) . '…',
            ]);
            if ($n < 500) {
                break; // последняя (неполная) партия
            }
        }

        // Финал: удаляем сам источник. Все треки уже удалены батчами выше,
        // так что CASCADE здесь не сработает (или совсем чуть-чуть).
        $db->prepare("DELETE FROM `sources` WHERE `id` = ?")->execute([$sourceId]);

        // Orphan-обложки: файлы uploads/covers/<hash>.jpg удалённых треков.
        // Несколько треков могли делить один hash (общая обложка альбома) —
        // cleanup_cover_orphans удаляет только файлы, на которые не ссылается
        // ни одна строка tracks.cover_hash. Безопасно.
        $orphanCovers = 0;
        try {
            $orphanCovers = cleanup_cover_orphans($db, $coversDir);
        } catch (Throwable $e) {
            scan_log("delete_source_async: cleanup_cover_orphans error: " . $e->getMessage());
        }

        $msg = 'Источник «' . $name . '» удалён: ' . $processed . ' треков очищено'
             . ($orphanCovers ? ', ' . $orphanCovers . ' orphan-обложек удалено' : '') . '.';
        $db->prepare(
            "UPDATE `scan_status`
                SET `state`='finished', `processed`=?, `finished_at`=NOW(), `message`=?
              WHERE `id`=1"
        )->execute([$processed, $msg]);

        scan_log("delete_source_async: done, source=$sourceId, tracks=$processed, orphan_covers=$orphanCovers");

        return ['deleted_tracks' => $processed, 'source' => $name, 'orphan_covers' => $orphanCovers];
    } catch (Throwable $e) {
        // Отмечаем ошибку — фронтенд-поллер покажет её вместо вечного «running».
        $db->prepare(
            "UPDATE `scan_status`
                SET `state`='error', `finished_at`=NOW(), `message`=?
              WHERE `id`=1"
        )->execute(['Ошибка удаления источника: ' . substr($e->getMessage(), 0, 400)]);
        scan_log("delete_source_async: error, source=$sourceId, " . $e->getMessage());
        throw $e;
    }
}
