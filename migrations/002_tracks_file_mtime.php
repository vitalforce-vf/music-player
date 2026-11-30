<?php

declare(strict_types=1);
/**
 * Миграция 002 — колонка tracks.file_mtime.
 *
 * Вынесено из scanner_lib.php:57, где раньше делалось:
 *   $db->exec("ALTER TABLE `tracks` ADD COLUMN `file_mtime` BIGINT NULL DEFAULT NULL");
 * на каждом скане в runtime. Теперь — именованная миграция, применяемая один раз.
 *
 * Используется сканером для скипа неизменённых файлов (mtime + size совпадают).
 */
return [
    'description' => 'Добавить tracks.file_mtime BIGINT для детекции скипа при quick-scan',
    'up' => [
        "ALTER TABLE `tracks` ADD COLUMN `file_mtime` BIGINT NULL DEFAULT NULL",
    ],
    'down' => [
        "ALTER TABLE `tracks` DROP COLUMN `file_mtime`",
    ],
];
