<?php

declare(strict_types=1);

namespace Foliore\Sharing;

/**
 * One file of a share link, encrypted with the link's key: libsodium's
 * secretstream (XChaCha20-Poly1305) in 64 KiB parts, as the library's own
 * files are (see Storage\BlobStore), so a book of any size is written and
 * sent without holding it in memory. The file is authenticated as a whole and
 * bound to its place in the link: a changed, cut or swapped file does not open.
 *
 * Layout: "FOLIORES" 0x01 | stream header (24 bytes) | parts.
 */
final class ShareFile
{
    public const MAGIC = "FOLIORES\x01";
    private const PART = 65536;

    /**
     * Writes what $source produces, encrypted, to $path.
     *
     * @param callable(callable(string): void): void $source hands the content, in parts of any size, to its argument
     * @return int the content's size
     */
    public static function write(string $path, string $key, string $place, callable $source): int
    {
        $output = @fopen($path, 'xb');
        if ($output === false) {
            throw new \RuntimeException('Cannot write the shared file');
        }
        $size = 0;
        try {
            [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
            self::put($output, self::MAGIC . $header);
            $pending = '';
            $source(static function (string $data) use (&$pending, &$state, &$size, $output, $place): void {
                $pending .= $data;
                $size += strlen($data);
                // The last part is written at the end, with the tag that closes the stream.
                while (strlen($pending) > self::PART) {
                    self::put($output, sodium_crypto_secretstream_xchacha20poly1305_push(
                        $state,
                        substr($pending, 0, self::PART),
                        $place,
                        SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE,
                    ));
                    $pending = substr($pending, self::PART);
                }
            });
            self::put($output, sodium_crypto_secretstream_xchacha20poly1305_push(
                $state,
                $pending,
                $place,
                SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL,
            ));
        } catch (\Throwable $error) {
            fclose($output);
            @unlink($path);
            throw $error;
        }
        fclose($output);
        @chmod($path, 0640);
        return $size;
    }

    /**
     * Decrypts $path, handing each part to $out. Throws ShareError when the
     * key is another link's or the file is damaged, before anything is handed
     * out for the first part.
     *
     * @param callable(string): void $out
     */
    public static function read(string $path, string $key, string $place, callable $out): void
    {
        $input = @fopen($path, 'rb');
        if ($input === false) {
            throw new ShareError('The shared file is missing');
        }
        try {
            $header = self::get($input, strlen(self::MAGIC) + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
            if (strlen($header) !== strlen(self::MAGIC) + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES || !str_starts_with($header, self::MAGIC)) {
                throw new ShareError('Damaged shared file');
            }
            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull(substr($header, strlen(self::MAGIC)), $key);
            $finished = false;
            while (!$finished) {
                $part = self::get($input, self::PART + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES);
                if ($part === '') {
                    throw new ShareError('The shared file is incomplete');
                }
                $result = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $part, $place);
                if ($result === false) {
                    throw new ShareError('The shared file does not open with this link');
                }
                [$plain, $tag] = $result;
                $finished = $tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
                if ($plain !== '') {
                    $out($plain);
                }
            }
            if (fread($input, 1) !== '') {
                throw new ShareError('Damaged shared file');
            }
        } finally {
            fclose($input);
        }
    }

    /** The whole content, for a file known to be small (a cover). */
    public static function readString(string $path, string $key, string $place): string
    {
        $data = '';
        self::read($path, $key, $place, static function (string $part) use (&$data): void {
            $data .= $part;
        });
        return $data;
    }

    /** @param resource $stream */
    private static function get($stream, int $length): string
    {
        $data = '';
        while (strlen($data) < $length && !feof($stream)) {
            $chunk = fread($stream, $length - strlen($data));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $data .= $chunk;
        }
        return $data;
    }

    /** @param resource $stream */
    private static function put($stream, string $data): void
    {
        if (fwrite($stream, $data) !== strlen($data)) {
            throw new \RuntimeException('Cannot write the shared file (is the disk full?)');
        }
    }
}
