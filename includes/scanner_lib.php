<?php
/**
 * Shared scanner logic — used by api/scanner.php and bin/scan.php.
 */

declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/logger.php';

/**
 * Обновить прогресс сканирования в scan_status через ОТДЕЛЬНОЕ соединение
 * ($progressDb с auto-commit), чтобы poller (api/scanner.php) мгновенно видел
 * processed/current_file даже во время основной транзакции на $db.
 *
 * Вызывается каждые ~20 файлов из scan_process_batch + на границах групп.
 */
function scan_update_progress(PDO $progressDb, int $processed, int $total, string $currentFile): void
{
    static $stmt = null;
    if ($stmt === null) {
        $stmt = $progressDb->prepare(
            "UPDATE `scan_status` SET `processed` = ?, `total` = ?, `current_file` = ? WHERE `id` = 1"
        );
    }
    $stmt->execute([$processed, $total, substr($currentFile, 0, 1024)]);
}

/**
 * Схлопнуть дубликаты строк в tracks: одна строка на каждый filepath.
 *
 * Уникальный ключ uq_tracks_source_path(source_id, filepath(500)) допускает
 * несколько строк на один filepath, если у них разные source_id. Это случается
 * при перекрывающихся источниках (source A = /opt/VF-1, source B = /opt/VF-1/Savage)
 * или после редактирования пути источника в админке. Пользователь при этом видит
 * «два экземпляра песни» в библиотеке.
 *
 * Алгоритм:
 *   1. Найти filepath, у которых в tracks больше одной строки.
 *   2. Для каждой группы оставить строку с MAX(id) (самая свежая), остальные удалить.
 *   3. Перед удалением перенести внешние ссылки (playlist_tracks, favorites,
 *      play_history, lyrics) со старых id на оставшийся id. UPDATE IGNORE — чтобы
 *      не нарушить UNIQUE(playlist_id, track_id) и PK favorites(user_id, track_id):
 *      строка, которая не перенеслась из-за конфликта, удаляется (дубликат ссылки).
 *
 * Возвращает число удалённых строк tracks. Идемпотентна: при повторном запуске
 * не находит дубликатов и возвращает 0.
 */
function scan_cleanup_duplicate_tracks(PDO $db): int
{
    try {
        $dupRows = $db->query(
            "SELECT `filepath`, COUNT(*) AS cnt
               FROM `tracks`
              GROUP BY `filepath`
             HAVING cnt > 1"
        )->fetchAll();
    } catch (Throwable $e) {
        scan_log("Scan: Phase 0 dup-detect query failed: " . $e->getMessage());
        return 0;
    }
    if (!$dupRows) return 0;

    $movePlaylist  = $db->prepare("UPDATE IGNORE `playlist_tracks` SET `track_id` = ? WHERE `track_id` = ?");
    $delPlaylistD  = $db->prepare("DELETE FROM `playlist_tracks` WHERE `track_id` = ?");
    $moveFavorite  = $db->prepare("UPDATE IGNORE `favorites` SET `track_id` = ? WHERE `track_id` = ?");
    $delFavoriteD  = $db->prepare("DELETE FROM `favorites` WHERE `track_id` = ?");
    $moveHistory   = $db->prepare("UPDATE `play_history` SET `track_id` = ? WHERE `track_id` = ?");
    $moveLyrics    = $db->prepare("UPDATE `lyrics` SET `track_id` = ? WHERE `track_id` = ?");
    $delTrack      = $db->prepare("DELETE FROM `tracks` WHERE `id` = ?");
    $selIds        = $db->prepare("SELECT `id` FROM `tracks` WHERE `filepath` = ? ORDER BY `id` DESC");

    $deleted = 0;
    $db->beginTransaction();
    try {
        foreach ($dupRows as $dup) {
            $selIds->execute([$dup['filepath']]);
            $ids = $selIds->fetchAll(PDO::FETCH_COLUMN);
            if (count($ids) < 2) continue;

            $keepId = (int)$ids[0];
            for ($i = 1, $n = count($ids); $i < $n; $i++) {
                $oldId = (int)$ids[$i];
                $movePlaylist->execute([$keepId, $oldId]);
                $delPlaylistD->execute([$oldId]);
                $moveFavorite->execute([$keepId, $oldId]);
                $delFavoriteD->execute([$oldId]);
                $moveHistory->execute([$keepId, $oldId]);
                $moveLyrics->execute([$keepId, $oldId]);
                $delTrack->execute([$oldId]);
                $deleted++;
            }
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        scan_log("Scan: Phase 0 cleanup rolled back: " . $e->getMessage());
        return 0;
    }
    return $deleted;
}

function run_scan(PDO $db, string $type): int
{
    // Special case: lyrics scan — fetch lyrics for all tracks via API
    if ($type === 'lyrics') {
        scan_log("Lyrics scan: starting run_lyrics_scan()");
        $result = run_lyrics_scan($db);
        scan_log("Lyrics scan: run_lyrics_scan() returned $result");
        return $result;
    }

    $sources = $db->query("SELECT `id`,`path`,`type` FROM `sources` WHERE `is_active` = 1")->fetchAll();
    if (!$sources) return 0;

    $coversDir = __DIR__ . '/../uploads/covers';

    // ВАЖНО: скан 'covers' БОЛЬШЕ НЕ делает деструктивный pre-clear (удаление всех
    // обложек + обнуление всех cover_hash ДО повторного извлечения). Раньше при
    // прерывании скана (web-timeout / «Остановить» / много файлов) большинство
    // треков оставались без обложек — cover_hash=NULL, файл удалён, хотя до скана
    // обложки были. Теперь ре-экстракция идёт пофайлово: extract_cover() пишет во
    // ВРЕМЕННЫЙ файл и переименует в финальный только при успехе; при неудаче
    // старая обложка сохраняется. cover_hash не обнуляется при has_cover=false
    // (детекция может давать false negative). См. extract_cover + блок в scan_process_batch.

    // -------- Phase 0: cleanup existing duplicate rows in tracks --------
    // Схлопываем дубликаты, накопленные до фикса дедупликации в Phase 1:
    // на каждый filepath оставляем одну строку (MAX id), ссылки переносим.
    // Идемпотентно — при повторных запусках не делает ничего.
    $dupCleanupCount = scan_cleanup_duplicate_tracks($db);
    if ($dupCleanupCount > 0) {
        scan_log("Scan: Phase 0 removed $dupCleanupCount duplicate track rows (kept newest per filepath)");
    }

    // -------- Phase 1: collect every audio file on disk (deduplicated) --------
    // Один физический файл попадает в очередь сканера ровно один раз — даже если
    // он достижим через несколько перекрывающихся источников (source A = /opt/VF-1,
    // source B = /opt/VF-1/Savage) или через symlink. Дедупликация по realpath()
    // гарантирует, что в tracks не появится вторая строка на тот же файл.
    // Symlink'и на каталоги НЕ следуем (FilesystemIterator без FOLLOW_SYMLINKS),
    // иначе один файл сканируется дважды, а петля symlink'ов может повесить скан.
    $files = [];
    $seenRealpaths = [];   // realpath => true
    $overlapHits   = 0;
    $skippedSources = 0;   // v7.97.1: сколько источников пропущено (нет каталога/нечитаем)
    foreach ($sources as $s) {
        $base = $s['path'];
        if (!is_dir($base)) {
            scan_log("Scan: source #{$s['id']} path '$base' is not a directory, skipping");
            $skippedSources++;
            continue;
        }
        $dirFlags = FilesystemIterator::SKIP_DOTS;   // БЕЗ FOLLOW_SYMLINKS
        try {
            $ite = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($base, $dirFlags),
                RecursiveIteratorIterator::LEAVES_ONLY
            );
        } catch (Throwable $e) {
            scan_log("Scan: cannot iterate source '$base': " . $e->getMessage());
            $skippedSources++;
            continue;
        }
        foreach ($ite as $f) {
            if (!$f->isFile()) continue;
            if (is_link($f->getPathname())) continue;   // не следуем symlink'ам на файлы тоже
            if (!is_supported_audio($f->getFilename())) continue;
            $fullPath = $f->getPathname();
            $rp = @realpath($fullPath);
            if ($rp === false) continue;                 // файл исчез между листингом и проверкой
            if (isset($seenRealpaths[$rp])) {
                $overlapHits++;                          // тот же файл через другой источник — пропускаем
                continue;
            }
            $seenRealpaths[$rp] = true;
            $files[] = ['source_id' => (int)$s['id'], 'path' => $fullPath];
        }
    }
    if ($overlapHits > 0) {
        scan_log("Scan: skipped $overlapHits duplicate filesystem entries (overlapping sources or symlinks). One row per physical file is kept.");
    }

    $total = count($files);
    $db->prepare("UPDATE `scan_status` SET `total` = ? WHERE `id` = 1")->execute([$total]);

    // Колонка file_mtime добавляется через миграцию 002 (P1-1).

    // -------- Фаза 2: батчинг с транзакциями --------
    // Группы по $COMMIT_EVERY файлов обрабатываются в одной транзакции;
    // каждая группа разбивается на суб-батчи по $BATCH_SIZE для multi-row
    // INSERT ... ON DUPLICATE KEY UPDATE. Это снижает:
    //   - TCP/round-trip: 1 multi-row INSERT на суб-батч вместо 1 INSERT на
    //     файл (5–10× меньше round-trips);
    //   - давление на transaction log: коммит каждые 1000 файлов вместо каждой строки;
    //   - lock contention: более короткие транзакции, чем одна гигантская.
    $BATCH_SIZE   = 250;   // ширина multi-row INSERT
    $COMMIT_EVERY = 1000;  // файлов на транзакцию

    $processed = 0;
    $skipped   = 0;
    // Порог детекции удалённых берём из MySQL (SELECT NOW()), а не из PHP date():
    // updated_at строк тоже ставит MySQL (NOW()/CURRENT_TIMESTAMP). Если PHP и MySQL
    // в разных поясах (часто: PHP=UTC по умолчанию, MySQL=SYSTEM=местный), PHP-порог
    // оказывался «позади» → `updated_at < порог` всегда false → Фаза 3 никого не
    // удаляла («Удалено: 0»). Один таймсервер → корректное сравнение. Фикс v7.96.0.
    $scanStartedAt = $db->query("SELECT NOW()")->fetchColumn();

    // Второе PDO-соединение для частых обновлений прогресса (P-fix).
    // Основное $db держит транзакцию на 1000 файлов; InnoDB REPEATABLE READ
    // не даёт poller'у (api/scanner.php) видеть незакоммиченные writes.
    // $progressDb с auto-commit пишет processed/current_file мгновенно.
    $progressDb = Database::freshConn();
    $PROGRESS_EVERY = 20;  // обновлять прогресс каждые N обработанных файлов

    // Чанкуем файлы на группы по $COMMIT_EVERY, каждая группа — на суб-батчи по $BATCH_SIZE.
    $fileGroups = array_chunk($files, $COMMIT_EVERY);

    foreach ($fileGroups as $groupIdx => $group) {
        // ---- Вне транзакции: проверка флага stop + обновление прогресса ----
        $st = $db->query("SELECT `state` FROM `scan_status` WHERE `id` = 1")->fetchColumn();
        if ($st === 'stopping') {
            scan_log("Scan stopped at $processed/$total");
            break;
        }
        $firstPath = $group[0]['path'];
        scan_update_progress($progressDb, $processed, $total, $firstPath);
        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, sprintf("\r[%d/%d] %s", $processed, $total, basename($firstPath)));
        }

        // Группируем файлы по source_id, чтобы каждый суб-батч бил один источник
        // (SELECT существующих строк — per-source).
        $bySource = [];
        foreach ($group as $f) {
            $bySource[$f['source_id']][] = $f['path'];
        }

        // ---- Начинаем транзакцию для этой группы ----
        $db->beginTransaction();
        try {
            foreach ($bySource as $sourceId => $paths) {
                $subBatches = array_chunk($paths, $BATCH_SIZE);
                foreach ($subBatches as $batchPaths) {
                    $count = scan_process_batch(
                        $db, $sourceId, $batchPaths, $type, $coversDir, $scanStartedAt,
                        $progressDb, $total, $processed, $PROGRESS_EVERY
                    );
                    $processed += $count['processed'];
                    $skipped   += $count['skipped'];
                }
            }
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            scan_log("Scan: transaction failed at $processed/$total: " . $e->getMessage());
            // Не роняем весь скан — скипаем эту группу и продолжаем.
        }
    }

    // Финальный flush прогресса — показать 100% перед Phase 3 (детекция удалённых).
    scan_update_progress($progressDb, $processed, $total, '');
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, sprintf("\r[%d/%d] done processing\n", $processed, $total));
    }

    if ($skipped > 0) {
        scan_log("Scan: skipped $skipped unchanged files (quick scan)");
    }

    // -------- Фаза 3: детекция удалённых файлов через updated_at --------
    // Каждый файл, всё ещё на диске, был либо upsert-нут (изменён), либо получил
    // touch updated_at (неизменён) в Фазе 2. Всё с updated_at < $scanStartedAt
    // следовательно больше не существует на диске.
    // Дополнительно проверяем через file_exists() для безопасности (например,
    // сетевые маунты, которые мерцают). Запрос без фильтра source_id — после
    // миграции 007 строка матчаится по filepath, и source_id у актуальных строк
    // всегда перепривязан к текущему источнику в Фазе 2; stale-строки (любого
    // источника) надо проверить на удаление.
    $deletedCount = 0;
    $delStmt = $db->prepare("DELETE FROM `tracks` WHERE `id` = ?");
    // OR `updated_at` IS NULL — оборона: schema задаёт DEFAULT CURRENT_TIMESTAMP
    // (NULL невозможен для новых строк), но перестраховка от старых/битых строк.
    // file_exists() ниже всё равно отсечёт существующие файлы — ложных удалений нет.
    $stmt = $db->prepare(
        "SELECT `id`,`filepath` FROM `tracks`
          WHERE `updated_at` < ? OR `updated_at` IS NULL"
    );
    $stmt->execute([$scanStartedAt]);
    foreach ($stmt->fetchAll() as $row) {
        if (!file_exists($row['filepath'])) {
            $delStmt->execute([$row['id']]);
            $deletedCount++;
        }
    }

    // -------- Фаза 3b: очистка orphan-обложек --------
    // После ре-экстракции (контентный cover_hash) старые path-hash файлы и
    // обложки удалённых треков стали orphan'ами. Чистим только для сканов, что
    // трогают обложки (lyrics обложки не меняет — пропускаем, хотя и было бы
    // безопасно). См. cleanup_cover_orphans().
    $orphanCovers = 0;
    if ($type !== 'lyrics') {
        $orphanCovers = cleanup_cover_orphans($db, $coversDir);
    }

    // -------- Фаза 4: собираем финальную статистику --------
    $totalTracks  = (int)$db->query("SELECT COUNT(*) FROM `tracks`")->fetchColumn();
    $totalCovers  = (int)$db->query("SELECT COUNT(*) FROM `tracks` WHERE `cover_hash` IS NOT NULL")->fetchColumn();
    $totalArtists = (int)$db->query("SELECT COUNT(DISTINCT `artist`) FROM `tracks` WHERE `artist` IS NOT NULL")->fetchColumn();
    $totalAlbums  = (int)$db->query("SELECT COUNT(DISTINCT `album`) FROM `tracks` WHERE `album` IS NOT NULL")->fetchColumn();

    $summary = sprintf(
        "Готово. Тип: %s | Обработано: %d | Пропущено: %d | Удалено: %d | "
        . "Всего треков: %d | Обложек: %d | Исполнителей: %d | Альбомов: %d",
        $type, $processed, $skipped, $deletedCount,
        $totalTracks, $totalCovers, $totalArtists, $totalAlbums
    );
    // v7.97.1: явное предупреждение, если источники пропущены — иначе пользователь
    // видит «0 файлов» и не понимает почему (напр. Windows-путь на Linux-сервере).
    if ($skippedSources > 0) {
        $summary .= " | ВНИМАНИЕ: источников пропущено: {$skippedSources} (путь не существует — проверьте панель «Источники»)";
    }

    scan_log("Scan summary: $summary");
    $db->prepare("UPDATE `scan_status` SET `state`='finished', `finished_at`=NOW(), `message`=? WHERE `id`=1")
       ->execute([$summary]);

    if (PHP_SAPI === 'cli') fwrite(STDERR, "\n");
    return $processed;
}

/**
 * Обработать один суб-батч файлов для одного источника (P1-2).
 *
 * Шаги:
 *   1. Bulk SELECT существующих строк для батча (1 запрос, не N).
 *   2. Для каждого файла: если quick scan + неизменён → собираем для bulk
 *      UPDATE "touch updated_at"; иначе ffprobe + extract обложки и собираем
 *      для multi-row INSERT ... ON DUPLICATE KEY UPDATE.
 *   3. Выполняем multi-row upsert (1 запрос на до 250 строк).
 *   4. Выполняем UPDATE для touch неизменённых (1 запрос).
 *
 * Прогресс: каждые $progressEvery файлов обновляет scan_status через
 * $progressDb (отдельное соединение, auto-commit) — poller видит updates
 * мгновенно, не дожидаясь коммита основной транзакции.
 *
 * Возвращает ['processed' => int, 'skipped' => int].
 */
function scan_process_batch(
    PDO $db,
    int $sourceId,
    array $paths,
    string $type,
    string $coversDir,
    string $scanStartedAt,
    PDO $progressDb,
    int $total,
    int $processedBase,
    int $progressEvery
): array {
    $processed = 0;
    $skipped   = 0;

    // 1. Bulk SELECT существующих строк по filepath (БЕЗ фильтра source_id).
    // После миграции 007 уникальный ключ — filepath(500) без source_id, поэтому
    // строка матчаится по пути независимо от того, под каким источником она
    // была найдена ранее. Это предотвращает дубликаты при перекрывающихся
    // источниках и при смене конфигурации источников между сканами.
    $placeholders = implode(',', array_fill(0, count($paths), '?'));
    $stmt = $db->prepare(
        "SELECT `id`,`filepath`,`source_id`,`cover_hash`,`file_mtime`,`file_size`,`artist`
           FROM `tracks`
          WHERE `filepath` IN ($placeholders)"
    );
    $stmt->execute($paths);
    $existing = [];
    foreach ($stmt->fetchAll() as $row) {
        $existing[$row['filepath']] = $row;
    }

    $toUpsert    = []; // изменённые/новые файлы: полная строка метаданных
    $unchangedPaths = []; // quick-scan skip: просто touch updated_at

    foreach ($paths as $path) {
        try {
            $fileMtime = filemtime($path);
            $fileSize  = filesize($path);
            $row = $existing[$path] ?? null;

            // Quick scan: скипаем, если mtime + size совпадают И artist непустой.
            // (Если artist пустой, ID3v1-fallback не отработал в прошлый раз —
            // форсируем rescan, чтобы файл правильно тегировался.)
            $needRescan = ($type === 'quick' && $row && empty($row['artist']));
            if ($type === 'quick' && $row && !$needRescan &&
                (int)$row['file_mtime'] === (int)$fileMtime &&
                (int)$row['file_size']  === (int)$fileSize) {
                $unchangedPaths[] = $path;
                $skipped++;
                $processed++;
                continue;
            }

            // Изменённый/новый файл: извлекаем метаданные одним ffprobe JSON-вызовом.
            $meta = read_metadata($path);

            // Извлечение обложки. extract_cover() бережёт существующую обложку:
            // при форс-реэкстракции пишет во временный файл и переименует только
            // при успехе; при неудаче возвращает существующий hash (cover_hash не
            // обнуляется). existingHash=null → форсировать ре-экстракцию.
            $coverHash = $row['cover_hash'] ?? null;
            if ($meta['has_cover']) {
                $forceReextract = ($type === 'full' || $type === 'covers' || $type === 'quick');
                $passHash = $forceReextract ? null : $coverHash;
                $newHash = extract_cover($path, $passHash);
                if ($newHash) {
                    $coverHash = $newHash;
                }
                // неудача → $coverHash остаётся прежним (из $row), НЕ null.
            } elseif ($type === 'covers' && !$meta['has_cover']) {
                // has_cover=false: НЕ обнуляем существующий cover_hash. Детекция
                // может давать false negative (ffprobe не нашёл поток обложки,
                // хотя она есть — напр. из-за -analyzeduration или формата тэгов).
                // Старая обложка сохраняется; файл без обложки и без cover_hash
                // остаётся null. $coverHash не трогаем.
            }

            $toUpsert[] = [
                'source_id'   => $sourceId,
                'filepath'    => $path,
                'filename'    => basename($path),
                'title'       => $meta['title'],
                'artist'      => $meta['artist'],
                'album'       => $meta['album'],
                'genre'       => $meta['genre'],
                'year'        => $meta['year'],
                'track_no'    => $meta['track_no'],
                'disc_no'     => $meta['disc_no'],
                'duration'    => $meta['duration'],
                'bitrate'     => $meta['bitrate'],
                'sample_rate' => $meta['sample_rate'],
                'channels'    => $meta['channels'],
                'codec'       => $meta['codec'],
                'file_size'   => $meta['file_size'],
                'cover_hash'  => $coverHash,
                'file_mtime'  => $fileMtime,
            ];
            $processed++;
        } catch (Throwable $e) {
            scan_log("Scan: error processing $path: " . $e->getMessage());
            // Всё равно считаем обработанным, чтобы счётчик прогресса был точным.
            $processed++;
        }

        // Обновляем прогресс каждые $progressEvery файлов через отдельное
        // соединение (auto-commit) — poller видит updates мгновенно.
        $cumulative = $processedBase + $processed;
        if ($progressEvery > 0 && ($cumulative % $progressEvery) === 0) {
            scan_update_progress($progressDb, $cumulative, $total, $path);
            if (PHP_SAPI === 'cli') {
                fwrite(STDERR, sprintf("\r[%d/%d] %s", $cumulative, $total, basename($path)));
            }
        }
    }

    // 3. Multi-row INSERT ... ON DUPLICATE KEY UPDATE для изменённых/новых файлов.
    if ($toUpsert) {
        $cols = ['source_id','filepath','filename','title','artist','album','genre','year',
                 'track_no','disc_no','duration','bitrate','sample_rate','channels','codec',
                 'file_size','cover_hash','file_mtime'];
        $colList = '`' . implode('`,`', $cols) . '`';
        $rowPlaceholder = '(' . implode(',', array_fill(0, count($cols), '?')) . ')';
        $allPlaceholders = implode(',', array_fill(0, count($toUpsert), $rowPlaceholder));

        // ON DUPLICATE KEY UPDATE: обновляем все колонки КРОМЕ filepath (он —
        // ключ матчинга после миграции 007: UNIQUE(filepath(500)) без source_id).
        // source_id обновляем до текущего источника — если файл переехал под
        // другой источник, строка корректно перепривязывается.
        $upd = [];
        foreach ($cols as $c) {
            if ($c === 'filepath') continue;
            $upd[] = "`$c` = VALUES(`$c`)";
        }
        $upd[] = "`updated_at` = NOW()";

        $sql = "INSERT INTO `tracks` ($colList) VALUES $allPlaceholders
                ON DUPLICATE KEY UPDATE " . implode(',', $upd);

        $params = [];
        foreach ($toUpsert as $row) {
            foreach ($cols as $c) $params[] = $row[$c];
        }
        $db->prepare($sql)->execute($params);
    }

    // 4. Touch updated_at для неизменённых файлов (+ перепривязка source_id),
    // чтобы детекция удалённых работала и строка была привязана к актуальному
    // источнику. Без фильтра source_id — строка матчится по filepath (миграция 007).
    if ($unchangedPaths) {
        $ph = implode(',', array_fill(0, count($unchangedPaths), '?'));
        $db->prepare(
            "UPDATE `tracks` SET `updated_at` = NOW(), `source_id` = ?
              WHERE `filepath` IN ($ph)"
        )->execute(array_merge([$sourceId], $unchangedPaths));
    }

    return ['processed' => $processed, 'skipped' => $skipped];
}

function read_metadata(string $file): array
{
    // Use -v quiet (not -v error) and 2>/dev/null (not 2>&1)
    // -analyzeduration 10M ensures ID3v1 tags at end of MP3 are read
    // `timeout 20` (Linux) — защита от зависания ffprobe на битом файле;
    // без неё один проблемный файл вешает весь фоновый скан на середине.
    $to = (DIRECTORY_SEPARATOR === '\\') ? '' : 'timeout 20 ';
    $cmd = sprintf(
        $to . 'ffprobe -v quiet -analyzeduration 10M -print_format json -show_format -show_streams %s 2>/dev/null',
        escapeshellarg($file)
    );
    $out = shell_exec($cmd);
    $data = json_decode((string)$out, true) ?: [];

    $fmt  = $data['format'] ?? [];
    $tags = $fmt['tags'] ?? [];

    // If artist or title missing — read ID3v1 directly (last 128 bytes of MP3)
    // ffprobe sometimes skips ID3v1 when ID3v2 exists but is empty
    $hasArtist = false;
    $hasTitle = false;
    foreach ($tags as $k => $v) {
        $kl = is_int($k) ? strtolower((string)$k) : strtolower($k);
        if ($kl === 'artist' && !empty($v)) $hasArtist = true;
        if ($kl === 'title' && !empty($v)) $hasTitle = true;
    }
    if (!$hasArtist || !$hasTitle) {
        if (is_file($file) && filesize($file) > 128) {
            $fp = @fopen($file, 'rb');
            if ($fp) {
                fseek($fp, -128, SEEK_END);
                $id3v1 = fread($fp, 128);
                fclose($fp);
                // ID3v1: "TAG" + 30 title + 30 artist + 30 album + 4 year + 30 comment + 1 genre
                if (substr($id3v1, 0, 3) === 'TAG') {
                    $v1Title  = trim(substr($id3v1, 3, 30), "\x00");
                    $v1Artist = trim(substr($id3v1, 33, 30), "\x00");
                    $v1Album  = trim(substr($id3v1, 63, 30), "\x00");
                    $v1Year   = trim(substr($id3v1, 93, 4), "\x00");
                    if (!$hasTitle && $v1Title !== '') {
                        $tags['title'] = $v1Title;
                    }
                    if (!$hasArtist && $v1Artist !== '') {
                        $tags['artist'] = $v1Artist;
                    }
                    if (!isset($tags['album']) && $v1Album !== '') {
                        $tags['album'] = $v1Album;
                    }
                    if (!isset($tags['date']) && $v1Year !== '') {
                        $tags['date'] = $v1Year;
                    }
                    if (!$hasArtist || !$hasTitle) {
                        scan_log("ID3v1 fallback: $file — title='$v1Title' artist='$v1Artist'");
                    }
                }
            }
        }
    }

    // Normalize tags to lowercase keys (ffprobe returns mixed case:
    // ID3 = lowercase, Vorbis = UPPERCASE, MP4 = mixed)
    // Some formats return numeric keys (int) — cast to string.
    $normTags = [];
    foreach ($tags as $k => $v) {
        $ks = is_int($k) ? (string)$k : $k;
        $normTags[strtolower($ks)] = $v;
    }

    // Also check stream-level tags (some formats put tags on audio stream, not format)
    foreach ($data['streams'] ?? [] as $st) {
        if (($st['codec_type'] ?? '') !== 'audio') continue;
        foreach ($st['tags'] ?? [] as $k => $v) {
            $ks = is_int($k) ? (string)$k : $k;
            $kl = strtolower($ks);
            if (!isset($normTags[$kl])) $normTags[$kl] = $v;
        }
    }

    // Helper: get first non-empty value from multiple possible keys
    $pick = function(...$keys) use ($normTags) {
        foreach ($keys as $k) {
            $kl = strtolower($k);
            if (isset($normTags[$kl]) && $normTags[$kl] !== '' && $normTags[$kl] !== null) {
                return $normTags[$kl];
            }
        }
        return null;
    };

    $audio = null;
    foreach ($data['streams'] ?? [] as $st) {
        if (($st['codec_type'] ?? '') === 'audio') { $audio = $st; break; }
    }

    // Detect cover: check video streams for image codecs OR comment tag containing 'cover'
    $hasCover = false;
    foreach ($data['streams'] ?? [] as $st) {
        if (($st['codec_type'] ?? '') !== 'video') continue;

        // Method 1: disposition.attached_pic == 1 (canonical FFmpeg flag)
        if (isset($st['disposition']['attached_pic']) && $st['disposition']['attached_pic'] == 1) {
            $hasCover = true; break;
        }

        // Method 2: image codec names
        $codecName = $st['codec_name'] ?? '';
        $imgCodecs = ['mjpeg','jpeg','png','bmp','tiff','tif','webp','gif','ppm','pgm','pgmyuv'];
        if (in_array($codecName, $imgCodecs, true)) {
            $hasCover = true; break;
        }

        // Method 3: comment tag contains 'cover' (from old working version)
        $streamTags = $st['tags'] ?? [];
        $comment = '';
        foreach ($streamTags as $k => $v) {
            $ks = is_int($k) ? (string)$k : $k;
            if (strtolower($ks) === 'comment') { $comment = strtolower((string)$v); break; }
        }
        if (strpos($comment, 'cover') !== false) {
            $hasCover = true; break;
        }
    }

    // Last resort: any video stream in a file that has audio = probably cover
    if (!$hasCover) {
        $hasAudio = false;
        foreach ($data['streams'] ?? [] as $st) {
            if (($st['codec_type'] ?? '') === 'audio') { $hasAudio = true; break; }
        }
        $hasVideo = false;
        foreach ($data['streams'] ?? [] as $st) {
            if (($st['codec_type'] ?? '') === 'video') { $hasVideo = true; break; }
        }
        if ($hasAudio && $hasVideo) $hasCover = true;
    }

    // Parse year from date field
    $dateRaw = $pick('date', 'year', 'creation_date');
    $year = null;
    if ($dateRaw) {
        if (preg_match('/(\d{4})/', (string)$dateRaw, $m)) $year = (int)$m[1];
    }

    // Parse track number (could be "5" or "5/12")
    $trackRaw = $pick('track', 'tracknumber', 'track_number');
    $trackNo = null;
    if ($trackRaw) {
        if (preg_match('/(\d+)/', (string)$trackRaw, $m)) $trackNo = (int)$m[1];
    }

    $discRaw = $pick('disc', 'discnumber', 'disc_number');
    $discNo = null;
    if ($discRaw) {
        if (preg_match('/(\d+)/', (string)$discRaw, $m)) $discNo = (int)$m[1];
    }

    // Defaults: filename for title, 'Unknown Artist'/'Unknown Album' if empty
    $title  = $pick('title', 'titlesort', 'titlename') ?? pathinfo($file, PATHINFO_FILENAME);
    $artist = $pick('artist', 'artistsort', 'album_artist', 'albumartist', 'performer', 'composer');
    $album  = $pick('album', 'albumsort', 'albumname');

    return [
        'title'        => mb_substr((string)$title, 0, 512),
        'artist'       => $artist ? mb_substr((string)$artist, 0, 512) : null,
        'album'        => $album ? mb_substr((string)$album, 0, 512) : null,
        'genre'        => $pick('genre', 'content_type', 'style'),
        'year'         => $year,
        'track_no'     => $trackNo,
        'disc_no'      => $discNo,
        'duration'     => isset($fmt['duration']) ? (float)$fmt['duration'] : null,
        'bitrate'      => isset($fmt['bit_rate']) ? (int)$fmt['bit_rate'] : null,
        'sample_rate'  => $audio['sample_rate'] ?? null,
        'channels'     => $audio['channels'] ?? null,
        'codec'        => $audio['codec_name'] ?? null,
        'file_size'    => is_file($file) ? (int)filesize($file) : null,
        'has_cover'    => $hasCover,
    ];
}

function extract_cover(string $file, ?string $existingHash): ?string
{
    $coversDir = __DIR__ . '/../uploads/covers';
    if (!is_dir($coversDir)) @mkdir($coversDir, 0750, true);

    // cover_hash теперь КОНТЕНТНЫЙ (md5 извлечённой картинки), не md5 пути.
    // Это даёт: (1) детекцию смены обложки в MP3 — хэш меняется при смене
    // содержимого; (2) URL вида ?hash=<cover_hash> (tracks.php/playlists.php/
    // remote.php/artists.php) меняется при смене обложки → браузерный кэш
    // (api/cover.php шлёт max-age=2592000, 30 дней) сбрасывается сам, без
    // правки nginx и без ручной очистки; (3) дедупликацию — одинаковые обложки
    // разных треков хранятся в одном файле uploads/covers/<hash>.jpg.
    // $hash (md5 пути) теперь нужен только как стабильное имя temp-файла.
    $hash = md5($file);
    $tmp = $coversDir . '/.tmp_' . $hash . '.jpg';
    $escTmp = escapeshellarg($tmp);

    // Cache-hit, скипающий ffmpeg, УБРАН намеренно: по пути/старому хэшу нельзя
    // узнать, изменилась ли обложка в MP3, не извлекая её — поэтому «skip при
    // совпадении» возвращал бы старую обложку именно в сценарии пользователя
    // (заменил обложку в MP3 → скан → получил старую). Безопасный skip уже есть
    // выше по потоку: quick-скан скипает неизменённые файлы по mtime+size
    // (scan_process_batch). Когда extract_cover вызван (файл изменён либо
    // full/covers-скан) — всегда извлекаем, затем сравниваем контентный хэш.

    $escFile = escapeshellarg($file);
    // Use white background for padding (old version) — looks better than black
    $vf = 'scale=300:300:force_original_aspect_ratio=decrease,pad=300:300:(ow-iw)/2:(oh-ih)/2:white';
    // `timeout 25` (Linux) — защита от зависания ffmpeg/eyeD3 на битом файле.
    $to = (DIRECTORY_SEPARATOR === '\\') ? '' : 'timeout 25 ';

    // finalize(): temp валиден → считаем контентный хэш → дедуп/переименование
    // в covers/<contentHash>.jpg → чистим старую обложку (legacy path-hash либо
    // предыдущий контентный хэш), если её имя отличается от нового. Возвращает
    // контентный хэш или null. Старая обложка защищена: пишем в $tmp и
    // переименовываем только при успехе, старый файл не трогаем до успеха.
    $finalize = function () use ($tmp, $coversDir, $existingHash): ?string {
        if (!is_file($tmp) || filesize($tmp) <= 100) {
            @unlink($tmp);
            return null;
        }
        $contentHash = md5_file($tmp);
        $final = $coversDir . '/' . $contentHash . '.jpg';
        if (!is_file($final)) {
            // POSIX rename поверх существующего файла атомарно его заменяет.
            if (!@rename($tmp, $final)) {
                // fallback (cross-device и т.п.): copy + unlink
                if (@copy($tmp, $final)) {
                    @unlink($tmp);
                } else {
                    @unlink($tmp);
                    return null;
                }
            }
        } else {
            // Дедуп: идентичная обложка уже закэширована (другой трек) — temp не нужен.
            @unlink($tmp);
        }
        // Чистим ПРЕДЫДУЩУЮ обложку, если её хэш отличается от нового
        // (миграция path-hash → content-hash, либо смена обложки в MP3).
        if ($existingHash !== null && $existingHash !== $contentHash) {
            foreach (['jpg', 'png', 'webp'] as $ext) {
                $old = $coversDir . '/' . $existingHash . '.' . $ext;
                if (is_file($old)) @unlink($old);
            }
        }
        return $contentHash;
    };

    // Method 1: direct extraction with scaling
    $cmd1 = "{$to}ffmpeg -v error -i {$escFile} -an -vf \"{$vf}\" -q:v 5 -frames:v 1 -y {$escTmp} 2>&1";
    shell_exec($cmd1);
    if (($r = $finalize()) !== null) return $r;

    // Method 2: extract to temp pattern, then scale
    $tempDir = sys_get_temp_dir();
    $tempBase = $tempDir . '/cover_' . $hash;
    $tempPattern = $tempBase . '_%03d.jpg';
    $escTempPattern = escapeshellarg($tempPattern);
    $cmd2 = "{$to}ffmpeg -v error -i {$escFile} -an -frames:v 1 -c:v mjpeg -q:v 5 -f image2 -y {$escTempPattern} 2>&1";
    shell_exec($cmd2);
    $tempFiles = glob($tempBase . '_*.jpg');
    if ($tempFiles) {
        $tempFile = $tempFiles[0];
        if (filesize($tempFile) > 100) {
            $escTemp = escapeshellarg($tempFile);
            $cmd2b = "{$to}ffmpeg -v error -i {$escTemp} -vf \"{$vf}\" -q:v 5 -y {$escTmp} 2>&1";
            shell_exec($cmd2b);
            foreach ($tempFiles as $tf) @unlink($tf);
            if (($r = $finalize()) !== null) return $r;
        }
        foreach ($tempFiles as $tf) @unlink($tf);
    }

    // Method 3: extract as PNG first, then convert
    $tempPng = $tempBase . '.png';
    $escTempPng = escapeshellarg($tempPng);
    $cmd3 = "{$to}ffmpeg -v error -i {$escFile} -an -frames:v 1 -y {$escTempPng} 2>&1";
    shell_exec($cmd3);
    if (is_file($tempPng) && filesize($tempPng) > 100) {
        $cmd3b = "{$to}ffmpeg -v error -i {$escTempPng} -vf \"{$vf}\" -q:v 5 -y {$escTmp} 2>&1";
        shell_exec($cmd3b);
        @unlink($tempPng);
        if (($r = $finalize()) !== null) return $r;
    }
    @unlink($tempPng);

    // Method 4: eyeD3 for MP3 files (last resort)
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    if ($ext === 'mp3') {
        $eyeD3Path = trim(shell_exec('which eyeD3 2>/dev/null') ?: '');
        if ($eyeD3Path) {
            $cmd4 = sprintf($to . 'eyeD3 --write-images=%s %s 2>&1', escapeshellarg($tempDir), $escFile);
            shell_exec($cmd4);
            $patterns = [$tempDir . '/*.jpg', $tempDir . '/*.png', $tempDir . '/*.jpeg'];
            foreach ($patterns as $pattern) {
                $images = glob($pattern);
                foreach ($images as $img) {
                    if (filemtime($img) < time() - 60) continue;
                    $escImg = escapeshellarg($img);
                    $cmd4b = "{$to}ffmpeg -v error -i {$escImg} -vf \"{$vf}\" -q:v 5 -y {$escTmp} 2>&1";
                    shell_exec($cmd4b);
                    @unlink($img);
                    if (($r = $finalize()) !== null) return $r;
                }
            }
        }
    }

    // Все методы не сработали. Старая обложка (если была) остаётся — возвращаем
    // её хэш, cover_hash в БД не меняется. Если старой не было (existingHash=null)
    // — null; scan_process_batch тогда сохранит прежний cover_hash из строки.
    @unlink($tmp);
    return $existingHash;
}

/**
 * Удалить orphan-файлы обложек в uploads/covers/:
 *   - файлы <hash>.{jpg,png,webp}, чей 32-hex hash больше не referenced в
 *     tracks.cover_hash (миграция path-hash → content-hash оставляет старые
 *     файлы; удалённые из БД треки — тоже);
 *   - stale .tmp_<hash>.jpg (старше 1 часа) от зависших/крашнувшихся сканов.
 *
 * Безопасна: не трогает не-hash имена (.htaccess и т.п.) и файлы, чей hash
 * присутствует в БД. Возвращает число удалённых файлов.
 */
function cleanup_cover_orphans(PDO $db, string $coversDir): int
{
    if (!is_dir($coversDir)) return 0;

    // Актуальный набор cover_hash из БД (32-hex; legacy path-hash тоже 32-hex —
    // пока на него ссылается строка, файл не orphan и не удаляется).
    $valid = [];
    try {
        $stmt = $db->query("SELECT DISTINCT `cover_hash` FROM `tracks` WHERE `cover_hash` IS NOT NULL");
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $h) {
            $h = (string)$h;
            if (preg_match('/^[a-f0-9]{32}$/', $h)) $valid[$h] = true;
        }
    } catch (Throwable $e) {
        scan_log("cleanup_cover_orphans: DB error, skipping: " . $e->getMessage());
        return 0;
    }

    $deleted = 0;
    $cutoff = time() - 3600; // stale temp threshold: 1 hour
    foreach (glob($coversDir . '/*') as $f) {
        if (!is_file($f)) continue;
        $base = basename($f);

        // Stale temp-файлы (.tmp_<hash>.jpg) от зависших сканов.
        if (str_starts_with($base, '.tmp_')) {
            if (filemtime($f) < $cutoff) {
                if (@unlink($f)) $deleted++;
            }
            continue;
        }

        // Только hash-имена (32 hex). Прочее (.htaccess и т.п.) не трогаем.
        $hash = preg_replace('/\.(jpe?g|png|webp)$/i', '', $base);
        if (!preg_match('/^[a-f0-9]{32}$/', $hash)) continue;
        if (isset($valid[$hash])) continue; // referenced — оставляем

        if (@unlink($f)) $deleted++;
    }
    if ($deleted > 0) scan_log("cleanup_cover_orphans: removed $deleted orphan file(s)");
    return $deleted;
}

/**
 * Lyrics scan: fetch lyrics for all tracks that don't have them yet.
 * Tries lyrics.ovh, lrclib.net, musixmatch, genius, lyrics.fandom.
 * Does NOT translate — only original lyrics.
 */
function run_lyrics_scan(PDO $db): int
{
    scan_log("Lyrics scan: function started");
    $isCli = (PHP_SAPI === 'cli');
    scan_log("Lyrics scan: mode = " . ($isCli ? 'CLI (all tracks, no web timeout)' : 'WEB (batched sync fallback)'));

    // Прогресс пишем через отдельное auto-commit соединение — poller
    // (api/scanner.php GET) видит его мгновенно. То же решение, что и для
    // файлового скана в v7.88 (freshConn).
    $progressDb = Database::freshConn();

    // Таблица lyrics теперь создаётся миграцией 001 (baseline-схема).

    // Get all tracks without lyrics
    try {
        $stmt = $db->query("
            SELECT t.`id`, t.`title`, t.`artist`, t.`filename`
              FROM `tracks` t
              LEFT JOIN `lyrics` l ON l.`track_id` = t.`id`
             WHERE l.`lyrics_text` IS NULL OR l.`track_id` IS NULL
             ORDER BY t.`id`
        ");
        $tracks = $stmt->fetchAll();
    } catch (Throwable $e) {
        scan_log("Lyrics scan: query error: " . $e->getMessage());
        $progressDb->prepare("UPDATE `scan_status` SET `state`='error', `finished_at`=NOW(), `message`=? WHERE `id`=1")
           ->execute(['DB error: ' . substr($e->getMessage(), 0, 400)]);
        return 0;
    }

    $total = count($tracks);
    scan_log("Lyrics scan: found $total tracks without lyrics");

    if ($total === 0) {
        scan_log("Lyrics scan: all tracks already have lyrics");
        $progressDb->prepare("UPDATE `scan_status` SET `state`='finished', `finished_at`=NOW(), `message`=? WHERE `id`=1")
           ->execute(['Все треки уже имеют текст. Нечего сканировать.']);
        return 0;
    }

    $progressDb->prepare("UPDATE `scan_status` SET `total` = ? WHERE `id` = 1")->execute([$total]);
    scan_log("Lyrics scan: $total tracks without lyrics");

    $processed = 0;
    $found = 0;
    // CLI: нет web-timeout → обрабатываем всё за один запуск, выходим только
    // по флагу остановки. WEB fallback: мелкий батч чтобы успеть до FPM 30с.
    $batchSize  = $isCli ? 0 : 8;          // 0 = без лимита по количеству
    $timeBudget = $isCli ? 0 : 12;         // сек; 0 = без лимита. 12с + 15с/трек = 27с < 30с FPM
    $batchCount = 0;
    $startTime  = time();

    // Prepared statement для сохранения текста. Сохраняем ТОЛЬКО оригинальный
    // текст (требование: «не переводить»). Перевод не генерируется и не
    // сохраняется при массовом скане; кнопка «Перевести» в плеере работает
    // по запросу для отдельного трека.
    $insLyrics = $db->prepare(
        "INSERT INTO `lyrics` (`track_id`, `lyrics_text`, `source`)
         VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE `lyrics_text` = VALUES(`lyrics_text`), `source` = VALUES(`source`), `updated_at` = NOW()"
    );

    foreach ($tracks as $idx => $track) {
        // WEB fallback: проверяем бюджет ВРЕМЕНИ в начале итерации — чтобы не
        // начать медленный трек (до 12с), который превысит FPM timeout (30с).
        // CLI: $timeBudget=0 → проверка пропускается, идём до конца.
        if (!$isCli && $timeBudget > 0 && (time() - $startTime) >= $timeBudget) {
            scan_log("Lyrics scan: WEB time budget reached ($processed/$total, found $found). Returning for auto-continue.");
            $progressDb->prepare("UPDATE `scan_status` SET `state`='finished', `finished_at`=NOW(), `processed` = ?, `message` = ? WHERE `id` = 1")
               ->execute([$processed, "Пакет $processed/$total обработан. Найдено $found текстов. Продолжение..."]);
            return $processed;
        }
        // Check stop flag every 5 tracks
        if ($idx % 5 === 0) {
            $st = $progressDb->query("SELECT `state` FROM `scan_status` WHERE `id` = 1")->fetchColumn();
            if ($st === 'stopping') {
                scan_log("Lyrics scan stopped at $processed/$total");
                $progressDb->prepare("UPDATE `scan_status` SET `state`='finished', `finished_at`=NOW(), `message`=? WHERE `id`=1")
                   ->execute(["Остановлено. Обработано $processed/$total, найдено $found текстов."]);
                return $processed;
            }
            scan_update_progress($progressDb, $processed, $total,
                ($track['artist'] ?? '') . ' - ' . ($track['title'] ?? ''));
        }

        $artist = $track['artist'] ?? '';
        $title  = $track['title'] ?? $track['filename'] ?? '';

        if (empty($artist) || empty($title)) {
            $processed++;
            $batchCount++;
            continue;
        }

        // Per-track deadline: 15с на все источники (5с cap/source × ~3 источника).
        // CLI: мягкий бюджет для пропускной способности. WEB: плюс 12с timeBudget
        // сверху → худший случай 27с < 30с FPM.
        $lyrics = fetch_lyrics_from_apis($artist, $title, microtime(true) + 15.0);

        if ($lyrics) {
            $insLyrics->execute([$track['id'], $lyrics['text'], $lyrics['source']]);
            scan_log("Lyrics: found for #{$track['id']} {$artist} - {$title} ({$lyrics['source']})");
            $found++;
        }

        $processed++;
        $batchCount++;

        // Small delay to avoid rate-limiting
        usleep(100000); // 0.1 сек

        // WEB fallback: дополнительно возвращаемся после N треков, даже если
        // бюджет времени не исчерпан (быстрые треки) — чтобы прогресс и
        // auto-continue регулярно обновлялись. Возврат по времени — выше.
        if (!$isCli && $batchSize > 0 && $batchCount >= $batchSize) {
            scan_log("Lyrics scan: WEB batch (count) complete ($processed/$total, found $found). Returning for auto-continue.");
            $progressDb->prepare("UPDATE `scan_status` SET `state`='finished', `finished_at`=NOW(), `processed` = ?, `message` = ? WHERE `id` = 1")
               ->execute([$processed, "Пакет $processed/$total обработан. Найдено $found текстов. Продолжение..."]);
            return $processed;
        }
    }

    // All done
    scan_update_progress($progressDb, $processed, $total, '');
    $totalLyrics = (int)$db->query("SELECT COUNT(*) FROM `lyrics` WHERE `lyrics_text` IS NOT NULL")->fetchColumn();
    $totalTracks = (int)$db->query("SELECT COUNT(*) FROM `tracks`")->fetchColumn();
    scan_log("Lyrics scan finished: found $found of $total tracks | Total lyrics in DB: $totalLyrics/$totalTracks");
    $progressDb->prepare("UPDATE `scan_status` SET `state`='finished', `finished_at`=NOW(), `message`=? WHERE `id`=1")
       ->execute(["Готово. Тип: lyrics | Найдено: $found | Обработано: $processed/$total | Текстов в БД: $totalLyrics/$totalTracks"]);
    return $processed;
}


// Lyrics source functions вынесены в includes/lyrics_sources.php
require_once __DIR__ . "/lyrics_sources.php";

