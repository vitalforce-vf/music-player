<?php
/**
 * Scan log API.
 * GET  /api/scan_log.php            — last 50 lines of data/scan.log.
 * POST /api/scan_log.php?action=clear — truncate data/scan.log (admin, CSRF).
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';

Auth::requireAdmin();

$logFile = __DIR__ . '/../data/scan.log';

// POST — очистка лога
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Csrf::verify()) json_error('CSRF-токен недействителен', 419);
    $action = (string)($_POST['action'] ?? '');
    if ($action !== 'clear') json_error('Неизвестное действие', 400);

    if (is_file($logFile)) {
        // Обнуляем файл (не удаляем — чтобы сканер мог продолжить дописывать
        // без проверки существования файла). ftruncate+r+ атомарнее, чем unlink.
        $f = @fopen($logFile, 'r+');
        if ($f === false) json_error('Не удалось открыть лог-файл', 500);
        ftruncate($f, 0);
        fflush($f);
        fclose($f);
    }
    json_response(['success' => true, 'log' => '(лог очищен)']);
}

// GET — последние 50 строк
if (!is_file($logFile)) {
    json_response(['success' => true, 'log' => '(лог пуст)']);
}

// P2-fix: tail-чтение — не грузим весь лог (до 10 МиБ) в память.
// Читаем до 64 КиБ с конца, берём последние 50 строк.
$tail = '(лог пуст или недоступен)';
if (is_file($logFile) && is_readable($logFile)) {
    $fp = @fopen($logFile, 'rb');
    if ($fp) {
        try {
            $size = filesize($logFile);
            if ($size > 0) {
                $maxRead = min($size, 64 * 1024);
                fseek($fp, $size - $maxRead);
                $raw = fread($fp, $maxRead);
                $lines = explode("\n", rtrim((string)$raw));
                $tail = implode("\n", array_slice($lines, -50));
            }
        } finally {
            fclose($fp);
        }
    }
}

json_response(['success' => true, 'log' => $tail]);
