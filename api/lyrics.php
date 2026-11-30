<?php
/**
 * Lyrics API.
 *
 * GET  /api/lyrics.php?track_id=N           — get cached lyrics (or empty)
 * POST /api/lyrics.php {action: search, track_id, artist, title}  — search via multiple APIs
 * POST /api/lyrics.php {action: translate, track_id}              — translate via Google
 * POST /api/lyrics.php {action: save, track_id, lyrics, translation}  — manual save
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/lyrics_sources.php';  // fetch_lyrics_from_apis + парсеры

Auth::requireLogin();
$db = Database::conn();

// Таблица lyrics создаётся миграцией 001 (baseline-схема).
// Никакого runtime CREATE TABLE здесь больше нет (P1-1).

// ---- GET: получить кэшированные тексты ----
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    // Диагностический эндпоинт: /api/lyrics.php?diag=1
    // P0-fix: только админ (иначе SSRF-amplification + info-disclosure любым залогиненным).
    // Превью ответов НЕ возвращаем — только code/error/resp_len.
    if (isset($_GET['diag'])) {
        Auth::requireAdmin();
        $diag = ['php_version' => PHP_VERSION, 'curl' => extension_loaded('curl') ? curl_version() : null];
        if (extension_loaded('curl')) {
            $tests = [];
            // === Переводчики ===
            [$resp, $code, $err] = curl_fetch('https://lingva.ml/api/v1/auto/ru/hello%20world', 10);
            $tests['translate_lingva'] = ['code' => $code, 'error' => $err, 'resp_len' => is_string($resp) ? strlen($resp) : 0];
            [$resp2, $code2, $err2] = curl_fetch('https://api.mymemory.translated.net/get?q=hello%20world&langpair=en|ru', 10);
            $tests['translate_mymemory'] = ['code' => $code2, 'error' => $err2, 'resp_len' => is_string($resp2) ? strlen($resp2) : 0];
            [$resp3, $code3, $err3] = curl_fetch('https://translate.googleapis.com/translate_a/single?client=gtx&sl=auto&tl=ru&dt=t&q=hello', 10);
            $tests['translate_googleapis'] = ['code' => $code3, 'error' => $err3, 'resp_len' => is_string($resp3) ? strlen($resp3) : 0];

            // === Источники текстов песен ===
            // Проверяем реальный поиск — "Metallica Nothing Else Matters"
            $lyricsSources = [
                'lyrsense'     => 'https://lyrsense.com/metallica/nothing_else_matters',
                'amalgama'     => 'https://www.amalgama-lab.com/songs/m/metallica/nothing_else_matters.shtml',
                'lyrics.ovh'   => 'https://api.lyrics.ovh/v1/Metallica/Nothing%20Else%20Matters',
                'lrclib.net'   => 'https://lrclib.net/api/get?artist_name=Metallica&track_name=Nothing%20Else%20Matters',
                'letras'       => 'https://www.letras.com/metallica/nothing-else-matters/',
                'musixmatch'   => 'https://www.musixmatch.com/search/Metallica%20Nothing%20Else%20Matters',
                'azlyrics'     => 'https://www.azlyrics.com/lyrics/metallica/nothingelsematters.html',
                'dfm'          => 'https://dfm.ru/search?q=Metallica%20Nothing%20Else%20Matters',
                'genius_search'=> 'https://genius.com/api/search?q=Metallica%20Nothing%20Else%20Matters',
                'genius_page'  => 'https://genius.com/Metallica-nothing-else-matters-lyrics',
            ];
            foreach ($lyricsSources as $name => $url) {
                [$lresp, $lcode, $lerr] = curl_fetch($url, 10);
                $tests['lyrics_' . $name] = [
                    'code' => $lcode,
                    'error' => $lerr,
                    'resp_len' => is_string($lresp) ? strlen($lresp) : 0,
                ];
            }
            $diag['tests'] = $tests;
        }
        json_response(['success' => true, 'diag' => $diag]);
    }

    $trackId = (int)($_GET['track_id'] ?? 0);
    if ($trackId <= 0) json_error('track_id required', 400);

    $stmt = $db->prepare("SELECT `lyrics_text`, `translation_ru`, `source` FROM `lyrics` WHERE `track_id` = ?");
    $stmt->execute([$trackId]);
    $row = $stmt->fetch();

    json_response([
        'success' => true,
        'data' => $row ?: ['lyrics_text' => null, 'translation_ru' => null, 'source' => null],
    ]);
}

// ---- POST ----
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_error('Method not allowed', 405);
if (!Csrf::verify()) json_error('CSRF', 419);

$action = $_POST['action'] ?? '';

// fetchUrl удалён — был почти полной копией curl_fetch() из includes/lyrics_sources.php
// (тот же User-Agent, IPv4, SSL-verify, follow-redirects, плюс 5s cap и file_get_contents
// fallback). Все вызовы переведены на curl_fetch, где централизованно живёт SSRF-защита
// (CURLOPT_PROTOCOLS / REDIR_PROTOCOLS / MAXFILESIZE).

// =========================================================
//  SEARCH — try multiple lyrics APIs
// =========================================================
if ($action === 'search') {
    $trackId = (int)($_POST['track_id'] ?? 0);
    $artist  = trim((string)($_POST['artist'] ?? ''));
    $title   = trim((string)($_POST['title'] ?? ''));

    if ($trackId <= 0 || $artist === '' || $title === '') {
        json_error('track_id, artist, title required', 400);
    }

    $lyrics = '';
    $source = '';
    $translation = '';  // если источник вернул перевод (lyrsense, amalgama)
    $errors = [];

    // Используем общую функцию из scanner_lib.php — она пробует 9 источников:
    // lyrics.ovh, lrclib, Genius, AZLyrics, letras, Musixmatch, lyrsense, amalgama, dfm
    // lyrsense и amalgama возвращают ещё и перевод
    $result = fetch_lyrics_from_apis($artist, $title);
    if ($result) {
        $lyrics = $result['text'];
        $source = $result['source'];
        $translation = $result['translation'] ?? '';
    }

    if ($lyrics) {
        // Cache in DB — если есть перевод (lyrsense, amalgama), сохраняем и его
        if ($translation) {
            $db->prepare(
                "INSERT INTO `lyrics` (`track_id`, `lyrics_text`, `translation_ru`, `source`)
                 VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE `lyrics_text` = VALUES(`lyrics_text`), `translation_ru` = VALUES(`translation_ru`), `source` = VALUES(`source`), `updated_at` = NOW()"
            )->execute([$trackId, $lyrics, $translation, $source]);
            json_response(['success' => true, 'lyrics' => $lyrics, 'translation' => $translation, 'source' => $source]);
        } else {
            $db->prepare(
                "INSERT INTO `lyrics` (`track_id`, `lyrics_text`, `source`)
                 VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE `lyrics_text` = VALUES(`lyrics_text`), `source` = VALUES(`source`), `updated_at` = NOW()"
            )->execute([$trackId, $lyrics, $source]);
            json_response(['success' => true, 'lyrics' => $lyrics, 'source' => $source]);
        }
    }

    // All APIs failed
    json_response([
        'success' => false,
        'error' => 'Текст не найден. Попробуйте ввести вручную.',
        'errors' => $errors,
        'lyrics' => '',
    ]);
}

// =========================================================
//  TRANSLATE — Lingva primary, MyMemory fallback, Google last
// =========================================================
if ($action === 'translate') {
    $trackId = (int)($_POST['track_id'] ?? 0);
    if ($trackId <= 0) json_error('track_id required', 400);

    $stmt = $db->prepare("SELECT `lyrics_text` FROM `lyrics` WHERE `track_id` = ?");
    $stmt->execute([$trackId]);
    $lyrics = $stmt->fetchColumn();

    if (!$lyrics) json_error('Сначала найдите текст песни', 400);

    $lyrics = (string)$lyrics;
    $translated = '';
    $errors = [];
    $googleBlocked = false;

    // === API переводчиков ===
    // Внимание: Google Cloud Translation API недоступен в РФ без VPN,
    // поэтому не используем его. Используем только бесплатные публичные API.

    // Lingva Translate — публичный Google Translate прокси.
    // Только 1 инстанс для скорости (если упадёт — fallback на MyMemory/Google).
    $lingvaInstances = [
        'https://lingva.ml/api/v1/auto/ru/',
    ];

    // Разбиваем на группы для перевода.
    // Стратегия: группы до 8 строк ИЛИ до 400 символов (что раньше).
    // Это покрывает два случая:
    // 1. Нормальные песни с переносами строк — группа = куплет (8 строк)
    // 2. Тексты без переносов (всё в одной строке) — бьём по 400 символов
    $lines = explode("\n", $lyrics);
    $MAX_GROUP_LINES = 8;
    $MAX_GROUP_CHARS = 400;  // оставляем запас от лимита MyMemory 500
    $groups = [];
    $currentGroup = '';
    $currentLineCount = 0;
    foreach ($lines as $line) {
        // Если строка длиннее лимита — разбиваем её на части по словам
        if (strlen($line) > $MAX_GROUP_CHARS) {
            // Сначала закрываем текущую группу
            if ($currentGroup !== '') {
                $groups[] = $currentGroup;
                $currentGroup = '';
                $currentLineCount = 0;
            }
            // Разбиваем длинную строку по словам
            $words = explode(' ', $line);
            $currentPart = '';
            foreach ($words as $word) {
                if (strlen($currentPart . ' ' . $word) > $MAX_GROUP_CHARS) {
                    if ($currentPart) $groups[] = $currentPart;
                    $currentPart = $word;
                } else {
                    $currentPart = $currentPart ? $currentPart . ' ' . $word : $word;
                }
            }
            if ($currentPart) $groups[] = $currentPart;
            continue;
        }
        // Проверяем, поместится ли строка в текущую группу
        $candidateGroup = $currentGroup ? $currentGroup . "\n" . $line : $line;
        if ($currentLineCount >= $MAX_GROUP_LINES || strlen($candidateGroup) > $MAX_GROUP_CHARS) {
            // Группа заполнена — закрываем и начинаем новую
            if ($currentGroup) $groups[] = $currentGroup;
            $currentGroup = $line;
            $currentLineCount = 1;
        } else {
            $currentGroup = $candidateGroup;
            $currentLineCount++;
        }
    }
    if ($currentGroup) $groups[] = $currentGroup;

    foreach ($groups as $i => $chunk) {
        $chunkTranslated = '';

        // Пропускаем пустые группы (между куплетами)
        if (!trim($chunk)) {
            $translated .= "\n";
            continue;
        }

        // --- Попытка 1: Lingva Translate (ПЕРВИЧНЫЙ) ---
        foreach ($lingvaInstances as $instanceUrl) {
            $url = $instanceUrl . rawurlencode($chunk);
            [$resp, $code, $err] = curl_fetch($url, 8);  // 8 сек — для скорости
            $host = parse_url($instanceUrl, PHP_URL_HOST);

            if ($err && strpos($err, 'errno=0') === false) {
                $errors[] = "lingva($host): $err";
                continue;
            }
            if ($code !== 200) {
                $errors[] = "lingva($host): HTTP $code";
                continue;
            }
            $data = json_decode((string)$resp, true);
            if (!is_array($data)) {
                $errors[] = "lingva($host): invalid JSON";
                continue;
            }
            $text = trim((string)($data['translation'] ?? ''));
            // Проверка: перевод не должен быть равен оригиналу
            if ($text && strtolower($text) !== strtolower($chunk)) {
                $chunkTranslated = $text;
                break;
            }
            $errors[] = "lingva($host): empty or same-as-source translation";
        }

        // --- Попытка 2: MyMemory (FALLBACK) ---
        // MyMemory НЕ поддерживает "auto" — нужно угадать язык
        if (!$chunkTranslated) {
            // MyMemory лимит ~500 байт на запрос — группа может быть длинной,
            // поэтому переводим построчно внутри группы
            $subLines = explode("\n", $chunk);
            $myMemoryText = '';
            $myMemoryFailed = false;
            $sourceLangs = ['en', 'es', 'de', 'fr'];  // сокращённый список — для скорости

            foreach ($subLines as $subIdx => $subLine) {
                if (!trim($subLine)) {
                    $myMemoryText .= "\n";
                    continue;
                }
                $subText = '';
                $subLineLower = strtolower(trim($subLine));
                foreach ($sourceLangs as $lang) {
                    $url = 'https://api.mymemory.translated.net/get?q=' . rawurlencode($subLine) . '&langpair=' . $lang . '|ru';
                    [$resp2, $code2, $err2] = curl_fetch($url, 8);  // 8 сек
                    if ($err2 && strpos($err2, 'errno=0') === false) continue;
                    if ($code2 !== 200) continue;
                    $data2 = json_decode((string)$resp2, true);
                    $text = trim((string)($data2['responseData']['translatedText'] ?? ''));
                    $textLower = strtolower($text);
                    if (!$text) continue;
                    if (stripos($text, 'MYMEMORY WARNING') !== false) continue;
                    if (stripos($text, 'INVALID LANGUAGE PAIR') !== false) continue;
                    if (stripos($text, 'PLEASE SELECT TWO DISTINCT LANGUAGES') !== false) continue;
                    if ($textLower === $subLineLower) continue;
                    similar_text($textLower, $subLineLower, $percent);
                    if ($percent > 85) continue;
                    $subText = $text;
                    break;
                }
                if ($subText) {
                    $myMemoryText .= $subText . "\n";
                } else {
                    // Если не смогли перевести строку — оставляем оригинал
                    $myMemoryText .= $subLine . "\n";
                }
            }
            if ($myMemoryText) {
                $chunkTranslated = trim($myMemoryText);
            }
        }

        // --- Попытка 3: Google Translate неофициальный (FALLBACK) ---
        if (!$chunkTranslated && !$googleBlocked) {
            $url3 = 'https://translate.googleapis.com/translate_a/single?client=gtx&sl=auto&tl=ru&dt=t&q=' . rawurlencode($chunk);
            [$resp3, $code3, $err3] = curl_fetch($url3, 8);  // 8 сек

            if ($code3 === 429) {
                $googleBlocked = true;
                $errors[] = 'googleapis: HTTP 429 (rate limited)';
            } else if ($code3 === 200 && !$err3) {
                $data3 = json_decode((string)$resp3, true);
                if (is_array($data3) && isset($data3[0])) {
                    foreach ($data3[0] as $segment) {
                        if (isset($segment[0])) $chunkTranslated .= $segment[0];
                    }
                }
            }
            if (!$chunkTranslated) {
                $errors[] = 'googleapis: ' . ($err3 ?: "HTTP $code3");
            }
        }

        if ($chunkTranslated) {
            $translated .= $chunkTranslated . "\n";
        } else {
            // Все попытки провалились — оставляем оригинал
            $translated .= $chunk . "\n";
            Logger::error('lyrics', 'translate group failed', ['group' => $i, 'errors' => implode('; ', $errors)]);
        }
    }

    if ($translated === '') {
        json_response([
            'success' => false,
            'error' => 'Не удалось перевести. Все сервисы перевода недоступны. ' .
                       'Ошибки: ' . implode('; ', array_slice($errors, -5)),
            'errors' => $errors,
        ], 502);
    }

    // Сохраняем перевод в БД
    $db->prepare(
        "INSERT INTO `lyrics` (`track_id`, `translation_ru`)
         VALUES (?, ?)
         ON DUPLICATE KEY UPDATE `translation_ru` = VALUES(`translation_ru`), `updated_at` = NOW()"
    )->execute([$trackId, $translated]);

    json_response(['success' => true, 'translation' => $translated]);
}

// =========================================================
//  SAVE — manual lyrics entry
// =========================================================
if ($action === 'save') {
    $trackId    = (int)($_POST['track_id'] ?? 0);
    $lyricsText = (string)($_POST['lyrics'] ?? '');
    $translation = (string)($_POST['translation'] ?? '');

    if ($trackId <= 0) json_error('track_id required', 400);

    // P0-fix: лимит длины — защита от записи гигантских текстов в TEXT-поле (OOM/DoS).
    // 50 000 символов с запасом покрывают любые тексты песен + переводы.
    if (strlen($lyricsText) > 50000 || strlen($translation) > 50000) {
        json_error('Текст слишком длинный (макс. 50 000 символов)', 413);
    }

    $db->prepare(
        "INSERT INTO `lyrics` (`track_id`, `lyrics_text`, `translation_ru`, `source`)
         VALUES (?, ?, ?, 'manual')
         ON DUPLICATE KEY UPDATE
            `lyrics_text` = VALUES(`lyrics_text`),
            `translation_ru` = VALUES(`translation_ru`),
            `source` = 'manual',
            `updated_at` = NOW()"
    )->execute([$trackId, $lyricsText, $translation]);

    json_response(['success' => true, 'message' => 'Сохранено']);
}

// =========================================================
//  CLEAR — удалить текст песни и перевод из БД
// =========================================================
if ($action === 'clear') {
    $trackId = (int)($_POST['track_id'] ?? 0);
    if ($trackId <= 0) json_error('track_id required', 400);

    // Удаляем всю запись (и lyrics_text, и translation_ru)
    $stmt = $db->prepare("DELETE FROM `lyrics` WHERE `track_id` = ?");
    $stmt->execute([$trackId]);
    $deleted = $stmt->rowCount();

    json_response([
        'success' => true,
        'message' => $deleted > 0 ? 'Текст удалён' : 'Текст не найден (ничего не удалено)',
        'deleted' => $deleted,
    ]);
}

json_error('Unknown action', 400);
