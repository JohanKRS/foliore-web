<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\Sync\SettingsChannel;
use Foliore\Sync\SettingsSecret;

/**
 * The settings channel's format (docs/settings-sync.md): the secrets' crypto,
 * with the document's test vector, and the records' rules. The channel
 * itself runs against the fake Drive in DriveSyncTest.
 */
final class SettingsSyncTest extends TestCase
{
    public function testSecretsMatchTheDocumentedVector(): void
    {
        $secret = new SettingsSecret(SettingsSecret::normalize('  correct horse battery staple '));
        $encrypted = $secret->encrypt('app password 123', 'smtp', 'password', hex2bin('000102030405060708090a0b0c0d0e0f'), hex2bin('101112131415161718191a1b'));
        $this->assertSame([
            'kdf' => 'pbkdf2-sha256', 'iterations' => 600000, 'salt' => 'AAECAwQFBgcICQoLDA0ODw==',
            'cipher' => 'aes-256-gcm', 'nonce' => 'EBESExQVFhcYGRob', 'data' => 'bWIN5WCe2wS81eus7MJGyZbLIjBpRWMQ2mpS01Lfm0s=',
        ], $encrypted);
        $this->assertSame('app password 123', $secret->decrypt($encrypted, 'smtp', 'password'));
        $this->assertSame(null, $secret->decrypt($encrypted, 'openai', 'apiKey'), 'a secret cannot be moved to another field');
        $this->assertSame(null, (new SettingsSecret('another passphrase'))->decrypt($encrypted, 'smtp', 'password'));
        $tampered = $encrypted;
        $tampered['data'] = base64_encode(strrev((string) base64_decode($encrypted['data'])));
        $this->assertSame(null, $secret->decrypt($tampered, 'smtp', 'password'));
        $this->assertFalse(SettingsSecret::valid(['iterations' => 1000] + $encrypted), 'too few iterations');
        $this->assertSame(1, count($secret->keys()), 'the key is derived once per salt');
    }

    public function testRecordsValidateAndMerge(): void
    {
        $secret = (new SettingsSecret('passphrase'))->encrypt('pw', 'smtp', 'password', random_bytes(16));
        $smtp = ['updatedAt' => 10, 'deviceId' => 'web-a', 'deleted' => false, 'value' => [
            'sender' => 'me@example.org', 'host' => 'SMTP.example.org', 'port' => 587, 'username' => 'me', 'password' => $secret, 'extra' => 'dropped',
        ]];
        $clean = SettingsChannel::record('smtp', $smtp);
        $this->assertSame('SMTP.example.org', $clean['value']['host'], 'values are kept as written');
        $this->assertSame(['kdf', 'iterations', 'salt', 'cipher', 'nonce', 'data'], array_keys(SettingsChannel::record('smtp',
            ['value' => ['password' => array_reverse($secret, true)] + $smtp['value']] + $smtp)['value']['password']), 'secrets in their canonical order');
        $this->assertFalse(array_key_exists('extra', $clean['value']));
        $this->assertSame(null, SettingsChannel::record('smtp', ['value' => ['port' => 70000] + $smtp['value']] + $smtp));
        $this->assertSame(null, SettingsChannel::record('smtp', ['value' => ['password' => 'plain text'] + $smtp['value']] + $smtp), 'passwords only travel encrypted');
        $this->assertSame(null, SettingsChannel::record('kindleEmail', ['updatedAt' => 1, 'deviceId' => 'x', 'deleted' => false, 'value' => ['email' => 'not an address']]));
        foreach (['leitor@kindle.com' => true, 'a@b' => true, 'lé@exemplo.br' => true, '@kindle.com' => false, 'a@' => false, 'a@b@c' => false,
            'a b@c' => false, "a\u{A0}b@c" => false, "a\u{85}b@c" => false, 'a<b@c' => false, 'a"b@c' => false, 'a\\b@c' => false,
            str_repeat('a', 250) . '@b.c' => true, str_repeat('a', 251) . '@b.c' => false] as $address => $valid) {
            $this->assertSame($valid, SettingsChannel::validAddress((string) $address), (string) $address);
        }
        $this->assertSame(['updatedAt' => 5, 'deviceId' => 'x', 'deleted' => true], SettingsChannel::record('kindleEmail', ['updatedAt' => 5, 'deviceId' => 'x', 'deleted' => true, 'value' => ['email' => 'ignored']]));
        $this->assertSame(['updatedAt' => 1, 'deviceId' => 'x', 'deleted' => false, 'value' => ['anything' => [1, 2]]],
            SettingsChannel::record('futureGroup', ['updatedAt' => 1, 'deviceId' => 'x', 'deleted' => false, 'value' => ['anything' => [1, 2]]]), 'unknown groups are kept as they are');
        $this->assertSame(null, SettingsChannel::record('bad-name', ['updatedAt' => 1, 'deviceId' => 'x', 'deleted' => true]));

        $email = static fn (int $at, string $device, bool $deleted = false, string $address = 'a@kindle.com'): array => $deleted
            ? ['updatedAt' => $at, 'deviceId' => $device, 'deleted' => true]
            : ['updatedAt' => $at, 'deviceId' => $device, 'deleted' => false, 'value' => ['email' => $address]];
        $this->assertSame($email(2, 'a'), SettingsChannel::winner($email(1, 'z'), $email(2, 'a')), 'newest first');
        $this->assertSame($email(2, 'b'), SettingsChannel::winner($email(2, 'b'), $email(2, 'a')), 'then the larger device id');
        $this->assertSame($email(2, 'a', true), SettingsChannel::winner($email(2, 'a'), $email(2, 'a', true)), 'then the deletion');
        $this->assertSame($email(2, 'a', false, 'b@kindle.com'), SettingsChannel::winner($email(2, 'a', false, 'b@kindle.com'), $email(2, 'a')));
        $this->assertSame($email(2, 'a', false, 'b@kindle.com'), SettingsChannel::winner($email(2, 'a'), $email(2, 'a', false, 'b@kindle.com')), 'the same either way round');
    }

    public function testFilesFollowTheFormat(): void
    {
        $text = SettingsChannel::encodeFile('lib-1', 'android-1', 1_800_000_000_000, [
            'openai' => ['updatedAt' => 3, 'deviceId' => 'android-1', 'deleted' => true],
            'kindleEmail' => ['updatedAt' => 2, 'deviceId' => 'android-1', 'deleted' => false, 'value' => ['email' => 'leitor@kindle.com']],
        ]);
        $this->assertTrue(str_starts_with($text, '{"format":"foliore-settings","version":1,"libraryId":"lib-1","deviceId":"android-1","updatedAt":1800000000000,"groups":{"kindleEmail"'));
        $decoded = SettingsChannel::decodeFile($text, 'lib-1');
        $this->assertSame(['kindleEmail', 'openai'], array_keys($decoded['groups']));
        $this->assertSame(null, SettingsChannel::decodeFile($text, 'another-library'));
        $this->assertSame(null, SettingsChannel::decodeFile(str_replace('"version":1', '"version":2', $text), null));
        $this->assertSame(null, SettingsChannel::decodeFile('{"format":"foliore-reading","version":1,"deviceId":"x"}', null));
        $this->assertSame(null, SettingsChannel::decodeFile('not json', null));
        $this->assertSame(['groups' => []], array_intersect_key((array) SettingsChannel::decodeFile('{"format":"foliore-settings","version":1,"deviceId":"x","groups":{"kindleEmail":{"updatedAt":"1"}}}', null), ['groups' => 1]));
        $this->assertTrue(SettingsChannel::isSettingsFile('foliore-settings-web-1.json'));
        $this->assertFalse(SettingsChannel::isSettingsFile('foliore-reading-web-1.json'));
    }
}
