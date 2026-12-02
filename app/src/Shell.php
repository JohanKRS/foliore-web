<?php

declare(strict_types=1);

namespace Foliore;

use Foliore\Http\Request;
use Foliore\Http\Response;

/**
 * The single HTML page. Everything after it runs in the browser and talks to
 * the JSON API. Language and theme are filled in here so the page does not
 * flash in the wrong colours before the script starts.
 */
final class Shell
{
    public function __construct(private readonly App $app)
    {
    }

    public function render(Request $request): Response
    {
        ['language' => $language, 'theme' => $theme, 'darkBackground' => $darkBackground] = self::look($this->app, $request);
        // index.php?read=<book>: the reader, a page of its own for its own policy.
        $reader = isset($request->query['read']) && is_string($request->query['read']);
        $assets = new Assets($this->app->root);
        $stamp = $assets->stamp();
        $nonce = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
        $html = self::template(__DIR__ . '/../views/shell.php', [
            'language' => $language,
            'theme' => $theme,
            'darkBackground' => $darkBackground,
            'stamp' => $stamp,
            'importMap' => json_encode($assets->importMap($stamp), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR),
            'nonce' => $nonce,
            'page' => $reader ? 'reader' : 'app',
            // Android paints the installed app's status bar in the page's theme colour (see Pwa::STATUS_BAR).
            'android' => stripos($request->userAgent(), 'Android') !== false,
        ]);
        $response = Response::html($html);
        $response->headers['Cache-Control'] = 'no-store';
        $response->headers['Content-Security-Policy'] = Security\Headers::csp($nonce, $reader);
        $response->headers['Permissions-Policy'] = Security\Headers::permissions($reader);
        return $response;
    }

    /**
     * The language and colours the page starts in: the signed-in account's own
     * choices; the sign-in page, and a request without a session, get the first
     * account's. Before Foliore is installed, the browser's language.
     *
     * @return array{language: string, theme: string, darkBackground: string}
     */
    public static function look(App $app, Request $request): array
    {
        if (!$app->config()->installed()) {
            return ['language' => Api\AuthController::preferredLanguage($request), 'theme' => 'system', 'darkBackground' => 'standard'];
        }
        $settings = Api\Guard::currentSession($app, $request) !== null ? $app->settings() : $app->instanceSettings();
        return [
            'language' => (string) $settings->get('language', 'en'),
            'theme' => (string) $settings->get('theme', 'system'),
            'darkBackground' => Api\SettingsController::darkBackground($settings),
        ];
    }

    public static function errorPage(string $message, int $status): Response
    {
        $html = self::template(__DIR__ . '/../views/error.php', ['message' => $message, 'version' => Version::VERSION]);
        return Response::html($html, $status);
    }

    /** @param array<string, mixed> $values */
    private static function template(string $file, array $values): string
    {
        ob_start();
        try {
            (static function (string $__file, array $__values): void {
                extract($__values, EXTR_SKIP);
                require $__file;
            })($file, $values);
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    public static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
