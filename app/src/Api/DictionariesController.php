<?php

declare(strict_types=1);

namespace Foliore\Api;

use Foliore\App;
use Foliore\Dictionary\Catalog;
use Foliore\Dictionary\Dictionaries;
use Foliore\Dictionary\DictionaryError;
use Foliore\Http\HttpError;
use Foliore\Http\Request;
use Foliore\Http\Response;
use Foliore\Update\GitHub;
use Foliore\Update\UpdateError;

/**
 * The reader's dictionaries (docs/dictionaries.md): Settings › Dictionaries,
 * where administrators add or remove the languages of words, each with the
 * languages of its definitions they tick; the lookup of a word for the
 * reader; and the files a device (Foliore for Kindle) takes for KOReader.
 *
 * A language of words added means one dictionary for each language of the
 * definitions ticked (fr-pt and fr-en for French with Portuguese and
 * English). The page asks for each with dictionaries/install, which runs in
 * the background: a large one takes a minute or two. The languages of the
 * definitions "chosen" follow what is ticked: they are what a language added
 * brings at first (from Settings or the reader), and the order of the
 * reader's tabs.
 */
final class DictionariesController
{
    private const DEFINITIONS_KEY = 'dictionaries.definitions';
    /** The languages of definitions the catalog has: Foliore's own languages. */
    public const DEFINITIONS = ['en', 'pt', 'es', 'fr', 'de', 'it', 'ja', 'zh'];

    public function __construct(private readonly App $app)
    {
    }

    /** GET dictionaries[&catalog=1]: what is here, and for administrators what can be added. */
    public function show(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $admin = $session['account']->isAdmin();
        $catalog = null;
        $error = null;
        if ($admin && ($request->query['catalog'] ?? '') === '1') {
            try {
                $catalog = $this->catalog()->list($this->app->now(), ($request->query['refresh'] ?? '') === '1');
            } catch (DictionaryError | UpdateError $failure) {
                $error = $failure instanceof DictionaryError ? $failure->errorCode : 'dictionaries_unreachable';
            }
        }
        return Response::json($this->describe($admin, $catalog, $error));
    }

    /** POST dictionaries/definitions { definitions: ["pt", "en"] }: the languages of the definitions, in order. */
    public function definitions(Request $request): Response
    {
        Guard::admin($this->app, $request);
        $list = $request->json()['definitions'] ?? null;
        if (!is_array($list) || count($list) > count(self::DEFINITIONS)) {
            throw new HttpError(400, 'invalid_field', 'Field definitions must be a list of languages.', ['field' => 'definitions']);
        }
        $clean = [];
        foreach ($list as $language) {
            if (!is_string($language) || !in_array($language, self::DEFINITIONS, true)) {
                throw new HttpError(400, 'invalid_field', 'Field definitions must be a list of languages.', ['field' => 'definitions']);
            }
            if (!in_array($language, $clean, true)) {
                $clean[] = $language;
            }
        }
        $this->app->instanceSettings()->set(self::DEFINITIONS_KEY, json_encode($clean, JSON_THROW_ON_ERROR));
        return Response::json($this->describe(true, $this->catalog()->list($this->app->now()), null));
    }

    /** POST dictionaries/install { id }: downloads one dictionary of the catalog (again, for a newer one). */
    public function install(Request $request): Response
    {
        Guard::admin($this->app, $request);
        $id = Guard::string($request->json(), 'id', 64);
        @set_time_limit(0);
        try {
            $entry = $this->catalog()->find($id, $this->app->now());
            if ($entry === null) {
                throw new HttpError(404, 'dictionary_not_found', "The list of dictionaries has no $id.");
            }
            Dictionaries::of($this->app)->install($entry, new GitHub($this->app->updateFetch), $this->app->now());
            $this->follow($entry['definitions'], null);
        } catch (DictionaryError $error) {
            throw new HttpError($error->status, $error->errorCode, $error->getMessage());
        } catch (UpdateError $error) {
            throw new HttpError(502, 'dictionaries_unreachable', $error->getMessage());
        }
        return Response::json($this->describe(true, $this->catalog()->list($this->app->now()), null));
    }

    /** POST dictionaries/remove { id } */
    public function remove(Request $request): Response
    {
        Guard::admin($this->app, $request);
        $id = Guard::string($request->json(), 'id', 64);
        try {
            $dictionaries = Dictionaries::of($this->app);
            $gone = $dictionaries->installed()[$id]['definitions'] ?? null;
            $dictionaries->remove($id);
            $this->follow(null, $gone);
        } catch (DictionaryError $error) {
            throw new HttpError($error->status, $error->errorCode, $error->getMessage());
        }
        return Response::json($this->describe(true, null, null));
    }

    /**
     * GET dictionary/lookup?word=&lang=: the word's definitions, first in the
     * dictionaries of the book's language (BCP 47). When there are none of
     * that language, "missing" says which one could be added, and its size.
     */
    public function lookup(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $word = $request->query['word'] ?? '';
        $language = $request->query['lang'] ?? '';
        if (!is_string($word) || !is_string($language) || strlen($word) > 400 || strlen($language) > 35) {
            throw new HttpError(400, 'invalid_field', 'Field word must be a word.', ['field' => 'word']);
        }
        $dictionaries = Dictionaries::of($this->app);
        try {
            $found = $dictionaries->lookup($word, $language !== '' ? $language : null, $this->order());
        } catch (DictionaryError $error) {
            throw new HttpError($error->status, $error->errorCode, $error->getMessage());
        }
        $installed = $dictionaries->installed();
        $missing = null;
        $base = strtolower(explode('-', $language)[0]);
        if ($base !== '' && Dictionaries::wordsFor($language, array_values(array_unique(array_column($installed, 'words')))) === []) {
            $missing = $this->missing($base, $session['account']->isAdmin());
        }
        $response = Response::json($found + ['missing' => $missing]);
        $response->headers['Cache-Control'] = 'private, no-store';
        return $response;
    }

    /** GET device/dictionaries: the dictionaries a device keeps for KOReader, with their files. */
    public function deviceList(Request $request): Response
    {
        Guard::session($this->app, $request);
        $dictionaries = Dictionaries::of($this->app);
        $list = [];
        foreach ($dictionaries->installed() as $id => $meta) {
            $list[] = [
                'id' => $id,
                'words' => $meta['words'],
                'definitions' => $meta['definitions'],
                'name' => $meta['name'],
                'version' => substr((string) $meta['sha256'], 0, 24),
                'files' => $dictionaries->files($id),
            ];
        }
        return Response::json(['dictionaries' => $list, 'definitions' => $this->order()]);
    }

    /** GET device/dictionary-file?id=&file=: one of those files, as it is. */
    public function deviceFile(Request $request): Response
    {
        Guard::session($this->app, $request);
        $id = $request->query['id'] ?? '';
        $name = $request->query['file'] ?? '';
        $dictionaries = Dictionaries::of($this->app);
        $path = is_string($id) && is_string($name) ? $dictionaries->file($id, $name) : null;
        if ($path === null) {
            throw new HttpError(404, 'dictionary_not_found');
        }
        $meta = $dictionaries->installed()[$id] ?? [];
        $etag = '"' . substr(hash('sha256', ($meta['sha256'] ?? '') . "\n" . $name), 0, 24) . '"';
        $sent = trim((string) $request->header('If-None-Match'));
        if ($sent === $etag || $sent === 'W/' . $etag) {
            $response = new Response(304, '', 'application/octet-stream');
            $response->headers['ETag'] = $etag;
            return $response;
        }
        $size = (int) filesize($path);
        $response = Response::stream(static function (callable $write) use ($path): void {
            $file = @fopen($path, 'rb');
            if ($file === false) {
                return;
            }
            while (!feof($file)) {
                $chunk = fread($file, 1 << 16);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $write($chunk);
            }
            fclose($file);
        }, 'application/octet-stream', null, $size);
        $response->headers['ETag'] = $etag;
        $response->headers['Cache-Control'] = 'private, no-store';
        return $response;
    }

    /**
     * The languages of the definitions chosen in Settings, in order. Until an
     * administrator chooses, the first administrator's language and English.
     *
     * @return list<string>
     */
    public function chosen(): array
    {
        $saved = json_decode((string) $this->app->instanceSettings()->get(self::DEFINITIONS_KEY, ''), true);
        if (is_array($saved)) {
            return array_values(array_filter($saved, static fn ($code): bool => is_string($code) && in_array($code, self::DEFINITIONS, true)));
        }
        $first = self::base((string) $this->app->instanceSettings()->get('language', 'en'));
        return array_values(array_unique(array_filter([$first, 'en'], static fn (string $code): bool => in_array($code, self::DEFINITIONS, true))));
    }

    /**
     * The definitions chosen follow what administrators tick: a language of
     * the definitions added joins them (after the others), and one whose last
     * dictionary went leaves them; with no dictionary left, or none of them
     * left, they stay as they were.
     */
    private function follow(?string $added, ?string $removed): void
    {
        $chosen = $this->chosen();
        $next = $chosen;
        if ($added !== null && in_array($added, self::DEFINITIONS, true) && !in_array($added, $next, true)) {
            $next[] = $added;
        }
        $here = array_column(Dictionaries::of($this->app)->installed(), 'definitions');
        if ($removed !== null && $here !== [] && !in_array($removed, $here, true)) {
            $left = array_values(array_filter($next, static fn (string $code): bool => $code !== $removed));
            if ($left !== []) {
                $next = $left;
            }
        }
        if ($next !== $chosen) {
            $this->app->instanceSettings()->set(self::DEFINITIONS_KEY, json_encode($next, JSON_THROW_ON_ERROR));
        }
    }

    /**
     * The order of the definitions for this reader: the language of their
     * Foliore first, then the others chosen.
     *
     * @return list<string>
     */
    private function order(): array
    {
        $own = self::base((string) $this->app->settings()->get('language', 'en'));
        return array_values(array_unique([$own, ...$this->chosen()]));
    }

    private static function base(string $language): string
    {
        return strtolower(explode('-', $language)[0]);
    }

    /**
     * The dictionaries that $words would bring, from the catalog already saved
     * (a lookup never waits for GitHub), or null when it has none.
     *
     * @return array{words: string, size: int, ids: list<string>, admin: bool}|null
     */
    private function missing(string $words, bool $admin): ?array
    {
        $catalog = (new Catalog($this->app->instanceSettings(), new GitHub($this->app->updateFetch)))->saved() ?? [];
        $chosen = $this->chosen();
        $all = array_values(array_filter($catalog, static fn (array $entry): bool => Dictionaries::wordsFor($words, [$entry['words']]) !== []));
        // As when it is added in Settings: the definitions chosen it has, else English, else its biggest.
        $picked = array_values(array_filter($all, static fn (array $entry): bool => in_array($entry['definitions'], $chosen, true)));
        if ($picked === []) {
            $picked = array_values(array_filter($all, static fn (array $entry): bool => $entry['definitions'] === 'en'));
        }
        if ($picked === [] && $all !== []) {
            usort($all, static fn (array $a, array $b): int => $b['bytes'] <=> $a['bytes']);
            $picked = [$all[0]];
        }
        return ['words' => $words, 'size' => array_sum(array_column($picked, 'size')), 'ids' => array_column($picked, 'id'), 'admin' => $admin];
    }

    /**
     * @param list<array<string, mixed>>|null $catalog
     * @return array<string, mixed>
     */
    private function describe(bool $admin, ?array $catalog, ?string $error): array
    {
        $installed = [];
        $newer = [];
        foreach ($catalog ?? [] as $entry) {
            $newer[$entry['id']] = $entry['sha256'];
        }
        foreach (Dictionaries::of($this->app)->installed() as $id => $meta) {
            $installed[] = [
                'id' => $id,
                'words' => $meta['words'],
                'definitions' => $meta['definitions'],
                'name' => $meta['name'],
                'entries' => $meta['entries'],
                'bytes' => $meta['bytes'],
                'date' => $meta['date'],
                'update' => isset($newer[$id]) && $newer[$id] !== $meta['sha256'],
            ];
        }
        $available = null;
        if ($admin && $catalog !== null) {
            $available = array_map(static fn (array $entry): array => [
                'id' => $entry['id'],
                'words' => $entry['words'],
                'definitions' => $entry['definitions'],
                'entries' => $entry['entries'],
                'bytes' => $entry['bytes'],
                'size' => $entry['size'],
            ], $catalog);
        }
        return [
            'installed' => $installed,
            'definitions' => $this->chosen(),
            'catalog' => $available,
            'catalogError' => $error,
            'admin' => $admin,
        ];
    }

    private function catalog(): Catalog
    {
        return new Catalog($this->app->instanceSettings(), new GitHub($this->app->updateFetch));
    }
}
