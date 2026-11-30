<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\Ai\CoverDownload;
use Foliore\Ai\CoverPrompts;
use Foliore\App;
use Foliore\Security\Sessions;
use Foliore\Storage\Database;
use Foliore\Storage\Settings;

/**
 * The AI features with an OpenAI API key, against a fake OpenAI: the key is
 * sealed, requests carry the app's instructions, answers become a preview or
 * covers, failures are explained, found covers are checked before use, and a
 * generated cover becomes the series' visual reference.
 */
final class AiTest extends TestCase
{
    private int $now = 1_800_000_000;
    private string $root = '';
    /** @var list<array{url: string, apiKey: string, body: array}> */
    private array $sent = [];
    /** @var list<array{status: int, body: string}> */
    private array $answers = [];

    public function testKeyIsSealedAndRequired(): void
    {
        [$app, $cookies, $csrf] = $this->installed();
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub());
        $call = fn (string $method, string $route, ?array $body = null) => $this->request($app, $method, $route, $body, $cookies, $method === 'POST' ? $csrf : []);

        $this->assertSame(['hasApiKey' => false], self::body($call('GET', 'ai'))['ai']);
        $this->assertSame('ai_not_configured', self::errorCode($call('POST', 'ai/metadata', ['id' => $bookId, 'metadata' => ['title' => 'Book'], 'prompt' => 'Fill.'])));
        $this->assertSame('invalid_api_key', self::errorCode($call('POST', 'ai/key', ['apiKey' => 'with spaces in it'])));
        $saved = self::body($call('POST', 'ai/key', ['apiKey' => '  sk-proj-secret-0123456789  ']));
        $this->assertSame(['hasApiKey' => true], $saved['ai']);
        $this->assertSame('off', $saved['settingsSync'], 'without Drive, nothing travels');
        $stored = (string) (new Settings(Database::open($app->config()->databasePath())))->get('ai.openai.apiKey');
        $this->assertFalse(str_contains($stored, 'sk-proj'), 'the key is sealed');

        $this->answers[] = ['status' => 200, 'body' => self::answer(['title' => 'Book', 'subtitle' => null, 'authors' => [], 'sortAuthor' => null,
            'language' => null, 'publisher' => null, 'publishedDate' => null, 'description' => null, 'tags' => [], 'isbn' => null,
            'seriesName' => null, 'seriesIndex' => null])];
        $this->assertSame(200, $call('POST', 'ai/metadata', ['id' => $bookId, 'metadata' => ['title' => 'Book'], 'prompt' => 'Fill.'])->status);
        $this->assertSame('sk-proj-secret-0123456789', $this->sent[0]['apiKey']);

        $this->assertSame(['hasApiKey' => false], self::body($call('POST', 'ai/key-clear', []))['ai']);
        $this->assertSame('ai_not_configured', self::errorCode($call('POST', 'ai/metadata', ['id' => $bookId, 'metadata' => ['title' => 'Book'], 'prompt' => 'Fill.'])));
    }

    public function testMetadataPreviewFollowsTheApp(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub());
        $draft = ['title' => 'Dom Casmurro', 'authors' => ['Machado de Assis'], 'language' => 'pt-BR', 'isbn' => null,
            'identifiers' => ['uuid' => 'abc', 'isbn' => 'ISBN 978-85-359-0277-8'], 'description' => 'Bentinho.'];
        $this->answers[] = ['status' => 200, 'body' => self::answer([
            'title' => 'Dom Casmurro', 'subtitle' => null, 'authors' => [' Machado de Assis '], 'sortAuthor' => 'Assis, Machado de',
            'language' => 'pt', 'publisher' => 'Penguin-Companhia', 'publishedDate' => 'Published in 1899, Rio', 'description' => 'Um romance.',
            'tags' => ['Romance', 'romance', 'Clássicos'], 'isbn' => null, 'seriesName' => null, 'seriesIndex' => null,
        ], true)];
        $preview = self::body($call('POST', 'ai/metadata', ['id' => $bookId, 'metadata' => $draft, 'prompt' => 'Fill in the details.']))['preview'];
        $this->assertSame('1899', $preview['publishedDate']);
        $this->assertSame(['Romance', 'Clássicos'], $preview['tags']);
        $this->assertSame(['Machado de Assis'], $preview['authors']);
        $this->assertSame('9788535902778', $preview['isbn'], 'an ISBN from the identifiers');
        $this->assertSame('pt', $preview['language']);

        $request = $this->sent[0];
        $this->assertSame('https://api.openai.com/v1/responses', $request['url']);
        $this->assertSame('gpt-5.5', $request['body']['model']);
        $this->assertSame([['type' => 'web_search']], $request['body']['tools']);
        $this->assertSame('json_schema', $request['body']['text']['format']['type']);
        $this->assertSame('foliore_metadata', $request['body']['text']['format']['name']);
        $text = $request['body']['input'][0]['content'][0]['text'];
        $this->assertTrue(str_starts_with($text, "Fill in the details.\n\nCurrent EPUB metadata:\nTitle: Dom Casmurro\n"));
        $this->assertTrue(str_contains($text, "ISBN candidates from identifiers: 9788535902778\n"));

        // Failures are explained, with OpenAI's own words when there are no better ones.
        $failures = [
            [429, '{"error":{"code":"insufficient_quota","message":"You exceeded your current quota."}}', 'ai_quota'],
            [429, '{"error":{"code":"rate_limit_exceeded","message":"Slow down."}}', 'ai_rate_limited'],
            [401, '{"error":{"code":"invalid_api_key","message":"Incorrect API key provided."}}', 'ai_key_rejected'],
            [400, '{"error":{"message":"Unsupported parameter: reasoning.effort."}}', 'ai_request_failed'],
        ];
        foreach ($failures as [$status, $body, $code]) {
            $this->answers[] = ['status' => $status, 'body' => $body];
            $response = $call('POST', 'ai/metadata', ['id' => $bookId, 'metadata' => $draft, 'prompt' => 'Fill.']);
            $this->assertSame($code, self::errorCode($response));
        }
        $this->assertSame('Unsupported parameter: reasoning.effort.', self::body($response)['error']['detail']);
    }

    public function testFoundCoversAreCheckedBeforeUse(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub());
        $draft = ['title' => 'A Test Book', 'authors' => ['Ada Lovelace']];
        $this->answers[] = ['status' => 200, 'body' => self::answer(['covers' => [
            ['imageUrl' => 'https://images.example.org/cover.jpg', 'pageUrl' => 'https://example.org/book', 'source' => 'Example', 'edition' => '2020'],
            ['imageUrl' => 'https://images.example.org/cover.jpg', 'pageUrl' => null, 'source' => null, 'edition' => null],
            ['imageUrl' => 'http://insecure.example.org/cover.jpg', 'pageUrl' => null, 'source' => null, 'edition' => null],
            ['imageUrl' => 'https://images.example.org/wide.jpg', 'pageUrl' => null, 'source' => null, 'edition' => null],
        ]])];
        $found = self::body($call('POST', 'ai/find-covers', ['id' => $bookId, 'metadata' => $draft]))['found'];
        $this->assertSame([
            ['imageUrl' => 'https://images.example.org/cover.jpg', 'pageUrl' => 'https://example.org/book', 'label' => 'Example · 2020'],
            ['imageUrl' => 'https://images.example.org/wide.jpg', 'pageUrl' => null, 'label' => 'images.example.org'],
        ], $found);
        $this->assertSame('foliore_cover_search', $this->sent[0]['body']['text']['format']['name']);

        $images = ['https://images.example.org/cover.jpg' => self::jpeg(600, 900, [10, 20, 30]), 'https://images.example.org/wide.jpg' => self::jpeg(900, 600, [10, 20, 30])];
        $asked = [];
        $app->aiImageFetch = static function (string $url) use ($images, &$asked): ?string {
            $asked[] = $url;
            return $images[$url] ?? null;
        };
        $kept = self::body($call('POST', 'ai/fetch-cover', ['id' => $bookId, 'imageUrl' => 'https://images.example.org/cover.jpg']))['candidate'];
        $this->assertSame(['width' => 600, 'height' => 900], ['width' => $kept['width'], 'height' => $kept['height']]);
        $this->assertSame(null, self::body($call('POST', 'ai/fetch-cover', ['id' => $bookId, 'imageUrl' => 'https://images.example.org/wide.jpg']))['candidate'], 'not a cover shape');
        $this->assertSame(null, self::body($call('POST', 'ai/fetch-cover', ['id' => $bookId, 'imageUrl' => 'https://192.168.1.10/cover.jpg']))['candidate']);
        $this->assertSame(['https://images.example.org/cover.jpg', 'https://images.example.org/wide.jpg'], $asked, 'private addresses are never asked for');

        $image = $this->request($app, 'GET', 'ai/candidate', null, $cookies, [], '203.0.113.7', ['book' => $bookId, 'id' => $kept['id']]);
        $this->assertSame(200, $image->status);
        $this->assertSame($images['https://images.example.org/cover.jpg'], $image->body);
        $this->assertSame(404, $this->request($app, 'GET', 'ai/candidate', null, $cookies, [], '203.0.113.7', ['book' => $bookId, 'id' => str_repeat('0', 32)])->status);

        $book = self::body($call('POST', 'ai/use-cover', ['id' => $bookId, 'candidate' => $kept['id']]))['book'];
        $this->assertTrue($book['coverFull'] !== null);
        $this->assertSame([], (new CoverPrompts(new Settings(Database::open($app->config()->databasePath()))))->all(), 'a found cover is not a prompt');
    }

    public function testGeneratedCoverBecomesTheSeriesReference(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $first = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'Volume One', 'identifier' => 'urn:uuid:one']));
        $second = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'Volume Two', 'identifier' => 'urn:uuid:two', 'text' => 'Another text.']));
        foreach ([[$first, 'Volume One', '1'], [$second, 'Volume Two', '2']] as [$id, $title, $index]) {
            $this->assertSame(200, $call('POST', 'books/update', ['id' => $id, 'metadata' => ['title' => $title, 'authors' => ['Ada Lovelace'],
                'seriesName' => 'The Saga', 'seriesIndex' => $index]])->status);
        }
        $this->assertSame(['reference' => null], self::body($call('POST', 'ai/reference', ['id' => $first, 'seriesName' => 'The Saga'])));

        $this->answers[] = ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(512, 768, [90, 30, 30]))]]])];
        $draft = ['title' => 'Volume One', 'authors' => ['Ada Lovelace'], 'seriesName' => 'The Saga', 'description' => 'A quiet start.'];
        $candidate = self::body($call('POST', 'ai/generate-cover', ['id' => $first, 'metadata' => $draft, 'prompt' => 'Make two covers.',
            'style' => 'Minimalist, quiet editorial style.']))['candidate'];
        $request = $this->sent[0];
        $this->assertSame('https://api.openai.com/v1/images/generations', $request['url']);
        $this->assertSame(['model' => 'gpt-image-1.5', 'size' => '1024x1536', 'n' => 1], array_intersect_key($request['body'], ['model' => 1, 'size' => 1, 'n' => 1]));
        $this->assertTrue(str_contains($request['body']['prompt'], "Target style for this option: Minimalist, quiet editorial style.\n"));
        $this->assertFalse(str_contains($request['body']['prompt'], 'Series visual reference'));

        $this->now += 5;
        $this->assertSame(200, $call('POST', 'ai/use-cover', ['id' => $first, 'candidate' => $candidate['id']])->status);
        $records = (new CoverPrompts(new Settings(Database::open($app->config()->databasePath()))))->all();
        $this->assertSame(1, count($records));
        $this->assertSame(['bookId' => $first, 'title' => 'Volume One', 'seriesName' => 'The Saga', 'style' => 'Minimalist, quiet editorial style.'],
            ['bookId' => $records[0]->get('bookId'), 'title' => $records[0]->get('title'), 'seriesName' => $records[0]->get('seriesName'), 'style' => $records[0]->get('style')]);
        $this->assertTrue(str_starts_with((string) $records[0], '{"id":"' . $first . '-'), (string) $records[0]);
        $this->assertTrue(str_contains((string) $records[0], '"seriesIndex":1.0,"coverImagePath":null,'), 'fields the app requires are always there');

        // The next book of the series follows that look.
        $this->assertSame(['reference' => ['bookId' => $first, 'title' => 'Volume One']], self::body($call('POST', 'ai/reference', ['id' => $second, 'seriesName' => 'the saga'])));
        $this->answers[] = ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(512, 768, [30, 30, 90]))]]])];
        $next = self::body($call('POST', 'ai/generate-cover', ['id' => $second, 'metadata' => ['title' => 'Volume Two', 'seriesName' => 'The Saga'],
            'prompt' => 'Make two covers.', 'style' => 'Atmospheric.']))['candidate'];
        $this->assertTrue(str_contains($this->sent[1]['body']['prompt'], "Series visual reference to follow in spirit, without copying:\nReference book: Volume One\n"));
        $this->now += 5;
        $this->assertSame(200, $call('POST', 'ai/use-cover', ['id' => $second, 'candidate' => $next['id']])->status);
        $records = (new CoverPrompts(new Settings(Database::open($app->config()->databasePath()))))->all();
        $this->assertSame($first, $records[1]->get('referenceBookId'));
        $this->assertSame('ai_cover_expired', self::errorCode($call('POST', 'ai/use-cover', ['id' => $first, 'candidate' => $next['id']])), 'a cover belongs to its book');
    }

    public function testCoverDownloadsOnlyGoToPublicAddresses(): void
    {
        foreach ([
            'https://covers.example.org/a.jpg' => true, 'https://93.184.216.34/a.jpg' => true, 'https://example.org:443/a.jpg' => true,
            'http://covers.example.org/a.jpg' => false, 'https://example.org:8443/a.jpg' => false, 'https://user@example.org/a.jpg' => false,
            'https://localhost/a.jpg' => false, 'https://intranet/a.jpg' => false, 'https://127.0.0.1/a.jpg' => false, 'https://10.1.2.3/a.jpg' => false,
            'https://172.16.0.1/a.jpg' => false, 'https://192.168.0.1/a.jpg' => false, 'https://169.254.169.254/a.jpg' => false,
            'https://100.64.0.1/a.jpg' => false, 'https://0.0.0.0/a.jpg' => false, 'https://[::1]/a.jpg' => false, 'ftp://example.org/a.jpg' => false,
        ] as $url => $allowed) {
            $this->assertSame($allowed, CoverDownload::allowedAddress($url), $url);
        }
    }

    /** A Responses API answer whose message is the JSON payload (in a code fence when asked). */
    private static function answer(array $payload, bool $fenced = false): string
    {
        $text = json_encode($payload, JSON_UNESCAPED_UNICODE);
        return (string) json_encode(['id' => 'resp_1', 'output' => [
            ['type' => 'reasoning', 'content' => [['type' => 'output_text', 'text' => 'thinking']]],
            ['type' => 'message', 'content' => [['type' => 'output_text', 'text' => $fenced ? "```json\n$text\n```" : $text]]],
        ]], JSON_UNESCAPED_UNICODE);
    }

    /** @return array{0: App, 1: array<string, string>, 2: array<string, string>, 3: \Closure} */
    private function withKey(): array
    {
        [$app, $cookies, $csrf] = $this->installed();
        $call = fn (string $method, string $route, ?array $body = null) => $this->request($app, $method, $route, $body, $cookies, $method === 'POST' ? $csrf : []);
        $this->assertSame(200, $call('POST', 'ai/key', ['apiKey' => 'sk-test-0123456789'])->status);
        return [$app, $cookies, $csrf, $call];
    }

    /** @return array{0: App, 1: array<string, string>, 2: array<string, string>} */
    private function installed(): array
    {
        $this->root = $this->temporarySite();
        @mkdir($this->root . '/assets');
        symlink(dirname(__DIR__) . '/assets/i18n', $this->root . '/assets/i18n');
        $app = new App($this->root, fn (): int => $this->now);
        $app->openAiPost = function (string $url, string $apiKey, string $body, int $maxBytes): array {
            $this->sent[] = ['url' => $url, 'apiKey' => $apiKey, 'body' => json_decode($body, true)];
            return array_shift($this->answers) ?? ['status' => 500, 'body' => '{"error":{"message":"No answer prepared"}}'];
        };
        $app->aiImageFetch = static fn (string $url): ?string => null;
        $response = $this->request($app, 'POST', 'install/finish', [
            'password' => 'correct horse battery', 'passwordConfirm' => 'correct horse battery', 'dataDir' => '', 'language' => 'en', 'theme' => 'system',
        ]);
        $this->assertSame(200, $response->status, $response->body);
        return [$app, [Sessions::COOKIE => (string) self::cookieValue($response, Sessions::COOKIE)], ['X-Foliore-CSRF' => self::body($response)['csrf']]];
    }

    private function upload(App $app, array $cookies, array $csrf, string $path): string
    {
        $bytes = (string) file_get_contents($path);
        $start = $this->request($app, 'POST', 'uploads/start', ['name' => 'book.epub', 'size' => strlen($bytes)], $cookies, $csrf);
        $id = self::body($start)['id'];
        $part = $this->rawRequest($app, 'POST', ['api' => 'uploads/part', 'id' => $id, 'offset' => '0'], $bytes, $cookies, $csrf);
        $this->assertSame(200, $part->status, $part->body);
        $finish = $this->request($app, 'POST', 'uploads/finish', ['id' => $id], $cookies, $csrf);
        $this->assertSame(200, $finish->status, $finish->body);
        return self::body($finish)['result']['bookId'];
    }
}
