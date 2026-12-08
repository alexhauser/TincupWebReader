<?php
declare(strict_types=1);

namespace Tincup\Tests;

use PHPUnit\Framework\TestCase;
use Tincup\Api\Kernel;
use Tincup\App;
use Tincup\Crypto\SecretBox;
use Tincup\Http\Request;
use Tincup\Http\Response;
use Tincup\Mcp\NewsTools;
use Tincup\Mcp\ToolError;

final class McpTest extends TestCase
{
    private Kernel $k;
    private int $userId;
    private int $serverId;
    private int $gid;
    private int $gid2;
    private string $token;
    private int $rpcId = 0;

    protected function setUp(): void
    {
        $app = new App(array_replace(App::defaults(), [
            'db' => ['dsn' => 'sqlite::memory:'],
            'app_key' => SecretBox::generateKey(),
            'secure_cookies' => false,
            'base_url' => 'http://localhost',
            'mcp_fetch_budget' => 3,
        ]));
        $app->migrator()->migrate();
        $this->k = new Kernel($app);
        $this->userId = $this->k->auth->createUser('admin@example.com', 'Admin', 'correct horse battery', true);
        $this->token = $this->k->auth->createApiToken($this->userId, 'Claude', 'mcp')['token'];

        // Port 9 on localhost: connection refused at once, so a missing body is never fetched
        $server = $this->k->servers->create($this->userId, ['host' => '127.0.0.1', 'port' => 9, 'fromName' => 'Me', 'fromEmail' => 'me@example.com']);
        $this->serverId = (int)$server['id'];
        $db = $app->db();
        $db->insert('newsgroups', ['server_id' => $this->serverId, 'name' => 'de.comp.lang.php', 'subscribed' => 1, 'last_sync_at' => 1704200000]);
        $this->gid = (int)$db->value("SELECT id FROM newsgroups WHERE name = 'de.comp.lang.php'");
        $db->insert('newsgroups', ['server_id' => $this->serverId, 'name' => 'de.test', 'subscribed' => 1]);
        $this->gid2 = (int)$db->value("SELECT id FROM newsgroups WHERE name = 'de.test'");

        $ov = static fn($n, $id, $subj, $from, $refs, $date) => [
            'number' => $n, 'subject' => $subj, 'from' => $from, 'date' => $date,
            'message_id' => $id, 'references' => $refs, 'bytes' => 100, 'lines' => 3, 'xref' => '',
        ];
        $this->k->sync->storeOverview($this->serverId, $this->gid, [
            $ov(1, '<a@x>', 'PHP 8.5 released', 'Alice <alice@example.org>', '', 'Mon, 1 Jan 2024 10:00:00 +0000'),
            $ov(2, '<b@x>', 'Re: PHP 8.5 released', 'Me <me@example.com>', '<a@x>', 'Mon, 1 Jan 2024 11:00:00 +0000'),
            $ov(3, '<c@x>', 'Re: PHP 8.5 released', 'Bob <bob@example.org>', '<a@x> <b@x>', 'Tue, 2 Jan 2024 10:00:00 +0000'),
            $ov(4, '<d@x>', 'Old question', 'Carol <carol@example.org>', '', 'Mon, 1 Jan 2018 10:00:00 +0000'),
        ]);
        $this->k->sync->storeOverview($this->serverId, $this->gid2, [
            $ov(1, '<c@x>', 'Re: PHP 8.5 released', 'Bob <bob@example.org>', '<a@x> <b@x>', 'Tue, 2 Jan 2024 10:00:00 +0000'),
        ]);
        $body = static fn(string $text) => "From: x\r\nSubject: x\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n" . str_replace("\n", "\r\n", $text);
        $this->k->bodies->storeBody($this->id('<a@x>'), $body("Pipe operator and more.\n\n-- \nAlice's sig\n"));
        $this->k->bodies->storeBody($this->id('<b@x>'), $body("Alice wrote:\n> Pipe operator and more.\n\nFinally!\n"));
        $this->k->bodies->storeBody($this->id('<c@x>'), $body("Me wrote:\n> Finally!\n\nAgreed, upgrading next week.\n"));
        // <d@x> has no body; the server is unreachable
        $db->exec('UPDATE article_groups SET is_read = 1 WHERE article_id = ?', [$this->id('<a@x>')]);
    }

    private function id(string $msgId): int
    {
        return (int)$this->k->app->db()->value('SELECT id FROM articles WHERE message_id = ?', [$msgId]);
    }

    private function http(string $method, string $body, array $headers = [], array $cookies = []): Response
    {
        $req = new Request($method, '/api/mcp', [], $headers + ['host' => 'localhost', 'content-type' => 'application/json'],
            $cookies, $body, [], [], '127.0.0.1');
        return $this->k->handle($req);
    }

    /** Sends a JSON-RPC request with the MCP token and returns the decoded response. */
    private function rpc(string $method, array $params = [], ?string $token = null): array
    {
        $msg = ['jsonrpc' => '2.0', 'id' => ++$this->rpcId, 'method' => $method] + ($params ? ['params' => $params] : []);
        $res = $this->http('POST', json_encode($msg), ['authorization' => 'Bearer ' . ($token ?? $this->token)]);
        $this->assertSame(200, $res->status, $res->body);
        $data = json_decode($res->body, true);
        $this->assertSame($this->rpcId, $data['id']);
        return $data;
    }

    private function tool(string $name, array $args = []): array
    {
        $r = $this->rpc('tools/call', ['name' => $name, 'arguments' => $args]);
        $this->assertArrayHasKey('result', $r, json_encode($r));
        return ['text' => $r['result']['content'][0]['text'], 'isError' => $r['result']['isError']];
    }

    public function testInitializeAndListing(): void
    {
        $init = $this->rpc('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1']]);
        $this->assertSame('2025-06-18', $init['result']['protocolVersion']);
        $this->assertSame('tincup', $init['result']['serverInfo']['name']);
        $this->assertSame(App::VERSION, $init['result']['serverInfo']['version']);
        $this->assertSame('2025-11-25', $this->rpc('initialize', ['protocolVersion' => '1999-01-01'])['result']['protocolVersion']);

        $notif = $this->http('POST', '{"jsonrpc":"2.0","method":"notifications/initialized"}', ['authorization' => 'Bearer ' . $this->token]);
        $this->assertSame(202, $notif->status);
        $this->assertSame('', $notif->body);

        $this->assertEquals([], $this->rpc('ping')['result']);
        $tools = array_column($this->rpc('tools/list')['result']['tools'], null, 'name');
        $this->assertSame(['list_groups', 'get_new_articles', 'get_thread', 'get_article', 'search_articles'], array_keys($tools));
        $this->assertTrue($tools['get_new_articles']['annotations']['readOnlyHint']);
        // Empty properties must serialize as a JSON object
        $raw = $this->http('POST', '{"jsonrpc":"2.0","id":99,"method":"tools/list"}', ['authorization' => 'Bearer ' . $this->token])->body;
        $this->assertStringContainsString('"properties":{}', $raw);

        $prompts = $this->rpc('prompts/list')['result']['prompts'];
        $this->assertSame('summarize_new', $prompts[0]['name']);
        $p = $this->rpc('prompts/get', ['name' => 'summarize_new', 'arguments' => ['groups' => 'de.comp.*, de.test', 'since' => '3d']]);
        $text = $p['result']['messages'][0]['content']['text'];
        $this->assertStringContainsString('get_new_articles (groups = ["de.comp.*","de.test"], since = "3d")', $text);

        $this->assertSame(-32601, $this->rpc('resources/list')['error']['code']);
        $this->assertSame(-32602, $this->rpc('tools/call', ['name' => 'nope', 'arguments' => []])['error']['code']);
        $this->assertSame(-32602, $this->rpc('prompts/get', ['name' => 'nope'])['error']['code']);

        $auth = ['authorization' => 'Bearer ' . $this->token];
        $this->assertSame(-32700, json_decode($this->http('POST', '{nope', $auth)->body, true)['error']['code']);
        $this->assertSame(-32600, json_decode($this->http('POST', '[{"jsonrpc":"2.0","id":1,"method":"ping"}]', $auth)->body, true)['error']['code']);
        $this->assertSame(405, $this->http('GET', '', $auth)->status);
        $this->assertSame(405, $this->http('DELETE', '', $auth)->status);
    }

    public function testAuthentication(): void
    {
        $ping = '{"jsonrpc":"2.0","id":1,"method":"ping"}';
        $res = $this->http('POST', $ping);
        $this->assertSame(401, $res->status);
        $this->assertSame('Bearer realm="tincup"', $res->headers['WWW-Authenticate']);
        $this->assertSame(401, $this->http('POST', $ping, ['authorization' => 'Bearer tcp_wrong'])->status);

        // A logged-in browser session is not accepted (no CSRF protection on this endpoint)
        $login = $this->k->handle(new Request('POST', '/api/auth/login', [], ['host' => 'localhost'], [],
            json_encode(['email' => 'admin@example.com', 'password' => 'correct horse battery']), [], [], '127.0.0.1'));
        [$pair] = explode(';', $login->cookies[0]);
        [$name, $value] = explode('=', $pair, 2);
        $this->assertSame(401, $this->http('POST', $ping, [], [$name => rawurldecode($value)])->status);

        // Cross-origin requests are rejected
        $this->assertSame(403, $this->http('POST', $ping, ['authorization' => 'Bearer ' . $this->token, 'origin' => 'https://evil.example'])->status);

        // An MCP token cannot use the rest of the API; a full token can use both
        $res = $this->k->handle(new Request('GET', '/api/groups', [], ['host' => 'localhost', 'authorization' => 'Bearer ' . $this->token]));
        $this->assertSame(403, $res->status);
        $this->assertSame('insufficient_scope', json_decode($res->body, true)['error']);
        $full = $this->k->auth->createApiToken($this->userId, 'App')['token'];
        $res = $this->k->handle(new Request('GET', '/api/groups', [], ['host' => 'localhost', 'authorization' => 'Bearer ' . $full]));
        $this->assertSame(200, $res->status);
        $this->assertArrayHasKey('result', $this->rpc('ping', [], $full));
    }

    public function testTokenScopeViaApi(): void
    {
        $full = $this->k->auth->createApiToken($this->userId, 'App')['token'];
        $call = fn(string $method, string $path, array $body = []) => $this->k->handle(new Request($method, $path, [],
            ['host' => 'localhost', 'authorization' => 'Bearer ' . $full], [], $body ? json_encode($body) : ''));
        $created = json_decode($call('POST', '/api/me/tokens', ['name' => 'Claude', 'scope' => 'mcp'])->body, true);
        $this->assertSame('mcp', $created['scope']);
        $this->assertSame(422, $call('POST', '/api/me/tokens', ['name' => 'x', 'scope' => 'admin'])->status);
        $list = json_decode($call('GET', '/api/me/tokens')->body, true);
        $this->assertSame(['mcp', 'full', 'mcp'], array_column($list, 'scope'));
    }

    public function testListGroups(): void
    {
        $r = $this->tool('list_groups');
        $this->assertFalse($r['isError']);
        $this->assertStringContainsString('you post as Me <me@example.com>', $r['text']);
        $this->assertStringContainsString("- de.comp.lang.php (group {$this->gid}): 3 unread of 4, last sync 2024-01-02", $r['text']);
        $this->assertStringContainsString('- de.test', $r['text']);
    }

    public function testNewArticlesUnread(): void
    {
        $before = $this->k->app->db()->all('SELECT article_id, newsgroup_id, is_read FROM article_groups ORDER BY article_id, newsgroup_id');
        $r = $this->tool('get_new_articles');
        $text = $r['text'];
        $this->assertFalse($r['isError']);
        $this->assertStringStartsWith('3 unread articles in de.comp.lang.php, de.test.', $text);
        // <a@x> is read: not listed, but named as the parent
        $this->assertStringNotContainsString('Pipe operator', $text);
        $this->assertStringContainsString("#{$this->id('<b@x>')} Me (you), 2024-01-01 11:00 UTC, reply to #{$this->id('<a@x>')} Alice", $text);
        $this->assertStringContainsString("Bob, 2024-01-02 10:00 UTC, reply to #{$this->id('<b@x>')} Me (reply to you) | also in de.test", $text);
        $this->assertStringContainsString("Finally!", $text);
        $this->assertStringContainsString("Agreed, upgrading next week.", $text);
        $this->assertStringNotContainsString('Me wrote', $text);
        $this->assertStringContainsString('--- Thread: PHP 8.5 released ---', $text);
        // Cross-post shown once, in the first group
        $this->assertSame(1, substr_count($text, 'Agreed, upgrading'));
        $this->assertStringNotContainsString('=== de.test', $text);
        // Missing body, unreachable server
        $this->assertStringContainsString("Old question", $text);
        $this->assertStringContainsString('(text not downloaded)', $text);
        $this->assertStringContainsString('Note: Could not download article texts from 127.0.0.1', $text);
        // Read state untouched
        $this->assertSame($before, $this->k->app->db()->all('SELECT article_id, newsgroup_id, is_read FROM article_groups ORDER BY article_id, newsgroup_id'));
    }

    public function testNewArticlesSinceGroupsAndPaging(): void
    {
        $text = $this->tool('get_new_articles', ['since' => '2023-12-31', 'groups' => ['de.comp.*']])['text'];
        $this->assertStringStartsWith('3 articles since 2023-12-31 00:00 UTC in de.comp.lang.php.', $text);
        $this->assertStringContainsString('Pipe operator and more.', $text);
        $this->assertStringNotContainsString("Alice's sig", $text);
        $this->assertStringNotContainsString('Old question', $text);

        $page1 = $this->tool('get_new_articles', ['since' => '2023-12-31', 'groups' => 'de.comp.lang.php', 'maxArticles' => 2, 'includeBodies' => false])['text'];
        $this->assertStringContainsString('showing 1-2 (newest first)', $page1);
        $this->assertStringContainsString('1 more articles available: call get_new_articles again with offset=2', $page1);
        $this->assertStringNotContainsString('Pipe operator', $page1);
        $page2 = $this->tool('get_new_articles', ['since' => '2023-12-31', 'groups' => 'de.comp.lang.php', 'maxArticles' => 2, 'offset' => 2, 'includeBodies' => false])['text'];
        $this->assertStringContainsString('showing 3-3', $page2);
        $this->assertStringContainsString("#{$this->id('<a@x>')} Alice", $page2);

        $this->assertStringStartsWith('No articles since', $this->tool('get_new_articles', ['since' => '1d'])['text']);
        $err = $this->tool('get_new_articles', ['groups' => ['alt.nope']]);
        $this->assertTrue($err['isError']);
        $this->assertStringContainsString('Not a subscribed newsgroup: alt.nope. Subscribed groups: de.comp.lang.php, de.test', $err['text']);
        $this->assertTrue($this->tool('get_new_articles', ['since' => 'whenever'])['isError']);
    }

    public function testThreadArticleAndSearch(): void
    {
        $thread = $this->tool('get_thread', ['articleId' => $this->id('<c@x>')])['text'];
        $this->assertStringStartsWith('3 articles in this thread in de.comp.lang.php', $thread);
        $this->assertLessThan(strpos($thread, 'Finally!'), strpos($thread, 'Pipe operator'));
        $this->assertStringContainsString('| unread', $thread);

        $article = $this->tool('get_article', ['articleId' => $this->id('<b@x>')])['text'];
        $this->assertStringContainsString('From: Me <me@example.com> (you)', $article);
        $this->assertStringContainsString("In reply to: #{$this->id('<a@x>')} by Alice", $article);
        $this->assertStringContainsString('Newsgroups: de.comp.lang.php', $article);
        $this->assertStringNotContainsString('> Pipe', $article);
        $full = $this->tool('get_article', ['articleId' => $this->id('<b@x>'), 'full' => true])['text'];
        $this->assertStringContainsString('> Pipe operator and more.', $full);
        $this->assertSame(0, (int)$this->k->app->db()->value('SELECT is_read FROM article_groups WHERE article_id = ?', [$this->id('<b@x>')]));
        $this->assertTrue($this->tool('get_article', ['articleId' => 99999])['isError']);

        $search = $this->tool('search_articles', ['query' => 'upgrading'])['text'];
        $this->assertStringContainsString("#{$this->id('<c@x>')} 2024-01-02 10:00 UTC | ", $search);
        $this->assertStringContainsString('Agreed, upgrading next week.', $search);
        $this->assertStringStartsWith('No articles found', $this->tool('search_articles', ['query' => 'upgrading', 'bodies' => false])['text']);
        $this->assertTrue($this->tool('search_articles', ['query' => 'x'])['isError']);
    }

    public function testParseSince(): void
    {
        $now = 1_700_000_000;
        $this->assertSame($now - 86400, NewsTools::parseSince('24h', $now));
        $this->assertSame($now - 3 * 86400, NewsTools::parseSince('3 days', $now));
        $this->assertSame($now - 2 * 604800, NewsTools::parseSince('2w', $now));
        $this->assertSame(gmmktime(0, 0, 0, 1, 31, 2026), NewsTools::parseSince('2026-01-31', $now));
        $this->assertSame(gmmktime(18, 0, 0, 1, 31, 2026), NewsTools::parseSince('2026-01-31T18:00', $now));
        $this->assertSame(1_600_000_000, NewsTools::parseSince('1600000000', $now));
        $this->expectException(ToolError::class);
        NewsTools::parseSince('soonish', $now);
    }
}
