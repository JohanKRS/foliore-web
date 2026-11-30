<?php

declare(strict_types=1);

namespace Foliore;

use Foliore\Api\Router;
use Foliore\Http\HttpError;
use Foliore\Http\Request;
use Foliore\Http\Response;
use Foliore\Metadata\Fetcher;
use Foliore\Security\Headers;
use Foliore\Storage\Database;
use Foliore\Storage\Migrator;
use Foliore\Storage\Settings;
use PDO;

/**
 * One request: loads config.php, opens the database (bringing its schema up to
 * date), and hands the request to the API or to the page shell.
 */
final class App
{
    private ?Config $config = null;
    private ?PDO $pdo = null;
    /** @var \Closure(): int */
    private \Closure $clock;
    private readonly bool $realClock;

    /** Tests replace Google: a fake Drive client for a token, the token endpoint, the OAuth client. */
    public ?\Closure $driveClient = null;
    public ?\Closure $googlePost = null;
    /** @var array{id: string, secret: string}|null */
    public ?array $googleClient = null;
    /** Tests answer catalog addresses here instead of the network (see Metadata\Fetcher). */
    public ?\Closure $metadataFetch = null;
    /** Tests send Kindle e-mail to a local SMTP server that trusts their own certificate. */
    public ?\Foliore\Kindle\SmtpClient $smtpClient = null;
    /** Tests answer OpenAI here (see Ai\OpenAi) and the covers it finds (see Ai\CoverDownload). */
    public ?\Closure $openAiPost = null;
    public ?\Closure $aiImageFetch = null;
    /** Tests receive Support messages here instead of Foliore's support service: fn (string $url, string $json): int status. */
    public ?\Closure $supportPost = null;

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

    public function pdo(): PDO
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

    public function settings(): Settings
    {
        return new Settings($this->pdo());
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
        $route = $request->route();
        try {
            $response = $route === null ? (new Shell($this))->render($request) : (new Router($this))->dispatch($request, $route);
        } catch (HttpError $error) {
            $response = $route === null ? Shell::errorPage($error->getMessage(), $error->status) : Response::error($error);
        } catch (\Throwable $error) {
            error_log('[Foliore] ' . $error);
            $response = $route === null
                ? Shell::errorPage('Foliore Web hit an unexpected error. The details are in the server\'s PHP error log.', 500)
                : Response::error(new HttpError(500, 'server_error', 'Unexpected server error. The details are in the PHP error log.'));
        }
        return Headers::apply($response);
    }
}
