#!/usr/bin/env php
<?php
/**
 * bin/migrate.php — раннер миграций БД (P1-1).
 *
 * Использование:
 *   php bin/migrate.php             # применить pending-миграции
 *   php bin/migrate.php --status    # список применённых + pending
 *
 * Выход: 0 при успехе, 1 при ошибке.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/logger.php';
require_once __DIR__ . '/../includes/migrations.php';

try {
    $db = Database::conn();
} catch (Throwable $e) {
    fwrite(STDERR, "DB connection failed: " . $e->getMessage() . "\n");
    exit(1);
}

$mode = $argv[1] ?? '';

if ($mode === '--status') {
    $applied = Migrator::appliedVersions($db);
    $pending = Migrator::pending($db);
    fwrite(STDOUT, "Applied migrations (" . count($applied) . "):\n");
    foreach ($applied as $v) fwrite(STDOUT, "  v$v\n");
    fwrite(STDOUT, "Pending migrations (" . count($pending) . "):\n");
    foreach ($pending as $v => $f) fwrite(STDOUT, "  v$v — " . basename($f) . "\n");
    exit(0);
}

fwrite(STDOUT, "Running pending migrations...\n");
$result = Migrator::migrate($db);

if ($result['errors']) {
    fwrite(STDERR, "Errors:\n");
    foreach ($result['errors'] as $e) fwrite(STDERR, "  - $e\n");
    exit(1);
}

fwrite(STDOUT, sprintf(
    "Done. Applied: %d, skipped: %d, total: %d.\n",
    count($result['applied']),
    $result['skipped'],
    $result['total']
));
if ($result['applied']) {
    fwrite(STDOUT, "Newly applied: v" . implode(', v', $result['applied']) . "\n");
}
exit(0);
