<?php
/**
 * Общий bootstrap для API-эндпоинтов и точек входа страниц.
 *
 * Загружает зависимости, регистрирует глобальный exception-handler, который
 * логирует полное исключение (message + stack trace) в data/error.log и
 * возвращает клиенту универсальное «Внутренняя ошибка сервера» с уникальным
 * error_id для корреляции (P1-4). Никакой SQLSTATE, SQL-запрос или путь
 * файла не утекает клиенту.
 */

declare(strict_types=1);

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/crypto.php';
require_once __DIR__ . '/logger.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/csrf.php';

// Display errors to error log, not to output (security).
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

/**
 * Глобальный exception-handler (P1-4).
 *
 * Поведение:
 *   - Для API-запросов (путь содержит /api/, или Accept: application/json,
 *     или X-Requested-With: XMLHttpRequest): отвечает JSON
 *     {success:false, error:"Внутренняя ошибка сервера", code:500,
 *      error_id:"<16 hex>"} с правильным Content-Type.
 *   - Для HTML-страниц: выдаёт минимальную HTML-страницу ошибки с видимым
 *     error_id (чтобы пользователь мог сообщить его админу).
 *   - В любом случае логирует полное исключение (class, message, file:line,
 *     stack trace, request URI, user_id если есть) в data/error.log И через
 *     Logger::error() для централизованного app.log. error_id — ключ, который
 *     связывает клиентский ответ с записью в логе.
 */
set_exception_handler(function (Throwable $e): void {
    // Маппим код исключения в валидный HTTP-код; по умолчанию 500.
    $code = $e->getCode();
    if (!is_int($code) || $code < 400 || $code > 599) {
        $code = 500;
    }
    // PDO-исключения всегда 500 — никогда не утекать SQLSTATE.
    if ($e instanceof PDOException) {
        $code = 500;
    }

    // Генерируем уникальный correlation-id (16 hex = 8 случайных байт).
    try {
        $errorId = bin2hex(random_bytes(8));
    } catch (Throwable $ee) {
        $errorId = sprintf('%016x', time());
    }

    // Строим полную запись лога.
    $logLine = sprintf(
        "[%s] error_id=%s class=%s code=%d msg=%s file=%s:%d\n%s\n"
        . "REQUEST: %s %s\nUSER_ID: %s\nIP: %s\n",
        date('Y-m-d\\TH:i:sP'),
        $errorId,
        get_class($e),
        $code,
        $e->getMessage(),
        $e->getFile(),
        $e->getLine(),
        $e->getTraceAsString(),
        $_SERVER['REQUEST_METHOD'] ?? '-',
        $_SERVER['REQUEST_URI'] ?? '-',
        $_SESSION['user_id'] ?? '-',
        $_SERVER['REMOTE_ADDR'] ?? '-'
    );

    // Пишем в data/error.log (всегда).
    $errLogFile = rtrim(__DIR__ . '/../data', '/') . '/error.log';
    try {
        $dir = dirname($errLogFile);
        if (!is_dir($dir)) @mkdir($dir, 0750, true);
        @file_put_contents($errLogFile, $logLine, FILE_APPEND | LOCK_EX);
    } catch (Throwable $ee) {}

    // Также прокидываем через центральный Logger.
    try {
        Logger::error('exception', get_class($e) . ': ' . $e->getMessage(), [
            'error_id' => $errorId,
            'code'     => $code,
            'file'     => basename($e->getFile()) . ':' . $e->getLine(),
        ]);
    } catch (Throwable $ee) {}

    // Корректно выходим, если заголовки уже отправлены (например, при стриминге).
    if (!headers_sent()) {
        http_response_code($code);
        // Детект API vs HTML для выбора формы ответа.
        $isApi = false;
        $uri = $_SERVER['REQUEST_URI'] ?? '';
        if (strpos($uri, '/api/') !== false) $isApi = true;
        $accept = strtolower($_SERVER['HTTP_ACCEPT'] ?? '');
        if (strpos($accept, 'application/json') !== false && strpos($accept, 'text/html') === false) $isApi = true;
        if (isset($_SERVER['HTTP_X_REQUESTED_WITH'])
            && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') $isApi = true;

        if ($isApi) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'success'  => false,
                'error'    => 'Внутренняя ошибка сервера.',
                'code'     => $code,
                'error_id' => $errorId,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } else {
            header('Content-Type: text/html; charset=utf-8');
            echo "<!DOCTYPE html><html lang=\"ru\"><head><meta charset=\"utf-8\">"
               . "<title>Ошибка — Music Player</title>"
               . "<style>body{font-family:sans-serif;background:#1a1a1a;color:#e6e6e6;"
               . "padding:40px;line-height:1.5}code{background:#333;padding:2px 6px;border-radius:3px}</style>"
               . "</head><body>"
               . "<h1>Внутренняя ошибка сервера</h1>"
               . "<p>Произошла непредвиденная ошибка. Администратор уже уведомлён.</p>"
               . "<p>Код ошибки для корреляции: <code>" . htmlspecialchars($errorId) . "</code></p>"
               . "<p><a href=\"index.php\">← На главную</a></p>"
               . "</body></html>";
        }
    } else {
        // Заголовки уже отправлены — лучшее, что можем — вывести error_id inline.
        echo "\n[error_id=" . $errorId . "]\n";
    }
});

/**
 * Конвертируем PHP-ошибки (notices/warnings) в ErrorException, чтобы
 * exception-handler выше тоже их логировал. E_DEPRECATED и E_USER_DEPRECATED
 * исключены — слишком шумные и редко actionable.
 */
set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        // @-suppressed ошибка — уважаем suppression.
        return false;
    }
    if (in_array($severity, [E_DEPRECATED, E_USER_DEPRECATED], true)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});
