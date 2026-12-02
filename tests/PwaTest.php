<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\App;
use Foliore\Assets;
use Foliore\Http\Request;
use Foliore\Pwa;

/**
 * Foliore as an installable app: the manifest, the service worker and what
 * the page says about them.
 */
final class PwaTest extends TestCase
{
    /** A throwaway site with the real assets too, so the stamp and the files are Foliore's own. */
    private function site(): App
    {
        $root = $this->temporarySite();
        symlink(dirname(__DIR__) . '/assets', $root . '/assets');
        return new App($root);
    }

    private function get(App $app, array $query, string $userAgent = ''): \Foliore\Http\Response
    {
        return $app->handle(new Request('GET', $query, [
            'REQUEST_METHOD' => 'GET',
            'HTTP_HOST' => 'books.example.org',
            'SCRIPT_NAME' => '/library/index.php',
            'HTTPS' => 'on',
            'HTTP_USER_AGENT' => $userAgent,
        ], []));
    }

    public function testManifest(): void
    {
        $root = dirname(__DIR__);
        $response = $this->get($this->site(), ['pwa' => 'manifest']);
        $this->assertSame(200, $response->status);
        $this->assertTrue(str_starts_with($response->headers['Content-Type'], 'application/manifest+json'));
        $this->assertSame('no-cache', $response->headers['Cache-Control']);
        $manifest = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('Foliore', $manifest['name']);
        $this->assertSame('./', $manifest['scope']);
        $this->assertSame('./index.php', $manifest['start_url']);
        $this->assertSame('standalone', $manifest['display']);
        // Android's status bar for the installed app, where the browser paints it: black.
        $this->assertSame('#000000', $manifest['theme_color']);
        // Nobody chose a theme here: the app opens dark, as for "follow the system".
        $this->assertSame(Pwa::DARK, $manifest['background_color']);
        $this->assertSame('Cookie', $response->headers['Vary']);
        $sizes = [];
        foreach ($manifest['icons'] as $icon) {
            $file = $root . '/' . explode('?', $icon['src'])[0];
            $this->assertTrue(is_file($file), "{$icon['src']} is missing");
            $size = getimagesize($file);
            $this->assertSame($icon['sizes'], "{$size[0]}x{$size[1]}", $icon['src']);
            $sizes[] = $icon['purpose'] . ' ' . $icon['sizes'];
        }
        // Chrome asks for a 192 and a 512 icon to offer the installation; Android masks the maskable ones.
        foreach (['any 192x192', 'any 512x512', 'maskable 192x192', 'maskable 512x512'] as $wanted) {
            $this->assertTrue(in_array($wanted, $sizes, true), "no $wanted icon");
        }
    }

    public function testServiceWorker(): void
    {
        $root = dirname(__DIR__);
        $response = $this->get($this->site(), ['pwa' => 'sw']);
        $this->assertSame(200, $response->status);
        $this->assertTrue(str_starts_with($response->headers['Content-Type'], 'text/javascript'));
        $this->assertSame('no-cache', $response->headers['Cache-Control']);
        $this->assertFalse(str_contains($response->body, '__STAMP__') || str_contains($response->body, '__PRECACHE__'));
        $stamp = (new Assets($root))->stamp();
        $this->assertTrue(str_contains($response->body, 'const STAMP = ' . json_encode($stamp) . ';'));

        // Every file it keeps exists, with the stamp the page asks for; the MOBI converter stays online only.
        $this->assertSame(1, preg_match('/const PRECACHE = (\[.*\]);/', $response->body, $match));
        $files = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue(count($files) > 20);
        foreach ($files as $file) {
            [$path, $query] = explode('?', $file, 2);
            $this->assertTrue(is_file($root . '/' . $path), "$path is missing");
            $this->assertSame('v=' . rawurlencode($stamp), $query);
        }
        $paths = array_map(static fn (string $file): string => explode('?', $file)[0], $files);
        $this->assertTrue(in_array('assets/js/main.js', $paths, true));
        $this->assertTrue(in_array('assets/js/offline.js', $paths, true));
        $this->assertTrue(in_array('assets/css/app.css', $paths, true));
        $this->assertFalse(in_array('assets/vendor/libmobi/mobi.wasm', $paths, true));

        // It parses as a script.
        $file = $this->temporaryDir() . '/sw.js';
        file_put_contents($file, $response->body);
        exec('node --check ' . escapeshellarg($file) . ' 2>&1', $output, $status);
        if ($status !== 127) {
            $this->assertSame(0, $status, implode("\n", $output));
        }
    }

    public function testOtherPwaRequestsAreThePage(): void
    {
        $response = $this->get($this->site(), ['pwa' => 'page-app']);
        $this->assertSame(200, $response->status);
        $this->assertTrue(str_starts_with($response->headers['Content-Type'], 'text/html'));
    }

    public function testPageLinksTheManifest(): void
    {
        $response = $this->get($this->site(), []);
        $this->assertTrue(str_contains($response->body, '<link rel="manifest" href="index.php?pwa=manifest" crossorigin="use-credentials">'));
        $this->assertTrue(str_contains($response->body, '<meta name="theme-color" content="' . Pwa::LIGHT . '" media="(prefers-color-scheme: light)">'));
        $this->assertTrue(str_contains($response->body, 'apple-touch-icon'));
    }

    public function testInstalledAppOnAndroidStartsWithABlackStatusBar(): void
    {
        $black = '<meta name="theme-color" content="#000000" media="(display-mode: standalone)">';
        $android = $this->get($this->site(), [], 'Mozilla/5.0 (Linux; Android 16; Pixel 9) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Mobile Safari/537.36');
        // Before the page's own colours: the first one that applies is the one used.
        $this->assertTrue(str_contains($android->body, $black . "\n" . '<meta name="theme-color" content="' . Pwa::LIGHT . '" media="(prefers-color-scheme: light)">'));
        foreach (['', 'Mozilla/5.0 (iPhone; CPU iPhone OS 26_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/26.0 Mobile/15E148 Safari/604.1', 'Mozilla/5.0 (X11; Linux x86_64; rv:158.0) Gecko/20100101 Firefox/158.0'] as $other) {
            $this->assertFalse(str_contains($this->get($this->site(), [], $other)->body, $black));
        }
    }
}
