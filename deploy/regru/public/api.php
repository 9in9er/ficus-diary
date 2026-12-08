<?php
declare(strict_types=1);
ini_set('display_errors', '0');
ini_set('log_errors', '0');
// Suppress exception arguments and all automatic diagnostic logging at this boundary.
// Hosting access logs must omit query strings and Authorization headers (see deployment guide).
ini_set('zend.exception_ignore_args', '1');
umask(0077);
try {
    $create = require dirname(__DIR__).'/private/app/bootstrap.php';
    $app = $create(dirname(__DIR__).'/private/config.php');
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    $limit = $path === '/api/files' ? 5 * 1024 * 1024 : 32768;
    $input = fopen('php://input', 'rb');
    $bytes = stream_get_contents($input, $limit + 1);
    fclose($input);
    if ($bytes === false) throw new RuntimeException('Input unavailable');
    [$status, $headers, $body, $file] = array_pad($app->handle($_SERVER, $_GET, $bytes), 4, null);
    http_response_code($status);
    foreach ($headers as $name => $value) header($name.': '.$value);
    if ($file !== null) {
        $handle = fopen($file, 'rb');
        if ($handle === false) throw new RuntimeException('File unavailable');
        fpassthru($handle);
        fclose($handle);
    } else echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (Throwable) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    echo '{"error":"Сервис фотографий временно недоступен."}';
}
