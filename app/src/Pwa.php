<?php

declare(strict_types=1);

namespace Foliore;

use Foliore\Http\Response;

/**
 * Foliore as an installable app: the web app manifest (index.php?pwa=manifest)
 * and the service worker (index.php?pwa=sw), which keeps the page and its
 * scripts so Foliore opens without a connection.
 *
 * The service worker is app/views/service-worker.js with the asset stamp and
 * the list of files to keep filled in. Every update of the assets changes it,
 * so browsers install the new one and drop the old files.
 */
final class Pwa
{
    /** The app's paper and the colours of its dark theme (see assets/css/app.css). */
    public const LIGHT = '#F8F3EA';
    public const DARK = '#111411';
    public const DARKER = '#0B0C0B';
    /**
     * The status bar of the installed app on Android, where the browser paints
     * it: black. Firefox takes it from the manifest alone; Chrome from the
     * page (assets/js/lib.js), and from the manifest for the bar under the app.
     * Where the browser draws the page under the status bar instead, the
     * header's glass shows there and this colour is not used.
     */
    public const STATUS_BAR = '#000000';

    /** Pictures the page shows before anything else, kept with the scripts. */
    private const IMAGES = ['assets/img/icon-32.png', 'assets/img/icon-96.png', 'assets/img/icon-192.png', 'assets/img/apple-touch-icon.png'];
    /** Too large to keep for every visit: the MOBI converter only works with a connection anyway. */
    private const NOT_KEPT = ['assets/vendor/libmobi/mobi.wasm'];

    public function __construct(private readonly string $root)
    {
    }

    /** What index.php?pwa=<what> answers, or null for anything else. */
    public function handle(string $what): ?Response
    {
        return match ($what) {
            'manifest' => $this->manifest(),
            'sw' => $this->serviceWorker(),
            default => null,
        };
    }

    /** @return array<string, mixed> */
    public function manifestData(): array
    {
        $stamp = rawurlencode((new Assets($this->root))->stamp());
        $icon = static fn (string $file, int $size, string $purpose): array => [
            'src' => "assets/img/$file?v=$stamp",
            'sizes' => "{$size}x{$size}",
            'type' => 'image/png',
            'purpose' => $purpose,
        ];
        // Addresses are relative to the manifest's, index.php?pwa=manifest: the folder Foliore is in.
        return [
            'id' => './',
            'name' => 'Foliore',
            'short_name' => 'Foliore',
            'start_url' => './index.php',
            'scope' => './',
            'display' => 'standalone',
            'orientation' => 'any',
            'background_color' => self::LIGHT,
            'theme_color' => self::STATUS_BAR,
            'categories' => ['books'],
            'icons' => [
                $icon('icon-192.png', 192, 'any'),
                $icon('icon-512.png', 512, 'any'),
                $icon('icon-maskable-192.png', 192, 'maskable'),
                $icon('icon-maskable-512.png', 512, 'maskable'),
            ],
        ];
    }

    private function manifest(): Response
    {
        $response = new Response(
            200,
            json_encode($this->manifestData(), JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR),
            'application/manifest+json; charset=utf-8',
        );
        $response->headers['Cache-Control'] = 'no-cache';
        return $response;
    }

    /** The files the service worker keeps when it installs, each with the stamp the page asks for. @return list<string> */
    public function precache(string $stamp): array
    {
        $files = array_values(array_diff((new Assets($this->root))->files(), self::NOT_KEPT));
        foreach (self::IMAGES as $image) {
            if (is_file($this->root . '/' . $image)) {
                $files[] = $image;
            }
        }
        $v = rawurlencode($stamp);
        return array_map(static fn (string $path): string => "$path?v=$v", $files);
    }

    private function serviceWorker(): Response
    {
        $stamp = (new Assets($this->root))->stamp();
        $template = file_get_contents($this->root . '/app/views/service-worker.js');
        if ($template === false) {
            throw new \RuntimeException('app/views/service-worker.js is missing.');
        }
        $json = static fn (mixed $value): string => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_THROW_ON_ERROR);
        $script = strtr($template, [
            '__STAMP__' => $json($stamp),
            '__PRECACHE__' => $json($this->precache($stamp)),
        ]);
        $response = new Response(200, $script, 'text/javascript; charset=utf-8');
        // Browsers check the service worker on every visit; the host must not answer with an old copy.
        $response->headers['Cache-Control'] = 'no-cache';
        return $response;
    }
}
