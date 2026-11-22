<?php
declare(strict_types=1);

namespace Tincup\Mime;

/**
 * A parsed MIME entity. Leaf parts carry their (still transfer-encoded) body;
 * multipart entities carry children.
 */
final class MimePart
{
    /** @var MimePart[] */
    public array $children = [];

    /**
     * @param array<string,string> $headers lowercase name => raw value
     * @param array<string,string> $typeParams
     * @param array<string,string> $dispositionParams
     */
    public function __construct(
        public readonly array $headers,
        public readonly string $contentType,
        public readonly array $typeParams,
        public readonly string $disposition,
        public readonly array $dispositionParams,
        public readonly string $transferEncoding,
        public readonly string $rawBody,
    ) {
    }

    public static function parse(string $raw, string $defaultType = 'text/plain'): self
    {
        [$headerBlock, $body] = Headers::splitMessage($raw);
        return self::fromParts(Headers::parse($headerBlock), $body, $defaultType, 0);
    }

    /** @param array<string,string> $headers */
    private static function fromParts(array $headers, string $body, string $defaultType, int $depth): self
    {
        $ct = $headers['content-type'] ?? '';
        [$type, $typeParams] = $ct === '' ? [$defaultType, []] : Headers::parseParams($ct);
        if ($type === '' || !str_contains($type, '/')) {
            $type = $defaultType;
        }
        [$disp, $dispParams] = isset($headers['content-disposition'])
            ? Headers::parseParams($headers['content-disposition']) : ['', []];
        $cte = strtolower(trim($headers['content-transfer-encoding'] ?? '7bit'));

        $part = new self($headers, $type, $typeParams, $disp, $dispParams, $cte, $body);

        if (str_starts_with($type, 'multipart/') && !empty($typeParams['boundary']) && $depth < 20) {
            $childDefault = $type === 'multipart/digest' ? 'message/rfc822' : 'text/plain';
            foreach (self::splitMultipart($body, $typeParams['boundary']) as $chunk) {
                [$hb, $b] = Headers::splitMessage($chunk);
                $part->children[] = self::fromParts(Headers::parse($hb), $b, $childDefault, $depth + 1);
            }
        }
        return $part;
    }

    /** @return string[] raw body parts between the boundaries (without preamble/epilogue) */
    public static function splitMultipart(string $body, string $boundary): array
    {
        $delim = '--' . $boundary;
        $lines = preg_split("/\r?\n/", $body);
        $parts = [];
        $current = null;
        foreach ($lines as $line) {
            $trimmed = rtrim($line, " \t");
            if ($trimmed === $delim . '--') {
                if ($current !== null) {
                    $parts[] = $current;
                }
                $current = null;
                break;
            }
            if ($trimmed === $delim) {
                if ($current !== null) {
                    $parts[] = $current;
                }
                $current = [];
                continue;
            }
            if ($current !== null) {
                $current[] = $line;
            }
        }
        if ($current !== null && $current !== []) {
            // Missing closing boundary - keep what we have
            $parts[] = $current;
        }
        return array_map(static fn(array $l) => implode("\r\n", $l), $parts);
    }

    public function isMultipart(): bool
    {
        return str_starts_with($this->contentType, 'multipart/');
    }

    public function charset(): ?string
    {
        return $this->typeParams['charset'] ?? null;
    }

    public function filename(): ?string
    {
        $name = $this->dispositionParams['filename'] ?? $this->typeParams['name'] ?? null;
        if ($name === null || $name === '') {
            return null;
        }
        $name = Headers::decode($name);
        // Never trust path components in filenames
        $name = basename(str_replace('\\', '/', $name));
        return $name === '' ? null : $name;
    }

    /** Body with the content transfer encoding removed (raw bytes). */
    public function decodedBody(): string
    {
        return match ($this->transferEncoding) {
            'base64' => base64_decode(preg_replace('/[^A-Za-z0-9+\/=]/', '', $this->rawBody), false) ?: '',
            'quoted-printable' => quoted_printable_decode($this->rawBody),
            default => $this->rawBody,
        };
    }

    /** Decoded text content as UTF-8 (for text/* parts). */
    public function text(): string
    {
        return Charset::toUtf8($this->decodedBody(), $this->charset());
    }

    public function isAttachment(): bool
    {
        if ($this->disposition === 'attachment') {
            return true;
        }
        if ($this->isMultipart()) {
            return false;
        }
        if (str_starts_with($this->contentType, 'text/plain') || $this->contentType === 'text/html') {
            return $this->filename() !== null && $this->disposition !== 'inline';
        }
        return !str_starts_with($this->contentType, 'text/') || $this->filename() !== null;
    }
}
