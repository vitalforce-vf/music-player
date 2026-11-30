<?php
/**
 * Playlists API.
 *
 * GET    — list playlists of current user
 * POST   — create playlist            {name}
 * PATCH  — rename | reorder | add | remove
 * DELETE — delete playlist            {id}
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';

Auth::requireLogin();
$user = Auth::user();
$db = Database::conn();
$method = $_SERVER['REQUEST_METHOD'];

// Emulate PATCH/DELETE via _method for HTML forms / older clients.
if ($method === 'POST' && isset($_POST['_method'])) {
    $method = strtoupper($_POST['_method']);
}

if ($method === 'GET') {
    $pid = (int)($_GET['id'] ?? 0);
    if ($pid > 0) {
        // Tracks of a single playlist
        $chk = $db->prepare("SELECT * FROM `playlists` WHERE `id` = ? AND `user_id` = ?");
        $chk->execute([$pid, $user['id']]);
        $pl = $chk->fetch();
        if (!$pl) json_error('Плейлист не найден', 404);

        $stmt = $db->prepare(
            "SELECT t.`id`, t.`title`, t.`artist`, t.`album`, t.`duration`, t.`cover_hash`,
                    pt.`position`,
                    EXISTS(SELECT 1 FROM `favorites` f WHERE f.`track_id` = t.`id` AND f.`user_id` = ?) AS is_favorite
               FROM `playlist_tracks` pt
               JOIN `tracks` t ON t.`id` = pt.`track_id`
              WHERE pt.`playlist_id` = ?
              ORDER BY pt.`position` ASC"
        );
        $stmt->execute([$user['id'], $pid]);
        $rows = $stmt->fetchAll();
        foreach ($rows as &$r) {
            $r['cover_url'] = $r['cover_hash'] ? ('api/cover.php?hash=' . rawurlencode($r['cover_hash'])) : '';
        }
        json_response([
            'success' => true,
            'playlist' => $pl,
            'tracks' => $rows,
        ]);
    }

    // Otherwise: list all
    $stmt = $db->prepare(
        "SELECT p.`id`, p.`name`, p.`is_system`, p.`system_type`,
                (SELECT COUNT(*) FROM `playlist_tracks` pt WHERE pt.`playlist_id` = p.`id`) AS tracks_count,
                (SELECT COALESCE(SUM(t.`duration`),0) FROM `playlist_tracks` pt
                  JOIN `tracks` t ON t.`id` = pt.`track_id`
                  WHERE pt.`playlist_id` = p.`id`) AS total_duration
           FROM `playlists` p
          WHERE p.`user_id` = ?
          ORDER BY p.`is_system` DESC, p.`name`"
    );
    $stmt->execute([$user['id']]);
    json_response(['success' => true, 'data' => $stmt->fetchAll()]);
}

if ($method === 'POST') {
    if (!Csrf::verify()) json_error('CSRF', 419);
    $name = trim((string)($_POST['name'] ?? ''));
    if ($name === '') json_error('Пустое имя', 400);
    $stmt = $db->prepare("INSERT INTO `playlists` (`user_id`,`name`) VALUES (?,?)");
    $stmt->execute([$user['id'], $name]);
    json_response(['success' => true, 'id' => (int)$db->lastInsertId()]);
}

if ($method === 'PATCH') {
    if (!Csrf::verify()) json_error('CSRF', 419);
    $pid = (int)($_POST['id'] ?? 0);
    $op  = $_POST['op'] ?? '';
    if ($pid <= 0) json_error('id', 400);
    $chk = $db->prepare("SELECT * FROM `playlists` WHERE `id` = ? AND `user_id` = ? AND `is_system` = 0");
    $chk->execute([$pid, $user['id']]);
    if (!$chk->fetch()) json_error('Плейлист не найден / системный', 404);

    switch ($op) {
        case 'rename':
            $name = trim((string)($_POST['name'] ?? ''));
            if ($name === '') json_error('name', 400);
            $db->prepare("UPDATE `playlists` SET `name` = ? WHERE `id` = ?")->execute([$name, $pid]);
            break;
        case 'reorder':
            // expects new_order as JSON [track_id, ...]
            $newOrder = json_decode($_POST['new_order'] ?? '[]', true);
            if (!is_array($newOrder)) json_error('new_order', 400);
            $upd = $db->prepare("UPDATE `playlist_tracks` SET `position` = ? WHERE `playlist_id` = ? AND `track_id` = ?");
            foreach ($newOrder as $i => $tid) {
                $upd->execute([$i, $pid, (int)$tid]);
            }
            break;
        case 'add':
            $tid = (int)($_POST['track_id'] ?? 0);
            if ($tid <= 0) json_error('track_id', 400);
            // P2-fix: $pid → плейсхолдер (дисциплина prepared-запросов).
            $maxStmt = $db->prepare("SELECT COALESCE(MAX(`position`),-1) FROM `playlist_tracks` WHERE `playlist_id` = ?");
            $maxStmt->execute([$pid]);
            $max = (int)$maxStmt->fetchColumn();
            $db->prepare("INSERT IGNORE INTO `playlist_tracks` (`playlist_id`,`track_id`,`position`) VALUES (?,?,?)")
               ->execute([$pid, $tid, $max + 1]);
            break;
        case 'remove':
            $tid = (int)($_POST['track_id'] ?? 0);
            if ($tid <= 0) json_error('track_id', 400);
            $db->prepare("DELETE FROM `playlist_tracks` WHERE `playlist_id` = ? AND `track_id` = ?")->execute([$pid, $tid]);
            break;
        default:
            json_error('Неизвестный op', 400);
    }
    json_response(['success' => true]);
}

if ($method === 'DELETE') {
    if (!Csrf::verify()) json_error('CSRF', 419);
    $pid = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
    if ($pid <= 0) json_error('id', 400);
    $chk = $db->prepare("SELECT * FROM `playlists` WHERE `id` = ? AND `user_id` = ? AND `is_system` = 0");
    $chk->execute([$pid, $user['id']]);
    if (!$chk->fetch()) json_error('Плейлист не найден / системный', 404);
    $db->prepare("DELETE FROM `playlists` WHERE `id` = ?")->execute([$pid]);
    json_response(['success' => true]);
}

json_error('Method not allowed', 405);
