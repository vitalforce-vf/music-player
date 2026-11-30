<?php

declare(strict_types=1);
/**
 * Миграция 007 — уникальный ключ tracks по filepath (без source_id). Фикс дубликатов.
 *
 * Раньше: UNIQUE `uq_tracks_source_path` (source_id, filepath(500)).
 *   Допускал несколько строк на один filepath при разных source_id. Если один
 *   физический файл оказывался под двумя перекрывающимися источниками (source A
 *   = /opt/VF-1, source B = /opt/VF-1/Savage) — в tracks появлялись дубликаты,
 *   пользователь видел «два экземпляра песни». Это же раздувало total скана
 *   вдвое (4968 вместо 2264) и скан «застревал» на 58%.
 *
 * Теперь: UNIQUE `uq_tracks_filepath` (filepath(500)).
 *   ON DUPLICATE KEY UPDATE в сканере матчит по filepath независимо от source_id.
 *   source_id обновляется до текущего источника — если файл переехал под другой
 *   источник, строка корректно перепривязывается. Дубликаты невозможны на уровне
 *   схемы.
 *
 * Порядок применения:
 *   1. Схлопнуть существующие дубликаты по filepath (оставить MAX(id), перенести
 *      ссылки playlist_tracks / favorites / play_history / lyrics). Без этого
 *      ADD UNIQUE KEY упадёт на дублирующихся значениях.
 *   2. DROP старого ключа.
 *   3. ADD нового ключа.
 *
 * Идемпотентна: при повторном запуске дедуп находит 0 дубликатов, DROP молчит
 * если ключа нет (try/catch), ADD молчит если ключ уже есть.
 */
return [
    'description' => 'Уникальный ключ tracks.filepath (вместо source_id+filepath) — фикс дубликатов',
    'up' => function (PDO $db): array {
        $log = [];

        // 1. Дедуп существующих строк по filepath: оставить MAX(id), остальные удалить.
        $dupRows = $db->query(
            "SELECT `filepath`, COUNT(*) AS cnt
               FROM `tracks`
              GROUP BY `filepath`
             HAVING cnt > 1"
        )->fetchAll();

        $deleted = 0;
        if ($dupRows) {
            $selIds       = $db->prepare("SELECT `id` FROM `tracks` WHERE `filepath` = ? ORDER BY `id` DESC");
            $movePlaylist = $db->prepare("UPDATE IGNORE `playlist_tracks` SET `track_id` = ? WHERE `track_id` = ?");
            $delPlaylist  = $db->prepare("DELETE FROM `playlist_tracks` WHERE `track_id` = ?");
            $moveFavorite = $db->prepare("UPDATE IGNORE `favorites` SET `track_id` = ? WHERE `track_id` = ?");
            $delFavorite  = $db->prepare("DELETE FROM `favorites` WHERE `track_id` = ?");
            $moveHistory  = $db->prepare("UPDATE `play_history` SET `track_id` = ? WHERE `track_id` = ?");
            $moveLyrics   = $db->prepare("UPDATE `lyrics` SET `track_id` = ? WHERE `track_id` = ?");
            $delTrack     = $db->prepare("DELETE FROM `tracks` WHERE `id` = ?");

            foreach ($dupRows as $dup) {
                $selIds->execute([$dup['filepath']]);
                $ids = $selIds->fetchAll(PDO::FETCH_COLUMN);
                if (count($ids) < 2) continue;
                $keepId = (int)$ids[0];
                for ($i = 1, $n = count($ids); $i < $n; $i++) {
                    $oldId = (int)$ids[$i];
                    $movePlaylist->execute([$keepId, $oldId]);
                    $delPlaylist->execute([$oldId]);
                    $moveFavorite->execute([$keepId, $oldId]);
                    $delFavorite->execute([$oldId]);
                    $moveHistory->execute([$keepId, $oldId]);
                    $moveLyrics->execute([$keepId, $oldId]);
                    $delTrack->execute([$oldId]);
                    $deleted++;
                }
            }
            $log[] = "dedup: removed $deleted duplicate track rows (kept MAX(id) per filepath)";
        } else {
            $log[] = 'dedup: no duplicate filepaths found';
        }

        // 2. Сменить уникальный ключ.
        try {
            $db->exec("ALTER TABLE `tracks` DROP INDEX `uq_tracks_source_path`");
            $log[] = 'dropped uq_tracks_source_path(source_id, filepath(500))';
        } catch (Throwable $e) {
            $log[] = 'warn drop uq_tracks_source_path: ' . substr($e->getMessage(), 0, 120);
        }
        try {
            $db->exec("ALTER TABLE `tracks` ADD UNIQUE KEY `uq_tracks_filepath` (`filepath`(500))");
            $log[] = 'added uq_tracks_filepath(filepath(500))';
        } catch (Throwable $e) {
            $log[] = 'warn add uq_tracks_filepath: ' . substr($e->getMessage(), 0, 120);
        }

        return $log;
    },
    'down' => function (PDO $db): array {
        $log = [];
        try {
            $db->exec("ALTER TABLE `tracks` DROP INDEX `uq_tracks_filepath`");
            $log[] = 'dropped uq_tracks_filepath';
        } catch (Throwable $e) {
            $log[] = 'warn: ' . substr($e->getMessage(), 0, 120);
        }
        try {
            $db->exec("ALTER TABLE `tracks` ADD UNIQUE KEY `uq_tracks_source_path` (`source_id`,`filepath`(500))");
            $log[] = 'restored uq_tracks_source_path(source_id, filepath(500))';
        } catch (Throwable $e) {
            $log[] = 'warn: ' . substr($e->getMessage(), 0, 120);
        }
        return $log;
    },
];
