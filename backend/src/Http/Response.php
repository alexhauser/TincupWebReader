<?php
declare(strict_types=1);

namespace Tincup\Http;

class Response
{
    /** @var array<int, string> raw Set-Cookie header values */
    public array $cookies = [];

    public function __construct(
        public int $status = 200,
        public array $headers = [],
        public string $body = '',
    ) {
    }

    public static function json(mixed $data, int $status = 200): self
    {
        return new self($status, ['Content-Type' => 'application/json; charset=utf-8'],
            json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
    }

    public static function noContent(): self
    {
        return new self(204);
    }

    public static function error(int $status, string $code, string $message, array $extra = []): self
    {
        return self::json(['error' => $code, 'message' => $message] + $extra, $status);
    }

    public function setCookie(string $name, string $value, int $expires, bool $secure, bool $httpOnly = true): void
    {
        $parts = [rawurlencode($name) . '=' . rawurlencode($value), 'Path=/', 'SameSite=Lax'];
        if ($expires !== 0) {
            $parts[] = 'Expires=' . gmdate('D, d M Y H:i:s', $expires) . ' GMT';
            $parts[] = 'Max-Age=' . max(0, $expires - time());
        }
        if ($secure) {
            $parts[] = 'Secure';
        }
        if ($httpOnly) {
            $parts[] = 'HttpOnly';
        }
        $this->cookies[] = implode('; ', $parts);
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $k => $v) {
            header("$k: $v");
        }
        foreach ($this->cookies as $c) {
            header('Set-Cookie: ' . $c, false);
        }
        echo $this->body;
    }
}
