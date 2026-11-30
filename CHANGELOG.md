# Changelog

## v7.97.12 (2026-11-27) — «Запомнить устройство»: авто-вход без пароля 30 дней

**Функция:** на странице входа добавлена галочка **«Запомнить для этого устройства»**.
При отметке — после входа устройство запоминается: в течение 30 дней не нужно вводить
логин/пароль заново, даже если сессия истекла (или пользователь закрыл браузер).
Без галочки — поведение прежнее (7-дневная сессия + keep-alive из v7.97.11).

**Реализация — split-token (selector + validator), безопасный persistent login:**
- при успешном входе с галочкой генерируется `selector` (12 bytes, base64url) +
  `validator` (32 bytes, секрет); в БД (`auth_remember_tokens`, миграция 011) хранится
  `selector` (plaintext, для поиска) + `sha256(validator)` (сам секрет НЕ хранится);
  cookie `mp_remember` = `selector.validator`, TTL 30 дней, `httponly` + `secure` +
  `samesite=Lax`;
- при истёчении сессии `Auth::tryRememberLogin()` находит строку по `selector`, сверяет
  `sha256(validator)` через `hash_equals` (constant-time), проверяет `expires_at` →
  восстанавливает сессию (`session_regenerate_id` от фиксации) без пароля;
- на неверном/просроченном токене — строка удаляется + cookie стирается (защита от
  подбора/кражи); `FK CASCADE` → при удалении пользователя все его токены удаляются;
- `logout()` удаляет токен текущего устройства (токены других устройств сохраняются);
  `Auth::clearAllRememberTokens($userId)` — утилита «выйти везде» для будущей админки.

**Безопасность:** утечка БД не даёт войти (валидатор хранится только как sha256);
cookie недоступен из JS (httponly); защищён от CSRF (samesite=Lax) и перехвата на
HTTP (secure на HTTPS). На успехе валидатор НЕ ротируется (упрощение: украденный
cookie валиден до 30 дней — приемлемо для муз. плеера; `last_used_at` обновляется
для аудита).

**Изменены:** `includes/auth.php` (константы + 6 методов + 3 модификации), `login.php`
(галочка + CSS + tryRememberLogin + $remember в attempt), `README.md`, `package.json`.
**Новый файл:** `migrations/011_auth_remember_tokens.php` (таблица + FK CASCADE).

**Развёртывание:** после заливки выполнить миграции (`php bin/migrate.php` или
переустановить через `install.php`) — создаст таблицу `auth_remember_tokens`. Без
миграции remember-функция тихо отключится (tryRememberLogin поймёт отсутствие таблицы
через Throwable и вернёт false — вход по паролю работает как прежде).

## v7.97.11 (2026-11-27) — Session keep-alive: плеер не теряет сессию при долгой паузе

**Симптом:** после простаивания в паузе более часа воспроизведение не возобновлялось —
приходилось перезагружать страницу и вводить учётные данные.

**Причина:** истекала сессия. v7.97.9 уже выровняла `session.gc_maxlifetime` под cookie
(7 дней), но этого недостаточно: (1) на shared-хостингах `gc_maxlifetime` часто
переопределён в `php.ini`, и `ini_set` из PHP может игнорироваться; (2) при долгой паузе
(страница открыта, но активных запросов нет) сессия не продлевается автоматически, и
даже 7-дневный TTL не помогает, если хостинг чистит агрессивнее.

**Фикс:** добавлен **session keep-alive** — `player.js` каждые 5 минут пингует новый
эндпоинт `api/ping.php`, который стартует сессию (`Auth::requireLogin()`) и пишет
`$_SESSION['last_ping']`. Это сбрасывает mtime session-файла → `gc_maxlifetime` не
purg'нёт сессию, пока страница плеера открыта. Не зависит от хостинговых настроек
`gc_maxlifetime` и работает даже если `ini_set` из `auth.php` проигнорирован.

**Новый файл:** `api/ping.php` (lightweight: `Auth::requireLogin()` + `json_response`,
~30 строк).
**Изменены:** `assets/js/player.js`, `README.md`, `package.json`.

**Примечание:** v7.97.9 (`gc_maxlifetime = 7 дней` в `auth.php`) уже включён в этот
архив. Вместе: 7-дневная сессия + keep-alive пока страница открыта → воспроизведение
возобновляется после любой паузы без перезагрузки/входа.

## v7.97.10 (2026-11-27) — Поиск: prefix-матч по началу названия/исполнителя (фикс «AC/DC»)

**Симптом:** поиск «AC/DC» ничего не находил, а короткие запросы типа «ac» показывали
«непонятно что» — все треки, где подстрока «ac» встречается в любом слове (Black, track…).

**Причина:** `api/tracks.php` использовал FULLTEXT `MATCH AGAINST IN BOOLEAN MODE` для
запросов длиной ≥ 3, а `LIKE '%q%'` (substring) для более коротких. FULLTEXT-токенайзер
MySQL резал «AC/DC» по `/` на токены «AC»+«DC» — оба короче `ft_min_token_len` (3 для
InnoDB) → токены отброшены → пустой запрос → 0 строк. Substring-LIKE же ловил «ac» в
середине любого слова.

**Фикс:** поиск переведён на **prefix-матч** `LIKE 'q%'` по `title` / `artist` / `album`
— совпадение только по НАЧАЛУ поля (как и должно быть: «AC/DC» → все треки исполнителя
AC/DC; «ac» → AC/DC, Accept, но не Black/track). Регистронезависимо (`utf8mb4_*_ci`);
`/` — литерал (не wildcard); LIKE-метасимволы (`%` `_` `\`) экранируются, чтобы искаться
буквально. FULLTEXT-индекс (миграция 004) больше не используется для поиска — prefix-LIKE
достаточно для библиотеки типичного размера и не ломается на `/`, `-` и коротких токенах.

**Изменены:** `api/tracks.php`, `README.md`, `package.json`.

## v7.97.9 (2026-11-26) — Фикс 500 при долгом простое в админке (session gc + null-deref)

**Симптом:** «Внутренняя ошибка сервера» с error_id (напр. `bcbdb3fd316c3e91`) при
долгом нахождении в админке и последующем переходе/действии.

**Корневая причина:** `Auth::startSession()` задавал cookie lifetime = 7 дней, но
НЕ `session.gc_maxlifetime` → серверные данные сессии чистились через php.ini
default (~1440с = 24мин), хотя cookie валиден 7 дней. После ~24мин простоя сессия
пуста при валидной cookie → `requireLogin` падал в guest-ветку, а при недоступности
БД (`ensureGuestSession` ловит Throwable и `return`) `self::$user` оставался null →
вызывающая страница разыменовывала `$user['id']` → null-offset → `ErrorException`
(через `set_error_handler` в bootstrap) → 500 с error_id.

**Фиксы:**
- `includes/auth.php` `startSession()`: `ini_set('session.gc_maxlifetime', SESSION_LIFETIME)`
  + `cookie_lifetime` — TTL серверных данных сессии выровнен под cookie (7 дней).
- `includes/auth.php` `requireLogin()`: после `ensureGuestSession()` проверка
  `self::check()` — если гость не создан (DB-сбой), `denyUnauthenticated()`
  (redirect на login / 401 JSON) вместо тихого провала с null user и последующего
  null-deref 500 на вызывающей странице.
- `index.php`: defensive guard `$user` после `requireLogin` — redirect на login +
  лог, если вдруг null (не null-deref 500 на `$user['id']`).
- `admin.php`: подключён `includes/bootstrap.php` (global exception-handler +
  error_id + логирование) — раньше admin.php была единственной точкой входа без
  bootstrap, ошибки уходили в raw PHP без error_id/лога. Stats-запросы обёрнуты
  в try/catch с безопасными дефолтами (graceful degrade — нулевые статы + баннер
  вместо 500) + видимый баннер `$dbError`.

**Как подтвердить причину на боевом сервере:**
```
grep bcbdb3fd316c3e91 data/error.log
```
Запись содержит class, message, file:line, REQUEST URI, stack trace — это точно
укажет, какой скрипт/запрос упал. Если file:line указывает не на index.php/admin.php,
а на другую страницу — пришлите запись, доработаю точечно.

**Проверено:** баланс скобок 0 diff во всех 4 изменённых файлах (auth/admin/index/bootstrap).

**Изменены:** `includes/auth.php`, `index.php`, `admin.php`, `README.md`,
`package.json`.

## v7.97.8 (2026-11-26) — Порядок источников текстов: перевод-первый

**Изменение:** порядок перебора источников текстов песен изменён на
«перевод-первый» — приоритет источникам, дающим русский перевод (lyrsense,
amalgama), затем остальные. Раньше был «английский-первый» (Genius, AZLyrics
первыми).

**Новый порядок:**
1. lyrsense.com — ТЕКСТ (англ.) + ПЕРЕВОД (рус.)
2. amalgama-lab.com — ТЕКСТ (англ.) + ПЕРЕВОД (рус.)
3. lyrics.ovh — REST API
4. lrclib.net — synced lyrics
5. letras.com — HTML
6. Musixmatch — HTML + поиск
7. AZLyrics — HTML
8. dfm.ru — поиск
9. Genius — поиск + HTML (последним)

**Где:**
- `includes/lyrics_sources.php` `fetch_lyrics_from_apis()`: блоки переставлены
  (независимы — каждый переприсваивает переменные, `$over()`-guard в начале).
  Genius (был первым без guard) стал последним — добавлен `if ($over()) return null;`.
  Комментарий-шапка обновлён под «перевод-первый».
- `api/lyrics.php`: diag-массив `$lyricsSources` (10 URL) переставлен в тот же
  порядок (genius_search + genius_page — последние).

**Проверено:** баланс скобок 126=126, все 9 `extract_*` вызовов на месте,
genius-блок получил guard, diag-порядок совпадает с заказанным.

**Изменены:** `includes/lyrics_sources.php`, `api/lyrics.php`, `README.md`,
`package.json`.

## v7.97.7 (2026-11-25) — Фокус на играющем треке только на той же странице

**Симптом:** в shuffle-режиме при авто-переходе на трек с другой страницы каталога
список «прыгал» на эту страницу — пользователя дёргало во время просмотра.

**Правило:** фокусировать играющий трек в списке только если пользователь на той
же странице; на другой странице — не фокусируем (не дёргать).

**Фикс:**
- `player.js` `nextTrack()` (shuffle-ветка): убран yank `state.page` — при
  переходе `qIndex` на другую страницу каталога `state.page`/`state.tracks`
  больше не меняются, `renderLibrary`/`renderPager` не вызываются. Пользователь
  остаётся на своей странице. Воспроизведение продолжается (playTrack). Normal
  mode уже и так грузил следующую страницу в фоне без yank (без изменений).
- `player.js` `scrollPlayingIntoView()` (новая): мягкий
  `scrollIntoView({block:'nearest', behavior:'smooth'})` для `.track-item.active`
  / `.track-card.active`. Вызывается после `renderLibrary` в `playTrack` (MPD +
  local). Если играющего трека нет на текущей странице — row нет в DOM → no-op
  (никакого скролла/дёрганья). `'nearest'` скроллит только если row вне видимой
  области `.tracks-container` (свой `overflow-y:auto` — не страницу).
- `remote.js` `pollStatus()`: при авто-переходе MPD вызывает
  `P.scrollPlayingIntoView()` после `renderLibrary` (qIndex уже синхронизировался
  без yank `state.page` — MPD-режим и так не дёргал страницу).

**Проверено:**
- `node --check` player.js + remote.js OK; yank-блок убран (0), функция определена,
  вызвана в playTrack (×2), экспортирована, remote.js вызывает её.
- `scripts/test_focus_playing.py`: `.active` на видимой/невидимой строке →
  scrollIntoView вызван; нет `.active` (другая страница) → 0 вызовов (no-op).
  `FOCUS-ONLY-ON-SAME-PAGE OK: True`.

**Изменены:** `assets/js/player.js`, `assets/js/remote.js`, `README.md`,
`package.json`.

## v7.97.6 (2026-11-25) — Фикс мобильной кнопки «Перемешать»

**Симптом:** на мобильной кнопке shuffle (`#m-shuffle`) состояние «залипало» —
после первого включения кнопка всегда показывала `active`, даже после
выключения перемешивания. Пользователь не видел реальное состояние и не мог
понять, включён shuffle или нет (выглядело как «перемешивание сломалось»).

**Причина:** `mobile.js` в обработчике клика делал
`mShuffle.classList.toggle('active', true)` — второй аргумент `true` форсирует
добавление класса всегда, независимо от состояния shuffle.

**Фикс:** мобильная кнопка теперь зеркалирует состояние desktop-кнопки
`#btn-shuffle` (source of truth — `shuffleAll()` ставит/снимает её `active` в
player.js:791/757) через `MutationObserver` на атрибут `class`. Клик по
мобильной кнопке вызывает `P.btnShuffle.click()` (запускает `shuffleAll`).

**Проверено:**
- Алгоритмы перемешивания (simple/combined) — 500 треков, набор сохранён,
  порядок изменён (`scripts/test_shuffle_algo.js`).
- Логика `shuffleAll` / `loadLibrary` / `playTrack` / `api/remote.php
  play_queue` — код-ревью; для гостя FK `user_id→users.id` удовлетворён
  (миграция 010).
- Кнопка: клик → `P.btnShuffle.click()`; зеркалирование `active` вкл/выкл
  (`scripts/test_shuffle_button.py`).

**Изменены:** `assets/js/mobile.js`, `README.md`, `package.json`.

## v7.97.5 (2026-11-25) — Фикс обложки/названия в mobile + доступ без пароля (guest)

**1. Mobile: не отображались обложка / название / исполнитель (в обеих ориентациях).**
Причина: `mobile.js` переопределял экспортируемое свойство `P.updateNowPlaying`,
но `player.js` внутри вызывает closure-функцию (строка 527), а не свойство →
хук не срабатывал → `syncMobileUI()` не вызывалась при смене трека. Фикс:
`mobile.js` теперь слушает `audio` `loadstart` (новый трек) и `play` →
`syncMobileUI()`, и вызывает `syncMobileUI()` при активации mobile-view.
Обложка/название/исполнитель обновляются на любом треке в обеих ориентациях.

**2. Доступ к player без пароля + админка защищена.**
- `includes/auth.php`: `Auth::requireLogin()` для неавторизованного запроса
  создаёт guest-сессию (`Auth::ensureGuestSession()`, `role='guest'`). Player
  (index.php, tracks/stream/cover/playlists/artists/lyrics/events) доступен
  без пароля. `Auth::requireAdmin()` гостя не пускает (`role≠admin → 403`) —
  admin.php / sources / scanner / users / cleanup защищены.
- Миграция 010: `ALTER users.role ENUM(...,'guest')` + системная guest-учётка
  (реальная строка в `users`, чтобы FK `user_id→users.id` в play_history /
  favorites / playlists не нарушались; пароль — неизвестный хеш, войти как
  'guest' через login.php нельзя).
- `sql/schema.sql`: `users.role` ENUM += 'guest' (для fresh-install).
- `login.php`: гость видит форму входа (может войти админом);
  `Auth::attempt()` снимает guest-флаг при реальном входе.
- `index.php`: «Админка» (desktop + mobile menu) видна только админу; гостю
  показана кнопка «Вход» → login.php.
- `Auth::deleteUser()` запрещает удалять guest-учётку.

**Действие на сервере (existing-install):** `php bin/migrate.php` (применит
миграцию 010: enum + guest-пользователь). После этого player открывается без
пароля, админка — только по входу.

**Изменены:** `assets/js/mobile.js`, `includes/auth.php`, `login.php`,
`index.php`, `sql/schema.sql`, `migrations/010_guest_user.php` (новый),
`README.md`, `package.json`.

## v7.97.4 (2026-11-25) — Landscape-режим мобильного интерфейса (по mockup)

**Запрос:** улучшить мобильный интерфейс в горизонтальной ориентации — «примерно
как на рисунке» (обложка-диск слева + текст справа, снизу — полноширинный прогресс
и центральный ряд из 5 кнопок), **не меняя вертикальную (портретную) вёрстку**.

**Реализовано чистым CSS внутри `@media (orientation: landscape)` — портрет не тронут:**

- **`assets/css/mobile.css`** — переписан landscape-блок (`@media screen and
  (orientation: landscape) and (max-height: 500px)` — телефоны в горизонтальной
  ориентации):
  - `.mobile-content` → `flex-direction: row`: обложка слева, `.mobile-track-info`
    справа, `text-align: left` (вместо center).
  - `.mobile-cover` — круглая (`border-radius:50%` уже было), `min(44vh, 42vw, 210px)`,
    без нижнего отступа.
  - `.mobile-track-title/-artist` — `clamp()` по `vh` (масштабируется под высоту).
  - `.mobile-progress-bar` — полноширинный (padding `clamp(16px,5vw,40px)` по бокам).
  - `.mobile-buttons` — центральный ряд, пропорции по mockup: shuffle/repeat мелкие
    (`min(9vh,36px)`), prev/next средние (`min(13vh,50px)`), play-кнопка большая
    (`min(19vh,76px)`, `var(--accent)`).
  - Размеры в `vh/vw + clamp` → всё помещается на один экран без прокрутки.

- **`assets/js/mobile.js`** — фикс активации mobile-view в landscape: было
  `innerWidth <= 768` (на современном телефоне в landscape width = длинная сторона,
  часто >768 → mobile-view отключался → показывался десктоп-интерфейс). Стало
  `Math.min(innerWidth, innerHeight) <= 768`. В portrait `min = width` → поведение
  **не изменилось**; в landscape mobile-view остаётся активным (height ≤768).

**Визуальная проверка:** статический макет (mobile-DOM + реальный `mobile.css`)
рендерился в Playwright: 844×390 (landscape) — обложка слева + текст справа +
полноширинный прогресс + ряд из 5 кнопок (play-большая, accent), без overflow;
390×844 (portrait) — вертикальный стек без изменений.

**Изменены:** `assets/css/mobile.css`, `assets/js/mobile.js`, `README.md`, `package.json`.

## v7.97.3 (2026-11-24) — Фикс 500 «Data truncated for column 'scan_type'» при удалении

**Симптом:** удаление источника падало с `PDOException: SQLSTATE[01000]: Warning:
1265 Data truncated for column 'scan_type' at row 1` (500, `api/sources.php:~155`).

**Причина:** v7.97.0 стала писать `scan_status.scan_type='delete_source'`, но колонка
`scan_type` в схеме — `ENUM('quick','full','covers','lyrics')` БЕЗ `'delete_source'`.
Миграция 009 (`ALTER TABLE ... MODIFY scan_type ENUM(...,'delete_source')`) существует,
но **не была применена** на сервере (раннер миграций — CLI `php bin/migrate.php`,
авто-применение только из `install.php`). Каждый DELETE → MySQL обрезает значение до
`''` с warning → PDO кидает 01000 → 500.

**Решение (код):** `sql/schema.sql` — колонка `scan_type` теперь
`ENUM('quick','full','covers','lyrics','delete_source')` (для fresh-install). Миграция
009 остаётся для existing-install.

**Действие на сервере (ОБЯЗАТЕЛЬНО для existing-install):**
```
php bin/migrate.php            # применит миграцию 009 → enum получит 'delete_source'
php bin/migrate.php --status   # проверить: 009 должна быть в applied
```
Или открыть `install.php` в браузере (он авто-применяет pending-миграции).
После этого удаление источника заработает (вместе с фиксами v7.97.2 — watchdog + UI).

**Изменены:** `sql/schema.sql`, `README.md`, `package.json`.

## v7.97.2 (2026-11-24) — Фикс зависания удаления источника

**Симптом:** удаление источника показывало «Удаляем источник… / Запуск фонового
удаления… / подготовка…» и висело «до бесконечности».

**Причина (3 бага в цепочке v7.97.0):**
1. **`api/sources.php`** — строгий 409-guard: если `scan_status.state='running'`
   (зависший воркер удаления или идущий скан), КАЖДЫР delete отклонялся 409,
   но состояние никогда не сбрасывалось → вечный блок.
2. **`assets/js/admin.js`** — фронтенд игнорировал 409 (fetch не reject-ит на
   HTTP-ошибках) и всё равно стартовал poll.
3. **`assets/js/admin.js`** — poll останавливался только на
   `state=finished/error AND scan_type='delete_source'`. Если за время поллинга
   скан завершался (`scan_type='full'`) или состояние сбрасывали — условия не
   совпадали, poll крутился до 120-ти попыток, а потом оверлей оставался открыт.

**Решение:**
- **`api/sources.php`** — watchdog: если `state='running'` И `scan_type='delete_source'`
  И `started_at` > 5 мин назад → воркер удаления умер → АВТО-СБРОС в `idle` и
  продолжаем удаление (иначе пользователь блокирован навсегда). Сканы
  (`full/quick/lyrics`) автоматически не трогаем (воркер мог жить) — для них 409
  с понятным сообщением «дождитесь или сбросьте на панели «Сканирование»».
- **`assets/js/admin.js`** — `sourceDelete`: на non-2xx (409/4xx/5xx) воркер НЕ
  запущен → показываем ошибку API и закрываем оверлей (не поллим). На 200 —
  поллим. На network-error — поллим (запрос мог дойти).
- **`assets/js/admin.js`** — `startDeletePoll`: добавлен стоп на «чужом»
  terminal-state (`idle` / `finished`/`error` с `scan_type != 'delete_source'`) —
  больше не вечный цикл «Запуск фонового удаления…». На 120-cap (3 мин) оверлей
  ЗАКРЫВАЕТСЯ с подсказкой сбросить состояние.

**Сценарий «зависло прямо сейчас»:** пока watchdog не сработал (≤5 мин) —
нажмите «Сбросить состояние сканирования» на панели «Сканирование» (кнопка
`scanReset`, `api/scanner.php action=reset`) и повторите удаление.

**Изменены:** `api/sources.php`, `assets/js/admin.js`, `README.md`, `package.json`.

## v7.97.1 (2026-11-24) — Диагностика путей источников + видимая проверка

**Симптом:** full-скан давал «0 файлов», и в логе было `Scan: source #N path 'D:\MP3'
is not a directory, skipping` / `'\\192.168.131.57\vitalforce\MP3\VF-1' is not a
directory`. В UI причины видно не было — только «Обработано: 0».

**Причина:** сканер работает на **Linux** (`/usr/bin/php`, рабочий путь `/opt/VF-1`),
а источники зарегистрированы с **Windows-путями** (`D:\MP3`, `\\host\share\…`), которые
Linux-ный `is_dir()` не понимает → skip → 0 файлов.

**Решение:**
- **`admin.php`** — в таблице источников для `type=local` рядом с путём теперь
  виден **✓ (зелёный, каталог есть)** или **✗ нет каталога (красный, с подсказкой)**
  — проблема бросается в глаза ДО скана, а не после.
- **`includes/scanner_lib.php`** — счётчик `skippedSources`; в summary добавлено
  «ВНИМАНИЕ: источников пропущено: N (путь не существует — проверьте панель
  «Источники»)», когда N>0. Раньше «0 файлов» было без объяснения.
- **`bin/diag_sources.php`** (новый CLI) — запуск на сервере `php bin/diag_sources.php`:
  показывает OS/PHP, все источники, для каждого local — `is_dir` + кол-во аудио-файлов,
  проверяет `/opt/VF-1`, выводит cifs/smb-монтирования из `/proc/mounts` (чтобы
  сопоставить Windows-UNC с Linux-точкой монтирования) + рекомендации.

**Что делать с Windows-путями:**
1. Музыка уже на сервере → укажите Linux-путь (напр. `/opt/VF-1`) в админке.
2. Музыка на Windows-машине (UNC `\\host\share`) → примонтируйте SMB на Linux
   (`mount -t cifs //host/share /mnt/share -o username=…,uid=www-data,…`) и укажите
   путь `/mnt/share/…` (в `/etc/fstab` для постоянства).
3. Удалите ошибочные источники (кнопка 🗑) — они только мешают.

**Новые файлы:** `bin/diag_sources.php`.
**Изменены:** `admin.php`, `includes/scanner_lib.php`, `README.md`, `package.json`.

## v7.97.0 (2026-11-24) — Асинхронное удаление источника (без 504)

**Симптом:** удаление «источника» с тысячами треков шло очень долго; nginx отдавал
`504 Gateway Time-out`, и пользователь думал, что функция зависла/сломалась, хотя
процесс в фоне дорабатывал и источник в итоге пропадал.

**Причина:** `DELETE FROM sources` выполнялся синхронно в HTTP-запросе. FK
`tracks.source_id → sources.id ON DELETE CASCADE` (плюс каскады `playlist_tracks`,
`favorites`, `play_history`, `lyrics` по `tracks.id`) удалял тысячи строк одним
гигантским InnoDB-tx → превышал nginx/FPM timeout (~60с) → 504.

**Решение — асинхронность с прогрессом, по образцу сканера:**
- **`api/sources.php` DELETE** теперь запускает фоновый воркер `bin/delete_source.php`
  (`nohup php … &`) и сразу возвращает 202. Sync-fallback (если `exec` отключён) —
  батчами с прогрессом в том же запросе.
- **`bin/delete_source.php`** (CLI, зеркало `bin/scan.php`) — без web-timeout.
- **`includes/source_lib.php` → `delete_source_async()`** — удаляет треки БАТЧАМИ
  по 500 (каждая партия — отдельный auto-commit tx, не превышает timeout), прогресс
  пишет через ОТДЕЛЬНОЕ соединение (`freshConn`) — poller видит updates мгновенно;
  в конце `DELETE sources` + `cleanup_cover_orphans` (orphan-файлы обложек).
- **Канал прогресса — `scan_status`** (переиспользован как у сканера,
  `scan_type='delete_source'`). **Миграция 009** расширяет ENUM.
- **`assets/js/admin.js` `sourceDelete`** — недиссмиссабельный оверлей с прогресс-
  баром («Удаляем источник… не закрывайте страницу») + поллинг `api/scanner.php`
  каждые 1.5с. Ответ 202 / 504 / network error — **в любом случае** переходит к
  поллингу (воркер обновляет статус независимо от HTTP-ответа). `pollScan` игнорирует
  `delete_source`, чтобы scan-панель не показывала ложное «Сканирование завершено».

Взаимная блокировка: удаление и сканирование делят один `scan_status`, поэтому
удалить источник во время сканирования нельзя (409), и наоборот.

Правок схемы треков/sources нет (миграция 009 — только ENUM `scan_status`).
php CLI в песочнице недоступен — рекомендуется `php -l` на новых PHP-файлах
при деплое (`api/sources.php`, `includes/source_lib.php`, `bin/delete_source.php`,
`migrations/009_…`).

**Новые файлы:** `includes/source_lib.php`, `bin/delete_source.php`,
`migrations/009_scan_status_delete_source_enum.php`.
**Изменены:** `api/sources.php`, `assets/js/admin.js`, `README.md`, `package.json`.

## v7.96.0 (2026-11-24) — Фикс детекции удалённых файлов (Фаза 3)

**Симптом:** после удаления файла с диска быстрое сканирование сообщало
`Удалено: 0` — orphan-строка в `tracks` не удалялась.

**Причина:** порог детекции `$scanStartedAt` брался из PHP `date('Y-m-d H:i:s')`,
а `updated_at` строк ставит MySQL (`NOW()` / `CURRENT_TIMESTAMP`). В проекте нигде
не задан пояс (`date_default_timezone_set` / `SET time_zone` отсутствуют) → PHP
работал в UTC (default), MySQL — в системном местном поясе. Когда MySQL «впереди»
PHP (напр. MySQL=+03:00, PHP=UTC), условие `updated_at < $scanStartedAt` оказывалось
**всегда false** → Фаза 3 выбирала 0 строк → ничего не удалялось.

**Фикс (scanner_lib.php):**
- Порог теперь берётся из того же MySQL-таймсервера: `$scanStartedAt = $db->query("SELECT NOW()")->fetchColumn();`
  — `updated_at` и порог в одном поясе, сравнение корректно при любой конфигурации поясов.
- Фаза 3: `WHERE updated_at < ? OR updated_at IS NULL` — оборона от гипотетических
  NULL-строк (schema задаёт `DEFAULT CURRENT_TIMESTAMP`, но перестраховка). `file_exists()`
  ниже отсекает существующие файлы — ложных удалений нет.

Правок схемы/миграций не требуется (`updated_at` уже `NOT NULL DEFAULT CURRENT_TIMESTAMP`).
Синтаксис: php CLI в песочнице недоступен — рекомендуется `php -l includes/scanner_lib.php`
на сервере при деплое.

**Затронутые файлы:** includes/scanner_lib.php, README.md, package.json.

## v7.95.0 (2026-11-24) — Удаление визуализаторов

Убраны 5 визуализаторов (по запросу — «не эффектные»):
- 🌅 Спектр (`spectrum`, Canvas 2D)
- 🎵 Эффект басов (`glsl_bass`, GLSL)
- 🧊 3D Куб (`3d_cube`, Three.js)
- 🔮 3D Сфера (`3d_sphere`, Three.js)
- 🧬 3D Спираль (`3d_spiral`, Three.js)

Из `VIS_MODES` и `VIS_LABELS` (player.js) убраны ID и подписи; из switch-рендера
Canvas 2D удалён `case 'spectrum'`; из visualizers-webgl.js удалены init-функции
(init3DCube / init3DSphere / init3DSpiral / initGLSLBass) и их registerViz-регистрации.
Остальные 22 режима сохранены (в т.ч. 🌀 Спираль (GLSL) и ⭕ Круговой аудиоспектр —
не путать с удалёнными). Настройка `state.visualizer` не персистится (каждый старт
с 'off') — миграция/валидация сохранённого режима не требуется. Синтаксис обоих JS
проверен `node --check`.

**Затронутые файлы:** assets/js/player.js, assets/js/visualizers-webgl.js,
README.md, package.json.

## v7.94.0 (2026-11-24) — Красивый экран входа

**Симптом:** страница входа (`login.php`) была нестилизованной — карточка
«где-то в углу», мелкие поля, мелкий шрифт, дефолтный браузерный вид. Неудобно.

**Фикс:** переработан экран входа (и смены пароля) — изолированный `<style>`
в `login.php`, использует тему (`data-theme` на `<html>`) через CSS-переменные,
корректно выглядит в dark/light/orange:
- Центрированная карточка по центру вьюпорта (flex, `min-height:100vh`).
- Крупные поля ввода (`height:52px`, `font-size:16px` — предотвращает авто-zoom
  при фокусе на iOS), акцентная фокус-рамка (`--accent` + ring 3px).
- Бренд-иконка 🎵 в круге с оранжевым градиентом; заголовок + подзаголовок.
- Кнопка на всю ширину, градиент `--accent → --accent-hover`, hover-подъём.
- Адаптивность: `clamp()` для padding/font, `max-width:420px`; на 375px — без
  горизонтального скролла (проверено headless-браузером: card 343px, input 285px).
- Alert ошибки — с ролью `alert` (a11y), красная подсветка.
- PHP-логика (CSRF, Auth::attempt, `safe_redirect_target`, тема из настроек)
  без изменений — изменён только HTML/CSS-вывод.

**Затронутые файлы:** login.php, README.md, package.json.

## v7.93.0 (2026-11-24) — Фикс кэширования обложек: контентный cover_hash

**Симптом:** после замены обложки в MP3 и повторного скана пользователь получал
СТАРУЮ обложку (с белыми полями от прежней неквадратной картинки), хотя в самом
MP3 лежала новая 349×349. ffmpeg извлекал корректно — баг был в кэше/идентификации.

**Корневые причины:**
- `cover_hash` был `md5(filepath)` (хэш ПУТИ, не содержимого) → не менялся при
  смене обложки → URL `?id=<id>` (стабилен по id трека) не менялся → браузерный
  кэш `Cache-Control: max-age=2592000` (api/cover.php, 30 дней) держал старую
  картинку до 30 дней без revalidation.
- cache-hit в `extract_cover` сравнивал path-hash с path-hash → всегда true →
  не мог обнаружить смену обложки по определению.

**Фикс:**
- `extract_cover()` (scanner_lib.php): `cover_hash` теперь КОНТЕНТНЫЙ —
  `md5_file()` от извлечённой ffmpeg картинки. Имя файла `uploads/covers/<hash>.jpg`
  и возвращаемое значение = контентный хэш. При смене обложки хэш меняется →
  меняется имя файла и `cover_hash` в БД → URL меняется → браузерный кэш
  сбрасывается сам, без правки nginx и без ручной очистки. Дедупликация:
  одинаковые обложки разных треков хранятся в одном файле.
- Убран небезопасный cache-hit (skip ffmpeg): по пути/хэшу нельзя узнать, что
  обложка изменилась, не извлекая её. Безопасный skip уже есть выше по потоку —
  quick-скан скипает неизменённые файлы по mtime+size (scan_process_batch).
- Защита старой обложки сохранена: пишем в temp, переименование в финальный
  файл только при успехе; при неудаче возвращается прежний хэш.
- Авто-чистка предыдущего файла (миграция path-hash → content-hash, либо смена
  обложки) — внутри `extract_cover` + новая `cleanup_cover_orphans()` в конце
  `run_scan` (Фаза 3b): удаляет `uploads/covers/<hash>.{jpg,png,webp}`, чей hash
  больше не referenced в `tracks.cover_hash`, и stale `.tmp_*` (старше 1 ч).
  Безопасна: не трогает .htaccess и referenced-файлы.
- URL обложек переведены на `?hash=<cover_hash>`: api/tracks.php,
  api/playlists.php, api/remote.php (api/artists.php уже был так). Раньше
  `?id=<id>` был стабилен и держал старую обложку.

**Миграция:** один `covers`- (или `full`-) скан перегенерирует все обложки
контентными хэшами; старые path-hash файлы будут вычищены `cleanup_cover_orphans`.
До этого скана старые обложки продолжают отдаваться как раньше (без регрессии).

**Затронутые файлы:** includes/scanner_lib.php, api/tracks.php,
api/playlists.php, api/remote.php, README.md, package.json.

## v7.92.0 (2026-11) — Комплексный фикс аудита + favicon

Все находки аудита (отдельный отчёт `music-player-v4-audit-report.docx`) обработаны.
Ниже — по направлениям. Deferred-пункты (LOW, не-уязвимости) отмечены отдельно.

### P0 Безопасность (критичные)
- **API bootstrap (12 эндпоинтов)**: cleanup/cover/lyrics/playlists/remote/scan_log/scanner/settings/sources/stream/tracks/users переведены с ручной require-цепочки на `includes/bootstrap.php` → глобальный exception-handler + Logger защищают все эндпоинты (раньше стек-трейсы пользователю при `display_errors=On`). Extras (lyrics_sources, mpd) сохранены.
- **Open redirect (login.php)**: `safe_redirect_target()` — только same-origin абсолютные пути; отсекает protocol-relative `//evil.com` и scheme/host. Заменены все 3 небезопасные проверки.
- **install.php**: self-delete после успешной установки (`@unlink(__FILE__)`, fallback на install.lock 403); `data-theme="orange"` + favicon.
- **api/lyrics.php?diag=1**: `Auth::requireAdmin()` (раньше любой залогиненный → SSRF-amplification 13+ исходящих); убраны превью ответов (info-disclosure). fetchUrl удалён (дубль curl_fetch) — все 7 вызовов на `curl_fetch`. Length-cap 50 000 символов на save.

### P1 Безопасность
- **SSRF (lyrics_sources.php curl_fetch)**: `CURLOPT_PROTOCOLS`/`CURLOPT_REDIR_PROTOCOLS` = HTTP|HTTPS (отсекает file://, gopher://, слепые редиректы на 169.254.169.254/localhost) + `CURLOPT_MAXFILESIZE` 5 МиБ + memory-guard.
- **JSON-config XSS (index.php)**: `json_encode` с `JSON_HEX_TAG|AMP|APOS|QUOT` — безопасно внутри `<script>` даже при `</script>` в значении.
- **Info-disclosure (playlists_manager.php)**: switch на bootstrap.php + Logger, generic-сообщение вместо file:line+raw exception.
- **DB exception (index.php)**: Logger + generic-сообщение (не течёт DSN/SQLSTATE).
- **MPD leak (api/remote.php)**: host:port только в Logger, клиенту generic 502.
- **settings validation (api/settings.php)**: `validate_setting_value()` — enum/range/тип каждого ключа; library_path проверяется через realpath + блок чувствительных путей (/etc, /root, /proc, ...).
- **cleanup txn+lyrics (api/cleanup.php)**: `TRUNCATE TABLE lyrics` в library-ветку (orphan-fix — FK_CHECKS=0 обходил ON DELETE CASCADE); catch логирует, не течёт SQL.
- **auth deleteUser (includes/auth.php)**: транзакция + `FOR UPDATE` (TOCTOU на последних admins). SQL-константы RATE_LIMIT_WINDOW/MAX → плейсхолдеры. Empty catches → Logger.

### P1 Фронтенд
- **install.php theme**: `data-theme="orange"`.
- **mobile.js**: удалён дублированный блок audio-слушателей (play/pause/timeupdate/loadedmetadata) — каждый event fire'ил дважды.
- **player.js**: `.catch(notify)` на все Remote.* вызовы (next/prev/pause/play/setVolume×3) + seek fetch + lyrics fetch — unhandled promise rejections устранены.
- **playlists.js**: локальная customDialog (96 строк) удалена — был копией dialog.js. playlists_manager.php грузит dialog.js перед playlists.js.
- **inline script (playlists_manager.php)**: `<script>window.__CSRF__...</script>` заменён на `<script type="application/json" id="app-config">` (CSP-ready). playlists.js читает CSRF из meta, active_id — из #app-config.
- **aria-labels**: 6 player-кнопок (shuffle/prev/play/next/repeat/mute).

### Favicon
- Добавлен во все 5 PHP-страниц (index/admin/login/playlists_manager/install): favicon.ico + svg + apple-touch + manifest.
- Файлы в `assets/favicon/` (ico/svg/96/192/512 png/apple-touch/webmanifest). manifest — относительные пути, theme_color #f60.

### P2 PHP
- **stream.php**: fopen обёрнут в try/finally (fclose при ошибке). (ACAO `*` оставлен — намеренно для Web Audio API visualizer, без Allow-Credentials.)
- **sources.php**: валидация mpd_host (hostname/IPv4/IPv6 без scheme) + mpd_port (1-65535).
- **crypto.php**: legacy plaintext-fallback теперь логирует (наблюдаемость для миграции).
- **scan_log.php**: tail-чтение (до 64 КиБ с конца) вместо загрузки всего лога (до 10 МиБ) в память.
- **db.php**: `is_file`-проверка config/database.php — clean RuntimeException вместо fatal с утечкой пути (в conn + freshConn).
- **migrations**: `declare(strict_types=1)` во все 8 файлов. isBenignDdlError → SQLSTATE/errorInfo (MySQL codes 1050/1054/1060/1061/1068/1091/1071) + string-fallback. Header-коммент исправлен (миграции НЕ в транзакции — MySQL DDL auto-commit).
- **events.php**: SQLite PDO переиспользуется across SSE-итераций (раньше new PDO каждую секунду).
- **functions.php**: ensure_safe_path — `realpath(dirname())` false-check (бывший concat давал bogus-путь).
- **tracks.php / playlists.php**: `$pid` интерполяция → prepared statement (×2).
- **mpd.php**: мёртвые polyfill'ы str_starts_with/str_ends_with удалены (PHP 8.0+ нативно).
- **error_log → Logger**: 6 вызовов в remote.php + 1 в lyrics.php.
- **auth.php:133**: empty catch на last_login_at → Logger.

### P2 Фронтенд
- **CSS tokens**: `--danger`/`--danger-hover`/`--success`/`--warning`/`--info` в :root (наследуются всеми темами). Хардкод #dc3545/#e74c3c/#10b981/#ef4444 в style.css + admin.css → `var()`.
- **admin.css**: `.btn` → `.admin-page .btn` (scope, выше specificity); `.btn-danger` → `var(--danger)`.
- **admin.php**: mpd_port input `min="1" max="65535"`.
- **dialog.js**: focus trap (Tab/Shift-Tab циклит фокус внутри модалки).

### Deferred (LOW — code-quality, не уязвимости)
- **inline onclick в admin.php/playlists_manager.php** (20+ обработчиков): CSP НЕ enforced в приложении → функционально работают. Конверсия в addEventListener+data-action — code-quality, рекомендована при включении CSP.
- **escapeHtml dedup** (3 копии в admin/player/playlists.js): IIFE-scoped, вынос в shared-утилиту требует рефактора модулей.
- **resize throttle** (visualizers-webgl/mobile.js): LOW.
- **.track-checkbox dup** (style.css 575/1311): два определения, удаление рискует сломать стили — требует сравнения.
- **img width/height+lazy** (index.php covers): placeholder'ы заменяются JS динамически.
- **password equality client** (login): server-side check существует.
- **scanner temp cleanup** (scanner_lib.php): temp-файлы чистятся в success-path.
- **schema drift** (sql/schema.sql vs миграции 002/004/005): fresh-install через Migrator корректен; standalone schema.sql расходящийся — требует отдельной ревизии.

### Изменённые файлы
PHP: login.php, install.php, index.php, admin.php, playlists_manager.php, api/{cleanup,cover,lyrics,playlists,remote,scan_log,scanner,settings,sources,stream,tracks,users}.php, includes/{auth,crypto,db,functions,lyrics_sources,migrations,mpd}.php, migrations/{001..008}.php
JS: assets/js/{mobile,player,dialog,playlists}.js
CSS: assets/css/{style,admin}.css
Favicon: assets/favicon/* (7 файлов)
README.md, package.json → 7.92.0

## v7.91.8 (2026-11) — ХОТФИКС: регрессия v7.91.7 — login.php падал в 500 (неопределён $db)

### Что сломалось
Фикс v7.91.7 (тема orange на login.php) добавил `$defaultTheme = setting_get($db, 'default_theme', 'orange');` в `login.php`, **но `$db` в login.php нигде не определяется**. `bootstrap.php` не экспортирует глобальный `$db` (в отличие от `index.php`, который получает его явно через `$db = Database::conn();`). С `declare(strict_types=1)` (login.php:12) и типизированным параметром `setting_get(PDO $db, ...)` (functions.php:163) передача неопределённой переменной (→ `null`) бросает **TypeError** при каждом рендере страницы входа. Глобальный exception-handler из `bootstrap.php` ловил его и показывал generic 500-страницу — **вход в приложение был невозможен**.

Найдено при комплексном аудите проекта (отдельный субагент по PHP-логике).

### Фикс
`login.php` — получение `$db` через `Database::conn()` (синглтон, безопасно вызывать повторно) в try/catch, с fallback на `'orange'` если БД недоступна:
```php
try {
    $db = Database::conn();
    $defaultTheme = setting_get($db, 'default_theme', 'orange');
} catch (Throwable $e) {
    $defaultTheme = 'orange';
}
```
При недоступной БД страница входа всё равно рендерится в orange теме (логин не сработает — `Auth::attempt()` упадёт — но пользователь видит форму, а не 500).

### Проверка
- `Database::conn()` — синглтон (`if (self::$pdo instanceof PDO) return self::$pdo;`, db.php:14) — повторный вызов возвращает существующий PDO, без нового соединения.
- `setting_get(PDO $db, string $key, $default = null)` (functions.php:163) — сигнатура совпадает.
- В login.php `$db` теперь определяется (line 82) до использования (line 83).

### Изменённые файлы
`login.php` (+`$db = Database::conn()` в try/catch) · `package.json`/`README.md` → `7.91.8`.

## v7.91.7 (2026-11) — login.php: тема orange из настроек (вместо dark)

### Что не так было
Страница входа `/mp/login.php` рендерилась в тёмной теме (`:root` / dark). Причина: `<html lang="ru">` выводился **без атрибута `data-theme`**, поэтому CSS падал на `:root` (dark, `--accent: #e94560`). В `index.php` тема читается из настроек — `$defaultTheme = setting_get($db, 'default_theme', 'orange')` и ставится `data-theme="orange"` на `<html>`. `login.php` подключал тот же `includes/bootstrap.php` (значит `$db` и `setting_get` доступны), но тему не читал и `data-theme` не ставил.

### Фикс
`login.php`: перед HTML-выводом добавлено
```php
$defaultTheme = setting_get($db, 'default_theme', 'orange');
```
и `<html lang="ru">` → `<html lang="ru" data-theme="<?= htmlspecialchars($defaultTheme) ?>">` — тот же подход, что в `index.php`. Migration 008 выставляет `default_theme='orange'`, поэтому страница входа теперь в единой с приложением оранжевой теме (`--accent: #ff6b35`).

### Поведение
- Страница входа (`/login.php`, включая `?action=change`) и главный плеер (`index.php`) теперь используют одну тему из `settings.default_theme` (по умолчанию `orange`).
- Без `config/database.php`/БД `setting_get` вернёт дефолт `'orange'` — fallback корректен.

### Проверка
- `php -l` недоступен в среде (нет PHP-бинарника); правка минимальна (3 строки + атрибут) и синтаксически тривиальна.
- Рендер Playwright (headless Chromium) двух вариантов HTML login-страницы со `style.css`:
  - **BUG** (`<html lang="ru">` без data-theme): `--accent = #e94560`, `.btn-primary` background `rgb(233, 69, 96)` — dark тема.
  - **FIX** (`<html lang="ru" data-theme="orange">`): `--accent = #ff6b35`, `.btn-primary` background `rgb(255, 107, 53)` — orange тема. ✅
  - Скрипт: `scripts/render_login_theme.py`.

### Изменённые файлы
`login.php` (+`$defaultTheme` из `setting_get`, +`data-theme` на `<html>`) · `package.json`/`README.md` → `7.91.7`.

## v7.91.6 (2026-11) — Кастомный модальный диалог вместо системного confirm()

### Что не так было
Все деструктивные действия в админке («Очистить лог», «Удалить источник», «Сбросить скан», «Очистить библиотеку», «Удалить пользователя») и «Удалить текст песни» в плеере вызывали нативный `window.confirm()` — системное окно браузера (уродливое, без стилизации, блокирует поток). В `playlists.js` уже был свой `customDialog()` (модалка на классах `.modal-overlay/.modal`), но он был локальным — нигде больше не переиспользовался.

### Фикс
1. **`assets/js/dialog.js` (новый)** — вынес `customDialog` в shared-модуль (`window.customDialog`), self-contained, зависит только от CSS приложения. Promise-based: `customDialog({mode:'confirm',...})` → `Promise<boolean>`, `customDialog({mode:'prompt',...})` → `Promise<string|null>`. Тот же fade/scale переход, Esc/Enter, клик мимо → отмена, для деструктивных confirm (`okClass:'btn-danger'`) фокус на «Отмена» (случайный Enter не удалит данные). Защита от повторного определения (`if (window.customDialog) return`).
2. **`assets/css/style.css`** — добавлен `.btn-danger` (красная #dc3545 / hover #c82333) для деструктивных действий.
3. **`admin.php`** / **`index.php`** — `dialog.js` подключён перед `admin.js` / `player` соответственно.
4. **`assets/js/admin.js`** — все 6 `confirm()` заменены на `await customDialog({mode:'confirm', title, message, okText, okClass:'btn-danger'})`:
   - «Очистить лог сканирования?» (то, на которое жаловался пользователь)
   - «Удалить источник?»
   - «Сбросить состояние сканирования?»
   - «Очистить библиотеку?» (двойной confirm — второй «ПОСЛЕДНЕЕ ПРЕДУПРЕЖДЕНИЕ!»)
   - «Удалить пользователя?»
5. **`assets/js/player.js`** — `confirm()` «Удалить текст песни?» → `await customDialog(...)`.
6. `playlists.js` не тронут — там уже свой локальный `customDialog` (работает); `dialog.js` с ним не конфликтует (guard + IIFE-scope).

### Поведение
- Диалог в едином стиле приложения (тема-aware: `.modal`/`.modal-overlay` из style.css), с заголовком, сообщением, кнопками «Отмена» / «Очистить» (красная).
- Закрытие: Esc, клик мимо модалки, кнопка ✕, «Отмена».
- Для деструктивных действий фокус на «Отмена» — Enter по умолчанию отменяет, не удаляет.
- Системный `confirm()` больше не используется в админке и плеере.

### Проверка
- `node --check` для `dialog.js`, `admin.js`, `player.js` — OK.
- Рендер тестовой страницы (Playwright, headless Chromium): модалка открывается (`overlay.active`), title «Очистить лог сканирования?», message «Текущее содержимое будет удалено.», кнопки «Отмена» (`.btn-secondary`) + «Очистить» (`.btn-danger`), 420×165 visible, input отсутствует (confirm-режим). Скриншот: `scripts/render_dialog.py`.

### Изменённые файлы
`assets/js/dialog.js` (новый) · `assets/css/style.css` (+`.btn-danger`) · `admin.php`/`index.php` (+script) · `assets/js/admin.js` (6 confirm→customDialog) · `assets/js/player.js` (1 confirm→customDialog) · `package.json`/`README.md` → `7.91.6`.

## v7.91.5 (2026-11) — Фикс извлечения обложек: не терять обложки при ре-скане

### Корень бага
Скан `covers` начинался с **деструктивного pre-clear**: удалял ВСЕ файлы обложек из `uploads/covers/` и обнулял ВСЕ `cover_hash` в БД **ДО** повторного извлечения (`scanner_lib.php:119-130`). Если скан прерывался (web-timeout, кнопка «Остановить», просто много файлов) — большинство треков оставались без обложек: `cover_hash=NULL`, файл удалён, хотя до скана обложки были. Дополнительно `extract_cover` при неудаче метода удалял существующий файл обложки (`@unlink($out)`), а блок решения обнулял `cover_hash` при `has_cover=false` (а детекция даёт false negative на некоторых файлах) — так одна неудача или ложный «нет обложки» уничтожала ранее извлечённую обложку.

Воспроизведено тестом (`scripts/test_cover_extraction.py`, Python-копия логики): после pre-clear + прерывания скана после 1-го из 3 файлов — **2 из 3 треков потеряли обложки**.

### Фикс (`includes/scanner_lib.php`)
1. **Убран деструктивный pre-clear** для скана `covers` — больше не удаляются все обложки и не обнуляются все `cover_hash` upfront. Ре-экстракция идёт пофайлово.
2. **`extract_cover` переписана**: если старая обложка существует, извлечение идёт во **временный файл** `.tmp_<hash>.jpg` и переименовывается в финальный только при успехе (POSIX `rename` атомарно заменяет). При неудаче всех методов **старая обложка сохраняется** (возвращается существующий hash). Битый файл / timeout ffmpeg больше не разрушает чужие обложки.
3. **Блок решения**: `cover_hash` больше не обнуляется ни при неудаче extraction, ни при `has_cover=false` (детекция может давать false negative — `ffprobe -analyzeduration 10M` не всегда находит поток обложки). Существующая обложка сохраняется; файл без обложки и без `cover_hash` остаётся `null`.
4. Убрано предварительное удаление `md5($path).jpg` перед `extract_cover` (теперь `extract_cover` сама бережёт старую через temp+rename).

### Поведение
- Скан `covers` по-прежнему форсирует ре-экстракцию каждой обложки (пофайлово, через `existingHash=null`), но **без риска потерять всё при прерывании**.
- Скан `quick` пропускает неизменённые файлы (обложки сохраняются); `full` ре-экстрактит все.
- Файлы с unreliable-детекцией обложки (`has_cover=false` false negative) больше не теряют ранее извлеченную обложку.

### Проверка
- `scripts/test_cover_extraction.py`: конвейер работает (MP3/FLAC с обложкой → `has_cover=YES`, извлечение 1307B; без обложки → `no`); БАГ воспроизведён (2/3 потеряны); ФИКС OK (битый файл не разрушил чужие, 3/3 сохранены).
- Баланс скобок всех PHP (аккуратный string-aware чекер `scripts/php_balance.py`, корректно обрабатывающий `#` в regex-строках, в отличие от старого): `problems: 0` для `scanner_lib.php` и всех изменённых файлов.

### Изменённые файлы
`includes/scanner_lib.php` (pre-clear убран + `extract_cover` temp+rename + блок решения без обнуления) · `package.json`/`README.md` бейдж → `7.91.5` · тест `scripts/test_cover_extraction.py` + валидатор `scripts/php_balance.py`.

## v7.91.4 (2026-11) — Modal редактирования пользователя, тема orange по умолчанию, убрать «Local» из источника, очистка логов

Четыре правки по запросу пользователя:

### 1. Пользователи и доступ — modal редактирования имени + пароля
Раньше кнопка «✎» открывала browser-`prompt()` и позволяла сменить **только имя**. Теперь открывается **кастомное модальное окно** (`#user-edit-modal`, `.modal-overlay` — не системный prompt), где можно изменить **и имя входа, и пароль** одновременно:
- Поле «Имя входа» (предзаполнено текущим).
- Поле «Новый пароль» (placeholder «оставьте пустым — без изменений»; пусто → пароль не меняется).
- Чекбокс «Потребовать смену пароля при следующем входе» (ставит `must_change_pwd=1`).
- `Auth::setUserPassword($userId, $password, $forceChange)` — новый метод (валидация ≥8, bcrypt, опц. must_change). `api/users.php` — новый `action=edit` (rename + опц. password). `admin.js` — `userEdit()`/`userEditClose()` + submit-обработчик.

### 2. Тема ORANGE по умолчанию (фикс)
Раньше `default_theme` сеялся как **`'dark'`** в `sql/schema.sql` (baseline миграции 001). `install.php` сеил `'orange'` только если ключа не было — но он уже был (`'dark'`), поэтому orange **никогда не становился дефолтом**. Теперь:
- `sql/schema.sql`: сидер `'dark'` → **`'orange'`** (новые установки).
- `migrations/008_default_theme_orange.php`: `UPDATE settings SET value='orange' WHERE key='default_theme'` (существующие БД). **Запустите `php bin/migrate.php`** (или удалите `data/install.lock` и откройте `install.php` — миграция применится).
- `install.php`: `setting_set($db, 'default_theme', 'orange')` безусловно (upsert — перезаписывает `'dark'`).

### 3. Убрать «💻 Local (браузер)» из выбора источника
На главной странице селектор источника всегда содержал псевдо-опцию «💻 Local (браузер)» поверх источников пользователя — путало. Теперь в селекторе **только источники, введённые пользователем**; если источников нет — плейсхолдер «— нет источников —».
- `index.php`: убран `<option value="local">`; cfg получает `source` (id первого активного источника) + `source_type`.
- `bootstrap-data.js`: `window.__SOURCE__` + новый `window.__SOURCE_TYPE__`.
- `player.js`: введён `state.isRemote` (true если выбранный источник типа `mpd`). Рефактор 12 проверок `state.source !== 'local'` → `state.isRemote` (remote-control: playTrack/nextTrack/prev/togglePlay/seek/volume/repeat/shuffle); `state.source === 'local'` → `!state.isRemote` (auto-shuffle только в local-режиме). Change-handler читает `data-type` выбранной опции. На загрузке, если дефолтный источник MPD — `Remote.activate()` сразу.
- `remote.js`: `deactivate()` больше не сбрасывает `state.source='local'` (не ломает выбор локального источника).
- Локальные источники (type=local) играют через `stream.php` как раньше; MPD — через Remote. `loadLibrary` не фильтрует по source_id (как и было — MPD только backend воспроизведения).

### 4. Очистка логов в админке
Возле окна «Сканирование → лог» появилась кнопка **«🗑 Очистить лог»**. `api/scan_log.php` теперь принимает `POST action=clear` (admin + CSRF) — обнуляет `data/scan.log` через `ftruncate` (файл не удаляется, чтобы сканер продолжил дописывать). `admin.js` — `clearScanLog()` с подтверждением.

### Прочее
- `assets/css/style.css`: `.modal { min-width: min(400px, 90vw) }` (было `400px`) — modal больше не переполняет экраны ≤400px (375px mobile).
- Все изменённые JS прошли `node --check`; PHP — баланс-проверку тегов/скобок.

### Изменённые файлы
`includes/auth.php` · `api/users.php` · `assets/js/admin.js` · `admin.php` · `api/scan_log.php` · `sql/schema.sql` · `migrations/008_default_theme_orange.php` (новый) · `install.php` · `index.php` · `assets/js/bootstrap-data.js` · `assets/js/player.js` · `assets/js/remote.js` · `assets/css/style.css` · `package.json`/`README.md` бейдж → `7.91.4`.

## v7.91.3 (2026-11) — Установщик: кнопка «Установить» + убрана проверка sockets

`install.php` переписан в двухфазный flow с явной кнопкой установки:

- **GET** — показывает **проверки** и кнопку **«Установить»**. Проверки: PHP 8.0+, `pdo_mysql`/`mbstring`/`fileinfo`/`openssl`, FFmpeg и FFprobe в PATH, права на `data/` и `uploads/covers/`, наличие `config/database.php`, соединение с БД, статус миграций (`Migrator::migrate` — идемпотентно, отчёт «применено миграций: N (всего доступно: 7)»).
  - **кнопка «Установить» активна только когда все проверки OK**; при непройденных — `disabled` + подсказка «Исправьте ошибки выше и обновите страницу».
  - admin-аккаунт и `data/install.lock` на этом этапе **НЕ создаются**.
- **POST** (клик кнопки) — перезапускает проверки; если все OK — создаёт `admin` (пароль 16 символов, показывается один раз, `must_change_pwd=1`), сеет тему по умолчанию = `orange`, пишет `data/install.lock` (403 на повторный запуск). Рендерит результат с учётными данными + предупреждение удалить `install.php`.
- **Убрана проверка `sockets`** (раньше была `warn()`, неблокирующая). Расширение опционально (только для remote-MPD) — установщик его не проверяет; ставится отдельно при необходимости (`php -m | grep sockets`).
- Раньше `install.php` создавал admin + lock **сразу при заходе** (GET); теперь это отложено на явный клик кнопки — пользователь видит отчёт проверок и подтверждает установку.

UI: тёмная тема (#1a1a1a) + оранжевый акцент (#f60), как у плеера. Сводка состояния (`summary-ok`/`summary-fail`), адаптивность (375px: чек-лист в одну колонку, кнопка full-width, без горизонтального overflow — проверено headless-браузером).

### Изменённые файлы
`install.php` (переписан) · `README.md` (RU+EN: шаг установки с кнопкой «Установить», sockets-строка исправлена) · `package.json` / `README.md` бейдж → `7.91.3`.

## v7.91.2 (2026-11) — Двуязычная документация (README + LICENSE) и корректная установка

- **README.md** переписан на двух языках (Русский + English) с переключателем-навигацией вверху.
- **LICENSE** теперь содержит канонический текст MIT на английском + русский перевод (перевод информационный; юридическую силу имеет английский оригинал). Копирайт двуязычный: `Artem Bushnev (VitalForce) / Артем Бушнев (VitalForce)`.
- **Корректная установка** (раздел переписан по реальному `install.php`):
  - уточнено: установщик применяет **миграции** через `Migrator` (`migrations/001_initial_schema` читает `sql/schema.sql`), а не «применит schema.sql» напрямую;
  - добавлен шаг генерации `mpd_key` (32 байта → 64 hex) для AES-256-GCM шифрования паролей MPD;
  - добавлен шаг `mkdir -p uploads/covers` — каталог отсутствовал в архиве, и проверка `is_writable('uploads/covers')` в `install.php` падала;
  - точное описание проверок установщика: PHP 8.0+, `pdo_mysql`/`mbstring`/`fileinfo`/`openssl` (обязательно), `sockets` (warning), FFmpeg + FFprobe в PATH, права на `data/` и `uploads/covers/`, наличие `config/database.php`, соединение с БД;
  - упомянуты `data/install.lock` (блокирует повторный запуск, 403), тема по умолчанию = `orange`, смена пароля при первом входе;
  - добавлен раздел **CLI-инструменты (`bin/`)**: `migrate.php`, `scan.php`, `worker.php`;
  - структура проекта обновлена (`bin/`, `migrations/`, полный список `includes/`).
- **`uploads/covers/.gitkeep`** (новый) добавлен в архив — каталог кэша обложек теперь присутствует в релизе (после `chown` проверка `is_writable` проходит). `.gitignore`: добавлено `!uploads/covers/.gitkeep`.

### Изменённые файлы
`README.md` · `LICENSE` · `CHANGELOG.md` · `package.json` (версия → `7.91.2`) · `.gitignore` · `uploads/covers/.gitkeep` (новый).

## v7.91.1 (2026-11) — Релиз-гигиена: архив очищен от dev/build/dead-файлов

Релизный архив теперь содержит **только то, что нужно для установки и работы плеера**, плюс лицензию и пользовательскую документацию. Всё dev/build/test-окружение и мёртвый код исключены из архива (в source-дереве сохранены для разработки — обратимо).

### Исключены из архива

| Файл / каталог | Почему не нужен в релизе |
|---|---|
| `package.json`, `vite.config.js`, `tsconfig.json`, `src/` | Node/Vite/TS build-pipeline. Рантайм использует готовые `assets/js/*.js` (legacy-IIFE), а не собирает их на сервере. |
| `phpunit.xml.dist` | Конфиг PHPUnit (`tests/` уже исключён ранее). |
| `sw.js` | Заготовка service worker — **нигде не регистрировалась** (нет `navigator.serviceWorker.register`). Мёртвый код. |
| `manifest.json` | PWA-манифест **нигде не подключён** (нет `<link rel="manifest">`), а иконки `icon-192/512.png`, на которые он ссылается, физически отсутствуют → PWA-режим не работает. |
| `.gitignore`, `data/.gitkeep` | Git-метаданные/placeholder. Каталог `data/` остаётся в архиве через `data/.htaccess`. |
| `docs/`, `tests/` | Исключены ранее (внутренние документы / PHPUnit). |

### Оставлены (может показаться лишним, но нужно)

- **`sql/schema.sql`** — загружается в рантайме миграцией `migrations/001_initial_schema.php` (`$sqlFile = __DIR__ . '/../sql/schema.sql'`). Без неё установка падает.
- **`assets/js/vendor/three.core.js`** (1.46 МБ) + **`three.module.js`** — split-build Three.js 0.186.0: `three.module.js` — тонкий entry, `import`-ит реализацию из `./three.core.js`. Оба нужны для 3D-визуализаторов (`import(three.module.js)` в `visualizers-webgl.js`).
- **`bin/`** (`migrate.php`, `scan.php`, `worker.php`) — CLI-инструменты для миграций БД и фонового сканирования.
- **`composer.json`** — манифест PHP-зависимостей (php ≥8.0, ext-pdo/mbstring/openssl/sockets); полезен при деплое.
- **`LICENSE`**, **`README.md`**, **`CHANGELOG.md`** — лицензия (MIT + атрибуция Three.js) и пользовательская документация.

### Трекинг версии

Раньше версия дублировалась в `sw.js` (CACHE_VERSION) и `package.json`. Оба файла теперь исключены из архива, поэтому **версия трекается в `README.md` (бейдж) и `CHANGELOG.md`**. Source-дерево (`package.json`) обновлено до `7.91.1` для dev-консистентности.

## v7.91.0 (2026-11) — Админка: управление пользователями + тема по умолчанию Orange

### 1. Управление пользователями (новая секция «👥 Пользователи и доступ»)

В админку добавлен раздел для управления учётными записями входа:

- **Таблица пользователей** (`GET api/users.php`): ID, имя входа, роль, последний вход, флаг обязательной смены пароля, действия. Текущий пользователь помечен «(вы)».
- **✎ Сменить имя входа** (в т.ч. администратора) — `POST api/users.php` с `action=rename`: валидация (3–64 символа, набор `[A-Za-z0-9_\-@.]`, уникальность); при переименовании себя обновляется `$_SESSION['username']` без повторного входа.
- **🗑 Удалить пользователя** — `action=delete`: нельзя удалить себя или последнего администратора; связанные плейлисты/история удаляются каскадом (ON DELETE CASCADE в схеме `users`).
- **+ Создать пользователя** (форма): имя входа, пароль (≥8), роль (user/admin), галка «Потребовать смену пароля при первом входе» (по умолчанию включена) — bcrypt-хеш, проверка уникальности.

Бэкенд: три новых статических метода в `Auth` (`createUser` / `renameUser` / `deleteUser`) — вся валидация, хеширование и guard'ы (нельзя удалить себя / последнего админа) сосредоточены в auth-слое по образцу `changePassword`. Новый эндпоинт `api/users.php` (admin only + CSRF) только диспетчеризует и возвращает JSON. Все операции логируются через `Logger` с указанием администратора-инициатора.

### 2. Тема по умолчанию → Orange

Было `dark`. Стало `orange` во всех точках разрешения темы:
- `index.php` — `setting_get($db, 'default_theme', 'orange')`;
- `admin.php`, `playlists_manager.php` — `?? 'orange'` (в админке selected-чек опций темы переведён на resolved `$theme`, чтобы дропдаун сразу показывал Orange на свежей установке);
- `assets/js/bootstrap-data.js` — `cfg.default_theme || 'orange'`;
- `assets/js/player.js` — `localStorage.getItem('mp.theme') || __DEFAULT_THEME__ || 'orange'` (пользователи, уже выбравшие тему, свой выбор сохраняют — меняется только дефолт для новых);
- `install.php` — seed `default_theme='orange'` в таблицу `settings` при установке (если записи ещё нет).

Цикл тем кнопкой (`['dark','light','orange']`) не менялся — все три темы по-прежнему переключаются циклически.

### Изменённые файлы

- `includes/auth.php` — `+createUser` / `+renameUser` / `+deleteUser` (валидация, bcrypt, уникальность, guard'ы, логирование).
- `api/users.php` — **новый** эндпоинт: GET список + POST create/rename/delete (admin + CSRF).
- `admin.php` — секция «👥 Пользователи и доступ» (таблица + форма создания); тема fallback → orange; опции темы через resolved `$theme`.
- `assets/js/admin.js` — `loadUsers()` + `userRename`/`userDelete`/`userCreateForm` (через `data-uid`/`data-username`, без инлайн-строк в onclick → нет XSS через имя пользователя).
- `index.php`, `playlists_manager.php`, `assets/js/bootstrap-data.js`, `assets/js/player.js` — тема-дефолт → orange.
- `install.php` — seed `default_theme='orange'` в `settings`.
- `sw.js` — `CACHE_VERSION` → `mp-v7.91.0`; `package.json` / `README.md` — версия → `7.91.0`.

### Как проверить

1. Установка → открыть плеер: тема Orange по умолчанию (для пользователя без сохранённой темы).
2. Админка → «👥 Пользователи и доступ»: в таблице виден `admin`.
3. «+ Создать пользователя» → `testuser` / пароль ≥8 / role=user / галка → «Пользователь создан» → строка появилась в таблице.
4. ✎ на `testuser` → ввести `testuser2` → «Имя входа изменено» → обновилось в таблице.
5. 🗑 на `testuser2` → подтвердить → строка исчезла.
6. 🗑 на самом себе → кнопка скрыта / ошибка «Нельзя удалить самого себя».
7. ✎ на `admin` → переименовать → шапка и логи сразу показывают новое имя (без повторного входа).

## v7.90.7 (2026-11) — Shuffle: все алгоритмы + меню режимов + автоперемешивание на загрузке + фикс поиска

### 1. Подключены все алгоритмы перемешивания

Раньше работал только захардкоженный `combinedShuffle`. Теперь реализованы 6 режимов (диспетчер `shuffleTracks(tracks, mode)`), выбираемые **контекстным меню** кнопки shuffle (правый клик / долгий тап — меню `#shuffle-context-menu` уже было в разметке, но не было подключено):

| Режим | Алгоритм |
|---|---|
| 🎯 Комбинированное | скоринг smart(0-100)+weighted(0-30)+random(0-50) + перестановка по артистам |
| 🎲 Простое | Fisher–Yates, чистая случайность |
| 🧠 Умное | `last_played` asc (никогда не игравшие — первыми) + random |
| ⚖️ Справедливое | `play_count` asc → `last_played` asc → random (реже игравшие — раньше) |
| 📊 Взвешенное | `play_count` desc → random (популярные — раньше) |
| 🎤 По исполнителям | Fisher–Yates + жадная перестановка (никакие 2 подряд одного артиста) |

Выбор сохраняется в `localStorage` (персонально) + в настройке `shuffle_mode` (админ — через `api/settings.php`). При смене режима во время активного перемешивания — пересовка с новым алгоритмом. Левый клик по кнопке — по-прежнему toggle shuffle on/off.

### 2. Автоперемешивание при загрузке

При открытии страницы библиотека сразу показывается перемешанной (`shuffleAll(true, true)` — force + silent, без уведомлений). Управляется настройкой `auto_shuffle` (по умолчанию `'1'`). Действует **только в local-режиме** и только при открытом виде библиотеки (без активного поиска/фильтра/плейлиста) — в MPD-режиме это очистило бы очередь MPD и запустило воспроизведение на загрузке.

### 3. Фикс поиска

`api/tracks.php`: в FULLTEXT BOOLEAN MODE запрос теперь строится как `+токен*` для каждого слова (AND + prefix-match), а не один сплошной `"Royal HUnt*"`. Раньше несколько терминов OR-ились по умолчанию, и запрос «Royal HUnt» матчил и Royal Hunt (по «Royal»), и Hunter/Huntington/HUNTRX/Hunting High And Low (по «HUnt*») — лишние треки. Теперь требуются ВСЕ термины → «Royal HUnt» возвращает только Royal Hunt. Boolean-операторы (`+ - > < ~ * ( ) " ' \`) из запроса вырезаются.

### Изменённые файлы

- `api/tracks.php` — поиск `+токен*` AND.
- `api/settings.php` — `shuffle_mode` + `auto_shuffle` в `$publicKeys` (GET, для всех) и `$allowed` (POST, админ).
- `index.php` — `shuffle_mode` + `auto_shuffle` в `$appConfig`.
- `assets/js/bootstrap-data.js` — `window.__SHUFFLE_MODE__` + `window.__AUTO_SHUFFLE__`.
- `assets/js/player.js` — 6 алгоритмов + диспетчер, `shuffleAll(force, silent)`, контекстное меню режимов, auto-shuffle на загрузке, `state.shuffleMode`/`autoShuffle`.
- `LICENSE` — копирайт `Copyright (c) 2026 Артем Бушнев (VitalForce)`; добавлен раздел «Third-party components»: Three.js r186 (MIT) объявлен как bundled-компонент; FFmpeg/MPD помечены как внешние.
- `assets/js/vendor/LICENSE.threejs.txt` — полный текст MIT-лицензии Three.js рядом с bundled-файлами (`three.core.js`, `three.module.js`); оригинальный `@license`-заголовок в файлах сохранён.
- `package.json` — `version` → `7.90.7`, `license: MIT`, `author: Артем Бушнев (VitalForce)`; `composer.json` — `authors`; README — бейдж версии/лицензии/автора и актуальные 6 режимов перемешивания.
- Релиз-гигиена: из архива исключены dev-артефакты `docs/` (P3-ROADMAP, SECURITY-AUDIT) и `tests/` (PHPUnit) — в source-дереве сохранены для разработки; runtime их не использует (упоминания `docs/` — только комментарии в `bin/worker.php` и `api/events.php`).
- Бамп `CACHE_VERSION` → `mp-v7.90.7`.

### Как проверить

1. Перезагрузить страницу → библиотека сразу перемешана (local). Кнопка shuffle подсвечена.
2. Правый клик (или долгий тап) по кнопке shuffle → меню 6 режимов → выбрать «По исполнителям» → notify «Режим перемешивания: 🎤 По исполнителям», список пересован (никаких 2 подряд одного артиста).
3. Поиск «Royal HUnt» → только треки Royal Hunt (нет Hunter/Huntington/HUNTRX/A-ha).

## v7.90.6 (2026-11) — Fix: кастомная модалка для создания/переименования/удаления плейлиста

### Симптом

При создании нового плейлиста (кнопка «+ Новый плейлист» на `playlists_manager.php`) появлялось **браузерное системное окно `prompt()`**, а не собственное оформление приложения. То же — при переименовании (`prompt`) и удалении (`confirm`).

### Что изменилось

- **`assets/js/playlists.js`** — добавлена функция `customDialog(opts)` (Promise-based), собирающая модалку в DOM на тех же классах `.modal-overlay`/`.modal`/`.modal-header`/`.modal-close`, что и существующие модалки `index.php` (lyrics, add-to-playlist) — единый стиль, fade+scale переход, CSS-переменные проекта. Поддерживает режимы `prompt` (input + OK/Cancel → `string|null`) и `confirm` (message + OK/Cancel → `boolean`).
  - `plCreate()` — нативный `prompt('Имя нового плейлиста:')` → `customDialog({mode:'prompt', title:'Новый плейлист', okText:'Создать'})`.
  - `plRename()` — `prompt('Новое имя:')` → `customDialog({mode:'prompt', title:'Переименовать плейлист', okText:'Сохранить'})`.
  - `plDelete()` — `confirm('Удалить…')` → `customDialog({mode:'confirm', title:'Удалить плейлист', okText:'Удалить', okClass:'btn-danger'})`.
  - Fallback `alert()` в `showMsg()` (если `#pl-msg` отсутствует) заменён на временный плавающий тост — нативных диалогов в файле больше нет.
- Поведение модалки: Enter = подтвердить, Escape = отмена, клик по overlay или ✕ = отмена; пустое имя не закрывает диалог (подсвечивает поле); фокус и выделение в input при открытии; отзывчивая ширина `min(420px, 92vw)`.
- `playlists.js` грузится через `?v=<?=time()?>` и не входит в SW-кэш, поэтому обновление подхватится обычным обновлением страницы (Ctrl+R). Бамп `CACHE_VERSION` → `mp-v7.90.6` для единообразия версии.

### Как проверить

`playlists_manager.php` → «+ Новый плейлист» → должна появиться **своя** модалка с полем ввода и кнопками «Создать»/«Отмена» (не системный prompt). Аналогично — «✎» (переименовать) и «🗑» (удалить).

## v7.90.5 (2026-11) — Fix: добрать three.core.js для split-build Three.js 0.186.0

### Симптом

После v7.90.4 (переход на `import(THREE_URL)`) bare-specifier ошибка ушла, но 3D-визуализаторы всё ещё не запускались. В консоли:
```
GET http://…/assets/js/vendor/three.core.js 404 (Not Found)
[viz-webgl] Failed to load Three.js: TypeError: Failed to fetch dynamically imported module: …/three.module.js
```

### Корень проблемы

Локальный `assets/js/vendor/three.module.js` (662 772 байта) — это **split-build entry** современного Three.js **0.186.0** (байт-в-байт совпадает с `three@0.186.0/build/three.module.js`): строка 6 `import { …197 символов… } from './three.core.js'`, строка 7 реэкспортирует их оттуда. Сама реализация живёт в **`three.core.js`**, которого в `vendor/` не было → 404 → динамический импорт падал.

### Что изменилось

- **`assets/js/vendor/three.core.js`** — добавлен файл из `three@0.186.0/build/three.core.js` (1.46 МБ, 60 586 строк). Проверено: самодостаточный (0 внутренних `import`/`from`), экспортирует все 197 символов, которые затребует `three.module.js` (полное покрытие, ни одного missing). Теперь цепочка ESM резолвится: `import(three.module.js)` → `./three.core.js` (есть) → реализация.
- Код (`visualizers-webgl.js` из v7.90.4) без изменений — `import(THREE_URL)` уже корректен.
- Бамп `CACHE_VERSION` → `mp-v7.90.5`, чтобы сервис-воркер сбросил кэш и новый `three.core.js` гарантированно дошёл до браузера.

### Как проверить

F12 → выберите 3D-визуализатор → в логе:
`[viz-webgl] THREE_URL = …/assets/js/vendor/three.module.js`
`[viz-webgl] Three.js loaded (local), revision: 186`
`[viz-webgl] started: 3d_cube canvas size: …`

## v7.90.4 (2026-11) — Fix: 3D WebGL-визуализаторы не запускались (importmap в рантайме)

### Симптом

При локальном воспроизведении ни один 3D-эффект (`3d_cube`, `3d_sphere`, `3d_tunnel`, `3d_spiral`, `3d_nebula`, `3d_kaleidoscope`) не запускался — notify «Не удалось запустить WebGL визуализатор». GLSL-эффекты (raw WebGL, без Three.js) при этом работали.

### Корень проблемы

`visualizers-webgl.js` грузил Three.js через bare-спецификатор `import('three')` + динамически добавляемый importmap (`ensureImportmap()` вставлял `<script type="importmap">` в `<head>` в рантайме, при первом выборе 3D-режима). Но браузеры **игнорируют importmap, добавленный после начала загрузки модулей страницы** — в итоге `import('three')` падал с `TypeError: Failed to resolve module specifier "three"`, `loadThree()` reject'ил, `start()` возвращал `false`, и все `type:'threejs'` визуализаторы не запускались. GLSL-эффекты (`type:'webgl'`, Three.js не нужен) поэтому работали, а 3D — нет.

### Что изменилось

- **`assets/js/visualizers-webgl.js`** — `loadThree()` теперь импортирует Three.js **напрямую по URL**: `import(THREE_URL)` вместо `import('three')`. Динамический `import()` принимает полный URL (`https://host/assets/js/vendor/three.module.js`) или `'./...'`-путь и работает в рантайме **без importmap**. Вызов `ensureImportmap()` убран. `THREE_URL` вычисляется из `src` текущего скрипта (абсолютный URL), так что импорт резолвится корректно при любом расположении проекта и работает офлайн (файл локальный).
- Бамп версии: `sw.js`, `player.js` → v7.90.4.

### Как проверить

Откройте консоль (F12) → выберите 3D-визуализатор → в логе должно быть:
`[viz-webgl] THREE_URL = …/assets/js/vendor/three.module.js`
`[viz-webgl] Three.js loaded (local), revision: <чис>`
`[viz-webgl] started: 3d_cube canvas size: …`

Если вместо этого видите `Failed to load Three.js` — проверьте, что `assets/js/vendor/three.module.js` присутствует и отдаётся сервером (HTTP 200, same-origin).

## v7.90.3 (2026-11) — Fix: 502 с пустой причиной при ping MPD + возможность очистить пароль источника

### Корень проблемы

При ping remote-MPD возвращался `502 Cannot connect to MPD server at host:port` **с пустой причиной** (между `:6600` и `| частые причины` ничего не было). При этом MPD был запущен и слушал `0.0.0.0:6600`, а пароль в БД присутствовал (`gcm1:…`).

Причина: `MpdClient::connect()` при неудаче `reauth()` (команда `password` отклонена MPD) возвращал `false` **не записывая `lastError`** — поэтому сервер отдавал 502 без объяснения. А `reauth()` падал потому, что в источнике сохранён пароль, но в `mpd.conf` MPD **нет директивы `password`** — MPD без пароля отклоняет любую команду `password`.

Дополнительно: в `sources.php` пустой пароль при редактировании означал «сохранить существующий» — поэтому **пароль нельзя было очистить через форму**, и пользователь попадал в ловушку.

### Что изменилось

- **`includes/mpd.php`** — `reauth()` теперь записывает `lastError` с конкретной причиной («MPD отклонил пароль … в источнике сохранён пароль, но MPD либо без пароля, либо пароль не совпадает. Очистите поле «MPD password» …»). Все ветки `connect()`, возвращающие `false`, теперь оставляют читаемую причину.
- **`api/remote.php`** — 502 упрощён: показывает только хост:порт + реальную причину (из `lastError`). Убран вводящий в заблуждение хвост про SELinux (оказалось неактуально — пользователь на Ubuntu, не RHEL/Alma).
- **`admin.php`** — в форму источника добавлена галка **«Очистить сохранённый пароль»** и индикатор состояния пароля (`<small id="mpd-pwd-state">`).
- **`assets/js/admin.js`** — `sourceEdit()` показывает «пароль сохранён» / «пароль не задан» и сбрасывает галку очистки; сброс и при добавлении нового источника.
- **`api/sources.php`** — обновление источника разбито на 3 случая: новый пароль (ввод текста) / очистить (галка → `mpd_password=NULL`) / сохранить существующий (поле пусто, галка снята).

### Действие на сервере (немедленно, без редеплоя)

Раз у MPD нет пароля — очистите его в источнике одним SQL (затем ping):

```sql
UPDATE sources SET mpd_password = NULL WHERE id = 2;
```

Или дождитесь v7.90.3: в форме источника появится галка «Очистить сохранённый пароль» — поставьте её, сохраните, ping.

## v7.90.2 (2026-11) — Diagnostics: реальная причина неудачи ping MPD + вёрстка формы источника

### Что изменилось

- **`includes/mpd.php`** — `MpdClient::connect()` раньше глушал ошибки `@socket_create`/`@socket_connect` и возвращал `false` без объяснений. Теперь проверяется наличие расширения `sockets` и захватывается `socket_last_error()`/`socket_strerror()` с errno; причина доступна через новый `lastError()`. Для errno 13 (EACCES) подсказывается SELinux, для 111 (ECONNREFUSED) — `bind_to_address`.
- **`api/remote.php`** — ответ 502 при неудаче подключения теперь содержит хост:порт и реальную причину (например «Permission denied (errno 13)»), плюс краткий список частых причин (SELinux / php-sockets / bind_to_address).
- **`assets/js/admin.js`** — `mpdPing()` больше не маскирует 502/500 под «Это локальный источник»; «local»-подсказка показывается только для 404 «Нет … источника», в остальных случаях видна настоящая ошибка сервера.
- **`admin.php`** — подсказка «Для типа local поля MPD ниже не нужны…» перенесена наверх формы источника и сделана full-width (`grid-column:1 / -1`) вместо узкой ячейки сбоку.
- **`install.php`** — добавлена нефатальная проверка расширения `sockets` (бейдж WARN, не блокирует установку, т.к. MPD опционален).
- **`README.md`** — `sockets` добавлен в список расширений; в секцию MPD добавлены заметки про SELinux (`setsebool -P httpd_can_network_connect 1`) и `bind_to_address`.

### Почему ping MPD выдавал «Это локальный источник»

Кнопка ping для `type=remote` отправляет запрос на `api/remote.php?action=ping`. При неудаче подключения сервер возвращал 502 «Cannot connect to MPD server» — без причины. JS ловил ошибку по `indexOf('MPD')` и показывал вводящее в заблуждение «Это локальный источник». Реальная причина (чаще всего SELinux `httpd_can_network_connect=off` на AlmaLinux/RHEL, либо отсутствие `php-sockets`, либо MPD слушает только `127.0.0.1`) оставалась невидимой. Теперь причина видна напрямую.

### Действия на сервере (AlmaLinux/RHEL)

```bash
sudo setsebool -P httpd_can_network_connect 1   # разблокировать исходящий TCP из php-fpm
sudo dnf install php-sockets                     # если расширение не установлено
sudo systemctl restart php-fpm
```

Если MPD слушает только локалхост — укажите в источнике `mpd_host = 127.0.0.1` (php-fpm на том же хосте), либо `bind_to_address "0.0.0.0"` в `/etc/mpd.conf`.

## v7.90.1 (2026-11) — Hotfix: ParseError в миграции 006 ломал установку

### Корень проблемы

`migrations/006_mpd_password_encryption_marker.php:15` содержала описание в
одинарных кавычках с апострофом внутри русского слова:

```php
'description' => 'Marker cutover'а шифрования паролей MPD (без изменения схемы)',
```

Апостроф в `cutover'а` закрывал строку после `cutover`, кириллическая «а»
становилась голым идентификатором → PHP ParseError:
`syntax error, unexpected identifier "а", expecting "]"`.

`Migrator::migrate()` подключает файлы миграций через `require`; ParseError
ловится в `install.php:80` (catch Throwable) и показывается как detail
проверки «Схема БД применена» → установка падала на шаге схемы.

### Исправление

Строка переведена в двойные кавычки — апостроф становится литералом:

```php
'description' => "Marker cutover'а шифрования паролей MPD (без изменения схемы)",
```

Проверен весь код на аналогичный паттерн «латиница + апостроф + кириллица»
вне комментариев — других вхождений в строковых литералах нет (встречаются
только в комментариях: `expose'ит`, `poller'а` — безопасно).

## v7.90 (2026-11) — Bugfix: кнопка «Тексты» в админке не работала

### Корень проблемы

Кнопка «Тексты» запускала lyrics-скан **синхронно внутри HTTP-запроса**
(спецслучай в scanner.php). fetch_lyrics_from_apis перебирает 9 источников
по 8-10с каждый → один трек мог занять до 90с. FPM/nginx timeout (30-60с)
убивал процесс на середине батча, `scan_status` оставался в состоянии
`running` навсегда → UI показывал «идёт…» бесконечно → «не работает».

### Исправления

- **scanner.php:** убран sync-спецслучай для lyrics. Теперь lyrics-скан
  запускается через async background-процесс (`nohup php bin/scan.php lyrics &`)
  как и остальные типы (quick/full/covers). CLI-процесс не имеет web-timeout.
- **run_lyrics_scan (scanner_lib.php):** определяет `PHP_SAPI`:
  - **CLI-режим** (основной путь): обрабатывает **ВСЕ** треки за один запуск,
    без батчей/рестартов. Прогресс пишется через `Database::freshConn()`
    (отдельное auto-commit соединение) — poller видит его мгновенно, даже пока
    идёт длинный скан. Процесс переживает закрытие вкладки браузера (nohup).
  - **WEB fallback** (если exec() отключён): мелкие батчи (8 треков / 12с) с
    auto-continue из admin.js. Бюджет времени проверяется в начале итерации —
    медленный трек не начнётся, если budget исчерпан (12с + 15с/трек = 27с < 30с).
- **fetch_lyrics_from_apis:** добавлен параметр `$deadline` (per-track budget,
  15с) — источники перебираются пока budget не исчерпан; проверки `$over()`
  перед источниками 2-9. `curl_fetch` cap на 5с (один зависший источник не
    съедает весь budget). Подпись обратно-совместима (api/lyrics.php не
    передаёт deadline — per-track кнопка «Найти текст» пробует все источники).
- **«Не переводить»:** при массовом скане сохраняется **только оригинальный**
  текст (`lyrics_text` + `source`), без `translation_ru`. Перевод не
  генерируется. Кнопка «Перевести» в плеере работает по запросу для трека.
- **admin.js scanStart:** при ошибке POST (504/сеть) больше не сбрасывает
  poller — скан мог запуститься в фоне; pollScan сам определит реальный state.

### Источники текстов (бесплатные, без API-ключей)

Genius → AZLyrics → lrclib.net → lyrics.ovh → Musixmatch → letras →
lyrsense → amalgama → dfm. Англоязычные источники первыми (фикс v7.88),
`lyrics_looks_english()` отсекает неанглийский текст. lrclib/ovh проверены —
отвечают 200. Genius/AZLyrics могут блокировать датацентровые IP (403/302) —
на пользовательском сервере обычно работают.

## v7.89 (2026-11) — Bugfix: local source / MPD confusion in admin UI

### Исправления

- **Local-источники и MPD (UI-fix):** для источника `type=local` кнопка `ping`
  всегда показывала «fail», а в колонке MPD стояло «—» — это вводило в
  заблуждение (казалось, что «не подключается»). На самом деле local-источники
  не используют MPD вовсе: браузер играет файлы напрямую через `stream.php`.
  - Кнопка `ping` теперь показывается **только** для `type=remote`.
  - В колонке MPD для local-источников стоит бейдж «браузер» (зелёный) с
    tooltip-пояснением, вместо «—».
  - В форму источника добавлена подсказка: поля MPD host/port/password нужны
    только для `type=remote`.
  - `mpdPing()` в admin.js: при 404 «Нет доступного MPD-источника» показывает
    понятное сообщение вместо «Ping failed».
- **Архитектура подтверждена:** `api/sources.php` не требует MPD-полей для
  local; `api/stream.php` обслуживает аудио по track ID с Range-поддержкой;
  `player.js` при `state.source==='local'` ставит `audio.src = stream_url`.

## v7.88 (2026-11) — Bugfixes: scan progress, WebGL visualizers, English lyrics

### Исправления

- **Прогресс сканирования (P-fix):** прогресс показывал «0% (0/2273)» почти
  10 минут и обновлялся раз в 1000 файлов. Причина — `scan_status.processed`
  обновлялся только на границе группы из 1000 файлов на основном соединении
  `$db`, которое держало незакоммиченную транзакцию; в InnoDB REPEATABLE READ
  poller (`api/scanner.php`) не видел незакоммиченные writes.
  - Добавлен `Database::freshConn()` — второе PDO-соединение с auto-commit.
  - `scan_update_progress()` пишет прогресс через отдельное соединение —
    мгновенно видно poller'у во время основной транзакции.
  - В `scan_process_batch` прогресс обновляется **каждые 20 файлов** (`$PROGRESS_EVERY = 20`)
    вместо 1000 + финальный flush перед Phase 3.
- **Визуализации GLSL/WebGL (P-fix):** все 22 режима `3d_*`/`glsl_*` не запускались
  (работала только «простая» Canvas 2D). Причина — `isWebGLMode(mode)` проверял
  `window.WebGLViz`, который ещё не загружен при первом выборе (lazy-load).
  Циклическая зависимость: ветка WebGL (запускающая lazy-load) выполнялась
  только если WebGLViz уже загружен. Исправлено статической проверкой префикса
  `3d_`/`glsl_` до загрузки бандла.
- **Тексты песен на английском (P-fix):** `fetch_lyrics_from_apis` возвращал
  корейский/китайский текст для англоязычных песен (напр. «Joy — Hello»).
  - Добавлен `lyrics_looks_english()` — отклоняет текст с <70% латиницы.
  - Источники переупорядочены (английский-первый): Genius → AZLyrics → lrclib
    → lyrics.ovh → Musixmatch → letras → lyrsense → amalgama → dfm.
  - lrclib: добавлен `/api/search` с приоритетом `lang='en'`.
  - Все источники бесплатные (scraping / free API).

## v7.87 (2026-11) — Security audit implementation

### Критические исправления (P0)

- **P0-1: Удалён `api/_debug.php`** — эндпоинт раскрывал структуру БД и пути ФС.
  Добавлен `api/.htaccess`, блокирующий любой `*_debug.php` / `*.test.php` /
  `*.tmp.php` / `*.bak` через HTTP.
- **P0-2: Аутентификация переписана с нуля** — настоящий bcrypt-логин вместо
  режима «LAN без пароля». Реализованы: rate-limiting через существующую
  таблицу `login_attempts` (5 попыток / 15 мин на пару username+IP с
  lockout), серверные сессии с регенерацией ID при входе, принудительная
  смена пароля через `users.must_change_pwd`, разделение HTML (редирект на
  `login.php`) и API (401 JSON). Подключён `assets/js/auth-guard.js` —
  глобальный перехватчик 401 для fetch.
- **P0-3: Пароли MPD шифруются AES-256-GCM** на уровне приложения
  (`includes/crypto.php`). Ключ хранится в `config/database.php`
  (`mpd_key`, 64 hex-символа), не в БД. Расшифровка — только в памяти на
  время запроса (`api/remote.php`), plaintext немедленно очищается.
  Дамп БД больше не раскрывает пароли MPD. Существующие plaintext-пароли
  прозрачны до следующего сохранения через админку (legacy-fallback в
  `mpd_decrypt`).
- **P0-4: SSL-верификация включена** в `includes/lyrics_sources.php` и
  `api/lyrics.php` — `CURLOPT_SSL_VERIFYPEER=true`, `VERIFYHOST=2`.
  Автоопределение системного CA-пакета (`MPM_CA_BUNDLE` в `functions.php`)
  для Debian/Ubuntu/RHEL/macOS. Устранён MITM-вектор для lyrics и XSS
  через внедрённый JS.
- **P0-5: `config/database.php` удалён из репозитория** — оставлен только
  `config/database.example.php` с полем `mpd_key`. `config/database.php`
  в `.gitignore`. Установка требует `cp config/database.example.php
  config/database.php` и заполнения реальными учётными данными.

### Важные исправления (P1)

- **P1-1: Система миграций БД** — `includes/migrations.php` (класс
  `Migrator`) + каталог `migrations/` с именованными миграциями + CLI-раннер
  `bin/migrate.php`. Все runtime-DDL вынесены из `scanner_lib.php`
  (`file_mtime`), `api/scanner.php` (`scan_type` ENUM), `api/lyrics.php`
  (`lyrics` table) в миграции 001–006. `install.php` применяет схему через
  `Migrator::migrate()`. Единый источник истины для схемы.
- **P1-2: Сканер переписан на батчинг** — обработка в транзакциях с
  коммитом каждые 1000 файлов, multi-row `INSERT ... ON DUPLICATE KEY
  UPDATE` для батчей по 250 файлов, bulk-`UPDATE` для неизменённых (touch
  `updated_at`), обнаружение удалённых через `SELECT ... WHERE updated_at <
  scan_started_at` вместо полной загрузки таблицы. Ожидаемое ускорение
  полного перескана — 5–10× (10 000 треков: ~1.5 ч → ~15 мин).
- **P1-3: CSRF-токен принимается только из POST-тела или заголовка
  `X-CSRF-Token`** — `$_GET`-fallback удалён из `Csrf::verify()`. Токен
  больше не утекает в Referer / историю браузера / логи прокси.
- **P1-4: Глобальный exception handler** (`includes/bootstrap.php`) —
  логирует полное исключение со stack trace в `data/error.log` + центральный
  `Logger`, возвращает клиенту универсальное «Внутренняя ошибка сервера» с
  уникальным `error_id` (16 hex) для корреляции. SQLSTATE и SQL-запросы
  больше не утекают клиенту.
- **P1-5: `mpd_escape()`** — корректное экранирование MPD-протокола (только
  `\` и `"` согласно спецификации). `addslashes()` заменён на `mpd_escape`
  во всех местах передачи строковых аргументов (password, filepath, range).
- **P1-6: Мёртвый код аутентификации активирован** — `Auth::attempt`,
  `logout`, `changePassword`, таблица `login_attempts`, колонка
  `must_change_pwd`, функция `random_password` теперь реально
  используются (часть P0-2).
- **P1-7: Каркас ES-модулей + Vite** — `package.json`, `vite.config.js`,
  `src/player/` с пятью модулями (`player-core`, `player-controls`,
  `player-queue`, `player-keyboard`, `player-ui`) + `index.js` entry.
  `index.php` / `admin.php` условно грузят `assets/dist/*.js` (Vite-сборка)
  если собрано, иначе legacy-файлы. Минификация ~30–40% после `npm run
  build`. Полное извлечение функций из legacy IIFE — follow-up (см.
  `src/player/README.md`).

### Улучшения (P2)

- **P2-1: Индексы БД + FULLTEXT** — миграция 004 добавляет
  `idx_tracks_play_count`, `idx_tracks_last_played`, `idx_tracks_cover_hash`
  и `FULLTEXT(title, artist, album)`. Поиск в `api/tracks.php` переведён с
  `LIKE '%...%'` на `MATCH ... AGAINST ... IN BOOLEAN MODE` для запросов
  ≥ 3 символов (LIKE-fallback для коротких).
- **P2-2: `Logger` класс** (`includes/logger.php`) — уровни
  debug/info/warning/error, пишет в `data/app.log` с ротацией по размеру
  (10 MiB × 5 архивов). Min-уровень через env `MPM_LOG_LEVEL` или DB-
  setting `debug`. Хелпер `Logger::slowQuery()` для запросов > 500 мс.
- **P2-3: Тестовый фундамент** — `composer.json` + PHPUnit 10,
  `phpunit.xml.dist`, `tests/bootstrap.php`, unit-тесты для `functions`,
  `crypto`, `mpd_escape`, `csrf`, integration-тест для path-traversal в
  `stream`. Запуск: `composer install && composer test`.
- **P2-4: Persistent MPD-соединение** — `MpdClient::$pool` (статический
  пул по `host:port`), переиспользование между запросами одного PHP-FPM
  worker-цикла, `ping` при простое > 5 с для обнаружения разрыва,
  автоинвалидация пула при ошибке чтения. Устраняет 30–60 TCP-handshake в
  минуту на poll-нагрузке.
- **P2-5: Ленивая загрузка визуализаторов** — `visualizers-webgl.js`
  (~663 КБ с Three.js) больше не грузится eagerly. `assets/js/visualizer-loader.js`
  динамически инъектирует скрипт при первом выборе 3D/GLSL-визуализатора.
  `applyVisualizer()` в `player.js` вызывает `window.__loadWebGLViz()`
  перед активацией.
- **P2-6: CSP активирована** — inline-`<script>` и `<style>` вынесены из
  `index.php` (→ `assets/js/bootstrap-data.js` + `<script type="application/json"
  id="app-config">`) и `admin.php` (→ `assets/css/admin.css`). Корневой
  `.htaccess` задаёт строгую CSP: `default-src 'self'; script-src 'self';
  style-src 'self' 'unsafe-inline'; img-src 'self' data:; media-src 'self';
  connect-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors
  'self'`. (`'unsafe-inline'` для style-src — переходная мера, пока
  inline-`style="..."` атрибуты в index.php не мигрированы в CSS-классы.)

### Архитектурные заготовки (P3)

- **P3-1: SSE для MPD idle-режима** — `api/events.php` (SSE-эндпоинт, stub),
  план воркера `bin/mpd_idle_worker.php` в `docs/P3-ROADMAP.md`.
- **P3-2: Очередь задач** — миграция 005 (таблица `jobs`), `bin/worker.php`
  (CLI-воркер с atomic claim через `FOR UPDATE SKIP LOCKED`).
- **P3-3: PWA + Media Session** — `manifest.json`, `sw.js` (cache-first
  для shell, network-first для API, no-cache для stream/cover).
- **P3-4: TypeScript** — `tsconfig.json` (`allowJs + checkJs + strict`).
- **P3-5: Multi-room MPD** — план в `docs/P3-ROADMAP.md` (P2-4 pool уже
  keyed by host:port, так что multi-room connection-safe).

### Прочее

- `.gitignore` добавлен (config/database.php, data/*.log, uploads/covers/*,
  assets/dist/, node_modules/).
- `docs/P3-ROADMAP.md` — полный архитектурный план для P3-1…P3-5.

---

## v7.56 (2026-10)

### Исправлено
- **Three.js обновлён с r160 (CDN) до r186 (локально).**
  Файл `three.module.js` r186 скачан с GitHub и помещён в
  `assets/js/vendor/three.module.js` (663KB).
  Importmap уже указывает на локальный файл — работает офлайн.
- Из ваших скачанных файлов используется только `three.module.js`.
  Остальные (`three.core.js`, `three.webgpu.js`, `three.tsl.js`,
  `three.webgpu.nodes.js`) не нужны — они для WebGPU/TSL, а мы
  используем WebGL.

---

## v7.55 (2026-10)

### Исправлено
- **Критично: 3D визуализаторы не отображались — canvas был вне `.visualizer` div.**
  Причина: `<canvas id="visualizer-webgl">` находился вне `<div class="visualizer">`,
  поэтому CSS-правила `.visualizer canvas { width:100%; height:100% }` не применялись.
  Canvas имел размер 300×150 (дефолтный), Three.js рендерил в него, но он был невидим.
- **Canvas `#visualizer-canvas` и `#visualizer-webgl` перемещены внутрь `.visualizer` div.**
  Теперь оба canvas получают правильные размеры через CSS.
- **`WebGL not supported` для GLSL визуализаторов — исправлено.**
  Причина: один canvas не может иметь два разных WebGL контекста (Three.js WebGL2 + raw 'webgl').
  Решение: при `stop()` canvas **пересоздаётся** — заменяется на новый элемент,
  старый принудительно теряет контекст через `WEBGL_lose_context`.
- **`initFullscreenGLSL` теперь пробует `webgl2` → `webgl` → `experimental-webgl`.**
  Раньше только `webgl` — не работало после Three.js.

### Добавлено
- **Локальная копия Three.js** — `assets/js/vendor/three.module.js` (1.2MB).
  Работает без интернета! importmap указывает на локальный файл.
- **Debug логи** в `loop()` — первые 3 кадра логируют mode и dt для отладки.
- **Логирование** размера canvas при `started` и при получении GLSL контекста.

### Изменено
- `index.php`: canvas перемещены внутрь `.visualizer` div, убраны дубликаты внизу.
- `player.js`: убрано `vizOverlay.appendChild(vizCanvas)` — canvas уже внутри overlay.
- `visualizers-webgl.js`:
  - `canvas` теперь `let` (пересоздаётся при stop())
  - `canvasParent` и `canvasId` сохранены для пересоздания
  - `stop()` пересоздаёт canvas с force context loss
  - `initFullscreenGLSL` использует webgl2 fallback

---

## v7.54 (2026-10)

### Исправлено
- **Критично: 3D визуализаторы не работали — `THREE === undefined`.**
  Причина: Three.js r150+ убрал глобальный `THREE` из UMD-сборки `three.min.js`.
  Скрипт `three.min.js` теперь только выдаёт warning и не экспортирует объект.
- **Three.js теперь загружается через ES Modules + importmap.**
  - `visualizers-webgl.js` — classic script, не module (загружается синхронно)
  - При первом запуске 3D визуализатора динамически создаётся `<script type="importmap">`
  - Вызывается `import('three')` — загружает ES module с CDN
  - Three.js кешируется, повторных загрузок нет
- **`start()` теперь асинхронный** — возвращает `Promise<boolean>`.
  Для threejs визуализаторов сначала загружает Three.js, потом инициализирует.
- **`applyVisualizer()` обновлён** — обрабатывает Promise, показывает уведомления:
  - "Загрузка Three.js..." во время загрузки
  - "Визуализация: <название>" после успешного запуска
  - "Не удалось запустить..." при ошибке

### Изменено
- Убраны дублирующие `notify()` в обработчиках клика — `applyVisualizer()` сам
  показывает уведомления (важно для асинхронных WebGL визуализаторов).
- Все проверки `typeof THREE === 'undefined'` заменены на `!THREE` (локальная переменная).
- `index.php`: убран `<script src="three.min.js">`, оставлен только `visualizers-webgl.js`.

---

## v7.53 (2026-10)

### Добавлено
- **4 новых WebGL визуализатора** (всего теперь 10 WebGL + 21 Canvas 2D = 31):

  **Three.js (3D-сцены):**
  7. 🏔️ 3D Ландшафт — PlaneGeometry(96×96) с vertex shader (simplex noise 2D),
     цвет по высоте (синий → голубой → бирюзовый → жёлтый → розовый),
     wireframe overlay, вращающаяся камера, басы поднимают "холм" в центре
  8. 🧬 3D Спираль — DNA-like двойная спираль из 4000 частиц с шейдером,
     40 соединительных "мостиков" между нитями, пульсация радиуса от басов,
     вращение от средних частот, колебание по Y от высоких

  **Raw WebGL + GLSL:**
  9. 🌌 GLSL Фрактал — Julia set с 80 итерациями, smooth coloring,
     параметр Julia меняется от средних частот, zoom от басов,
     палитра косит от высоких частот
  10. 📊 GLSL Audio Terrain — перспективный осциллограф-террайн,
      сетка с движением к зрителю, волна-осциллограмма на террейне,
      scanlines, glow от баса, градиент бирюзовый→фиолетовый

### Технические детали
- **3D Ландшафт**: PlaneGeometry(30, 30, 96, 96) + vertex shader с simplex noise 2D,
  fog для глубины, DoubleSide
- **3D Спираль**: BufferGeometry с 4000 точек, 2 нити (чередование),
  LineSegments для мостиков, AdditiveBlending
- **GLSL Фрактал**: 80 итераций Julia set, smooth coloring (log2(log2(z²))),
  косинусная палитра (RGB со смещением 0.33)
- **GLSL Audio Terrain**: перспективная проекция в shader, текстура частот для
  высоты, движущаяся сетка, wave smoothstep

---

## v7.52 (2026-10)

### Добавлено
- **WebGL движок визуализации — гибрид Canvas 2D + Three.js + Raw WebGL/GLSL.**
  Архитектура: 21 Canvas 2D визуализатор остаются как есть, 6 новых на WebGL.
- **6 новых WebGL визуализаторов:**
  
  **Three.js (3D-сцены):**
  1. 🧊 3D Куб — вращающийся куб с GLSL шейдером на гранях, реагирует на частоты
  2. 🔮 3D Сфера — икосаэдр с vertex shader (simplex noise), деформируется от басов
  3. ✨ 3D Частицы — GPU particle system (15K частиц) с аддитивным блендингом
  4. 🌀 3D Туннель — полёт сквозь туннель из 40 колец + 500 частиц
  
  **Raw WebGL + GLSL:**
  5. 🌊 GLSL Плазма — классическая плазма с текстурой частот
  6. 🌆 GLSL Ретровейв — неоновая сетка, солнце, scanlines, chromatic aberration, VHS noise

- **Three.js подключён через CDN** (cdn.jsdelivr.net, v0.160.0).
- **Новый файл `assets/js/visualizers-webgl.js`** — отдельный движок для WebGL.
- **FPS мониторинг с auto-fallback:**
  - Средний FPS за 60 кадров
  - Если FPS < 30 более 3 секунд — уведомление + auto-fallback на 'off'
  - Защита от зависания на слабых GPU
- **Адаптивное разрешение** — `devicePixelRatio` ограничен до 2 (баланс качества/производительности).
- **Бейджи "WebGL"** в dropdown меню для новых визуализаторов.
- **Разделители категорий** в dropdown: off / Canvas 2D / WebGL 3D / GLSL.

### Архитектура
```
audio (Web Audio API)
    ↓ AnalyserNode
    ↓ frequencyData (Uint8Array)
    ↓
Visualizer Engine
    ├── Canvas 2D (21 визуализатор в player.js)
    └── WebGLViz engine (visualizers-webgl.js)
         ├── Three.js: 3d_cube, 3d_sphere, 3d_particles, 3d_tunnel
         └── Raw WebGL/GLSL: glsl_plasma, glsl_retrowave
```

### Технические детали
- **3D Куб**: BoxGeometry + ShaderMaterial (fragment shader рисует сетку и glow)
- **3D Сфера**: IcosahedronGeometry(1.5, 4) + simplex noise в vertex shader
- **3D Частицы**: BufferGeometry с 15K точек, PointsMaterial с custom shader, AdditiveBlending
- **3D Туннель**: 40 TorusGeometry колец + 500 Points, fog для глубины
- **GLSL Плазма**: fullscreen quad, 5 синусоид + текстура частот
- **GLSL Ретровейв**: процедурный закат, солнце с полосами, перспективная сетка, scanlines, CA, VHS noise

### Производительность
- Pixel ratio: `Math.min(devicePixelRatio, 2)` — ограничение для слабых GPU
- Частиц: 15K (баланс)
- FPS мониторинг: каждые 60 кадров, fallback при <30 FPS

---

## v7.51 (2026-10)

### Добавлено
- **12 новых визуализаторов:**
  1. 🎵 Эффект басов — пульсирующие концентрические круги от центра
  2. 🎶 Мелодичные вибрации — плавные разноцветные волны разной частоты
  3. ⭕ Круговой аудиоспектр — частоты по кругу как лепестки
  4. 🧊 Бит куба — вращающийся 3D куб из частот
  5. 🎛️ Техно биты — сетка из пульсирующих квадратов
  6. 🎙️ Подкаст — минималистичный waveform с скруглёнными полосами
  7. 💧 Жидкий бит — плавно переливающиеся blob'ы
  8. 🌌 Ретрофутуризм — неоновая сетка с горизонтом и солнцем
  9. 🌈 Радуга — 7 разноцветных дуг
  10. 🔮 Абстрактная сфера — точки на поверхности вращающейся сферы
  11. 〰️ Параллакс волны — слоистые волны на разной глубине
  12. 🏙️ Городской таймлапс — силуэты зданий с пульсирующими окнами
- **Выпадающее меню для выбора визуализатора** — вместо циклического переключения.
  Клик по кнопке визуализации открывает список из 21 режима с эмодзи и названиями.
- **Отдельная кнопка быстрого отключения** (✕) — появляется когда визуализатор активен.
  Один клик — и визуализация выключена, без необходимости открывать меню.

### Изменено
- Кнопка визуализации теперь открывает dropdown меню (вместо циклического переключения)
- При выборе режима меню автоматически закрывается
- Клик вне меню закрывает его
- Активный режим подсвечивается в меню

---

## v7.50 (2026-10)

### Добавлено
- **Селектор сортировки в UI.** Выпадающий список рядом с поиском:
  - По названию (по умолчанию)
  - По исполнителю
  - По альбому
  - По дате добавления
  - По кол-ву проигрываний
  - По длительности
- **Кнопка порядка сортировки** (asc/desc) — переключает возрастание/убывание.
  Иконка меняется: ⬇ (desc) / ⬆ (asc).
- **Сортировка сохраняется в localStorage** (`mp.sort`, `mp.order`).
  Не сбрасывается при переходе между разделами (Библиотека → Избранное → Библиотека).
  Работает как `mp.view` и `mp.theme` — уже использовались в проекте.

### Решение
- **localStorage вместо БД** — потому что:
  1. В проекте уже так (`mp.view`, `mp.theme`) — консистентность
  2. Без задержек (не нужен API-запрос)
  3. Per-browser — разные члены семьи на одном аккаунте могут хотеть разную сортировку
  4. Без изменений схемы БД
  5. Работает офлайн

### Изменено
- `state.sort` и `state.order` загружаются из localStorage при инициализации
- При смене сортировки сбрасывается shuffle (старый перемешанный порядок неактуален)

---

## v7.49 (2026-10)

### Исправлено
- **Критично: в shuffle режиме после конца страницы играл не перемешанный трек.**
  Причина: `buildQueueFromCurrentPage()` делал `state.queue = state.tracks.map(t => t.id)`
  — только 50 треков текущей страницы! Это перезаписывало queue из 10000
  перемешанных треков. Когда доигрывал последний — `nextTrack()` загружал
  следующую страницу через API, которая возвращала НЕ перемешанные треки.
- **`buildQueueFromCurrentPage()` теперь проверяет shuffle режим.**
  В shuffle режиме queue не перезаписывается — остаётся `allTracksShuffled`.
- **`nextTrack()` в shuffle режиме** — новая логика:
  - НЕ загружает страницы через API (треки уже в `allTracksShuffled`)
  - Когда `qIndex` переходит на следующую страницу — обновляет `state.page`
    и `state.tracks` из `allTracksShuffled` slice
  - Перерисовывает библиотеку — пользователь видит перемешанную страницу

---

## v7.48 (2026-10)

### Исправлено
- **Критично: сломал локальный режим воспроизведения.**
  В v7.44 добавил визуальный переход страниц в `nextTrack()` — менял
  `state.page` и вызывал `renderLibrary()`/`renderPager()`. Но в оригинале
  было явно: "Load next page IN BACKGROUND — don't change state.page".
  Пользователь мог листать свою страницу, пока играет другая. Возвращено
  как было — фоновая загрузка без изменения `state.page`.
- **Убран визуальный переход из `pollStatus()` в remote.js** — тоже мог
  ломать локальный режим если `state.source` переключали.
- **MPD RESCUE упрощён и сделан надёжнее:**
  - Добавлен `rescueCooldown` (5 сек) — защита от повторного срабатывания
  - RESCUE сбрасывается в `_resetAppend()` и `activate()`
  - Задержка перед `play_pos` увеличена с 300мс до 500мс
  - Убраны избыточные комментарии

### Возвращено
- Локальный режим: `nextTrack()` снова загружает следующую страницу в фоне,
  не меняя `state.page` и не перерисовывая библиотеку.

---

## v7.47 (2026-10)

### Исправлено
- **Критично: MPD останавливался в конце страницы и не продолжал.**
  Причина: fallback был слишком консервативный — проверял `prevState === 'play'`
  и блокировался `!appending`. Если preload не успевал или зависал, MPD
  останавливался и никто его не перезапускал.
- **Полностью переписана логика auto-paging — две стратегии:**
  1. **PRELOAD** — за 10 секунд до конца последнего трека (было 5 сек)
     добавляем следующую страницу. MPD продолжает играть без остановки.
  2. **RESCUE** — если MPD всё-таки остановился, загружаем следующую
     страницу и возобновляем воспроизведение с первого трека новой страницы.
     Срабатывает ВСЕГДА когда MPD в `stop` и есть ещё страницы — независимо
     от `prevState` и `appending`.
- **Увеличен интервал polling с 1.5с до 1с** — чтобы не пропустить окно preload.
- **`queue_add_batch` теперь использует fast mode по умолчанию** —
  `commandList` с `add` порциями по 100 треков вместо `addid` один-за-другим.
  Быстрее в 100 раз, preload успевает за 10 секунд.

### Изменено
- Окно preload: 5 сек → 10 сек
- Интервал polling: 1.5 сек → 1 сек
- `queue_add_batch`: fast mode по умолчанию (параметр `fast=1`)
- RESCUE стратегия: не зависит от `prevState` и `appending`

---

## v7.46 (2026-10)

### Исправлено
- **Критично: MPD останавливался в конце страницы.**
  Причина: fallback вызывал `play` без параметра — MPD остановился на последнем
  треке предыдущей страницы (позиция N-1). `play` без параметра = `play 0` =
  первый трек всей очереди — начал бы играть первую страницу заново.
- **Fallback теперь использует `play_pos` API с правильной позицией.**
  - `appendNextPage()` возвращает `{ added: N, startPos: pos }` где `startPos`
    — позиция в MPD-очереди, с которой начинаются новые треки.
  - Fallback вызывает новый `play_pos` API action с `startPos` — возобновляет
    воспроизведение с первого трека новой страницы.
- **Визуальный переход страниц перенесён** из `appendNextPage()` в `pollStatus()`.
  Когда MPD переключается на трек с другой страницы, вычисляется
  `trackPage = floor(qIndex / limit) + 1` и обновляется `state.page`.

### Добавлено
- `play_pos` API action — воспроизведение с заданной позиции в MPD-очереди.

---

## v7.45 (2026-10)

### Исправлено
- **Критично: после shuffle MPD играл не перемешанную следующую страницу.**
  Причина: `_setAllLoaded()` устанавливал `lastLoadedPage = state.pages`, но
  `state.pages` было устаревшим в момент вызова — `loadLibrary()` обновляет
  `state.pages` ПОСЛЕ `_setAllLoaded()`. В итоге `lastLoadedPage` получал
  старое значение (5 вместо 200), и когда playback доходил до страницы 6 —
  auto-paging срабатывал и добавлял не перемешанные треки из API.
- **Заменён `lastLoadedPage = state.pages` на явный boolean флаг `allLoaded`.**
  - `allLoaded = true` полностью отключает auto-paging
  - Не зависит от `state.pages` — нет бага с устаревшим значением
  - `pollStatus`: оба условия auto-paging проверяют `!allLoaded && !state.isShuffled`
  - `_resetAppend()` сбрасывает `allLoaded = false` (переактивирует auto-paging)
- **`nextTrack()` в MPD режиме** — добавлена проверка `!state.isShuffled`,
  в shuffle режиме `_appendNextPage` не вызывается.
- **Unshuffle вызывает `_resetAppend()`** — переактивирует auto-paging.

---

## v7.44 (2026-10)

### Исправлено
- **Shuffle в MPD теперь мешает ВСЕ треки из базы (до 10000).**
  Раньше `play_queue` использовал `addid` один-за-другим — 10000 TCP-запросов
  к MPD = 10+ секунд = таймаут. Теперь:
  - Добавлен `fast=1` параметр в `play_queue` — использует `commandList` с `add`
    порциями по 100 (1 TCP-запрос на чанк вместо 1 на трек = 100x быстрее).
  - Если чанк не проходит — fallback на `addid` для этого чанка.
  - `shuffleAll()` отправляет `fast=1` — 10000 треков за ~0.5с.
- **Shuffle больше не вызывает дублирующий auto-paging.**
  После shuffle `_setAllLoaded()` отключает auto-paging.

### Добавлено
- **Визуальный переход страниц при auto-paging.** Когда playback переходит на
  следующую страницу, `state.page` обновляется и библиотека перерисовывается.
- `play_queue` параметр `fast` для массового добавления через `commandList`.
- `Remote._setAllLoaded()` — помечает все страницы как загруженные (для shuffle).
- `loadLibrary` и `renderPager` экспортированы через `window.__Player`.

---

## v7.43 (2026-10)

### Исправлено
- **`play_queue` использует `playid` (playlist ID) вместо `playPos` (позиция).**
  `addid` возвращает стабильный playlist ID, который не сдвигается при
  добавлении/удалении треков. `playId()` запускает воспроизведение по ID —
  100% надёжно, без поиска позиции.
- **`seek` API использует `seekcur`** (перемотка в текущем треке). Не требует
  параметр `pos` от клиента.

### Добавлено (в `includes/mpd.php`)
- `MpdClient::addid($file, $position = -1)` — добавить файл, вернуть playlist ID
- `MpdClient::playId($id)` — воспроизведение по playlist ID
- `MpdClient::seekCur($time)` — перемотка в текущем треке
- `MpdClient::deletePos($pos)`, `deleteId($id)` — удаление из очереди
- `MpdClient::move($from, $to)` — перемещение трека в очереди

---

## v7.42 (2026-10)

### Исправлено
- **Auto-paging переставал работать после первого перехода между страницами.**
  Причина: `appendedNextPage` был boolean флагом — после первого append
  оставался `true` навсегда.
- **Заменён boolean флаг на счётчик `lastLoadedPage`.** Теперь append
  срабатывает всегда, когда `lastLoadedPage < state.pages`.
- **MPD auto-modes (`repeat`/`random`/`single`/`consume`) принудительно отключены.**
  Если режимы были включены — MPD циклил очередь или играл случайные файлы.
  Теперь `pollStatus` детектит любые включённые режимы и вызывает `force_modes`.
  - Добавлен `MpdClient::disableAutoModes()`
  - Добавлен `force_modes` API action
  - `setRepeat()`/`setRandom()` в MPD режиме — no-op + re-force off

---

## v7.41 (2026-10)

### Исправлено
- **Критично: только ~11 треков играли, остальные молча фейлились.**
  Причина: `play_queue` использовал `commandList` с `add` — атомарную
  транзакцию. Один несуществующий файл откатывал ВСЁ.
- **Переписан `play_queue` и `queue_add_batch` — используют `addid` по одному.**
  Ошибки логируются и пропускаются, остальные треки добавляются.
- **Фактическая позиция старта** определяется по реальному состоянию MPD-очереди.
- **`added_ids` массив** возвращается клиенту для синхронизации `state.queue`.

---

## v7.40 (2026-10)

### Исправлено
- **Воспроизведение плейлиста в MPD теперь зеркалит локальный режим.**
  Убран hack с переупорядочиванием очереди — `state.queue` остаётся в порядке
  библиотеки, `start = state.qIndex`.
- **Бесшовный auto-paging между страницами библиотеки.**
  За 5 секунд до конца последнего трека следующая страница добавляется
  (APPEND) в MPD-очередь — без остановки, без паузы.

### Добавлено
- Новый `queue_add_batch` API action — добавить несколько треков без clear/restart.

---

## v4.0.0 (2026-10)

### Добавлено
- Мульти-source архитектура: `local` (браузер) + `remote` (MPD).
- MPD API: `play`, `play_queue`, `pause`, `stop`, `next`, `prev`, `seek`,
  `volume`, `repeat`, `random`, `queue`, `queue_add`, `queue_clear`,
  `queue_shuffle`, `load_library`, `update`, `ping`, `status`.
- Три режима сканирования: quick / full / covers.
- Извлечение обложек через FFmpeg (300×300, JPEG cache).
- Три визуализатора: bars / wave / circle (Web Audio API).
- Три темы: dark / light / orange.
- Пять режимов shuffle: random / smart / fair / weighted / artists.
- Три режима repeat: none / one / all.
- Горячие клавиши, drag-and-drop плейлисты, mobile drawer.
- Защита от brute-force: 5 неудачных попыток на IP+username → 15 мин блок.
- Установщик с генерацией случайного пароля admin + смена пароля при первом входе.
- `install.lock` предотвращает повторный запуск установщика.
- Системные плейлисты: ❤️ Favorites, 🕐 Recent, 📊 Frequent.
- HTTP Range support в `api/stream.php` для перемотки.
- ETag + Cache-Control на endpoint обложек.
- Ролевой доступ: `admin` / `user`.

### Безопасность
- bcrypt хеширование паролей (PHP `password_hash`).
- CSRF токены на каждый state-changing запрос.
- HttpOnly + SameSite=Lax cookies (Secure при HTTPS).
- `realpath()` валидация на каждый доступ к файлу.
- Чувствительные директории заблокированы через `.htaccess`.
- Пароли MPD никогда не возвращаются в API-ответах или логах.
