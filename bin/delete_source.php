#!/usr/bin/env php
<?php
/**
 * CLI worker — асинхронное удаление источника.
 * Запускается в фоне из api/sources.php (DELETE) через exec(), по образцу
 * bin/scan.php. Переиспользует scan_status как канал прогресса. v7.97.0.
 *
 * Usage: php bin/delete_source.php <source_id>
 *
 * Зачем фон: удаление источника с тысячами треков синхронно в HTTP-запросе
 * превышало nginx/FPM timeout (FK CASCADE одним tx) → 504. В CLI-режиме нет
 * web-timeout, прогресс пишется через freshConn — poller видит updates.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/scanner_lib.php';   // cleanup_cover_orphans(), scan_log()
require_once __DIR__ . '/../includes/source_lib.php';    // delete_source_async()

$id = (int)($argv[1] ?? 0);
if ($id <= 0) {
    fwrite(STDERR, "Usage: php bin/delete_source.php <source_id>\n");
    exit(1);
}

// Без web-timeout, память — для больших библиотек.
@set_time_limit(0);
@ini_set('memory_limit', '512M');

try {
    $db = Database::conn();
} catch (Throwable $e) {
    fwrite(STDERR, "DB connection failed: " . $e->getMessage() . "\n");
    // Пытаемся отметить ошибку в scan_status, чтобы фронтенд не висел на «running».
    try {
        $db2 = Database::conn();
        $db2->prepare("UPDATE `scan_status` SET `state`='error', `finished_at`=NOW(), `message`=? WHERE `id`=1")
            ->execute(['DB error: ' . substr($e->getMessage(), 0, 400)]);
    } catch (Throwable $e2) {}
    exit(3);
}

fwrite(STDOUT, "Starting source deletion: id=$id (PID " . getmypid() . ")\n");
scan_log("CLI delete_source started: id=$id (PID " . getmypid() . ")");

try {
    $res = delete_source_async($db, $id);
    fwrite(STDOUT, "Done: deleted " . $res['deleted_tracks'] . " tracks of source «" . $res['source'] . "»\n");
    scan_log("CLI delete_source finished: id=$id, tracks=" . $res['deleted_tracks']);
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, "Error: " . $e->getMessage() . "\n");
    scan_log("CLI delete_source error: id=$id, " . $e->getMessage());
    exit(2);
}
