<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\Accounts\Libraries;
use Foliore\Ai\AiFailure;
use Foliore\Ai\BookChat;
use Foliore\App;
use Foliore\Http\Request;
use Foliore\Security\Sessions;

final class PerformanceAndQualityTest extends TestCase
{
    private int $now = 1_800_000_000;
    private string $root = '';

    private function app(): App
    {
        return new App($this->root, fn (): int => $this->now);
    }

    /** @return array{0: array<string, string>, 1: array<string, string>} */
    private function browser(\Foliore\Http\Response $response): array
    {
        $this->assertSame(200, $response->status, $response->body);
        return [[Sessions::COOKIE => (string) self::cookieValue($response, Sessions::COOKIE)], ['X-Foliore-CSRF' => self::body($response)['csrf']]];
    }

    /** @return array{0: App, 1: array<string, string>, 2: array<string, string>} */
    private function installed(): array
    {
        $this->root = $this->temporarySite();
        $app = $this->app();
        $response = $this->request($app, 'POST', 'install/finish', [
            'username' => 'Johan', 'password' => 'admin password', 'passwordConfirm' => 'admin password',
            'dataDir' => '', 'language' => 'pt-BR', 'theme' => 'dark',
        ]);
        [$cookies, $csrf] = $this->browser($response);
        return [$app, $cookies, $csrf];
    }

    private function uploadEpub(App $app, array $cookies, array $csrf, string $epubPath): string
    {
        $bytes = (string) file_get_contents($epubPath);
        $start = $this->request($app, 'POST', 'uploads/start', ['name' => basename($epubPath), 'size' => strlen($bytes)], $cookies, $csrf);
        $this->assertSame(200, $start->status, $start->body);
        $id = (string) self::body($start)['id'];
        $part = $this->rawRequest($app, 'POST', ['api' => 'uploads/part', 'id' => $id, 'offset' => '0'], $bytes, $cookies, $csrf);
        $this->assertSame(200, $part->status, $part->body);
        $finish = $this->request($app, 'POST', 'uploads/finish', ['id' => $id], $cookies, $csrf);
        $this->assertSame(200, $finish->status, $finish->body);
        return (string) self::body($finish)['result']['bookId'];
    }

    public function testEmptyMainLibraryPreservesInstanceTables(): void
    {
        [$app, $cookies, $csrf] = $this->installed();
        $bookId = $this->uploadEpub($app, $cookies, $csrf, $this->makeEpub(['title' => 'Shared Book']));

        // Create a second account with an avatar.
        $created = $this->request($app, 'POST', 'users/create', ['username' => 'Maria', 'password' => 'temp password', 'role' => 'member'], $cookies, $csrf);
        $this->assertSame(200, $created->status, $created->body);
        $memberId = (string) self::body($created)['user']['id'];
        $login = $this->request($app, 'POST', 'auth/login', ['username' => 'Maria', 'password' => 'temp password', 'newPassword' => 'maria own password']);
        [$memberCookies, $memberCsrf] = $this->browser($login);
        $avatar = $this->rawRequest($app, 'POST', ['api' => 'profile/avatar'], self::jpeg(120, 120, [180, 90, 60]), $memberCookies, $memberCsrf);
        $this->assertSame(200, $avatar->status, $avatar->body);

        // Create a share and a background job row in the instance DB.
        $share = $this->request($app, 'POST', 'shares/create', ['ids' => [$bookId], 'title' => 'My Share', 'expiresDays' => 7], $cookies, $csrf);
        $this->assertSame(200, $share->status, $share->body);
        $pdo = $app->instancePdo();
        $pdo->prepare('INSERT INTO background_job (id, session_hash, route, request, state, created_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute(['job-1', 'hash-1', 'ai/conversations', '{}', 'done', $this->now]);

        // Emptying the main library must clear books but keep instance-wide tables intact.
        $app->libraries()->startOver('', $pdo);

        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM book')->fetchColumn());
        $this->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM user_avatars WHERE user_id = " . $pdo->quote($memberId))->fetchColumn(), 'member avatar preserved');
        $this->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM share')->fetchColumn(), 'share preserved');
        $this->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM share_item')->fetchColumn(), 'share_item preserved');
        $this->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM background_job WHERE id = 'job-1'")->fetchColumn(), 'background_job preserved');
    }

    public function testOversizedRequestReturns413(): void
    {
        [$app, $cookies, $csrf] = $this->installed();
        $server = [
            'REQUEST_METHOD' => 'POST',
            'REMOTE_ADDR' => '203.0.113.7',
            'HTTP_HOST' => 'books.example.org',
            'SCRIPT_NAME' => '/library/index.php',
            'HTTPS' => 'on',
            'CONTENT_TYPE' => 'application/json',
            'CONTENT_LENGTH' => '99999999',
            'HTTP_X_FOLIORE_REQUEST' => '1',
            'HTTP_X_FOLIORE_CSRF' => $csrf['X-Foliore-CSRF'],
        ];
        $response = $app->handle(new Request('POST', ['api' => 'books/update'], $server, $cookies, '', true));
        $this->assertSame(413, $response->status, $response->body);
        $this->assertSame('payload_too_large', self::errorCode($response));
    }

    public function testCoverAndAvatarEtagAndConditionalImmutable(): void
    {
        [$app, $cookies, $csrf] = $this->installed();
        $bookId = $this->uploadEpub($app, $cookies, $csrf, $this->makeEpub(['title' => 'Cached Cover']));
        $list = $this->request($app, 'GET', 'books', null, $cookies);
        $this->assertSame(200, $list->status, $list->body);
        $coverVersion = (string) self::body($list)['books'][0]['cover'];
        $this->assertTrue($coverVersion !== '', 'cover version present');

        // Without v=, cover must not be marked immutable, and must include ETag.
        $noVersion = $this->request($app, 'GET', 'books/cover', null, $cookies, [], '203.0.113.7', ['id' => $bookId, 'size' => 'thumb']);
        $this->assertSame(200, $noVersion->status);
        $etag = $noVersion->headers['ETag'] ?? '';
        $this->assertTrue($etag !== '', 'cover ETag present');
        $this->assertTrue(str_contains($noVersion->headers['Cache-Control'] ?? '', 'no-cache'), 'unstamped cover uses no-cache');

        // Matching If-None-Match returns 304 Not Modified.
        $notModified = $this->request($app, 'GET', 'books/cover', null, $cookies, ['If-None-Match' => $etag], '203.0.113.7', ['id' => $bookId, 'size' => 'thumb']);
        $this->assertSame(304, $notModified->status);
        $this->assertSame('', $notModified->body);

        // Matching v= returns immutable cache header.
        $stamped = $this->request($app, 'GET', 'books/cover', null, $cookies, [], '203.0.113.7', ['id' => $bookId, 'size' => 'thumb', 'v' => $coverVersion]);
        $this->assertSame(200, $stamped->status);
        $this->assertTrue(str_contains($stamped->headers['Cache-Control'] ?? '', 'immutable'), 'matching v= cover is immutable');

        // Same behavior for profile/avatar.
        $upload = $this->rawRequest($app, 'POST', ['api' => 'profile/avatar'], self::jpeg(120, 120, [40, 120, 90]), $cookies, $csrf);
        $this->assertSame(200, $upload->status, $upload->body);
        parse_str((string) parse_url((string) self::body($upload)['avatar'], PHP_URL_QUERY), $avatarQuery);
        $avatarVersion = (string) ($avatarQuery['v'] ?? '');
        $this->assertTrue($avatarVersion !== '', 'avatar version extracted from URL');
        $userId = (string) self::body($this->request($app, 'GET', 'state', null, $cookies))['account']['id'];

        $avatarNoV = $this->request($app, 'GET', 'profile/avatar', null, $cookies, [], '203.0.113.7', ['id' => $userId]);
        $this->assertSame(200, $avatarNoV->status);
        $avatarEtag = $avatarNoV->headers['ETag'] ?? '';
        $this->assertTrue($avatarEtag !== '', 'avatar ETag present');
        $this->assertTrue(str_contains($avatarNoV->headers['Cache-Control'] ?? '', 'no-cache'), 'unstamped avatar uses no-cache');

        $avatar304 = $this->request($app, 'GET', 'profile/avatar', null, $cookies, ['If-None-Match' => $avatarEtag], '203.0.113.7', ['id' => $userId]);
        $this->assertSame(304, $avatar304->status);

        $avatarStamped = $this->request($app, 'GET', 'profile/avatar', null, $cookies, [], '203.0.113.7', ['id' => $userId, 'v' => $avatarVersion]);
        $this->assertSame(200, $avatarStamped->status);
        $this->assertTrue(str_contains($avatarStamped->headers['Cache-Control'] ?? '', 'immutable'), 'matching v= avatar is immutable');
    }

    public function testBatchUpdateSkipsTrashedBooksAndKeepsContiguousSeriesIndex(): void
    {
        [$app, $cookies, $csrf] = $this->installed();
        $id1 = $this->uploadEpub($app, $cookies, $csrf, $this->makeEpub(['title' => 'Alpha Chronicle', 'authors' => ['Author A'], 'text' => 'First story text.', 'identifier' => 'urn:uuid:11111111-1111-4111-8111-111111111111']));
        $id2 = $this->uploadEpub($app, $cookies, $csrf, $this->makeEpub(['title' => 'Beta Voyage', 'authors' => ['Author B'], 'text' => 'Second story text.', 'identifier' => 'urn:uuid:22222222-2222-4222-8222-222222222222']));
        $id3 = $this->uploadEpub($app, $cookies, $csrf, $this->makeEpub(['title' => 'Gamma Horizon', 'authors' => ['Author C'], 'text' => 'Third story text.', 'identifier' => 'urn:uuid:33333333-3333-4333-8333-333333333333']));

        $trash = $this->request($app, 'POST', 'books/trash', ['ids' => [$id2]], $cookies, $csrf);
        $this->assertSame(200, $trash->status, $trash->body);

        $batch = $this->request($app, 'POST', 'books/update-batch', [
            'ids' => [$id1, $id2, $id3],
            'patch' => ['seriesName' => 'Trilogy', 'seriesIndexStart' => 1],
        ], $cookies, $csrf);
        $this->assertSame(200, $batch->status, $batch->body);
        $this->assertSame(2, self::body($batch)['updated']);

        $book1 = self::body($this->request($app, 'GET', 'books/get', null, $cookies, [], '203.0.113.7', ['id' => $id1]))['book'];
        $book3 = self::body($this->request($app, 'GET', 'books/get', null, $cookies, [], '203.0.113.7', ['id' => $id3]))['book'];
        $this->assertSame('Trilogy', $book1['seriesName']);
        $this->assertSame(1.0, (float) $book1['seriesIndex']);
        $this->assertSame('Trilogy', $book3['seriesName']);
        $this->assertSame(2.0, (float) $book3['seriesIndex'], 'series index stays contiguous when middle book is trashed');
    }

    public function testBookChatCapsUtf8OutputsAndRejectsTruncatedJson(): void
    {
        // A 7,500-character CJK reply is 22,500 UTF-8 bytes (> MAX_OUTPUT = 20,000).
        $longCjk = str_repeat('本', 7500);
        $payload = json_encode(['reply' => $longCjk, 'passages' => []], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $answered = BookChat::answer([
            'status' => 'completed',
            'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => $payload]]]],
        ]);
        $this->assertTrue(strlen($answered['items'][0]['content']) <= BookChat::MAX_OUTPUT, 'assistant item capped by UTF-8 bytes');
        $this->assertTrue(strlen((string) $answered['reply']) <= BookChat::MAX_OUTPUT, 'reply capped by UTF-8 bytes');
        $this->assertTrue(mb_check_encoding($answered['items'][0]['content'], 'UTF-8'), 'valid UTF-8 after byte cut');
        $this->assertTrue(BookChat::history($answered['items']) !== null, 'capped assistant item passes history() validation');

        // Truncated JSON reply must fail cleanly instead of returning raw partial JSON to the UI.
        $this->assertThrows(AiFailure::class, static function (): void {
            BookChat::answer([
                'status' => 'incomplete',
                'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => '{"reply":"cut off here']]]],
            ]);
        });
    }
}
