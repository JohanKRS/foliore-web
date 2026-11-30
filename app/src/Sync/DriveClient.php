<?php

declare(strict_types=1);

namespace Foliore\Sync;

/**
 * The few Google Drive v3 calls the sync needs, in the hidden app folder
 * (scope drive.appdata), with curl. Mirrors GoogleDriveApiClient.kt: the same
 * fields, upload types and error rules. $baseUrl is only changed by the tests,
 * which run a fake Drive.
 *
 * @phpstan-type DriveFile array{id: string, name: string, mimeType: string, modifiedTime: ?string, size: ?string, parents: list<string>, version: ?string, sha256Checksum: ?string}
 */
final class DriveClient
{
    public const FOLDER_MIME_TYPE = 'application/vnd.google-apps.folder';
    public const APP_DATA_ROOT = 'appDataFolder';
    private const FILE_FIELDS = 'id,name,mimeType,modifiedTime,size,parents,version,sha256Checksum';
    private const RESUMABLE_THRESHOLD = 5 * 1024 * 1024;
    private const MAX_TEXT = 32 * 1024 * 1024;
    private const PARALLEL = 6;

    /** The server's clock from the last response's Date header, in milliseconds. */
    public ?int $serverTimeMillis = null;
    public int $requests = 0;

    /** @param \Closure(float): void|null $sleep */
    public function __construct(
        private readonly string $accessToken,
        private readonly string $baseUrl = 'https://www.googleapis.com',
        private readonly ?\Closure $sleep = null,
    ) {
    }

    /** @return list<DriveFile> */
    public function listChildren(string $parentId): array
    {
        return $this->listFiles("'" . self::escapeQuery($parentId) . "' in parents and trashed = false");
    }

    /** @return list<DriveFile> every file and folder in the app folder */
    public function listAll(): array
    {
        return $this->listFiles('trashed = false');
    }

    /** @return array{emailAddress: ?string, displayName: ?string} */
    public function about(): array
    {
        $user = $this->json('GET', '/drive/v3/about?fields=' . rawurlencode('user(emailAddress,displayName)'))['user'] ?? [];
        return [
            'emailAddress' => isset($user['emailAddress']) ? (string) $user['emailAddress'] : null,
            'displayName' => isset($user['displayName']) ? (string) $user['displayName'] : null,
        ];
    }

    /** @return DriveFile */
    public function createFolder(string $parentId, string $name): array
    {
        $body = self::encode(['name' => $name, 'mimeType' => self::FOLDER_MIME_TYPE, 'parents' => [$parentId]]);
        return self::file($this->json('POST', '/drive/v3/files?fields=' . rawurlencode(self::FILE_FIELDS), $body, 'application/json; charset=UTF-8', retry: false));
    }

    public function readText(string $fileId): string
    {
        $response = $this->send($this->request('GET', '/drive/v3/files/' . rawurlencode($fileId) . '?alt=media'), true);
        if (strlen($response['body']) > self::MAX_TEXT) {
            throw new SyncError('failed', 'Sync record too large');
        }
        return $response['body'];
    }

    /**
     * Downloads several small files at once.
     *
     * @param list<string> $fileIds
     * @return array<string, string> texts by file id
     */
    public function readTexts(array $fileIds): array
    {
        $texts = [];
        foreach (array_chunk(array_values(array_unique($fileIds)), self::PARALLEL) as $chunk) {
            $requests = [];
            foreach ($chunk as $id) {
                $requests[$id] = $this->request('GET', '/drive/v3/files/' . rawurlencode($id) . '?alt=media');
            }
            foreach ($this->sendMany($requests) as $id => $response) {
                $texts[$id] = $response['body'];
            }
        }
        return $texts;
    }

    public function download(string $fileId, string $destination): void
    {
        $attempt = 0;
        while (true) {
            $output = fopen($destination, 'wb');
            if ($output === false) {
                throw new SyncError('failed', 'Cannot write a temporary file');
            }
            $request = $this->request('GET', '/drive/v3/files/' . rawurlencode($fileId) . '?alt=media');
            $request['output'] = $output;
            try {
                $this->send($request, false);
                return;
            } catch (DriveError $error) {
                if (!$error->isRetryable() || ++$attempt >= 3) {
                    throw $error;
                }
                $this->pause($attempt);
            } finally {
                fclose($output);
            }
        }
    }

    /** @return DriveFile */
    public function uploadFile(string $parentId, string $name, string $mimeType, string $source): array
    {
        $size = filesize($source);
        if ($size === false) {
            throw new SyncError('failed', 'Missing upload source');
        }
        if ($size < self::RESUMABLE_THRESHOLD) {
            return $this->uploadMultipart($parentId, $name, $mimeType, (string) file_get_contents($source));
        }
        $metadata = self::encode(['name' => $name, 'mimeType' => $mimeType, 'parents' => [$parentId]]);
        $start = $this->request('POST', '/upload/drive/v3/files?uploadType=resumable&fields=' . rawurlencode(self::FILE_FIELDS), $metadata,
            'application/json; charset=UTF-8', ['X-Upload-Content-Type: ' . $mimeType, 'X-Upload-Content-Length: ' . $size]);
        $location = $this->send($start, false)['headers']['location'] ?? null;
        if ($location === null) {
            throw new SyncError('unavailable', 'Missing Drive resumable upload location');
        }
        $input = fopen($source, 'rb');
        if ($input === false) {
            throw new SyncError('failed', 'Missing upload source');
        }
        try {
            $put = $this->request('PUT', $location, null, $mimeType);
            $put['input'] = $input;
            $put['inputSize'] = $size;
            return self::file(self::decode($this->send($put, false)['body']));
        } finally {
            fclose($input);
        }
    }

    /** @return DriveFile */
    public function uploadText(string $parentId, string $name, string $mimeType, string $text): array
    {
        return $this->uploadMultipart($parentId, $name, $mimeType, $text);
    }

    /** Replaces a small file's content in place, keeping its id and name. @return DriveFile */
    public function updateText(string $fileId, string $mimeType, string $text): array
    {
        return self::file($this->json('PATCH', '/upload/drive/v3/files/' . rawurlencode($fileId) . '?uploadType=media&fields=' . rawurlencode(self::FILE_FIELDS),
            $text, $mimeType));
    }

    public function delete(string $fileId): void
    {
        $this->deleteMany([$fileId]);
    }

    /** Deletes files and folders (with what they hold); a missing file counts as deleted. @param list<string> $fileIds */
    public function deleteMany(array $fileIds): void
    {
        foreach (array_chunk(array_values(array_unique($fileIds)), self::PARALLEL) as $chunk) {
            $requests = [];
            foreach ($chunk as $id) {
                $requests[$id] = $this->request('DELETE', '/drive/v3/files/' . rawurlencode($id));
                $requests[$id]['allow404'] = true;
            }
            $this->sendMany($requests);
        }
    }

    /** @return list<DriveFile> */
    private function listFiles(string $query): array
    {
        $files = [];
        $pageToken = null;
        do {
            $path = '/drive/v3/files?spaces=appDataFolder&pageSize=1000&fields=' . rawurlencode('nextPageToken,files(' . self::FILE_FIELDS . ')')
                . '&q=' . rawurlencode($query) . ($pageToken !== null ? '&pageToken=' . rawurlencode($pageToken) : '');
            $page = $this->json('GET', $path);
            foreach ($page['files'] ?? [] as $file) {
                if (is_array($file)) {
                    $files[] = self::file($file);
                }
            }
            $pageToken = isset($page['nextPageToken']) && is_string($page['nextPageToken']) ? $page['nextPageToken'] : null;
        } while ($pageToken !== null);
        return $files;
    }

    /** @return DriveFile */
    private function uploadMultipart(string $parentId, string $name, string $mimeType, string $bytes): array
    {
        $boundary = 'foliore-' . bin2hex(random_bytes(12));
        $body = "--$boundary\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n"
            . self::encode(['name' => $name, 'mimeType' => $mimeType, 'parents' => [$parentId]])
            . "\r\n--$boundary\r\nContent-Type: $mimeType\r\n\r\n" . $bytes . "\r\n--$boundary--\r\n";
        return self::file($this->json('POST', '/upload/drive/v3/files?uploadType=multipart&fields=' . rawurlencode(self::FILE_FIELDS),
            $body, "multipart/related; boundary=$boundary", retry: false));
    }

    private function json(string $method, string $path, ?string $body = null, ?string $contentType = null, bool $retry = true): array
    {
        return self::decode($this->send($this->request($method, $path, $body, $contentType), $retry)['body']);
    }

    /** @param list<string> $headers */
    private function request(string $method, string $path, ?string $body = null, ?string $contentType = null, array $headers = []): array
    {
        $headers[] = 'Authorization: Bearer ' . $this->accessToken;
        $headers[] = 'Accept: application/json';
        if ($contentType !== null) {
            $headers[] = 'Content-Type: ' . $contentType;
        }
        return [
            'method' => $method,
            'url' => str_starts_with($path, 'http') ? $path : $this->baseUrl . $path,
            'body' => $body,
            'headers' => $headers,
        ];
    }

    /** @return array{status: int, body: string, headers: array<string, string>} */
    private function send(array $request, bool $retry): array
    {
        $attempt = 0;
        while (true) {
            try {
                return $this->sendMany([0 => $request])[0];
            } catch (DriveError $error) {
                if (!$retry || !$error->isRetryable() || ++$attempt >= 3) {
                    throw $error;
                }
                $this->pause($attempt);
            }
        }
    }

    /**
     * @param array<array-key, array> $requests
     * @return array<array-key, array{status: int, body: string, headers: array<string, string>}>
     */
    private function sendMany(array $requests): array
    {
        $multi = curl_multi_init();
        $handles = [];
        $headers = [];
        foreach ($requests as $key => $request) {
            $handle = curl_init();
            $headers[$key] = [];
            $options = [
                CURLOPT_URL => $request['url'],
                CURLOPT_CUSTOMREQUEST => $request['method'],
                CURLOPT_HTTPHEADER => array_merge($request['headers'], ['User-Agent: FolioreWeb drive-sync', 'Expect:']),
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT => 600,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
                CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$headers, $key): int {
                    $parts = explode(':', $line, 2);
                    if (count($parts) === 2) {
                        $headers[$key][strtolower(trim($parts[0]))] = trim($parts[1]);
                    }
                    return strlen($line);
                },
            ];
            if (isset($request['output'])) {
                $options[CURLOPT_FILE] = $request['output'];
            } else {
                $options[CURLOPT_RETURNTRANSFER] = true;
            }
            if (isset($request['input'])) {
                $options[CURLOPT_UPLOAD] = true;
                $options[CURLOPT_INFILE] = $request['input'];
                $options[CURLOPT_INFILESIZE] = $request['inputSize'];
                $options[CURLOPT_CUSTOMREQUEST] = $request['method'];
            } elseif ($request['body'] !== null) {
                $options[CURLOPT_POSTFIELDS] = $request['body'];
            } elseif ($request['method'] !== 'GET') {
                $options[CURLOPT_POSTFIELDS] = '';
            }
            curl_setopt_array($handle, $options);
            curl_multi_add_handle($multi, $handle);
            $handles[$key] = $handle;
            $this->requests++;
        }
        do {
            $status = curl_multi_exec($multi, $running);
            if ($running > 0) {
                curl_multi_select($multi, 1.0);
            }
        } while ($running > 0 && $status === CURLM_OK);
        $responses = [];
        $failure = null;
        foreach ($handles as $key => $handle) {
            $code = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            $errno = curl_errno($handle);
            $body = isset($requests[$key]['output']) ? '' : (string) curl_multi_getcontent($handle);
            if (isset($headers[$key]['date'])) {
                $time = strtotime($headers[$key]['date']);
                if ($time !== false) {
                    $this->serverTimeMillis = $time * 1000;
                }
            }
            if ($errno !== 0 || $code === 0) {
                $failure ??= new DriveError(0, 'Network error: ' . curl_error($handle));
            } elseif (($code < 200 || $code > 299) && !($code === 404 && !empty($requests[$key]['allow404']))) {
                $failure ??= new DriveError($code, substr($body, 0, 4000));
            }
            $responses[$key] = ['status' => $code, 'body' => $body, 'headers' => $headers[$key]];
            curl_multi_remove_handle($multi, $handle);
            curl_close($handle);
        }
        curl_multi_close($multi);
        if ($failure !== null) {
            throw $failure;
        }
        return $responses;
    }

    private function pause(int $attempt): void
    {
        $seconds = [0.5, 1.5, 4.0][$attempt - 1] ?? 4.0;
        if ($this->sleep !== null) {
            ($this->sleep)($seconds);
        } else {
            usleep((int) ($seconds * 1_000_000));
        }
    }

    /** @return DriveFile */
    private static function file(array $data): array
    {
        if (!isset($data['id'], $data['name'], $data['mimeType'])) {
            throw new SyncError('unavailable', 'Unexpected Drive response');
        }
        return [
            'id' => (string) $data['id'],
            'name' => (string) $data['name'],
            'mimeType' => (string) $data['mimeType'],
            'modifiedTime' => isset($data['modifiedTime']) ? (string) $data['modifiedTime'] : null,
            'size' => isset($data['size']) ? (string) $data['size'] : null,
            'parents' => array_values(array_map('strval', is_array($data['parents'] ?? null) ? $data['parents'] : [])),
            'version' => isset($data['version']) ? (string) $data['version'] : null,
            'sha256Checksum' => isset($data['sha256Checksum']) ? (string) $data['sha256Checksum'] : null,
        ];
    }

    private static function decode(string $body): array
    {
        $data = json_decode($body, true);
        if (!is_array($data)) {
            throw new SyncError('unavailable', 'Unexpected Drive response');
        }
        return $data;
    }

    private static function encode(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private static function escapeQuery(string $value): string
    {
        return str_replace(["\\", "'"], ["\\\\", "\\'"], $value);
    }

    public static function timeMillis(?string $time): int
    {
        if ($time === null) {
            return 0;
        }
        try {
            $date = new \DateTimeImmutable($time);
        } catch (\Exception) {
            return 0;
        }
        return (int) $date->format('U') * 1000 + (int) $date->format('v');
    }
}
