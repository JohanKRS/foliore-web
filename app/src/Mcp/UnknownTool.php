<?php

declare(strict_types=1);

namespace Foliore\Mcp;

/** A tools/call for a tool this server doesn't have: a JSON-RPC error, not a failed tool. */
final class UnknownTool extends \RuntimeException
{
}
