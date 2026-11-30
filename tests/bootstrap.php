<?php
/**
 * Test bootstrap (P2-3).
 *
 * Загружает тестируемые include-файлы и поднимает синтетический конфиг, чтобы
 * crypto-тесты могли найти реальный mpd_key, не трогая реальный
 * config/database.php.
 */

declare(strict_types=1);

// Подавляем побочные эффекты auth/session на стороне bootstrap: определяем
// путь к конфигу до того, как любой include его подтянет. Указываем crypto-
// хелперу на временный конфиг с известным ключом, чтобы round-trip
// mpd_encrypt/mpd_decrypt работал.
$tmpCfg = sys_get_temp_dir() . '/mp_test_config_' . posix_getpid() . '.php';
file_put_contents($tmpCfg, '<?php return ' . var_export([
    'host'     => 'localhost',
    'dbname'   => 'music_player_test',
    'username' => 'test',
    'password' => 'test',
    'charset'  => 'utf8mb4',
    'mpd_key'  => getenv('MPM_TEST_MPD_KEY') ?: '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef',
], true) . ';');

// Crypto-хелпер резолвит свой ключ из config/database.php относительно
// includes/. Чтобы перехватить его без модификации SUT, мы симлинкаем тестовый
// конфиг на место. Это влияет только на тестовый прогон — реальный файл никогда
// не трогается (его в репозитории всё равно нет после P0-5).
$configDir = __DIR__ . '/../config';
$realConfigPath = $configDir . '/database.php';
$createdSymlink = false;
if (!is_file($realConfigPath)) {
    @symlink($tmpCfg, $realConfigPath);
    $createdSymlink = true;
}
register_shutdown_function(function () use ($realConfigPath, $tmpCfg, $createdSymlink): void {
    if ($createdSymlink && is_link($realConfigPath)) {
        @unlink($realConfigPath);
    }
    if (is_file($tmpCfg)) @unlink($tmpCfg);
});

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/crypto.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/mpd.php';

// Stub a no-op Logger so auth.php can be loaded without a DB.
if (!class_exists('Logger', false)) {
    require_once __DIR__ . '/../includes/logger.php';
}
