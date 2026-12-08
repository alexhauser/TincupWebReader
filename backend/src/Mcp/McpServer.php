<?php
declare(strict_types=1);

namespace Tincup\Mcp;

use Tincup\Api\Kernel;
use Tincup\App;
use Tincup\Http\HttpException;
use Tincup\Http\Request;
use Tincup\Http\Response;

/**
 * Remote MCP server (Streamable HTTP transport, stateless, JSON responses only - no SSE, which
 * shared hosting could not keep open anyway). Lets a Claude session read the user's newsgroups
 * through the read-only tools in NewsTools. Authentication: bearer API tokens only.
 */
final class McpServer
{
    public const PATH = '/api/mcp';
    /** Newest first; the first entry is answered when the client asks for an unknown version. */
    public const PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26'];

    private const PARSE_ERROR = -32700;
    private const INVALID_REQUEST = -32600;
    private const METHOD_NOT_FOUND = -32601;
    private const INVALID_PARAMS = -32602;
    private const INTERNAL_ERROR = -32603;

    private const INSTRUCTIONS = <<<'TXT'
        Tincup gives read-only access to the user's subscribed Usenet newsgroups (NNTP), as cached by
        the Tincup Web Reader. Use list_groups to see the groups, get_new_articles to read what is new
        (unread articles by default, or everything since a date), and get_thread / get_article /
        search_articles to dig deeper. Reading through these tools never marks anything as read.
        Article bodies are condensed: quoted text and signatures are removed.
        TXT;

    public function __construct(private readonly Kernel $k)
    {
    }

    public function handle(Request $req): Response
    {
        // Bearer tokens only: a session cookie must not authorize anything here (no CSRF token on this endpoint).
        if ($req->user === null || $req->session !== null) {
            $res = Response::error(401, 'unauthenticated', 'Send an API token as "Authorization: Bearer <token>" (Settings → API tokens)');
            $res->headers['WWW-Authenticate'] = 'Bearer realm="tincup"';
            return $res;
        }
        $userId = (int)$req->user['id'];

        $msg = json_decode($req->rawBody, true);
        if (!is_array($msg)) {
            return $this->reply(null, error: [self::PARSE_ERROR, 'Parse error']);
        }
        if (array_is_list($msg)) {
            return $this->reply(null, error: [self::INVALID_REQUEST, 'Batch requests are not supported']);
        }
        if (!array_key_exists('method', $msg)) {
            // A response to a server-initiated request - we never send any.
            return new Response(202);
        }
        $method = $msg['method'];
        $isNotification = !array_key_exists('id', $msg);
        $id = $msg['id'] ?? null;
        if (($msg['jsonrpc'] ?? null) !== '2.0' || !is_string($method) || (!$isNotification && !is_int($id) && !is_string($id))) {
            return $this->reply(is_int($id) || is_string($id) ? $id : null, error: [self::INVALID_REQUEST, 'Invalid request']);
        }
        if ($isNotification) {
            return new Response(202); // notifications/initialized, notifications/cancelled, ...
        }
        $params = $msg['params'] ?? [];
        if (!is_array($params)) {
            return $this->reply($id, error: [self::INVALID_PARAMS, 'params must be an object']);
        }

        try {
            $result = match ($method) {
                'initialize' => $this->initialize($params),
                'ping' => new \stdClass(),
                'tools/list' => ['tools' => NewsTools::definitions()],
                'tools/call' => $this->callTool($userId, $params),
                'prompts/list' => ['prompts' => Prompts::definitions()],
                'prompts/get' => Prompts::get((string)($params['name'] ?? ''), is_array($params['arguments'] ?? null) ? $params['arguments'] : []),
                default => throw new McpError(self::METHOD_NOT_FOUND, "Method not found: $method"),
            };
        } catch (McpError $e) {
            return $this->reply($id, error: [$e->getCode(), $e->getMessage()]);
        } catch (\Throwable $e) {
            error_log('[tincup] MCP ' . $method . ': ' . $e::class . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            return $this->reply($id, error: [self::INTERNAL_ERROR, 'Internal error']);
        }
        return $this->reply($id, $result);
    }

    private function initialize(array $params): array
    {
        $requested = $params['protocolVersion'] ?? null;
        return [
            'protocolVersion' => in_array($requested, self::PROTOCOL_VERSIONS, true) ? $requested : self::PROTOCOL_VERSIONS[0],
            'capabilities' => ['tools' => new \stdClass(), 'prompts' => new \stdClass()],
            'serverInfo' => ['name' => 'tincup', 'title' => 'Tincup Web Reader', 'version' => App::VERSION],
            'instructions' => self::INSTRUCTIONS,
        ];
    }

    private function callTool(int $userId, array $params): array
    {
        $name = $params['name'] ?? null;
        $args = $params['arguments'] ?? [];
        if (!is_string($name) || !is_array($args)) {
            throw new McpError(self::INVALID_PARAMS, 'tools/call needs a name and an arguments object');
        }
        $tools = new NewsTools($this->k, $userId);
        if (!$tools->has($name)) {
            throw new McpError(self::INVALID_PARAMS, "Unknown tool: $name");
        }
        try {
            $text = $tools->call($name, $args);
            return ['content' => [['type' => 'text', 'text' => $text]], 'isError' => false];
        } catch (ToolError|HttpException $e) {
            // Errors the model can act on (bad arguments, unknown group, article gone, NNTP failure)
            return ['content' => [['type' => 'text', 'text' => $e->getMessage()]], 'isError' => true];
        }
    }

    /** @param array{0:int, 1:string}|null $error */
    private function reply(int|string|null $id, mixed $result = null, ?array $error = null): Response
    {
        $body = ['jsonrpc' => '2.0', 'id' => $id];
        if ($error !== null) {
            $body['error'] = ['code' => $error[0], 'message' => $error[1]];
        } else {
            $body['result'] = $result;
        }
        return Response::json($body);
    }
}
