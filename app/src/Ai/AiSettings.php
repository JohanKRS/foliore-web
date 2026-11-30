<?php

declare(strict_types=1);

namespace Foliore\Ai;

use Foliore\Security\LibraryKey;
use Foliore\Storage\Settings;

/**
 * The optional OpenAI API key (AiPreferenceRepository in the app), sealed
 * with the library's public key like the SMTP password, so it only opens
 * while someone is signed in.
 */
final class AiSettings
{
    private const API_KEY = 'ai.openai.apiKey';

    public function __construct(private readonly Settings $settings)
    {
    }

    /** @return array{hasApiKey: bool} */
    public function status(): array
    {
        return ['hasApiKey' => $this->settings->get(self::API_KEY) !== null];
    }

    /** Printable ASCII without spaces, as OpenAI's keys are. */
    public static function validKey(string $key): bool
    {
        return strlen($key) >= 8 && strlen($key) <= 512 && preg_match('/^[\x21-\x7E]+$/', $key) === 1;
    }

    public function saveApiKey(string $apiKey, string $publicKey): bool
    {
        $clean = trim($apiKey);
        if (!self::validKey($clean)) {
            return false;
        }
        $this->settings->set(self::API_KEY, base64_encode(sodium_crypto_box_seal($clean, $publicKey)));
        return true;
    }

    public function clearApiKey(): void
    {
        $this->settings->delete(self::API_KEY);
    }

    /** The key, or null when there is none or it does not open. */
    public function apiKey(LibraryKey $key): ?string
    {
        $sealed = $this->settings->get(self::API_KEY);
        $raw = $sealed === null ? false : base64_decode($sealed, true);
        $apiKey = $raw === false ? false : sodium_crypto_box_seal_open($raw, $key->keypair());
        return is_string($apiKey) ? $apiKey : null;
    }
}
