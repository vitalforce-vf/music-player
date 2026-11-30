<?php
/**
 * Minimal MPD protocol client (TCP).
 * Implements the subset of commands required by the project.
 *
 * Spec reference: https://mpd.readthedocs.io/en/latest/protocol.html
 */

declare(strict_types=1);

// P2-fix: мёртвые polyfill'ы str_starts_with/str_ends_with удалены —
// PHP 8.0+ (объявлен в composer.json, проверяется install.php:57) имеет их нативно.

/**
 * Экранировать строку для использования как quoted-аргумент MPD-протокола (P1-5).
 *
 * Протокол MPD заключает строковые аргументы в двойные кавычки и распознаёт
 * внутри них только две escape-последовательности: `\"` для литеральной
 * двойной кавычки и `\\` для литерального обратного слеша. Всё остальное
 * (одинарные кавычки, NUL, переводы строк и т.д.) проходит как есть.
 * Использование PHP-функции addslashes() некорректно — она также экранирует
 * одинарные кавычки и NUL, создавая последовательности, которые MPD не
 * понимает, и открывая дверь для инъекции через имена файлов с обратными
 * слешами или двойными кавычками.
 *
 * Спецификация: https://mpd.readthedocs.io/en/latest/protocol.html#escaping
 */
if (!function_exists('mpd_escape')) {
    function mpd_escape(string $value): string
    {
        // Порядок важен: сначала backslash, иначе backslash, добавленный для
        // экранирования двойной кавычки, сам переэкранируется.
        return str_replace(['\\', '"'], ['\\\\', '\\"'], $value);
    }
}

/** Заключить MPD-строку-аргумент в кавычки: `"escaped-value"`. */
if (!function_exists('mpd_quote')) {
    function mpd_quote(string $value): string
    {
        return '"' . mpd_escape($value) . '"';
    }
}

final class MpdClient
{
    /**
     * Пул постоянных сокетов (P2-4).
     *
     * Ключуется по "host:port". PHP-FPM-воркеры сохраняют static-свойства
     * между запросами в рамках worker-цикла, поэтому сокет, сохранённый
     * здесь, переиспользуется следующим запросом к тому же MPD-источнику —
     * что устраняет 30–60 TCP-handshake в минуту на poll-нагрузке.
     *
     * Формат записи: ['socket'=>, 'version'=>, 'last_activity'=>float, 'password'=>?string]
     */
    private static array $pool = [];

    /** Секунд простоя, после которых pooled-сокет пробуется `ping`-ом
     *  перед переиспользованием. MPD закрывает idle-соединения после
     *  `connection_timeout` (по умолчанию 60с); мы пробуем на 5с, чтобы
     *  обнаружить мёртвые сокеты рано, не добавляя ping на каждый poll. */
    private const IDLE_PING_THRESHOLD = 5.0;

    private $socket = null; // \Socket|null (PHP 8) или resource|null (PHP 7.4)
    private string $version = '';
    private ?string $poolKey = null;

    /** Последняя ошибка подключения (человекочитаемая, с errno/причиной). */
    private string $lastError = '';

    public function __construct(
        private string $host,
        private int $port = 6600,
        private ?string $password = null,
        private float $timeout = 5.0
    ) {}

    public function connect(): bool
    {
        if ($this->socket !== null) return true;

        $key = $this->host . ':' . $this->port;
        $now = microtime(true);

        // Пытаемся переиспользовать pooled-сокет.
        if (isset(self::$pool[$key])) {
            $entry = self::$pool[$key];
            $idle  = $now - $entry['last_activity'];

            if ($idle > self::IDLE_PING_THRESHOLD) {
                // Пробуем ping — если неудача, сокет устарел.
                $this->socket = $entry['socket'];
                $this->send('ping');
                $r = $this->readResponse();
                if (!$r['ok']) {
                    $this->invalidatePool($key);
                    $this->socket = null;
                } else {
                    $this->version = $entry['version'];
                    // Re-auth, если запрошен другой пароль.
                    if ($this->password !== null && $this->password !== '' &&
                        $this->password !== $entry['password']) {
                        if (!$this->reauth()) {
                            $this->invalidatePool($key);
                            $this->socket = null;
                        }
                    }
                    if ($this->socket !== null) {
                        self::$pool[$key]['last_activity'] = microtime(true);
                        $this->poolKey = $key;
                        return true;
                    }
                }
            } else {
                // Недавно активен — переиспользуем без пробы.
                $this->socket  = $entry['socket'];
                $this->version = $entry['version'];
                self::$pool[$key]['last_activity'] = microtime(true);
                $this->poolKey = $key;
                // Re-auth, если пароль изменился.
                if ($this->password !== null && $this->password !== '' &&
                    $this->password !== $entry['password']) {
                    if (!$this->reauth()) {
                        $this->invalidatePool($key);
                        $this->socket = null;
                    }
                }
                return $this->socket !== null;
            }
        }

        // Свежее подключение.
        // Расширение sockets может быть не установлено — проверяем явно:
        // иначе @socket_create вызвал бы fatal Error «Call to undefined function»,
        // который @ не подавляет в PHP 8, и запрос упал бы с 500 без пояснений.
        if (!function_exists('socket_create')) {
            $this->lastError = 'PHP-расширение "sockets" не загружено — установите '
                . 'php-sockets (Debian/Ubuntu) или php8.x-sockets (RHEL/Alma) '
                . 'и перезапустите php-fpm; без него MPD-клиент не работает';
            return false;
        }

        $sock = @socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        if ($sock === false) {
            $err = socket_last_error();
            $this->lastError = 'socket_create failed: ' . socket_strerror($err) . ' (errno ' . $err . ')';
            return false;
        }

        socket_set_option($sock, SOL_SOCKET, SO_RCVTIMEO, ['sec' => (int)$this->timeout, 'usec' => 0]);
        socket_set_option($sock, SOL_SOCKET, SO_SNDTIMEO, ['sec' => (int)$this->timeout, 'usec' => 0]);

        if (!@socket_connect($sock, $this->host, $this->port)) {
            $err = socket_last_error($sock);
            // 13 = EACCES (Permission denied) — почти всегда SELinux
            // httpd_can_network_connect=off на RHEL/Alma; 111 = ECONNREFUSED —
            // MPD не слушает этот адрес (bind_to_address); 113 = No route to host.
            $hint = $err === 13
                ? ' — похоже на SELinux: sudo setsebool -P httpd_can_network_connect 1'
                : ($err === 111
                    ? ' — MPD не слушает этот адрес: проверьте bind_to_address в mpd.conf (или укажите mpd_host=127.0.0.1)'
                    : '');
            $this->lastError = 'socket_connect failed: ' . socket_strerror($err)
                . ' (errno ' . $err . ')' . $hint;
            @socket_close($sock);
            return false;
        }

        $hello = $this->readLine($sock);
        if ($hello === null || !str_starts_with($hello, 'OK MPD ')) {
            $this->lastError = 'host:port ответил не MPD-приветствием (получено: "'
                . substr((string)$hello, 0, 60) . '") — возможно это не MPD-порт';
            @socket_close($sock);
            return false;
        }
        $this->version = trim(substr($hello, 7));
        $this->socket  = $sock;
        $this->poolKey = $key;

        if ($this->password !== null && $this->password !== '') {
            if (!$this->reauth()) {
                $this->invalidatePool($key);
                $this->socket = null;
                return false;
            }
        }

        // Сохраняем в пул для переиспользования следующим запросом в этом воркере.
        self::$pool[$key] = [
            'socket'        => $sock,
            'version'       => $this->version,
            'last_activity' => microtime(true),
            'password'      => $this->password,
        ];
        return true;
    }

    /** Ре-аутентификация на существующем сокете с $this->password. */
    private function reauth(): bool
    {
        if ($this->password === null || $this->password === '') return true;
        $this->send('password "' . mpd_escape($this->password) . '"');
        $resp = $this->readResponse();
        if (!$resp['ok']) {
            // MPD отклонил пароль. Частая причина: в источнике сохранён пароль,
            // а у MPD пароля нет (тогда ЛЮБАЯ команда password отклоняется), либо
            // пароль не совпадает с директивой password в mpd.conf. Раньше этот
            // return false не записывал lastError — поэтому 502 шёл с пустой
            // причиной и пользователь не понимал, в чём дело.
            $this->lastError = 'MPD отклонил пароль (команда password)'
                . (!empty($resp['error']) ? ': ' . $resp['error'] : '')
                . ' — в источнике сохранён пароль, но MPD либо без пароля, либо пароль'
                . ' не совпадает. Очистите поле «MPD password» в источнике (если у MPD'
                . ' нет пароля) или приведите его в соответствие с директивой password в mpd.conf';
            return false;
        }
        if ($this->poolKey !== null && isset(self::$pool[$this->poolKey])) {
            self::$pool[$this->poolKey]['password'] = $this->password;
        }
        return true;
    }

    /** Удалить запись из пула и закрыть её сокет. */
    private function invalidatePool(string $key): void
    {
        if (isset(self::$pool[$key])) {
            @socket_close(self::$pool[$key]['socket']);
            unset(self::$pool[$key]);
        }
        if ($this->poolKey === $key) {
            $this->socket  = null;
            $this->poolKey = null;
        }
    }

    /**
     * Вернуть сокет в пул (P2-4). НЕ закрывает его — следующий запрос в этом
     * же воркере переиспользует его. Используйте close() для принудительного
     * закрытия.
     */
    public function disconnect(): void
    {
        if ($this->socket === null) return;
        if ($this->poolKey !== null && isset(self::$pool[$this->poolKey])) {
            self::$pool[$this->poolKey]['last_activity'] = microtime(true);
        }
        $this->socket  = null;
        $this->poolKey = null;
    }

    /** Принудительно закрыть сокет и удалить его из пула. */
    public function close(): void
    {
        if ($this->socket !== null) {
            @socket_write($this->socket, "close\n");
            @socket_close($this->socket);
        }
        if ($this->poolKey !== null) {
            unset(self::$pool[$this->poolKey]);
        }
        $this->socket  = null;
        $this->poolKey = null;
    }

    /**
     * Деструктор — вернуть сокет в пул, НЕ закрывать.
     * Сокет сохраняется для следующего запроса в этом PHP-FPM-воркере.
     */
    public function __destruct()
    {
        $this->disconnect();
    }

    public function version(): string { return $this->version; }

    /** Человекочитаемая причина последней неудачи connect() (пустая, если ок). */
    public function lastError(): string { return $this->lastError; }

    /** Выполнить одну команду. Возвращает ['ok'=>bool,'error'=>?string,'data'=>[[k=>v],...]]. */
    public function command(string $cmd): array
    {
        if (!$this->connect()) {
            return ['ok' => false, 'error' => 'connect failed', 'data' => []];
        }
        $this->send($cmd);
        $r = $this->readResponse();
        $this->touchPool();
        return $r;
    }

    /** Выполнить command_list_begin ... command_list_end атомарно. */
    public function commandList(array $cmds): array
    {
        if (!$this->connect()) {
            return ['ok' => false, 'error' => 'connect failed', 'data' => []];
        }
        $this->send("command_list_begin");
        foreach ($cmds as $c) $this->send($c);
        $this->send("command_list_end");
        $r = $this->readResponse();
        $this->touchPool();
        return $r;
    }

    /** Обновить last_activity на pooled-сокете после успешной операции. */
    private function touchPool(): void
    {
        if ($this->poolKey !== null && isset(self::$pool[$this->poolKey])) {
            self::$pool[$this->poolKey]['last_activity'] = microtime(true);
        }
    }

    // --------------- Высокоуровневые хелперы ----------------

    public function status(): array
    {
        $r = $this->command('status');
        // flatten [[k=>v],...] → [k=>v]
        $out = [];
        foreach ($r['data'] as $row) { foreach ($row as $k => $v) $out[$k] = $v; }
        return $out;
    }

    public function currentSong(): array
    {
        $r = $this->command('currentsong');
        $out = [];
        foreach ($r['data'] as $row) { foreach ($row as $k => $v) $out[$k] = $v; }
        return $out;
    }

    public function playlistInfo(): array
    {
        $r = $this->command('playlistinfo');
        $songs = [];
        $cur = [];
        foreach ($r['data'] as $row) {
            foreach ($row as $k => $v) {
                if ($k === 'file' && !empty($cur)) {
                    $songs[] = $cur;
                    $cur = [];
                }
                $cur[$k] = $v;
            }
        }
        if (!empty($cur)) $songs[] = $cur;
        return $songs;
    }

    public function ping(): bool  { return $this->command('ping')['ok']; }
    public function play(): bool  { return $this->command('play')['ok']; }
    public function pause(): bool { return $this->command('pause 1')['ok']; }
    public function resume(): bool { return $this->command('pause 0')['ok']; }
    public function stop(): bool  { return $this->command('stop')['ok']; }
    public function next(): bool  { return $this->command('next')['ok']; }
    public function prev(): bool  { return $this->command('previous')['ok']; }

    public function add(string $file): bool { return $this->command('add "' . mpd_escape($file) . '"')['ok']; }
    public function clear(): bool           { return $this->command('clear')['ok']; }
    public function shuffle(): bool         { return $this->command('shuffle')['ok']; }

    public function playPos(int $pos): bool { return $this->command('play ' . $pos)['ok']; }

    /** Play by MPD playlist ID (more reliable than playPos — IDs don't shift
     *  when tracks are added/removed). Use the ID returned by addid(). */
    public function playId(int $id): bool { return $this->command('playid ' . $id)['ok']; }

    /** addid — adds a file to the queue and returns the new playlist entry's ID.
     *  Unlike add (which only returns OK/ACK), addid returns "Id: <num>" on success.
     *  Returns int ID on success, 0 on failure.
     *  Optionally accepts a position to insert at (MPD 0.14+). */
    public function addid(string $file, int $position = -1): int
    {
        $cmd = 'addid "' . mpd_escape($file) . '"';
        if ($position >= 0) $cmd .= ' ' . $position;
        $r = $this->command($cmd);
        if (!$r['ok']) return 0;
        foreach ($r['data'] as $row) {
            foreach ($row as $k => $v) {
                if ($k === 'Id') return (int)$v;
            }
        }
        return 0;
    }

    /** Delete track from queue by position. */
    public function deletePos(int $pos): bool { return $this->command('delete ' . $pos)['ok']; }
    /** Delete track from queue by playlist ID. */
    public function deleteId(int $id): bool { return $this->command('deleteid ' . $id)['ok']; }
    /** Move track in queue (from position → to position). */
    public function move(int $from, int $to): bool { return $this->command('move ' . $from . ' ' . $to)['ok']; }

    /** seekcur — seek in CURRENT song by absolute time in seconds.
     *  Much simpler than seek {pos} {time} — no need to know song_pos. */
    public function seekCur(float $time): bool
    {
        return $this->command(sprintf('seekcur %.2f', $time))['ok'];
    }

    public function seek(int $pos, float $time): bool
    {
        return $this->command(sprintf('seek %d %.2f', $pos, $time))['ok'];
    }

    /** Seek current song by percentage (0-100). Uses seekcur — no need for pos. */
    public function seekPercent(int $pos, float $percent): bool
    {
        $st = $this->status();
        $duration = isset($st['duration']) ? (float)$st['duration'] : 0;
        if ($duration <= 0) return false;
        $time = ($percent / 100) * $duration;
        return $this->seekCur($time);
    }

    public function setVolume(int $vol): bool
    {
        $vol = max(0, min(100, $vol));
        return $this->command('setvol ' . $vol)['ok'];
    }

    public function setRepeat(int $mode): bool { return $this->command('repeat ' . $mode)['ok']; }
    public function setRandom(int $mode): bool { return $this->command('random ' . $mode)['ok']; }
    public function setSingle(int $mode): bool { return $this->command('single ' . $mode)['ok']; }
    public function setConsume(int $mode): bool { return $this->command('consume ' . $mode)['ok']; }

    /** Force all playback modes to off — prevents MPD from looping/repeating
     *  the queue on its own, which would break our auto-paging logic. */
    public function disableAutoModes(): void
    {
        $this->setRepeat(0);
        $this->setRandom(0);
        $this->setSingle(0);
        $this->setConsume(0);
    }

    public function updateDb(): int
    {
        $r = $this->command('update');
        foreach ($r['data'] as $row) {
            if (isset($row['updating_db'])) return (int)$row['updating_db'];
        }
        return 0;
    }

    // --------------- Internal protocol -----------------

    private function send(string $cmd): void
    {
        if ($this->socket === null) return;
        @socket_write($this->socket, $cmd . "\n");
    }

    private function readResponse(): array
    {
        if ($this->socket === null) {
            return ['ok' => false, 'error' => 'no socket', 'data' => []];
        }
        $rows = [];
        $buf = '';
        while (true) {
            $chunk = @socket_read($this->socket, 4096, PHP_NORMAL_READ);
            if ($chunk === false || $chunk === '') {
                // Сокет умер — инвалидируем запись пула, чтобы следующий
                // запрос переподключился, а не переиспользовал мёртвый сокет.
                if ($this->poolKey !== null) {
                    $this->invalidatePool($this->poolKey);
                } else {
                    @socket_close($this->socket);
                    $this->socket = null;
                }
                return ['ok' => false, 'error' => 'socket read failed', 'data' => $rows];
            }
            $line = rtrim($chunk, "\r\n");

            if ($line === 'OK') {
                return ['ok' => true, 'data' => $rows];
            }
            if (str_starts_with($line, 'ACK ')) {
                return ['ok' => false, 'error' => $line, 'data' => $rows];
            }
            if ($line === '') continue;

            $colon = strpos($line, ':');
            if ($colon !== false) {
                $k = trim(substr($line, 0, $colon));
                $v = trim(substr($line, $colon + 1));
                $rows[] = [$k => $v];
            }
        }
    }

    private function readLine($sock): ?string
    {
        $buf = '';
        while (true) {
            $ch = @socket_read($sock, 1, PHP_NORMAL_READ);
            if ($ch === false || $ch === '') {
                return $buf === '' ? null : $buf;
            }
            $buf .= $ch;
            if (str_ends_with($buf, "\n")) {
                return rtrim($buf, "\r\n");
            }
            if (strlen($buf) > 8192) return $buf;
        }
    }
}
