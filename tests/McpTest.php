<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\Ai\MetadataStandard;
use Foliore\App;
use Foliore\Background\Jobs;
use Foliore\Http\Request;
use Foliore\Http\Response;
use Foliore\Security\Sessions;
use Foliore\Storage\Database;

/**
 * The MCP server (index.php?mcp): an account's token made in Settings, the
 * protocol, and the tools an assistant uses on the library, against a fake
 * OpenAI.
 */
final class McpTest extends TestCase
{
    private int $now = 1_800_000_000;
    private string $root = '';
    /** @var list<array{url: string, apiKey: string, body: mixed}> */
    private array $sent = [];
    /** @var list<array{status: int, body: string}> */
    private array $answers = [];
    /** @var array<string, string> what the fake web answers, by address */
    private array $web = [];

    public function testATokenIsAnAccountsAccessForAnAssistantOnly(): void
    {
        [$app, $cookies, $csrf, $call] = $this->installed();
        $this->assertSame(null, self::body($call('GET', 'mcp'))['mcp']);
        $made = self::body($call('POST', 'mcp/token', []));
        $token = $made['token'];
        $this->assertTrue(preg_match('/^fmcp_[a-f0-9]{64}$/', $token) === 1, $token);
        $this->assertSame('https://books.example.org/library/index.php?mcp', $made['url']);
        $this->assertSame('https://books.example.org/library/index.php?mcp=' . $token, $made['connectorUrl']);
        $this->assertSame([$this->now * 1000, null], [$made['mcp']['createdAt'], $made['mcp']['lastUsedAt']]);
        // Only its SHA-256 is kept, and the library key sealed with it.
        $stored = (string) Database::open($app->config()->databasePath())->query("SELECT id_hash || vault_key FROM sessions WHERE kind = 'mcp'")->fetchColumn();
        $this->assertFalse(str_contains($stored, substr($token, 5)));

        // It answers in the header, or in the address for clients that take only an address.
        $this->now += 30;
        $this->assertSame('foliore', $this->rpc($app, $token, 'initialize', ['protocolVersion' => '2025-06-18'])['result']['serverInfo']['name']);
        $this->assertSame([], $this->rpc($app, $token, 'ping', [], inAddress: true)['result']);
        $this->assertSame(($this->now) * 1000, self::body($call('GET', 'mcp'))['mcp']['lastUsedAt'], 'its first use shows at once');

        // It never signs in a browser, and a browser's cookie is no token.
        $this->assertSame(401, $this->request($app, 'GET', 'settings', null, [Sessions::COOKIE => substr($token, 5)])->status);
        $this->assertSame(401, $this->mcp($app, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], 'fmcp_' . $cookies[Sessions::COOKIE])->status);
        // The browsers of the account don't count it, and signing them out leaves it.
        $this->assertSame(1, self::body($call('GET', 'settings'))['sessions']);
        $this->assertSame(200, $call('POST', 'auth/logout-others', [])->status);
        $this->assertSame([], $this->rpc($app, $token, 'ping')['result']);

        // A new token replaces it; revoking ends it.
        $newer = self::body($call('POST', 'mcp/token', []))['token'];
        $this->assertSame(401, $this->mcp($app, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], $token)->status);
        $this->assertSame([], $this->rpc($app, $newer, 'ping')['result']);
        $this->assertSame(null, self::body($call('POST', 'mcp/revoke', []))['mcp']);
        $refused = $this->mcp($app, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], $newer);
        $this->assertSame(401, $refused->status);
        $this->assertSame('Bearer realm="Foliore"', $refused->headers['WWW-Authenticate']);
        $this->assertSame('Missing access token.', self::body($this->mcp($app, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], null))['error']['message']);
    }

    public function testTheProtocol(): void
    {
        [$app, , , $call] = $this->installed();
        $token = self::body($call('POST', 'mcp/token', []))['token'];
        $started = $this->rpc($app, $token, 'initialize', ['protocolVersion' => '2025-11-25', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1']]);
        $result = $started['result'];
        $this->assertSame('2025-11-25', $result['protocolVersion']);
        $this->assertSame(['tools' => ['listChanged' => false]], $result['capabilities']);
        $this->assertSame(['foliore', 'Foliore'], [$result['serverInfo']['name'], $result['serverInfo']['title']]);
        // The connector's picture: first Foliore's logo written inline, the only kind Claude shows (a PNG of
        // 64 to 128 px under 10 KB, the whole serverInfo under about 16,000 characters), then the logo at
        // its public address for other clients, with the sizes on the newest protocol only.
        [$inline, $icon] = $result['serverInfo']['icons'];
        $this->assertTrue(str_starts_with($inline['src'], 'data:image/png;base64,'), substr($inline['src'], 0, 40));
        $this->assertSame(['image/png', ['128x128']], [$inline['mimeType'], $inline['sizes']]);
        $png = base64_decode(substr($inline['src'], strlen('data:image/png;base64,')), true);
        $this->assertTrue(is_string($png) && strlen($png) < 10 * 1024, 'an inline PNG under 10 KB');
        $this->assertSame("\x89PNG\r\n\x1a\n", substr($png, 0, 8));
        $this->assertSame([128, 128], array_values(unpack('N2', substr($png, 16, 8))));
        $this->assertTrue(strlen(json_encode($result['serverInfo'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) < 16000, 'serverInfo under 16,000 characters');
        $this->assertTrue(str_starts_with($icon['src'], 'https://books.example.org/library/assets/img/icon-512.png?v='), $icon['src']);
        $this->assertSame(['image/png', ['512x512']], [$icon['mimeType'], $icon['sizes']]);
        $older = $this->rpc($app, $token, 'initialize', ['protocolVersion' => '2025-03-26'])['result']['serverInfo']['icons'];
        $this->assertTrue(str_starts_with($older[0]['src'], 'data:image/png;base64,'));
        $this->assertSame([false, false], [isset($older[0]['sizes']), isset($older[1]['sizes'])]);
        $this->assertTrue(str_contains($result['instructions'], 'check_request'));
        $this->assertSame('2025-06-18', $this->rpc($app, $token, 'initialize', ['protocolVersion' => '1999-01-01'])['result']['protocolVersion']);

        $tools = array_column($this->rpc($app, $token, 'tools/list')['result']['tools'], null, 'name');
        $this->assertSame(['list_books', 'get_book', 'update_book', 'update_books', 'set_reading', 'metadata_standard', 'fill_details', 'generate_covers', 'find_covers',
            'check_request', 'list_covers', 'use_cover', 'set_cover', 'add_covers', 'replace_file'], array_keys($tools));
        // ChatGPT passes files attached to the chat (a temporary download link) to the fields named in _meta["openai/fileParams"].
        $this->assertSame([['files'], ['file'], ['file']], [$tools['add_covers']['_meta']['openai/fileParams'], $tools['set_cover']['_meta']['openai/fileParams'],
            $tools['replace_file']['_meta']['openai/fileParams']]);
        $this->assertSame(['download_url', 'file_id'], $tools['add_covers']['inputSchema']['properties']['files']['items']['required']);
        $this->assertSame(['download_url', 'file_id', 'mime_type', 'file_name'], array_keys($tools['set_cover']['inputSchema']['properties']['file']['properties']));
        $this->assertSame(['book_id'], $tools['update_book']['inputSchema']['required']);
        $this->assertTrue($tools['list_books']['annotations']['readOnlyHint']);

        // Notifications get no answer; a batch gets one per request; unknown methods and tools are errors.
        $this->assertSame(202, $this->mcp($app, ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $token)->status);
        $batch = self::body($this->mcp($app, [['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            ['jsonrpc' => '2.0', 'id' => 'b', 'method' => 'nothing']], $token));
        $this->assertSame([[1, null], ['b', -32601]], array_map(static fn (array $answer): array => [$answer['id'], $answer['error']['code'] ?? null], $batch));
        $this->assertSame(-32602, $this->rpc($app, $token, 'tools/call', ['name' => 'delete_everything'])['error']['code']);
        $this->assertSame(-32700, self::body($this->mcp($app, '{not json', $token))['error']['code']);
        $get = $app->handle(new Request('GET', ['mcp' => $token], self::server('GET'), []));
        $this->assertSame([405, 'POST'], [$get->status, $get->headers['Allow']]);
    }

    public function testBooksAreFoundReadAndChanged(): void
    {
        [$app, $cookies, $csrf, $call] = $this->installed();
        $first = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'O Mapa Secreto', 'authors' => ['Ada Lovelace'], 'text' => str_repeat('Era uma vez um mapa. ', 40)]));
        $second = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'A Bússola', 'authors' => ['Ada Lovelace'], 'identifier' => 'urn:uuid:22222222-1234-4123-8123-123456789abc',
            'description' => 'Uma bússola.', 'cover' => false]));
        $token = self::body($call('POST', 'mcp/token', []))['token'];
        $tool = fn (string $name, array $arguments = []): array => $this->tool($app, $token, $name, $arguments);

        $listed = self::content($tool('list_books'));
        $this->assertSame(2, $listed['total']);
        $this->assertSame([$second, $first], array_column($listed['books'], 'id'), 'the newest first');
        $this->assertSame([$first], array_column(self::content($tool('list_books', ['query' => 'MAPA secreto']))['books'], 'id'));
        $this->assertSame([$second], array_column(self::content($tool('list_books', ['query' => 'bussola']))['books'], 'id'), 'without accents too');
        $this->assertSame([$second], array_column(self::content($tool('list_books', ['missing' => ['cover']]))['books'], 'id'));
        $this->assertSame([$first], array_column(self::content($tool('list_books', ['missing' => ['description']]))['books'], 'id'));
        $this->assertTrue($tool('list_books', ['missing' => ['nothing']])['isError']);

        $book = $tool('get_book', ['book_id' => $first, 'include_text_sample' => true]);
        $details = self::content($book);
        $this->assertSame(['O Mapa Secreto', ['Ada Lovelace'], true], [$details['title'], $details['authors'], $details['has_cover']]);
        $this->assertTrue(str_contains((string) $details['text_sample'], 'Era uma vez um mapa.'));
        $this->assertSame(['image', 'image/jpeg'], [$book['content'][1]['type'], $book['content'][1]['mimeType']]);
        $this->assertTrue(imagecreatefromstring((string) base64_decode($book['content'][1]['data'])) !== false);
        $this->assertSame('There is no book with this id in the library (list_books gives the ids).', $tool('get_book', ['book_id' => 'nope'])['content'][0]['text']);

        // Only the fields given change; null clears one; the About text keeps only simple HTML.
        $changed = self::content($tool('update_book', ['book_id' => $first, 'series_name' => 'Os Mapas', 'series_index' => 1, 'language' => 'Português',
            'tags' => ['Fantasia', 'Aventura'], 'description' => '<p>Um <em>mapa</em>.</p><script>x()</script>', 'publisher' => null]));
        $this->assertSame(['series_name', 'series_index', 'language', 'publisher', 'description', 'tags'], $changed['updated']);
        $book = $changed['book'];
        $this->assertSame(['O Mapa Secreto', 'Os Mapas', 1, 'pt', ['Fantasia', 'Aventura'], '<p>Um <em>mapa</em>.</p>'],
            [$book['title'], $book['series_name'], $book['series_index'], $book['language'], $book['tags'], $book['description']]);
        $this->assertTrue($tool('update_book', ['book_id' => $first])['isError']);
        $this->assertSame('A book needs a title.', $tool('update_book', ['book_id' => $first, 'title' => ' '])['content'][0]['text']);

        $together = self::content($tool('update_books', ['book_ids' => [$first, $second], 'series_name' => 'Os Mapas', 'series_index_start' => 1, 'publisher' => 'Penguin']));
        $this->assertSame(2, $together['updated']);
        $this->assertSame([[1, 'Os Mapas'], [2, 'Os Mapas']], array_map(static fn (array $item): array => [$item['series_index'], $item['series_name']], $together['books']));
        $this->assertSame([$first, $second], array_column(self::content($tool('list_books', ['series' => 'os mapas', 'sort' => 'series']))['books'], 'id'));

        // Where the person is with each book: listed, filtered and marked.
        $this->assertSame(['unread', 'unread'], array_column(self::content($tool('list_books'))['books'], 'reading'));
        $this->assertSame(['status' => 'unread', 'percent' => null, 'last_read_on' => null, 'read_on' => null], self::content($tool('get_book', ['book_id' => $first, 'include_cover' => false]))['reading']);
        $call('POST', 'reading/position', ['id' => $first, 'fraction' => 0.42]);
        $this->assertSame('reading', self::content($tool('get_book', ['book_id' => $first, 'include_cover' => false]))['reading']['status']);
        $marked = self::content($tool('set_reading', ['book_ids' => [$first, $second], 'reading' => 'abandoned']));
        $this->assertSame([['abandoned', 42], ['abandoned', null]], array_map(static fn (array $item): array => [$item['status'], $item['percent']], $marked['books']));
        $this->assertSame([$first, $second], array_column(self::content($tool('list_books', ['reading' => 'abandoned', 'sort' => 'series']))['books'], 'id'));
        self::content($tool('set_reading', ['book_ids' => [$second], 'reading' => 'read']));
        $this->assertSame([$second], array_column(self::content($tool('list_books', ['reading' => 'read']))['books'], 'id'));
        $this->assertSame([], self::content($tool('list_books', ['reading' => 'reading']))['books'], 'an abandoned book is not being read');
        $this->assertTrue($tool('set_reading', ['book_ids' => [$first], 'reading' => 'finished'])['isError']);
        $this->assertTrue($tool('list_books', ['reading' => 'started'])['isError']);

        $standard = self::content($tool('metadata_standard'));
        $this->assertTrue(str_contains($standard['rules'], 'Tags follow the Thema subject categories'));
        $this->assertSame(['Aventura', 'Fantasia'], $standard['library_tags']);
    }

    public function testTheAiFillsInABooksDetails(): void
    {
        [$app, $cookies, $csrf, $call] = $this->installed(withKey: true);
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'dom casmurro (1)', 'authors' => ['machado']]));
        $token = self::body($call('POST', 'mcp/token', []))['token'];
        $fill = ['title' => 'Dom Casmurro', 'subtitle' => null, 'authors' => ['Machado de Assis'], 'sortAuthor' => 'Assis, Machado de', 'language' => 'pt-BR',
            'publisher' => 'Garnier', 'publishedDate' => '1899', 'description' => 'Bentinho conta.', 'tags' => ['Ficção clássica'], 'isbn' => null, 'seriesName' => null, 'seriesIndex' => null];

        // Without a separate process the work runs while the call waits.
        $app->jobProcess = static fn (string $id, string $token): bool => false;
        $this->answers[] = ['status' => 200, 'body' => self::answer($fill)];
        $preview = self::content($this->tool($app, $token, 'fill_details', ['book_id' => $bookId, 'notes' => 'Edição brasileira.']));
        $this->assertSame(['Dom Casmurro', ['Machado de Assis'], '1899'], [$preview['preview']['title'], $preview['preview']['authors'], $preview['preview']['published_date']]);
        $this->assertTrue(in_array('title', $preview['would_change'], true) && in_array('description', $preview['would_change'], true));
        $text = $this->sent[0]['body']['input'][0]['content'][0]['text'];
        $standard = self::content($this->tool($app, $token, 'metadata_standard'));
        $this->assertTrue(str_contains($standard['rules'], MetadataStandard::ABOUT_INSTRUCTIONS));
        $this->assertTrue(str_contains($this->sent[0]['body']['instructions'], $standard['rules']));
        $this->assertTrue(str_contains($standard['what_foliores_ai_is_asked'], 'jacket copy'));
        $this->assertTrue(str_contains($text, $standard['what_foliores_ai_is_asked']));
        $this->assertTrue(str_contains($text, 'Notes from the reader, which come first: Edição brasileira.'), 'the notes go first');
        $this->assertSame('dom casmurro (1)', self::content($this->tool($app, $token, 'get_book', ['book_id' => $bookId, 'include_cover' => false]))['title'], 'nothing saved');

        // In a separate process: when the call must answer first, the request goes on, and check_request brings it.
        $worker = new App($this->root, fn (): int => $this->now);
        $worker->openAiPost = $app->openAiPost;
        $taken = [];
        $app->jobProcess = function (string $id, string $token) use ($app, &$taken): bool {
            $taken = [$id, $token];
            Database::open($app->config()->databasePath())->prepare("UPDATE background_job SET state = 'running', runner = 'process', beat_at = ? WHERE id = ?")->execute([$this->now, $id]);
            return true;
        };
        $app->mcpWait = 0;
        $pending = self::content($this->tool($app, $token, 'fill_details', ['book_id' => $bookId, 'apply' => true]));
        $this->assertSame('working', $pending['status']);
        $this->assertTrue(str_starts_with($pending['request_id'], 'job:') && str_ends_with($pending['request_id'], ':fill:' . $bookId . ':1'), $pending['request_id']);
        $this->assertSame('working', self::content($this->tool($app, $token, 'check_request', ['request_id' => $pending['request_id']]))['status']);
        Database::open($app->config()->databasePath())->prepare("UPDATE background_job SET state = 'waiting' WHERE id = ?")->execute([$taken[0]]);
        $this->answers[] = ['status' => 200, 'body' => self::answer($fill)];
        $this->assertTrue((new Jobs($worker))->work($taken[0], $taken[1]));
        $applied = self::content($this->tool($app, $token, 'check_request', ['request_id' => $pending['request_id']]));
        $this->assertSame([true, 'Dom Casmurro', 'Garnier'], [$applied['applied'], $applied['book']['title'], $applied['book']['publisher']]);
        $this->assertTrue($this->tool($app, $token, 'check_request', ['request_id' => 'job:nothing'])['isError']);

        // Failures are said in words an assistant can act on.
        $app->jobProcess = static fn (string $id, string $token): bool => false;
        $this->assertSame(200, $call('POST', 'ai/key-clear', [])->status);
        $this->assertSame('This account has no AI key yet: the person adds one in Foliore, Settings › AI.', $this->tool($app, $token, 'fill_details', ['book_id' => $bookId])['content'][0]['text']);
    }

    public function testCoversAreDrawnFoundAndUsed(): void
    {
        [$app, $cookies, $csrf, $call] = $this->installed(withKey: true);
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'O Mapa Secreto']));
        $token = self::body($call('POST', 'mcp/token', []))['token'];
        $image = static fn (array $color): array => ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(1024, 1536, $color))]]])];
        $ok = ['status' => 200, 'body' => self::answer(['verdict' => 'ok', 'problems' => [], 'fix' => '', 'note' => 'Tudo certo.'])];
        // The conversation's work runs in a process of its own, which here runs at once.
        $worker = new App($this->root, fn (): int => $this->now);
        $worker->openAiPost = $app->openAiPost;
        $worker->jobProcess = static fn (string $id, string $token): bool => false;
        $app->jobProcess = fn (string $id, string $token): bool => (new Jobs($worker))->work($id, $token);
        array_push($this->answers,
            ['status' => 200, 'body' => self::answer(['brief' => 'Sea fantasy.', 'summary' => 'Fantasia marítima.'])],
            ['status' => 200, 'body' => self::answer(['themes' => [['name' => 'A bússola', 'idea' => 'A compass rose.'], ['name' => 'O fim do mar', 'idea' => 'The edge of the sea.']]])],
            $image([10, 60, 40]), $ok, $image([10, 40, 60]), $ok);
        $this->assertTrue($this->tool($app, $token, 'generate_covers', ['book_id' => $bookId, 'aspect_ratio' => '16:9'])['isError']);
        $drawn = $this->tool($app, $token, 'generate_covers', ['book_id' => $bookId, 'versions' => 2, 'style_tags' => ['retro'], 'notes' => 'Azul.', 'aspect_ratio' => '3:4']);
        $result = self::content($drawn);
        $this->assertSame('1088x1456', $this->sent[2]['body']['size'], 'drawn in the proportions asked');
        $this->assertSame([[1, 'done', 'A bússola'], [2, 'done', 'O fim do mar']], array_map(static fn (array $version): array => [$version['number'], $version['state'], $version['theme']], $result['versions']));
        $this->assertSame('ok', $result['versions'][0]['review']['verdict']);
        $this->assertSame(1 + 2 * 2, count($drawn['content']), 'a preview after each version');
        $this->assertSame('image', $drawn['content'][2]['type']);
        $this->assertTrue(str_contains($this->sent[1]['body']['input'][0]['content'][0]['text'], 'Azul.'), 'the notes go with the themes');
        $this->assertSame([], $this->answers);

        // They are the app's: the book's covers conversation has them, and its history keeps them.
        $conversation = self::body($call('POST', 'ai/conversations/find', ['kind' => 'covers', 'bookIds' => [$bookId]]))['conversation'];
        $this->assertSame(2, count($conversation['view']['options']));
        $again = self::content($this->tool($app, $token, 'check_request', ['request_id' => 'covers:' . $conversation['id'] . ':r1']));
        $this->assertSame(array_column($result['versions'], 'cover_id'), array_column($again['versions'], 'cover_id'));

        $chosen = $result['versions'][1]['cover_id'];
        $this->assertTrue(preg_match('/^c[a-f0-9]{32}h[a-f0-9]{32}$/', $chosen) === 1, $chosen);
        $used = $this->tool($app, $token, 'use_cover', ['book_id' => $bookId, 'cover_id' => $chosen]);
        $this->assertTrue(self::content($used)['cover_set']);
        $this->assertSame('image', $used['content'][1]['type']);
        $this->assertSame(substr($chosen, 1, 32), self::body($call('POST', 'ai/conversations/get', ['id' => $conversation['id']]))['conversation']['view']['applied']);
        $history = self::content($this->tool($app, $token, 'list_covers', ['book_id' => $bookId, 'include_previews' => false]))['covers'];
        $this->assertSame('generated', $history[0]['source']);
        $this->assertSame(1, count(array_filter($history, static fn (array $cover): bool => $cover['current'])));
        $current = array_values(array_filter($history, static fn (array $cover): bool => $cover['current']))[0];
        $this->assertSame('O fim do mar', $current['theme']);
        // A cover of the history comes back by its id.
        $original = array_values(array_filter($history, static fn (array $cover): bool => $cover['source'] === 'original'))[0]['cover_id'];
        $this->tool($app, $token, 'use_cover', ['book_id' => $bookId, 'cover_id' => $original]);
        $this->assertSame($original, array_values(array_filter(self::content($this->tool($app, $token, 'list_covers', ['book_id' => $bookId]))['covers'],
            static fn (array $cover): bool => $cover['current']))[0]['cover_id']);
        $this->assertTrue($this->tool($app, $token, 'use_cover', ['book_id' => $bookId, 'cover_id' => 'x'])['isError']);

        // Found on the web: only cover images are kept, and one is used like any other.
        $this->web = ['https://covers.example.org/mapa.jpg' => self::jpeg(600, 900, [80, 20, 20]), 'https://covers.example.org/banner.jpg' => self::jpeg(900, 300, [0, 0, 0])];
        $app->aiImageFetch = fn (string $url): ?string => $this->web[$url] ?? null;
        $this->answers[] = ['status' => 200, 'body' => self::answer(['covers' => [
            ['imageUrl' => 'https://covers.example.org/mapa.jpg', 'pageUrl' => 'https://covers.example.org/', 'source' => 'Example', 'edition' => '2020'],
            ['imageUrl' => 'https://covers.example.org/banner.jpg', 'pageUrl' => null, 'source' => 'Example', 'edition' => null],
        ]])];
        $found = $this->tool($app, $token, 'find_covers', ['book_id' => $bookId]);
        $covers = self::content($found)['covers'];
        $this->assertSame(1, count($covers));
        $this->assertSame([600, 900, 'Example · 2020'], [$covers[0]['width'], $covers[0]['height'], $covers[0]['source']]);
        $this->assertTrue(self::content($this->tool($app, $token, 'use_cover', ['book_id' => $bookId, 'cover_id' => $covers[0]['cover_id']]))['cover_set']);
        $this->assertSame('found', self::content($this->tool($app, $token, 'list_covers', ['book_id' => $bookId]))['covers'][0]['source']);
    }

    public function testACoverIsSetFromAnAddressOrItsBytes(): void
    {
        [$app, $cookies, $csrf, $call] = $this->installed();
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub(['cover' => false]));
        $token = self::body($call('POST', 'mcp/token', []))['token'];
        $bytes = self::jpeg(400, 600, [20, 90, 30]);
        $set = $this->tool($app, $token, 'set_cover', ['book_id' => $bookId, 'image_data' => 'data:image/jpeg;base64,' . base64_encode($bytes)]);
        $this->assertTrue(self::content($set)['cover_set']);
        $this->assertSame([], self::content($set)['book']['missing'] === [] ? [] : array_values(array_intersect(['cover'], self::content($set)['book']['missing'])));

        $app->aiImageFetch = static fn (string $url): ?string => $url === 'https://atelier.example.org/mcp.php?file=abc' ? self::jpeg(500, 750, [200, 30, 30]) : null;
        $this->assertTrue(self::content($this->tool($app, $token, 'set_cover', ['book_id' => $bookId, 'image_url' => 'https://atelier.example.org/mcp.php?file=abc']))['cover_set']);
        $this->assertSame(['uploaded', 'uploaded'], array_column(self::content($this->tool($app, $token, 'list_covers', ['book_id' => $bookId]))['covers'], 'source'));
        $this->assertTrue($this->tool($app, $token, 'set_cover', ['book_id' => $bookId, 'image_url' => 'http://10.0.0.1/a.jpg'])['isError']);
        $this->assertTrue($this->tool($app, $token, 'set_cover', ['book_id' => $bookId, 'image_data' => base64_encode('not a picture')])['isError']);
        $this->assertTrue($this->tool($app, $token, 'set_cover', ['book_id' => $bookId])['isError']);

        // A picture attached to the chat (ChatGPT's file params), but not a ZIP: that is add_covers'.
        $app->aiImageFetch = static fn (string $url): ?string => match ($url) {
            'https://files.example.org/file-1?sig=x' => self::jpeg(400, 600, [10, 10, 120]),
            'https://files.example.org/file-2?sig=x' => self::zip(['a.jpg' => self::jpeg(400, 600, [1, 2, 3])]),
            default => null,
        };
        $attached = ['download_url' => 'https://files.example.org/file-1?sig=x', 'file_id' => 'file-1', 'mime_type' => 'image/jpeg', 'file_name' => 'capa.jpg'];
        $this->assertTrue(self::content($this->tool($app, $token, 'set_cover', ['book_id' => $bookId, 'file' => $attached]))['cover_set']);
        $zipped = $this->tool($app, $token, 'set_cover', ['book_id' => $bookId, 'file' => ['download_url' => 'https://files.example.org/file-2?sig=x', 'file_id' => 'file-2']]);
        $this->assertTrue($zipped['isError'] && str_contains($zipped['content'][0]['text'], 'add_covers'));
        // A path in the assistant's own sandbox can't be reached, and the answer says what to do.
        $sandbox = $this->tool($app, $token, 'set_cover', ['book_id' => $bookId, 'image_url' => '/mnt/data/cover.png']);
        $this->assertTrue($sandbox['isError'] && str_contains($sandbox['content'][0]['text'], 'attach'));
        $this->assertTrue($this->tool($app, $token, 'set_cover', ['book_id' => $bookId, 'image_url' => 'https://atelier.example.org/mcp.php?file=abc', 'file' => $attached])['isError']);
    }

    public function testCoversAreAddedWithoutUsingThem(): void
    {
        [$app, $cookies, $csrf, $call] = $this->installed();
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub(['cover' => false]));
        $token = self::body($call('POST', 'mcp/token', []))['token'];

        // With nothing to send (a picture the assistant drew in its own sandbox), the link where the person pastes it.
        $nothing = self::content($this->tool($app, $token, 'add_covers', ['book_id' => $bookId]));
        $this->assertSame([[], 'https://books.example.org/library/#/book/' . rawurlencode($bookId) . '/cover'], [$nothing['added'], $nothing['link']]);

        $red = self::jpeg(400, 600, [200, 20, 20]);
        $green = self::jpeg(500, 750, [20, 200, 20]);
        $blue = self::jpeg(600, 900, [20, 20, 200]);
        $yellow = self::jpeg(400, 600, [220, 220, 20]);
        $web = [
            'https://files.example.org/file-1?sig=x' => $red,
            // A ZIP: its pictures by name (capa-2 before capa-10), its other files and the Mac's leftovers left out.
            'https://files.example.org/file-2?sig=x' => self::zip(['capas/capa-10.png' => $blue, 'capas/capa-2.jpg' => $green, 'leia.txt' => 'texto',
                '__MACOSX/capas/._capa-2.jpg' => 'x', 'capas/.oculta.jpg' => $yellow, 'capas/' => null]),
            'https://atelier.example.org/mcp.php?file=abc' => $red,
        ];
        $app->aiImageFetch = static fn (string $url): ?string => $web[$url] ?? null;
        $result = $this->tool($app, $token, 'add_covers', ['book_id' => $bookId,
            'files' => [['download_url' => 'https://files.example.org/file-1?sig=x', 'file_id' => 'file-1', 'mime_type' => 'image/jpeg', 'file_name' => 'vermelha.jpg'],
                ['download_url' => 'https://files.example.org/file-2?sig=x', 'file_id' => 'file-2', 'file_name' => 'capas.zip']],
            'image_urls' => ['https://atelier.example.org/mcp.php?file=abc', '/mnt/data/cover.png', 'https://nowhere.example.org/a.png'],
            'image_data' => ['data:image/jpeg;base64,' . base64_encode($yellow), base64_encode('not a picture')]]);
        $this->assertFalse($result['isError'] ?? false);
        $added = self::content($result);
        $this->assertSame(['vermelha.jpg', 'capas.zip › capas/capa-2.jpg', 'capas.zip › capas/capa-10.png', 'image_data[0]'], array_column($added['added'], 'from'));
        $this->assertSame([[400, 600], [500, 750], [600, 900], [400, 600]], array_map(static fn (array $one): array => [$one['width'], $one['height']], $added['added']));
        $reasons = array_column($added['not_added'], 'reason', 'from');
        $this->assertSame(['https://atelier.example.org/mcp.php?file=abc', '/mnt/data/cover.png', 'https://nowhere.example.org/a.png', 'image_data[1]'], array_keys($reasons));
        $this->assertTrue(str_contains($reasons['https://atelier.example.org/mcp.php?file=abc'], 'same picture as vermelha.jpg'));
        $this->assertTrue(str_contains($reasons['/mnt/data/cover.png'], 'sandbox'));
        // Each one comes with a preview.
        $this->assertSame(9, count($result['content']));
        $this->assertSame('image', $result['content'][2]['type']);

        // The book keeps its cover (it has none): they wait among its covers, sent ones, and one is used as any other.
        $this->assertFalse(self::content($this->tool($app, $token, 'get_book', ['book_id' => $bookId, 'include_cover' => false]))['has_cover']);
        $covers = self::content($this->tool($app, $token, 'list_covers', ['book_id' => $bookId, 'include_previews' => false]))['covers'];
        $this->assertSame([4, ['uploaded'], [false]], [count($covers), array_values(array_unique(array_column($covers, 'source'))), array_values(array_unique(array_column($covers, 'current')))]);
        $this->assertTrue(self::content($this->tool($app, $token, 'use_cover', ['book_id' => $bookId, 'cover_id' => $added['added'][1]['cover_id']]))['cover_set']);
        $covers = self::content($this->tool($app, $token, 'list_covers', ['book_id' => $bookId, 'include_previews' => false]))['covers'];
        $this->assertSame([$added['added'][1]['cover_id']], array_column(array_filter($covers, static fn (array $cover): bool => $cover['current']), 'cover_id'));

        // Nothing added at all: an error that names why, with the link.
        $failed = $this->tool($app, $token, 'add_covers', ['book_id' => $bookId, 'image_urls' => ['sandbox:/mnt/data/capa.png']]);
        $this->assertTrue($failed['isError']);
        $this->assertTrue(str_contains($failed['content'][0]['text'], '#/book/' . rawurlencode($bookId) . '/cover'));
        $this->assertTrue($this->tool($app, $token, 'add_covers', ['book_id' => $bookId, 'image_urls' => array_fill(0, 13, 'https://files.example.org/file-1?sig=x')])['isError']);
        $this->assertTrue($this->tool($app, $token, 'add_covers', ['book_id' => 'nope', 'image_urls' => ['https://files.example.org/file-1?sig=x']])['isError']);

        // At most 12 pictures in a call: a larger ZIP adds its first 12 and names the rest.
        $many = [];
        for ($index = 1; $index <= 14; $index++) {
            $many["capa-$index.jpg"] = self::jpeg(200, 300, [$index * 15, 40, 90]);
        }
        $web['https://files.example.org/many.zip'] = self::zip($many);
        $app->aiImageFetch = static fn (string $url): ?string => $web[$url] ?? null;
        $lots = self::content($this->tool($app, $token, 'add_covers', ['book_id' => $bookId, 'image_urls' => ['https://files.example.org/many.zip']]));
        $this->assertSame([12, ['https://files.example.org/many.zip › capa-13.jpg', 'https://files.example.org/many.zip › capa-14.jpg']],
            [count($lots['added']), array_column($lots['not_added'], 'from')]);
    }

    public function testReplaceFileTakesAnotherEdition(): void
    {
        [$app, $cookies, $csrf, $call] = $this->installed();
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'Iracema', 'text' => 'Verdes mares bravios de minha terra natal.']));
        $this->assertSame(200, $call('POST', 'books/update', ['id' => $bookId, 'metadata' => ['title' => 'Iracema', 'authors' => ['José de Alencar'], 'tags' => ['Romance']]])->status);
        $token = self::body($call('POST', 'mcp/token', []))['token'];
        $edition = $this->makeEpub(['title' => 'Iracema (Standard)', 'text' => 'Verdes mares bravios de minha terra natal, onde canta a jandaia.', 'file' => 'iracema.epub']);
        $bytes = (string) file_get_contents($edition);
        $app->aiImageFetch = static fn (string $url): ?string => $url === 'https://standardebooks.example.org/ebooks/iracema.epub' ? $bytes : null;

        $replaced = self::content($this->tool($app, $token, 'replace_file', ['book_id' => $bookId, 'file_url' => 'https://standardebooks.example.org/ebooks/iracema.epub']));
        $this->assertTrue($replaced['replaced']);
        $this->assertSame(['Iracema', ['José de Alencar'], strlen($bytes)], [$replaced['book']['title'], $replaced['book']['authors'], $replaced['book']['file_size_bytes']]);
        $book = self::body($this->request($app, 'GET', 'books/get', null, $cookies, [], '203.0.113.7', ['id' => $bookId]))['book'];
        $this->assertSame(['book.epub', 'iracema.epub'], array_column($book['originals'], 'name'));
        $this->assertSame(['Romance'], $book['tags']);

        // The same file again, a file of nothing, an address that answers nothing, or no file at all.
        $this->assertTrue($this->tool($app, $token, 'replace_file', ['book_id' => $bookId, 'file_data' => base64_encode($bytes)])['isError']);
        $this->assertTrue(str_contains($this->tool($app, $token, 'replace_file', ['book_id' => $bookId, 'file_data' => base64_encode($bytes)])['content'][0]['text'], 'already'));
        $this->assertTrue($this->tool($app, $token, 'replace_file', ['book_id' => $bookId, 'file_data' => base64_encode('not an epub')])['isError']);
        $this->assertTrue($this->tool($app, $token, 'replace_file', ['book_id' => $bookId, 'file_url' => 'https://nowhere.example.org/a.epub'])['isError']);
        $this->assertTrue($this->tool($app, $token, 'replace_file', ['book_id' => $bookId])['isError']);
        $this->assertSame(2, count(self::body($this->request($app, 'GET', 'books/get', null, $cookies, [], '203.0.113.7', ['id' => $bookId]))['book']['originals']));

        // An EPUB attached to the chat (ChatGPT's file params), under its own name.
        $third = (string) file_get_contents($this->makeEpub(['title' => 'Iracema (3)', 'text' => 'Além, muito além daquela serra, que ainda azula no horizonte.']));
        $app->aiImageFetch = static fn (string $url): ?string => $url === 'https://files.example.org/file-9?sig=x' ? $third : null;
        $this->assertTrue(self::content($this->tool($app, $token, 'replace_file', ['book_id' => $bookId,
            'file' => ['download_url' => 'https://files.example.org/file-9?sig=x', 'file_id' => 'file-9', 'file_name' => 'iracema-revista.epub']]))['replaced']);
        $this->assertSame('iracema-revista.epub', array_column(self::body($this->request($app, 'GET', 'books/get', null, $cookies, [], '203.0.113.7', ['id' => $bookId]))['book']['originals'], 'name')[2]);
        $this->assertSame(3, count(self::body($this->request($app, 'GET', 'books/get', null, $cookies, [], '203.0.113.7', ['id' => $bookId]))['book']['originals']));
    }

    // --- Helpers ---------------------------------------------------------------

    /** @return array{0: App, 1: array<string, string>, 2: array<string, string>, 3: \Closure} */
    private function installed(bool $withKey = false): array
    {
        $this->root = $this->temporarySite();
        @mkdir($this->root . '/assets');
        symlink(dirname(__DIR__) . '/assets/i18n', $this->root . '/assets/i18n');
        symlink(dirname(__DIR__) . '/assets/img', $this->root . '/assets/img');
        $app = new App($this->root, fn (): int => $this->now);
        $app->openAiPost = function (string $url, string $apiKey, string|array|null $body, int $maxBytes): array {
            if ($body === null) {
                return ['status' => 200, 'body' => json_encode(['object' => 'list', 'data' => [['id' => 'gpt-6', 'created' => 3], ['id' => 'gpt-image-2.6', 'created' => 2]]])];
            }
            $this->sent[] = ['url' => $url, 'apiKey' => $apiKey, 'body' => is_array($body) ? $body : json_decode($body, true)];
            return array_shift($this->answers) ?? ['status' => 500, 'body' => '{"error":{"message":"No answer prepared"}}'];
        };
        $app->aiImageFetch = static fn (string $url): ?string => null;
        $response = $this->request($app, 'POST', 'install/finish', [
            'password' => 'correct horse battery', 'passwordConfirm' => 'correct horse battery', 'dataDir' => '', 'language' => 'pt-BR', 'theme' => 'system',
        ]);
        $this->assertSame(200, $response->status, $response->body);
        $cookies = [Sessions::COOKIE => (string) self::cookieValue($response, Sessions::COOKIE)];
        $csrf = ['X-Foliore-CSRF' => self::body($response)['csrf']];
        $call = fn (string $method, string $route, ?array $body = null) => $this->request($app, $method, $route, $body, $cookies, $method === 'POST' ? $csrf : []);
        if ($withKey) {
            $this->assertSame(200, $call('POST', 'ai/key', ['apiKey' => 'sk-test-0123456789'])->status);
        }
        return [$app, $cookies, $csrf, $call];
    }

    private function upload(App $app, array $cookies, array $csrf, string $path): string
    {
        $bytes = (string) file_get_contents($path);
        $start = $this->request($app, 'POST', 'uploads/start', ['name' => 'book.epub', 'size' => strlen($bytes)], $cookies, $csrf);
        $id = self::body($start)['id'];
        $this->assertSame(200, $this->rawRequest($app, 'POST', ['api' => 'uploads/part', 'id' => $id, 'offset' => '0'], $bytes, $cookies, $csrf)->status);
        $finish = $this->request($app, 'POST', 'uploads/finish', ['id' => $id], $cookies, $csrf);
        $this->assertSame(200, $finish->status, $finish->body);
        $this->now += 1;
        return self::body($finish)['result']['bookId'];
    }

    private static function server(string $method): array
    {
        return ['REQUEST_METHOD' => $method, 'REMOTE_ADDR' => '198.51.100.4', 'HTTP_HOST' => 'books.example.org', 'SCRIPT_NAME' => '/library/index.php',
            'HTTPS' => 'on', 'HTTP_USER_AGENT' => 'Claude-User', 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream'];
    }

    /** A POST to the MCP server, with the token in the header (or the address). */
    private function mcp(App $app, array|string $message, ?string $token, bool $inAddress = false): Response
    {
        $server = self::server('POST');
        if ($token !== null && !$inAddress) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        }
        $body = is_string($message) ? $message : json_encode($message, JSON_THROW_ON_ERROR);
        return $app->handle(new Request('POST', $inAddress && $token !== null ? ['mcp' => $token] : ['mcp' => ''], $server, [], $body));
    }

    private function rpc(App $app, string $token, string $method, array $params = [], bool $inAddress = false): array
    {
        $response = $this->mcp($app, ['jsonrpc' => '2.0', 'id' => 7, 'method' => $method, 'params' => (object) $params], $token, $inAddress);
        // A stream runs when it is read: read once.
        $body = $response->output();
        $this->assertSame(200, $response->status, $body);
        return self::message($response, $body);
    }

    private function tool(App $app, string $token, string $name, array $arguments = []): array
    {
        $answer = $this->rpc($app, $token, 'tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
        $this->assertTrue(isset($answer['result']), json_encode($answer));
        return $answer['result'];
    }

    /** The JSON-RPC answer in a response: JSON, or the last message of a server-sent event stream. */
    private static function message(Response $response, ?string $body = null): array
    {
        $body ??= $response->output();
        if (str_starts_with($response->headers['Content-Type'], 'text/event-stream')) {
            preg_match_all('/^data: (.*)$/m', $body, $matches);
            return json_decode((string) end($matches[1]), true, 64, JSON_THROW_ON_ERROR);
        }
        return json_decode(trim($body), true, 64, JSON_THROW_ON_ERROR);
    }

    /** The JSON a tool answered with. */
    private static function content(array $result): array
    {
        $data = json_decode($result['content'][0]['text'], true, 64);
        if (!is_array($data)) {
            throw new \RuntimeException('The tool answered: ' . $result['content'][0]['text']);
        }
        return $data;
    }

    /** A ZIP of these files (null: a folder). */
    private static function zip(array $files): string
    {
        $path = tempnam(sys_get_temp_dir(), 'zip');
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        foreach ($files as $name => $bytes) {
            $bytes === null ? $zip->addEmptyDir(rtrim($name, '/')) : $zip->addFromString($name, $bytes);
        }
        $zip->close();
        $bytes = (string) file_get_contents($path);
        unlink($path);
        return $bytes;
    }

    private static function answer(array $payload): string
    {
        return (string) json_encode(['id' => 'resp_1', 'output' => [
            ['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode($payload, JSON_UNESCAPED_UNICODE)]]],
        ]], JSON_UNESCAPED_UNICODE);
    }
}
