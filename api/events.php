<?php
/**
 * api/events.php — заготовка SSE-эндпоинта (P3-1).
 *
 * Стримит изменения состояния MPD в браузер через Server-Sent Events.
 * Сама долгоживущая подписка на MPD idle живёт в bin/mpd_idle_worker.php
 * (systemd-unit), который пишет снимки в data/mpd_state.db. Этот эндпоинт
 * читает этот буфер и эмитит SSE-события при изменении.
 *
 * Статус: ЗАГОТОВКА — воркер + SQLite-буфер ещё не подключены. Фронтенд
 * продолжает использовать Remote.pollStatus() (setInterval), пока воркер
 * не развёрнут; см. docs/P3-ROADMAP.md.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';

Auth::requireLogin();

// SSE-заголовки: отключаем буферизацию, ставим event-stream content type.
header('Content-Type: text/event-stream; charset=utf-8');
header('Cache-Control: no-cache, no-transform');
header('X-Accel-Buffering: no'); // nginx: отключить буферизацию прокси
header('Connection: keep-alive');

// Abort on client disconnect.
ignore_user_abort(false);
set_time_limit(0);
while (ob_get_level() > 0) ob_end_flush();

$stateDb = __DIR__ . '/../data/mpd_state.db';
$lastHash = '';

function send_sse(string $event, $data): void
{
    echo "event: {$event}\n";
    echo "data: " . json_encode($data, JSON_UNESCAPED_UNICODE) . "\n\n";
    @flush();
}

// Initial hello so the client knows the stream is alive.
send_sse('hello', ['ts' => time()]);

$pingEvery = 15;
$lastPing  = time();
$maxRun    = 60 * 5; // 5 min per connection — client reconnects (EventSource auto)

$statePdo = null;  // P2-fix: переиспользуем SQLite PDO across SSE-итераций
$started = time();
while (true) {
    if (connection_aborted()) break;
    if (time() - $started > $maxRun) break;

    // Read the latest snapshot from the worker's buffer if it exists.
    // P2-fix: переиспользуем PDO across iterations (раньше new PDO каждую секунду —
    // churn файловых дескрипторов). Лениво создаём при первом появлении stateDb;
    // при ошибке (файл пересоздан воркером) — пересоздаём на следующем тике.
    $snapshot = null;
    if (is_file($stateDb)) {
        if ($statePdo === null) {
            try { $statePdo = new PDO('sqlite:' . $stateDb); } catch (Throwable $e) {}
        }
        if ($statePdo) {
            try {
                $row = $statePdo->query("SELECT data, updated_at FROM state WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
                if ($row) {
                    $hash = md5($row['data']);
                    if ($hash !== $lastHash) {
                        $lastHash = $hash;
                        send_sse('state', json_decode($row['data'], true));
                    }
                }
            } catch (Throwable $e) {
                // Buffer not ready / file replaced — reconnect next tick.
                $statePdo = null;
            }
        }
    }

    // Keepalive ping.
    if (time() - $lastPing >= $pingEvery) {
        echo ": ping " . time() . "\n\n";
        @flush();
        $lastPing = time();
    }

    // 1-second tick — the worker writes at most every MPD idle event (~1-5s).
    sleep(1);
}

send_sse('bye', ['reason' => 'max_run_reached']);
