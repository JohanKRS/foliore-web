<?php

declare(strict_types=1);

namespace Foliore\Api;

use Foliore\Ai\Candidates;
use Foliore\App;
use Foliore\Http\HttpError;
use Foliore\Http\Request;
use Foliore\Http\Response;
use Foliore\Library\Books;
use Foliore\Metadata\CoverSearch;
use Foliore\Metadata\Enricher;
use Foliore\Metadata\Fields;
use Foliore\Metadata\HttpFailure;
use Foliore\Metadata\Lookup;

/**
 * Online metadata for the editor: this server asks Open Library, Internet
 * Archive and BnF, so the browser only talks to Foliore. Nothing is saved
 * here; the editor applies the chosen fields and saves them like any edit.
 */
final class MetadataController
{
    public function __construct(private readonly App $app)
    {
    }

    /** The results for the book as it is in the editor (its title, authors, ISBN, language). */
    public function search(Request $request): Response
    {
        Guard::session($this->app, $request);
        $data = $request->json();
        $this->requireBook($data['id'] ?? null);
        if (!is_array($data['metadata'] ?? null)) {
            throw new HttpError(400, 'invalid_field', 'metadata must be an object.', ['field' => 'metadata']);
        }
        $draft = Fields::sanitize($data['metadata']);
        if ($draft['title'] === '') {
            throw new HttpError(400, 'title_required');
        }
        $result = (new Lookup($this->app->metadataFetcher()))->search($draft);
        return Response::json([
            'status' => $result['status'],
            'candidates' => array_map([Lookup::class, 'export'], $result['candidates']),
        ]);
    }

    /**
     * Published covers of the book from the same catalogs, with no AI: kept
     * for a few hours like the AI's (ai/candidate shows one, ai/use-cover
     * makes it the book's cover).
     */
    public function covers(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $data = $request->json();
        $bookId = (string) ($data['id'] ?? '');
        $this->requireBook($bookId);
        if (!is_array($data['metadata'] ?? null)) {
            throw new HttpError(400, 'invalid_field', 'metadata must be an object.', ['field' => 'metadata']);
        }
        $draft = Fields::sanitize($data['metadata']);
        if ($draft['title'] === '') {
            throw new HttpError(400, 'title_required');
        }
        $result = (new CoverSearch($this->app->metadataFetcher()))->find($draft);
        $key = Guard::libraryKey($this->app, $session);
        $candidates = new Candidates($this->app->libraryDir());
        $found = [];
        foreach ($result['covers'] as $cover) {
            $size = getimagesizefromstring($cover['bytes']);
            $found[] = [
                'id' => $candidates->put($bookId, $cover['bytes'], $key->publicKey, ['kind' => 'found']),
                'digest' => hash('sha256', $cover['bytes']),
                'width' => (int) $size[0],
                'height' => (int) $size[1],
                'label' => $cover['label'],
            ];
        }
        return Response::json(['status' => $result['status'], 'found' => $found]);
    }

    /** One chosen result with its edition, work, series and a cover that fits. */
    public function resolve(Request $request): Response
    {
        Guard::session($this->app, $request);
        $candidate = Lookup::candidateFrom($request->json()['candidate'] ?? null);
        if ($candidate === null) {
            throw new HttpError(400, 'invalid_field', 'candidate must be a metadata result.', ['field' => 'candidate']);
        }
        return Response::json(['candidate' => Lookup::export((new Lookup($this->app->metadataFetcher()))->resolve($candidate))]);
    }

    /** A result's cover, through this server, for the preview. */
    public function cover(Request $request): Response
    {
        Guard::session($this->app, $request);
        $url = $request->query['url'] ?? null;
        if (!is_string($url) || !Enricher::coverAddress($url)) {
            throw new HttpError(400, 'invalid_field', 'url must be a catalog cover.', ['field' => 'url']);
        }
        try {
            $bytes = $this->app->metadataFetcher()->get($url, 8.0, true);
        } catch (HttpFailure) {
            throw new HttpError(502, 'metadata_unavailable');
        }
        $size = @getimagesizefromstring($bytes);
        if ($size === false || !in_array($size[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true)) {
            throw new HttpError(502, 'unreadable_image');
        }
        $response = new Response(200, $bytes, image_type_to_mime_type($size[2]));
        $response->headers['Cache-Control'] = 'private, max-age=900';
        return $response;
    }

    private function requireBook(mixed $id): void
    {
        if (!is_string($id) || preg_match('/^[A-Za-z0-9._-]{1,64}$/', $id) !== 1 || (new Books($this->app->pdo()))->get($id) === null) {
            throw new HttpError(404, 'book_not_found');
        }
    }
}
