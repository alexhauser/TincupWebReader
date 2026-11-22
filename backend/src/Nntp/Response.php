<?php
declare(strict_types=1);

namespace Tincup\Nntp;

final class Response
{
    /**
     * @param string[]|null $lines Lines of a multi-line response (dot-unstuffed, without CRLF), or null
     */
    public function __construct(
        public readonly int $code,
        public readonly string $text,
        public readonly ?array $lines = null,
    ) {
    }

    public function isSuccess(): bool
    {
        return $this->code >= 100 && $this->code < 400;
    }

    /** Joins multi-line data back into CRLF separated raw text (e.g. a raw article). */
    public function body(): string
    {
        return $this->lines === null ? '' : implode("\r\n", $this->lines) . "\r\n";
    }
}
