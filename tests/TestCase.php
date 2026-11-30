<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\App;
use Foliore\Http\Request;
use Foliore\Http\Response;

abstract class TestCase
{
    /** @var list<string> */
    private array $temporary = [];

    public function setUp(): void
    {
    }

    public function tearDown(): void
    {
        foreach ($this->temporary as $dir) {
            self::removeTree($dir);
        }
    }

    protected function assertSame(mixed $expected, mixed $actual, string $message = ''): void
    {
        if ($expected !== $actual) {
            throw new \RuntimeException(($message !== '' ? "$message: " : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
        }
    }

    protected function assertTrue(bool $condition, string $message = 'expected true'): void
    {
        if (!$condition) {
            throw new \RuntimeException($message);
        }
    }

    protected function assertFalse(bool $condition, string $message = 'expected false'): void
    {
        $this->assertTrue(!$condition, $message);
    }

    /** @param class-string<\Throwable> $class */
    protected function assertThrows(string $class, callable $work, ?string $message = null): \Throwable
    {
        try {
            $work();
        } catch (\Throwable $error) {
            if (!$error instanceof $class) {
                throw new \RuntimeException("expected $class, got " . get_class($error) . ': ' . $error->getMessage());
            }
            if ($message !== null && $error->getMessage() !== $message) {
                throw new \RuntimeException("expected message '$message', got '" . $error->getMessage() . "'");
            }
            return $error;
        }
        throw new \RuntimeException("expected $class to be thrown");
    }

    protected function temporaryDir(): string
    {
        $dir = sys_get_temp_dir() . '/foliore-test-' . bin2hex(random_bytes(6));
        mkdir($dir, 0777, true);
        $this->temporary[] = $dir;
        return $dir;
    }

    /**
     * A throwaway copy of the site: its own config.php and data folder, with
     * the real code linked in.
     */
    protected function temporarySite(): string
    {
        $root = $this->temporaryDir();
        symlink(dirname(__DIR__) . '/app', $root . '/app');
        return $root;
    }

    /**
     * @param array<string, mixed>|null $json
     * @param array<string, string> $cookies
     * @param array<string, string> $headers
     * @param array<string, string> $query more of the address's query, such as an id
     */
    protected function request(App $app, string $method, string $route, ?array $json = null, array $cookies = [], array $headers = [], string $ip = '203.0.113.7', array $query = []): Response
    {
        $server = [
            'REQUEST_METHOD' => $method,
            'REMOTE_ADDR' => $ip,
            'HTTP_HOST' => 'books.example.org',
            'SCRIPT_NAME' => '/library/index.php',
            'HTTPS' => 'on',
            'HTTP_USER_AGENT' => 'FolioreTest',
        ];
        if ($method === 'POST') {
            $server['CONTENT_TYPE'] = 'application/json';
            $server['HTTP_X_FOLIORE_REQUEST'] = '1';
        }
        foreach ($headers as $name => $value) {
            $key = $name === 'Content-Type' ? 'CONTENT_TYPE' : 'HTTP_' . strtoupper(str_replace('-', '_', $name));
            if ($value === '') {
                unset($server[$key]);
            } else {
                $server[$key] = $value;
            }
        }
        $body = $json === null ? '' : json_encode($json, JSON_THROW_ON_ERROR);
        return $app->handle(new Request($method, ['api' => $route] + $query, $server, $cookies, $body));
    }

    /**
     * A request with any query and a raw body, such as a file part.
     *
     * @param array<string, string> $query
     * @param array<string, string> $cookies
     * @param array<string, string> $headers
     */
    protected function rawRequest(App $app, string $method, array $query, string $body, array $cookies = [], array $headers = []): Response
    {
        $server = [
            'REQUEST_METHOD' => $method,
            'REMOTE_ADDR' => '203.0.113.7',
            'HTTP_HOST' => 'books.example.org',
            'SCRIPT_NAME' => '/library/index.php',
            'HTTPS' => 'on',
            'HTTP_USER_AGENT' => 'FolioreTest',
        ];
        if ($method === 'POST') {
            $server['CONTENT_TYPE'] = 'application/octet-stream';
            $server['HTTP_X_FOLIORE_REQUEST'] = '1';
        }
        foreach ($headers as $name => $value) {
            $server[$name === 'Content-Type' ? 'CONTENT_TYPE' : 'HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }
        return $app->handle(new Request($method, $query, $server, $cookies, $body));
    }

    /**
     * Writes a small EPUB for tests.
     *
     * @param array{title?: string, authors?: list<string>, language?: string, identifier?: string, publisher?: string, date?: string,
     *   description?: string, text?: string, cover?: bool|string, version?: string, extraMetadata?: string, file?: string} $options
     *   cover: true for a generated JPEG, a string for exact image bytes, false for none
     */
    protected function makeEpub(array $options = []): string
    {
        $path = $this->temporaryDir() . '/' . ($options['file'] ?? 'book.epub');
        $version = $options['version'] ?? '3.0';
        $epub3 = str_starts_with($version, '3');
        $cover = $options['cover'] ?? true;
        $coverBytes = $cover === true ? self::jpeg(600, 900, [40, 90, 160]) : ($cover === false ? null : $cover);
        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');

        $metadata = '<dc:title>' . $escape($options['title'] ?? 'A Test Book') . '</dc:title>';
        foreach ($options['authors'] ?? ['Ada Lovelace'] as $author) {
            $metadata .= '<dc:creator>' . $escape($author) . '</dc:creator>';
        }
        $metadata .= '<dc:language>' . $escape($options['language'] ?? 'en') . '</dc:language>';
        $metadata .= '<dc:identifier id="bookid">' . $escape($options['identifier'] ?? 'urn:uuid:12345678-1234-4123-8123-123456789abc') . '</dc:identifier>';
        if (isset($options['publisher'])) {
            $metadata .= '<dc:publisher>' . $escape($options['publisher']) . '</dc:publisher>';
        }
        if (isset($options['date'])) {
            $metadata .= '<dc:date>' . $escape($options['date']) . '</dc:date>';
        }
        if (isset($options['description'])) {
            $metadata .= '<dc:description>' . $escape($options['description']) . '</dc:description>';
        }
        if ($epub3) {
            $metadata .= '<meta property="dcterms:modified">2020-01-01T00:00:00Z</meta>';
        } elseif ($coverBytes !== null) {
            $metadata .= '<meta name="cover" content="cover-image"/>';
        }
        $metadata .= $options['extraMetadata'] ?? '';

        $manifest = '<item id="chapter" href="text/chapter.xhtml" media-type="application/xhtml+xml"/>';
        $manifest .= $epub3 ? '<item id="nav" href="nav.xhtml" media-type="application/xhtml+xml" properties="nav"/>' : '<item id="ncx" href="toc.ncx" media-type="application/x-dtbncx+xml"/>';
        if ($coverBytes !== null) {
            $manifest .= '<item id="cover-image" href="images/cover.jpg" media-type="image/jpeg"' . ($epub3 ? ' properties="cover-image"' : '') . '/>';
            $manifest .= '<item id="cover-page" href="text/cover.xhtml" media-type="application/xhtml+xml"/>';
        }
        $opf = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<package xmlns="http://www.idpf.org/2007/opf" version="' . $version . '" unique-identifier="bookid">'
            . '<metadata xmlns:dc="http://purl.org/dc/elements/1.1/">' . $metadata . '</metadata>'
            . '<manifest>' . $manifest . '</manifest>'
            . '<spine' . ($epub3 ? '' : ' toc="ncx"') . '>' . ($coverBytes !== null ? '<itemref idref="cover-page"/>' : '') . '<itemref idref="chapter"/></spine>'
            . '</package>';

        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('mimetype', 'application/epub+zip');
        $zip->setCompressionName('mimetype', \ZipArchive::CM_STORE);
        $zip->addFromString('META-INF/container.xml', '<?xml version="1.0"?><container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container">'
            . '<rootfiles><rootfile full-path="OEBPS/content.opf" media-type="application/oebps-package+xml"/></rootfiles></container>');
        $zip->addFromString('OEBPS/content.opf', $opf);
        $zip->addFromString('OEBPS/text/chapter.xhtml', '<?xml version="1.0" encoding="UTF-8"?><html xmlns="http://www.w3.org/1999/xhtml"><head><title>Chapter</title></head><body><p>'
            . $escape($options['text'] ?? 'Once upon a time.') . '</p></body></html>');
        if ($epub3) {
            $zip->addFromString('OEBPS/nav.xhtml', '<?xml version="1.0" encoding="UTF-8"?><html xmlns="http://www.w3.org/1999/xhtml" xmlns:epub="http://www.idpf.org/2007/ops"><head><title>Contents</title></head>'
                . '<body><nav epub:type="toc"><ol><li><a href="text/chapter.xhtml">Chapter</a></li></ol></nav></body></html>');
        } else {
            $zip->addFromString('OEBPS/toc.ncx', '<?xml version="1.0" encoding="UTF-8"?><ncx xmlns="http://www.daisy.org/z3986/2005/ncx/" version="2005-1"><navMap>'
                . '<navPoint id="p1" playOrder="1"><navLabel><text>Chapter</text></navLabel><content src="text/chapter.xhtml"/></navPoint></navMap></ncx>');
        }
        if ($coverBytes !== null) {
            $zip->addFromString('OEBPS/images/cover.jpg', $coverBytes);
            $zip->addFromString('OEBPS/text/cover.xhtml', '<?xml version="1.0" encoding="UTF-8"?><html xmlns="http://www.w3.org/1999/xhtml"><head><title>Cover</title></head>'
                . '<body><img src="../images/cover.jpg" alt="Cover"/></body></html>');
        }
        $zip->close();
        return $path;
    }

    /** @param array{0: int, 1: int, 2: int} $color */
    protected static function jpeg(int $width, int $height, array $color): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, $color[0], $color[1], $color[2]));
        imagefilledrectangle($image, intdiv($width, 4), intdiv($height, 4), intdiv($width, 2), intdiv($height, 2), (int) imagecolorallocate($image, 250, 240, 200));
        ob_start();
        imagejpeg($image, null, 90);
        imagedestroy($image);
        return (string) ob_get_clean();
    }

    /** @return array<string, mixed> */
    protected static function body(Response $response): array
    {
        return json_decode($response->body, true, 32, JSON_THROW_ON_ERROR);
    }

    protected static function errorCode(Response $response): ?string
    {
        return self::body($response)['error']['code'] ?? null;
    }

    protected static function cookieValue(Response $response, string $name): ?string
    {
        foreach ($response->cookies as $cookie) {
            if ($cookie['name'] === $name) {
                return $cookie['value'];
            }
        }
        return null;
    }

    public static function removeTree(string $dir): void
    {
        if (is_link($dir) || is_file($dir)) {
            @unlink($dir);
            return;
        }
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::removeTree($dir . '/' . $entry);
            }
        }
        @rmdir($dir);
    }
}
