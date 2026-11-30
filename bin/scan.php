#!/usr/bin/env php
<?php
/**
 * CLI scanner — for large libraries or cron.
 * Launched in background by api/scanner.php via exec().
 *
 * Usage:
 *   php bin/scan.php quick|full|covers
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/scanner_lib.php';

$type = $argv[1] ?? '';
if (!in_array($type, ['quick','full','covers','lyrics'], true)) {
    fwrite(STDERR, "Usage: php bin/scan.php quick|full|covers|lyrics\n");
    exit(1);
}

// Allow unlimited time and memory for big libraries
@set_time_limit(0);
@ini_set('memory_limit', '512M');

try {
    $db = Database::conn();
} catch (Throwable $e) {
    fwrite(STDERR, "DB connection failed: " . $e->getMessage() . "\n");
    scan_log("CLI scan: DB error: " . $e->getMessage());
    // Try to mark scan_status as error
    try {
        $db2 = Database::conn();
        $db2->prepare("UPDATE `scan_status` SET `state`='error', `finished_at`=NOW(), `message`=? WHERE `id`=1")
            ->execute(['DB error: ' . substr($e->getMessage(), 0, 400)]);
    } catch (Throwable $e2) {}
    exit(3);
}

$db->prepare(
    "UPDATE `scan_status`
        SET `state`='running', `scan_type`=?, `processed`=0, `total`=0,
            `current_file`=NULL, `started_at`=NOW(), `finished_at`=NULL, `message`=NULL
      WHERE `id`=1"
)->execute([$type]);

fwrite(STDOUT, "Starting $type scan...\n");
scan_log("CLI scan started: $type (PID " . getmypid() . ")");

try {
    $count = run_scan($db, $type);
    // run_scan() already set scan_status with detailed message via scan_log
    // Only update if state is still 'running' (run_scan didn't set finished)
    $st = $db->query("SELECT `state`, `message` FROM `scan_status` WHERE `id` = 1")->fetch();
    if ($st['state'] !== 'finished' && $st['state'] !== 'error') {
        $db->prepare(
            "UPDATE `scan_status`
                SET `state`='finished', `finished_at`=NOW(), `message`=?
              WHERE `id`=1"
        )->execute(["Готово. Обработано $count файлов."]);
    }
    fwrite(STDOUT, "Done. Processed $count files.\n");
    scan_log("CLI scan finished: $count files");
    exit(0);
} catch (Throwable $e) {
    $db->prepare(
        "UPDATE `scan_status`
            SET `state`='error', `finished_at`=NOW(), `message`=?
          WHERE `id`=1"
    )->execute([substr($e->getMessage(), 0, 500)]);
    fwrite(STDERR, "Error: " . $e->getMessage() . "\n");
    scan_log("CLI scan error: " . $e->getMessage());
    exit(2);
}
