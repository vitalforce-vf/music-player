# Отчёт по реализации правок аудита безопасности Music Player v7.86 → v7.87

**Дата:** 2026-11-17
**Версия:** v7.87
**Объём:** 25 правок из аудита (P0-1…P3-5)

## Сводка по приоритетам

| Приоритет | Пунктов | Реализовано полностью | Заготовка/план |
| --------- | ------- | --------------------- | -------------- |
| P0 (критические) | 5 | 5 | — |
| P1 (важные) | 7 | 6 | 1 (P1-7 каркас) |
| P2 (улучшения) | 6 | 6 | — |
| P3 (долгосрочные) | 5 | — | 5 (stubs + план) |

## P0 — критические исправления

### P0-1: Удаление debug-эндпоинта + защита api/
- **Удалён:** `api/_debug.php` (раскрывал структуру БД, пути ФС, учётные данные подключения).
- **Добавлен:** `api/.htaccess` — блокирует любой `*_debug.php`, `*.test.php`, `*.tmp.php`, `*.bak` через HTTP (Apache 2.4 `Require all denied` + 2.2 fallback).

### P0-2: Настоящая аутентификация (bcrypt + rate-limiting + сессии)
- **Переписан:** `includes/auth.php` — режим «LAN без пароля» удалён.
  - `Auth::attempt()` — bcrypt-верификация через `password_verify`, постоянное время (constant-time) даже для несуществующих пользователей.
  - Rate-limiting через существующую таблицу `login_attempts`: 5 попыток / 15 мин на пару (username, IP), lockout 15 мин после порога.
  - Серверные сессии с регенерацией ID при входе (`session_regenerate_id(true)`), HttpOnly + SameSite=Lax + Secure cookies.
  - Принудительная смена пароля через `users.must_change_pwd` — блокирует доступ (HTML → редирект на `login.php?action=change`, API → 403 JSON) пока пароль не сменён.
  - Разделение HTML/API: `Auth::requireLogin()` для HTML-страниц редиректит на `login.php?redirect=...`, для API (`/api/`, `Accept: application/json`, `X-Requested-With`) возвращает 401 JSON с `login_url`.
- **Обновлён:** `login.php` — поддержка `?redirect=`, корректная смена пароля через `Auth::requireLogin(allowMustChange: true)`.
- **Добавлен:** `assets/js/auth-guard.js` — глобальный перехватчик `fetch` для 401 (редирект на login) и 403-must_change.

### P0-3: Шифрование паролей MPD (AES-256-GCM)
- **Создан:** `includes/crypto.php` — `mpd_encrypt()`, `mpd_decrypt()`, `mpd_password_is_encrypted()`.
  - AES-256-GCM (authenticated), 96-bit IV, 128-bit tag.
  - Формат: `gcm1:` + base64(IV ‖ ciphertext ‖ tag) — безопасен для VARCHAR(255).
  - Ключ — 32 байта (hex 64 символа) в `config/database.php` (`mpd_key`), НЕ в БД.
  - Legacy-fallback: значения не в формате `gcm1:` трактуются как plaintext (миграция существующих источников без downtime).
- **Обновлён:** `api/sources.php` — шифрование при сохранении (POST), ошибка если `mpd_key` некорректен.
- **Обновлён:** `api/remote.php` — расшифровка в памяти перед использованием, **немедленная очистка** plaintext через `register_shutdown_function` + `$mpdPlainPwd = null`.
- **Миграция 006** — marker для аудита (без schema change, VARCHAR(255) достаточно).

### P0-4: SSL-верификация
- **Обновлён:** `includes/lyrics_sources.php:575-576` — `CURLOPT_SSL_VERIFYPEER=true`, `CURLOPT_SSL_VERIFYHOST=2` (было `false`/`false`).
- **Обновлён:** `api/lyrics.php:105-106` — то же.
- **Добавлен:** `MPM_CA_BUNDLE` в `includes/functions.php` — автоопределение системного CA-пакета (`/etc/ssl/certs/ca-certificates.crt` для Debian/Ubuntu, `/etc/pki/tls/certs/ca-bundle.crt` для RHEL, и т.д.).
- Устранён MITM-вектор для lyrics и потенциальный XSS через внедрённый в текст JS.

### P0-5: Конфиг вынесен из репозитория
- **Удалён:** `config/database.php` (содержал `CHANGE_ME`).
- **Обновлён:** `config/database.example.php` — добавлено поле `mpd_key` с инструкцией генерации (`openssl rand -hex 32`).
- **Создан:** `.gitignore` — `config/database.php`, `data/*.log`, `data/install.lock`, `uploads/covers/*`, `assets/dist/`, `node_modules/`.
- `install.php` проверяет наличие `config/database.php` и сообщает FAIL если отсутствует.

## P1 — важные исправления

### P1-1: Система миграций
- **Создан:** `includes/migrations.php` — класс `Migrator` с таблицей `schema_versions(version, applied_at)`.
  - `Migrator::migrate(PDO)` — применяет pending-миграции в транзакции.
  - `Migrator::pending(PDO)`, `Migrator::appliedVersions(PDO)`, `Migrator::discoverMigrations()`.
  - Поддержка `up` как массив SQL ИЛИ как callable(PDO): array.
  - Benign-error detection (Duplicate column/key, Can't DROP) для идемпотентности.
- **Создан:** `bin/migrate.php` — CLI-раннер (`php bin/migrate.php` / `--status`).
- **Создан:** `migrations/` с 6 миграциями:
  - `001_initial_schema.php` — baseline из sql/schema.sql (идемпотентный).
  - `002_tracks_file_mtime.php` — `ALTER TABLE tracks ADD COLUMN file_mtime` (вынесено из scanner_lib.php:57).
  - `003_scan_status_lyrics_enum.php` — `ALTER TABLE scan_status MODIFY scan_type ENUM(...,'lyrics')` (вынесено из api/scanner.php:40).
  - `004_fulltext_and_indexes.php` — индексы + FULLTEXT (P2-1).
  - `005_jobs_table.php` — таблица `jobs` (P3-2).
  - `006_mpd_password_encryption_marker.php` — marker P0-3.
- **Обновлён:** `install.php` — применяет схему через `Migrator::migrate()` вместо inline-парсера schema.sql.
- **Удалены runtime-DDL** из `scanner_lib.php` (ALTER file_mtime), `scanner.php` (ALTER scan_type), `api/lyrics.php` (CREATE lyrics table).

### P1-2: Сканер на батчинг/транзакции/multi-row INSERT
- **Переписан:** `run_scan()` в `includes/scanner_lib.php`.
  - **Транзакции:** группы по 1000 файлов в одной транзакции (`$COMMIT_EVERY = 1000`).
  - **Multi-row INSERT:** `INSERT INTO tracks (...) VALUES (...), (...) ... ON DUPLICATE KEY UPDATE` для батчей по 250 файлов (`$BATCH_SIZE = 250`) — использует существующий unique key `uq_tracks_source_path`.
  - **Bulk SELECT:** один `SELECT ... WHERE filepath IN (...)` на батч вместо N запросов.
  - **Touch для неизменённых:** `UPDATE tracks SET updated_at=NOW() WHERE source_id=? AND filepath IN (...)` — чтобы deletion detection работал при quick-scan skip.
  - **Удаление через updated_at:** `SELECT id, filepath FROM tracks WHERE source_id=? AND updated_at < $scanStartedAt` (вместо загрузки всей таблицы + file_exists на каждую строку).
  - **ffprobe JSON:** уже использовался (`-print_format json -show_format -show_streams`), обложка через `stream.disposition.attached_pic` — уже было.
  - Обработка ошибок: try/catch на каждый файл (один битый файл не роняет скан), rollBack на транзакцию.
- Ожидаемое ускорение: 5–10× на полном перескане (10 000 треков: ~1.5 ч → ~15 мин).

### P1-3: CSRF без GET-fallback
- **Обновлён:** `includes/csrf.php` — `Csrf::verify()` принимает токен только из `$_POST['_csrf']` или `$_SERVER['HTTP_X_CSRF_TOKEN']`. Строка `$_GET[self::FIELD_NAME]` удалена.
- Токен больше не утекает в Referer / историю браузера / логи прокси.

### P1-4: Глобальный exception handler с error_id
- **Переписан:** `includes/bootstrap.php`.
  - `set_exception_handler` — генерирует `error_id = bin2hex(random_bytes(8))` (16 hex).
  - Логирует полное исключение (class, message, file:line, stack trace, REQUEST, USER_ID, IP) в `data/error.log` + через `Logger::error()`.
  - Клиенту: JSON `{success:false, error:"Внутренняя ошибка сервера", code:500, error_id:"..."}` для API, минимальная HTML-страница с error_id для HTML.
  - SQLSTATE и SQL-запросы больше не утекают.
  - `set_error_handler` — конвертирует warnings/notices в `ErrorException` (кроме E_DEPRECATED), учитывает `@`-suppression.

### P1-5: mpd_escape()
- **Добавлен:** `mpd_escape()` и `mpd_quote()` в `includes/mpd.php`.
  - Экранирует ТОЛЬКО `\` и `"` (согласно спецификации MPD), порядок важен (backslash сначала).
  - НЕ экранирует одинарные кавычки и NUL (в отличие от `addslashes`).
- **Заменены:** все 7 вызовов `addslashes()` на `mpd_escape()` в `includes/mpd.php` (password, add, addid) и `api/remote.php` (play_queue, queue_add_batch, load_library).

### P1-6: Активация мёртвого кода аутентификации
- Часть P0-2: `Auth::attempt/logout/changePassword`, таблица `login_attempts`, колонка `users.must_change_pwd`, функция `random_password()` — все теперь реально используются.

### P1-7: Каркас ES-модулей + Vite
- **Создан:** `package.json` (Vite ^5.4), `vite.config.js` — бандлит legacy `assets/js/*.js` в `assets/dist/` с минификацией (esbuild) + sourcemaps.
- **Создан:** `src/player/` — 5 модулей (`player-core`, `player-controls`, `player-queue`, `player-keyboard`, `player-ui`) + `index.js` entry + `legacy-shim.js` + `README.md` с планом миграции.
- **Обновлён:** `index.php` / `admin.php` — условная загрузка `assets/dist/*.js` если собрано, иначе legacy.
- **Статус:** каркас готов, полное извлечение функций из legacy IIFE — follow-up (нужен `npm run build` + smoke-test).

## P2 — улучшения

### P2-1: Индексы + FULLTEXT
- **Миграция 004** — `idx_tracks_play_count(play_count)`, `idx_tracks_last_played(last_played)`, `idx_tracks_cover_hash(cover_hash)`, `FULLTEXT ft_tracks_title_artist_album(title, artist, album)`.
- **Обновлён:** `api/tracks.php` — поиск переведён с `LIKE '%...%'` на `MATCH(title, artist, album) AGAINST(? IN BOOLEAN MODE)` для запросов ≥ 3 символов (LIKE-fallback для < 3, т.к. InnoDB ft_min_word_len=3).

### P2-2: Logger
- **Создан:** `includes/logger.php` — класс `Logger` с уровнями debug/info/warning/error.
  - Пишет в `data/app.log` с ротацией по размеру (10 MiB × 5 архивов).
  - Min-уровень через env `MPM_LOG_LEVEL` или DB-setting `debug`.
  - `Logger::slowQuery($ms, $sql)` для запросов > 500 мс.
  - Подключён в `includes/bootstrap.php`.

### P2-3: PHPUnit
- **Создан:** `composer.json` (PHPUnit ^10), `phpunit.xml.dist`, `tests/bootstrap.php`.
- **Тесты:**
  - `tests/Unit/FunctionsTest.php` — format_duration, format_bytes, is_supported_audio, random_password.
  - `tests/Unit/CryptoTest.php` — AES-GCM round-trip, tamper detection, legacy fallback (8 тестов).
  - `tests/Unit/MpdEscapeTest.php` — экранирование `\`, `"`, НЕ-экранирование `'`/NUL, реалистичные пути.
  - `tests/Unit/CsrfTest.php` — генерация, verify, **критический тест: GET-fallback отклоняется** (P1-3).
  - `tests/Integration/StreamPathTraversalTest.php` — path-traversal для `ensure_safe_path`.
- Запуск: `composer install && composer test`.

### P2-4: Persistent MPD-соединение
- **Переписан:** `MpdClient` в `includes/mpd.php`.
  - Статический пул `self::$pool` по `host:port` → `[socket, version, last_activity, password]`.
  - `connect()` — переиспользует pooled socket, ping при простое > 5 с, re-auth при смене пароля.
  - `disconnect()` — возвращает socket в пул (НЕ закрывает), `close()` — принудительное закрытие.
  - `__destruct()` — disconnect (не закрывает, оставляет в пуле для следующего запроса worker-цикла).
  - `readResponse()` — при ошибке чтения инвалидирует запись пула.
  - `command()`/`commandList()` — обновляют `last_activity` после каждого вызова.
- Устраняет 30–60 TCP-handshake в минуту на poll-нагрузке.

### P2-5: Ленивая загрузка визуализаторов
- **Создан:** `assets/js/visualizer-loader.js` — `window.__loadWebGLViz()` динамически инъектирует `visualizers-webgl.js` при первом выборе WebGL-визуализатора (кэширует promise, single load).
- **Удалён:** eager `<script src="visualizers-webgl.js">` из `index.php`.
- **Патч:** `applyVisualizer()` в `player.js` — обёрнут в `startWebGL` функцию, вызывается через `(window.__loadWebGLViz ? __loadWebGLViz().then(startWebGL) : startWebGL())`.
- Ускорение первой загрузки на ~663 КБ.

### P2-6: CSP
- **Вынесены inline-скрипты:**
  - `index.php` — `window.__USER__` блок → `<script type="application/json" id="app-config">` + `assets/js/bootstrap-data.js` (CSP-friendly: `application/json` не выполняется как JS).
  - `admin.php` — `window.__CSRF__` блок удалён (избыточен, admin.js читает из meta).
- **Вынесены inline-стили:** `admin.php` (строки 39-373, 333 строки CSS) → `assets/css/admin.css`.
- **Активирована CSP** в корневом `.htaccess`:
  ```
  default-src 'self';
  script-src 'self';
  style-src 'self' 'unsafe-inline';   ← переходная, пока inline style="..." не мигрированы
  img-src 'self' data:;
  media-src 'self';
  connect-src 'self';
  base-uri 'self';
  form-action 'self';
  frame-ancestors 'self';
  ```
- `script-src 'self'` блокирует inline-JS (основной XSS-вектор, включая lyrics-инъекцию из P0-4).

## P3 — архитектурные заготовки

Все 5 пунктов реализованы как stubs + детальный план в `docs/P3-ROADMAP.md`:

- **P3-1 (MPD idle + SSE):** `api/events.php` — SSE-endpoint stub (читает `data/mpd_state.db`, эмитит `state` events, ping каждые 15 с). Воркер `bin/mpd_idle_worker.php` — в плане.
- **P3-2 (Очередь задач):** миграция 005 (таблица `jobs`) + `bin/worker.php` — CLI-воркер с atomic claim (`FOR UPDATE SKIP LOCKED`), dispatch по `type` (scan_library/fetch_lyrics/extract_cover), retry-логика через `attempts < max_attempts`.
- **P3-3 (PWA + Media Session):** `manifest.json` (standalone, theme #e94560), `sw.js` (cache-first shell, network-first API, no-cache для stream/cover).
- **P3-4 (TypeScript):** `tsconfig.json` (strict, allowJs, checkJs, noEmit).
- **P3-5 (Multi-room):** план в `docs/P3-ROADMAP.md` (P2-4 pool уже keyed by host:port → connection-safe для multi-room).

## Файлы добавлены / изменены / удалены

### Добавлены (27)
```
api/.htaccess
api/events.php
assets/css/admin.css
assets/js/auth-guard.js
assets/js/bootstrap-data.js
assets/js/visualizer-loader.js
bin/migrate.php
bin/worker.php
composer.json
docs/P3-ROADMAP.md
includes/crypto.php
includes/logger.php
includes/migrations.php
manifest.json
migrations/001_initial_schema.php
migrations/002_tracks_file_mtime.php
migrations/003_scan_status_lyrics_enum.php
migrations/004_fulltext_and_indexes.php
migrations/005_jobs_table.php
migrations/006_mpd_password_encryption_marker.php
package.json
phpunit.xml.dist
src/player/README.md
src/player/index.js
src/player/legacy-shim.js
src/player/player-core.js
src/player/player-controls.js
src/player/player-keyboard.js
src/player/player-queue.js
src/player/player-ui.js
sw.js
tests/bootstrap.php
tests/Unit/FunctionsTest.php
tests/Unit/CryptoTest.php
tests/Unit/MpdEscapeTest.php
tests/Unit/CsrfTest.php
tests/Integration/StreamPathTraversalTest.php
tsconfig.json
vite.config.js
.gitignore
```

### Удалены (2)
```
api/_debug.php
config/database.php
```

### Изменены (15)
```
.htaccess                      ← CSP активирована
CHANGELOG.md                   ← запись v7.87
admin.php                      ← external CSS/JS, auth-guard
api/lyrics.php                 ← SSL verify, runtime DDL removed
api/remote.php                 ← mpd_escape, crypto decrypt, logger
api/scanner.php                ← runtime DDL removed
api/sources.php                ← MPD password encryption
api/tracks.php                 ← FULLTEXT search
config/database.example.php    ← mpd_key field
includes/auth.php              ← полная переработка (bcrypt, rate-limit, sessions)
includes/bootstrap.php         ← exception handler с error_id, error handler
includes/csrf.php              ← no GET fallback
includes/functions.php         ← MPM_CA_BUNDLE
includes/lyrics_sources.php    ← SSL verify
includes/mpd.php               ← mpd_escape, persistent pool
includes/scanner_lib.php       ← batching, multi-row INSERT, runtime DDL removed
index.php                      ← app-config JSON, auth-guard, dist conditional
install.php                    ← Migrator::migrate()
login.php                      ← redirect, allowMustChange
```

## Известные ограничения / follow-up

1. **P1-7 (полное извлечение player.js):** каркас `src/player/` готов, но функции остаются в legacy IIFE. Нужен `npm install && npm run build` + smoke-test перед переключением script-тега на `src/player/index.js`.
2. **P2-6 (`style-src 'unsafe-inline'`):** переходная мера. В `index.php` ~100+ inline `style="..."` атрибутов — мигрировать в CSS-классы и убрать `'unsafe-inline'`.
3. **P3-1..P3-5:** заготовки + план, требуют реализации воркеров/UI.
4. **Тесты не запущены:** PHP CLI недоступен в окружении сборки. Все тесты написаны для PHPUnit 10, запуск: `composer install && composer test` на машине с PHP 8.0+.
5. **Существующие plaintext MPD-пароли:** `mpd_decrypt()` transparently fallback на plaintext. После деплоя нужно пересохранить каждый source через админку для re-encryption (миграция 006 считает сколько осталось).

## Проверка после деплоя

1. `cp config/database.example.php config/database.php` + заполнить + сгенерировать `mpd_key` (`openssl rand -hex 32`).
2. `php install.php` — применит миграции 001-006, создаст admin с `must_change_pwd=1`.
3. Вход → смена пароля → доступ.
4. (Опционально) `npm install && npm run build` — минификация JS в `assets/dist/`.
5. (Опционально) `composer install && composer test` — unit-тесты.
6. (Опционально) `php bin/migrate.php --status` — проверить применённые миграции.
