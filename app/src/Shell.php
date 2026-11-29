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
        $language = 'en';
        $theme = 'system';
        if ($this->app->config()->installed()) {
            $settings = $this->app->settings();
            $language = (string) $settings->get('language', 'en');
            $theme = (string) $settings->get('theme', 'system');
        } else {
            $language = Api\AuthController::preferredLanguage($request);
        }
        $html = self::template(__DIR__ . '/../views/shell.php', [
            'language' => $language,
            'theme' => $theme,
            'version' => Version::VERSION,
        ]);
        $response = Response::html($html);
        $response->headers['Cache-Control'] = 'no-store';
        return $response;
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
