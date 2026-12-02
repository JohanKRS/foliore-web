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
    private const TEXT_LANGUAGE = 'ai.textLanguage';
    /** Tags and the About text in each book's own language, or in the language Foliore is shown in. */
    public const TEXT_LANGUAGES = ['book', 'app'];

    public function __construct(private readonly Settings $settings)
    {
    }

    /** @return array{hasApiKey: bool, textLanguage: string} */
    public function status(): array
    {
        return ['hasApiKey' => $this->settings->get(self::API_KEY) !== null, 'textLanguage' => $this->textLanguage()];
    }

    /** 'book' (the default) or 'app'. */
    public function textLanguage(): string
    {
        $value = $this->settings->get(self::TEXT_LANGUAGE);
        return in_array($value, self::TEXT_LANGUAGES, true) ? $value : 'book';
    }

    public function saveTextLanguage(string $value): bool
    {
        if (!in_array($value, self::TEXT_LANGUAGES, true)) {
            return false;
        }
        $this->settings->set(self::TEXT_LANGUAGE, $value);
        return true;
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
