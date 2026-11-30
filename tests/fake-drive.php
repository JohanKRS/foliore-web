<?php

/*
 * A small Google Drive v3 for tests, run with PHP's built-in server:
 *
 *   FAKE_DRIVE_DIR=/tmp/x php -S 127.0.0.1:PORT tests/fake-drive.php
 *
 * Only the hidden app folder and the calls DriveClient makes: listing with
 * paging, about, folders, multipart and resumable uploads, downloads and
 * deletes. Files live in FAKE_DRIVE_DIR. Requests need "Bearer good-token".
 * FAKE_DRIVE_DIR/faults.json may hold a list of HTTP statuses: each request
 * answers with the next one instead, to test retries and errors.
 */

declare(strict_types=1);

const ROOT = 'appdata-root';
const FOLDER = 'application/vnd.google-apps.folder';

$dir = (string) getenv('FAKE_DRIVE_DIR');
$pageSize = max(1, (int) (getenv('FAKE_DRIVE_PAGE') ?: 1000));
@mkdir("$dir/content", 0777, true);
$lock = fopen("$dir/lock", 'c');
flock($lock, LOCK_EX);

$index = is_file("$dir/files.json") ? json_decode((string) file_get_contents("$dir/files.json"), true) : [];
$save = static function () use (&$index, $dir): void {
    file_put_contents("$dir/files.json", json_encode($index, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
};
$reply = static function (int $status, mixed $body = null, array $headers = []): never {
    http_response_code($status);
    foreach ($headers as $name => $value) {
        header("$name: $value", true, $status); // a Location header would turn the status into 302
    }
    if ($body !== null) {
        header('Content-Type: application/json; charset=UTF-8');
        echo is_string($body) ? $body : json_encode($body, JSON_UNESCAPED_SLASHES);
    }
    exit;
};
$error = static fn (int $status, string $reason = 'error') => $reply($status, ['error' => ['code' => $status, 'message' => $reason, 'errors' => [['reason' => $reason]]]]);

$method = $_SERVER['REQUEST_METHOD'];
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
parse_str((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_QUERY), $query);
file_put_contents("$dir/requests.log", "$method $path " . ($query['uploadType'] ?? '') . "\n", FILE_APPEND);

$faults = is_file("$dir/faults.json") ? json_decode((string) file_get_contents("$dir/faults.json"), true) : [];
if ($faults !== []) {
    $status = array_shift($faults);
    file_put_contents("$dir/faults.json", json_encode($faults));
    $error((int) $status, $status === 403 ? 'rateLimitExceeded' : 'backendError');
}
if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer ' . (getenv('FAKE_DRIVE_TOKEN') ?: 'good-token')) {
    $error(401, 'authError');
}

$public = static function (string $id) use (&$index): array {
    $file = $index[$id];
    $result = ['id' => $id] + array_intersect_key($file, array_flip(['name', 'mimeType', 'modifiedTime', 'parents', 'version']));
    if ($file['mimeType'] !== FOLDER) {
        $result['size'] = (string) $file['size'];
        $result['sha256Checksum'] = $file['sha256Checksum'];
    }
    return $result;
};
$create = static function (array $metadata, ?string $content) use (&$index, $dir, $save, $public): array {
    $id = 'f' . bin2hex(random_bytes(8));
    $parents = array_map(static fn (string $p): string => $p === 'appDataFolder' ? ROOT : $p, $metadata['parents'] ?? [ROOT]);
    $index[$id] = [
        'name' => (string) $metadata['name'],
        'mimeType' => (string) ($metadata['mimeType'] ?? 'application/octet-stream'),
        'parents' => $parents,
        'modifiedTime' => gmdate('Y-m-d\TH:i:s.000\Z', (int) (getenv('FAKE_DRIVE_TIME') ?: time())),
        'version' => '1',
        'size' => strlen((string) $content),
        'sha256Checksum' => hash('sha256', (string) $content),
    ];
    if ($content !== null) {
        file_put_contents("$dir/content/$id", $content);
    }
    $save();
    return $public($id);
};

if ($method === 'GET' && $path === '/drive/v3/about') {
    $reply(200, ['user' => ['emailAddress' => 'reader@example.com', 'displayName' => 'Reader']]);
}
if ($method === 'GET' && $path === '/drive/v3/files') {
    $q = (string) ($query['q'] ?? '');
    $parent = preg_match("/^'([^']+)' in parents/", $q, $m) === 1 ? ($m[1] === 'appDataFolder' ? ROOT : $m[1]) : null;
    $ids = array_values(array_filter(array_keys($index), static fn (string $id): bool => $parent === null || in_array($parent, $index[$id]['parents'], true)));
    sort($ids);
    $offset = (int) ($query['pageToken'] ?? 0);
    $page = array_slice($ids, $offset, min($pageSize, (int) ($query['pageSize'] ?? 1000)));
    $body = ['files' => array_map($public, $page)];
    if ($offset + count($page) < count($ids)) {
        $body['nextPageToken'] = (string) ($offset + count($page));
    }
    $reply(200, $body);
}
if ($method === 'POST' && $path === '/drive/v3/files') {
    $reply(200, $create(json_decode((string) file_get_contents('php://input'), true), null));
}
if (preg_match('#^/drive/v3/files/([A-Za-z0-9_-]+)$#', $path, $m) === 1) {
    $id = $m[1];
    if (!isset($index[$id])) {
        $error(404, 'notFound');
    }
    if ($method === 'GET' && ($query['alt'] ?? '') === 'media') {
        http_response_code(200);
        header('Content-Type: application/octet-stream');
        readfile("$dir/content/$id");
        exit;
    }
    if ($method === 'DELETE') {
        $remove = static function (string $id) use (&$remove, &$index, $dir): void {
            foreach (array_keys($index) as $child) {
                if (isset($index[$child]) && in_array($id, $index[$child]['parents'], true)) {
                    $remove($child);
                }
            }
            unset($index[$id]);
            @unlink("$dir/content/$id");
        };
        $remove($id);
        $save();
        $reply(204);
    }
}
if ($method === 'POST' && $path === '/upload/drive/v3/files' && ($query['uploadType'] ?? '') === 'multipart') {
    $body = (string) file_get_contents('php://input');
    if (preg_match('/boundary=([^;]+)/', (string) $_SERVER['CONTENT_TYPE'], $m) !== 1) {
        $error(400, 'badRequest');
    }
    $parts = explode('--' . $m[1], $body);
    $metadata = json_decode(explode("\r\n\r\n", $parts[1], 2)[1], true);
    $content = substr(explode("\r\n\r\n", $parts[2], 2)[1], 0, -2);
    $reply(200, $create($metadata, $content));
}
if ($method === 'PATCH' && preg_match('#^/upload/drive/v3/files/([A-Za-z0-9_-]+)$#', $path, $m) === 1 && ($query['uploadType'] ?? '') === 'media') {
    if (!isset($index[$m[1]])) {
        $error(404, 'notFound');
    }
    $content = (string) file_get_contents('php://input');
    file_put_contents("$dir/content/{$m[1]}", $content);
    $index[$m[1]]['size'] = strlen($content);
    $index[$m[1]]['sha256Checksum'] = hash('sha256', $content);
    $index[$m[1]]['version'] = (string) ((int) $index[$m[1]]['version'] + 1);
    $index[$m[1]]['modifiedTime'] = gmdate('Y-m-d\TH:i:s.000\Z', (int) (getenv('FAKE_DRIVE_TIME') ?: time()));
    $save();
    $reply(200, $public($m[1]));
}
if ($method === 'POST' && $path === '/upload/drive/v3/files' && ($query['uploadType'] ?? '') === 'resumable') {
    $session = bin2hex(random_bytes(8));
    file_put_contents("$dir/session-$session.json", (string) file_get_contents('php://input'));
    $host = $_SERVER['HTTP_HOST'];
    $reply(200, '', ['Location' => "http://$host/upload/drive/v3/files?uploadType=resumable&upload_id=$session"]);
}
if ($method === 'PUT' && $path === '/upload/drive/v3/files' && isset($query['upload_id'])) {
    $file = "$dir/session-" . preg_replace('/[^a-f0-9]/', '', (string) $query['upload_id']) . '.json';
    if (!is_file($file)) {
        $error(404, 'notFound');
    }
    $metadata = json_decode((string) file_get_contents($file), true);
    unlink($file);
    $reply(200, $create($metadata, (string) file_get_contents('php://input')));
}
$error(400, 'unsupported ' . $method . ' ' . $path);
