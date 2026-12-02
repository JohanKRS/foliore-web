<?php

declare(strict_types=1);

namespace Foliore\Api;

use Foliore\App;
use Foliore\Epub\PreparedEpub;
use Foliore\Http\HttpError;
use Foliore\Http\Request;
use Foliore\Http\Response;
use Foliore\Install\Installer;
use Foliore\Install\PhpEnvironment;
use Foliore\Kindle\KindleSettings;
use Foliore\Kindle\MessageLimits;
use Foliore\Kindle\SendResult;
use Foliore\Kindle\SmtpClient;
use Foliore\Library\Books;
use Foliore\Library\Editor;
use Foliore\Storage\BlobStore;
use Foliore\Storage\TempFiles;

/**
 * Send to Kindle by e-mail, as the app does with its own SMTP sender. The
 * browser drives a send in short requests: kindle/prepare readies one book and
 * says whether it still fits in the e-mail being filled, and kindle/send sends
 * one e-mail. Like the app, a batch stops at the first e-mail that fails.
 */
final class KindleController
{
    public function __construct(private readonly App $app)
    {
    }

    public function status(Request $request): Response
    {
        Guard::session($this->app, $request);
        return Response::json(['kindle' => $this->kindle()->status()]);
    }

    public function saveEmail(Request $request): Response
    {
        Guard::session($this->app, $request);
        if (!$this->kindle()->saveEmail(Guard::string($request->json(), 'email', 320))) {
            throw new HttpError(400, 'invalid_kindle_email');
        }
        return $this->saved();
    }

    public function clearEmail(Request $request): Response
    {
        Guard::session($this->app, $request);
        $this->kindle()->clearEmail();
        return $this->saved();
    }

    public function saveSmtp(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $data = $request->json();
        $port = $data['port'] ?? null;
        if (is_string($port) && preg_match('/^\s*\d{1,5}\s*$/', $port) === 1) {
            $port = (int) $port;
        }
        $saved = is_int($port) && $this->kindle()->saveSmtp(
            Guard::string($data, 'sender', 320),
            Guard::string($data, 'host', 253),
            $port,
            Guard::string($data, 'username', 320),
            is_string($data['password'] ?? null) ? Guard::string($data, 'password', 1024) : '',
            Guard::libraryKey($this->app, $session)->publicKey,
        );
        if (!$saved) {
            throw new HttpError(400, 'invalid_smtp');
        }
        return $this->saved();
    }

    public function clearSmtp(Request $request): Response
    {
        Guard::session($this->app, $request);
        $this->kindle()->clearSmtp();
        return $this->saved();
    }

    private function saved(): Response
    {
        return Response::json(['kindle' => $this->kindle()->status()]);
    }

    /**
     * Readies one book (its prepared EPUB, made current when needed) and says
     * whether it fits: "ready" with flushFirst when the e-mail being filled
     * must go first, "too_large" when the book alone is over the limit, or
     * "preparation_failed".
     */
    public function prepare(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $data = $request->json();
        $bookId = self::bookId($data['id'] ?? null);
        $pending = self::bookIds($data['pending'] ?? [], MessageLimits::MAX_FILES);
        $books = new Books($this->app->pdo());
        if ($books->get($bookId) === null) {
            throw new HttpError(404, 'book_not_found');
        }
        try {
            $book = $this->editor()->export($bookId, Guard::libraryKey($this->app, $session));
        } catch (\Throwable $error) {
            // A PHP extension that is off fails every book alike: the page names it instead.
            $missing = PhpEnvironment::error($error);
            if ($missing !== null) {
                throw $missing;
            }
            error_log('[Foliore] Kindle: could not prepare ' . $bookId . ': ' . $error->getMessage());
            return Response::json(['outcome' => 'preparation_failed', 'flushFirst' => false]);
        }
        $size = $this->preparedSize($book);
        $limits = MessageLimits::smtp();
        if ($size === null || $size === 0) {
            return Response::json(['outcome' => 'preparation_failed', 'flushFirst' => false]);
        }
        if (!$limits->accepts([$size])) {
            return Response::json(['outcome' => 'too_large', 'flushFirst' => false]);
        }
        $sizes = [];
        foreach (array_diff($pending, [$bookId]) as $id) {
            $item = $books->get($id);
            $sizes[] = $item === null ? 0 : ($this->preparedSize($item) ?? 0);
        }
        $flushFirst = $sizes !== [] && !$limits->accepts([...$sizes, $size]);
        return Response::json(['outcome' => 'ready', 'flushFirst' => $flushFirst]);
    }

    /** Sends one e-mail with the given books, prepared by kindle/prepare. */
    public function send(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $ids = self::bookIds($request->json()['ids'] ?? null, MessageLimits::MAX_FILES);
        if ($ids === []) {
            throw new HttpError(400, 'invalid_field', 'ids must list books.', ['field' => 'ids']);
        }
        $key = Guard::libraryKey($this->app, $session);
        $credentials = $this->kindle()->credentials($key);
        if ($credentials === null) {
            throw new HttpError(409, 'kindle_not_configured');
        }
        // A message on its way should finish even if the browser goes away.
        if (function_exists('ignore_user_abort')) {
            ignore_user_abort(true);
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }

        $books = new Books($this->app->pdo());
        $blobs = new BlobStore($this->app->pdo(), $this->app->libraryDir());
        $temp = new TempFiles($this->app->libraryDir());
        $editor = $this->editor();
        $attachments = [];
        $names = [];
        try {
            foreach ($ids as $id) {
                try {
                    $book = $editor->ensurePrepared($id, $key);
                    $path = $temp->create('.epub');
                    $blobs->readToFile((string) $book['book']['preparedFilePath'], $key, $path);
                } catch (\Throwable $error) {
                    if ($error instanceof HttpError && $error->errorCode === 'book_not_found') {
                        throw $error;
                    }
                    $missing = PhpEnvironment::error($error);
                    if ($missing !== null) {
                        throw $missing;
                    }
                    error_log('[Foliore] Kindle: could not prepare ' . $id . ': ' . $error->getMessage());
                    return Response::json(['result' => (new SendResult(SendResult::FAILED, 'prepare'))->toArray()]);
                }
                $name = PreparedEpub::exportFileName($book['metadata']['title'], $book['metadata']['authors']);
                $base = substr($name, 0, -5);
                for ($suffix = 2; isset($names[strtolower($name)]); $suffix++) {
                    $name = $base . ' (' . $suffix . ').epub';
                }
                $names[strtolower($name)] = true;
                $attachments[] = ['path' => $path, 'name' => $name];
            }
            $texts = $this->texts();
            $subject = count($attachments) === 1
                ? str_replace('{name}', substr($attachments[0]['name'], 0, -5), $texts['subject'])
                : str_replace('{count}', (string) count($attachments), $texts['batchSubject']);
            $result = ($this->app->smtpClient ?? new SmtpClient())->send($credentials, $subject, $texts['body'], $attachments, $this->app->now());
            if ($result->result !== SendResult::SENT) {
                error_log('[Foliore] Kindle: ' . $result->result . ' (' . ($result->reason ?? '-') . ') ' . ($result->detail ?? ''));
            }
            return Response::json(['result' => $result->toArray()]);
        } finally {
            $temp->cleanUp();
        }
    }

    private function kindle(): KindleSettings
    {
        return new KindleSettings($this->app->settings());
    }

    /** The e-mail's subject and text in the library's language. @return array{subject: string, batchSubject: string, body: string} */
    private function texts(): array
    {
        $language = (string) $this->app->settings()->get('language', 'en');
        $texts = ['subject' => 'Send to Kindle: {name}', 'batchSubject' => 'Foliore: {count} books', 'body' => 'EPUB prepared by Foliore.'];
        if (!in_array($language, Installer::LANGUAGES, true)) {
            return $texts;
        }
        $strings = json_decode((string) @file_get_contents($this->app->root . '/assets/i18n/' . $language . '.json'), true);
        foreach (['subject' => 'kindle.emailSubject', 'batchSubject' => 'kindle.batchSubject', 'body' => 'kindle.emailBody'] as $name => $key) {
            if (is_array($strings) && is_string($strings[$key] ?? null) && $strings[$key] !== '') {
                $texts[$name] = $strings[$key];
            }
        }
        return $texts;
    }

    private function preparedSize(array $book): ?int
    {
        $prepared = $book['book']['preparedFilePath'] ?? null;
        $info = is_string($prepared) ? (new BlobStore($this->app->pdo(), $this->app->libraryDir()))->info($prepared) : null;
        return $info === null ? null : $info['size'];
    }

    private function editor(): Editor
    {
        $pdo = $this->app->pdo();
        return new Editor(
            $pdo,
            new BlobStore($pdo, $this->app->libraryDir()),
            new Books($pdo),
            new TempFiles($this->app->libraryDir()),
            (string) $this->app->settings()->get('device_id', 'web'),
            $this->app->now(),
        );
    }

    private static function bookId(mixed $value): string
    {
        if (!is_string($value) || preg_match('/^[A-Za-z0-9._-]{1,64}$/', $value) !== 1) {
            throw new HttpError(404, 'book_not_found');
        }
        return $value;
    }

    /** @return list<string> */
    private static function bookIds(mixed $value, int $max): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > $max) {
            throw new HttpError(400, 'invalid_field', 'Expected a list of books.', ['field' => 'ids']);
        }
        return array_values(array_unique(array_map(self::bookId(...), $value)));
    }
}
