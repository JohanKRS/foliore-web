<?php

declare(strict_types=1);

namespace Foliore\Api;

use Foliore\Ai\AiFailure;
use Foliore\Ai\AiService;
use Foliore\Ai\AiSettings;
use Foliore\Ai\Candidates;
use Foliore\Ai\CoverDownload;
use Foliore\Ai\CoverPrompts;
use Foliore\Ai\MetadataStandard;
use Foliore\Ai\OpenAi;
use Foliore\App;
use Foliore\Http\HttpError;
use Foliore\Http\Request;
use Foliore\Http\Response;
use Foliore\Library\Books;
use Foliore\Metadata\Fields;
use Foliore\Metadata\Languages;
use Foliore\Security\LibraryKey;
use Foliore\Storage\BlobStore;
use Foliore\Epub\EpubArchive;

/**
 * The optional AI features, with the person's own OpenAI API key, as in the
 * app: a preview of a book's details, covers found on the web and new covers
 * drawn in two styles. Each request makes at most one call to OpenAI (they
 * can take a minute); found covers are then downloaded one per request.
 * Nothing changes in the book until the person applies a preview (and saves
 * it) or uses a cover.
 */
final class AiController
{
    /**
     * Books filled in by one request: a request that also checks the web
     * takes longer with every book, and must end before the time limit.
     * More books go in several requests, each carrying the style of the
     * ones before it.
     */
    public const BATCH_BOOKS = 4;
    /** Books already filled in that a request gets as examples of the batch's style. */
    public const BATCH_EXAMPLES = 6;
    /** Titles of the set a series cover is drawn for. */
    public const MAX_SET = 40;

    public function __construct(private readonly App $app)
    {
    }

    public function status(Request $request): Response
    {
        Guard::session($this->app, $request);
        return Response::json(['ai' => $this->settings()->status()]);
    }

    public function saveKey(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $key = Guard::libraryKey($this->app, $session);
        if (!$this->settings()->saveApiKey(Guard::string($request->json(), 'apiKey', 1024), $key->publicKey)) {
            throw new HttpError(400, 'invalid_api_key');
        }
        return $this->saved();
    }

    public function clearKey(Request $request): Response
    {
        Guard::session($this->app, $request);
        $this->settings()->clearApiKey();
        return $this->saved();
    }

    /** Which language tags and the About text are written in: each book's own, or Foliore's. */
    public function saveTextLanguage(Request $request): Response
    {
        Guard::session($this->app, $request);
        if (!$this->settings()->saveTextLanguage(Guard::string($request->json(), 'value', 16))) {
            throw new HttpError(400, 'invalid_field', 'value must be book or app.', ['field' => 'value']);
        }
        return $this->saved();
    }

    /** The book's details as the AI fills and corrects them; the editor shows them before applying. */
    public function metadata(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $data = $request->json();
        $this->requireBook($data['id'] ?? null);
        $draft = $this->draft($data);
        $prompt = $this->prompt($data);
        $service = $this->service(Guard::libraryKey($this->app, $session));
        $language = $this->textLanguage($data);
        $tags = MetadataStandard::libraryTags(new Books($this->app->pdo()));
        return Response::json(['preview' => $this->call(static fn (): array => $service->metadataPreview($draft, $prompt, $language, $tags))]);
    }

    /**
     * Several books filled in together, so a series comes out alike: one
     * request for up to BATCH_BOOKS books, from what each has now. The page
     * shows the previews; nothing is saved until the person applies them.
     */
    public function metadataBatch(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $data = $request->json();
        $ids = $data['ids'] ?? null;
        if (!is_array($ids) || $ids === [] || count($ids) > self::BATCH_BOOKS || !array_is_list($ids)) {
            throw new HttpError(400, 'invalid_field', 'ids must list 1 to ' . self::BATCH_BOOKS . ' books.', ['field' => 'ids']);
        }
        $books = new Books($this->app->pdo());
        $current = [];
        foreach ($ids as $id) {
            $book = is_string($id) && preg_match('/^[A-Za-z0-9._-]{1,64}$/', $id) === 1 ? $books->get($id) : null;
            if ($book === null || $book['book']['trashedAt'] !== null) {
                throw new HttpError(404, 'book_not_found');
            }
            $current[$id] = Fields::sanitize($book['metadata']);
        }
        $examples = [];
        foreach (is_array($data['examples'] ?? null) ? array_slice(array_values($data['examples']), 0, self::BATCH_EXAMPLES) : [] as $example) {
            if (is_array($example)) {
                $clean = Fields::sanitize($example);
                if ($clean['title'] !== '') {
                    $examples[] = $clean;
                }
            }
        }
        $prompt = $this->prompt($data);
        $service = $this->service(Guard::libraryKey($this->app, $session));
        $language = $this->textLanguage($data);
        $tags = MetadataStandard::libraryTags($books);
        $previews = $this->call(static fn (): array => $service->metadataBatchPreview($current, $prompt, $language, $tags, $examples));
        $answer = [];
        foreach ($current as $id => $metadata) {
            $answer[] = ['id' => $id, 'current' => $metadata, 'preview' => $previews[$id] ?? null];
        }
        return Response::json(['books' => $answer]);
    }

    /** Addresses of covers the AI found on the web for this book, to download one by one. */
    public function findCovers(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $data = $request->json();
        $this->requireBook($data['id'] ?? null);
        $draft = $this->draft($data);
        $service = $this->service(Guard::libraryKey($this->app, $session));
        return Response::json(['found' => $this->call(static fn (): array => $service->findCovers($draft))]);
    }

    /** Downloads one found cover and keeps it when it looks like a cover. */
    public function fetchCover(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $data = $request->json();
        $bookId = $this->requireBook($data['id'] ?? null);
        $url = Guard::string($data, 'imageUrl', 2048);
        $bytes = (new CoverDownload($this->app->aiImageFetch))->get($url);
        if ($bytes === null || !AiService::usableCover($bytes)) {
            return Response::json(['candidate' => null]);
        }
        $key = Guard::libraryKey($this->app, $session);
        $id = $this->candidates()->put($bookId, $bytes, $key->publicKey, ['kind' => 'found']);
        return Response::json(['candidate' => ['id' => $id, 'digest' => hash('sha256', $bytes)] + self::size($bytes)]);
    }

    /**
     * One new cover in one style; the browser asks once per option. With a
     * model (a cover kept for another book of the set, or another book's
     * cover as it is), the new cover is drawn as its sibling, so a whole
     * series gets one look.
     */
    public function generateCover(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $data = $request->json();
        $bookId = $this->requireBook($data['id'] ?? null);
        $draft = $this->draft($data);
        $prompt = $this->prompt($data);
        $style = Guard::string($data, 'style', 500);
        $key = Guard::libraryKey($this->app, $session);
        $reference = $this->prompts()->referenceFor($bookId, $draft['seriesName']);
        $model = null;
        if (is_array($data['model'] ?? null)) {
            [$model, $modelReference] = $this->model($data['model'], $key);
            $reference = $modelReference ?? $reference;
        }
        $set = [];
        foreach (is_array($data['set'] ?? null) ? array_slice(array_values($data['set']), 0, self::MAX_SET) : [] as $title) {
            if (is_string($title) && trim($title) !== '') {
                $set[] = mb_substr(trim($title), 0, 300);
            }
        }
        $service = $this->service($key);
        $cover = $this->call(static fn (): array => $service->generateCover($draft, $prompt, $style, $reference, $model, $set));
        if (!AiService::usableCover($cover['bytes'])) {
            throw new HttpError(502, 'ai_request_failed', 'The image is not a usable cover.');
        }
        $id = $this->candidates()->put($bookId, $cover['bytes'], $key->publicKey, [
            'kind' => 'generated', 'prompt' => $cover['prompt'], 'style' => $style, 'reference' => $reference,
        ]);
        return Response::json(['candidate' => ['id' => $id] + self::size($cover['bytes'])]);
    }

    /**
     * The image a series cover is drawn from, and the words it was drawn
     * with when the AI drew it: a cover kept for a book of the set, or a
     * book's cover as it is.
     *
     * @return array{0: string, 1: array{bookId: string, title: string, style: string, prompt: string}|null}
     */
    private function model(array $model, LibraryKey $key): array
    {
        $modelBook = $this->requireBook($model['book'] ?? null);
        $book = (new Books($this->app->pdo()))->get($modelBook);
        $title = (string) ($book['metadata']['title'] ?? '');
        if (is_string($model['candidate'] ?? null)) {
            $kept = $this->candidates()->get($model['candidate'], $modelBook, $key);
            if ($kept === null) {
                throw new HttpError(404, 'ai_cover_expired');
            }
            $meta = $kept['meta'];
            $words = is_string($meta['prompt'] ?? null)
                ? ['bookId' => $modelBook, 'title' => $title, 'style' => is_string($meta['style'] ?? null) ? $meta['style'] : '', 'prompt' => $meta['prompt']]
                : null;
            return [$kept['bytes'], $words];
        }
        $blob = $book['book']['coverImagePath'] ?? null;
        if (!is_string($blob)) {
            throw new HttpError(404, 'not_found');
        }
        $blobs = new BlobStore($this->app->pdo(), $this->app->libraryDir());
        return [$blobs->readString($blob, $key, EpubArchive::ENTRY_BYTES), null];
    }

    /** The series' visual reference the next generated covers follow, if any. */
    public function reference(Request $request): Response
    {
        Guard::session($this->app, $request);
        $data = $request->json();
        $bookId = $this->requireBook($data['id'] ?? null);
        $series = isset($data['seriesName']) && is_string($data['seriesName']) ? mb_substr($data['seriesName'], 0, 500) : null;
        $reference = $this->prompts()->referenceFor($bookId, $series);
        return Response::json(['reference' => $reference === null ? null : ['bookId' => $reference['bookId'], 'title' => $reference['title']]]);
    }

    /** A kept cover, to show among the options. */
    public function candidate(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $bookId = $this->requireBook($request->query['book'] ?? null);
        $kept = $this->candidates()->get((string) ($request->query['id'] ?? ''), $bookId, Guard::libraryKey($this->app, $session));
        $size = $kept === null ? false : @getimagesizefromstring($kept['bytes']);
        if ($kept === null || $size === false) {
            throw new HttpError(404, 'not_found');
        }
        $response = new Response(200, $kept['bytes'], image_type_to_mime_type($size[2]));
        $response->headers['Cache-Control'] = 'private, max-age=3600';
        return $response;
    }

    /**
     * Makes a kept cover the book's cover. A generated one is remembered as
     * the series' visual reference, and travels to the app with the library.
     */
    public function useCover(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $data = $request->json();
        $bookId = $this->requireBook($data['id'] ?? null);
        $key = Guard::libraryKey($this->app, $session);
        $kept = $this->candidates()->get(Guard::string($data, 'candidate', 64), $bookId, $key);
        if ($kept === null) {
            throw new HttpError(404, 'ai_cover_expired');
        }
        $book = LibraryController::editorFor($this->app)->replaceCover($bookId, $kept['bytes'], $key);
        $meta = $kept['meta'];
        if (($meta['kind'] ?? null) === 'generated' && is_string($meta['prompt'] ?? null) && is_string($meta['style'] ?? null)) {
            $metadata = $book['metadata'];
            $this->prompts()->add(
                ['bookId' => $bookId, 'prompt' => $meta['prompt'], 'style' => $meta['style'], 'reference' => is_array($meta['reference'] ?? null) ? $meta['reference'] : null],
                (string) $metadata['title'],
                $metadata['seriesName'] ?? null,
                isset($metadata['seriesIndex']) ? (float) $metadata['seriesIndex'] : null,
                $this->app->nowMillis(),
            );
        }
        return Response::json(['book' => LibraryController::detail($book, new Books($this->app->pdo()))]);
    }

    private function saved(): Response
    {
        return Response::json(['ai' => $this->settings()->status()]);
    }

    private function service(LibraryKey $key): AiService
    {
        $apiKey = $this->settings()->apiKey($key);
        if ($apiKey === null) {
            throw new HttpError(409, 'ai_not_configured');
        }
        if ($this->app->openAiPost === null && !extension_loaded('curl')) {
            throw new HttpError(503, 'ai_needs_curl', 'The AI features need PHP\'s curl extension.');
        }
        return new AiService(new OpenAi($apiKey, $this->app->openAiPost));
    }

    /**
     * Runs one call to OpenAI and turns its failure into an answer the page
     * explains (AiErrorCodes in the app), with OpenAI's own words as detail.
     *
     * @template T
     * @param \Closure(): T $call
     * @return T
     */
    private function call(\Closure $call): mixed
    {
        try {
            return $call();
        } catch (AiFailure $failure) {
            error_log('[Foliore] AI request failed: ' . $failure->reason);
            [$status, $code] = match ($failure->reason) {
                'rate_limited' => [429, 'ai_rate_limited'],
                'key_rejected' => [400, 'ai_key_rejected'],
                'quota' => [402, 'ai_quota'],
                default => [502, 'ai_request_failed'],
            };
            throw new HttpError($status, $code, $failure->detail ?? $code, $failure->detail === null ? [] : ['detail' => $failure->detail]);
        }
    }

    /**
     * The language for tags and the About text: null for each book's own, or
     * the language the page is shown in when the person chose Foliore's.
     */
    private function textLanguage(array $data): ?string
    {
        if ($this->settings()->textLanguage() !== 'app') {
            return null;
        }
        $shown = is_string($data['uiLanguage'] ?? null) ? Languages::code(mb_substr($data['uiLanguage'], 0, 32)) : null;
        return $shown ?? 'en';
    }

    private function draft(array $data): array
    {
        if (!is_array($data['metadata'] ?? null)) {
            throw new HttpError(400, 'invalid_field', 'metadata must be an object.', ['field' => 'metadata']);
        }
        $draft = Fields::sanitize($data['metadata']);
        if ($draft['title'] === '') {
            throw new HttpError(400, 'title_required');
        }
        return $draft;
    }

    private function prompt(array $data): string
    {
        $prompt = trim(Guard::string($data, 'prompt', 8000));
        if ($prompt === '') {
            throw new HttpError(400, 'invalid_field', 'The prompt is empty.', ['field' => 'prompt']);
        }
        return $prompt;
    }

    private function requireBook(mixed $id): string
    {
        if (!is_string($id) || preg_match('/^[A-Za-z0-9._-]{1,64}$/', $id) !== 1 || (new Books($this->app->pdo()))->get($id) === null) {
            throw new HttpError(404, 'book_not_found');
        }
        return $id;
    }

    /** @return array{width: int, height: int} */
    private static function size(string $bytes): array
    {
        $size = @getimagesizefromstring($bytes);
        return ['width' => $size === false ? 0 : (int) $size[0], 'height' => $size === false ? 0 : (int) $size[1]];
    }

    private function settings(): AiSettings
    {
        return new AiSettings($this->app->settings());
    }

    private function prompts(): CoverPrompts
    {
        return new CoverPrompts($this->app->settings());
    }

    private function candidates(): Candidates
    {
        return new Candidates($this->app->libraryDir());
    }
}
