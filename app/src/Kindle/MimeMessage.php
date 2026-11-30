<?php

declare(strict_types=1);

namespace Foliore\Kindle;

/**
 * The e-mail with the books attached (KindleMimeMessage in the app). The
 * attachments are read and encoded in parts, so a message of any size is
 * written without holding it in memory.
 */
final class MimeMessage
{
    public const MAX_ATTACHMENT_BYTES = 25_000_000;
    /** 57 bytes become one 76-character base64 line. */
    private const CHUNK = 57 * 1024;

    /** An address that is safe to put between angle brackets in a header or an SMTP command. */
    public static function validAddress(string $value): bool
    {
        $length = strlen($value);
        return $length >= 3 && $length <= 254
            && substr_count($value, '@') === 1 && $value[0] !== '@' && $value[$length - 1] !== '@'
            && preg_match('/[\s\x00-\x1F\x7F<>,;:"\\\\]/u', $value) !== 1;
    }

    /**
     * @param callable(string): void $write receives the message in parts
     * @param list<array{path: string, name: string}> $attachments
     */
    public static function write(callable $write, string $from, string $to, string $subject, string $body, array $attachments, int $now): void
    {
        if (!self::validAddress($from) || !self::validAddress($to)) {
            throw new \InvalidArgumentException('Invalid address');
        }
        if ($attachments === [] || count($attachments) > MessageLimits::MAX_FILES) {
            throw new \InvalidArgumentException('Invalid attachments');
        }
        $total = 0;
        foreach ($attachments as $attachment) {
            $total += (int) @filesize($attachment['path']);
        }
        if ($total > self::MAX_ATTACHMENT_BYTES) {
            throw new \InvalidArgumentException('Attachments too large');
        }

        $boundary = 'foliore-' . bin2hex(random_bytes(16));
        $line = static function (string $value = '') use ($write): void {
            $write($value . "\r\n");
        };
        $domain = substr($from, strpos($from, '@') + 1);

        $line("From: <$from>");
        $line("To: <$to>");
        $line('Date: ' . gmdate('D, d M Y H:i:s', $now) . ' +0000');
        $line('Message-ID: <' . bin2hex(random_bytes(16)) . '@' . $domain . '>');
        $clean = (string) preg_replace('/[\r\n]+/', ' ', $subject);
        $characters = array_slice(mb_str_split($clean, 1, 'UTF-8'), 0, 250);
        foreach (array_chunk($characters === [] ? [''] : $characters, 10) as $index => $chunk) {
            $line(($index === 0 ? 'Subject: ' : ' ') . '=?UTF-8?B?' . base64_encode(implode('', $chunk)) . '?=');
        }
        $line('MIME-Version: 1.0');
        $line("Content-Type: multipart/mixed; boundary=\"$boundary\"");
        $line();
        $line("--$boundary");
        $line('Content-Type: text/plain; charset=UTF-8');
        $line('Content-Transfer-Encoding: base64');
        $line();
        $write(chunk_split(base64_encode($body), 76, "\r\n"));

        $read = 0;
        foreach ($attachments as $attachment) {
            $name = (string) preg_replace('/[\r\n"\\\\]/', '_', $attachment['name']);
            $ascii = mb_substr((string) preg_replace('/[^\x20-\x7E]/u', '_', $name), 0, 120);
            $encoded = rawurlencode($name);
            $line("--$boundary");
            $line('Content-Type: application/epub+zip');
            $line('Content-Disposition: attachment;');
            $line(" filename=\"$ascii\";");
            if (strlen($encoded) <= 600) {
                $line(" filename*=UTF-8''$encoded");
            } else {
                // RFC 2231 continuations keep long Unicode names below SMTP's line limit.
                preg_match_all('/%[0-9A-Fa-f]{2}|./', $encoded, $tokens);
                $chunks = array_chunk($tokens[0], 16);
                $last = count($chunks) - 1;
                foreach ($chunks as $index => $chunk) {
                    $line(" filename*$index*=" . ($index === 0 ? "UTF-8''" : '') . implode('', $chunk) . ($index === $last ? '' : ';'));
                }
            }
            $line('Content-Transfer-Encoding: base64');
            $line();
            $input = @fopen($attachment['path'], 'rb');
            if ($input === false) {
                throw new \RuntimeException('Cannot read an attachment');
            }
            try {
                // Only whole 57-byte groups are encoded before the end, so the lines stay
                // 76 characters and no padding lands in the middle of the file.
                $pending = '';
                while (!feof($input)) {
                    $part = fread($input, self::CHUNK);
                    if ($part === false) {
                        throw new \RuntimeException('Cannot read an attachment');
                    }
                    $read += strlen($part);
                    if ($read > self::MAX_ATTACHMENT_BYTES) {
                        throw new \InvalidArgumentException('Attachments too large');
                    }
                    $pending .= $part;
                    $whole = strlen($pending) - strlen($pending) % 57;
                    if ($whole > 0) {
                        $write(chunk_split(base64_encode(substr($pending, 0, $whole)), 76, "\r\n"));
                        $pending = substr($pending, $whole);
                    }
                }
                if ($pending !== '') {
                    $write(chunk_split(base64_encode($pending), 76, "\r\n"));
                }
            } finally {
                fclose($input);
            }
        }
        $line("--$boundary--");
    }
}
