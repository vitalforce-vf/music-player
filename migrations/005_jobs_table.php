<?php

declare(strict_types=1);
/**
 * Миграция 005 — таблица jobs для асинхронных тяжёлых операций (P3-2).
 *
 * Используется очередью задач (scan_library, fetch_lyrics, extract_cover).
 * CLI-воркер (bin/worker.php — будет подключён) забирает pending-строки через
 * `UPDATE ... SET status='running', worker_id=?, started_at=NOW() WHERE id=?
 * AND status='pending'` (атомарный claim) и помечает их finished/failed.
 */
return [
    'description' => 'Создать таблицу jobs для асинхронных тяжёлых операций (P3-2)',
    'up' => [
        "CREATE TABLE IF NOT EXISTS `jobs` (
            `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `type`        VARCHAR(64)  NOT NULL,
            `payload`     TEXT         NULL DEFAULT NULL,
            `status`      ENUM('pending','running','finished','failed') NOT NULL DEFAULT 'pending',
            `worker_id`   VARCHAR(128) NULL DEFAULT NULL,
            `attempts`    INT UNSIGNED NOT NULL DEFAULT 0,
            `max_attempts` TINYINT UNSIGNED NOT NULL DEFAULT 3,
            `result`      TEXT         NULL DEFAULT NULL,
            `error`       TEXT         NULL DEFAULT NULL,
            `created_at`  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `started_at`  TIMESTAMP    NULL DEFAULT NULL,
            `finished_at` TIMESTAMP    NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `idx_jobs_status_created` (`status`, `created_at`),
            KEY `idx_jobs_type_status`    (`type`, `status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ],
    'down' => [
        "DROP TABLE IF EXISTS `jobs`",
    ],
];
