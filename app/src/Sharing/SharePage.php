<?php

declare(strict_types=1);

namespace Foliore\Sharing;

use Foliore\App;
use Foliore\Assets;
use Foliore\Http\Request;
use Foliore\Http\Response;
use Foliore\Install\Installer;
use Foliore\Shell;

/**
 * What a share link opens, for anyone, signed in or not:
 *
 * - index.php?share=<token>: a page with the books' covers, titles and a
 *   download button each, in the visitor's language. It runs no script.
 * - index.php?share=<token>&file=<n>: the EPUB of the link's book n.
 * - index.php?share=<token>&cover=<n>: its cover.
 * - index.php?share=<token>&list=1: the books in JSON, for another
 *   server's Import books (see ShareLink).
 *
 * A token that opens nothing (never made, ended, expired) gets the same page
 * whatever the reason, with a 404.
 */
final class SharePage
{
    /** No script and nothing from other sites: the page is text, covers and links (the icons are data: images in the stylesheet). */
    private const CSP = "default-src 'none'; style-src 'self'; img-src 'self' data:; font-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

    public function __construct(private readonly App $app)
    {
    }

    public function handle(Request $request, string $token): Response
    {
        $share = null;
        $shares = null;
        if (in_array($request->method, ['GET', 'HEAD'], true) && $this->app->config()->installed()) {
            $shares = new Shares($this->app->instancePdo(), $this->app->config()->dataDir());
            $share = $shares->open($token, $this->app->now());
        }
        if ($share === null || $shares === null) {
            if (isset($request->query['list'])) {
                return self::unlisted(Response::json(['error' => ['code' => 'share_gone', 'message' => 'share_gone']], 404));
            }
            return $this->page($request, null, $token, 404);
        }
        if (isset($request->query['list'])) {
            return self::unlisted(Response::json(ShareLink::listing($share)));
        }
        foreach (['file', 'cover'] as $kind) {
            $position = $request->query[$kind] ?? null;
            if ($position === null) {
                continue;
            }
            // By its place, not its index: a book deleted for good leaves the link and the others keep theirs.
            $item = null;
            foreach (is_string($position) && ctype_digit($position) ? $share['items'] : [] as $candidate) {
                if ((string) $candidate['position'] === $position) {
                    $item = $candidate;
                    break;
                }
            }
            if ($item === null || ($kind === 'cover' && !$item['hasCover'])) {
                return $this->page($request, null, $token, 404);
            }
            return $kind === 'file' ? $this->file($shares, $token, $share, $item) : $this->cover($shares, $token, $share, $item);
        }
        return $this->page($request, $share, $token, 200);
    }

    /**
     * @param array{id: string} $share
     * @param array<string, mixed> $item
     */
    private function file(Shares $shares, string $token, array $share, array $item): Response
    {
        $response = Response::stream(static function (callable $write) use ($shares, $token, $share, $item): void {
            try {
                $shares->readBook($token, $share, $item['position'], $write);
            } catch (ShareError $error) {
                error_log('[Foliore] ' . $error->getMessage() . ' (share ' . $share['id'] . ')');
            }
        }, 'application/epub+zip', $item['fileName'], $item['size']);
        return self::unlisted($response);
    }

    /**
     * @param array{id: string} $share
     * @param array<string, mixed> $item
     */
    private function cover(Shares $shares, string $token, array $share, array $item): Response
    {
        try {
            $image = $shares->cover($token, $share, $item['position']);
        } catch (ShareError $error) {
            error_log('[Foliore] ' . $error->getMessage() . ' (share ' . $share['id'] . ')');
            return self::unlisted(new Response(404, ''));
        }
        return self::unlisted(new Response(200, $image, 'image/jpeg'));
    }

    /** @param array{id: string, expiresAt: int, items: list<array<string, mixed>>}|null $share */
    private function page(Request $request, ?array $share, string $token, int $status): Response
    {
        $language = $this->language($request);
        $text = new PageText($this->app->root, $language);
        $base = ($request->isHttps() ? 'https' : 'http') . '://' . $request->host() . $request->basePath();
        $address = 'index.php?share=' . rawurlencode($token);
        $stamp = (new Assets($this->app->root))->stamp();
        $values = [
            'language' => $language,
            'text' => $text,
            'stamp' => $stamp,
            'gone' => $share === null,
            'books' => [],
            'heading' => '',
            'summary' => '',
            'expires' => '',
            'image' => $base . 'assets/img/icon-512.png?v=' . rawurlencode($stamp),
        ];
        if ($share !== null) {
            $books = [];
            foreach ($share['items'] as $item) {
                $books[] = [
                    'title' => $item['title'],
                    'authors' => $item['authors'] === [] ? $text->get('book.unknownAuthor') : implode(', ', $item['authors']),
                    'size' => self::bytes($item['size'], $language),
                    'file' => $address . '&file=' . $item['position'],
                    'fileName' => $item['fileName'],
                    'cover' => $item['hasCover'] ? $address . '&cover=' . $item['position'] : null,
                ];
            }
            $values['books'] = $books;
            $one = count($books) === 1;
            $values['heading'] = $one ? $books[0]['title'] : $text->get('sharePage.books', ['count' => count($books)]);
            $values['summary'] = $one
                ? $books[0]['authors'] . ' · EPUB · ' . $books[0]['size']
                : implode(' · ', array_slice(array_column($books, 'title'), 0, 3)) . (count($books) > 3 ? ' …' : '');
            $values['expires'] = $text->get('sharePage.expires', ['date' => self::date($share['expiresAt'], $language)]);
            foreach ($books as $book) {
                if ($book['cover'] !== null) {
                    $values['image'] = $base . $book['cover'];
                    break;
                }
            }
        }
        $response = Response::html(self::render($values), $status);
        $response->headers['Content-Security-Policy'] = self::CSP;
        return self::unlisted($response);
    }

    /** Never kept by a shared cache, never listed by a search engine. */
    private static function unlisted(Response $response): Response
    {
        $response->headers['Cache-Control'] = 'private, no-store';
        $response->headers['X-Robots-Tag'] = 'noindex, nofollow';
        return $response;
    }

    /** The visitor's language where Foliore has it; else this installation's. */
    private function language(Request $request): string
    {
        foreach (explode(',', (string) $request->header('Accept-Language')) as $part) {
            $tag = strtolower(trim(explode(';', $part)[0]));
            if ($tag === '') {
                continue;
            }
            foreach ([$tag, explode('-', $tag)[0]] as $wanted) {
                foreach (Installer::LANGUAGES as $language) {
                    if (strtolower($language) === $wanted || strtolower(explode('-', $language)[0]) === $wanted) {
                        return $language;
                    }
                }
            }
        }
        try {
            $own = $this->app->config()->installed() ? (string) $this->app->instanceSettings()->get('language', 'en') : 'en';
        } catch (\Throwable) {
            $own = 'en';
        }
        return in_array($own, Installer::LANGUAGES, true) ? $own : 'en';
    }

    private static function bytes(int $bytes, string $language): string
    {
        $comma = in_array(explode('-', $language)[0], ['pt', 'de', 'es', 'fr', 'it'], true);
        $format = static fn (float $value, int $decimals): string => number_format($value, $decimals, $comma ? ',' : '.', '');
        if ($bytes >= 1_048_576) {
            return $format($bytes / 1_048_576, $bytes >= 10 * 1_048_576 ? 0 : 1) . ' MB';
        }
        return $format(max(1, $bytes / 1024), 0) . ' kB';
    }

    private static function date(int $time, string $language): string
    {
        if (class_exists(\IntlDateFormatter::class)) {
            $formatter = new \IntlDateFormatter(str_replace('-', '_', $language), \IntlDateFormatter::LONG, \IntlDateFormatter::NONE);
            $text = $formatter->format($time);
            if (is_string($text) && $text !== '') {
                return $text;
            }
        }
        return date('Y-m-d', $time);
    }

    /** @param array<string, mixed> $values */
    private static function render(array $values): string
    {
        ob_start();
        try {
            (static function (string $__file, array $__values): void {
                extract($__values, EXTR_SKIP);
                require $__file;
            })(__DIR__ . '/../../views/share.php', $values);
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }
}
