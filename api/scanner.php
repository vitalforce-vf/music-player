<?php
/**
 * Scanner API.
 *
 * GET  — status (reads scan_status table)
 * POST — start {scan_type=quick|full|covers} | stop | reset
 *
 * Scanning runs ASYNCHRONOUSLY in a background PHP process (bin/scan.php),
 * so the HTTP request returns immediately. Progress is polled via GET.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
// scanner_lib.php is loaded only when needed (in fallback/lyrics sections below)

Auth::requireAdmin();
$db = Database::conn();

// -------- GET: status --------
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $st = $db->query("SELECT * FROM `scan_status` WHERE `id` = 1")->fetch();
    $sources = $db->query("SELECT `id`,`name`,`path`,`type` FROM `sources` WHERE `is_active` = 1")->fetchAll();
    json_response(['success' => true, 'data' => $st, 'sources' => $sources]);
}

// -------- POST: actions --------
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Method not allowed', 405);
}

if (!Csrf::verify()) json_error('CSRF', 419);
session_write_close(); // Release session lock so GET polling works during sync scan

// scan_status.scan_type ENUM теперь включает 'lyrics' через миграцию 003 (P1-1).
// Никакого runtime ALTER TABLE здесь больше нет.

$action = $_POST['action'] ?? '';

// -------- stop --------
if ($action === 'stop') {
    $db->prepare("UPDATE `scan_status` SET `state` = 'stopping' WHERE `id` = 1")->execute();
    scan_log("Scan stop requested");
    json_response(['success' => true]);
}

// -------- reset --------
if ($action === 'reset') {
    $db->prepare(
        "UPDATE `scan_status`
            SET `state`='idle', `scan_type`=NULL, `processed`=0, `total`=0,
                `current_file`=NULL, `started_at`=NULL, `finished_at`=NULL,
                `message`='Состояние сброшено вручную'
          WHERE `id`=1"
    )->execute();
    scan_log("Scan state reset to idle by user");
    json_response(['success' => true]);
}

if ($action !== 'start') json_error('action', 400);

// -------- start --------
$type = $_POST['scan_type'] ?? 'quick';
if (!in_array($type, ['quick','full','covers','lyrics'], true)) json_error('scan_type', 400);

$st = $db->query("SELECT `state` FROM `scan_status` WHERE `id` = 1")->fetchColumn();
if ($st === 'running') json_error('Сканирование уже идёт', 409);

// Mark as running
$db->prepare(
    "UPDATE `scan_status`
        SET `state`='running', `scan_type`=?, `processed`=0, `total`=0,
            `current_file`=NULL, `started_at`=NOW(), `finished_at`=NULL,
            `message`='Запуск фонового процесса...'
      WHERE `id`=1"
)->execute([$type]);

scan_log("Scan start requested: $type (async)");

// Lyrics scan: запускается через async background-процесс (bin/scan.php) как
// и остальные типы. РАНЕЕ был sync-спецслучай — но lyrics fetch делает HTTP
// запросы к 9 источникам по 5-10с каждый, и один трек мог занять до 90с.
// В HTTP-запросе это превышало FPM/nginx timeout (30-60с) → процесс убивался
// на середине батча, scan_status оставался 'running' навсегда → «не работает».
// CLI-режим (PHP_SAPI==='cli' внутри run_lyrics_scan) не имеет web-timeout и
// обрабатывает ВСЕ треки за один запуск, обновляя прогресс через freshConn.
// Синхронный fallback ниже (когда exec() отключён) использует мелкие батчи.

// All scan types (quick|full|covers|lyrics) — try async (background process)
$phpBin   = PHP_BINARY ?: 'php';
if (!is_executable($phpBin) || stripos($phpBin, 'apache') !== false || stripos($phpBin, 'php-fpm') !== false) {
    $candidates = ['/usr/bin/php', '/usr/bin/php8.1', '/usr/bin/php8.2', '/usr/bin/php8.3', '/usr/local/bin/php', '/opt/php/bin/php'];
    foreach ($candidates as $c) {
        if (is_executable($c)) { $phpBin = $c; break; }
    }
}

$script   = escapeshellarg(__DIR__ . '/../bin/scan.php');
$typeArg  = escapeshellarg($type);
$logFile  = escapeshellarg(__DIR__ . '/../data/scan_bg.log');
$phpArg   = escapeshellarg($phpBin);

scan_log("Scan exec: PHP binary = $phpBin (executable: " . (is_executable($phpBin) ? 'yes' : 'no') . ")");

$cmd = "nohup $phpArg $script $typeArg > $logFile 2>&1 &";
if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
    $cmd = "start /B $phpArg $script $typeArg > $logFile 2>&1";
}

$output = [];
$returnCode = 0;
$execDisabled = in_array('exec', array_map('trim', explode(',', ini_get('disable_functions'))), true);
if ($execDisabled) {
    scan_log("Scan exec: exec() is disabled — falling back to synchronous");
} else {
    @exec($cmd, $output, $returnCode);
    scan_log("Scan exec: return code = $returnCode");
}

$needFallback = $execDisabled || ($returnCode !== 0);

if ($needFallback) {
    scan_log("Scan: falling back to synchronous");
    require_once __DIR__ . '/../includes/scanner_lib.php';
    try {
        @set_time_limit(0);
        @ini_set('memory_limit', '512M');
        $count = run_scan($db, $type);
        // run_scan() already set scan_status with detailed message
        scan_log("Scan finished (sync): $count files");
        json_response(['success' => true, 'processed' => $count, 'mode' => 'sync']);
    } catch (Throwable $e) {
        $db->prepare("UPDATE `scan_status` SET `state`='error', `finished_at`=NOW(), `message`=? WHERE `id`=1")
           ->execute([substr($e->getMessage(), 0, 500)]);
        scan_log("Scan error (sync): " . $e->getMessage());
        json_error('Scan failed: ' . $e->getMessage(), 500);
    }
}

json_response([
    'success' => true,
    'message' => 'Сканирование запущено в фоновом режиме',
    'scan_type' => $type,
]);
