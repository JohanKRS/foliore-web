<?php

declare(strict_types=1);

namespace Foliore\Storage;

use Foliore\Install\Installer;
use Foliore\Security\LibraryKey;
use PDO;

/**
 * Encrypted files in data/blobs. Each blob has its own random key, sealed to
 * the library's public key, and its content is split in 64 KiB parts with
 * libsodium's secretstream (XChaCha20-Poly1305), so files of any size are
 * encrypted and decrypted without holding them in memory. A blob is
 * authenticated as a whole: a changed, swapped, reordered or cut file does not
 * open.
 *
 * Layout: "FOLIORE" 0x01 | sealed file key (80 bytes) | stream header (24 bytes) | parts.
 */
final class BlobStore
{
    public const MAGIC = "FOLIORE\x01";
    private const PART = 65536;

    private readonly string $dir;

    public function __construct(private readonly PDO $pdo, string $dataDir)
    {
        $this->dir = $dataDir . '/blobs';
    }

    /** @return array{id: string, sha256: string, size: int} */
    public function putFile(string $path, string $publicKey, int $now): array
    {
        $input = @fopen($path, 'rb');
        if ($input === false) {
            throw new \RuntimeException('Cannot read the file to store');
        }
        try {
            return $this->write($input, $publicKey, $now);
        } finally {
            fclose($input);
        }
    }

    /** @return array{id: string, sha256: string, size: int} */
    public function putString(string $data, string $publicKey, int $now): array
    {
        $input = fopen('php://memory', 'w+b');
        fwrite($input, $data);
        rewind($input);
        try {
            return $this->write($input, $publicKey, $now);
        } finally {
            fclose($input);
        }
    }

    /**
     * Decrypts a blob, handing each part to $out.
     *
     * @param callable(string): void $out
     */
    public function read(string $id, LibraryKey $key, callable $out): void
    {
        $input = $this->open($id);
        try {
            $header = fread($input, strlen(self::MAGIC) + SODIUM_CRYPTO_BOX_SEALBYTES + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES
                + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
            $sealedLength = SODIUM_CRYPTO_BOX_SEALBYTES + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES;
            if ($header === false || strlen($header) !== strlen(self::MAGIC) + $sealedLength + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES
                || !str_starts_with($header, self::MAGIC)) {
                throw new BlobError('Damaged file');
            }
            $fileKey = sodium_crypto_box_seal_open(substr($header, strlen(self::MAGIC), $sealedLength), $key->keypair());
            if ($fileKey === false) {
                throw new BlobError('This file was locked with another library key');
            }
            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull(substr($header, strlen(self::MAGIC) + $sealedLength), $fileKey);
            $finished = false;
            while (!$finished) {
                $part = self::readFully($input, self::PART + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES);
                if ($part === '') {
                    throw new BlobError('The file is incomplete');
                }
                $result = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $part, $id);
                if ($result === false) {
                    throw new BlobError('Damaged file');
                }
                [$plain, $tag] = $result;
                $finished = $tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
                if ($plain !== '') {
                    $out($plain);
                }
            }
            if (fread($input, 1) !== '') {
                throw new BlobError('Damaged file');
            }
        } finally {
            fclose($input);
        }
    }

    public function readString(string $id, LibraryKey $key, int $maxBytes): string
    {
        $data = '';
        $this->read($id, $key, static function (string $part) use (&$data, $maxBytes): void {
            if (strlen($data) + strlen($part) > $maxBytes) {
                throw new BlobError('File exceeds the size limit');
            }
            $data .= $part;
        });
        return $data;
    }

    /** Decrypts a blob into a (temporary) file. */
    public function readToFile(string $id, LibraryKey $key, string $path): void
    {
        $output = fopen($path, 'wb');
        if ($output === false) {
            throw new \RuntimeException('Cannot write a temporary file');
        }
        try {
            $this->read($id, $key, static function (string $part) use ($output): void {
                if (fwrite($output, $part) !== strlen($part)) {
                    throw new \RuntimeException('Cannot write a temporary file');
                }
            });
        } finally {
            fclose($output);
        }
    }

    /** Checksum and size of the plain content. @return array{sha256: string, size: int, createdAt: int}|null */
    public function info(string $id): ?array
    {
        $statement = $this->pdo->prepare('SELECT sha256, size, created_at FROM blob WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch();
        return $row === false ? null : ['sha256' => (string) $row['sha256'], 'size' => (int) $row['size'], 'createdAt' => (int) $row['created_at']];
    }

    /** Deletes the given blobs that nothing refers to any more. */
    public function deleteUnused(array $ids): void
    {
        $unique = array_values(array_unique(array_filter($ids, 'is_string')));
        if ($unique === []) {
            return;
        }
        $delete = $this->pdo->prepare('DELETE FROM blob WHERE id = ?');
        $unlink = [];
        $work = function () use ($unique, $delete, &$unlink): void {
            foreach ($unique as $id) {
                if ($this->isReferenced($id)) {
                    continue;
                }
                $delete->execute([$id]);
                if (self::validId($id)) {
                    $unlink[] = $this->path($id);
                }
            }
        };
        Database::transaction($this->pdo, static function () use ($unique, $delete, &$unlink, $work): void {
            $work();
        });
        foreach ($unlink as $path) {
            @unlink($path);
        }
    }

    public function count(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM blob')->fetchColumn();
    }

    public static function validId(string $id): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $id) === 1;
    }

    private function isReferenced(string $id): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT 1 FROM book WHERE original_file_path = :id
             UNION ALL SELECT 1 FROM book WHERE prepared_file_path = :id
             UNION ALL SELECT 1 FROM book WHERE cover_image_path = :id
             UNION ALL SELECT 1 FROM book WHERE cover_thumb_path = :id
             UNION ALL SELECT 1 FROM book_original WHERE blob_id = :id
             UNION ALL SELECT 1 FROM upload WHERE blob_id = :id
             UNION ALL SELECT 1 FROM upload WHERE source_blob_id = :id
             UNION ALL SELECT 1 FROM cover_history WHERE cover_blob = :id
             UNION ALL SELECT 1 FROM cover_history WHERE thumb_blob = :id
             LIMIT 1'
        );
        $statement->execute(['id' => $id]);
        return $statement->fetchColumn() !== false;
    }

    /**
     * @param resource $input
     * @return array{id: string, sha256: string, size: int}
     */
    private function write($input, string $publicKey, int $now): array
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0750, true) && !is_dir($this->dir)) {
            throw new \RuntimeException('Cannot create the folder for book files');
        }
        $id = Installer::uuid();
        $final = $this->path($id);
        $temporary = $final . '.tmp';
        $output = fopen($temporary, 'xb');
        if ($output === false) {
            throw new \RuntimeException('Cannot write a book file');
        }
        $hash = hash_init('sha256');
        $size = 0;
        try {
            $fileKey = sodium_crypto_secretstream_xchacha20poly1305_keygen();
            [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($fileKey);
            self::writeFully($output, self::MAGIC . sodium_crypto_box_seal($fileKey, $publicKey) . $header);
            $current = self::readFully($input, self::PART);
            do {
                $next = $current === '' ? '' : self::readFully($input, self::PART);
                $last = $next === '';
                hash_update($hash, $current);
                $size += strlen($current);
                self::writeFully($output, sodium_crypto_secretstream_xchacha20poly1305_push(
                    $state,
                    $current,
                    $id,
                    $last ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE,
                ));
                $current = $next;
            } while (!$last);
            sodium_memzero($fileKey);
        } catch (\Throwable $error) {
            fclose($output);
            @unlink($temporary);
            throw $error;
        }
        fclose($output);
        @chmod($temporary, 0640);
        if (!@rename($temporary, $final)) {
            @unlink($temporary);
            throw new \RuntimeException('Cannot write a book file');
        }
        $sha256 = hash_final($hash);
        try {
            $this->pdo->prepare('INSERT INTO blob (id, sha256, size, created_at) VALUES (?, ?, ?, ?)')->execute([$id, $sha256, $size, $now]);
        } catch (\Throwable $error) {
            @unlink($final);
            throw $error;
        }
        return ['id' => $id, 'sha256' => $sha256, 'size' => $size];
    }

    /** @return resource */
    private function open(string $id)
    {
        if (!self::validId($id)) {
            throw new BlobError('Unknown file');
        }
        $input = @fopen($this->path($id), 'rb');
        if ($input === false) {
            throw new BlobError('The book file is missing from the data folder');
        }
        return $input;
    }

    private function path(string $id): string
    {
        return $this->dir . '/' . $id;
    }

    /** @param resource $stream */
    private static function readFully($stream, int $length): string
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
    private static function writeFully($stream, string $data): void
    {
        if (fwrite($stream, $data) !== strlen($data)) {
            throw new \RuntimeException('Cannot write a book file (is the disk full?)');
        }
    }
}
