<?php
/**
 * Audio stream endpoint.
 *
 * GET /api/stream.php?id=<track_id>
 *
 * - Authorization required.
 * - Looks up the file by track ID, ensures path stays within source.path.
 * - Supports HTTP Range for seeking.
 * - Never reveals raw disk paths.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';

Auth::requireLogin();
$db = Database::conn();

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) { http_response_code(400); die('Bad request'); }

$stmt = $db->prepare(
    "SELECT t.`filepath`, t.`file_size`, t.`codec`, s.`path` AS source_path
       FROM `tracks` t
       JOIN `sources` s ON s.`id` = t.`source_id`
      WHERE t.`id` = ?"
);
$stmt->execute([$id]);
$row = $stmt->fetch();
if (!$row) { http_response_code(404); die('Not found'); }

// Path safety: must live under source_path
$realPath = realpath($row['filepath']);
$basePath = realpath($row['source_path']);
if ($realPath === false || $basePath === false ||
    strpos($realPath, $basePath . DIRECTORY_SEPARATOR) !== 0) {
    http_response_code(403);
    die('Forbidden');
}

if (!is_file($realPath) || !is_readable($realPath)) {
    http_response_code(404);
    die('File not readable');
}

$size = $row['file_size'] ?: filesize($realPath);
$ext  = strtolower(pathinfo($realPath, PATHINFO_EXTENSION));
$mime = match ($ext) {
    'mp3'  => 'audio/mpeg',
    'flac' => 'audio/flac',
    'wav'  => 'audio/wav',
    'ogg'  => 'audio/ogg',
    'opus' => 'audio/ogg',
    'm4a'  => 'audio/mp4',
    'aac'  => 'audio/aac',
    default => 'application/octet-stream',
};

// ---- Range support ----
$start = 0;
$end   = $size - 1;
$rangeHeader = $_SERVER['HTTP_RANGE'] ?? '';
if (preg_match('/^bytes=(\d+)-(\d*)$/', $rangeHeader, $m)) {
    $start = (int)$m[1];
    if ($m[2] !== '') $end = (int)$m[2];
    if ($start > $end || $start >= $size) {
        http_response_code(416);
        header("Content-Range: bytes */$size");
        exit;
    }
    http_response_code(206);
    header("Content-Range: bytes $start-$end/$size");
} else {
    http_response_code(200);
}
$length = $end - $start + 1;

header("Content-Type: $mime");
header("Content-Length: $length");
header("Accept-Ranges: bytes");
header("Cache-Control: private, no-store");
// Allow crossorigin for Web Audio API (visualizer)
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Range");
// Prevent exposing path
header_remove('X-Powered-By');

// Stream
// Важно: отключаем любые output buffers, иначе Content-Length может
// не совпасть с реально отправленным числом байт (=> ERR_CONTENT_LENGTH_MISMATCH).
while (ob_get_level() > 0) { ob_end_clean(); }

$fp = fopen($realPath, 'rb');
if ($fp === false) {
    http_response_code(500);
    exit('Cannot open file');
}
// P2-fix: try/finally гарантирует fclose даже при ошибке/исключении в цикле стриминга.
try {
    fseek($fp, $start);
    $remaining = $length;
    while ($remaining > 0 && !feof($fp)) {
        $chunk = (int)min(64 * 1024, $remaining);
        $data = fread($fp, $chunk);
        if ($data === false || $data === '') {
            // ошибка чтения или неожиданный EOF — выходим, чтобы не зациклиться
            break;
        }
        $sent = strlen($data);
        echo $data;
        flush();
        $remaining -= $sent;  // реально отправленное количество, а не запрошенное
    }
} finally {
    fclose($fp);
}
