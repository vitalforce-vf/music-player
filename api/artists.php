<?php
/**
 * Artists & albums listing API.
 *
 * GET /api/artists.php              — list of artists with track counts
 * GET /api/artists.php?album=1      — list of albums with track counts
 * GET /api/artists.php?artist=Name  — albums by artist
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';

Auth::requireLogin();
$db = Database::conn();

$artist = trim((string)($_GET['artist'] ?? ''));
$listAlbums = isset($_GET['album']);

if ($listAlbums) {
    // List all albums (with artist + track count)
    $sql = "SELECT `album`, `artist`, COUNT(*) AS cnt, MIN(`cover_hash`) AS cover_hash
              FROM `tracks`
             WHERE `album` IS NOT NULL AND `album` <> ''
             GROUP BY `album`, `artist`
             ORDER BY `album` ASC";
    $rows = $db->query($sql)->fetchAll();
    foreach ($rows as &$r) {
        $r['cover_url'] = $r['cover_hash'] ? ('api/cover.php?hash=' . rawurlencode($r['cover_hash'])) : '';
    }
    json_response(['success' => true, 'data' => $rows]);
}

if ($artist !== '') {
    // Albums by this artist
    $stmt = $db->prepare(
        "SELECT `album`, COUNT(*) AS cnt, MIN(`cover_hash`) AS cover_hash
           FROM `tracks`
          WHERE `artist` = ? AND `album` IS NOT NULL AND `album` <> ''
          GROUP BY `album`
          ORDER BY `album` ASC"
    );
    $stmt->execute([$artist]);
    $rows = $stmt->fetchAll();
    foreach ($rows as &$r) {
        $r['cover_url'] = $r['cover_hash'] ? ('api/cover.php?hash=' . rawurlencode($r['cover_hash'])) : '';
    }
    json_response(['success' => true, 'artist' => $artist, 'albums' => $rows]);
}

// List all artists
$sql = "SELECT `artist`, COUNT(*) AS cnt, MIN(`cover_hash`) AS cover_hash
          FROM `tracks`
         WHERE `artist` IS NOT NULL AND `artist` <> ''
         GROUP BY `artist`
         ORDER BY `artist` ASC";
$rows = $db->query($sql)->fetchAll();
foreach ($rows as &$r) {
    $r['cover_url'] = $r['cover_hash'] ? ('api/cover.php?hash=' . rawurlencode($r['cover_hash'])) : '';
}
json_response(['success' => true, 'data' => $rows]);
