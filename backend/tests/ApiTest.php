<?php
declare(strict_types=1);

namespace Tincup\Tests;

use PHPUnit\Framework\TestCase;
use Tincup\Api\Kernel;
use Tincup\App;
use Tincup\Auth\Totp;
use Tincup\Crypto\SecretBox;
use Tincup\Http\Request;
use Tincup\Http\Response;
use Tincup\Service\ThreadSorter;

final class ApiTest extends TestCase
{
    private Kernel $k;
    private array $cookies = [];
    private ?string $csrf = null;

    protected function setUp(): void
    {
        $app = new App(array_replace(App::defaults(), [
            'db' => ['dsn' => 'sqlite::memory:'],
            'app_key' => SecretBox::generateKey(),
            'secure_cookies' => false,
            'base_url' => 'http://localhost',
        ]));
        $app->migrator()->migrate();
        $this->k = new Kernel($app);
        $this->k->auth->createUser('admin@example.com', 'Admin', 'correct horse battery', true);
    }

    private function call(string $method, string $path, array $body = [], array $query = [], array $headers = []): Response
    {
        if ($this->csrf && $method !== 'GET') {
            $headers['x-csrf-token'] ??= $this->csrf;
        }
        $req = new Request($method, $path, $query, $headers + ['host' => 'localhost'], $this->cookies,
            $body ? json_encode($body) : '', [], [], '127.0.0.1');
        $res = $this->k->handle($req);
        foreach ($res->cookies as $c) {
            [$pair] = explode(';', $c);
            [$n, $v] = explode('=', $pair, 2);
            if ($v === '') {
                unset($this->cookies[$n]);
            } else {
                $this->cookies[$n] = rawurldecode($v);
            }
        }
        return $res;
    }

    private function json(Response $r): array
    {
        return json_decode($r->body, true);
    }

    private function login(string $email = 'admin@example.com', string $pw = 'correct horse battery'): array
    {
        $r = $this->call('POST', '/api/auth/login', ['email' => $email, 'password' => $pw, 'remember' => true]);
        $this->assertSame(200, $r->status, $r->body);
        $s = $this->json($this->call('GET', '/api/session'));
        $this->csrf = $s['csrfToken'] ?? null;
        return $this->json($r);
    }

    public function testUnauthenticated(): void
    {
        $this->assertSame(401, $this->call('GET', '/api/servers')->status);
        $s = $this->json($this->call('GET', '/api/session'));
        $this->assertFalse($s['authenticated']);
    }

    public function testLoginAndCsrf(): void
    {
        $r = $this->call('POST', '/api/auth/login', ['email' => 'admin@example.com', 'password' => 'wrong password!']);
        $this->assertSame(401, $r->status);
        $this->login();
        $this->assertSame(200, $this->call('GET', '/api/servers')->status);
        // Missing CSRF header
        $r = $this->call('POST', '/api/servers', ['host' => 'news.example.com'], [], ['x-csrf-token' => 'nope']);
        $this->assertSame(403, $r->status);
        // Cross origin
        $r = $this->call('POST', '/api/servers', ['host' => 'news.example.com'], [], ['origin' => 'https://evil.example']);
        $this->assertSame(403, $r->status);
        $r = $this->call('POST', '/api/servers', ['host' => 'news.example.com', 'password' => 'secret', 'username' => 'u']);
        $this->assertSame(200, $r->status, $r->body);
        $server = $this->json($r);
        $this->assertTrue($server['hasPassword']);
        $this->assertArrayNotHasKey('password', $server);
        // Password is stored encrypted
        $enc = $this->k->app->db()->value('SELECT password_enc FROM servers WHERE id = ?', [$server['id']]);
        $this->assertStringStartsWith('v1:', $enc);
        $this->assertSame('secret', $this->k->app->box()->decrypt($enc));

        $this->call('POST', '/api/auth/logout');
        $this->assertSame(401, $this->call('GET', '/api/servers')->status);
    }

    public function testThrottling(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->call('POST', '/api/auth/login', ['email' => 'admin@example.com', 'password' => 'wrong password!']);
        }
        $r = $this->call('POST', '/api/auth/login', ['email' => 'admin@example.com', 'password' => 'correct horse battery']);
        $this->assertSame(429, $r->status);
    }

    public function testTotpFlow(): void
    {
        $this->login();
        $begin = $this->json($this->call('POST', '/api/me/totp/begin'));
        $secret = $begin['secret'];
        $code = Totp::code($secret, intdiv(time(), 30));
        $r = $this->call('POST', '/api/me/totp/enable', ['secret' => $secret, 'code' => $code]);
        $this->assertSame(200, $r->status, $r->body);
        $recovery = $this->json($r)['recoveryCodes'];
        $this->assertCount(8, $recovery);

        $this->call('POST', '/api/auth/logout');
        $this->cookies = [];
        $this->csrf = null;
        $res = $this->login();
        $this->assertTrue($res['mfaRequired']);
        $this->assertSame(401, $this->call('GET', '/api/servers')->status);
        // Same code cannot be replayed
        $this->assertSame(401, $this->call('POST', '/api/auth/mfa', ['code' => $code])->status);
        // Recovery code works once
        $this->assertSame(200, $this->call('POST', '/api/auth/mfa', ['code' => strtoupper($recovery[0])])->status);
        $this->assertSame(200, $this->call('GET', '/api/servers')->status);
    }

    public function testInviteFlow(): void
    {
        $this->login();
        $inv = $this->json($this->call('POST', '/api/admin/invites', ['email' => 'friend@example.com']));
        $this->call('POST', '/api/auth/logout');
        $this->cookies = [];
        $this->csrf = null;
        $token = substr($inv['url'], strrpos($inv['url'], '/') + 1);
        $info = $this->json($this->call('GET', '/api/invites/' . $token));
        $this->assertTrue($info['valid']);
        $this->assertSame('friend@example.com', $info['email']);
        $r = $this->call('POST', '/api/invites/' . $token . '/accept', ['displayName' => 'Friend', 'password' => 'another long password']);
        $this->assertSame(200, $r->status, $r->body);
        $s = $this->json($this->call('GET', '/api/session'));
        $this->assertTrue($s['authenticated']);
        $this->assertSame('friend@example.com', $s['user']['email']);
        $this->assertFalse($s['user']['isAdmin']);
        // invite used up
        $this->assertFalse($this->json($this->call('GET', '/api/invites/' . $token))['valid']);
        // non-admin cannot access admin endpoints
        $this->csrf = $s['csrfToken'];
        $this->assertSame(403, $this->call('GET', '/api/admin/users')->status);
    }

    public function testThreadsAndReadState(): void
    {
        $this->login();
        $server = $this->json($this->call('POST', '/api/servers', ['host' => 'news.example.com']));
        $db = $this->k->app->db();
        $db->insert('newsgroups', ['server_id' => $server['id'], 'name' => 'test.group', 'subscribed' => 1]);
        $gid = (int)$db->value('SELECT id FROM newsgroups');
        $db->insert('newsgroups', ['server_id' => $server['id'], 'name' => 'test.other', 'subscribed' => 1]);
        $gid2 = (int)$db->value("SELECT id FROM newsgroups WHERE name = 'test.other'");

        $ov = static fn($n, $id, $subj, $refs, $date) => [
            'number' => $n, 'subject' => $subj, 'from' => 'User <u@x.y>', 'date' => $date,
            'message_id' => $id, 'references' => $refs, 'bytes' => 100, 'lines' => 3, 'xref' => '',
        ];
        $new = $this->k->sync->storeOverview($server['id'], $gid, [
            $ov(1, '<a@x>', 'Thread A', '', 'Mon, 1 Jan 2024 10:00:00 +0000'),
            $ov(2, '<b@x>', 'Re: Thread A', '<a@x>', 'Mon, 1 Jan 2024 11:00:00 +0000'),
            $ov(3, '<c@x>', '=?UTF-8?Q?Thread_=C3=84?=', '', 'Tue, 2 Jan 2024 10:00:00 +0000'),
            $ov(4, '<d@x>', 'Re: Thread A', '<a@x> <b@x>', 'Wed, 3 Jan 2024 10:00:00 +0000'),
            $ov(5, '<e@x>', 'Re: orphan', '<gone@x> <alsogone@x>', 'Thu, 4 Jan 2024 10:00:00 +0000'),
            $ov(6, '<f@x>', 'Re: Thread A', '<a@x>', 'Thu, 4 Jan 2024 11:00:00 +0000'),
        ]);
        $this->assertSame(6, $new);
        // Re-inserting is idempotent
        $this->assertSame(0, $this->k->sync->storeOverview($server['id'], $gid, [$ov(1, '<a@x>', 'Thread A', '', 'Mon, 1 Jan 2024 10:00:00 +0000')]));

        $threads = $this->json($this->call('GET', "/api/groups/$gid/threads", [], ['sort' => 'date']));
        $this->assertSame(3, $threads['total']);
        $this->assertSame(['<gone@x>', '<c@x>', '<a@x>'], array_column($threads['threads'], 'root'));
        $this->assertSame('Thread Ä', $threads['threads'][1]['subject']);
        $this->assertFalse($threads['threads'][0]['rootPresent']);
        $a = $threads['threads'][2];
        $this->assertSame(4, $a['total']);
        $this->assertSame(4, $a['unread']);

        $activity = $this->json($this->call('GET', "/api/groups/$gid/threads", [], ['sort' => 'activity']));
        $this->assertSame('<a@x>', $activity['threads'][0]['root']);

        $thread = $this->json($this->call('GET', "/api/groups/$gid/thread", [], ['root' => '<a@x>']));
        $this->assertSame(['<a@x>', '<b@x>', '<d@x>', '<f@x>'], array_column($thread, 'messageId'));
        $this->assertSame([0, 1, 2, 1], array_column($thread, 'depth'));

        // Cross-post <b@x> to the other group, mark read there -> read here as well
        $this->k->sync->storeOverview($server['id'], $gid2, [$ov(1, '<b@x>', 'Re: Thread A', '<a@x>', 'Mon, 1 Jan 2024 11:00:00 +0000')]);
        $bId = $thread[1]['id'];
        $this->assertSame(200, $this->call('POST', '/api/articles/read', ['ids' => [$bId], 'read' => true])->status);
        $this->assertSame(1, (int)$db->value('SELECT is_read FROM article_groups WHERE article_id = ? AND newsgroup_id = ?', [$bId, $gid2]));

        $this->call('POST', "/api/groups/$gid/thread-read", ['root' => '<a@x>', 'read' => true]);
        $groups = $this->json($this->call('GET', '/api/groups'));
        $this->assertSame(2, $groups[0]['unread'] + $groups[1]['unread'] - 0 - 0); // c, e unread in test.group; test.other all read
        $unreadOnly = $this->json($this->call('GET', "/api/groups/$gid/threads", [], ['unreadOnly' => '1']));
        $this->assertSame(2, $unreadOnly['total']);

        $next = $this->json($this->call('GET', "/api/groups/$gid/next-unread"));
        $this->assertNotNull($next['next']);

        $this->call('POST', "/api/groups/$gid/read", ['read' => true]);
        $this->assertSame(0, (int)$db->value('SELECT COUNT(*) FROM article_groups WHERE is_read = 0'));

        // Search
        $res = $this->json($this->call('GET', '/api/search', [], ['q' => 'Thread Ä']));
        $this->assertCount(1, $res);

        // Change log
        $changes = $this->json($this->call('GET', '/api/sync/changes', [], ['since' => '0']));
        $this->assertNotEmpty($changes['changes']);
        $this->assertTrue($changes['complete']);
        $this->assertContains('read', array_column($changes['changes'], 'entity'));

        // Unsubscribe removes cached articles
        $this->call('PUT', "/api/servers/{$server['id']}/subscriptions", ['changes' => ['test.group' => false, 'test.other' => false]]);
        $this->assertSame(0, (int)$db->value('SELECT COUNT(*) FROM articles'));
    }

    public function testBodyDownloadSettingAndEndpoint(): void
    {
        $this->login();
        $server = $this->json($this->call('POST', '/api/servers', ['host' => 'news.example.com']));
        $this->assertFalse($server['downloadBodies']);
        $server = $this->json($this->call('PUT', "/api/servers/{$server['id']}", ['host' => 'news.example.com', 'downloadBodies' => true]));
        $this->assertTrue($server['downloadBodies']);
        // Omitting the field keeps the stored value
        $server = $this->json($this->call('PUT', "/api/servers/{$server['id']}", ['host' => 'news.example.com']));
        $this->assertTrue($server['downloadBodies']);

        // No subscribed groups -> nothing to do, no connection attempt
        $res = $this->json($this->call('POST', '/api/bodies', ['serverId' => $server['id']]));
        $this->assertTrue($res['done']);
        $this->assertSame(['serverId' => $server['id'], 'done' => true, 'fetched' => 0, 'gone' => 0, 'remaining' => 0, 'error' => null], $res['servers'][0]);
    }

    public function testBearerTokenAndReadByMessageId(): void
    {
        $this->login();
        $server = $this->json($this->call('POST', '/api/servers', ['host' => 'news.example.com']));
        $db = $this->k->app->db();
        $db->insert('newsgroups', ['server_id' => $server['id'], 'name' => 'test.group', 'subscribed' => 1]);
        $gid = (int)$db->value('SELECT id FROM newsgroups');
        $this->k->sync->storeOverview($server['id'], $gid, [[
            'number' => 1, 'subject' => 'x', 'from' => 'a@b.c', 'date' => '', 'message_id' => '<m1@x>',
            'references' => '', 'bytes' => 0, 'lines' => 0, 'xref' => '',
        ]]);
        $token = $this->json($this->call('POST', '/api/me/tokens', ['name' => 'Android']))['token'];

        // New client without cookies / CSRF, using the bearer token
        $this->cookies = [];
        $this->csrf = null;
        $auth = ['authorization' => 'Bearer ' . $token];
        $r = $this->call('POST', "/api/servers/{$server['id']}/read-by-message-id", ['messageIds' => ['<m1@x>', '<unknown@x>'], 'read' => true], [], $auth);
        $this->assertSame(200, $r->status, $r->body);
        $this->assertSame(['changed' => 1, 'found' => 1], $this->json($r));
        $state = $this->json($this->call('GET', '/api/sync/state', [], ['read' => '1'], $auth));
        $this->assertSame(['<m1@x>'], $state['read'][$server['id']]);
        $this->assertSame(401, $this->call('GET', '/api/servers', [], [], ['authorization' => 'Bearer tcp_wrong'])->status);
    }

    public function testOtherUsersDataIsInaccessible(): void
    {
        $this->login();
        $server = $this->json($this->call('POST', '/api/servers', ['host' => 'news.example.com']));
        $this->k->auth->createUser('other@example.com', 'Other', 'other long password');
        $this->cookies = [];
        $this->login('other@example.com', 'other long password');
        $this->assertSame(404, $this->call('PUT', '/api/servers/' . $server['id'], ['host' => 'evil.example.com'])->status);
        $this->assertSame(404, $this->call('GET', '/api/servers/' . $server['id'] . '/groups')->status);
        $this->assertSame([], $this->json($this->call('GET', '/api/servers')));
    }

    public function testThreadSorterLoopsAndOrphans(): void
    {
        $rows = [
            ['message_id' => '<1>', 'refs' => null],
            ['message_id' => '<3>', 'refs' => '<1> <2>'],   // parent <2> missing -> attaches to <1>
            ['message_id' => '<4>', 'refs' => '<1> <3>'],
            ['message_id' => '<5>', 'refs' => '<x>'],       // unrelated orphan
        ];
        $sorted = ThreadSorter::sort($rows);
        $this->assertSame(['<1>', '<3>', '<4>', '<5>'], array_column($sorted, 'message_id'));
        $this->assertSame([0, 1, 2, 0], array_column($sorted, 'depth'));
    }
}
