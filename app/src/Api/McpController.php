<?php

declare(strict_types=1);

namespace Foliore\Api;

use Foliore\App;
use Foliore\Http\Request;
use Foliore\Http\Response;
use Foliore\Mcp\Access;

/**
 * Settings › Assistants: the signed-in account's access for an assistant
 * over MCP (Mcp\Access). The token is in the answer that makes it, and
 * nowhere else afterwards.
 */
final class McpController
{
    public function __construct(private readonly App $app)
    {
    }

    public function status(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        return Response::json(['mcp' => Access::status($this->app, $session['account']), 'url' => Access::url($request)]);
    }

    /** A new token, replacing the account's earlier one. */
    public function token(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $key = Guard::libraryKey($this->app, $session);
        $token = Access::issue($this->app, $session['account'], $key, $request);
        return Response::json([
            'mcp' => Access::status($this->app, $session['account']),
            'url' => Access::url($request),
            'token' => $token,
            'connectorUrl' => Access::connectorUrl($request, $token),
            'name' => Access::CLIENT_NAME,
        ]);
    }

    public function revoke(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        Access::revoke($this->app, $session['account']);
        return Response::json(['mcp' => null, 'url' => Access::url($request)]);
    }
}
