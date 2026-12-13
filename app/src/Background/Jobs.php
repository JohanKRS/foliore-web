<?php

declare(strict_types=1);

namespace Foliore\Background;

use Foliore\Api\Guard;
use Foliore\App;
use Foliore\Http\HttpError;
use Foliore\Http\Request;
use Foliore\Http\Response;
use Foliore\Security\SecretBox;
use Foliore\Security\Sessions;

/**
 * Requests that may take minutes (the AI's, which wait for OpenAI) run in the
 * background when the page asks for it with the X-Foliore-Background header.
 * Some hosts stop the web server's PHP processes long before such a request
 * ends, whatever max_execution_time says (LiteSpeed on Hostinger at 120
 * seconds), and CDNs and proxies cut requests that stay silent for about as
 * long. So the request becomes a job and is answered at once; the page then
 * asks jobs/result until the job's answer is there, which is exactly the
 * answer the request would have had.
 *
 * The job runs, in order of preference:
 * 1. in a command line PHP process of its own (app/job.php, see Spawn), which
 *    the web server does not stop;
 * 2. in the same process, after the answer (fastcgi_finish_request or
 *    litespeed_finish_request), with no connection left open to be cut;
 * 3. in the same process while the request waits, sending a space every few
 *    seconds to keep the connection open.
 * What was asked and what came back are encrypted with a key derived from the
 * session's cookie, which the database never holds.
 */
final class Jobs
{
    public const HEADER = 'X-Foliore-Background';
    /** The routes that run in the background when the page asks: each waits for OpenAI, or GitHub for a dictionary. */
    public const ROUTES = ['dictionaries/install', 'ai/metadata', 'ai/metadata-batch', 'ai/find-covers', 'ai/cover-brief', 'ai/cover-plan', 'ai/cover-themes', 'ai/cover-preset-from-description', 'ai/generate-cover', 'ai/cover-chat', 'ai/metadata-chat', 'ai/metadata-batch-chat', 'ai/series-cover-chat', 'ai/book-chat', 'ai/conversation-run'];
    /** How long the request waits for its separate process to take the job before doing it itself. */
    private const CLAIM_SECONDS = 6.0;
    /** A running job whose process is gone and has not beaten for this long was stopped by the server. */
    private const GONE = 20;
    /** A running job that has not beaten for this long was stopped, wherever it ran. */
    private const SILENT = 300;
    /** A job nobody took for this long was lost with the request that made it. */
    private const UNTAKEN = 60;
    /** Jobs are deleted this long after they began, and their answers this long after they ended. */
    private const KEEP = 3600;
    private const KEEP_ANSWER = 900;
    /** A job the page stopped; it still ends as done, with the answer nobody reads. */
    private const CANCELLED = 'cancelled';
    /** What the job keeps of the request's server values: the site's address and the browser's language. */
    private const SERVER = ['REMOTE_ADDR', 'HTTP_HOST', 'SCRIPT_NAME', 'HTTPS', 'SERVER_PORT', 'HTTP_X_FORWARDED_PROTO', 'HTTP_USER_AGENT', 'HTTP_ACCEPT_LANGUAGE'];

    public function __construct(private readonly App $app)
    {
    }

    /** Whether the request asks to run in the background, and may. */
    public static function wanted(Request $request, string $route): bool
    {
        return $request->method === 'POST' && $request->header(self::HEADER) === '1' && in_array($route, self::ROUTES, true);
    }

    /** Makes the request a job, starts it, and answers with the job. */
    public function start(Request $request, string $route): Response
    {
        $session = Guard::session($this->app, $request);
        $pdo = $this->app->instancePdo();
        $now = $this->app->now();
        $pdo->prepare('DELETE FROM background_job WHERE created_at < ? OR finished_at < ?')->execute([$now - self::KEEP, $now - self::KEEP_ANSWER]);
        $id = bin2hex(random_bytes(16));
        $server = array_intersect_key($request->server, array_flip(self::SERVER));
        $saved = self::box($id, $session['token'])->seal(json_encode(['server' => $server, 'body' => $request->rawBody()], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $pdo->prepare('INSERT INTO background_job (id, session_hash, route, request, state, created_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$id, $session['idHash'], $route, $saved, 'waiting', $now]);

        if ($this->separately($id, $session['token']) || !$this->claim($id, 'web')) {
            return self::accepted($id);
        }
        // The same request, as it runs here without the header.
        $work = new Request($request->method, $request->query, array_diff_key($request->server, ['HTTP_X_FOLIORE_BACKGROUND' => 1]), $request->cookies, $request->rawBody(),
            internal: $request->internal);
        $token = $session['token'];
        $finish = self::finisher();
        if ($finish !== null) {
            @ini_set('zlib.output_compression', '0');
            $response = self::accepted($id);
            $response->after = function () use ($finish, $id, $token, $work): void {
                self::keepGoing();
                $finish();
                $this->run($id, $token, $work);
            };
            return $response;
        }
        // Nothing here answers before the end (PHP inside Apache, CGI, the built-in server): the work runs while the
        // request waits. Spaces, which JSON allows before a value, keep a CDN or a proxy from closing it, but only where
        // this PHP goes on after the browser leaves: otherwise a space sent to a closed connection would stop the work.
        $detached = self::keepGoing();
        $response = Response::stream(function (callable $write) use ($id, $token, $work, $detached): void {
            $this->run($id, $token, $work, $detached ? static function () use ($write): void {
                $write(' ');
            } : null);
            $write(json_encode(['background' => ['id' => $id]], JSON_THROW_ON_ERROR));
        }, 'application/json; charset=utf-8');
        $response->headers['Cache-Control'] = 'no-store, no-transform';
        $response->headers['X-Accel-Buffering'] = 'no';
        return $response;
    }

    /**
     * A request of the server's own for the session of $from (the process
     * that works on a conversation with the AI), started in a separate
     * process only, as nothing waits for its answer. False when this server
     * has none: the page then starts it as any background request.
     */
    public function launch(Request $from, string $route, array $body): bool
    {
        return $this->spawn($from, $route, $body) !== null;
    }

    /**
     * A request of the server's own for the session of $from, as a job that
     * a separate process took: its id, for jobs/result. Null when this server
     * has no separate process (nothing was started).
     */
    public function spawn(Request $from, string $route, array $body): ?string
    {
        if ($this->app->jobProcess === null) {
            $dataDir = $this->app->config()->dataDir();
            if ($this->app->config()->get('separate_process', true) === false || Spawn::failedRecently($dataDir) || Spawn::unavailable() !== null) {
                return null;
            }
        }
        $session = Guard::session($this->app, $from);
        $pdo = $this->app->instancePdo();
        $now = $this->app->now();
        $pdo->prepare('DELETE FROM background_job WHERE created_at < ? OR finished_at < ?')->execute([$now - self::KEEP, $now - self::KEEP_ANSWER]);
        $id = bin2hex(random_bytes(16));
        $server = array_intersect_key($from->server, array_flip(self::SERVER));
        $saved = self::box($id, $session['token'])->seal(json_encode(['server' => $server, 'body' => json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $pdo->prepare('INSERT INTO background_job (id, session_hash, route, request, state, created_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$id, $session['idHash'], $route, $saved, 'waiting', $now]);
        if ($this->separately($id, $session['token'])) {
            return $id;
        }
        $pdo->prepare('DELETE FROM background_job WHERE id = ? AND state = ?')->execute([$id, 'waiting']);
        return null;
    }

    /**
     * The job's answer once it is there, as the request itself would have
     * answered; until then 202 with the job.
     */
    public function result(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $id = $request->json()['id'] ?? null;
        $row = is_string($id) && preg_match('/^[a-f0-9]{32}$/', $id) === 1 ? $this->row($id) : null;
        if ($row === null || !hash_equals($row['session_hash'], $session['idHash'])) {
            throw new HttpError(404, 'job_not_found', 'This request is no longer on the server.');
        }
        if ($row['state'] !== 'done' && $this->stopped($row)) {
            error_log('[Foliore] A background ' . $row['route'] . ' request stopped before it ended (it ran in ' . ($row['runner'] ?? 'nothing') . ').');
            $this->finish($id, $session['token'], self::failure(new HttpError(500, 'request_interrupted', 'The server stopped this request before it ended.')));
            $row = $this->row($id) ?? $row;
        }
        if ($row['state'] !== 'done') {
            return Response::json(['background' => ['id' => $id, 'state' => $row['state']]], 202);
        }
        $answer = json_decode(self::box($id, $session['token'])->open((string) $row['answer']), true);
        if (!is_array($answer) || !is_int($answer['status'] ?? null) || !is_string($answer['body'] ?? null)) {
            throw new HttpError(500, 'server_error', 'The answer of this request is damaged.');
        }
        $response = new Response($answer['status'], $answer['body'], 'application/json; charset=utf-8');
        $response->headers['Cache-Control'] = 'no-store';
        return $response;
    }

    /**
     * Stops a job of this session that has not ended: the page no longer
     * waits for it. One not taken yet never runs; a running one ends its
     * request to the AI at its next beat (within seconds).
     */
    public function cancel(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $id = $request->json()['id'] ?? null;
        $stopped = false;
        if (is_string($id) && preg_match('/^[a-f0-9]{32}$/', $id) === 1) {
            $statement = $this->app->instancePdo()->prepare('UPDATE background_job SET state = ? WHERE id = ? AND session_hash = ? AND state IN (?, ?)');
            $statement->execute([self::CANCELLED, $id, $session['idHash'], 'waiting', 'running']);
            $stopped = $statement->rowCount() === 1;
        }
        return Response::json(['stopped' => $stopped]);
    }

    /**
     * The separate process's side (app/job.php): takes the job made for the
     * session whose token came through its pipe, and runs it. False when there
     * was nothing to take.
     */
    public function work(string $id, string $token): bool
    {
        $row = $this->row($id);
        if ($row === null || !hash_equals($row['session_hash'], hash('sha256', $token)) || !$this->claim($id, 'process')) {
            return false;
        }
        $saved = json_decode(self::box($id, $token)->open((string) $row['request']), true);
        $session = (new Sessions($this->app->instancePdo()))->find($token, $this->app->now());
        $server = (is_array($saved['server'] ?? null) ? $saved['server'] : []) + [
            'REQUEST_METHOD' => 'POST',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_FOLIORE_REQUEST' => '1',
            'HTTP_X_FOLIORE_CSRF' => $session['csrf'] ?? '',
        ];
        $request = new Request('POST', ['api' => (string) $row['route']], $server, [Sessions::COOKIE => $token], is_string($saved['body'] ?? null) ? $saved['body'] : '',
            internal: true);
        $this->run($id, $token, $request);
        return true;
    }

    /** Notes why the separate process can't take the job, for the request waiting for it. */
    public function refuse(string $id, string $why): void
    {
        $this->app->instancePdo()->prepare('UPDATE background_job SET note = ? WHERE id = ? AND state = ?')->execute([mb_substr($why, 0, 300), $id, 'waiting']);
    }

    /** Starts the separate process and waits for it to take the job. False when the job is still to be done. */
    private function separately(string $id, string $token): bool
    {
        if ($this->app->jobProcess !== null) {
            // Tests run the "process" here, or say there is none.
            return ($this->app->jobProcess)($id, $token) && ($this->status($id)['state'] ?? 'waiting') !== 'waiting';
        }
        $dataDir = $this->app->config()->dataDir();
        // 'separate_process' => false in config.php keeps every job in the web server.
        if ($this->app->config()->get('separate_process', true) === false || Spawn::failedRecently($dataDir) || Spawn::unavailable() !== null) {
            return false;
        }
        if (!Spawn::start($this->app->root, $id, $token)) {
            Spawn::outcome($dataDir, 'the process could not be started');
            return false;
        }
        $end = microtime(true) + self::CLAIM_SECONDS;
        do {
            usleep(100_000);
            $row = $this->status($id);
            if ($row === null) {
                return true;
            }
            if ($row['state'] !== 'waiting') {
                Spawn::outcome($dataDir, null);
                return true;
            }
            if ($row['note'] !== null) {
                Spawn::outcome($dataDir, (string) $row['note']);
                return false;
            }
        } while (microtime(true) < $end);
        Spawn::outcome($dataDir, 'it did not answer in time');
        return false;
    }

    /** Takes the job for one runner: only one ever does. */
    private function claim(string $id, string $runner): bool
    {
        $statement = $this->app->instancePdo()->prepare('UPDATE background_job SET state = ?, runner = ?, pid = ?, beat_at = ? WHERE id = ? AND state = ?');
        $statement->execute(['running', $runner, getmypid() ?: null, $this->app->now(), $id, 'waiting']);
        return $statement->rowCount() === 1;
    }

    /**
     * Runs the request as the app would answer it, beating while it waits for
     * OpenAI, and keeps the answer for the page.
     */
    private function run(string $id, string $token, Request $request, ?\Closure $keepalive = null): void
    {
        Heartbeat::set(function () use ($id, $keepalive): void {
            if ($keepalive !== null) {
                $keepalive();
            }
            $this->app->instancePdo()->prepare('UPDATE background_job SET beat_at = ? WHERE id = ?')->execute([$this->app->now(), $id]);
            // Stopped by the page (cancel): the request to the AI ends now, and nothing more is asked.
            if (($this->status($id)['state'] ?? null) === self::CANCELLED) {
                Heartbeat::stop();
            }
        });
        try {
            $response = $this->app->handle($request);
            $answer = ['status' => $response->status, 'body' => $response->output()];
        } catch (\Throwable $error) {
            error_log('[Foliore] ' . $error);
            $answer = self::failure(new HttpError(500, 'server_error', 'Unexpected server error. The details are in the PHP error log.'));
        } finally {
            Heartbeat::set(null);
        }
        $this->finish($id, $token, $answer);
    }

    /** @param array{status: int, body: string} $answer */
    private function finish(string $id, string $token, array $answer): void
    {
        $this->app->instancePdo()->prepare("UPDATE background_job SET state = ?, answer = ?, finished_at = ? WHERE id = ? AND state != 'done'")
            ->execute(['done', self::box($id, $token)->seal(json_encode($answer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)), $this->app->now(), $id]);
    }

    /** @return array{state: string, note: ?string}|null */
    private function status(string $id): ?array
    {
        $statement = $this->app->instancePdo()->prepare('SELECT state, note FROM background_job WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : ['state' => (string) $row['state'], 'note' => $row['note'] === null ? null : (string) $row['note']];
    }

    /** Whether the job will never end: its process is gone, it stopped beating, or nothing took it. */
    private function stopped(array $row): bool
    {
        $now = $this->app->now();
        if ($row['state'] === 'waiting') {
            return $now - (int) $row['created_at'] > self::UNTAKEN;
        }
        $silent = $now - (int) ($row['beat_at'] ?? $row['created_at']);
        $pid = (int) ($row['pid'] ?? 0);
        // Where the server shows its processes (Linux), a stopped one is seen at once.
        if ($pid > 0 && $silent > self::GONE && @is_dir('/proc/self') && !@file_exists('/proc/' . $pid)) {
            return true;
        }
        return $silent > self::SILENT;
    }

    /** @return array<string, mixed>|null */
    private function row(string $id): ?array
    {
        $statement = $this->app->instancePdo()->prepare('SELECT * FROM background_job WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    private static function accepted(string $id): Response
    {
        return Response::json(['background' => ['id' => $id]], 202);
    }

    /** @return array{status: int, body: string} */
    private static function failure(HttpError $error): array
    {
        $response = Response::error($error);
        return ['status' => $response->status, 'body' => $response->body];
    }

    /** The key of one job, from the session's token, which only the browser's cookie and the job's process hold. */
    private static function box(string $id, string $token): SecretBox
    {
        return new SecretBox(hash_hmac('sha256', 'foliore background job ' . $id, $token, true));
    }

    /** The function that answers the browser before the work ends, where PHP has one. */
    private static function finisher(): ?string
    {
        foreach (['fastcgi_finish_request', 'litespeed_finish_request'] as $name) {
            if (function_exists($name)) {
                return $name;
            }
        }
        return null;
    }

    /** Lets the work go on when the browser leaves, and past PHP's time limit. True when PHP agreed to the first. */
    private static function keepGoing(): bool
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        if (!function_exists('ignore_user_abort')) {
            return false;
        }
        @ignore_user_abort(true);
        return (bool) @ignore_user_abort();
    }
}
