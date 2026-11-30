<?php

declare(strict_types=1);
/**
 * Миграция 001 — Начальная схема (baseline).
 *
 * Применяет sql/schema.sql. Идемпотентна: каждый CREATE TABLE использует IF
 * NOT EXISTS, каждый INSERT — ON DUPLICATE KEY UPDATE. Безопасно перезапускать
 * на существующих инсталляциях (просто no-op).
 *
 * Эта миграция заменяет ad-hoc загрузчик schema.sql, который раньше жил в
 * install.php, давая единый источник истины для baseline-схемы.
 */
return [
    'description' => 'Начальная схема из sql/schema.sql (идемпотентна)',
    'up' => function (PDO $db): array {
        $sqlFile = __DIR__ . '/../sql/schema.sql';
        $sql = file_get_contents($sqlFile);
        if ($sql === false) {
            throw new RuntimeException("Cannot read $sqlFile");
        }
        // Strip line and block comments.
        $sql = preg_replace('/--[^\n]*/', '', $sql);
        $sql = preg_replace('/\/\*.*?\*\//s', '', $sql);
        $statements = array_filter(array_map('trim', explode(';', $sql)));

        $log = [];
        foreach ($statements as $stmt) {
            if ($stmt === '') continue;
            try {
                $db->exec($stmt);
            } catch (Throwable $e) {
                // Collect non-fatal errors — CREATE TABLE IF NOT EXISTS should
                // not raise, but we record anything unexpected for visibility.
                $log[] = 'warn: ' . substr($stmt, 0, 60) . ' → ' . substr($e->getMessage(), 0, 120);
            }
        }
        $log[] = 'baseline applied (' . count($statements) . ' statements)';
        return $log;
    },
];
