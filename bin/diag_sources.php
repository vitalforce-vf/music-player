#!/usr/bin/env php
<?php
/**
 * CLI-диагностика источников — проверка путей на сервере. v7.97.1.
 *
 * Запуск на сервере:  php bin/diag_sources.php
 *
 * Показывает: OS/PHP, все источники из БД; для каждого local-источника — существует
 * ли каталог и сколько в нём аудио-файлов; проверяет /opt/VF-1; выводит cifs/smb-
 * монтирования из /proc/mounts (чтобы сопоставить Windows-UNC-пути с Linux-точками
 * монтирования). Помогает понять, почему сканер пишет «0 файлов / is not a directory».
 *
 * Контекст: сканер работает на Linux (/usr/bin/php). Windows-пути вида D:\MP3 или
 * \\host\share Linux не понимает (is_dir → false → skip → 0 файлов).
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';   // is_supported_audio()

echo "=== Music Player — диагностика источников ===\n";
echo "PHP: " . PHP_BINARY . " | OS: " . PHP_OS . " | SAPI: " . PHP_SAPI . "\n\n";

try {
    $db = Database::conn();
} catch (Throwable $e) {
    fwrite(STDERR, "DB connection failed: " . $e->getMessage() . "\n");
    exit(3);
}

$sources = $db->query("SELECT `id`,`name`,`type`,`path`,`is_active` FROM `sources` ORDER BY `id`")->fetchAll();

if (!$sources) {
    echo "В БД нет ни одного источника. Добавьте через админку (путь, напр. /opt/VF-1).\n";
    exit(0);
}

echo str_pad('ID', 4) . str_pad('Акт', 5) . str_pad('Тип', 8) . str_pad('Путь', 46) . "Состояние\n";
echo str_repeat('-', 112) . "\n";

$bad = 0;
foreach ($sources as $s) {
    $id     = (int)$s['id'];
    $active = $s['is_active'] ? 'да' : 'нет';
    $type   = $s['type'];
    $path   = $s['path'];
    echo str_pad((string)$id, 4) . str_pad($active, 5) . str_pad($type, 8) . str_pad($path, 46);

    if ($type !== 'local') {
        echo "— (remote/MPD: локально путь не проверяется)\n";
        continue;
    }
    if (!@is_dir($path)) {
        echo "✗ НЕТ каталога\n";
        $bad++;
        continue;
    }
    // Считаем аудио-файлы (с лимитом — чтобы не висеть на огромных деревьях).
    $count = 0;
    try {
        $ite = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($ite as $f) {
            if ($f->isFile() && is_supported_audio($f->getFilename())) {
                $count++;
            }
            if ($count >= 100000) {
                break;
            }
        }
    } catch (Throwable $e) {
        echo "✗ ошибка обхода: " . substr($e->getMessage(), 0, 60) . "\n";
        $bad++;
        continue;
    }
    echo "✓ каталог есть, аудио: " . $count . "\n";
}

echo str_repeat('-', 112) . "\n";

// -------- Рекомендации --------
echo "\n=== Рекомендации ===\n";
if ($bad > 0) {
    echo "⚠ Несуществующих local-путей: $bad\n";
    echo "Сканер на Linux не понимает Windows-пути (D:\\..., \\\\host\\share). Варианты:\n";
    echo "  1) Музыка уже на сервере — укажите Linux-путь в админке (напр. /opt/VF-1).\n";
    echo "  2) Музыка на Windows-машине (UNC \\\\host\\share) — примонтируйте SMB на Linux:\n";
    echo "       sudo mount -t cifs //host/share /mnt/share \\\n";
    echo "         -o username=USER,password=PASS,uid=www-data,gid=www-data,iocharset=utf8\n";
    echo "     затем укажите путь /mnt/share/... (добавьте в /etc/fstab для постоянства).\n";
    echo "  3) Удалите ошибочные источники в админке (кнопка 🗑) — они только мешают.\n";
} else {
    echo "✓ Все local-пути существуют. Если сканер всё равно даёт 0 файлов — проверьте\n";
    echo "  формат файлов (mp3/flac/wav/ogg/opus/m4a/aac/wma/ape) и права чтения каталога.\n";
}

// /opt/VF-1 (исторический рабочий путь)?
echo "\n/opt/VF-1 существует? " . (is_dir('/opt/VF-1') ? 'ДА ✓' : 'нет') . "\n";

// -------- CIFS/SMB-монтирования --------
echo "\n=== CIFS/SMB-монтирования (из /proc/mounts) ===\n";
$mounts = @file('/proc/mounts', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
$cifs = $mounts ? array_filter($mounts, function ($l) {
    return stripos($l, 'cifs') !== false
        || stripos($l, 'smbfs') !== false
        || stripos($l, '192.168.') !== false;
}) : [];
if (!$cifs) {
    echo "(нет cifs/smb-монтирований — Windows-сетевые ресурсы НЕ примонтированы на Linux)\n";
} else {
    foreach ($cifs as $m) {
        echo "  $m\n";
    }
}

exit(0);
