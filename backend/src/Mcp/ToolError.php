<?php
declare(strict_types=1);

namespace Tincup\Mcp;

/** Tool execution error, reported to the model as a tool result with isError = true. */
final class ToolError extends \RuntimeException
{
}
