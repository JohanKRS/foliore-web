<?php

declare(strict_types=1);

namespace Foliore\Background;

use Foliore\App;

/**
 * The separate process of a background request (app/job.php): checks that
 * this command line PHP can do the work, takes the job and runs it. The
 * request waiting for it goes by what it sees in the job: taken, or a note
 * that says why not, and then it does the work itself.
 */
final class Worker
{
    /** @param list<string> $argv the site's folder and the job's id */
    public static function main(array $argv, mixed $input): int
    {
        $root = (string) ($argv[1] ?? '');
        $id = (string) ($argv[2] ?? '');
        if ($root === '' || !is_file($root . '/app/bootstrap.php') || preg_match('/^[a-f0-9]{32}$/', $id) !== 1) {
            return 2;
        }
        $token = is_resource($input) ? trim((string) fgets($input, 256)) : '';
        if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return 2;
        }
        try {
            $app = new App($root);
            $jobs = new Jobs($app);
            $missing = Spawn::missing();
            if ($missing !== []) {
                $jobs->refuse($id, 'the command line PHP lacks ' . implode(', ', $missing));
                return 3;
            }
            return $jobs->work($id, $token) ? 0 : 1;
        } catch (\Throwable $error) {
            error_log('[Foliore] Background request: ' . $error);
            return 1;
        }
    }
}
