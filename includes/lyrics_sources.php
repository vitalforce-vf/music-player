<?php
/**
 * Lyrics source functions — shared by api/lyrics.php and includes/scanner_lib.php.
 * Извлечено в отдельный файл для лёгкого подключения без тяжёлого scanner_lib.php.
 *
 * Источники (по порядку, перевод-первый — приоритет источникам с рус. переводом):
 * 1. lyrsense.com — ТЕКСТ (англ.) + ПЕРЕВОД (рус.) — приоритет: даёт перевод
 * 2. amalgama-lab.com — ТЕКСТ (англ.) + ПЕРЕВОД (рус.) — приоритет: даёт перевод
 * 3. lyrics.ovh — простой REST API (часто пустой/неправильный язык — gated)
 * 4. lrclib.net — synced lyrics (free API, фильтр по языку)
 * 5. letras.com — HTML-парсинг (испано/португальский — gated)
 * 6. Musixmatch — HTML + поиск
 * 7. AZLyrics — HTML-парсинг (англоязычный архив)
 * 8. dfm.ru — поиск текстов
 * 9. Genius — поиск + HTML-парсинг (английский-ориентированный)
 *
 * Каждый результат проходит через lyrics_looks_english() — текст с >30%
 * нелатинских символов (CJK, Hangul, Cyrillic) отклоняется, и поиск
 * продолжается следующими источниками. Это фиксит случай, когда lyrics.ovh
 * или lrclib возвращают корейский/китайский текст для известной англоязычной
 * песни (например, "Joy — Hello").
 */

declare(strict_types=1);

/**
 * Эвристика: выглядит ли текст как английский (латиница-доминантный).
 * Считает долю латинских букв среди всех букв (без пробелов/пунктуации/цифр).
 * Возвращает true если ≥70% латиницы ИЛИ текст слишком короткий для оценки
 * (короткие обрабатывает вызывающий — лучше вернуть что-то, чем ничего).
 */
function lyrics_looks_english(string $text): bool
{
    // Убираем пробелы, пунктуацию, цифры — оставляем только буквы.
    $letters = preg_replace('/[\s\p{P}\p{N}]+/u', '', $text);
    if ($letters === '' ) return true;
    $total = mb_strlen($letters);
    if ($total < 20) return true;  // слишком короткий — не оцениваем
    $latin = preg_match_all('/[A-Za-z]/', $letters);
    return ($latin / $total) >= 0.70;
}

/**
 * Try multiple lyrics APIs to find ENGLISH text.
 * Возвращает ['text' => string, 'source' => string, 'translation'? => string] или null.
 *
 * Источники перебираются в порядке английский-первый (см. header). Каждый
 * результат проверяется lyrics_looks_english(): не-латинские тексты
 * (корейский, китайский, и т.п.) отклоняются — поиск продолжается.
 */
function fetch_lyrics_from_apis(string $artist, string $title, float $deadline = 0.0): ?array
{
    $artist = trim($artist);
    $title  = trim($title);
    if ($artist === '' || $title === '') return null;

    // $deadline (microtime, absolute) — бюджет на один трек. Источники
    // перебираются пока бюджет не исчерпан; каждый curl capped на 5с (см.
    // curl_fetch). В CLI это 15с/трек, в WEB-fallback — мягкое ограничение
    // для пропускной способности (безопасность по времени — в run_lyrics_scan).
    $over = static function () use ($deadline): bool {
        return $deadline > 0.0 && microtime(true) >= $deadline;
    };

    // --- Источник 1: lyrsense.com (ТЕКСТ англ. + ПЕРЕВОД рус.) ---
    if ($over()) return null;
    // Русскоязычный сайт с параллельными переводами. Поле 'text' — английский оригинал.
    // URL формат: https://lyrsense.com/{artist_slug}/{song_slug}
    // slug = lowercase, пробелы → '_', спецсимволы убираются
    $lyrArtist = strtolower(preg_replace('/[^a-z0-9]+/', '_', $artist));
    $lyrTitle = strtolower(preg_replace('/[^a-z0-9]+/', '_', $title));
    $lyrArtist = trim($lyrArtist, '_');
    $lyrTitle = trim($lyrTitle, '_');
    if ($lyrArtist && $lyrTitle) {
        $url = 'https://lyrsense.com/' . $lyrArtist . '/' . $lyrTitle;
        [$resp, $code, $err] = curl_fetch($url, 10);
        $result = null;
        if (!$err && $code === 200 && $resp) {
            $result = extract_lyrsense_lyrics((string)$resp);
            if ($result && strlen($result['text']) > 50 && lyrics_looks_english($result['text'])) {
                return $result;  // ['text' => ..., 'translation' => ..., 'source' => 'lyrsense']
            }
        }
        // Fallback: пробуем поиск через /search?q=
        if (!$result || strlen($result['text']) <= 50) {
            $searchUrl = 'https://lyrsense.com/search?q=' . rawurlencode($artist . ' ' . $title);
            [$sresp, $scode, $serr] = curl_fetch($searchUrl, 10);
            if (!$serr && $scode === 200 && $sresp) {
                // Ищем ссылку на страницу песни
                if (preg_match('/href="(\/[^"]+\/[^"]+)"/', (string)$sresp, $m)) {
                    [$lresp, $lcode, $lerr] = curl_fetch('https://lyrsense.com' . $m[1], 10);
                    if (!$lerr && $lcode === 200 && $lresp) {
                        $result = extract_lyrsense_lyrics((string)$lresp);
                        if ($result && strlen($result['text']) > 50 && lyrics_looks_english($result['text'])) {
                            return $result;
                        }
                    }
                }
            }
        }
    }

    // --- Источник 2: amalgama-lab.com (ТЕКСТ англ. + ПЕРЕВОД рус.) ---
    if ($over()) return null;
    // URL формат: https://www.amalgama-lab.com/songs/{первая_буква}/{artist}/{song}.shtml
    // artist/song — lowercase, пробелы → '_'
    $amaArtist = strtolower(preg_replace('/[^a-z0-9]+/', '_', $artist));
    $amaTitle = strtolower(preg_replace('/[^a-z0-9]+/', '_', $title));
    $amaArtist = trim($amaArtist, '_');
    $amaTitle = trim($amaTitle, '_');
    $firstLetter = substr($amaArtist, 0, 1);
    if ($amaArtist && $amaTitle && $firstLetter) {
        $url = 'https://www.amalgama-lab.com/songs/' . $firstLetter . '/' . $amaArtist . '/' . $amaTitle . '.shtml';
        [$resp, $code, $err] = curl_fetch($url, 10);
        if (!$err && $code === 200 && $resp) {
            $result = extract_amalgama_lyrics((string)$resp);
            if ($result && strlen($result['text']) > 50 && lyrics_looks_english($result['text'])) {
                return $result;
            }
        }
    }

    // --- Источник 3: lyrics.ovh (часто пустой/неправильный язык — gated) ---
    if ($over()) return null;
    $url = 'https://api.lyrics.ovh/v1/' . rawurlencode($artist) . '/' . rawurlencode($title);
    [$resp, $code, $err] = curl_fetch($url, 10);
    if (!$err && $code === 200) {
        $data = json_decode((string)$resp, true);
        $text = trim((string)($data['lyrics'] ?? ''));
        if ($text !== '' && strlen($text) > 50 && lyrics_looks_english($text)) {
            return ['text' => $text, 'source' => 'lyrics.ovh'];
        }
    }

    // --- Источник 4: lrclib.net (free API, фильтр по языку) ---
    if ($over()) return null;
    // Сначала точный match через /api/get; если непустой и английский — берём.
    // Иначе пробуем /api/search и выбираем первую запись с lang='en'.
    $url = 'https://lrclib.net/api/get?artist_name=' . rawurlencode($artist) . '&track_name=' . rawurlencode($title);
    [$resp, $code, $err] = curl_fetch($url, 10);
    if (!$err && $code === 200) {
        $data = json_decode((string)$resp, true);
        $text = trim((string)($data['plainLyrics'] ?? ''));
        if ($text === '') {
            $synced = trim((string)($data['syncedLyrics'] ?? ''));
            if ($synced) {
                $text = trim(preg_replace('/\[[\d:.]+\]/', '', $synced));
            }
        }
        if ($text && strlen($text) > 50 && lyrics_looks_english($text)) {
            return ['text' => $text, 'source' => 'lrclib.net'];
        }
    }
    // lrclib /api/search — несколько матчей, выбираем английский.
    $searchUrl = 'https://lrclib.net/api/search?q=' . rawurlencode($artist . ' ' . $title);
    [$resp, $code, $err] = curl_fetch($searchUrl, 10);
    if (!$err && $code === 200) {
        $results = json_decode((string)$resp, true);
        if (is_array($results)) {
            // Первый проход: lang='en' (точный язык).
            foreach ($results as $r) {
                $lang = $r['lang'] ?? '';
                $text = trim((string)($r['plainLyrics'] ?? ''));
                if ($text === '') {
                    $synced = trim((string)($r['syncedLyrics'] ?? ''));
                    if ($synced) $text = trim(preg_replace('/\[[\d:.]+\]/', '', $synced));
                }
                if ($text && strlen($text) > 50 && $lang === 'en' && lyrics_looks_english($text)) {
                    return ['text' => $text, 'source' => 'lrclib.net'];
                }
            }
            // Второй проход: lang пустой/null, но текст выглядит английским.
            foreach ($results as $r) {
                $lang = $r['lang'] ?? null;
                $text = trim((string)($r['plainLyrics'] ?? ''));
                if ($text === '') {
                    $synced = trim((string)($r['syncedLyrics'] ?? ''));
                    if ($synced) $text = trim(preg_replace('/\[[\d:.]+\]/', '', $synced));
                }
                if ($text && strlen($text) > 50 && !$lang && lyrics_looks_english($text)) {
                    return ['text' => $text, 'source' => 'lrclib.net'];
                }
            }
        }
    }

    // --- Источник 5: letras.com (испано/португальский — gated) ---
    if ($over()) return null;
    // Формат URL: https://www.letras.com/{artist}/{title-slug}/
    // slug = lowercase, пробелы → '-'
    $leArtist = strtolower(trim(preg_replace('/[^a-z0-9]+/', '-', $artist), '-'));
    $leTitle = strtolower(trim(preg_replace('/[^a-z0-9]+/', '-', $title), '-'));
    if ($leArtist && $leTitle) {
        $url = 'https://www.letras.com/' . $leArtist . '/' . $leTitle . '/';
        [$resp, $code, $err] = curl_fetch($url, 10);
        if (!$err && $code === 200 && $resp) {
            $text = extract_letras_lyrics((string)$resp);
            if ($text && strlen($text) > 50 && lyrics_looks_english($text)) {
                return ['text' => $text, 'source' => 'letras'];
            }
        }
    }

    // --- Источник 6: Musixmatch (HTML + поиск) ---
    if ($over()) return null;
    // Musixmatch использует JS-рендер, но иногда текст виден в HTML
    $mxUrl = 'https://www.musixmatch.com/search/' . rawurlencode($artist . ' ' . $title);
    [$resp, $code, $err] = curl_fetch($mxUrl, 10);
    if (!$err && $code === 200 && $resp) {
        // Ищем ссылку на страницу текста
        $html = (string)$resp;
        if (preg_match('/href="(\/lyrics\/[^"]+)"/', $html, $m)) {
            [$lresp, $lcode, $lerr] = curl_fetch('https://www.musixmatch.com' . $m[1], 10);
            if (!$lerr && $lcode === 200 && $lresp) {
                $text = extract_musixmatch_lyrics((string)$lresp);
                if ($text && strlen($text) > 50 && lyrics_looks_english($text)) {
                    return ['text' => $text, 'source' => 'musixmatch'];
                }
            }
        }
    }

    // --- Источник 7: AZLyrics (англоязычный архив) ---
    if ($over()) return null;
    // Формат URL: https://www.azlyrics.com/lyrics/{artist}/{title}.html
    // artist/title — lowercase, без пробелов (заменяем на ничего)
    $azArtist = preg_replace('/[^a-z0-9]/', '', strtolower($artist));
    $azTitle = preg_replace('/[^a-z0-9]/', '', strtolower($title));
    if ($azArtist && $azTitle) {
        $url = 'https://www.azlyrics.com/lyrics/' . $azArtist . '/' . $azTitle . '.html';
        [$resp, $code, $err] = curl_fetch($url, 10);
        if (!$err && $code === 200 && $resp) {
            $text = extract_azlyrics_lyrics((string)$resp);
            if ($text && strlen($text) > 50 && lyrics_looks_english($text)) {
                return ['text' => $text, 'source' => 'azlyrics'];
            }
        }
    }

    // --- Источник 8: dfm.ru (поиск текстов через radio-сайт) ---
    if ($over()) return null;
    // dfm.ru — радио-сайт, но может содержать тексты песен
    $dfmUrl = 'https://dfm.ru/search?q=' . rawurlencode($artist . ' ' . $title);
    [$resp, $code, $err] = curl_fetch($dfmUrl, 10);
    if (!$err && $code === 200 && $resp) {
        // Ищем ссылку на страницу текста
        $html = (string)$resp;
        if (preg_match('/href="(\/text\/[^"]+)"/', $html, $m)) {
            [$lresp, $lcode, $lerr] = curl_fetch('https://dfm.ru' . $m[1], 10);
            if (!$lerr && $lcode === 200 && $lresp) {
                $text = extract_dfm_lyrics((string)$lresp);
                if ($text && strlen($text) > 50 && lyrics_looks_english($text)) {
                    return ['text' => $text, 'source' => 'dfm'];
                }
            }
        }
    }

    // --- Источник 9: Genius (английский-первый, лучший шанс) ---
    // Genius — англоязычный архив, обычно возвращает правильный английский текст
    // для англоязычных песен. HTML-структура часто меняется — пробуем несколько селекторов.
    if ($over()) return null;
    $searchUrl = 'https://genius.com/api/search?q=' . rawurlencode($artist . ' ' . $title);
    [$resp, $code, $err] = curl_fetch($searchUrl, 8);
    if (!$err && $code === 200) {
        $data = json_decode((string)$resp, true);
        $hits = $data['response']['hits'] ?? [];
        foreach ($hits as $hit) {
            $fullTitle = strtolower($hit['result']['full_title'] ?? '');
            $gArtist = strtolower($hit['result']['primary_artist']['name'] ?? '');
            if (strpos($fullTitle, strtolower($title)) !== false &&
                (strpos($gArtist, strtolower($artist)) !== false ||
                 strpos(strtolower($artist), $gArtist) !== false)) {
                $path = $hit['result']['path'] ?? '';
                if ($path) {
                    [$lresp, $lcode, $lerr] = curl_fetch('https://genius.com' . $path, 10);
                    if (!$lerr && $lcode === 200 && $lresp) {
                        $html = (string)$lresp;
                        $text = extract_genius_lyrics($html);
                        if ($text && strlen($text) > 50 && lyrics_looks_english($text)) {
                            return ['text' => $text, 'source' => 'genius'];
                        }
                    }
                }
                break;
            }
        }
    }

    return null;
}

/**
 * Извлечение текста из HTML-страницы Genius.
 * Пробуем несколько селекторов, т.к. Genius меняет структуру.
 */
function extract_genius_lyrics(string $html): string
{
    // Способ 1: data-lyrics-container="true" (новый формат)
    if (preg_match_all('/data-lyrics-container="true"[^>]*>(.*?)<\/div>/s', $html, $matches)) {
        $text = implode("\n", $matches[1]);
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5);
        $text = preg_replace('/\n{3,}/', "\n\n", trim($text));
        if (strlen($text) > 50) return $text;
    }

    // Способ 2: <div class="lyrics">...</div> (старый формат)
    if (preg_match('/<div class="lyrics"[^>]*>(.*?)<\/div>/s', $html, $m)) {
        $text = strip_tags($m[1]);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5);
        $text = preg_replace('/\n{3,}/', "\n\n", trim($text));
        if (strlen($text) > 50) return $text;
    }

    // Способ 3: JSON-LD с lyrics в структуре страницы
    if (preg_match('/<script type="application\/ld\+json"[^>]*>(.*?)<\/script>/s', $html, $m)) {
        $data = json_decode($m[1], true);
        $text = trim((string)($data['recordingOf']['lyrics']['text'] ?? ''));
        if (strlen($text) > 50) return $text;
    }

    // Способ 4: __NEXT_DATA__ JSON (React hydration)
    if (preg_match('/<script id="__NEXT_DATA__"[^>]*>(.*?)<\/script>/s', $html, $m)) {
        $data = json_decode($m[1], true);
        // Глубокий поиск lyrics в структуре
        $text = find_lyrics_in_array($data);
        if ($text && strlen($text) > 50) return $text;
    }

    return '';
}

/**
 * Рекурсивный поиск текста песни в массиве (для Genius __NEXT_DATA__).
 */
function find_lyrics_in_array($arr): string
{
    if (!is_array($arr)) return '';
    foreach ($arr as $key => $val) {
        if (is_string($val) && (stripos($key, 'lyric') !== false || stripos($key, 'body') !== false)) {
            if (strlen($val) > 100 && (strpos($val, "\n") !== false || substr_count($val, ' ') > 10)) {
                return $val;
            }
        }
        if (is_array($val)) {
            $found = find_lyrics_in_array($val);
            if ($found) return $found;
        }
    }
    return '';
}

/**
 * Извлечение текста из AZLyrics.
 * Текст в <div> после комментариев <!-- usage of azlyrics.com content -->
 */
function extract_azlyrics_lyrics(string $html): string
{
    // AZLyrics: текст между <!-- usage of azlyrics.com content --> и <!-- end -->
    if (preg_match('/<!-- usage of azlyrics\.com content -->(.*?)<!-- end of -->/s', $html, $m)) {
        $text = strip_tags($m[1]);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5);
        $text = preg_replace('/\n{3,}/', "\n\n", trim($text));
        return $text;
    }
    // Альтернативный селектор
    if (preg_match('/<div[^>]*class="[^"]*col-xs-12[^"]*"[^>]*>(.*?)<\/div>/s', $html, $m)) {
        if (strpos($m[1], '<br') !== false) {
            $text = strip_tags(str_replace(['<br>', '<br/>', '<br />'], "\n", $m[1]));
            $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5);
            $text = preg_replace('/\n{3,}/', "\n\n", trim($text));
            if (strlen($text) > 50) return $text;
        }
    }
    return '';
}

/**
 * Извлечение текста из letras.com.
 */
function extract_letras_lyrics(string $html): string
{
    // letras.com: <div class="cnt-letra p402_premium">...</div>
    if (preg_match('/<div[^>]*class="[^"]*cnt-letra[^"]*"[^>]*>(.*?)<\/div>\s*<\/div>/s', $html, $m)) {
        $text = str_replace(['<br>', '<br/>', '<br />'], "\n", $m[1]);
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5);
        $text = preg_replace('/\n{3,}/', "\n\n", trim($text));
        return $text;
    }
    // Альтернативный селектор — p теги внутри
    if (preg_match_all('/<p[^>]*>(.*?)<\/p>/s', $html, $m)) {
        $text = '';
        foreach ($m[1] as $p) {
            $p = strip_tags($p);
            $p = html_entity_decode($p, ENT_QUOTES | ENT_HTML5);
            if (trim($p)) $text .= trim($p) . "\n";
        }
        $text = preg_replace('/\n{3,}/', "\n\n", trim($text));
        if (strlen($text) > 100) return $text;
    }
    return '';
}

/**
 * Извлечение текста из Musixmatch.
 * Musixmatch часто требует JS, но иногда текст в HTML.
 */
function extract_musixmatch_lyrics(string $html): string
{
    // Способ 1: <span class="lyrics__content__ok">...</span>
    if (preg_match_all('/<span[^>]*class="[^"]*lyrics__content[^"]*"[^>]*>(.*?)<\/span>/s', $html, $matches)) {
        $text = implode("\n", $matches[1]);
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5);
        $text = preg_replace('/\n{3,}/', "\n\n", trim($text));
        return $text;
    }
    // Способ 2: <div class="mxm-lyric">...</div>
    if (preg_match('/<div[^>]*class="[^"]*mxm-lyric[^"]*"[^>]*>(.*?)<\/div>/s', $html, $m)) {
        $text = str_replace(['<br>', '<br/>', '<br />'], "\n", $m[1]);
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5);
        $text = preg_replace('/\n{3,}/', "\n\n", trim($text));
        return $text;
    }
    // Способ 3: JSON в __NEXT_DATA__
    if (preg_match('/<script id="__NEXT_DATA__"[^>]*>(.*?)<\/script>/s', $html, $m)) {
        $data = json_decode($m[1], true);
        $text = find_lyrics_in_array($data);
        if ($text) return $text;
    }
    return '';
}

/**
 * Извлечение текста И перевода из lyrsense.com.
 * lyrsense — русскоязычный сайт с параллельными переводами.
 * Возвращает ['text' => string, 'translation' => string, 'source' => 'lyrsense']
 * или null если текст не найден.
 */
function extract_lyrsense_lyrics(string $html): ?array
{
    $text = '';
    $translation = '';

    // Способ 1: текст в <div class="text-en">...</div> и перевод в <div class="text-ru">...</div>
    if (preg_match('/<div[^>]*class="[^"]*text-en[^"]*"[^>]*>(.*?)<\/div>/s', $html, $m)) {
        $text = strip_tags(str_replace(['<br>', '<br/>', '<br />'], "\n", $m[1]));
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5);
        $text = preg_replace('/\n{3,}/', "\n\n", trim($text));
    }
    if (preg_match('/<div[^>]*class="[^"]*text-ru[^"]*"[^>]*>(.*?)<\/div>/s', $html, $m)) {
        $translation = strip_tags(str_replace(['<br>', '<br/>', '<br />'], "\n", $m[1]));
        $translation = html_entity_decode($translation, ENT_QUOTES | ENT_HTML5);
        $translation = preg_replace('/\n{3,}/', "\n\n", trim($translation));
    }

    // Способ 2: текст в <div id="lyrics"> и перевод в <div id="translation">
    if (!$text && preg_match('/<div[^>]*id="[^"]*lyrics[^"]*"[^>]*>(.*?)<\/div>/s', $html, $m)) {
        $text = strip_tags(str_replace(['<br>', '<br/>', '<br />'], "\n", $m[1]));
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5);
        $text = preg_replace('/\n{3,}/', "\n\n", trim($text));
    }
    if (!$translation && preg_match('/<div[^>]*id="[^"]*translation[^"]*"[^>]*>(.*?)<\/div>/s', $html, $m)) {
        $translation = strip_tags(str_replace(['<br>', '<br/>', '<br />'], "\n", $m[1]));
        $translation = html_entity_decode($translation, ENT_QUOTES | ENT_HTML5);
        $translation = preg_replace('/\n{3,}/', "\n\n", trim($translation));
    }

    // Способ 3: парсинг через <p> теги — оригинал и перевод чередуются
    if (!$text && preg_match_all('/<p[^>]*>(.*?)<\/p>/s', $html, $m)) {
        $allText = '';
        foreach ($m[1] as $p) {
            $p = strip_tags($p);
            $p = html_entity_decode($p, ENT_QUOTES | ENT_HTML5);
            if (trim($p)) $allText .= trim($p) . "\n";
        }
        if (strlen($allText) > 100) {
            $text = preg_replace('/\n{3,}/', "\n\n", trim($allText));
        }
    }

    // Способ 4: JSON-LD с lyrics
    if (!$text && preg_match('/<script type="application\/ld\+json"[^>]*>(.*?)<\/script>/s', $html, $m)) {
        $data = json_decode($m[1], true);
        $text = trim((string)($data['recordingOf']['lyrics']['text'] ?? ''));
    }

    // Способ 5: __NEXT_DATA__ (React)
    if (!$text && preg_match('/<script id="__NEXT_DATA__"[^>]*>(.*?)<\/script>/s', $html, $m)) {
        $data = json_decode($m[1], true);
        $text = find_lyrics_in_array($data);
        // Также ищем перевод в том же JSON
        if ($text && !$translation) {
            $translation = find_translation_in_array($data);
        }
    }

    if (strlen($text) > 50) {
        return [
            'text' => $text,
            'translation' => $translation,
            'source' => 'lyrsense',
        ];
    }
    return null;
}

/**
 * Рекурсивный поиск перевода в массиве (для lyrsense __NEXT_DATA__).
 */
function find_translation_in_array($arr): string
{
    if (!is_array($arr)) return '';
    foreach ($arr as $key => $val) {
        if (is_string($val) && (stripos($key, 'translat') !== false || stripos($key, 'ru') !== false)) {
            if (strlen($val) > 100 && preg_match('/[А-Яа-я]/u', $val)) {
                return $val;
            }
        }
        if (is_array($val)) {
            $found = find_translation_in_array($val);
            if ($found) return $found;
        }
    }
    return '';
}

/**
 * Извлечение текста И перевода из amalgama-lab.com.
 * amalgama-lab — сайт с параллельными текстами (англ. слева, рус. справа).
 * Возвращает ['text' => string, 'translation' => string, 'source' => 'amalgama'] или null.
 */
function extract_amalgama_lyrics(string $html): ?array
{
    $text = '';
    $translation = '';

    // Amalgama: текст в <div class="original">...</div> и перевод в <div class="translate">...</div>
    if (preg_match('/<div[^>]*class="[^"]*original[^"]*"[^>]*>(.*?)<\/div>/s', $html, $m)) {
        $text = strip_tags(str_replace(['<br>', '<br/>', '<br />'], "\n", $m[1]));
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5);
        $text = preg_replace('/\n{3,}/', "\n\n", trim($text));
    }
    if (preg_match('/<div[^>]*class="[^"]*translate[^"]*"[^>]*>(.*?)<\/div>/s', $html, $m)) {
        $translation = strip_tags(str_replace(['<br>', '<br/>', '<br />'], "\n", $m[1]));
        $translation = html_entity_decode($translation, ENT_QUOTES | ENT_HTML5);
        $translation = preg_replace('/\n{3,}/', "\n\n", trim($translation));
    }

    // Способ 2: текст в <td> таблицах (амальгама использует таблицы)
    if (!$text && preg_match_all('/<td[^>]*class="[^"]*original[^"]*"[^>]*>(.*?)<\/td>/s', $html, $m)) {
        $text = '';
        foreach ($m[1] as $td) {
            $td = strip_tags(str_replace(['<br>', '<br/>', '<br />'], "\n", $td));
            $td = html_entity_decode($td, ENT_QUOTES | ENT_HTML5);
            if (trim($td)) $text .= trim($td) . "\n";
        }
        $text = preg_replace('/\n{3,}/', "\n\n", trim($text));
    }
    if (!$translation && preg_match_all('/<td[^>]*class="[^"]*translate[^"]*"[^>]*>(.*?)<\/td>/s', $html, $m)) {
        $translation = '';
        foreach ($m[1] as $td) {
            $td = strip_tags(str_replace(['<br>', '<br/>', '<br />'], "\n", $td));
            $td = html_entity_decode($td, ENT_QUOTES | ENT_HTML5);
            if (trim($td)) $translation .= trim($td) . "\n";
        }
        $translation = preg_replace('/\n{3,}/', "\n\n", trim($translation));
    }

    // Способ 3: общий парсинг <p> или <div> с переносами
    if (!$text) {
        // Ищем блоки текста — оригинал обычно первый большой блок
        if (preg_match_all('/<(?:p|div)[^>]*>(.*?)<\/(?:p|div)>/s', $html, $m)) {
            foreach ($m[1] as $block) {
                $clean = strip_tags(str_replace(['<br>', '<br/>', '<br />'], "\n", $block));
                $clean = html_entity_decode($clean, ENT_QUOTES | ENT_HTML5);
                $clean = trim($clean);
                // Оригинал — длинный блок с латиницей
                if (strlen($clean) > 200 && preg_match('/[A-Za-z]/', $clean) && !preg_match('/[А-Яа-я]/u', $clean)) {
                    $text = preg_replace('/\n{3,}/', "\n\n", $clean);
                    break;
                }
            }
        }
    }

    if (strlen($text) > 50) {
        return [
            'text' => $text,
            'translation' => $translation,
            'source' => 'amalgama',
        ];
    }
    return null;
}

/**
 * Извлечение текста из dfm.ru.
 */
function extract_dfm_lyrics(string $html): string
{
    // dfm.ru: текст в <div class="lyrics"> или <div class="text">
    if (preg_match('/<div[^>]*class="[^"]*lyric[^"]*"[^>]*>(.*?)<\/div>/s', $html, $m)) {
        $text = strip_tags(str_replace(['<br>', '<br/>', '<br />'], "\n", $m[1]));
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5);
        $text = preg_replace('/\n{3,}/', "\n\n", trim($text));
        return $text;
    }
    if (preg_match('/<div[^>]*class="[^"]*song-text[^"]*"[^>]*>(.*?)<\/div>/s', $html, $m)) {
        $text = strip_tags(str_replace(['<br>', '<br/>', '<br />'], "\n", $m[1]));
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5);
        $text = preg_replace('/\n{3,}/', "\n\n", trim($text));
        return $text;
    }
    // Универсальный парсинг <p> тегов
    if (preg_match_all('/<p[^>]*>(.*?)<\/p>/s', $html, $m)) {
        $text = '';
        foreach ($m[1] as $p) {
            $p = strip_tags($p);
            $p = html_entity_decode($p, ENT_QUOTES | ENT_HTML5);
            if (trim($p)) $text .= trim($p) . "\n";
        }
        $text = preg_replace('/\n{3,}/', "\n\n", trim($text));
        if (strlen($text) > 100) return $text;
    }
    return '';
}

/**
 * Simple curl wrapper for lyrics scan.
 * Использует те же настройки, что и fetchUrl в api/lyrics.php:
 * IPv4-only, реальный User-Agent, follow redirects, gzip.
 */
function curl_fetch(string $url, int $timeout = 10): array
{
    // Cap на 5с для всех источников текстов: один зависший источник не должен
    // съесть весь per-track бюджет. connect-timeout ниже остаётся 10с, но
    // общий CURLOPT_TIMEOUT capped на 5 — если хост не ответил за 5с, fail fast.
    if ($timeout > 5) $timeout = 5;
    if (!function_exists('curl_init')) {
        // Fallback to file_get_contents
        $ctx = stream_context_create(['http' => ['timeout' => $timeout, 'header' => "User-Agent: Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36\r\n"]]);
        $resp = @file_get_contents($url, false, $ctx);
        if ($resp === false) return ['', 0, 'fetch failed'];
        return [$resp, 200, ''];
    }
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
    // SSL-верификация ДОЛЖНА оставаться включённой — отключение expose'ит
    // приложение к MITM-атакам и (для источников текстов) к инъекции JavaScript,
    // которая становится XSS-вектором при рендере текста в плеере.
    // Если TLS-handshake падает, почините CA-пакет вместо отключения:
    //   Debian/Ubuntu: apt install --reinstall ca-certificates
    //   затем направьте curl на него:
    //     curl_setopt($ch, CURLOPT_CAINFO, '/etc/ssl/certs/ca-certificates.crt');
    $systemCa = defined('MPM_CA_BUNDLE') ? MPM_CA_BUNDLE : null;
    if ($systemCa && is_file($systemCa)) {
        curl_setopt($ch, CURLOPT_CAINFO, $systemCa);
    }
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
    // Принудительно IPv4 — IPv6 может быть недоступен в PHP-окружении
    if (defined('CURL_IPRESOLVE_V4')) {
        curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
    }
    // Реальный User-Agent — Genius и другие блокируют кастомные
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'User-Agent: Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
        'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        'Accept-Language: en-US,en;q=0.5',
    ]);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_MAXREDIRS, 3);
    curl_setopt($ch, CURLOPT_ENCODING, '');
    // P1-fix SSRF: только HTTP/HTTPS (отсекаем file://, gopher://, ftp:// и слепое
    // следование редиректам на внутренние хосты — 169.254.169.254 metadata, localhost).
    // MAXFILESIZE ограничивает ответ (Content-Length); для chunked — доп. guard ниже.
    if (defined('CURLPROTO_HTTP')) {
        curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
        curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
    }
    curl_setopt($ch, CURLOPT_MAXFILESIZE, 5000000);  // 5 МиБ
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    // Доп. guard: для chunked-ответов MAXFILESIZE может не сработать — обрезаем
    // слишком большие тела (5 МиБ) в памяти, чтобы не передавать дальше.
    if (is_string($response) && strlen($response) > 5000000) {
        $response = substr($response, 0, 5000000);
        $error = 'response truncated at 5 MiB';
    }
    return [$response, $httpCode, $error];
}
