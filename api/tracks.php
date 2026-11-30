<?php
/**
 * GET  /api/tracks.php        — list/search
 * POST /api/tracks.php        — batch actions
 *
 * GET params:  q, page, limit, sort, order, playlist_id, source_id, view
 * POST params: action, track_ids[], target_playlist_id, source_id, _csrf
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';

Auth::requireLogin();
$user = Auth::user();
$db = Database::conn();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $q          = trim((string)($_GET['q'] ?? ''));
    $page       = max(1, (int)($_GET['page'] ?? 1));
    $limit      = min(10000, max(10, (int)($_GET['limit'] ?? 50)));
    $sort       = $_GET['sort']  ?? 'title';
    $order      = strtolower($_GET['order'] ?? 'asc') === 'desc' ? 'DESC' : 'ASC';
    $playlistId = $_GET['playlist_id'] ?? '';
    $sourceId   = (int)($_GET['source_id'] ?? 0);
    $artistFilter = trim((string)($_GET['artist'] ?? ''));
    $albumFilter  = trim((string)($_GET['album']  ?? ''));

    $allowedSort = ['title','artist','album','added_at','play_count','duration'];
    if (!in_array($sort, $allowedSort, true)) $sort = 'title';

    $where  = [];
    $params = [];

    if ($q !== '') {
        // v7.97.10: prefix-матч по НАЧАЛУ названия композиции / исполнителя / альбома
        // (LIKE 'q%'). Раньше FULLTEXT MATCH AGAINST резал "AC/DC" по '/' на токены
        // "AC"+"DC" (оба короче ft_min_token_len=3 для InnoDB) → пустой запрос → 0 строк
        // («ничего не находит»), а для запросов короче 3 символов откат к LIKE '%q%'
        // ловил подстроку "ac" в «Black»/«track» и т.п. («непонятно что»). Теперь —
        // только начало поля: "AC/DC" → все треки исполнителя AC/DC; "ac" → AC/DC,
        // Accept и т.п., но не Black/track. Collation utf8mb4_*_ci — регистронезависимо;
        // '/' — литерал (не wildcard). LIKE-метасимволы (% _ \) экранируем.
        $esc    = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q);
        $prefix = $esc . '%';
        $where[] = '(t.`title` LIKE ? OR t.`artist` LIKE ? OR t.`album` LIKE ?)';
        array_push($params, $prefix, $prefix, $prefix);
    }
    if ($sourceId > 0) {
        $where[] = 't.`source_id` = ?';
        $params[] = $sourceId;
    }
    if ($artistFilter !== '') {
        $where[] = 't.`artist` = ?';
        $params[] = $artistFilter;
    }
    if ($albumFilter !== '') {
        $where[] = 't.`album` = ?';
        $params[] = $albumFilter;
    }
    if ($playlistId === 'favorites') {
        $where[] = 'EXISTS(SELECT 1 FROM `favorites` f WHERE f.`track_id` = t.`id` AND f.`user_id` = ?)';
        $params[] = $user['id'];
    } elseif ($playlistId === 'recent') {
        $where[] = 'EXISTS(SELECT 1 FROM `play_history` ph
                            WHERE ph.`track_id` = t.`id` AND ph.`user_id` = ? AND ph.`completed` = 1)';
        $params[] = $user['id'];
        $sort = 'last_played';
        $order = 'DESC';
    } elseif ($playlistId === 'frequent') {
        $where[] = 't.`play_count` > 0';
        $sort = 'play_count';
        $order = 'DESC';
    } elseif ((int)$playlistId > 0) {
        $where[] = 'EXISTS(SELECT 1 FROM `playlist_tracks` pt WHERE pt.`track_id` = t.`id` AND pt.`playlist_id` = ?)';
        $params[] = (int)$playlistId;
    }

    $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

    // Special sort: last_played requires a join.
    $joinExtra = '';
    if ($sort === 'last_played') {
        $joinExtra = 'LEFT JOIN (SELECT `track_id`, MAX(`created_at`) AS last_played
                                  FROM `play_history` WHERE `user_id` = ?
                                  GROUP BY `track_id`) ph ON ph.`track_id` = t.`id`';
        array_unshift($params, $user['id']);
        $sortSql = 'ph.`last_played`';
    } else {
        $sortSql = 't.`' . $sort . '`';
    }

    // Count total
    $countSql = "SELECT COUNT(*) FROM `tracks` t $joinExtra $whereSql";
    $cntStmt = $db->prepare($countSql);
    $cntStmt->execute($params);
    $total = (int)$cntStmt->fetchColumn();

    // Fetch page
    $offset = ($page - 1) * $limit;
    $dataSql = "SELECT t.`id`, t.`source_id`,
                       COALESCE(NULLIF(t.`title`, ''), t.`filename`) AS `title`,
                       t.`artist`, t.`album`,
                       t.`genre`, t.`year`, t.`duration`, t.`bitrate`, t.`codec`,
                       t.`play_count`, t.`last_played`, t.`added_at`, t.`cover_hash`,
                       t.`filepath`,
                       EXISTS(SELECT 1 FROM `favorites` f WHERE f.`track_id` = t.`id` AND f.`user_id` = ?) AS is_favorite
                  FROM `tracks` t
                  $joinExtra
                  $whereSql
                  ORDER BY $sortSql $order, t.`id` ASC
                  LIMIT $limit OFFSET $offset";
    $stmt = $db->prepare($dataSql);
    $stmt->execute(array_merge([$user['id']], $params));
    $rows = $stmt->fetchAll();

    // Trim sensitive data
    foreach ($rows as &$r) {
        unset($r['filepath']);
        $r['duration'] = $r['duration'] !== null ? (float)$r['duration'] : null;
        // Generate cover URLs: small thumbnail (120px) for lists, full for player.
        // URL ключён контентным cover_hash (см. extract_cover): при смене обложки
        // в MP3 хэш (и имя файла uploads/covers/<hash>.jpg) меняется → URL
        // меняется → браузерный кэш (api/cover.php, max-age=2592000) сбрасывается
        // сам. Раньше ?id=<id> был стабилен и держал старую обложку до 30 дней.
        if (!empty($r['cover_hash'])) {
            $h = rawurlencode($r['cover_hash']);
            $r['cover_url']      = 'api/cover.php?hash=' . $h . '&size=120';
            $r['cover_url_full'] = 'api/cover.php?hash=' . $h;
        } else {
            $r['cover_url']      = '';
            $r['cover_url_full'] = '';
        }
        $r['stream_url'] = 'api/stream.php?id=' . (int)$r['id'];
    }
    unset($r);

    json_response([
        'success' => true,
        'data'    => $rows,
        'page'    => $page,
        'limit'   => $limit,
        'total'   => $total,
        'pages'   => max(1, (int)ceil($total / $limit)),
    ]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Csrf::verify()) json_error('CSRF', 419);
    $action = $_POST['action'] ?? '';
    $ids = array_map('intval', (array)($_POST['track_ids'] ?? []));
    $ids = array_filter($ids, fn($x) => $x > 0);
    if (!$ids) json_error('track_ids пуст', 400);
    $inSql = implode(',', array_fill(0, count($ids), '?'));

    switch ($action) {
        case 'favorite':
            $stmt = $db->prepare("INSERT IGNORE INTO `favorites` (`user_id`,`track_id`) VALUES (?,?)");
            foreach ($ids as $tid) $stmt->execute([$user['id'], $tid]);
            break;
        case 'unfavorite':
            $stmt = $db->prepare("DELETE FROM `favorites` WHERE `user_id` = ? AND `track_id` = ?");
            foreach ($ids as $tid) $stmt->execute([$user['id'], $tid]);
            break;
        case 'add_to_playlist':
            $pid = (int)($_POST['target_playlist_id'] ?? 0);
            if ($pid <= 0) json_error('target_playlist_id', 400);
            // verify ownership
            $chk = $db->prepare("SELECT `id` FROM `playlists` WHERE `id` = ? AND `user_id` = ? AND `is_system` = 0");
            $chk->execute([$pid, $user['id']]);
            if (!$chk->fetch()) json_error('Плейлист не найден', 404);

            // P2-fix: $pid → плейсхолдер (дисциплина prepared-запросов; (int)-cast уже безопасен).
            $maxStmt = $db->prepare("SELECT COALESCE(MAX(`position`),-1) FROM `playlist_tracks` WHERE `playlist_id` = ?");
            $maxStmt->execute([$pid]);
            $max = (int)$maxStmt->fetchColumn();
            $ins = $db->prepare("INSERT IGNORE INTO `playlist_tracks` (`playlist_id`,`track_id`,`position`) VALUES (?,?,?)");
            foreach ($ids as $i => $tid) {
                $ins->execute([$pid, $tid, $max + 1 + $i]);
            }
            break;
        case 'remove_from_playlist':
            $pid = (int)($_POST['target_playlist_id'] ?? 0);
            if ($pid <= 0) json_error('target_playlist_id', 400);
            $del = $db->prepare("DELETE FROM `playlist_tracks` WHERE `playlist_id` = ? AND `track_id` IN ($inSql)");
            $del->execute(array_merge([$pid], $ids));
            break;
        case 'increment_play':
            // mark as fully played
            $upd = $db->prepare("UPDATE `tracks` SET `play_count` = `play_count` + 1, `last_played` = NOW() WHERE `id` IN ($inSql)");
            $upd->execute($ids);
            $ins = $db->prepare("INSERT INTO `play_history` (`user_id`,`track_id`,`completed`) VALUES (?,?,1)");
            foreach ($ids as $tid) $ins->execute([$user['id'], $tid]);
            break;
        default:
            json_error('Неизвестное действие', 400);
    }

    json_response(['success' => true]);
}

json_error('Method not allowed', 405);
