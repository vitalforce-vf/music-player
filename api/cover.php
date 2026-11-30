<?php
/**
 * Cover serving endpoint.
 *
 * GET /api/cover.php?id=<track_id>
 * GET /api/cover.php?hash=<cover_hash>
 * GET /api/cover.php?id=<track_id>&size=120  (server-side resize via GD)
 *
 * - Authorization required.
 * - Streams cached cover from uploads/covers/.
 * - Supports Cache-Control + ETag + Last-Modified + If-Modified-Since.
 * - Server-side resize for thumbnails (less bandwidth).
 * - SVG placeholder (vinyl) when no cover.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';

Auth::requireLogin();

$id   = (int)($_GET['id']   ?? 0);
$hash = $_GET['hash'] ?? '';
$size = (int)($_GET['size'] ?? 0);

// ---------- Resolve hash ----------
if ($id > 0) {
    try {
        $db = Database::conn();
        $stmt = $db->prepare("SELECT `cover_hash` FROM `tracks` WHERE `id` = ?");
        $stmt->execute([$id]);
        $hash = (string)$stmt->fetchColumn();
    } catch (Throwable $e) {
        $hash = '';
    }
}

// Validate hash — must be 32-char hex (md5) or empty
if ($hash !== '' && !preg_match('/^[a-f0-9]{32}$/', $hash)) {
    $hash = '';
}

if ($hash === '') {
    servePlaceholder();
}

// ---------- Find cover file ----------
$coversDir = __DIR__ . '/../uploads/covers';
if (!is_dir($coversDir)) {
    servePlaceholder();
}

$coverPath = null;
foreach (['jpg', 'png', 'webp'] as $ext) {
    $p = $coversDir . '/' . $hash . '.' . $ext;
    if (is_file($p) && filesize($p) > 100) {
        $coverPath = $p;
        break;
    }
}

if (!$coverPath) {
    // Also try .jpg only (most common)
    $p = $coversDir . '/' . $hash . '.jpg';
    if (is_file($p) && filesize($p) > 100) {
        $coverPath = $p;
    }
}

if (!$coverPath) {
    servePlaceholder();
}

// ---------- Caching headers (30 days) ----------
$cacheTime = 30 * 24 * 60 * 60;
header('Cache-Control: public, max-age=' . $cacheTime);
header('Expires: ' . gmdate('D, d M Y H:i:s', time() + $cacheTime) . ' GMT');

$fileTime = filemtime($coverPath);
$etag = '"' . md5($fileTime . '|' . $hash . '|' . $size) . '"';

header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $fileTime) . ' GMT');
header('ETag: ' . $etag);

// Check browser cache — return 304 if not modified
$ifModified = isset($_SERVER['HTTP_IF_MODIFIED_SINCE']) ? strtotime($_SERVER['HTTP_IF_MODIFIED_SINCE']) : false;
$ifNoneMatch = isset($_SERVER['HTTP_IF_NONE_MATCH']) ? trim($_SERVER['HTTP_IF_NONE_MATCH'], '"') : '';

if (($ifModified && $ifModified >= $fileTime) || $ifNoneMatch === trim($etag, '"')) {
    http_response_code(304);
    exit;
}

// ---------- Serve image ----------
if ($size > 0 && $size < 500) {
    // Server-side resize via GD (smaller payload for thumbnails)
    serveResized($coverPath, $size);
} else {
    // Serve original
    $ext = strtolower(pathinfo($coverPath, PATHINFO_EXTENSION));
    $mime = ($ext === 'png') ? 'image/png' : (($ext === 'webp') ? 'image/webp' : 'image/jpeg');
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($coverPath));
    readfile($coverPath);
}
exit;

// ============================================================
//  Functions
// ============================================================

/**
 * Serve SVG vinyl placeholder when no cover available.
 */
function servePlaceholder(): void
{
    $cacheTime = 86400; // 1 day
    header('Content-Type: image/svg+xml');
    header('Cache-Control: public, max-age=' . $cacheTime);
    header('Expires: ' . gmdate('D, d M Y H:i:s', time() + $cacheTime) . ' GMT');

    echo '<svg xmlns="http://www.w3.org/2000/svg" width="300" height="300" viewBox="0 0 300 300">'
       . '<defs>'
       . '<radialGradient id="v" cx="50%" cy="50%" r="50%">'
       . '<stop offset="0%" stop-color="#1a1a1a"/>'
       . '<stop offset="40%" stop-color="#0a0a0a"/>'
       . '<stop offset="100%" stop-color="#000"/>'
       . '</radialGradient>'
       . '<radialGradient id="l" cx="50%" cy="50%" r="50%">'
       . '<stop offset="0%" stop-color="#e94560"/>'
       . '<stop offset="80%" stop-color="#c81e3a"/>'
       . '<stop offset="100%" stop-color="#9a182d"/>'
       . '</radialGradient>'
       . '</defs>'
       . '<circle cx="150" cy="150" r="150" fill="url(#v)"/>'
       . '<circle cx="150" cy="150" r="140" fill="none" stroke="#222" stroke-width="0.5"/>'
       . '<circle cx="150" cy="150" r="125" fill="none" stroke="#1f1f1f" stroke-width="0.5"/>'
       . '<circle cx="150" cy="150" r="110" fill="none" stroke="#222" stroke-width="0.5"/>'
       . '<circle cx="150" cy="150" r="95" fill="none" stroke="#1f1f1f" stroke-width="0.5"/>'
       . '<circle cx="150" cy="150" r="80" fill="none" stroke="#222" stroke-width="0.5"/>'
       . '<circle cx="150" cy="150" r="65" fill="none" stroke="#1f1f1f" stroke-width="0.5"/>'
       . '<circle cx="150" cy="150" r="50" fill="url(#l)"/>'
       . '<path d="M165 130 L165 165 Q165 175 155 175 Q145 175 145 165 Q145 155 155 155 Q160 155 165 158 L165 135 L155 138 L155 170" fill="white" opacity="0.9"/>'
       . '<circle cx="150" cy="150" r="6" fill="#000"/>'
       . '<circle cx="150" cy="150" r="3" fill="#1a1a1a"/>'
       . '</svg>';
    exit;
}

/**
 * Server-side resize via PHP GD extension.
 * Serves a smaller JPEG for thumbnails.
 */
function serveResized(string $path, int $size): void
{
    if (!function_exists('imagecreatefromjpeg')) {
        // GD not available — serve original
        header('Content-Type: image/jpeg');
        header('Content-Length: ' . filesize($path));
        readfile($path);
        return;
    }

    $info = @getimagesize($path);
    if (!$info) {
        header('Content-Type: image/jpeg');
        readfile($path);
        return;
    }

    $origW = $info[0];
    $origH = $info[1];

    // If image is already small enough — serve original
    if ($origW <= $size && $origH <= $size) {
        header('Content-Type: ' . $info['mime']);
        header('Content-Length: ' . filesize($path));
        readfile($path);
        return;
    }

    // Load source image (support jpeg/png/webp)
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    switch ($ext) {
        case 'png':  $src = @imagecreatefrompng($path); break;
        case 'webp': $src = function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false; break;
        default:     $src = @imagecreatefromjpeg($path); break;
    }
    if (!$src) {
        header('Content-Type: image/jpeg');
        readfile($path);
        return;
    }

    // Preserve aspect ratio
    $ratio = min($size / $origW, $size / $origH);
    $newW = (int)($origW * $ratio);
    $newH = (int)($origH * $ratio);

    $dst = imagecreatetruecolor($newW, $newH);
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH, $origW, $origH);

    header('Content-Type: image/jpeg');
    imagejpeg($dst, null, 85);

    imagedestroy($src);
    imagedestroy($dst);
}
