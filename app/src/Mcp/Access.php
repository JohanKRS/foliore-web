<?php

declare(strict_types=1);

namespace Foliore\Mcp;

use Foliore\Accounts\Account;
use Foliore\App;
use Foliore\Http\Request;
use Foliore\Security\LibraryKey;
use Foliore\Security\Sessions;
use Foliore\Security\Vault;
use Foliore\Storage\Database;

/**
 * An account's access for an assistant (Claude or any other MCP client): a
 * token made in Settings and shown once, which reaches the account's
 * library through index.php?mcp (see Server). Behind it is a session of its
 * own kind (Sessions::MCP), so the server keeps only its SHA-256 and the
 * library key sealed with it, as for a browser's cookie; it lasts until it
 * is revoked or a new one is made, and signs in no browser.
 */
final class Access
{
    /** What starts every token, so it is recognized wherever it is pasted. */
    public const PREFIX = 'fmcp_';
    /** How a client names this server in its own settings (Claude Code's "claude mcp add"). */
    public const CLIENT_NAME = 'foliore';

    /** A new token for the account, which replaces the one it had: the earlier one stops working at once. */
    public static function issue(App $app, Account $account, LibraryKey $key, Request $request): string
    {
        $pdo = $app->instancePdo();
        $token = Database::transaction($pdo, static function (\PDO $pdo) use ($app, $account, $key, $request): string {
            $sessions = new Sessions($pdo);
            $sessions->revokeMcp($account->id);
            $session = $sessions->create($account->id, $request->ip(), 'MCP', $app->now(), Sessions::MCP);
            $sessions->setVault($session['idHash'], Vault::sealForSession($key, $session['token']));
            return $session['token'];
        });
        return self::PREFIX . $token;
    }

    /** The session's token inside an assistant's token, or null for anything else. */
    public static function sessionToken(?string $token): ?string
    {
        return is_string($token) && preg_match('/^' . self::PREFIX . '([a-f0-9]{64})$/D', trim($token), $match) === 1 ? $match[1] : null;
    }

    /**
     * When the account's access was made and last used, in milliseconds, or
     * null when it has none.
     *
     * @return array{createdAt: int, lastUsedAt: ?int}|null
     */
    public static function status(App $app, Account $account): ?array
    {
        $found = (new Sessions($app->instancePdo()))->mcp($account->id);
        return $found === null ? null : ['createdAt' => $found['createdAt'] * 1000, 'lastUsedAt' => $found['lastUsedAt'] === null ? null : $found['lastUsedAt'] * 1000];
    }

    public static function revoke(App $app, Account $account): void
    {
        (new Sessions($app->instancePdo()))->revokeMcp($account->id);
    }

    /** The server's address for a client that sends the token in a header. */
    public static function url(Request $request): string
    {
        return ($request->isHttps() ? 'https' : 'http') . '://' . $request->host() . $request->basePath() . 'index.php?mcp';
    }

    /** The address with the token in it, for clients that take only an address (Claude's custom connectors). */
    public static function connectorUrl(Request $request, string $token): string
    {
        return self::url($request) . '=' . rawurlencode($token);
    }
}
