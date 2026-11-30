<?php

declare(strict_types=1);

namespace Foliore\Security;

use Foliore\Http\Response;

final class Headers
{
    /** Content Security Policy for the app shell: no inline scripts, nothing from other sites. */
    public const CSP = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data: blob:; "
        . "font-src 'self'; connect-src 'self'; media-src 'self' blob:; frame-src 'self' blob:; worker-src 'self' blob:; "
        . "object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'";

    /** The policy with one inline script allowed by its nonce (the page's import map). */
    public static function csp(?string $nonce = null): string
    {
        return $nonce === null ? self::CSP : str_replace("script-src 'self'", "script-src 'self' 'nonce-$nonce'", self::CSP);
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
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=(), usb=()',
        ];
        return $response;
    }
}
