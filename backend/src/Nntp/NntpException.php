<?php
declare(strict_types=1);

namespace Tincup\Nntp;

class NntpException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $responseCode = 0, ?\Throwable $previous = null)
    {
        parent::__construct($message, $responseCode, $previous);
    }
}
