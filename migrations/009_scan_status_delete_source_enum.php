<?php

declare(strict_types=1);
/**
 * Миграция 009 — scan_status.scan_type ENUM += 'delete_source'.
 *
 * Удаление источника теперь асинхронно (bin/delete_source.php + includes/source_lib.php),
 * переиспользует scan_status как канал прогресса — как сканер. См. v7.97.0.
 * Раньше DELETE FROM sources шёл синхронно в HTTP-запросе; FK CASCADE удалял все
 * tracks + playlist_tracks/favorites/play_history/lyrics одним гигантским tx →
 * nginx/FPM 504 Gateway Time-out, хотя процесс в итоге завершался.
 */
return [
    'description' => "Расширить ENUM scan_status.scan_type значением 'delete_source'",
    'up' => [
        "ALTER TABLE `scan_status` MODIFY `scan_type` "
        . "ENUM('quick','full','covers','lyrics','delete_source') NULL DEFAULT NULL",
    ],
];
