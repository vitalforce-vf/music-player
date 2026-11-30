<?php

declare(strict_types=1);
/**
 * Миграция 004 — Индексы производительности + FULLTEXT-поиск (P2-1).
 *
 * Добавляет:
 *   - idx_tracks_play_count(play_count)        — сортировка frequent-плейлиста
 *   - idx_tracks_last_played(last_played)       — сортировка recent-плейлиста
 *   - idx_tracks_cover_hash(cover_hash)         — проверки наличия обложки
 *   - FULLTEXT(title, artist, album)            — поиск (MATCH ... AGAINST)
 *
 * API списка/поиска треков переключается с LIKE '%...%' на MATCH ... AGAINST
 * IN BOOLEAN MODE для запросов >= 3 символов, с LIKE-fallback для очень
 * коротких запросов (у MATCH минимальная длина слова ft_min_word_len,
 * по умолчанию 3 для InnoDB / 4 для MyISAM).
 */
return [
    'description' => 'Добавить индексы производительности + FULLTEXT(title, artist, album)',
    'up' => [
        "ALTER TABLE `tracks` ADD INDEX `idx_tracks_play_count`  (`play_count`)",
        "ALTER TABLE `tracks` ADD INDEX `idx_tracks_last_played` (`last_played`)",
        "ALTER TABLE `tracks` ADD INDEX `idx_tracks_cover_hash`  (`cover_hash`)",
        "ALTER TABLE `tracks` ADD FULLTEXT INDEX `ft_tracks_title_artist_album` (`title`, `artist`, `album`)",
    ],
    'down' => [
        "ALTER TABLE `tracks` DROP INDEX `ft_tracks_title_artist_album`",
        "ALTER TABLE `tracks` DROP INDEX `idx_tracks_cover_hash`",
        "ALTER TABLE `tracks` DROP INDEX `idx_tracks_last_played`",
        "ALTER TABLE `tracks` DROP INDEX `idx_tracks_play_count`",
    ],
];
