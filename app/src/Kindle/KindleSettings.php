<?php

declare(strict_types=1);

namespace Foliore\Kindle;

use Foliore\Security\LibraryKey;
use Foliore\Storage\Settings;

/**
 * The Kindle address and the SMTP sender (KindleEmailPreferenceRepository in
 * the app). The SMTP password is sealed with the library's public key, like
 * the Google sign-in, so it only opens while someone is signed in.
 */
final class KindleSettings
{
    public const DEFAULT_HOST = 'smtp.gmail.com';
    public const DEFAULT_PORT = 587;
    private const EMAIL = 'kindle.email';
    private const SENDER = 'kindle.sender';
    private const HOST = 'kindle.smtp.host';
    private const PORT = 'kindle.smtp.port';
    private const USERNAME = 'kindle.smtp.username';
    private const PASSWORD = 'kindle.smtp.password';

    public function __construct(private readonly Settings $settings)
    {
    }

    /** @return array{kindleEmail: ?string, senderEmail: ?string, smtpHost: string, smtpPort: int, smtpUsername: ?string, hasSmtpPassword: bool, smtpReady: bool, ready: bool} */
    public function status(): array
    {
        $status = [
            'kindleEmail' => $this->settings->get(self::EMAIL),
            'senderEmail' => $this->settings->get(self::SENDER),
            'smtpHost' => $this->settings->get(self::HOST) ?? self::DEFAULT_HOST,
            'smtpPort' => (int) ($this->settings->get(self::PORT) ?? self::DEFAULT_PORT),
            'smtpUsername' => $this->settings->get(self::USERNAME),
            'hasSmtpPassword' => $this->settings->get(self::PASSWORD) !== null,
        ];
        $status['smtpReady'] = $status['senderEmail'] !== null && $status['smtpHost'] !== ''
            && $status['smtpPort'] >= 1 && $status['smtpPort'] <= 65535
            && $status['smtpUsername'] !== null && $status['hasSmtpPassword'];
        $status['ready'] = $status['kindleEmail'] !== null && $status['smtpReady'];
        return $status;
    }

    public static function validEmail(string $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_EMAIL) !== false && MimeMessage::validAddress($value);
    }

    /** A host name or IPv4 address, nothing that could change the connection's scheme. */
    public static function validHost(string $value): bool
    {
        return strlen($value) <= 253 && preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,62})(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,62}))*$/', $value) === 1;
    }

    public function saveEmail(string $email): bool
    {
        $clean = trim($email);
        if (!self::validEmail($clean)) {
            return false;
        }
        $this->settings->set(self::EMAIL, $clean);
        return true;
    }

    public function clearEmail(): void
    {
        $this->settings->delete(self::EMAIL);
    }

    /** An empty password keeps the saved one. */
    public function saveSmtp(string $sender, string $host, int $port, string $username, string $password, string $publicKey): bool
    {
        $sender = trim($sender);
        $host = strtolower(trim($host));
        $username = trim($username);
        $password = trim($password);
        $keep = $password === '' && $this->settings->get(self::PASSWORD) !== null;
        if (!self::validEmail($sender) || !self::validHost($host) || $port < 1 || $port > 65535
            || $username === '' || strlen($username) > 320 || preg_match('/[\x00-\x1F\x7F]/', $username) === 1
            || (!$keep && $password === '') || strlen($password) > 1024) {
            return false;
        }
        $this->settings->set(self::SENDER, $sender);
        $this->settings->set(self::HOST, $host);
        $this->settings->set(self::PORT, (string) $port);
        $this->settings->set(self::USERNAME, $username);
        if (!$keep) {
            $this->settings->set(self::PASSWORD, base64_encode(sodium_crypto_box_seal($password, $publicKey)));
        }
        return true;
    }

    public function clearSmtp(): void
    {
        foreach ([self::SENDER, self::HOST, self::PORT, self::USERNAME, self::PASSWORD] as $key) {
            $this->settings->delete($key);
        }
    }

    /** The SMTP password, or null when there is none or it does not open. */
    public function password(LibraryKey $key): ?string
    {
        $sealed = $this->settings->get(self::PASSWORD);
        $raw = $sealed === null ? false : base64_decode($sealed, true);
        $password = $raw === false ? false : sodium_crypto_box_seal_open($raw, $key->keypair());
        return is_string($password) ? $password : null;
    }

    /** Everything needed to send, or null while something is missing or the password does not open. */
    public function credentials(LibraryKey $key): ?Credentials
    {
        $status = $this->status();
        if (!$status['ready']) {
            return null;
        }
        $password = $this->password($key);
        if ($password === null) {
            return null;
        }
        return new Credentials(
            (string) $status['kindleEmail'],
            (string) $status['senderEmail'],
            $status['smtpHost'],
            $status['smtpPort'],
            (string) $status['smtpUsername'],
            $password,
        );
    }
}
