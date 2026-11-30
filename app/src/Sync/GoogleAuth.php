<?php

declare(strict_types=1);

namespace Foliore\Sync;

use Foliore\Config;
use Foliore\Http\HttpError;
use Foliore\Security\LibraryKey;
use Foliore\Security\SecretBox;
use Foliore\Storage\Settings;

/**
 * Google sign-in for the sync, with the "desktop app" OAuth client of the
 * Foliore project: the only kind of client that reaches the same hidden Drive
 * folder as the Android app from any domain. Google sends the person back to
 * http://127.0.0.1:8765, which does not load; they paste that address here and
 * the code in it is exchanged with PKCE.
 *
 * The client comes from config.php ('google_client_id', 'google_client_secret')
 * or from app/google-client.php, which only the release ZIP contains: Google
 * treats a desktop client's secret as public, but it is still kept out of the
 * repository. A copy built from the source code needs its own client, and then
 * sees its own Drive folder, not the app's.
 *
 * The refresh token is sealed with the library's public key, so it can only be
 * used while someone is signed in to Foliore Web. Disconnecting forgets it here
 * and never revokes it: revoking would sign out every Foliore device.
 */
final class GoogleAuth
{
    public const SCOPE = 'https://www.googleapis.com/auth/drive.appdata';
    public const REDIRECT_URI = 'http://127.0.0.1:8765';
    public const CLIENT_FILE = '/app/google-client.php';
    public const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';
    public const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    private const PENDING = 'sync.google.pending';
    private const ACCOUNT = 'sync.google.account';
    private const REFRESH = 'sync.google.refresh';
    private const ACCESS = 'sync.google.access';
    private const PENDING_SECONDS = 1800;

    /**
     * @param array{id: string, secret: string}|null $client
     * @param (\Closure(string, array<string, string>): array{status: int, body: string})|null $post form POST, replaced by tests
     */
    public function __construct(
        private readonly Settings $settings,
        private readonly ?array $client,
        private readonly SecretBox $box,
        private readonly int $now,
        private readonly ?\Closure $post = null,
    ) {
    }

    /** @return array{id: string, secret: string}|null */
    public static function client(Config $config): ?array
    {
        $id = $config->get('google_client_id');
        $secret = $config->get('google_client_secret');
        if (!is_string($id) || !is_string($secret)) {
            $file = $config->root . self::CLIENT_FILE;
            $values = is_file($file) ? (static fn (string $path): mixed => include $path)($file) : null;
            $id = is_array($values) ? ($values['client_id'] ?? null) : null;
            $secret = is_array($values) ? ($values['client_secret'] ?? null) : null;
        }
        return is_string($id) && is_string($secret) && $id !== '' && $secret !== '' ? ['id' => $id, 'secret' => $secret] : null;
    }

    public function available(): bool
    {
        return $this->client !== null;
    }

    public function connected(): bool
    {
        return self::isConnected($this->settings);
    }

    /** connected(), without a client: for the pages that only need to know. */
    public static function isConnected(Settings $settings): bool
    {
        return $settings->get(self::REFRESH) !== null;
    }

    public function account(): ?string
    {
        return $this->settings->get(self::ACCOUNT);
    }

    /** The Google address to open; the next finish() must come back with its state. */
    public function start(): string
    {
        $client = $this->requireClient();
        $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        $state = bin2hex(random_bytes(16));
        $this->settings->set(self::PENDING, $this->box->seal(json_encode(['verifier' => $verifier, 'state' => $state, 'at' => $this->now], JSON_THROW_ON_ERROR)));
        return self::AUTH_URL . '?' . http_build_query([
            'client_id' => $client['id'],
            'redirect_uri' => self::REDIRECT_URI,
            'response_type' => 'code',
            'scope' => self::SCOPE,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'state' => $state,
            'access_type' => 'offline',
            'prompt' => 'consent',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Exchanges the code in the address Google sent the person to.
     *
     * @param \Closure(string): string $account the Google account of an access token
     * @return string the account
     */
    public function finish(string $pasted, LibraryKey $key, \Closure $account): string
    {
        $client = $this->requireClient();
        $sealed = $this->settings->get(self::PENDING);
        $pending = $sealed === null ? null : json_decode($this->box->open($sealed), true);
        if (!is_array($pending) || $this->now - (int) $pending['at'] > self::PENDING_SECONDS) {
            throw new HttpError(400, 'google_not_started');
        }
        [$code, $state, $error] = self::parse($pasted);
        if ($error !== null) {
            throw new HttpError(400, 'google_denied');
        }
        if ($code === null) {
            throw new HttpError(400, 'google_no_code');
        }
        if ($state !== null && !hash_equals((string) $pending['state'], $state)) {
            throw new HttpError(400, 'google_state_mismatch');
        }
        $tokens = $this->token([
            'client_id' => $client['id'],
            'client_secret' => $client['secret'],
            'code' => $code,
            'code_verifier' => (string) $pending['verifier'],
            'grant_type' => 'authorization_code',
            'redirect_uri' => self::REDIRECT_URI,
        ], 'google_code_rejected');
        if (!isset($tokens['refresh_token']) || !is_string($tokens['refresh_token'])) {
            throw new HttpError(502, 'google_no_refresh_token');
        }
        if (!str_contains(' ' . ($tokens['scope'] ?? self::SCOPE) . ' ', ' ' . self::SCOPE . ' ')) {
            throw new HttpError(400, 'google_scope_missing');
        }
        $email = $account((string) $tokens['access_token']);
        $this->settings->delete(self::PENDING);
        $this->settings->set(self::REFRESH, self::seal($tokens['refresh_token'], $key));
        $this->settings->set(self::ACCOUNT, $email);
        $this->cacheAccess($tokens, $key);
        return $email;
    }

    /** A valid access token, refreshed when the cached one is about to expire. */
    public function accessToken(LibraryKey $key): string
    {
        $refresh = $this->settings->get(self::REFRESH);
        if ($refresh === null) {
            throw new SyncError('authorization', 'Not connected to Google');
        }
        $cached = $this->settings->get(self::ACCESS);
        if ($cached !== null) {
            $access = json_decode((string) self::open($cached, $key), true);
            if (is_array($access) && (int) $access['until'] > $this->now) {
                return (string) $access['token'];
            }
        }
        $client = $this->client ?? throw new SyncError('authorization', 'No Google client configured');
        $token = self::open($refresh, $key);
        if ($token === null) {
            throw new SyncError('authorization', 'Stored Google sign-in cannot be opened');
        }
        try {
            $tokens = $this->token([
                'client_id' => $client['id'],
                'client_secret' => $client['secret'],
                'refresh_token' => $token,
                'grant_type' => 'refresh_token',
            ], 'google_refresh_rejected');
        } catch (HttpError $error) {
            throw new SyncError($error->status === 502 ? 'unavailable' : 'authorization', $error->getMessage(), $error);
        }
        $this->cacheAccess($tokens, $key);
        return (string) $tokens['access_token'];
    }

    /** Forgets the sign-in on this server only. */
    public function disconnect(): void
    {
        foreach ([self::PENDING, self::REFRESH, self::ACCESS, self::ACCOUNT] as $setting) {
            $this->settings->delete($setting);
        }
    }

    /**
     * The code, state and error in what the person pasted: the whole address,
     * its query, or just the code.
     *
     * @return array{0: ?string, 1: ?string, 2: ?string}
     */
    public static function parse(string $pasted): array
    {
        $text = trim($pasted);
        if ($text === '') {
            return [null, null, null];
        }
        $query = str_contains($text, '?') ? substr($text, strpos($text, '?') + 1) : (str_contains($text, '=') ? $text : null);
        if ($query === null) {
            return [preg_match('/^[A-Za-z0-9\/_.\-~]{10,1000}$/D', $text) === 1 ? $text : null, null, null];
        }
        $query = explode('#', $query, 2)[0];
        parse_str($query, $values);
        $value = static fn (string $key): ?string => isset($values[$key]) && is_string($values[$key]) && $values[$key] !== '' ? $values[$key] : null;
        return [$value('code'), $value('state'), $value('error')];
    }

    /** @param array<string, string> $form */
    private function token(array $form, string $rejected): array
    {
        $response = ($this->post ?? self::curlPost(...))(self::TOKEN_URL, $form);
        if ($response['status'] === 0 || $response['status'] >= 500 || $response['status'] === 429) {
            throw new HttpError(502, 'google_unavailable');
        }
        $body = json_decode($response['body'], true);
        if ($response['status'] !== 200 || !is_array($body) || !isset($body['access_token']) || !is_string($body['access_token'])) {
            throw new HttpError(400, $rejected);
        }
        return $body;
    }

    private function cacheAccess(array $tokens, LibraryKey $key): void
    {
        $until = $this->now + max(60, (int) ($tokens['expires_in'] ?? 3600)) - 120;
        $this->settings->set(self::ACCESS, self::seal(json_encode(['token' => $tokens['access_token'], 'until' => $until], JSON_THROW_ON_ERROR), $key));
    }

    /** @return array{id: string, secret: string} */
    private function requireClient(): array
    {
        return $this->client ?? throw new HttpError(409, 'google_client_missing');
    }

    private static function seal(string $value, LibraryKey $key): string
    {
        return base64_encode(sodium_crypto_box_seal($value, $key->publicKey));
    }

    private static function open(string $sealed, LibraryKey $key): ?string
    {
        $raw = base64_decode($sealed, true);
        $value = $raw === false ? false : sodium_crypto_box_seal_open($raw, $key->keypair());
        return $value === false ? null : $value;
    }

    /** @param array<string, string> $form @return array{status: int, body: string} */
    private static function curlPost(string $url, array $form): array
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($form, '', '&'),
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded', 'User-Agent: FolioreWeb drive-sync'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $body = curl_exec($curl);
        $status = $body === false ? 0 : (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        return ['status' => $status, 'body' => is_string($body) ? $body : ''];
    }
}
