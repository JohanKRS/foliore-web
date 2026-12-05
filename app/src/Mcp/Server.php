<?php

declare(strict_types=1);

namespace Foliore\Mcp;

use Foliore\Api\Guard;
use Foliore\App;
use Foliore\Assets;
use Foliore\Http\HttpError;
use Foliore\Http\Request;
use Foliore\Http\Response;
use Foliore\Security\Sessions;
use Foliore\Version;

/**
 * The remote MCP server (Streamable HTTP, stateless, JSON-RPC 2.0) at
 * index.php?mcp, the same way as Atelier's: an assistant such as Claude
 * reads and changes one account's books, and asks Foliore's own AI for their
 * details and covers (Tools). It is reached with the account's token
 * (Access): in the Authorization header (Bearer), or in the address
 * (index.php?mcp=<token>) for clients that take only an address. Never with
 * cookies: a browser does not send the token by itself, so another site can
 * neither call this nor read its answers.
 *
 * A call that waits for OpenAI is answered as a stream (server-sent events
 * when the client takes them, otherwise JSON after spaces) that says
 * something every few seconds, so proxies keep it open. Its work runs in a
 * separate process where the server has one; the call answers before the
 * web server's own limit, and check_request finds what was still running.
 */
final class Server
{
    public const PROTOCOLS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];
    private const KEEPALIVE = 8;
    /** The logo written into serverInfo: 128 px, 256 colours, well under 10 KB. */
    public const INLINE_ICON = 'assets/img/icon-128.png';

    public function __construct(private readonly App $app)
    {
    }

    public function handle(Request $request): Response
    {
        if ($request->method !== 'POST') {
            // Nothing is sent from the server unasked (GET), and there is no session to end (DELETE).
            $response = self::failure(405, -32000, 'Use POST.');
            $response->headers['Allow'] = 'POST';
            return $response;
        }
        try {
            Guard::installed($this->app);
            $session = $this->session($request);
        } catch (HttpError $error) {
            return self::failure($error->status, -32000, $error->getMessage());
        }
        if ($session === null) {
            $response = self::failure(401, -32000, self::token($request) === null ? 'Missing access token.' : 'Invalid or revoked access token.');
            $response->headers['WWW-Authenticate'] = 'Bearer realm="Foliore"';
            return $response;
        }
        try {
            $body = $request->json();
        } catch (HttpError $error) {
            return $error->status === 413 ? self::failure(413, -32600, 'The request is too large.') : self::failure(400, -32700, 'Parse error');
        }
        $batch = array_is_list($body) && $body !== [];
        $messages = $batch ? $body : [$body];
        $tools = new Tools($this->app, $request, $session);

        if (!array_filter($messages, [Tools::class, 'isLong'])) {
            $answers = array_values(array_filter(array_map(fn (mixed $message): ?array => $this->answer($message, $tools, null), $messages)));
            if ($answers === []) {
                return new Response(202, '', 'application/json; charset=utf-8');
            }
            return self::json($batch ? $answers : $answers[0]);
        }

        // Generations wait minutes for OpenAI: the answer is a stream that keeps the connection busy, and the work goes
        // on if the client leaves.
        $sse = str_contains(strtolower((string) $request->header('Accept')), 'text/event-stream');
        $response = Response::stream(function (callable $write) use ($messages, $batch, $tools, $sse): void {
            if (function_exists('ignore_user_abort')) {
                @ignore_user_abort(true);
            }
            $emit = static function (array $message) use ($write, $sse): void {
                $json = json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
                $write($sse ? "event: message\ndata: $json\n\n" : $json);
            };
            $answers = [];
            foreach ($messages as $message) {
                $progress = is_array($message) ? ($message['params']['_meta']['progressToken'] ?? null) : null;
                $started = time();
                $last = time();
                $keepalive = static function (?string $what = null) use ($write, $emit, $sse, $progress, $started, &$last): void {
                    if (time() - $last < self::KEEPALIVE) {
                        return;
                    }
                    $last = time();
                    if ($sse && (is_string($progress) || is_int($progress))) {
                        $emit(['jsonrpc' => '2.0', 'method' => 'notifications/progress',
                            'params' => ['progressToken' => $progress, 'progress' => time() - $started, 'message' => $what ?? 'Working…']]);
                    } else {
                        $write($sse ? ": keepalive\n\n" : ' ');
                    }
                };
                $answer = $this->answer($message, $tools, Tools::isLong($message) ? $keepalive : null);
                if ($answer !== null) {
                    $answers[] = $answer;
                }
            }
            if ($answers === []) {
                return;
            }
            if ($sse) {
                foreach ($answers as $answer) {
                    $emit($answer);
                }
                return;
            }
            $emit($batch ? $answers : $answers[0]);
        }, $sse ? 'text/event-stream' : 'application/json; charset=utf-8');
        $response->headers['Cache-Control'] = 'no-store, no-transform';
        $response->headers['X-Accel-Buffering'] = 'no';
        return $response;
    }

    /**
     * Who the server is, with Foliore's logo for the client to show beside
     * the connector (MCP 2025-11-25). First the logo itself, inline: Claude
     * shows only an icon written into serverInfo (a PNG of 64 to 128 px under
     * 10 KB, the whole serverInfo under about 16,000 characters) and never
     * fetches one from an address, so without it Claude falls back to the
     * favicon of the address's domain, which for a Foliore on a subdomain is
     * the main site's. Then the app's own icons at their public address on
     * this site, for other clients, stamped so a client that keeps icons gets
     * a new one. "sizes" is a list since 2025-11-25, so only those clients get it.
     */
    public static function serverInfo(App $app, Request $request, string $protocol): array
    {
        $base = ($request->isHttps() ? 'https' : 'http') . '://' . $request->host() . $request->basePath();
        $stamp = rawurlencode((new Assets($app->root))->stamp());
        $sizes = strcmp($protocol, '2025-11-25') >= 0;
        $icons = [];
        $inline = @file_get_contents($app->root . '/' . self::INLINE_ICON);
        if (is_string($inline) && $inline !== '') {
            $icons[] = ['src' => 'data:image/png;base64,' . base64_encode($inline), 'mimeType' => 'image/png'] + ($sizes ? ['sizes' => ['128x128']] : []);
        }
        foreach ([512, 192] as $side) {
            $icons[] = ['src' => $base . "assets/img/icon-$side.png?v=$stamp", 'mimeType' => 'image/png'] + ($sizes ? ['sizes' => ["{$side}x{$side}"]] : []);
        }
        return ['name' => 'foliore', 'title' => 'Foliore', 'version' => $app->runningVersion(),
            'description' => 'A private e-book library: details and covers of the books, with AI.',
            'icons' => $icons, 'websiteUrl' => $base];
    }

    /** The account whose token came with the request, bound to the app, or null. */
    private function session(Request $request): ?array
    {
        $token = Access::sessionToken(self::token($request));
        if ($token === null) {
            return null;
        }
        $server = array_intersect_key($request->server, array_flip(['REMOTE_ADDR', 'HTTP_HOST', 'SCRIPT_NAME', 'HTTPS', 'SERVER_PORT', 'HTTP_X_FORWARDED_PROTO']));
        $session = Guard::currentSession($this->app, new Request('GET', [], $server + ['REQUEST_METHOD' => 'GET'], [Sessions::COOKIE => $token], internal: true));
        return $session !== null && $session['kind'] === Sessions::MCP ? $session : null;
    }

    /** The token in the Authorization header, or else in the address. */
    private static function token(Request $request): ?string
    {
        $header = trim((string) ($request->server['HTTP_AUTHORIZATION'] ?? $request->server['REDIRECT_HTTP_AUTHORIZATION'] ?? ''));
        if (preg_match('/^Bearer\s+(\S+)$/i', $header, $match) === 1) {
            return $match[1];
        }
        foreach (['mcp', 'token'] as $name) {
            $value = $request->query[$name] ?? null;
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }
        return null;
    }

    /** The JSON-RPC answer to one message, or null for notifications and a client's answers. */
    private function answer(mixed $message, Tools $tools, ?\Closure $keepalive): ?array
    {
        if (!is_array($message) || ($message['jsonrpc'] ?? null) !== '2.0') {
            return self::error(null, -32600, 'Invalid Request');
        }
        if (!isset($message['method'])) {
            return null; // an answer to a request of the server's: it sends none
        }
        if (!array_key_exists('id', $message)) {
            return null; // notifications/initialized, cancelled…
        }
        $id = $message['id'];
        if (!is_string($id) && !is_int($id)) {
            return self::error(null, -32600, 'Invalid Request');
        }
        $params = $message['params'] ?? [];
        if (!is_array($params)) {
            return self::error($id, -32602, 'Invalid params');
        }
        try {
            $result = match ($message['method']) {
                'initialize' => $this->initialize($params, $tools),
                'ping' => new \stdClass(),
                'tools/list' => ['tools' => Tools::definitions()],
                'tools/call' => $tools->call($params, $keepalive),
                default => null,
            };
        } catch (UnknownTool) {
            return self::error($id, -32602, 'Unknown tool');
        } catch (\Throwable $error) {
            error_log('[Foliore] MCP: ' . $error);
            return self::error($id, -32603, 'Internal error. The details are in the PHP error log.');
        }
        return $result === null ? self::error($id, -32601, 'Method not found') : ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    private function initialize(array $params, Tools $tools): array
    {
        $asked = (string) ($params['protocolVersion'] ?? '');
        $protocol = in_array($asked, self::PROTOCOLS, true) ? $asked : '2025-06-18';
        return [
            'protocolVersion' => $protocol,
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => self::serverInfo($this->app, $tools->origin, $protocol),
            'instructions' => Tools::INSTRUCTIONS,
        ];
    }

    public static function error(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }

    private static function failure(int $status, int $code, string $message): Response
    {
        return self::json(self::error(null, $code, $message), $status);
    }

    private static function json(array $data, int $status = 200): Response
    {
        $response = new Response($status, json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
            'application/json; charset=utf-8');
        $response->headers['Cache-Control'] = 'no-store';
        return $response;
    }
}
