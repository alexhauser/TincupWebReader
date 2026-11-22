<?php
declare(strict_types=1);

namespace Tincup\Http;

final class Router
{
    /** @var array<int, array{method:string, regex:string, handler:callable, auth:string}> */
    private array $routes = [];

    public const AUTH_NONE = 'none';
    public const AUTH_USER = 'user';
    public const AUTH_ADMIN = 'admin';
    /** No session lookup at all (works before the schema exists); the handler checks a config token. */
    public const AUTH_TOKEN = 'token';

    public function add(string $method, string $pattern, callable $handler, string $auth = self::AUTH_USER): void
    {
        $regex = '#^' . preg_replace('#\{(\w+)\}#', '(?P<$1>[^/]+)', $pattern) . '$#';
        $this->routes[] = ['method' => $method, 'regex' => $regex, 'handler' => $handler, 'auth' => $auth];
    }

    public function get(string $p, callable $h, string $auth = self::AUTH_USER): void { $this->add('GET', $p, $h, $auth); }
    public function post(string $p, callable $h, string $auth = self::AUTH_USER): void { $this->add('POST', $p, $h, $auth); }
    public function put(string $p, callable $h, string $auth = self::AUTH_USER): void { $this->add('PUT', $p, $h, $auth); }
    public function delete(string $p, callable $h, string $auth = self::AUTH_USER): void { $this->add('DELETE', $p, $h, $auth); }

    /** @return array{handler:callable, params:array<string,string>, auth:string} */
    public function match(string $method, string $path): array
    {
        $methodMismatch = false;
        foreach ($this->routes as $r) {
            if (preg_match($r['regex'], $path, $m)) {
                if ($r['method'] !== $method) {
                    $methodMismatch = true;
                    continue;
                }
                $params = array_map('rawurldecode', array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY));
                return ['handler' => $r['handler'], 'params' => $params, 'auth' => $r['auth']];
            }
        }
        if ($methodMismatch) {
            throw new HttpException(405, 'method_not_allowed', 'Method not allowed');
        }
        throw new HttpException(404, 'not_found', 'Not found');
    }
}
