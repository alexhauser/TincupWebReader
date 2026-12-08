<?php
declare(strict_types=1);

namespace Tincup\Http;

final class Request
{
    private ?array $json = null;
    /** Authenticated user row (set by the auth middleware). */
    public ?array $user = null;
    /** Current session row, null for bearer-token requests. */
    public ?array $session = null;
    /** Scope of the bearer token ('full' or 'mcp'), null for session and anonymous requests. */
    public ?string $tokenScope = null;

    /**
     * @param array<string,string> $headers lowercase names
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query = [],
        public readonly array $headers = [],
        public readonly array $cookies = [],
        public readonly string $rawBody = '',
        public readonly array $post = [],
        public readonly array $files = [],
        public readonly string $ip = '',
    ) {
    }

    public static function fromGlobals(): self
    {
        $headers = [];
        foreach ($_SERVER as $k => $v) {
            if (str_starts_with($k, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($k, 5)))] = (string)$v;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = $_SERVER['CONTENT_TYPE'];
        }
        if (!isset($headers['authorization']) && isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $headers['authorization'] = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        }
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $path = parse_url($uri, PHP_URL_PATH) ?: '/';
        // Support installation in a sub directory: strip everything before /api/
        $apiPos = strpos($path, '/api/');
        if ($apiPos !== false && $apiPos > 0) {
            $path = substr($path, $apiPos);
        }
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $isMultipart = str_starts_with($headers['content-type'] ?? '', 'multipart/form-data');
        return new self(
            $method,
            rtrim($path, '/') ?: '/',
            $_GET,
            $headers,
            $_COOKIE,
            $isMultipart ? '' : (string)file_get_contents('php://input'),
            $_POST,
            $_FILES,
            (string)($_SERVER['REMOTE_ADDR'] ?? ''),
        );
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /** JSON body (or form fields for multipart requests). */
    public function json(): array
    {
        if ($this->json === null) {
            if ($this->rawBody !== '') {
                $data = json_decode($this->rawBody, true);
                if (!is_array($data)) {
                    throw new HttpException(400, 'invalid_json', 'Request body is not valid JSON');
                }
                $this->json = $data;
            } else {
                $this->json = $this->post;
            }
        }
        return $this->json;
    }

    public function input(string $key, mixed $default = null): mixed
    {
        return $this->json()[$key] ?? $default;
    }

    public function str(string $key, string $default = ''): string
    {
        $v = $this->input($key, $default);
        return is_scalar($v) ? trim((string)$v) : $default;
    }

    public function int(string $key, int $default = 0): int
    {
        $v = $this->input($key, $default);
        return is_numeric($v) ? (int)$v : $default;
    }

    public function bool(string $key, bool $default = false): bool
    {
        $v = $this->input($key, $default);
        return filter_var($v, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
    }

    public function query(string $key, ?string $default = null): ?string
    {
        $v = $this->query[$key] ?? $default;
        return is_scalar($v) ? (string)$v : $default;
    }

    public function userAgent(): string
    {
        return substr($this->header('user-agent') ?? '', 0, 255);
    }

    public function userId(): int
    {
        if ($this->user === null) {
            throw new HttpException(401, 'unauthenticated', 'Login required');
        }
        return (int)$this->user['id'];
    }
}
