<?php

declare(strict_types=1);

namespace Foliore\Update;

use Foliore\Config;
use Foliore\Http\HttpError;
use Foliore\Http\Response;
use Foliore\Paths;

/**
 * While the files are replaced or a backup comes back, every other request
 * gets "Updating, try again in a moment" (503) before it opens a database or
 * loads more code. The administrator's own page carries the update's token in
 * X-Foliore-Update and goes on working. The flag sits next to config.php and
 * ends by itself after ten minutes, so a browser closed halfway never keeps
 * the site shut.
 */
final class Maintenance
{
    public const FILE = '.foliore-updating';
    public const HEADER = 'X-Foliore-Update';
    private const SECONDS = 600;

    public static function path(string $root): string
    {
        return Config::directory($root) . '/' . self::FILE;
    }

    public static function begin(string $root, string $token, int $now): void
    {
        $flag = json_encode(['until' => $now + self::SECONDS, 'token' => hash('sha256', $token)], JSON_THROW_ON_ERROR);
        try {
            Paths::writeAtomic(self::path($root), $flag, 0640);
        } catch (\RuntimeException) {
            throw new UpdateError('update_cannot_write', 'Cannot write ' . self::path($root));
        }
    }

    public static function end(string $root): void
    {
        @unlink(self::path($root));
    }

    /** True when this request must wait for the update to end. */
    public static function blocks(string $root, ?string $token, int $now): bool
    {
        $path = self::path($root);
        if (!is_file($path)) {
            return false;
        }
        $flag = json_decode((string) @file_get_contents($path), true);
        if (!is_array($flag) || (int) ($flag['until'] ?? 0) < $now) {
            return false;
        }
        return $token === null || $token === '' || !hash_equals((string) ($flag['token'] ?? ''), hash('sha256', $token));
    }

    /** "Updating": a 503 the page's API calls understand, or a page that reloads itself. */
    public static function response(bool $api, string $acceptLanguage): Response
    {
        if ($api) {
            return Response::error(new HttpError(503, 'updating', 'Foliore Web is being updated. Try again in a moment.', ['retryAfter' => 5]));
        }
        $response = Response::html(self::page($acceptLanguage), 503);
        $response->headers['Cache-Control'] = 'no-store';
        $response->headers['Retry-After'] = '5';
        // Its own style, inline: assets/ may be on its way out.
        $response->headers['Content-Security-Policy'] = "default-src 'none'; style-src 'sha256-" . base64_encode(hash('sha256', self::STYLE, true))
            . "'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";
        return $response;
    }

    private const STYLE = 'body{margin:0;min-height:100vh;display:grid;place-items:center;font:17px/1.55 Georgia,"Times New Roman",serif;'
        . 'background:#f8f3ea;color:#24231f}@media (prefers-color-scheme:dark){body{background:#111411;color:#f0e7d8}}'
        . 'main{max-width:26rem;padding:2rem;text-align:center}h1{font-weight:400;font-size:2.2rem;margin:0 0 .6rem;letter-spacing:.02em}'
        . 'p{margin:0;opacity:.8}';

    /** No database, no settings and no other file: the page must work whatever the update is doing. */
    private static function page(string $acceptLanguage): string
    {
        $texts = [
            'en' => ['Updating', 'Foliore Web is being updated. This page opens again by itself in a moment.'],
            'pt' => ['Atualizando', 'O Foliore Web está sendo atualizado. Esta página abre de novo sozinha em instantes.'],
            'es' => ['Actualizando', 'Foliore Web se está actualizando. Esta página se abrirá de nuevo sola en un momento.'],
            'fr' => ['Mise à jour', 'Foliore Web est en cours de mise à jour. Cette page se rouvrira d\'elle-même dans un instant.'],
            'de' => ['Aktualisierung', 'Foliore Web wird gerade aktualisiert. Diese Seite öffnet sich gleich von selbst wieder.'],
            'it' => ['Aggiornamento', 'Foliore Web si sta aggiornando. Questa pagina si riaprirà da sola tra un momento.'],
            'ja' => ['更新中', 'Foliore Web を更新しています。まもなくこのページが自動的に開き直します。'],
            'zh' => ['正在更新', 'Foliore Web 正在更新。此页面稍后会自动重新打开。'],
        ];
        $language = 'en';
        foreach (explode(',', strtolower($acceptLanguage)) as $part) {
            $code = substr(trim(explode(';', $part)[0]), 0, 2);
            if (isset($texts[$code])) {
                $language = $code;
                break;
            }
        }
        [$title, $text] = $texts[$language];
        $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return '<!doctype html><html lang="' . $language . '"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="color-scheme" content="light dark">'
            . '<meta name="robots" content="noindex, nofollow"><meta http-equiv="refresh" content="5"><title>' . $e($title) . ' · Foliore</title>'
            . '<style>' . self::STYLE . '</style></head>'
            . '<body><main><h1>Foliore</h1><p>' . $e($text) . '</p></main></body></html>';
    }
}
