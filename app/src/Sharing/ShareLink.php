<?php

declare(strict_types=1);

namespace Foliore\Sharing;

use Foliore\Ai\CoverDownload;
use Foliore\App;
use Foliore\Epub\EpubArchive;
use Foliore\Http\HttpError;
use Foliore\Http\Request;

/**
 * A Foliore share link pasted to import its books (Import books): one of
 * this server, read from its copies with the token, or of another Foliore
 * server, fetched from it the way anyone who has the link can (only public
 * HTTPS addresses, see Ai\CoverDownload).
 *
 * The other server answers index.php?share=<token>&list=1 with the books
 * in JSON; a server from before that has only the page, whose download
 * links are read instead.
 */
final class ShareLink
{
    private const LIST_BYTES = 1024 * 1024;

    private function __construct(
        private readonly App $app,
        public readonly string $token,
        /** The other server's index.php, or null for this server. */
        private readonly ?string $remote,
    ) {
    }

    /** The link found in what was pasted; refused when there is none. */
    public static function parse(App $app, Request $request, string $text): self
    {
        if (preg_match('~[?&]share=([A-Za-z0-9_-]{16,64})(?![A-Za-z0-9_-])~', $text, $match) !== 1) {
            throw new HttpError(400, 'share_link_invalid');
        }
        $token = $match[1];
        // Only the token (index.php?share=…): this server's own link.
        if (preg_match('~(https?)://([^/\s?#"\'<>]+)([^\s?#"\'<>]*)\?[^\s"\'<>]*?share=' . preg_quote($token, '~') . '~i', $text, $address) !== 1) {
            return new self($app, $token, null);
        }
        $host = strtolower($address[2]);
        if ($host === $request->host()) {
            return new self($app, $token, null);
        }
        $path = $address[3] === '' ? '/' : $address[3];
        if (!str_ends_with(strtolower($path), '.php')) {
            $path = rtrim($path, '/') . '/index.php';
        }
        $remote = 'https://' . $host . $path;
        if (!CoverDownload::allowedAddress($remote)) {
            throw new HttpError(400, 'share_link_invalid');
        }
        return new self($app, $token, $remote);
    }

    /**
     * The link's books.
     *
     * @return list<array{position: int, title: string, authors: list<string>, size: int, fileName: string}>
     */
    public function books(): array
    {
        if ($this->remote === null) {
            return array_map(static fn (array $item): array => [
                'position' => (int) $item['position'],
                'title' => (string) $item['title'],
                'authors' => array_values(array_map('strval', (array) $item['authors'])),
                'size' => (int) $item['size'],
                'fileName' => (string) $item['fileName'],
            ], $this->local()['items']);
        }
        $listed = $this->fetch($this->address(['list' => '1']), 'application/json', self::LIST_BYTES);
        $answer = $listed === null ? null : json_decode($listed, true);
        if (is_array($answer) && is_array($answer['books'] ?? null)) {
            return self::cleaned($answer['books']);
        }
        $page = $this->fetch($this->address([]), 'text/html', self::LIST_BYTES);
        if ($page === null) {
            throw new HttpError(502, 'share_unavailable');
        }
        $books = self::fromPage($page);
        if ($books === []) {
            throw new HttpError(404, 'share_gone');
        }
        return $books;
    }

    /** Writes the EPUB of the link's book at this place to the file; its name, as the link gives it (or as asked). */
    public function saveBook(int $position, string $path, string $name): string
    {
        if ($this->remote === null) {
            $share = $this->local();
            $item = null;
            foreach ($share['items'] as $candidate) {
                if ((int) $candidate['position'] === $position) {
                    $item = $candidate;
                }
            }
            if ($item === null) {
                throw new HttpError(404, 'share_gone');
            }
            $file = fopen($path, 'wb');
            if ($file === false) {
                throw new \RuntimeException('Cannot write a temporary file');
            }
            try {
                $this->shares()->readBook($this->token, $share, $position, static function (string $bytes) use ($file): void {
                    fwrite($file, $bytes);
                });
            } catch (ShareError) {
                throw new HttpError(404, 'share_gone');
            } finally {
                fclose($file);
            }
            return (string) $item['fileName'];
        }
        $bytes = $this->fetch($this->address(['file' => (string) $position]), 'application/epub+zip,application/zip;q=0.9,*/*;q=0.5', EpubArchive::EPUB_BYTES, 180);
        if ($bytes === null) {
            throw new HttpError(502, 'share_unavailable');
        }
        if (file_put_contents($path, $bytes) !== strlen($bytes)) {
            throw new \RuntimeException('Cannot write a temporary file');
        }
        return $name;
    }

    /** What index.php?share=<token>&list=1 answers: the books, for another server's Import books. */
    public static function listing(array $share): array
    {
        return ['books' => array_map(static fn (array $item): array => [
            'position' => (int) $item['position'],
            'title' => (string) $item['title'],
            'authors' => array_values(array_map('strval', (array) $item['authors'])),
            'size' => (int) $item['size'],
            'fileName' => (string) $item['fileName'],
        ], $share['items'])];
    }

    /**
     * The books of a share page from before list=1: each download link and
     * the title and author shown with it.
     *
     * @return list<array{position: int, title: string, authors: list<string>, size: int, fileName: string}>
     */
    public static function fromPage(string $page): array
    {
        if (!class_exists(\DOMDocument::class)) {
            return [];
        }
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>' . $page, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $books = [];
        foreach ($document->getElementsByTagName('a') as $link) {
            if (preg_match('~[?&]file=(\d+)~', (string) $link->getAttribute('href'), $match) !== 1) {
                continue;
            }
            // The book's box: its title and author are the first of their kind in it.
            $box = $link->parentNode;
            while ($box instanceof \DOMElement && !in_array($box->tagName, ['article', 'li'], true)) {
                $box = $box->parentNode;
            }
            $title = '';
            $author = '';
            if ($box instanceof \DOMElement) {
                // One book: h1.share-title and p.share-author; several: h2 and the first p of each item.
                $path = new \DOMXPath($document);
                $first = static function (string $query) use ($path, $box): string {
                    $nodes = $path->query($query, $box);
                    return $nodes !== false && $nodes->length > 0 ? trim($nodes->item(0)->textContent) : '';
                };
                $title = $first('.//h1 | .//h2');
                $author = $first('.//p[contains(concat(" ", normalize-space(@class), " "), " share-author ")] | .//div[contains(@class, "share-text")]/p[1]');
            }
            $fileName = (string) $link->getAttribute('download');
            $books[] = [
                'position' => (int) $match[1],
                'title' => $title !== '' ? $title : (pathinfo($fileName, PATHINFO_FILENAME) ?: 'EPUB'),
                'authors' => $author === '' ? [] : [$author],
                'size' => 0,
                'fileName' => $fileName !== '' ? $fileName : 'book.epub',
            ];
        }
        return $books;
    }

    /** @return list<array{position: int, title: string, authors: list<string>, size: int, fileName: string}> */
    private static function cleaned(array $books): array
    {
        $clean = [];
        foreach (array_slice($books, 0, Shares::MAX_BOOKS) as $book) {
            if (!is_array($book) || !is_int($book['position'] ?? null)) {
                continue;
            }
            $clean[] = [
                'position' => $book['position'],
                'title' => mb_substr(is_string($book['title'] ?? null) ? $book['title'] : '', 0, 1000),
                'authors' => array_values(array_map(static fn ($author): string => mb_substr((string) $author, 0, 500), array_filter((array) ($book['authors'] ?? []), 'is_string'))),
                'size' => is_int($book['size'] ?? null) ? $book['size'] : 0,
                'fileName' => mb_substr(is_string($book['fileName'] ?? null) ? $book['fileName'] : 'book.epub', 0, 255),
            ];
        }
        return $clean;
    }

    /** @return array{id: string, items: list<array<string, mixed>>} */
    private function local(): array
    {
        $share = $this->shares()->open($this->token, $this->app->now());
        if ($share === null) {
            throw new HttpError(404, 'share_gone');
        }
        return $share;
    }

    private function shares(): Shares
    {
        return new Shares($this->app->instancePdo(), $this->app->config()->dataDir());
    }

    /** @param array<string, string> $more */
    private function address(array $more): string
    {
        return $this->remote . '?' . http_build_query(['share' => $this->token] + $more);
    }

    private function fetch(string $url, string $accept, int $maxBytes, int $timeout = 20): ?string
    {
        return (new CoverDownload($this->app->shareFetch, $maxBytes, $accept, $timeout))->get($url);
    }
}
