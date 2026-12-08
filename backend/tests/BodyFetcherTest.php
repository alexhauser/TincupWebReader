<?php
declare(strict_types=1);

namespace Tincup\Tests;

use PHPUnit\Framework\TestCase;
use Tincup\Api\Kernel;
use Tincup\App;
use Tincup\Crypto\SecretBox;
use Tincup\Sync\BodyFetcher;

final class BodyFetcherTest extends TestCase
{
    /** @var resource|null */
    private $proc = null;
    private string $portFile;
    private Kernel $k;

    protected function setUp(): void
    {
        $app = new App(array_replace(App::defaults(), [
            'db' => ['dsn' => 'sqlite::memory:'],
            'app_key' => SecretBox::generateKey(),
        ]));
        $app->migrator()->migrate();
        $this->k = new Kernel($app);
        $this->k->auth->createUser('admin@example.com', 'Admin', 'correct horse battery', true);

        $this->portFile = tempnam(sys_get_temp_dir(), 'nntp');
        @unlink($this->portFile);
        $this->proc = proc_open([PHP_BINARY, __DIR__ . '/fake_nntp_server.php', $this->portFile], [], $pipes);
        $deadline = microtime(true) + 5;
        while (!is_file($this->portFile) || filesize($this->portFile) === 0) {
            if (microtime(true) > $deadline) {
                $this->fail('fake server did not start');
            }
            usleep(20000);
        }
    }

    protected function tearDown(): void
    {
        if ($this->proc) {
            proc_terminate($this->proc);
            proc_close($this->proc);
        }
        @unlink($this->portFile);
    }

    public function testDownloadsMissingBodies(): void
    {
        $db = $this->k->app->db();
        $userId = (int)$db->value('SELECT id FROM users');
        $server = $this->k->servers->create($userId, [
            'host' => '127.0.0.1', 'port' => (int)file_get_contents($this->portFile),
            'username' => 'alice', 'password' => 's3cret',
        ]);
        $sid = (int)$server['id'];
        $db->insert('newsgroups', ['server_id' => $sid, 'name' => 'alt.test', 'subscribed' => 1]);
        $gid = (int)$db->value('SELECT id FROM newsgroups');
        $ov = static fn($n, $id, $date, $bytes) => [
            'number' => $n, 'subject' => 'S', 'from' => 'A <a@x>', 'date' => $date,
            'message_id' => $id, 'references' => '', 'bytes' => $bytes, 'lines' => 3, 'xref' => '',
        ];
        $this->k->sync->storeOverview($sid, $gid, [
            $ov(1, '<old@x>', 'Mon, 1 Jan 2018 10:00:00 +0000', 100),
            $ov(2, '<1@x>', 'Mon, 1 Jan 2024 10:00:00 +0000', 100),
            $ov(3, '<2@x>', 'Mon, 1 Jan 2024 11:00:00 +0000', 120),
            $ov(4, '<big@x>', 'Mon, 1 Jan 2024 12:00:00 +0000', 5000000),
        ]);
        $id = static fn(string $msgId) => (int)$db->value('SELECT id FROM articles WHERE message_id = ?', [$msgId]);
        $minDate = gmmktime(0, 0, 0, 1, 1, 2023);
        $fetcher = new BodyFetcher($db, $this->k->servers, 1000000);

        $this->assertSame(2, $fetcher->remaining($sid, null, $minDate));
        $this->assertSame(0, $fetcher->remaining($sid, [], $minDate));

        $r = $fetcher->fetchServer($this->k->servers->get($userId, $sid), microtime(true) + 20, null, $minDate);
        $this->assertSame(['done' => true, 'fetched' => 1, 'gone' => 1, 'remaining' => 0, 'error' => null], $r);
        $this->assertStringContainsString('Line one', (string)$db->value('SELECT search_text FROM article_bodies WHERE article_id = ?', [$id('<1@x>')]));
        $this->assertSame(1, (int)$db->value('SELECT body_gone FROM articles WHERE id = ?', [$id('<2@x>')]));
        $this->assertSame(0, (int)$db->value('SELECT COUNT(*) FROM article_bodies WHERE article_id IN (?, ?)', [$id('<big@x>'), $id('<old@x>')]));
        // Without the date limit the old article is still pending; the oversized one never is.
        $this->assertSame(1, $fetcher->remaining($sid));
        $this->assertSame(2, (new BodyFetcher($db, $this->k->servers, 0))->remaining($sid));

        // Nothing pending: must not connect (the fake server only accepts one connection).
        $r = $fetcher->fetchServer($this->k->servers->get($userId, $sid), microtime(true) + 20, null, $minDate);
        $this->assertSame(['done' => true, 'fetched' => 0, 'gone' => 0, 'remaining' => 0, 'error' => null], $r);
        $this->assertSame(0, (int)$db->value('SELECT COUNT(*) FROM sync_locks'));

        // Storing a body (e.g. after a manual refetch) clears the gone marker.
        $fetcher->storeBody($id('<2@x>'), "Subject: S\r\n\r\nback\r\n");
        $this->assertSame(0, (int)$db->value('SELECT body_gone FROM articles WHERE id = ?', [$id('<2@x>')]));
    }

    public function testFetchesSpecificArticles(): void
    {
        $db = $this->k->app->db();
        $userId = (int)$db->value('SELECT id FROM users');
        $server = $this->k->servers->create($userId, [
            'host' => '127.0.0.1', 'port' => (int)file_get_contents($this->portFile),
            'username' => 'alice', 'password' => 's3cret',
        ]);
        $sid = (int)$server['id'];
        $db->insert('newsgroups', ['server_id' => $sid, 'name' => 'alt.test', 'subscribed' => 1]);
        $gid = (int)$db->value('SELECT id FROM newsgroups');
        $ov = static fn($n, $id, $bytes) => [
            'number' => $n, 'subject' => 'S', 'from' => 'A <a@x>', 'date' => 'Mon, 1 Jan 2024 10:00:00 +0000',
            'message_id' => $id, 'references' => '', 'bytes' => $bytes, 'lines' => 3, 'xref' => '',
        ];
        $this->k->sync->storeOverview($sid, $gid, [$ov(1, '<1@x>', 100), $ov(2, '<2@x>', 100), $ov(3, '<big@x>', 5000000)]);
        $rows = $db->all('SELECT id, message_id, bytes FROM articles ORDER BY id');
        $fetcher = new BodyFetcher($db, $this->k->servers, 1000000);

        // Deadline already reached: no connection at all
        $this->assertSame(['fetched' => 0, 'gone' => 0, 'error' => null], $fetcher->fetchArticles($this->k->servers->get($userId, $sid), $rows, microtime(true)));

        $r = $fetcher->fetchArticles($this->k->servers->get($userId, $sid), $rows, microtime(true) + 20);
        $this->assertSame(['fetched' => 1, 'gone' => 1, 'error' => null], $r);
        $this->assertStringContainsString('Line one', (string)$db->value('SELECT search_text FROM article_bodies WHERE article_id = ?', [$rows[0]['id']]));
        $this->assertSame(1, (int)$db->value('SELECT body_gone FROM articles WHERE id = ?', [$rows[1]['id']]));
        $this->assertSame(0, (int)$db->value('SELECT COUNT(*) FROM article_bodies WHERE article_id = ?', [$rows[2]['id']]));
    }
}
