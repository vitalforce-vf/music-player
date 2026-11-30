# P3 — Архитектурный план (долгосрочные задачи)

Этот документ фиксирует дизайн для пяти пунктов P3 из аудита. Каждый —
существенный рефакторинг; заготовки, приложенные вместе с этим файлом
(см. ссылки ниже), — отправная точка, а не готовая фича.

---

## P3-1 — Polling MPD в idle-режиме через SSE/WebSocket

**Цель:** устранить poll-нагрузку 30–60 TCP-handshake в минуту, удерживая
одно долгоживущее соединение к MPD с подпиской на `idle`-события, и пушить
изменения состояния в браузер через Server-Sent Events.

**Компоненты:**
- `bin/mpd_idle_worker.php` — долгоживущий CLI-процесс (systemd-unit):
  1. Подключается к MPD с командой `idle` (подписка на player/playlist/mixer/etc.).
  2. При каждом пробуждении `idle` выполняет `status` + `currentsong` и
     записывает снимок в небольшой SQLite-буфер (`data/mpd_state.db`) под
     одним ключом.
  3. Зацикливается бесконечно; переподключается при разрыве с backoff.
- `api/events.php` — SSE-эндпоинт (заготовка уже есть):
  1. `header('Content-Type: text/event-stream')`, отключает буферизацию прокси.
  2. Читает текущий снимок из SQLite-буфера, отправляет как начальное событие.
  3. Опрашивает `updated_at` буфера каждую 1 с; при изменении эмитит событие
     `state` с новым снимком.
  4. Каждые 15 с отправляет комментарий `ping`, чтобы удержать соединение.
- Фронтенд: заменить `Remote.pollStatus()` (на `setInterval`) на один
  `new EventSource('api/events.php')`, чей `onmessage` обновляет UI.

**Путь миграции:** один релиз держать существующий poll-путь как fallback
(`onerror` у EventSource → откат к `setInterval`), затем удалить.

**Файлы для создания:** `bin/mpd_idle_worker.php`, `systemd/mpd-idle.service`,
`api/events.php` (заготовка), `assets/js/sse-client.js`.

---

## P3-2 — Очередь задач для тяжёлых операций

**Цель:** запускать `scan_library`, `fetch_lyrics`, `extract_cover` вне
HTTP-запроса, с retry и распараллеливанием.

**Компоненты:**
- Таблица `jobs` — миграция 005 (уже в репозитории).
- `bin/worker.php` — CLI-воркер (заготовка уже есть):
  1. Атомарно забирает одну pending-задачу:
     `UPDATE jobs SET status='running', worker_id=?, started_at=NOW(),
      attempts=attempts+1 WHERE id=? AND status='pending'`
  2. Диспетчеризация по `type` (scan_library → run_scan, fetch_lyrics →
     fetch_lyrics_from_apis, extract_cover → extract_cover).
  3. При успехе: `status='finished', result=..., finished_at=NOW()`.
  4. При исключении: если `attempts < max_attempts` → `status='pending'`
     (retry); иначе `status='failed', error=...`.
- Эндпоинт постановки: `api/jobs.php` (POST) — ставит задачу в очередь,
  возвращает её id.
- Эндпоинт статуса: `api/jobs.php?id=N` (GET) — возвращает status/result.
- `systemd/mp-worker.service` — запускает N воркеров (`bin/worker.php --loop`).

**Файлы для создания:** `bin/worker.php` (заготовка), `api/jobs.php`,
`systemd/mp-worker.service`.

---

## P3-3 — PWA + Media Session API

**Цель:** устанавливаемое, работающее офлайн приложение с интеграцией в
системные media-controls.

**Компоненты:**
- `manifest.json` (заготовка) — name, icons, display:standalone, theme_color,
  background_color, start_url.
- `sw.js` (заготовка) — service worker:
  1. Install: precache оболочки (index.html, CSS, JS-бандл).
  2. Activate: чистка старых кэшей.
  3. Fetch: cache-first для оболочки, network-first для API, no-cache для
     `api/stream.php` + `api/cover.php` (range-запросы + авторизация).
- Media Session API: в player.js вызывать
  `navigator.mediaSession.metadata = new MediaMetadata({title, artist, album, artwork})`
  при смене трека; зарегистрировать action-handlers (play, pause, next, prev,
  seek). Это подключает hardware-кнопки / lock-screen controls / media-
  notification.
- Регистрация SW из index.php: `if ('serviceWorker' in navigator)
  navigator.register('sw.js')`.

**Файлы для создания:** `manifest.json` (заготовка), `sw.js` (заготовка),
`assets/img/icons/icon-192.png` + `icon-512.png` (сгенерировать).

---

## P3-4 — Миграция на TypeScript

**Цель:** постепенно типизировать фронтенд, чтобы ловить класс багов на
этапе сборки.

**Стратегия:** `allowJs + checkJs`, чтобы существующие `.js`-файлы
проверялись типами без переименования. Новый код пишется в `.ts`.

**Компоненты:**
- `tsconfig.json` (заготовка) — `strict: true`, `allowJs`, `checkJs`,
  `noEmit` (Vite handles emit через плагин).
- Генерация типов для API-ответов из `sql/schema.sql` — небольшой скрипт
  читает CREATE TABLE и эмитит `types/api.d.ts` с интерфейсами (`Track`,
  `Playlist`, `Source` и т.д.).
- Мигрировать `src/player/*.js` → `.ts` по одному модулю за раз
  (следует за P1-7).

**Файлы для создания:** `tsconfig.json` (заготовка), `scripts/gen-types.php`,
`types/api.d.ts` (генерируется).

---

## P3-5 — Multi-room MPD

**Цель:** поддержка нескольких одновременных MPD-источников с синхронизацией
очереди.

**Компоненты:**
- Таблица `sources` уже поддерживает несколько строк `type='remote'`.
- Фронтенд: переключатель источников в player-bar; у каждого источника свой
  экземпляр `MpdClient` (пул P2-4 ключуется по `host:port`, поэтому multi-
  room уже connection-pool-safe).
- Синхронизация очереди: новый action `api/remote.php?action=sync_queue&from=X&to=Y`
  копирует очередь из источника X в Y через `playlistinfo` → `add`.
- Per-source состояние в `api/events.php` — SSE-поток ключуется по
  `source_id`, фронтенд подписывается на события активного источника.

**Файлы для создания:** `api/remote.php` (расширить action `sync_queue`),
`assets/js/multi-room.js`, `index.php` (UI переключателя источников).
