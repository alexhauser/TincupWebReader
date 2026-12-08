<?php
declare(strict_types=1);

namespace Tincup\Mcp;

/** JSON-RPC protocol error (the exception code is the JSON-RPC error code). */
final class McpError extends \RuntimeException
{
    public function __construct(int $code, string $message)
    {
        parent::__construct($message, $code);
    }
}
