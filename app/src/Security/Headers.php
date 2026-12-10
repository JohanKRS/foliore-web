<?php

declare(strict_types=1);

namespace Foliore\Security;

use Foliore\Http\Response;

final class Headers
{
    /**
     * Content Security Policy for the app shell: no inline scripts, nothing
     * from other sites. WebAssembly may be compiled (not eval): the MOBI and
     * AZW3 converter is libmobi, built to assets/vendor/libmobi/mobi.wasm.
     */
    public const CSP = "default-src 'self'; script-src 'self' 'wasm-unsafe-eval'; style-src 'self'; img-src 'self' data: blob:; "
        . "font-src 'self'; connect-src 'self' wss://generativelanguage.googleapis.com; media-src 'self' blob:; frame-src 'self' blob:; worker-src 'self' blob:; "
        . "object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'";

    /**
     * The reader's page. A book's chapter is a blob: document in a frame,
     * which takes this policy: the book keeps its own styles and fonts, its
     * images come from blob: and data: addresses, and no script runs but the
     * reader's own (scripts and handlers are also taken out of the book).
     */
    public const READER_CSP = "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline' blob:; img-src 'self' data: blob:; "
        . "font-src 'self' data: blob:; connect-src 'self' wss://generativelanguage.googleapis.com; media-src 'self' blob:; frame-src blob:; worker-src 'self' blob:; "
        . "object-src 'none'; base-uri 'self'; form-action 'none'; frame-ancestors 'none'";

    /** The policy with one inline script allowed by its nonce (the page's import map). */
    public static function csp(?string $nonce = null, bool $reader = false): string
    {
        $policy = $reader ? self::READER_CSP : self::CSP;
        return $nonce === null ? $policy : str_replace("script-src 'self'", "script-src 'self' 'nonce-$nonce'", $policy);
    }

    /** What the page may ask the browser for: nothing, but the reader the microphone, for a voice conversation about the book. */
    public static function permissions(bool $reader = false): string
    {
        return 'camera=(), microphone=' . ($reader ? '(self)' : '()') . ', geolocation=(), payment=(), usb=()';
    }

    public static function apply(Response $response): Response
    {
        $response->headers += [
            'Content-Security-Policy' => self::CSP,
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Cross-Origin-Opener-Policy' => 'same-origin',
            'Cross-Origin-Resource-Policy' => 'same-origin',
            'Permissions-Policy' => self::permissions(),
        ];
        return $response;
    }
}
