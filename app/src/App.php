<?php

declare(strict_types=1);

namespace Foliore;

use Foliore\Accounts\Account;
use Foliore\Accounts\Libraries;
use Foliore\Api\Router;
use Foliore\Http\HttpError;
use Foliore\Http\Request;
use Foliore\Http\Response;
use Foliore\Install\PhpEnvironment;
use Foliore\Mcp\Server as McpServer;
use Foliore\Metadata\Fetcher;
use Foliore\Security\Headers;
use Foliore\Sharing\SharePage;
use Foliore\Storage\Database;
use Foliore\Storage\Migrator;
use Foliore\Storage\Settings;
use Foliore\Update\Maintenance;
use PDO;

/**
 * One request: loads config.php, opens the database (bringing its schema up to
 * date), and hands the request to the API, to a share link's page (see
 * Sharing\SharePage) or to the page shell. The app's manifest and service
 * worker need neither (see Pwa).
 *
 * Two databases can be in play. The main one (data/foliore.sqlite) lists the
 * accounts and their sessions; the library of the account signed in for this
 * request may be another (data/users/<id>/foliore.sqlite). pdo(), settings()
 * and libraryDir() are always that account's library, and fail when no
 * account has been bound (see Api\Guard::session).
 */
final class App
{
    private ?Config $config = null;
    private ?PDO $pdo = null;
    private ?Account $account = null;
    private ?PDO $libraryPdo = null;
    private ?Settings $instanceSettings = null;
    private ?Settings $librarySettings = null;
    /** @var \Closure(): int */
    private \Closure $clock;
    private readonly bool $realClock;

    /** Tests answer catalog addresses here instead of the network (see Metadata\Fetcher). */
    public ?\Closure $metadataFetch = null;
    /** Tests send Kindle e-mail to a local SMTP server that trusts their own certificate. */
    public ?\Foliore\Kindle\SmtpClient $smtpClient = null;
    /** Tests answer OpenAI here (see Ai\OpenAi) and the covers it finds (see Ai\CoverDownload). */
    public ?\Closure $openAiPost = null;
    public ?\Closure $aiImageFetch = null;
    /** Tests answer another server's share links here (see Sharing\ShareLink). */
    public ?\Closure $shareFetch = null;
    /** Tests answer GitHub here (see Update\GitHub), and say which version the code "runs" after an update. */
    public ?\Closure $updateFetch = null;
    public ?string $versionForTests = null;
    /**
     * Tests run a background job's separate process here (see Background\Jobs): given the job and the session's
     * token, it returns whether a "process" was started.
     *
     * @var (\Closure(string $id, string $token): bool)|null
     */
    public ?\Closure $jobProcess = null;
    /** Tests: how many seconds an assistant's call waits for the AI before it answers with a request id (see Mcp\Tools). */
    public ?int $mcpWait = null;

    /** @param (\Closure(): int)|null $clock */
    public function __construct(public readonly string $root, ?\Closure $clock = null)
    {
        $this->realClock = $clock === null;
        $this->clock = $clock ?? static fn (): int => time();
    }

    public function config(): Config
    {
        return $this->config ??= Config::load($this->root);
    }

    /** Forgets the loaded configuration, after the installer writes config.php. */
    public function reloadConfig(): void
    {
        $this->config = null;
        $this->pdo = null;
        $this->account = null;
        $this->libraryPdo = null;
        $this->instanceSettings = null;
        $this->librarySettings = null;
    }

    public function now(): int
    {
        return ($this->clock)();
    }

    /** Milliseconds, for the clocks of reading records (the app's System.currentTimeMillis()). */
    public function nowMillis(): int
    {
        return $this->realClock ? (int) floor(microtime(true) * 1000) : $this->now() * 1000;
    }

    /** The main database: accounts, sessions, sign-in attempts, and the first account's library. */
    public function instancePdo(): PDO
    {
        if ($this->pdo === null) {
            $config = $this->config();
            $path = $config->databasePath();
            if (!is_file($path)) {
                // Opening would silently create an empty library without a password.
                throw new HttpError(500, 'database_missing', 'The database was not found in the data folder named in config.php.');
            }
            $pdo = Database::open($path);
            (new Migrator($pdo, $this->root . '/app/migrations', $config->dataDir() . '/backups'))->migrate();
            $this->pdo = $pdo;
        }
        return $this->pdo;
    }

    /** Settings of the main database: the sign-in page's language and theme. */
    public function instanceSettings(): Settings
    {
        return $this->instanceSettings ??= new Settings($this->instancePdo());
    }

    /** Makes $account's library the one this request works on. */
    public function bindAccount(Account $account): void
    {
        if ($this->account !== null && $this->account->libraryDir !== $account->libraryDir) {
            $this->libraryPdo = null;
            $this->librarySettings = null;
        }
        $this->account = $account;
    }

    /** Closes the account's library database, before its folder is emptied or replaced. */
    public function closeLibrary(): void
    {
        $this->libraryPdo = null;
        $this->librarySettings = null;
        $this->instanceSettings = null;
    }

    public function account(): ?Account
    {
        return $this->account;
    }

    public function libraries(): Libraries
    {
        return new Libraries($this->root, $this->config()->dataDir());
    }

    /** The signed-in account's library database. */
    public function pdo(): PDO
    {
        $account = $this->requireAccount();
        if ($account->ownsMainLibrary()) {
            return $this->instancePdo();
        }
        if ($this->libraryPdo === null) {
            $this->instancePdo(); // the main database first: it may need its own update
            try {
                $this->libraryPdo = $this->libraries()->open($account->libraryDir);
            } catch (\RuntimeException $error) {
                throw new HttpError(500, 'library_missing', $error->getMessage());
            }
        }
        return $this->libraryPdo;
    }

    /** The signed-in account's library folder: its encrypted files, temporary files and backups. */
    public function libraryDir(): string
    {
        return $this->libraries()->path($this->requireAccount()->libraryDir);
    }

    /** The signed-in account's settings. */
    public function settings(): Settings
    {
        if ($this->requireAccount()->ownsMainLibrary()) {
            return $this->instanceSettings();
        }
        return $this->librarySettings ??= new Settings($this->pdo());
    }

    private function requireAccount(): Account
    {
        if ($this->account === null) {
            throw new \LogicException('No account is bound to this request.');
        }
        return $this->account;
    }

    /** The version of the code answering this request (an update checks that the new one does). */
    public function runningVersion(): string
    {
        return $this->versionForTests ?? Version::VERSION;
    }

    /** The catalog client for online metadata, or a 503 when this PHP cannot reach the network. */
    public function metadataFetcher(): Fetcher
    {
        if ($this->metadataFetch === null && !extension_loaded('curl')) {
            throw new HttpError(503, 'metadata_needs_curl', 'Online metadata needs PHP\'s curl extension.');
        }
        return new Fetcher($this->pdo(), $this->metadataFetch);
    }

    public function handle(Request $request): Response
    {
        // Clear per-request settings cache in case one App instance handles multiple requests (e.g. tests).
        $this->instanceSettings = null;
        $this->librarySettings = null;
        $route = $request->route();
        // index.php?pwa=manifest and index.php?pwa=sw: the app's manifest and service worker.
        $pwa = $request->query['pwa'] ?? null;
        // While an update swaps the files or a backup comes back, only the administrator's page goes on.
        if ($pwa !== 'sw' && Maintenance::blocks($this->root, $request->header(Maintenance::HEADER), $this->now())) {
            return Headers::apply(Maintenance::response($route !== null, (string) $request->header('Accept-Language')));
        }
        if ($route === null && is_string($pwa)) {
            // The manifest carries the account's colours; the service worker is the same for everyone.
            $look = ['theme' => 'system', 'darkBackground' => 'standard'];
            if ($pwa === 'manifest') {
                try {
                    $look = Shell::look($this, $request);
                } catch (\Throwable) {
                    // The app must stay installable whatever happens to the settings.
                }
            }
            $response = (new Pwa($this->root))->handle($pwa, $look['theme'], $look['darkBackground']);
            if ($response !== null) {
                return Headers::apply($response);
            }
        }
        // index.php?share=<token>: the page and the files of a share link, for anyone who has it.
        $share = $request->query['share'] ?? null;
        try {
            $response = match (true) {
                $route !== null => (new Router($this))->dispatch($request, $route),
                // index.php?mcp: an assistant's access to one account's library (see Mcp\Server).
                array_key_exists('mcp', $request->query) => (new McpServer($this))->handle($request),
                is_string($share) => (new SharePage($this))->handle($request, $share),
                default => (new Shell($this))->render($request),
            };
        } catch (HttpError $error) {
            $response = $route === null ? Shell::errorPage($error->getMessage(), $error->status) : Response::error($error);
        } catch (\Throwable $error) {
            if (self::busy($error)) {
                // Another request held the database longer than SQLite waits: nothing is wrong, a moment later it works.
                error_log('[Foliore] The database was busy: ' . $error->getMessage());
                $response = $route === null
                    ? Shell::errorPage('Foliore Web is busy for a moment. Reload the page to try again.', 503)
                    : Response::error(new HttpError(503, 'server_busy', 'The server is busy for a moment. Try again.'));
                $response->headers['Retry-After'] = '2';
            } else {
                error_log('[Foliore] ' . $error);
                $response = self::failure($error, $route === null);
            }
        }
        return Headers::apply($response);
    }

    /**
     * The answer for an unexpected error: what to turn on when a PHP
     * extension Foliore uses is off (a host's new PHP version often has
     * fewer), otherwise a pointer to the PHP error log.
     */
    public static function failure(\Throwable $error, bool $page): Response
    {
        $missing = PhpEnvironment::error($error);
        if ($missing !== null) {
            return $page ? Shell::errorPage($missing->getMessage(), 503) : Response::error($missing);
        }
        return $page
            ? Shell::errorPage('Foliore Web hit an unexpected error. The details are in the server\'s PHP error log.', 500)
            : Response::error(new HttpError(500, 'server_error', 'Unexpected server error. The details are in the PHP error log.'));
    }

    /** SQLite's "database is locked" (SQLITE_BUSY or SQLITE_LOCKED), which goes away on its own. */
    private static function busy(\Throwable $error): bool
    {
        return $error instanceof \PDOException && in_array((int) ($error->errorInfo[1] ?? 0), [5, 6], true);
    }
}
