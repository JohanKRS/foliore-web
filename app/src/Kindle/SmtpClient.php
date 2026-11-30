<?php

declare(strict_types=1);

namespace Foliore\Kindle;

/**
 * Sends the books by SMTP (SmtpEmailSender in the app). Port 465 starts with
 * TLS; any other port must offer STARTTLS. The server's certificate is always
 * checked, and the password is only sent once the connection is encrypted.
 */
final class SmtpClient
{
    public const IMPLICIT_TLS_PORT = 465;
    private const LOCAL_NAME = 'foliore.local';

    /** @var resource|null */
    private $socket = null;
    private bool $tls = false;
    private string $host = '';

    /**
     * @param array<string, mixed> $tlsOptions extra SSL context options (the tests trust their own certificate)
     */
    public function __construct(
        private readonly array $tlsOptions = [],
        private readonly int $timeout = 30,
    ) {
    }

    /** @param list<array{path: string, name: string}> $attachments */
    public function send(Credentials $credentials, string $subject, string $body, array $attachments, int $now): SendResult
    {
        if (!MimeMessage::validAddress($credentials->senderEmail) || !MimeMessage::validAddress($credentials->kindleEmail) || $attachments === []) {
            return new SendResult(SendResult::FAILED, 'invalid');
        }
        $sizes = [];
        foreach ($attachments as $attachment) {
            if (!is_file($attachment['path'])) {
                return new SendResult(SendResult::FAILED, 'invalid');
            }
            $sizes[] = (int) filesize($attachment['path']);
        }
        if (!MessageLimits::smtp()->accepts($sizes)) {
            return new SendResult(SendResult::TOO_LARGE);
        }

        $uploading = false;
        $accepted = false;
        try {
            $this->open($credentials->smtpHost, $credentials->smtpPort);
            $this->expect([220], 'connect');
            $features = $this->ehlo();
            if (!$this->tls) {
                if (!$features['starttls']) {
                    throw new SmtpFailure('tls', 'The server does not offer STARTTLS on this port.');
                }
                $this->command('STARTTLS', [220], 'tls');
                $this->startTls();
                $features = $this->ehlo();
            }
            $this->authenticate($credentials->smtpUsername, $credentials->smtpPassword, $features['auth']);
            $this->command('MAIL FROM:<' . $credentials->senderEmail . '>', [250], 'rejected');
            $this->command('RCPT TO:<' . $credentials->kindleEmail . '>', [250, 251], 'rejected');
            $this->command('DATA', [354], 'rejected');
            $uploading = true;
            $this->data(static function (callable $write) use ($credentials, $subject, $body, $attachments, $now): void {
                MimeMessage::write($write, $credentials->senderEmail, $credentials->kindleEmail, $subject, $body, $attachments, $now);
            });
            $this->expect([250], 'rejected');
            $accepted = true;
            // A failure while closing an accepted message must not invite a second send.
            try {
                $this->command('QUIT', [221], 'rejected');
            } catch (\Throwable) {
            }
            return new SendResult(SendResult::SENT);
        } catch (SmtpFailure $failure) {
            if ($accepted) {
                return new SendResult(SendResult::SENT);
            }
            if ($uploading && !$failure->replied) {
                return new SendResult(SendResult::UNKNOWN, $failure->reason, $failure->detail);
            }
            return new SendResult(SendResult::FAILED, $failure->reason, $failure->detail);
        } catch (\Throwable $error) {
            if ($accepted) {
                return new SendResult(SendResult::SENT);
            }
            return new SendResult($uploading ? SendResult::UNKNOWN : SendResult::FAILED, 'connect', self::clip($error->getMessage()));
        } finally {
            $this->close();
        }
    }

    private function open(string $host, int $port): void
    {
        $this->host = $host;
        $context = stream_context_create(['ssl' => array_replace([
            'verify_peer' => true,
            'verify_peer_name' => true,
            'peer_name' => $host,
            'allow_self_signed' => false,
            'SNI_enabled' => true,
            'disable_compression' => true,
        ], $this->tlsOptions)]);
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client('tcp://' . $host . ':' . $port, $errno, $errstr, $this->timeout, STREAM_CLIENT_CONNECT, $context);
        if ($socket === false) {
            throw new SmtpFailure('connect', self::clip($errstr !== '' ? $errstr : 'Connection failed (' . $errno . ')'));
        }
        stream_set_timeout($socket, $this->timeout);
        $this->socket = $socket;
        $this->tls = false;
        if ($port === self::IMPLICIT_TLS_PORT) {
            $this->startTls();
        }
    }

    private function startTls(): void
    {
        $method = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
        if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) {
            $method |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
        }
        error_clear_last();
        $enabled = @stream_socket_enable_crypto($this->socket, true, $method);
        if ($enabled !== true) {
            $last = error_get_last();
            throw new SmtpFailure('tls', self::clip(is_array($last) ? (string) $last['message'] : 'TLS handshake failed'));
        }
        $this->tls = true;
    }

    /** @return array{starttls: bool, auth: list<string>} */
    private function ehlo(): array
    {
        $lines = $this->command('EHLO ' . self::LOCAL_NAME, [250], 'rejected');
        $features = ['starttls' => false, 'auth' => []];
        foreach ($lines as $line) {
            $keyword = strtoupper(trim(substr($line, 4)));
            if ($keyword === 'STARTTLS') {
                $features['starttls'] = true;
            } elseif (preg_match('/^AUTH[ =](.*)$/', $keyword, $match) === 1) {
                $features['auth'] = array_values(array_filter(preg_split('/\s+/', trim($match[1])) ?: []));
            }
        }
        return $features;
    }

    /** @param list<string> $methods what the server offers */
    private function authenticate(string $username, string $password, array $methods): void
    {
        if (!$this->tls) {
            throw new SmtpFailure('tls', 'Refusing to send the password without TLS.');
        }
        if ($methods !== [] && !in_array('LOGIN', $methods, true) && in_array('PLAIN', $methods, true)) {
            $this->command('AUTH PLAIN ' . base64_encode("\0" . $username . "\0" . $password), [235], 'auth');
            return;
        }
        $this->command('AUTH LOGIN', [334], 'auth');
        $this->command(base64_encode($username), [334], 'auth');
        $this->command(base64_encode($password), [235], 'auth');
    }

    /**
     * @param list<int> $codes
     * @return list<string> the reply's lines
     */
    private function command(string $command, array $codes, string $reason): array
    {
        $this->write($command . "\r\n", $reason);
        return $this->expect($codes, $reason);
    }

    /**
     * @param list<int> $codes
     * @return list<string>
     */
    private function expect(array $codes, string $reason): array
    {
        $lines = [];
        while (true) {
            $line = fgets($this->socket, 4096);
            if ($line === false) {
                $meta = stream_get_meta_data($this->socket);
                // No answer is a problem with the connection, whatever step it was.
                throw new SmtpFailure('connect', $meta['timed_out'] ? 'The server did not answer in time.' : 'The server closed the connection.');
            }
            $line = rtrim($line, "\r\n");
            $lines[] = $line;
            if (count($lines) > 200) {
                throw new SmtpFailure($reason, 'The server sent too long a reply.');
            }
            if (strlen($line) < 4 || $line[3] !== '-') {
                break;
            }
        }
        $code = (int) substr($lines[0], 0, 3);
        if (!in_array($code, $codes, true)) {
            throw new SmtpFailure($reason, self::clip(end($lines) ?: (string) $code), true);
        }
        return $lines;
    }

    /** Writes the message after DATA, doubling a dot that starts a line, and ends it with a lone dot. */
    private function data(callable $writeMessage): void
    {
        $lineStart = true;
        $buffer = '';
        $writeMessage(function (string $part) use (&$lineStart, &$buffer): void {
            if ($part === '') {
                return;
            }
            $out = ($lineStart && $part[0] === '.' ? '.' : '') . str_replace("\n.", "\n..", $part);
            $lineStart = str_ends_with($part, "\n");
            $buffer .= $out;
            if (strlen($buffer) >= 65536) {
                $this->write($buffer, 'connect');
                $buffer = '';
            }
        });
        $this->write($buffer . ($lineStart ? '' : "\r\n") . ".\r\n", 'connect');
    }

    private function write(string $data, string $reason): void
    {
        $length = strlen($data);
        $offset = 0;
        while ($offset < $length) {
            $written = @fwrite($this->socket, $offset === 0 ? $data : substr($data, $offset));
            if ($written === false || $written === 0) {
                $meta = stream_get_meta_data($this->socket);
                throw new SmtpFailure($reason, $meta['timed_out'] ? 'The server did not answer in time.' : 'The connection was lost.');
            }
            $offset += $written;
        }
    }

    private function close(): void
    {
        if (is_resource($this->socket)) {
            @fclose($this->socket);
        }
        $this->socket = null;
        $this->tls = false;
    }

    private static function clip(string $text): string
    {
        $clean = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text));
        return mb_strlen($clean) > 200 ? mb_substr($clean, 0, 200) . '…' : $clean;
    }
}
