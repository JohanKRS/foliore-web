<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\Api\SupportController;
use Foliore\App;
use Foliore\Security\Sessions;

/**
 * Support, against a fake of the Foliore service: only the message goes, a
 * 201 is the only answer that counts as received, and the message follows
 * the app's limit of 4000 UTF-16 code units.
 */
final class SupportTest extends TestCase
{
    private int $now = 1_800_000_000;
    /** @var list<array{url: string, body: string}> */
    private array $sent = [];
    private int $answer = 201;

    public function testOnlyTheMessageIsSent(): void
    {
        [$app, $call] = $this->installed();
        $response = $call(['message' => "  The cover of my book looks wrong.\nThanks!  "]);
        $this->assertSame(200, $response->status, $response->body);
        $this->assertSame(['received' => true], self::body($response));
        $this->assertSame(1, count($this->sent));
        $this->assertSame(SupportController::ENDPOINT, $this->sent[0]['url']);
        $this->assertSame('{"message":"The cover of my book looks wrong.\nThanks!"}', $this->sent[0]['body']);
    }

    public function testAnythingButCreatedIsNotReceived(): void
    {
        [$app, $call] = $this->installed();
        foreach ([200, 400, 429, 500, 0] as $status) {
            $this->answer = $status;
            $response = $call(['message' => 'Hello']);
            $this->assertSame(502, $response->status, "status $status");
            $this->assertSame('support_not_received', self::errorCode($response));
        }
    }

    public function testMessageFollowsTheAppLimit(): void
    {
        [$app, $call] = $this->installed();
        $this->assertSame('invalid_field', self::errorCode($call(['message' => '   '])));
        $this->assertSame('invalid_field', self::errorCode($call([])));
        $this->assertSame('invalid_field', self::errorCode($call(['message' => str_repeat('a', 4001)])));
        // An emoji is two UTF-16 units, as in Kotlin and in the page's maxlength.
        $this->assertSame('invalid_field', self::errorCode($call(['message' => str_repeat('📚', 2001)])));
        $this->assertSame(0, count($this->sent), 'nothing invalid is sent');
        $this->assertSame(200, $call(['message' => str_repeat('📚', 2000)])->status);
        $this->assertSame(200, $call(['message' => str_repeat('ã', 4000)])->status);
    }

    public function testNeedsASession(): void
    {
        [$app] = $this->installed();
        $response = $this->request($app, 'POST', 'support/report', ['message' => 'Hello']);
        $this->assertSame(401, $response->status);
        $this->assertSame(0, count($this->sent));
    }

    /** @return array{0: App, 1: \Closure} */
    private function installed(): array
    {
        $root = $this->temporarySite();
        $app = new App($root, fn (): int => $this->now);
        $app->supportPost = function (string $url, string $body): int {
            $this->sent[] = ['url' => $url, 'body' => $body];
            return $this->answer;
        };
        $response = $this->request($app, 'POST', 'install/finish', [
            'password' => 'correct horse battery', 'passwordConfirm' => 'correct horse battery', 'dataDir' => '', 'language' => 'en', 'theme' => 'system',
        ]);
        $this->assertSame(200, $response->status, $response->body);
        $cookies = [Sessions::COOKIE => (string) self::cookieValue($response, Sessions::COOKIE)];
        $csrf = ['X-Foliore-CSRF' => self::body($response)['csrf']];
        return [$app, fn (array $body) => $this->request($app, 'POST', 'support/report', $body, $cookies, $csrf)];
    }
}
