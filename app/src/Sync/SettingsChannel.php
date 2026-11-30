<?php

declare(strict_types=1);

namespace Foliore\Sync;

use Foliore\Ai\AiSettings;
use Foliore\Http\HttpError;
use Foliore\Kindle\KindleSettings;
use Foliore\Security\LibraryKey;
use Foliore\Storage\Settings;

/**
 * The settings channel (docs/settings-sync.md): the Kindle address, the SMTP
 * sender and the OpenAI key, in one small file per device next to the synced
 * library. Each group of settings is replaced as a whole by its newest
 * record; passwords and keys travel encrypted with the settings passphrase.
 *
 * This server uses all three groups. Any group a newer version adds is kept
 * and written back as it is.
 */
final class SettingsChannel
{
    public const PREFIX = 'foliore-settings-';
    public const FORMAT = 'foliore-settings';
    public const VERSION = 1;
    public const MAX_BYTES = 256 * 1024;
    public const MIN_PASSPHRASE = 8;
    /** The secret fields of each group that has any. */
    public const SECRETS = ['smtp' => ['password'], 'openai' => ['apiKey']];
    /** The groups this server applies to its own settings. */
    public const LOCAL_GROUPS = ['kindleEmail', 'smtp', 'openai'];
    private const MIME = 'application/json';
    private const PASSPHRASE = 'settings.sync.passphrase';
    private const SALT = 'settings.sync.salt';
    private const KEYS = 'settings.sync.keys';
    private const MERGED = 'settings.sync.merged';
    private const APPLIED = 'settings.sync.applied';
    private const PENDING = 'settings.sync.pending';
    private const PENDING_AT = 'settings.sync.pendingAt';
    private const LOCKED = 'settings.sync.locked';
    private const SEEN = 'settings.sync.seen';
    private const PUSHED = 'settings.sync.pushed';

    private ?SettingsSecret $secret = null;

    /**
     * @param \Closure(): int $nowMillis
     */
    public function __construct(
        private readonly Settings $settings,
        private readonly KindleSettings $kindle,
        private readonly LibraryKey $key,
        private readonly string $deviceId,
        private readonly \Closure $nowMillis,
        private readonly ?DriveClient $drive = null,
    ) {
    }

    public static function isSettingsFile(string $name): bool
    {
        return str_starts_with($name, self::PREFIX) && str_ends_with($name, '.json');
    }

    /**
     * What the settings page shows: whether the passphrase is set here, the
     * groups waiting for it (locked: newer settings from another device;
     * pending: settings saved here that cannot go out yet) and the groups
     * that travel.
     *
     * @return array{hasPassphrase: bool, locked: list<string>, pending: list<string>, synced: list<string>}
     */
    public function status(): array
    {
        $synced = [];
        foreach ($this->merged() as $group => $record) {
            if (!$record['deleted']) {
                $synced[] = $group;
            }
        }
        return [
            'hasPassphrase' => $this->settings->get(self::PASSPHRASE) !== null,
            'locked' => $this->list(self::LOCKED),
            'pending' => $this->list(self::PENDING),
            'synced' => $synced,
        ];
    }

    /**
     * Records a change made here to one group of settings (saved or cleared),
     * newer than anything the files hold. A group with a secret waits for the
     * passphrase before it can travel, and keeps the time it was made: when
     * it goes out, a newer record from another device that arrived meanwhile
     * still wins, as in the app.
     */
    public function changed(string $group, ?int $madeAt = null): void
    {
        $merged = $this->merged();
        $updatedAt = $madeAt ?? max(($this->nowMillis)(), ($merged[$group]['updatedAt'] ?? -1) + 1);
        $record = $this->ownRecord($group, $updatedAt);
        $waiting = json_decode((string) $this->settings->get(self::PENDING_AT, '{}'), true);
        $waiting = is_array($waiting) ? $waiting : [];
        if ($record === null) {
            $this->setList(self::PENDING, [...$this->list(self::PENDING), $group]);
            $this->settings->set(self::PENDING_AT, json_encode([$group => $updatedAt] + $waiting, JSON_THROW_ON_ERROR));
            return;
        }
        if (isset($waiting[$group])) {
            unset($waiting[$group]);
            $this->settings->set(self::PENDING_AT, json_encode((object) $waiting, JSON_THROW_ON_ERROR));
        }
        $this->setList(self::PENDING, array_diff($this->list(self::PENDING), [$group]));
        if ($madeAt !== null && isset($merged[$group]) && self::winner($merged[$group], $record) !== $record) {
            return;
        }
        $merged[$group] = $record;
        $this->saveMerged($merged);
        $this->markApplied($group, $record);
        $this->setList(self::LOCKED, array_diff($this->list(self::LOCKED), [$group]));
    }

    /** Pulls, applies and pushes: what a full sync and the settings page run. */
    public function run(): void
    {
        $this->pull();
        $this->push();
    }

    /**
     * Merges the other devices' files that changed since they were last read
     * and applies the groups that became newer. Returns false when there is
     * no library to read next to.
     */
    public function pull(): bool
    {
        $drive = $this->requireDrive();
        $root = $drive->listChildren(DriveClient::APP_DATA_ROOT);
        if (!ReadingChannel::hasLibrary($root)) {
            return false;
        }
        $libraryId = $this->settings->get('sync.libraryId');
        $seen = json_decode((string) $this->settings->get(self::SEEN, '{}'), true);
        $seen = is_array($seen) ? $seen : [];
        $own = $this->fileName();
        $current = [];
        $download = [];
        foreach ($root as $file) {
            if ($file['mimeType'] === DriveClient::FOLDER_MIME_TYPE || !self::isSettingsFile($file['name']) || $file['name'] === $own) {
                continue;
            }
            $mark = ($file['version'] ?? '') . '/' . $file['modifiedTime'] . '/' . ($file['size'] ?? '');
            $current[$file['id']] = $mark;
            if (($seen[$file['id']] ?? null) !== $mark && (int) ($file['size'] ?? 0) <= self::MAX_BYTES) {
                $download[] = $file['id'];
            }
        }
        $merged = $this->merged();
        foreach ($download === [] ? [] : $drive->readTexts($download) as $text) {
            $file = self::decodeFile($text, $libraryId);
            foreach ($file === null ? [] : $file['groups'] as $group => $record) {
                $merged[$group] = self::winner($merged[$group] ?? null, $record);
            }
        }
        $this->saveMerged($merged);
        $this->settings->set(self::SEEN, json_encode((object) $current, JSON_THROW_ON_ERROR));
        $this->apply();
        return true;
    }

    /**
     * Writes this device's file when its merged state changed since the last
     * push. Returns false when there was nothing to write or no library to
     * write next to (or this server never finished a full sync).
     */
    public function push(): bool
    {
        $drive = $this->requireDrive();
        $libraryId = $this->settings->get('sync.libraryId');
        if ($libraryId === null) {
            return false;
        }
        $merged = $this->merged();
        $digest = hash('sha256', $libraryId . "\n" . json_encode($merged, JSON_THROW_ON_ERROR));
        $root = $drive->listChildren(DriveClient::APP_DATA_ROOT);
        if (!ReadingChannel::hasLibrary($root)) {
            return false;
        }
        $own = array_values(array_filter($root, fn (array $f): bool => $f['name'] === $this->fileName() && $f['mimeType'] !== DriveClient::FOLDER_MIME_TYPE));
        if ($own !== [] && $this->settings->get(self::PUSHED) === $digest) {
            return false;
        }
        if ($own === [] && $merged === []) {
            return false;
        }
        usort($own, static fn (array $a, array $b): int => strcmp((string) $b['modifiedTime'], (string) $a['modifiedTime']));
        $text = self::encodeFile($libraryId, $this->deviceId, ($this->nowMillis)(), $merged);
        if ($own === []) {
            $drive->uploadText(DriveClient::APP_DATA_ROOT, $this->fileName(), self::MIME, $text);
        } else {
            $drive->updateText($own[0]['id'], self::MIME, $text);
            if (count($own) > 1) {
                $drive->deleteMany(array_map(static fn (array $f): string => $f['id'], array_slice($own, 1)));
            }
        }
        $this->settings->set(self::PUSHED, $digest);
        return true;
    }

    /**
     * Sets the passphrase here. When the files already hold a secret, it must
     * open the newest one, so every installation shares one passphrase,
     * unless the person chose a new passphrase for all of them ($replace).
     * Then the settings that waited for it are applied or sent, and the
     * secrets this server holds that the passphrase does not open (a
     * passphrase that changed) are saved again with it.
     */
    public function setPassphrase(string $passphrase, bool $replace = false): void
    {
        $passphrase = SettingsSecret::normalize($passphrase);
        if (mb_strlen($passphrase) < self::MIN_PASSPHRASE) {
            throw new HttpError(400, 'passphrase_too_short');
        }
        if (strlen($passphrase) > 1024) {
            throw new HttpError(400, 'field_too_long', 'The passphrase is too long.', ['field' => 'passphrase']);
        }
        if (!SettingsSecret::available()) {
            throw new HttpError(503, 'settings_sync_needs_openssl');
        }
        if ($this->drive !== null) {
            $this->pull();
        }
        $secret = new SettingsSecret($passphrase);
        $newest = null;
        foreach ($this->merged() as $group => $record) {
            if (!$record['deleted'] && isset(self::SECRETS[$group]) && ($newest === null || $record['updatedAt'] > $newest[1]['updatedAt'])) {
                $newest = [$group, $record];
            }
        }
        if ($newest !== null && !$replace) {
            $field = self::SECRETS[$newest[0]][0];
            if ($secret->decrypt($newest[1]['value'][$field], $newest[0], $field) === null) {
                throw new HttpError(400, 'passphrase_mismatch');
            }
        }
        $this->settings->set(self::PASSPHRASE, $this->seal($passphrase));
        $this->settings->set(self::SALT, base64_encode(random_bytes(16)));
        $this->secret = $secret;
        $this->saveKeys();
        $waiting = json_decode((string) $this->settings->get(self::PENDING_AT, '{}'), true);
        foreach ($this->list(self::PENDING) as $group) {
            $madeAt = is_array($waiting) ? ($waiting[$group] ?? null) : null;
            $this->changed($group, is_int($madeAt) ? $madeAt : null);
        }
        $this->apply();
        $merged = $this->merged();
        $applied = $this->applied();
        foreach (self::LOCAL_GROUPS as $group) {
            $record = $merged[$group] ?? null;
            if (!isset(self::SECRETS[$group]) || $record === null || $record['deleted'] || ($applied[$group] ?? null) !== self::version($record)) {
                continue;
            }
            $field = self::SECRETS[$group][0];
            // Only what this server still holds: sealing "nothing" again would clear it everywhere.
            if ($secret->decrypt($record['value'][$field], $group, $field) === null && $this->holds($group)) {
                $this->changed($group);
            }
        }
        $this->saveKeys();
        if ($this->drive !== null) {
            $this->push();
        }
    }

    /** Forgets the passphrase here only; what was sent stays encrypted in the files. */
    public function forgetPassphrase(): void
    {
        foreach ([self::PASSPHRASE, self::SALT, self::KEYS] as $name) {
            $this->settings->delete($name);
        }
        $this->secret = null;
    }

    /**
     * Applies each group whose newest record this server has not applied
     * yet. Settings saved here before the channel existed go out when the
     * files hold nothing for them, and give way when they do.
     */
    public function apply(): void
    {
        $merged = $this->merged();
        $applied = $this->applied();
        $status = $this->kindle->status();
        $ai = new AiSettings($this->settings);
        foreach (self::LOCAL_GROUPS as $group) {
            if (!isset($merged[$group]) && !isset($applied[$group])) {
                $hasLocal = match ($group) {
                    'kindleEmail' => $status['kindleEmail'] !== null,
                    'smtp' => $status['smtpReady'],
                    default => $ai->status()['hasApiKey'],
                };
                if ($hasLocal) {
                    $this->changed($group);
                }
            }
        }
        $merged = $this->merged();
        $applied = $this->applied();
        $locked = $this->list(self::LOCKED);
        foreach (self::LOCAL_GROUPS as $group) {
            $record = $merged[$group] ?? null;
            if ($record === null || ($applied[$group] ?? null) === self::version($record)) {
                continue;
            }
            if ($record['deleted']) {
                match ($group) {
                    'kindleEmail' => $this->kindle->clearEmail(),
                    'smtp' => $this->kindle->clearSmtp(),
                    default => $ai->clearApiKey(),
                };
            } elseif ($group === 'kindleEmail') {
                $this->kindle->saveEmail($record['value']['email']);
            } elseif ($group === 'openai') {
                $apiKey = $this->secret()?->decrypt($record['value']['apiKey'], 'openai', 'apiKey');
                if ($apiKey === null) {
                    $locked[] = $group;
                    continue;
                }
                $ai->saveApiKey($apiKey, $this->key->publicKey);
            } else {
                $password = $this->secret()?->decrypt($record['value']['password'], 'smtp', 'password');
                if ($password === null) {
                    $locked[] = $group;
                    continue;
                }
                $value = $record['value'];
                $this->kindle->saveSmtp($value['sender'], $value['host'], $value['port'], $value['username'], $password, $this->key->publicKey);
            }
            $this->markApplied($group, $record);
            $locked = array_diff($locked, [$group]);
        }
        $this->setList(self::LOCKED, $locked);
        $this->saveKeys();
    }

    /**
     * The groups of a settings file, or null when it is not one this version
     * reads (another format, a newer version, another library).
     *
     * @return array{deviceId: string, groups: array<string, array>}|null
     */
    public static function decodeFile(string $text, ?string $libraryId): ?array
    {
        if (strlen($text) > self::MAX_BYTES) {
            return null;
        }
        $file = json_decode($text, true, 32);
        if (!is_array($file) || ($file['format'] ?? null) !== self::FORMAT || ($file['version'] ?? null) !== self::VERSION
            || !is_string($file['deviceId'] ?? null) || !RemotePath::isSafeId($file['deviceId'])) {
            return null;
        }
        if ($libraryId !== null && is_string($file['libraryId'] ?? null) && $file['libraryId'] !== $libraryId) {
            return null;
        }
        $groups = [];
        foreach (is_array($file['groups'] ?? null) ? $file['groups'] : [] as $group => $record) {
            $clean = is_string($group) ? self::record($group, $record) : null;
            if ($clean !== null) {
                $groups[$group] = $clean;
            }
        }
        return ['deviceId' => $file['deviceId'], 'groups' => $groups];
    }

    /** @param array<string, array> $groups */
    public static function encodeFile(string $libraryId, string $deviceId, int $updatedAt, array $groups): string
    {
        ksort($groups);
        return json_encode([
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'libraryId' => $libraryId,
            'deviceId' => $deviceId,
            'updatedAt' => $updatedAt,
            'groups' => (object) $groups,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * A record in its canonical form, or null when it does not validate.
     *
     * @return array{updatedAt: int, deviceId: string, deleted: bool, value?: array}|null
     */
    public static function record(string $group, mixed $record): ?array
    {
        if (preg_match('/^[A-Za-z][A-Za-z0-9]{0,63}$/', $group) !== 1 || !is_array($record)) {
            return null;
        }
        $updatedAt = $record['updatedAt'] ?? null;
        $deviceId = $record['deviceId'] ?? null;
        $deleted = $record['deleted'] ?? null;
        if (!is_int($updatedAt) || $updatedAt < 0 || !is_string($deviceId) || !RemotePath::isSafeId($deviceId) || !is_bool($deleted)) {
            return null;
        }
        $clean = ['updatedAt' => $updatedAt, 'deviceId' => $deviceId, 'deleted' => $deleted];
        if ($deleted) {
            return $clean;
        }
        $value = $record['value'] ?? null;
        if (!is_array($value) || $value === [] || array_is_list($value)) {
            return null;
        }
        $value = match ($group) {
            'kindleEmail' => self::kindleEmailValue($value),
            'smtp' => self::smtpValue($value),
            'openai' => ($apiKey = self::secretValue($value['apiKey'] ?? null)) === null ? null : ['apiKey' => $apiKey],
            default => $value,
        };
        return $value === null ? null : $clean + ['value' => $value];
    }

    /** The record that wins (docs/settings-sync.md, Merging). */
    public static function winner(?array $a, array $b): array
    {
        if ($a === null) {
            return $b;
        }
        $order = [$a['updatedAt'] <=> $b['updatedAt'], strcmp($a['deviceId'], $b['deviceId']) <=> 0, (int) $a['deleted'] <=> (int) $b['deleted']];
        foreach ($order as $comparison) {
            if ($comparison !== 0) {
                return $comparison > 0 ? $a : $b;
            }
        }
        return strcmp(self::text($a), self::text($b)) >= 0 ? $a : $b;
    }

    private static function kindleEmailValue(array $value): ?array
    {
        $email = is_string($value['email'] ?? null) ? trim($value['email']) : '';
        return self::validAddress($email) ? ['email' => $email] : null;
    }

    /**
     * The rules every device checks records against (docs/settings-sync.md,
     * Groups), the same on each side so that all of them keep the same
     * records; values are kept as written. Each device may be stricter about
     * what it saves for itself.
     */
    private static function smtpValue(array $value): ?array
    {
        $sender = is_string($value['sender'] ?? null) ? trim($value['sender']) : '';
        $host = is_string($value['host'] ?? null) ? trim($value['host']) : '';
        $port = $value['port'] ?? null;
        $username = is_string($value['username'] ?? null) ? trim($value['username']) : '';
        $password = self::secretValue($value['password'] ?? null);
        if (!self::validAddress($sender) || !self::validText($host, 253) || preg_match('/\s/u', $host) === 1
            || !is_int($port) || $port < 1 || $port > 65535 || !self::validText($username, 320) || $password === null) {
            return null;
        }
        return ['sender' => $sender, 'host' => $host, 'port' => $port, 'username' => $username, 'password' => $password];
    }

    /** KindleMimeMessage.validAddress in the app: 3 to 254 UTF-16 units, one @ inside, nothing that breaks a header. */
    public static function validAddress(string $value): bool
    {
        $length = self::utf16Length($value);
        return $length >= 3 && $length <= 254 && substr_count($value, '@') === 1 && $value[0] !== '@' && !str_ends_with($value, '@')
            && preg_match('/[\s\x{00}-\x{1F}\x{7F}-\x{9F}<>,;:"\\\\]/u', $value) === 0;
    }

    /** 1 to $max UTF-16 units, without control characters. */
    private static function validText(string $value, int $max): bool
    {
        $length = self::utf16Length($value);
        return $length >= 1 && $length <= $max && preg_match('/[\x{00}-\x{1F}\x{7F}-\x{9F}]/u', $value) === 0;
    }

    private static function utf16Length(string $value): int
    {
        return mb_check_encoding($value, 'UTF-8') ? intdiv(strlen((string) mb_convert_encoding($value, 'UTF-16LE', 'UTF-8')), 2) : -1;
    }

    /** A secret in its canonical key order, or null. @return array<string, string|int>|null */
    private static function secretValue(mixed $secret): ?array
    {
        if (!SettingsSecret::valid($secret)) {
            return null;
        }
        return ['kdf' => $secret['kdf'], 'iterations' => $secret['iterations'], 'salt' => $secret['salt'],
            'cipher' => $secret['cipher'], 'nonce' => $secret['nonce'], 'data' => $secret['data']];
    }

    /** Whether this server has its own value for a group with a secret. */
    private function holds(string $group): bool
    {
        return $group === 'openai'
            ? (new AiSettings($this->settings))->apiKey($this->key) !== null
            : $this->kindle->status()['smtpReady'] && $this->kindle->password($this->key) !== null;
    }

    /** This server's record for a group from its own settings, or null while a secret waits for the passphrase. */
    private function ownRecord(string $group, int $updatedAt): ?array
    {
        $record = ['updatedAt' => $updatedAt, 'deviceId' => $this->deviceId, 'deleted' => false];
        $status = $this->kindle->status();
        if ($group === 'kindleEmail') {
            return $status['kindleEmail'] === null ? array_replace($record, ['deleted' => true]) : $record + ['value' => ['email' => $status['kindleEmail']]];
        }
        if ($group === 'openai') {
            $apiKey = (new AiSettings($this->settings))->apiKey($this->key);
            if ($apiKey === null) {
                return array_replace($record, ['deleted' => true]);
            }
            $secret = $this->secret();
            if ($secret === null) {
                return null;
            }
            $encrypted = $secret->encrypt($apiKey, 'openai', 'apiKey', (string) base64_decode((string) $this->settings->get(self::SALT), true));
            $this->saveKeys();
            return $record + ['value' => ['apiKey' => $encrypted]];
        }
        if ($group !== 'smtp') {
            throw new \InvalidArgumentException('This server does not keep ' . $group);
        }
        $password = $status['smtpReady'] ? $this->kindle->password($this->key) : null;
        if ($password === null) {
            return array_replace($record, ['deleted' => true]);
        }
        $secret = $this->secret();
        if ($secret === null) {
            return null;
        }
        $encrypted = $secret->encrypt($password, 'smtp', 'password', (string) base64_decode((string) $this->settings->get(self::SALT), true));
        $this->saveKeys();
        return $record + ['value' => [
            'sender' => (string) $status['senderEmail'],
            'host' => $status['smtpHost'],
            'port' => $status['smtpPort'],
            'username' => (string) $status['smtpUsername'],
            'password' => $encrypted,
        ]];
    }

    private function secret(): ?SettingsSecret
    {
        if ($this->secret === null) {
            $passphrase = $this->open($this->settings->get(self::PASSPHRASE));
            if ($passphrase === null || !SettingsSecret::available()) {
                return null;
            }
            $known = [];
            $keys = json_decode((string) $this->open($this->settings->get(self::KEYS)), true);
            foreach (is_array($keys) ? $keys : [] as $id => $key) {
                $bytes = is_string($key) ? base64_decode($key, true) : false;
                if (is_string($id) && is_string($bytes) && strlen($bytes) === 32) {
                    $known[$id] = $bytes;
                }
            }
            $this->secret = new SettingsSecret($passphrase, $known);
        }
        return $this->secret;
    }

    /** Keeps the keys derived in this request, so the next one need not derive them again. */
    private function saveKeys(): void
    {
        if ($this->secret !== null) {
            $this->settings->set(self::KEYS, $this->seal(json_encode((object) array_map('base64_encode', $this->secret->keys()), JSON_THROW_ON_ERROR)));
        }
    }

    /** @return array<string, array> */
    private function merged(): array
    {
        $merged = json_decode((string) $this->settings->get(self::MERGED, '{}'), true);
        $clean = [];
        foreach (is_array($merged) ? $merged : [] as $group => $record) {
            $record = is_string($group) ? self::record($group, $record) : null;
            if ($record !== null) {
                $clean[$group] = $record;
            }
        }
        return $clean;
    }

    private function saveMerged(array $merged): void
    {
        ksort($merged);
        $this->settings->set(self::MERGED, json_encode((object) $merged, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** @return array<string, string> */
    private function applied(): array
    {
        $applied = json_decode((string) $this->settings->get(self::APPLIED, '{}'), true);
        return is_array($applied) ? array_filter($applied, 'is_string') : [];
    }

    private function markApplied(string $group, array $record): void
    {
        $applied = $this->applied();
        $applied[$group] = self::version($record);
        $this->settings->set(self::APPLIED, json_encode((object) $applied, JSON_THROW_ON_ERROR));
    }

    private static function version(array $record): string
    {
        return $record['updatedAt'] . '/' . $record['deviceId'] . '/' . hash('sha256', self::text($record));
    }

    private static function text(array $record): string
    {
        return json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** @return list<string> */
    private function list(string $name): array
    {
        $list = json_decode((string) $this->settings->get($name, '[]'), true);
        return is_array($list) ? array_values(array_unique(array_filter($list, 'is_string'))) : [];
    }

    private function setList(string $name, array $list): void
    {
        $list = array_values(array_unique($list));
        if ($list === []) {
            $this->settings->delete($name);
        } else {
            $this->settings->set($name, json_encode($list, JSON_THROW_ON_ERROR));
        }
    }

    private function seal(string $value): string
    {
        return base64_encode(sodium_crypto_box_seal($value, $this->key->publicKey));
    }

    private function open(?string $sealed): ?string
    {
        $raw = $sealed === null ? false : base64_decode($sealed, true);
        $value = $raw === false ? false : sodium_crypto_box_seal_open($raw, $this->key->keypair());
        return is_string($value) ? $value : null;
    }

    private function requireDrive(): DriveClient
    {
        return $this->drive ?? throw new \LogicException('No Drive client');
    }

    private function fileName(): string
    {
        return self::PREFIX . $this->deviceId . '.json';
    }
}
