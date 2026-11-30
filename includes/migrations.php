<?php
/**
 * Миграции БД (P1-1).
 *
 * Единый источник истины для эволюции схемы. Каждая миграция — PHP-файл в
 * `migrations/NNN_name.php`, возвращающий массив:
 *
 *   [
 *     'description' => 'что делает эта миграция',
 *     'up'   => ['SQL stmt 1', 'SQL stmt 2', ...]  // ИЛИ callable(PDO): array
 *     'down' => ['SQL stmt ...']                    // опционально, для отката
 *   ]
 *
 * Раннер записывает применённые версии в `schema_versions(version, applied_at)`.
 * P2-fix: миграции НЕ обёрнуты в транзакцию — MySQL/MariaDB авто-коммитит каждый
 * DDL-оператор (implicit commit), поэтому транзакция не откатит DDL. Каждый
 * оператор выполняется best-effort: ошибки "already exists"/"Duplicate"/"Can't DROP"
 * классифицируются isBenignDdlError() (по SQLSTATE/errorInfo + string-fallback) и
 * пропускаются; жёсткие ошибки стопят дальнейшие миграции. Версия записывается в
 * schema_versions только если все операторы успешны/benign.
 *
 * Использование:
 *   php bin/migrate.php                # применить pending
 *   php bin/migrate.php --status       # список применённых / pending
 *
 * Или из PHP:
 *   $result = Migrator::migrate(Database::conn());
 *   // ['applied' => [2,3,4], 'skipped' => 0, 'errors' => [...]]
 */

declare(strict_types=1);

require_once __DIR__ . '/logger.php';

final class Migrator
{
    public const MIGRATIONS_DIR = __DIR__ . '/../migrations';

    /** Применить все pending-миграции. Возвращает сводку результата. */
    public static function migrate(PDO $db): array
    {
        self::ensureVersionsTable($db);

        $applied = self::appliedVersions($db);
        $all = self::discoverMigrations();

        $newlyApplied = [];
        $errors = [];

        foreach ($all as $version => $file) {
            if (in_array($version, $applied, true)) continue;

            $mig = require $file;
            if (!is_array($mig)) {
                $errors[] = "Миграция $file: должна возвращать массив";
                continue;
            }

            Logger::info('migrate', "применяю v$version", ['file' => basename($file)]);

            try {
                $up = $mig['up'] ?? [];
                if (is_callable($up)) {
                    $logLines = $up($db);
                    if (is_array($logLines)) {
                        foreach ($logLines as $line) {
                            Logger::info('migrate', "v$version: $line");
                        }
                    }
                } elseif (is_array($up)) {
                    foreach ($up as $stmt) {
                        try {
                            $db->exec($stmt);
                        } catch (Throwable $e) {
                            // Многие DDL-операторы не идемпотентны при повторе
                            // (ADD COLUMN, MODIFY). Собираем ошибку и продолжаем
                            // — миграция всё равно помечается применённой, если
                            // ВСЕ операторы либо успешны, либо упали с
                            // "already exists" / "Duplicate key".
                            $msg = $e->getMessage();
                            if (self::isBenignDdlError($e)) {
                                Logger::debug('migrate', "v$version benign: $msg");
                            } else {
                                throw $e;
                            }
                        }
                    }
                }
                // Записать версию.
                $db->prepare(
                    "INSERT INTO `schema_versions` (`version`,`applied_at`) VALUES (?, NOW())"
                )->execute([$version]);
                $newlyApplied[] = $version;
                Logger::info('migrate', "применена v$version");
            } catch (Throwable $e) {
                $errors[] = "Миграция v$version (" . basename($file) . "): " . $e->getMessage();
                Logger::error('migrate', "v$version FAILED: " . $e->getMessage());
                // Стоп на первом жёстком провале — не скипать вперёд, т.к.
                // последующие миграции могут зависеть от этой.
                break;
            }
        }

        return [
            'applied' => $newlyApplied,
            'skipped' => count($all) - count($newlyApplied),
            'errors'  => $errors,
            'total'   => count($all),
        ];
    }

    /** Список применённых версий по порядку. */
    public static function appliedVersions(PDO $db): array
    {
        try {
            $rows = $db->query("SELECT `version` FROM `schema_versions` ORDER BY `version` ASC")->fetchAll(PDO::FETCH_COLUMN);
            return array_map('intval', $rows);
        } catch (Throwable $e) {
            return [];
        }
    }

    /** Найти файлы миграций, ключ — номер версии. */
    public static function discoverMigrations(): array
    {
        $out = [];
        if (!is_dir(self::MIGRATIONS_DIR)) return $out;
        foreach (glob(self::MIGRATIONS_DIR . '/*.php') ?: [] as $f) {
            $name = basename($f, '.php');
            if (preg_match('/^(\d+)_(.+)$/', $name, $m)) {
                $out[(int)$m[1]] = $f;
            }
        }
        ksort($out, SORT_NUMERIC);
        return $out;
    }

    /** Pending = обнаруженные − применённые. */
    public static function pending(PDO $db): array
    {
        $applied = self::appliedVersions($db);
        $all = self::discoverMigrations();
        $pending = [];
        foreach ($all as $v => $f) {
            if (!in_array($v, $applied, true)) $pending[$v] = $f;
        }
        return $pending;
    }

    private static function ensureVersionsTable(PDO $db): void
    {
        $db->exec("CREATE TABLE IF NOT EXISTS `schema_versions` (
            `version`     INT UNSIGNED NOT NULL,
            `applied_at`  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`version`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    /**
     * Некоторые DDL-ошибки безопасно игнорировать при повторном запуске:
     *   - "Duplicate column name" (ADD COLUMN уже существует)
     *   - "Duplicate key name" (CREATE INDEX уже существует)
     *   - "Can't DROP" / "check that column/key exists" (DROP уже выполнен)
     */
    private static function isBenignDdlError(Throwable $e): bool
    {
        // P2-fix: приоритет — SQLSTATE/driver-code (надёжнее string-matching на
        // non-English серверах). MySQL codes: 1050 table-exists, 1054 unknown-column,
        // 1060 dup-column, 1061 dup-key-name, 1068 dup-entry, 1091 can't-drop.
        if ($e instanceof \PDOException && isset($e->errorInfo[1])) {
            $code = (int)$e->errorInfo[1];
            if (in_array($code, [1050, 1054, 1060, 1061, 1068, 1091, 1071], true)) {
                return true;
            }
            $sqlstate = $e->errorInfo[0] ?? '';
            if (in_array($sqlstate, ['42S01', '42S02', '42S21', '42S22'], true)) {
                return true;
            }
        }
        // Fallback: string-matching (для не-PDOException или серверов без errorInfo).
        $msg = $e->getMessage();
        $patterns = [
            'Duplicate column',
            'Duplicate key name',
            "Can't DROP",
            'check that',
            'already exists',
            'Unknown column',
        ];
        foreach ($patterns as $p) {
            if (stripos($msg, $p) !== false) return true;
        }
        return false;
    }
}
