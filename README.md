# 🎵 Music Player v4 / Музыкальный плеер v4

**Version / Версия:** 7.97.12 (2026-11-27) · **License / Лицензия:** MIT · **Author / Автор:** Artem Bushnev (VitalForce) / Артем Бушнев (VitalForce)

![Music Player](docs/screenshot-main.png)

🌐 [Русский](#русский) · [English](#english)

> PHP 8.0+ · MariaDB 10.5+ / MySQL 8.0+ · FFmpeg/FFprobe · vanilla JS · HTML5 Audio / Web Audio API

---

# Русский

Веб-плеер для локальной музыкальной коллекции с поддержкой удалённого воспроизведения через MPD.

## ✨ Возможности

- 🎧 **Локальное воспроизведение в браузере** через защищённый stream-endpoint с поддержкой HTTP Range.
- 📡 **Удалённое воспроизведение через MPD**: play/pause/stop, next/prev, seek, volume, repeat/random, queue, load_library, update db.
- 🎼 **Сканирование библиотеки** (быстрое / полное / только обложки) с прогрессом в реальном времени.
- 🖼️ **Извлечение обложек** через FFmpeg, кэш в `uploads/covers/`, масштабирование до 300×300.
- 📚 **Плейлисты** пользовательские + системные (Избранное, Недавно прослушанные, Часто прослушиваемые).
- 🔁 **6 режимов перемешивания** (комбинированное / простое / умное / справедливое / взвешенное / по исполнителям) — выбор контекстным меню кнопки shuffle (правый клик / долгий тап); автоперемешивание библиотеки при загрузке страницы.
- 🔂 **3 режима повтора**: none / one / all.
- 🎨 **3 темы оформления**: dark / light / orange (по умолчанию — orange).
- 📊 **3 визуализатора**: bars / wave / circle (Web Audio API).
- 🔐 **Безопасность**: bcrypt-пароли, CSRF, HttpOnly+SameSite cookies, rate-limiting входа, защита от path traversal, шифрование паролей MPD (AES-256-GCM).
- ⌨️ **Горячие клавиши**, drag-and-drop сортировка плейлистов, адаптивный дизайн.

## 📦 Требования

- PHP 8.0+
- MariaDB 10.5+ или MySQL 8.0+
- FFmpeg и FFprobe в PATH
- Web-сервер (Apache или Nginx + PHP-FPM)
- (Опционально) MPD 0.21+ для удалённого воспроизведения

Расширения PHP: `pdo_mysql`, `mbstring`, `fileinfo`, `openssl` — обязательны; `sockets` — только для remote-MPD (без него `api/remote.php` не подключится к MPD; **установщик его не проверяет** — опционально, ставится позже при необходимости).

## 🚀 Установка

1. **Распакуйте архив** в веб-директорию, например `/var/www/music-player`.
2. **Создайте базу данных** и пользователя:
   ```sql
   CREATE DATABASE music_player CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE USER 'music_user'@'localhost' IDENTIFIED BY 'STRONG_PASSWORD';
   GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP ON music_player.* TO 'music_user'@'localhost';
   FLUSH PRIVILEGES;
   ```
3. **Скопируйте конфиг** `config/database.example.php` → `config/database.php` и заполните:
   - реквизиты БД (`host`, `dbname`, `username`, `password`);
   - `mpd_key` — 32-байтовый (256-битный) ключ AES-256-GCM, hex-кодированный (**64 hex-символа**). Он шифрует пароли MPD в таблице `sources`. Сгенерируйте:
     ```bash
     php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'
     # или: openssl rand -hex 32
     ```
     Храните ключ в секрете. При утечке — сгенерируйте новый и пересохраните каждый MPD-источник через админку (источники перешифруются).
4. **Создайте каталог для кэша обложек** (если его нет в архиве):
   ```bash
   mkdir -p uploads/covers
   ```
5. **Установите права** — веб-сервер должен писать в `data/` и `uploads/covers/`:
   ```bash
   sudo chown -R www-data:www-data data uploads
   sudo chmod -R 750 data uploads
   sudo chmod 640 config/database.php
   ```
   `www-data` — пользователь Apache/PHP-FPM в Debian/Ubuntu; в RHEL/AlmaLinux — `apache` или `nginx`.
6. **Откройте установщик** в браузере: `https://your-host/install.php`. Страница покажет **проверки** и кнопку **«Установить»**:
   - **окружение**: PHP 8.0+, расширения `pdo_mysql`/`mbstring`/`fileinfo`/`openssl`, FFmpeg и FFprobe в PATH;
   - **права** на `data/` и `uploads/covers/`, наличие `config/database.php`, соединение с БД;
   - **статус миграций** через `Migrator` (`migrations/001_initial_schema` читает `sql/schema.sql` + инкрементальные `002`–`007`);
   - кнопка **«Установить» активна только когда все проверки OK** (`sockets` не проверяется — опционален, только для MPD).
7. Нажмите **«Установить»** — установщик создаст учётную запись `admin` со случайным паролем (16 символов, показывается **один раз**), задаст тему по умолчанию = `orange` и создаст `data/install.lock` (**блокирует повторный запуск**, 403).
8. **Войдите** под `admin` с показанным паролем — при первом входе потребуется смена пароля.
9. **Удалите `install.php`** (или защитите его) — `data/install.lock` уже блокирует повторный запуск.
10. **Добавьте источник** в админ-панели (локальный путь к музыке или remote-MPD) и запустите сканирование.

## 🛠️ CLI-инструменты (`bin/`)

| Скрипт | Назначение |
|---|---|
| `bin/migrate.php` | Применить миграции БД вручную (обновление схемы без `install.php`). |
| `bin/scan.php` | Запустить сканирование библиотеки из CLI. |
| `bin/worker.php` | Фоновый обработчик очереди задач (сканирование и т.п.). |

Запуск: `php bin/migrate.php` (из корня проекта, где лежит `config/database.php`).

## 📡 Настройка MPD (опционально)

1. Установите MPD на целевое устройство:
   ```bash
   sudo apt install mpd mpc
   sudo systemctl enable --now mpd
   ```
2. В `/etc/mpd.conf` укажите `music_directory`, `bind_to_address`, `port`, `password`.
3. В админ-панели добавьте источник с `type=remote`, укажите `path` = `music_directory` MPD, `mpd_host`, `mpd_port`, `mpd_password`.
4. Проверьте соединение кнопкой **ping**.

> ⚠️ `source.path` в плеере ДОЛЖЕН совпадать с `music_directory` в `mpd.conf`. Иначе треки не будут найдены.

> 🔧 **Если ping MPD падает с «Cannot connect … Permission denied (errno 13)»** — это SELinux. На RHEL/AlmaLinux (enforcing по умолчанию) php-fpm не может открывать исходящие TCP-соединения:
> ```bash
> sudo setsebool -P httpd_can_network_connect 1
> sudo systemctl restart php-fpm
> ```
>
> **Если errno 111 (Connection refused)** — MPD не слушает указанный адрес. В systemd-режиме MPD часто слушает только `127.0.0.1` или Unix-сокет:
> - укажите в источнике `mpd_host = 127.0.0.1` (php-fpm на том же хосте, что и MPD);
> - либо в `/etc/mpd.conf` задайте `bind_to_address "0.0.0.0"` и `port "6600"`, затем `sudo systemctl restart mpd`.
>
> **Требуется PHP-расширение `sockets`** — без него клиент MPD не работает: `sudo dnf install php-sockets` (RHEL/Alma) / `sudo apt install php-sockets` (Debian/Ubuntu), затем restart php-fpm. Проверка: `php -m | grep sockets`.

## 🔌 API

| Endpoint | Метод | Назначение |
|---|---|---|
| `/api/tracks.php` | GET | Список / поиск треков |
| `/api/tracks.php` | POST | Массовые действия (favorite, add_to_playlist, increment_play) |
| `/api/playlists.php` | GET / POST / PATCH / DELETE | CRUD плейлистов |
| `/api/cover.php?id=N` | GET | Защищённая отдача обложки (ETag, Cache-Control) |
| `/api/stream.php?id=N` | GET | Потоковая отдача аудио с HTTP Range |
| `/api/scanner.php` | GET / POST | Статус / запуск сканирования |
| `/api/remote.php?action=...` | GET / POST | MPD API (см. список ниже) |
| `/api/sources.php` | GET / POST / DELETE | CRUD источников (admin) |
| `/api/settings.php` | GET / POST | Настройки |
| `/api/users.php` | GET / POST / PATCH | Управление пользователями (admin) |

### MPD actions

`ping` · `status` · `play` · `play_queue` · `pause` · `stop` · `next` · `prev` · `seek` · `volume` · `repeat` · `random` · `queue` · `queue_add` · `queue_clear` · `queue_shuffle` · `load_library` · `update`

## 🗂️ Структура проекта

```
music-player/
├── api/              # API endpoints (tracks, playlists, cover, stream, scanner, remote, settings, sources, users)
├── assets/
│   ├── css/          # style.css, mobile.css, admin.css
│   ├── img/          # иконки, SVG
│   └── js/           # player.js, remote.js, admin.js, playlists.js, mobile.js + vendor/three.*.js
├── bin/              # CLI: migrate.php, scan.php, worker.php
├── config/           # database.php (real, в .gitignore) + database.example.php
├── data/             # логи, install.lock, служебные данные
├── includes/         # bootstrap, auth, db, crypto, csrf, mpd, functions, logger, scanner_lib, lyrics_sources, migrations
├── migrations/       # миграции БД (001–007), читаются Migrator
├── sql/schema.sql    # baseline-схема (загружается миграцией 001)
├── uploads/covers/   # кэш обложек (regenerated by scanner)
├── admin.php         # админ-панель
├── index.php         # главный интерфейс плеера
├── install.php       # одноразовый установщик
├── login.php         # вход
├── logout.php        # выход
├── playlists_manager.php
├── .htaccess         # Apache: защита директорий, CSP, кэш статики
├── CHANGELOG.md
├── LICENSE           # MIT (EN + RU)
└── README.md
```

## ⚙️ Веб-сервер

### Apache
Включите `mod_rewrite`, `mod_headers`, `mod_expires`. `.htaccess` уже настроен: блокирует прямый доступ к `config/`, `data/`, `includes/`, `sql/` и `uploads/` (кроме `covers/`), задаёт CSP и заголовки безопасности, кэширует статику.

### Nginx
```nginx
location ~ ^/(config|data|includes|sql)/ {
    deny all;
    return 403;
}
location / { try_files $uri $uri/ /index.php?$query_string; }
location ~ \.php$ {
    fastcgi_pass unix:/run/php/php8.1-fpm.sock;   # поправьте версию PHP
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
}
```

## ⌨️ Горячие клавиши

| Клавиша | Действие |
|---|---|
| `Space` | Пауза / воспроизведение |
| `←` / `→` | Предыдущий / следующий |
| `↑` / `↓` | Громкость |
| `M` | Звук вкл/выкл |
| `S` | Перемешивание |
| `R` | Повтор |
| `/` | Фокус на поиске |
| `?` | Справка |

## 🛡️ Безопасная эксплуатация

- ✅ HTTPS, сильный пароль администратора, смена пароля при первом входе.
- ✅ Удалите `install.php` после установки (`data/install.lock` блокирует повторный запуск).
- ✅ Закройте `config/`, `data/`, `includes/`, `sql/`, `uploads/` (кроме кэша обложек через `api/cover.php`).
- ✅ Права `640` на `config/database.php`; каталоги `data/`, `uploads/` — `750`.
- ✅ Не открывайте CORS как `*` в production.
- ✅ Не публикуйте MPD-порт `6600` в интернет — используйте VPN/SSH-туннель.
- ✅ MPD-пароли никогда не возвращаются в API и не пишутся в логи (хранятся зашифрованными AES-256-GCM).

## 📜 Лицензия

MIT. См. [LICENSE](LICENSE) (текст на английском + русский перевод).
FFmpeg и MPD — внешние утилиты/сервисы, в состав проекта не входят.

---

# English

A web player for a local music collection with optional remote playback via MPD.

## ✨ Features

- 🎧 **In-browser local playback** via a secured stream endpoint with HTTP Range support.
- 📡 **Remote playback via MPD**: play/pause/stop, next/prev, seek, volume, repeat/random, queue, load_library, update db.
- 🎼 **Library scanning** (quick / full / covers-only) with real-time progress.
- 🖼️ **Cover-art extraction** via FFmpeg, cached in `uploads/covers/`, scaled to 300×300.
- 📚 **Playlists** — user-defined + system (Favorites, Recently Played, Frequently Played).
- 🔁 **6 shuffle modes** (combined / simple / smart / fair / weighted / by-artist) — choose via the shuffle button's context menu (right-click / long tap); auto-shuffles the library on page load.
- 🔂 **3 repeat modes**: none / one / all.
- 🎨 **3 themes**: dark / light / orange (default — orange).
- 📊 **3 visualizers**: bars / wave / circle (Web Audio API).
- 🔐 **Security**: bcrypt passwords, CSRF, HttpOnly+SameSite cookies, login rate-limiting, path-traversal protection, MPD-password encryption (AES-256-GCM).
- ⌨️ **Hotkeys**, drag-and-drop playlist sorting, responsive design.

## 📦 Requirements

- PHP 8.0+
- MariaDB 10.5+ or MySQL 8.0+
- FFmpeg and FFprobe in PATH
- A web server (Apache or Nginx + PHP-FPM)
- (Optional) MPD 0.21+ for remote playback

PHP extensions: `pdo_mysql`, `mbstring`, `fileinfo`, `openssl` — required; `sockets` — only for remote-MPD (without it `api/remote.php` cannot connect to MPD; **the installer does not check it** — optional, installed later if needed).

## 🚀 Installation

1. **Extract the archive** into a web directory, e.g. `/var/www/music-player`.
2. **Create the database** and user:
   ```sql
   CREATE DATABASE music_player CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE USER 'music_user'@'localhost' IDENTIFIED BY 'STRONG_PASSWORD';
   GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP ON music_player.* TO 'music_user'@'localhost';
   FLUSH PRIVILEGES;
   ```
3. **Copy the config** `config/database.example.php` → `config/database.php` and fill in:
   - DB credentials (`host`, `dbname`, `username`, `password`);
   - `mpd_key` — a 32-byte (256-bit) AES-256-GCM key, hex-encoded (**64 hex chars**). It encrypts MPD passwords in the `sources` table. Generate one:
     ```bash
     php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'
     # or: openssl rand -hex 32
     ```
     Keep this key secret. If it leaks — generate a new one and re-save each MPD source via the admin panel (sources are re-encrypted on save).
4. **Create the cover-art cache directory** (if absent from the archive):
   ```bash
   mkdir -p uploads/covers
   ```
5. **Set permissions** — the web server must write to `data/` and `uploads/covers/`:
   ```bash
   sudo chown -R www-data:www-data data uploads
   sudo chmod -R 750 data uploads
   sudo chmod 640 config/database.php
   ```
   `www-data` is the Apache/PHP-FPM user on Debian/Ubuntu; on RHEL/AlmaLinux use `apache` or `nginx`.
6. **Open the installer** in the browser: `https://your-host/install.php`. The page shows **checks** and an **«Install»** button:
   - **environment**: PHP 8.0+, extensions `pdo_mysql`/`mbstring`/`fileinfo`/`openssl`, FFmpeg and FFprobe in PATH;
   - **permissions** on `data/` and `uploads/covers/`, presence of `config/database.php`, DB connection;
   - **migration status** via `Migrator` (`migrations/001_initial_schema` reads `sql/schema.sql` + incremental `002`–`007`);
   - the **«Install» button is active only when all checks are OK** (`sockets` is not checked — optional, MPD only).
7. Click **«Install»** — the installer creates the `admin` account with a random password (16 chars, shown **once**), sets the default theme to `orange`, and creates `data/install.lock` (**blocks re-runs**, 403).
8. **Log in** as `admin` with the shown password — a password change is required on first login.
9. **Delete `install.php`** (or protect it) — `data/install.lock` already blocks re-runs.
10. **Add a source** in the admin panel (local music path or remote-MPD) and start a scan.

## 🛠️ CLI tools (`bin/`)

| Script | Purpose |
|---|---|
| `bin/migrate.php` | Apply DB migrations manually (schema update without `install.php`). |
| `bin/scan.php` | Run a library scan from the CLI. |
| `bin/worker.php` | Background job-queue worker (scanning, etc.). |

Run: `php bin/migrate.php` (from the project root, where `config/database.php` lives).

## 📡 MPD setup (optional)

1. Install MPD on the target device:
   ```bash
   sudo apt install mpd mpc
   sudo systemctl enable --now mpd
   ```
2. In `/etc/mpd.conf` set `music_directory`, `bind_to_address`, `port`, `password`.
3. In the admin panel add a source with `type=remote`; set `path` = MPD's `music_directory`, `mpd_host`, `mpd_port`, `mpd_password`.
4. Test the connection with the **ping** button.

> ⚠️ `source.path` in the player MUST match `music_directory` in `mpd.conf`, otherwise tracks won't be found.

> 🔧 **If MPD ping fails with "Cannot connect … Permission denied (errno 13)"** — that's SELinux. On RHEL/AlmaLinux (enforcing by default) php-fpm cannot open outbound TCP connections:
> ```bash
> sudo setsebool -P httpd_can_network_connect 1
> sudo systemctl restart php-fpm
> ```
>
> **If errno 111 (Connection refused)** — MPD isn't listening on the given address. In systemd mode MPD often listens only on `127.0.0.1` or a Unix socket:
> - set `mpd_host = 127.0.0.1` in the source (php-fpm on the same host as MPD);
> - or in `/etc/mpd.conf` set `bind_to_address "0.0.0.0"` and `port "6600"`, then `sudo systemctl restart mpd`.
>
> **The `sockets` PHP extension is required** — without it the MPD client won't work: `sudo dnf install php-sockets` (RHEL/Alma) / `sudo apt install php-sockets` (Debian/Ubuntu), then restart php-fpm. Check: `php -m | grep sockets`.

## 🔌 API

| Endpoint | Method | Purpose |
|---|---|---|
| `/api/tracks.php` | GET | List / search tracks |
| `/api/tracks.php` | POST | Bulk actions (favorite, add_to_playlist, increment_play) |
| `/api/playlists.php` | GET / POST / PATCH / DELETE | Playlist CRUD |
| `/api/cover.php?id=N` | GET | Protected cover delivery (ETag, Cache-Control) |
| `/api/stream.php?id=N` | GET | Audio streaming with HTTP Range |
| `/api/scanner.php` | GET / POST | Scan status / trigger |
| `/api/remote.php?action=...` | GET / POST | MPD API (see list below) |
| `/api/sources.php` | GET / POST / DELETE | Source CRUD (admin) |
| `/api/settings.php` | GET / POST | Settings |
| `/api/users.php` | GET / POST / PATCH | User management (admin) |

### MPD actions

`ping` · `status` · `play` · `play_queue` · `pause` · `stop` · `next` · `prev` · `seek` · `volume` · `repeat` · `random` · `queue` · `queue_add` · `queue_clear` · `queue_shuffle` · `load_library` · `update`

## 🗂️ Project structure

```
music-player/
├── api/              # API endpoints (tracks, playlists, cover, stream, scanner, remote, settings, sources, users)
├── assets/
│   ├── css/          # style.css, mobile.css, admin.css
│   ├── img/          # icons, SVG
│   └── js/           # player.js, remote.js, admin.js, playlists.js, mobile.js + vendor/three.*.js
├── bin/              # CLI: migrate.php, scan.php, worker.php
├── config/           # database.php (real, gitignored) + database.example.php
├── data/             # logs, install.lock, internal data
├── includes/         # bootstrap, auth, db, crypto, csrf, mpd, functions, logger, scanner_lib, lyrics_sources, migrations
├── migrations/       # DB migrations (001–007), read by Migrator
├── sql/schema.sql    # baseline schema (loaded by migration 001)
├── uploads/covers/   # cover-art cache (regenerated by scanner)
├── admin.php         # admin panel
├── index.php         # main player UI
├── install.php       # one-shot installer
├── login.php         # login
├── logout.php        # logout
├── playlists_manager.php
├── .htaccess         # Apache: dir protection, CSP, static caching
├── CHANGELOG.md
├── LICENSE           # MIT (EN + RU)
└── README.md
```

## ⚙️ Web server

### Apache
Enable `mod_rewrite`, `mod_headers`, `mod_expires`. The bundled `.htaccess` blocks direct access to `config/`, `data/`, `includes/`, `sql/` and `uploads/` (except `covers/`), sets CSP and security headers, and caches static assets.

### Nginx
```nginx
location ~ ^/(config|data|includes|sql)/ {
    deny all;
    return 403;
}
location / { try_files $uri $uri/ /index.php?$query_string; }
location ~ \.php$ {
    fastcgi_pass unix:/run/php/php8.1-fpm.sock;   # adjust PHP version
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
}
```

## ⌨️ Hotkeys

| Key | Action |
|---|---|
| `Space` | Pause / play |
| `←` / `→` | Previous / next |
| `↑` / `↓` | Volume |
| `M` | Mute toggle |
| `S` | Shuffle |
| `R` | Repeat |
| `/` | Focus search |
| `?` | Help |

## 🛡️ Security checklist

- ✅ HTTPS, a strong admin password, password change on first login.
- ✅ Delete `install.php` after installation (`data/install.lock` blocks re-runs).
- ✅ Block `config/`, `data/`, `includes/`, `sql/`, `uploads/` (except cover cache via `api/cover.php`).
- ✅ `640` on `config/database.php`; `data/` and `uploads/` directories at `750`.
- ✅ Don't open CORS to `*` in production.
- ✅ Don't expose the MPD port `6600` to the internet — use a VPN/SSH tunnel.
- ✅ MPD passwords are never returned by the API and never logged (stored encrypted with AES-256-GCM).

## 📜 License

MIT. See [LICENSE](LICENSE) (English text + Russian translation).
FFmpeg and MPD are external tools/services and are not bundled with this project.
