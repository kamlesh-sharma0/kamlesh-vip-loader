<?php
// CREATE BY @KAMLESHMODZZ CHANNEL LINK @SRCWALA1
declare(strict_types=1);

/**
 * Local development server.
 *   php -S 127.0.0.1:8099 server/dev-server.php
 *
 * Serves /api/* through the real front controller and static files from /web.
 */

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

if ($path === '/api' || str_starts_with($path, '/api/')) {
    require __DIR__ . '/public/index.php';
    return true;
}

$webRoot = realpath(dirname(__DIR__) . '/web');
$target = realpath($webRoot . ($path === '/' ? '/index.html' : $path));

if ($target !== false && str_starts_with($target, (string) $webRoot) && is_file($target)) {
    $ext = strtolower(pathinfo($target, PATHINFO_EXTENSION));
    $mime = [
        'html' => 'text/html; charset=utf-8',
        'css'  => 'text/css; charset=utf-8',
        'js'   => 'application/javascript; charset=utf-8',
        'json' => 'application/json; charset=utf-8',
        'svg'  => 'image/svg+xml',
        'png'  => 'image/png',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'ico'  => 'image/x-icon',
        'txt'  => 'text/plain; charset=utf-8',
    ][$ext] ?? 'application/octet-stream';
    header('Content-Type: ' . $mime);
    header('Cache-Control: no-cache');
    readfile($target);
    return true;
}

http_response_code(404);
header('Content-Type: text/plain; charset=utf-8');
echo "Not found\n";
return true;
