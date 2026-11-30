<?php
/**
 * Шаблон конфигурации БД.
 *
 * Скопируйте этот файл в `database.php` и заполните реальными учётными данными:
 *   cp config/database.example.php config/database.php
 *
 * НИКОГДА не коммитьте `database.php` в VCS — он в .gitignore.
 * Установщик (install.php) откажется работать, пока этот файл не появится.
 *
 * `mpd_key` — 32-байтовый (256-битный) ключ AES-256-GCM, hex-кодированный
 * (64 hex-символа). Используется для шифрования паролей MPD в таблице
 * `sources`. Сгенерировать так:
 *   php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'
 *   # или: openssl rand -hex 32
 *
 * ХРАНИТЕ ЭТОТ КЛЮЧ В СЕКРЕТЕ. При утечке — сгенерируйте новый и пересохраните
 * каждый MPD-источник через админку (источники перешифруются при сохранении).
 */

return [
    'host'     => 'localhost',
    'dbname'   => 'music_player',
    'username' => 'music_user',
    'password' => 'STRONG_PASSWORD_HERE',
    'charset'  => 'utf8mb4',

    // 32-байтовый ключ AES-256-GCM, hex-кодированный (64 hex-символа). См. выше.
    'mpd_key'  => 'CHANGE_ME_TO_64_HEX_CHARS_FROM_openssl_rand_hex_32',
];
