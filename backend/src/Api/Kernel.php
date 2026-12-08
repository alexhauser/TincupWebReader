<?php
declare(strict_types=1);

namespace Tincup\Api;

use Tincup\App;
use Tincup\Auth\AuthService;
use Tincup\Http\HttpException;
use Tincup\Http\Request;
use Tincup\Http\Response;
use Tincup\Http\Router;
use Tincup\Mcp\McpServer;
use Tincup\Service\ArticleService;
use Tincup\Service\ChangeLog;
use Tincup\Service\GroupService;
use Tincup\Service\PostService;
use Tincup\Service\ServerService;
use Tincup\Service\SetupService;
use Tincup\Sync\BodyFetcher;
use Tincup\Sync\SyncService;

/** HTTP entry point: routing, authentication, CSRF and error handling. */
final class Kernel
{
    public readonly AuthService $auth;
    public readonly ChangeLog $changeLog;
    public readonly ServerService $servers;
    public readonly GroupService $groups;
    public readonly ArticleService $articles;
    public readonly SyncService $sync;
    public readonly BodyFetcher $bodies;
    public readonly PostService $posts;
    public readonly SetupService $setup;
    public readonly McpServer $mcp;
    private Router $router;

    public function __construct(public readonly App $app)
    {
        $db = $app->db();
        $this->auth = new AuthService($app);
        $this->changeLog = new ChangeLog($db);
        $this->servers = new ServerService($app, $this->changeLog);
        $this->groups = new GroupService($db, $this->servers, $this->changeLog);
        $this->bodies = new BodyFetcher($db, $this->servers, (int)$app->config('body_prefetch_max_bytes'));
        $this->articles = new ArticleService($db, $this->servers, $this->groups, $this->changeLog, $this->bodies);
        $this->sync = new SyncService($db, $this->servers);
        $this->posts = new PostService($app, $this->servers, $this->articles);
        $this->setup = new SetupService($app, $this->auth);
        $this->mcp = new McpServer($this);
        $this->router = new Router();
        Routes::register($this->router, $this);
    }

    public function handle(Request $req): Response
    {
        try {
            $route = $this->router->match($req->method, $req->path);
            $authenticated = $route['auth'] !== Router::AUTH_TOKEN && $this->auth->authenticate($req);
            $this->auth->checkOrigin($req);
            if ($req->tokenScope !== null && $req->tokenScope !== 'full' && $req->path !== McpServer::PATH) {
                throw new HttpException(403, 'insufficient_scope', 'This API token may only be used for the MCP connector');
            }
            if ($route['auth'] !== Router::AUTH_NONE && $route['auth'] !== Router::AUTH_TOKEN) {
                if (!$authenticated) {
                    throw new HttpException(401, 'unauthenticated', 'Please log in');
                }
                if ($route['auth'] === Router::AUTH_ADMIN && !(int)$req->user['is_admin']) {
                    throw new HttpException(403, 'forbidden', 'Administrator privileges required');
                }
                $this->auth->checkCsrf($req);
            }
            $res = ($route['handler'])($req, $route['params']);
            if (!$res instanceof Response) {
                $res = Response::json($res);
            }
        } catch (HttpException $e) {
            $res = Response::error($e->status, $e->errorCode, $e->getMessage(), $e->extra);
        } catch (\Throwable $e) {
            error_log('[tincup] ' . $e::class . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            $res = Response::error(500, 'internal_error', 'An internal error occurred');
        }
        $res->headers += [
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'same-origin',
            'X-Frame-Options' => 'DENY',
        ];
        return $res;
    }
}
