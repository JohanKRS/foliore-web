<?php

/*
 * The separate process of a background request (see Foliore\Background\Jobs),
 * started by Foliore\Background\Spawn: php app/job.php <site folder> <job id>,
 * with the session's token on standard input. Command line only; the folder
 * is closed to the web.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/bootstrap.php';

exit(Foliore\Background\Worker::main($argv, STDIN));
