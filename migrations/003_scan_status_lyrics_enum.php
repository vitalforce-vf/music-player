<?php

declare(strict_types=1);
/**
 * Миграция 003 — scan_status.scan_type ENUM включает 'lyrics'.
 *
 * Вынесено из api/scanner.php:40, где раньше в runtime делалось:
 *   ALTER TABLE `scan_status` MODIFY `scan_type`
 *     ENUM('quick','full','covers','lyrics') NULL DEFAULT NULL
 * на каждый POST к /api/scanner.php. Теперь — именованная миграция, применяемая один раз.
 */
return [
    'description' => "Расширить ENUM scan_status.scan_type значением 'lyrics'",
    'up' => [
        "ALTER TABLE `scan_status` MODIFY `scan_type` ENUM('quick','full','covers','lyrics') NULL DEFAULT NULL",
    ],
];
