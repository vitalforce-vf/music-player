#!/usr/bin/env php
<?php
/**
 * bin/worker.php — воркер очереди задач, заготовка (P3-2).
 *
 * Забирает pending-строки из таблицы `jobs` и диспетчеризует их в обработчики
 * тяжёлых операций (scan_library, fetch_lyrics, extract_cover).
 *
 * Использование:
 *   php bin/worker.php              # обработать одну задачу и выйти (cron-режим)
 *   php bin/worker.php --loop       # обрабатывать задачи бесконечно (systemd-режим)
 *
 * Статус: ЗАГОТОВКА — диспетчер подключён, но тяжёлые операции всё ещё
 * выполняются синхронно через api/scanner.php. Миграция их в очередь —
 * follow-up; см. docs/P3-ROADMAP.md.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/logger.php';

$loop = in_array('--loop', $argv, true);
$workerId = gethostname() . ':' . getmypid();

function claim_job(PDO $db, string $workerId): ?array
{
    // Atomic claim: only one worker can transition a pending job to running.
    $db->beginTransaction();
    try {
        $row = $db->query(
            "SELECT * FROM `jobs`
              WHERE `status` = 'pending' AND `attempts` < `max_attempts`
              ORDER BY `created_at` ASC
              LIMIT 1
              FOR UPDATE SKIP LOCKED"
        )->fetch();
        if (!$row) {
            $db->rollBack();
            return null;
        }
        $db->prepare(
            "UPDATE `jobs`
                SET `status` = 'running',
                    `worker_id` = ?,
                    `started_at` = NOW(),
                    `attempts` = `attempts` + 1
              WHERE `id` = ?"
        )->execute([$workerId, $row['id']]);
        $db->commit();
        return $row;
    } catch (Throwable $e) {
        $db->rollBack();
        Logger::error('worker', 'claim failed: ' . $e->getMessage());
        return null;
    }
}

function dispatch(PDO $db, array $job): void
{
    Logger::info('worker', "dispatching job {$job['id']} type={$job['type']}", ['worker' => $job['worker_id']]);
    try {
        $payload = json_decode((string)$job['payload'], true) ?: [];
        $result = null;

        switch ($job['type']) {
            case 'scan_library':
                require_once __DIR__ . '/../includes/scanner_lib.php';
                $type = $payload['scan_type'] ?? 'quick';
                $count = run_scan($db, $type);
                $result = json_encode(['processed' => $count]);
                break;

            case 'fetch_lyrics':
                require_once __DIR__ . '/../includes/lyrics_sources.php';
                $text = fetch_lyrics_from_apis($payload['artist'] ?? '', $payload['title'] ?? '');
                $result = json_encode(['found' => $text !== null]);
                break;

            case 'extract_cover':
                require_once __DIR__ . '/../includes/scanner_lib.php';
                $hash = extract_cover($payload['filepath'] ?? '', null);
                $result = json_encode(['cover_hash' => $hash]);
                break;

            default:
                throw new RuntimeException("Unknown job type: {$job['type']}");
        }

        $db->prepare(
            "UPDATE `jobs`
                SET `status` = 'finished', `result` = ?, `finished_at` = NOW()
              WHERE `id` = ?"
        )->execute([$result, $job['id']]);
        Logger::info('worker', "job {$job['id']} finished");
    } catch (Throwable $e) {
        $retry = ($job['attempts'] < $job['max_attempts']);
        $db->prepare(
            "UPDATE `jobs`
                SET `status` = ?, `error` = ?, `finished_at` = " . ($retry ? 'NULL' : 'NOW()') . "
              WHERE `id` = ?"
        )->execute([$retry ? 'pending' : 'failed', substr($e->getMessage(), 0, 2000), $job['id']]);
        Logger::error('worker', "job {$job['id']} " . ($retry ? 'will retry' : 'FAILED') . ': ' . $e->getMessage());
    }
}

do {
    try {
        $db = Database::conn();
    } catch (Throwable $e) {
        fwrite(STDERR, "DB connection failed: " . $e->getMessage() . "\n");
        exit(1);
    }
    $job = claim_job($db, $workerId);
    if ($job) {
        dispatch($db, $job);
    } elseif (!$loop) {
        fwrite(STDOUT, "No pending jobs.\n");
        exit(0);
    } else {
        sleep(2); // idle poll interval
    }
} while ($loop);
