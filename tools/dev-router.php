<?php

/*
 * Router for PHP's built-in server, for development and the smoke test:
 *
 *   php -S 127.0.0.1:8000 tools/dev-router.php
 *
 * It behaves like a careful Apache setup: the data folder, the code and the
 * configuration are never served, static files get their type, and every
 * other request goes to index.php.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));
$path = '/' . ltrim(str_replace('\\', '/', $path), '/');

$blocked = '~^/(data|app|tests|tools|\.git|\.github)(/|$)|^/(config\.php|\.install\.lock)$|\.sqlite~';
if (preg_match($blocked, $path) === 1 || str_contains($path, '/..')) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Forbidden\n";
    return true;
}

// The script an update leaves to put the previous version back (see app/src/Update/Rescue.php).
if (preg_match('~^/foliore-rescue-[a-f0-9]{32}\.php$~', $path) === 1 && is_file($root . $path)) {
    require $root . $path;
    return true;
}

$types = [
    'js' => 'text/javascript; charset=utf-8',
    'css' => 'text/css; charset=utf-8',
    'json' => 'application/json; charset=utf-8',
    'svg' => 'image/svg+xml',
    'woff2' => 'font/woff2',
    'wasm' => 'application/wasm',
    'png' => 'image/png',
    'ico' => 'image/x-icon',
    'txt' => 'text/plain; charset=utf-8',
];
$file = $root . $path;
if ($path !== '/' && $path !== '/index.php' && is_file($file)) {
    $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    if (!isset($types[$extension]) && basename($path) !== 'LICENSE') {
        http_response_code(404);
        return true;
    }
    header('Content-Type: ' . ($types[$extension] ?? 'text/plain; charset=utf-8'));
    header('Cache-Control: no-cache');
    header('X-Content-Type-Options: nosniff');
    readfile($file);
    return true;
}

$_SERVER['SCRIPT_NAME'] = '/index.php';
require $root . '/index.php';
return true;
