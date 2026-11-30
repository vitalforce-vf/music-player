<?php
/**
 * Settings API.
 *
 * GET  — return all settings (admin: all; user: subset)
 * POST — update settings (admin only)
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';

Auth::requireLogin();
$user = Auth::user();
$db = Database::conn();

$publicKeys = ['page_size','default_view','default_theme','default_visualizer',
               'crossfade','crossfade_duration','shuffle_mode','auto_shuffle'];

/**
 * P1-fix: валидация значений настроек перед записью в БД.
 * Возвращает каноничное значение или null, если невалидно.
 * Защита от невалидных enum/диапазонов и от library_path в чувствительные директории.
 */
function validate_setting_value(string $key, string $value): ?string {
    switch ($key) {
        case 'page_size':
            $n = (int)$value;
            return ($n >= 1 && $n <= 500) ? (string)$n : null;
        case 'volume':
            $n = (int)$value;
            return ($n >= 0 && $n <= 100) ? (string)$n : null;
        case 'crossfade_duration':
            $f = (float)$value;
            return ($f >= 0 && $f <= 12) ? (string)$f : null;
        case 'default_theme':
            return in_array($value, ['dark','light','orange'], true) ? $value : null;
        case 'crossfade':
        case 'auto_shuffle':
            return in_array($value, ['0','1'], true) ? $value : null;
        case 'default_view':
        case 'default_visualizer':
        case 'shuffle_mode':
        case 'repeat_mode':
            // enum-значения — только alnum/_/- (без спецсимволов, защита от injection).
            return preg_match('/^[a-z0-9_-]{1,40}$/i', $value) ? $value : null;
        case 'library_path':
            // путь: должен быть существующей директорией; отсечь чувствительные.
            $real = realpath($value);
            if ($real === false || !is_dir($real)) return null;
            $sensitive = ['/etc','/root','/proc','/sys','/dev','/var/log','/boot'];
            foreach ($sensitive as $s) {
                if ($real === $s || str_starts_with($real, $s . '/')) return null;
            }
            return $real;
        default:
            return null;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (Auth::isAdmin()) {
        $rows = $db->query("SELECT `key`,`value` FROM `settings`")->fetchAll(PDO::FETCH_KEY_PAIR);
    } else {
        $inSql = implode(',', array_fill(0, count($publicKeys), '?'));
        $stmt = $db->prepare("SELECT `key`,`value` FROM `settings` WHERE `key` IN ($inSql)");
        $stmt->execute($publicKeys);
        $rows = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    json_response(['success' => true, 'data' => $rows]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::isAdmin()) json_error('Admin only', 403);
    if (!Csrf::verify()) json_error('CSRF', 419);

    $allowed = ['page_size','default_view','default_theme','default_visualizer',
                'crossfade','crossfade_duration','shuffle_mode','auto_shuffle',
                'repeat_mode','volume','library_path'];

    $saved = 0;
    foreach ($allowed as $k) {
        if (array_key_exists($k, $_POST)) {
            $raw = (string)$_POST[$k];
            $valid = validate_setting_value($k, $raw);
            if ($valid === null) {
                json_error("Невалидное значение для «$k»", 400);
            }
            setting_set($db, $k, $valid);
            $saved++;
        }
    }
    json_response(['success' => true, 'saved' => $saved]);
}

json_error('Method not allowed', 405);
