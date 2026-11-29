<?php

/*
 * Test runner with no dependencies: php tests/run.php [filter]
 *
 * Every tests/*Test.php file defines a class whose public test* methods run
 * one by one on a fresh instance. A method fails when it throws.
 */

declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/TestCase.php';

error_reporting(E_ALL);
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if ((error_reporting() & $severity) === 0) {
        return false; // silenced with @
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

$filter = $argv[1] ?? '';
$files = glob(__DIR__ . '/*Test.php') ?: [];
sort($files);
$passed = 0;
$failures = [];
$started = microtime(true);

foreach ($files as $file) {
    require_once $file;
    $class = 'Foliore\\Tests\\' . basename($file, '.php');
    foreach (get_class_methods($class) as $method) {
        if (!str_starts_with($method, 'test')) {
            continue;
        }
        $name = basename($file, '.php') . '::' . $method;
        if ($filter !== '' && !str_contains($name, $filter)) {
            continue;
        }
        /** @var Foliore\Tests\TestCase $case */
        $case = new $class();
        try {
            $case->setUp();
            $case->$method();
            echo '.';
            $passed++;
        } catch (Throwable $error) {
            echo 'F';
            $failures[] = [$name, $error];
        } finally {
            $case->tearDown();
        }
    }
}

printf("\n\n%d passed, %d failed in %.2fs\n", $passed, count($failures), microtime(true) - $started);
foreach ($failures as [$name, $error]) {
    printf("\nFAIL %s\n  %s: %s\n  at %s:%d\n", $name, get_class($error), $error->getMessage(), $error->getFile(), $error->getLine());
}
exit($failures === [] && $passed > 0 ? 0 : 1);
