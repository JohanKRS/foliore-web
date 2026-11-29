<?php

declare(strict_types=1);

/*
 * Foliore Web bootstrap: autoloader and shared constants. No Composer: every
 * class lives in app/src under the Foliore namespace.
 */

if (PHP_VERSION_ID < 80100) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Foliore Web needs PHP 8.1 or newer. This server runs PHP " . PHP_VERSION . ".\n";
    exit;
}

define('FOLIORE_ROOT', dirname(__DIR__));

spl_autoload_register(static function (string $class): void {
    $prefix = 'Foliore\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $file = __DIR__ . '/src/' . $relative . '.php';
    if (is_file($file)) {
        require $file;
    }
});
