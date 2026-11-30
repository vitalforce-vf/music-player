<?php
/**
 * MPD remote playback API.
 *
 * GET/POST /api/remote.php?action=<action>&source_id=<id>
 *
 * See README for the action list.
 *
 * NOTE: every request requires an authenticated session.
 * State-changing requests require CSRF.
 * MPD passwords are NEVER returned in responses.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/mpd.php';

Auth::requireLogin();
$user = Auth::user();
$db = Database::conn();

// CORS: do NOT use wildcard in production.
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$allowedOrigin = ''; // set to your real origin in production
if ($allowedOrigin && $origin === $allowedOrigin) {
    header("Access-Control-Allow-Origin: $allowedOrigin");
    header('Access-Control-Allow-Credentials: true');
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-CSRF-Token');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') exit;

$method = $_SERVER['REQUEST_METHOD'];
$action = $_POST['action'] ?? $_GET['action'] ?? '';
$sourceId = (int)($_POST['source_id'] ?? $_GET['source_id'] ?? $_POST['source'] ?? $_GET['source'] ?? 0);
$stateChanging = !in_array($action, ['status','queue','ping'], true);

if ($stateChanging && $method === 'POST' && !Csrf::verify()) {
    json_error('CSRF', 419);
}

if (!$action) json_error('action required', 400);

// Resolve source
$src = null;
if ($sourceId > 0) {
    $stmt = $db->prepare("SELECT * FROM `sources` WHERE `id` = ? AND `type` = 'remote' AND `is_active` = 1");
    $stmt->execute([$sourceId]);
    $src = $stmt->fetch();
}
if (!$src) {
    // Fallback: first active remote
    $src = $db->query("SELECT * FROM `sources` WHERE `type` = 'remote' AND `is_active` = 1 ORDER BY `id` LIMIT 1")->fetch();
}
if (!$src) {
    json_error('Нет доступного MPD-источника', 404);
}

// Расшифровываем MPD-пароль в памяти только на этот запрос, затем затираем
// после конструирования MpdClient. Зашифрованный blob никогда не покидает
// колонку БД; plaintext живёт только в локальной области видимости минимальное время.
$mpdPlainPwd = null;
if (!empty($src['mpd_password'])) {
    $mpdPlainPwd = mpd_decrypt($src['mpd_password']);
    // Если расшифровка возвращает null на непустом хранимом значении — ключ
    // неверный/отсутствует или blob tamper-нут — отказываем в подключении,
    // а не молча шлём мусор в MPD.
    if ($mpdPlainPwd === null && mpd_password_is_encrypted($src['mpd_password'])) {
        Logger::error('mpd', 'Не удалось расшифровать MPD-пароль для источника ' . $src['id']);
        json_error('MPD password decryption failed — check mpd_key in config/database.php', 500);
    }
}
$mpd = new MpdClient($src['mpd_host'], (int)$src['mpd_port'], $mpdPlainPwd);
if (!$mpd->connect()) {
    $mpdPlainPwd = null; // затереть
    $reason = $mpd->lastError();
    // P1-fix: host:port утекал не-админу в сообщении 502 — логируем, клиенту generic.
    Logger::error('mpd', 'MPD connect failed', [
        'host' => $src['mpd_host'], 'port' => (int)$src['mpd_port'],
        'reason' => $reason, 'source_id' => $src['id'],
    ]);
    json_error('Не удалось подключиться к MPD-серверу. Подробности в журнале.', 502);
}
register_shutdown_function(function () use (&$mpdPlainPwd, $mpd): void {
    $mpdPlainPwd = null; // затереть plaintext при shutdown
    $mpd->disconnect();
});

switch ($action) {
    case 'ping':
        $ok = $mpd->ping();
        json_response([
            'success' => $ok,
            'data'    => ['version' => $mpd->version(), 'source' => (int)$src['id']],
        ]);
        break;

    case 'status': {
        $st = $mpd->status();
        $cur = $mpd->currentSong();
        // Try to find DB track_id from MPD's current song file path
        $dbTrackId = 0;
        $dbCoverUrl = '';
        if (!empty($cur['file'])) {
            $mpdFile = $cur['file'];
            // MPD file is relative path — search by filepath ending with it
            $stmt = $db->prepare("SELECT `id`, `cover_hash` FROM `tracks` WHERE `filepath` LIKE ? LIMIT 1");
            $stmt->execute(['%' . $mpdFile]);
            $row = $stmt->fetch();
            if ($row) {
                $dbTrackId = (int)$row['id'];
                if (!empty($row['cover_hash'])) {
                    // Контентный cover_hash в URL — смена обложки меняет URL и
                    // сбрасывает браузерный кэш (см. extract_cover / tracks.php).
                    $dbCoverUrl = 'api/cover.php?hash=' . rawurlencode($row['cover_hash']);
                }
            }
        }
        $data = [
            'connected'    => true,
            'state'        => $st['state']   ?? 'stop',
            'volume'       => isset($st['volume']) ? (int)$st['volume'] : null,
            'repeat'       => isset($st['repeat']) ? (int)$st['repeat'] : 0,
            'random'       => isset($st['random']) ? (int)$st['random'] : 0,
            'single'       => isset($st['single']) ? (int)$st['single'] : 0,
            'consume'      => isset($st['consume']) ? (int)$st['consume'] : 0,
            'queue_length' => isset($st['playlistlength']) ? (int)$st['playlistlength'] : 0,
            'song_pos'     => isset($st['song']) ? (int)$st['song'] : 0,
            'elapsed'      => isset($st['elapsed']) ? (float)$st['elapsed'] : 0.0,
            'duration'     => isset($st['duration']) ? (float)$st['duration'] : 0.0,
            'current_track' => $cur ?: null,
            'db_track_id'  => $dbTrackId,
            'cover_url'    => $dbCoverUrl,
        ];
        json_response(['success' => true, 'data' => $data]);
        break;
    }

    case 'play': {
        $tid = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
        if ($tid > 0) {
            $stmt = $db->prepare("SELECT `filepath` FROM `tracks` WHERE `id` = ?");
            $stmt->execute([$tid]);
            $fp = $stmt->fetchColumn();
            if (!$fp) json_error('Track not found', 404);
            $mpdPath = mpd_path($src['path'], $fp);
            $mpd->clear();
            $mpd->setRepeat(0);
            $mpd->setRandom(0);
            if ($mpd->add($mpdPath)) {
                $mpd->play();
                $db->prepare("UPDATE `tracks` SET `play_count` = `play_count` + 1, `last_played` = NOW() WHERE `id` = ?")
                   ->execute([$tid]);
                $db->prepare("INSERT INTO `play_history` (`user_id`,`track_id`,`completed`) VALUES (?,?,0)")
                   ->execute([$user['id'], $tid]);
            }
            json_response(['success' => true]);
        } else {
            // resume
            json_response(['success' => $mpd->play()]);
        }
        break;
    }

    case 'play_queue': {
        $idsCsv = $_POST['ids'] ?? $_GET['ids'] ?? '';
        $start  = (int)($_POST['start'] ?? $_GET['start'] ?? 0);
        $fast   = (int)($_POST['fast'] ?? $_GET['fast'] ?? 0);
        $ids = array_filter(array_map('intval', explode(',', (string)$idsCsv)), fn($x) => $x > 0);
        if (!$ids) json_error('ids empty', 400);

        // Fetch tracks in the order specified by ids
        $inSql = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $db->prepare("SELECT `id`,`filepath` FROM `tracks` WHERE `id` IN ($inSql) ORDER BY FIELD(`id`, $inSql)");
        $stmt->execute(array_merge($ids, $ids));
        $tracks = $stmt->fetchAll();

        // Build ordered list of [db_id, mpd_path]
        $ordered = [];
        foreach ($tracks as $t) {
            $ordered[] = [
                'id'   => (int)$t['id'],
                'path' => mpd_path($src['path'], $t['filepath']),
            ];
        }

        $mpd->clear();
        $mpd->disableAutoModes();

        $addedIds    = [];
        $mpdIdByDid  = [];
        $failedPaths = [];

        if ($fast && $start === 0) {
            // FAST MODE (for shuffle): use commandList with 'add' — one TCP round-trip
            // for ALL tracks. Much faster than addid one-by-one (10000 tracks in ~0.1s
            // vs 10+ seconds). Downside: commandList stops on first missing file.
            // To mitigate: split into chunks of 100 — a missing file only loses up to
            // 100 tracks, not the entire queue.
            $chunks = array_chunk($ordered, 100);
            foreach ($chunks as $chunk) {
                $cmds = [];
                foreach ($chunk as $item) {
                    $cmds[] = 'add "' . mpd_escape($item['path']) . '"';
                }
                $r = $mpd->commandList($cmds);
                if ($r['ok']) {
                    foreach ($chunk as $item) {
                        $addedIds[] = $item['id'];
                    }
                } else {
                    // Chunk failed (some file missing in MPD library).
                    // Fall back to addid one-by-one for this chunk only.
                    Logger::warning('mpd', 'play_queue fast chunk failed, falling back to addid');
                    foreach ($chunk as $item) {
                        $mpdId = $mpd->addid($item['path']);
                        if ($mpdId > 0) {
                            $addedIds[]              = $item['id'];
                            $mpdIdByDid[$item['id']] = $mpdId;
                        } else {
                            $failedPaths[] = $item['path'];
                        }
                    }
                }
            }
            // After fast add, play from position 0
            if ($addedIds) {
                $mpd->playPos(0);
            }
        } else {
            // NORMAL MODE: addid one-by-one — returns playlist ID for each track,
            // allowing precise playId() for the start position.
            foreach ($ordered as $item) {
                $mpdId = $mpd->addid($item['path']);
                if ($mpdId > 0) {
                    $addedIds[]                  = $item['id'];
                    $mpdIdByDid[$item['id']]     = $mpdId;
                } else {
                    $failedPaths[] = $item['path'];
                    Logger::warning('mpd', 'play_queue addid failed', ['path' => $item['path']]);
                }
            }

            if (!$addedIds) {
                json_error('Ни один трек не добавлен в очередь MPD — проверьте, что файлы доступны в music_directory MPD', 500);
            }

            // Play the requested track by its MPD playlist ID
            $requestedId = $ids[$start] ?? 0;
            if ($requestedId > 0 && isset($mpdIdByDid[$requestedId])) {
                $mpd->playId($mpdIdByDid[$requestedId]);
            } else {
                $firstId = $mpdIdByDid[$addedIds[0]] ?? 0;
                if ($firstId > 0) $mpd->playId($firstId);
                $requestedId = $addedIds[0];
            }

            // Update play count
            if ($requestedId > 0) {
                $db->prepare("UPDATE `tracks` SET `play_count` = `play_count` + 1, `last_played` = NOW() WHERE `id` = ?")
                   ->execute([$requestedId]);
                $db->prepare("INSERT INTO `play_history` (`user_id`,`track_id`,`completed`) VALUES (?,?,0)")
                   ->execute([$user['id'], $requestedId]);
            }
        }

        $status = $mpd->status();
        json_response([
            'success' => true,
            'data'    => [
                'added'        => count($addedIds),
                'requested'    => count($ordered),
                'queue_length' => isset($status['playlistlength']) ? (int)$status['playlistlength'] : 0,
                'start'        => 0,
                'failed'       => count($ordered) - count($addedIds),
                'added_ids'    => $addedIds,
                'failed_paths' => array_slice($failedPaths, 0, 5),
                'fast'         => $fast ? true : false,
            ],
        ]);
        break;
    }

    case 'pause':      json_response(['success' => $mpd->pause()]);
    case 'stop':       json_response(['success' => $mpd->stop()]);
    case 'next':       json_response(['success' => $mpd->next()]);
    case 'prev':
    case 'previous':   json_response(['success' => $mpd->prev()]);

    case 'play_pos': {
        // Play track at given position in MPD queue (0-based).
        // Used by remote.js fallback when MPD stopped at end of page —
        // resumes playback from the first track of the newly-appended page.
        $pos = (int)($_POST['pos'] ?? $_GET['pos'] ?? 0);
        json_response(['success' => $mpd->playPos($pos)]);
        break;
    }

    case 'force_modes': {
        // Force-disable all MPD auto-modes (repeat/random/single/consume).
        // Called by remote.js on activate() and when modes are detected as on.
        $mpd->disableAutoModes();
        json_response(['success' => true]);
        break;
    }

    case 'seek': {
        // Uses seekcur (seek in current song) — no need for client to pass pos.
        // Backward-compatible: still accepts 'pos' for old clients but ignores it.
        if (isset($_POST['percent']) || isset($_GET['percent'])) {
            $pct = (float)($_POST['percent'] ?? $_GET['percent']);
            // seekPercent now uses seekcur internally — no pos needed
            json_response(['success' => $mpd->seekPercent(0, $pct)]);
        }
        $time = (float)($_POST['time'] ?? $_GET['time'] ?? 0);
        json_response(['success' => $mpd->seekCur($time)]);
        break;
    }

    case 'volume': {
        $val = $_POST['value'] ?? $_GET['value'] ?? null;
        if ($val === null) {
            $st = $mpd->status();
            json_response(['success' => true, 'data' => ['volume' => isset($st['volume']) ? (int)$st['volume'] : null]]);
        }
        json_response(['success' => $mpd->setVolume((int)$val)]);
        break;
    }

    case 'repeat': {
        $mode = (int)($_POST['mode'] ?? $_GET['mode'] ?? -1);
        if ($mode === -1) {
            $st = $mpd->status();
            json_response(['success' => true, 'data' => ['repeat' => (int)($st['repeat'] ?? 0)]]);
        }
        json_response(['success' => $mpd->setRepeat($mode)]);
        break;
    }

    case 'random': {
        $mode = (int)($_POST['mode'] ?? $_GET['mode'] ?? -1);
        if ($mode === -1) {
            $st = $mpd->status();
            json_response(['success' => true, 'data' => ['random' => (int)($st['random'] ?? 0)]]);
        }
        json_response(['success' => $mpd->setRandom($mode)]);
        break;
    }

    case 'queue': {
        $songs = $mpd->playlistInfo();
        json_response(['success' => true, 'data' => $songs]);
        break;
    }

    case 'queue_add': {
        $tid = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
        if ($tid <= 0) json_error('id', 400);
        $stmt = $db->prepare("SELECT `filepath` FROM `tracks` WHERE `id` = ?");
        $stmt->execute([$tid]);
        $fp = $stmt->fetchColumn();
        if (!$fp) json_error('Track not found', 404);
        json_response(['success' => $mpd->add(mpd_path($src['path'], $fp))]);
        break;
    }

    case 'queue_add_batch': {
        // Append multiple tracks to MPD queue WITHOUT clearing or restarting.
        // Used by remote.js for seamless auto-paging across library pages.
        // Uses fast mode (commandList with 'add' in chunks of 100) for speed.
        $idsCsv = $_POST['ids'] ?? $_GET['ids'] ?? '';
        $fast   = (int)($_POST['fast'] ?? $_GET['fast'] ?? 1);  // fast by default
        $ids = array_filter(array_map('intval', explode(',', (string)$idsCsv)), fn($x) => $x > 0);
        if (!$ids) json_error('ids empty', 400);

        $inSql = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $db->prepare("SELECT `id`,`filepath` FROM `tracks` WHERE `id` IN ($inSql) ORDER BY FIELD(`id`, $inSql)");
        $stmt->execute(array_merge($ids, $ids));
        $tracks = $stmt->fetchAll();

        $addedIds = [];

        if ($fast) {
            // FAST MODE: commandList с 'add' порциями по 100 треков
            // 1 TCP round-trip на чанк вместо 1 на трек
            $ordered = [];
            foreach ($tracks as $t) {
                $ordered[] = ['id' => (int)$t['id'], 'path' => mpd_path($src['path'], $t['filepath'])];
            }
            $chunks = array_chunk($ordered, 100);
            foreach ($chunks as $chunk) {
                $cmds = [];
                foreach ($chunk as $item) {
                    $cmds[] = 'add "' . mpd_escape($item['path']) . '"';
                }
                $r = $mpd->commandList($cmds);
                if ($r['ok']) {
                    foreach ($chunk as $item) {
                        $addedIds[] = $item['id'];
                    }
                } else {
                    // Чанк не прошёл — fallback на addid для этого чанка
                    Logger::warning('mpd', 'queue_add_batch fast chunk failed, fallback to addid');
                    foreach ($chunk as $item) {
                        $mpdId = $mpd->addid($item['path']);
                        if ($mpdId > 0) {
                            $addedIds[] = $item['id'];
                        } else {
                            Logger::warning('mpd', 'queue_add_batch addid failed', ['path' => $item['path']]);
                        }
                    }
                }
            }
        } else {
            // NORMAL MODE: addid один-за-другим
            foreach ($tracks as $t) {
                $path = mpd_path($src['path'], $t['filepath']);
                $mpdId = $mpd->addid($path);
                if ($mpdId > 0) {
                    $addedIds[] = (int)$t['id'];
                } else {
                    Logger::warning('mpd', 'queue_add_batch addid failed', ['path' => $path]);
                }
            }
        }

        $status = $mpd->status();
        json_response([
            'success' => true,
            'data'    => [
                'added'        => count($addedIds),
                'requested'    => count($tracks),
                'queue_length' => isset($status['playlistlength']) ? (int)$status['playlistlength'] : 0,
                'failed'       => count($tracks) - count($addedIds),
                'added_ids'    => $addedIds,
                'fast'         => $fast ? true : false,
            ],
        ]);
        break;
    }

    case 'queue_clear':   json_response(['success' => $mpd->clear()]);
    case 'queue_shuffle': json_response(['success' => $mpd->shuffle()]);

    case 'load_library': {
        $mpd->clear();
        $stmt = $db->prepare("SELECT `filepath` FROM `tracks` WHERE `source_id` = ?");
        $stmt->execute([$src['id']]);
        $cmds = [];
        foreach ($stmt->fetchAll() as $t) {
            $cmds[] = 'add "' . mpd_escape(mpd_path($src['path'], $t['filepath'])) . '"';
        }
        if ($cmds) $mpd->commandList($cmds);
        $st = $mpd->status();
        json_response([
            'success' => true,
            'data' => ['queue_length' => isset($st['playlistlength']) ? (int)$st['playlistlength'] : 0],
        ]);
        break;
    }

    case 'update': {
        $jobId = $mpd->updateDb();
        json_response(['success' => true, 'data' => ['job_id' => $jobId]]);
        break;
    }

    default:
        json_error('Unknown action', 400);
}

/**
 * Convert absolute filepath to MPD-relative path.
 */
function mpd_path(string $sourcePath, string $filepath): string
{
    $sourcePath = rtrim($sourcePath, '/');
    if (strpos($filepath, $sourcePath) === 0) {
        $rel = substr($filepath, strlen($sourcePath));
    } else {
        $rel = '/' . basename($filepath); // weak fallback
    }
    return ltrim($rel, '/');
}
