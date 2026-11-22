<?php
declare(strict_types=1);

namespace Tincup\Tests;

use PHPUnit\Framework\TestCase;
use Tincup\Nntp\NntpClient;
use Tincup\Nntp\NntpException;
use Tincup\Nntp\ServerConfig;

final class NntpClientTest extends TestCase
{
    /** @var resource|null */
    private $proc = null;
    private string $portFile;

    protected function setUp(): void
    {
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
        @unlink($this->portFile . '.posted');
    }

    private function client(?string $user = 'alice', ?string $pass = 's3cret'): NntpClient
    {
        $port = (int)file_get_contents($this->portFile);
        return new NntpClient(new ServerConfig('127.0.0.1', $port, ServerConfig::SECURITY_NONE, false, $user, $pass, 5));
    }

    public function testFullSession(): void
    {
        $c = $this->client();
        $c->connect();
        $this->assertTrue($c->isPostingAllowed());
        $this->assertArrayHasKey('OVER', $c->capabilities());

        $groups = iterator_to_array($c->listActive());
        $this->assertSame(['name' => 'de.test', 'high' => 5, 'low' => 1, 'status' => 'm'], $groups[1]);

        $g = $c->group('alt.test');
        $this->assertSame(['count' => 11, 'low' => 10, 'high' => 20, 'name' => 'alt.test'], $g);

        $this->assertSame([':bytes', ':lines'], array_slice($c->overviewFormat(), 5, 2));
        $over = $c->over(10, 20);
        $this->assertCount(2, $over);
        $this->assertSame('<2@x>', $over[1]['message_id']);
        $this->assertSame('<1@x>', $over[1]['references']);
        $this->assertSame(120, $over[1]['bytes']);
        $this->assertSame('s alt.test:11', $over[1]['xref']);

        $raw = $c->article('<1@x>');
        $this->assertStringEndsWith("Line one\r\n.dot line\r\n", $raw);
        $this->assertNull($c->article('<missing@x>'));

        $c->post("From: me@x\r\nNewsgroups: alt.test\r\nSubject: t\r\n\r\n.starts with dot\r\nnormal\r\n");
        $c->disconnect();
        usleep(100000);
        $this->assertSame("From: me@x\r\nNewsgroups: alt.test\r\nSubject: t\r\n\r\n..starts with dot\r\nnormal\r\n",
            file_get_contents($this->portFile . '.posted'));
    }

    public function testAuthFailure(): void
    {
        $this->expectException(NntpException::class);
        $this->expectExceptionMessage('Authentication failed');
        $this->client('alice', 'wrong')->connect();
    }

    public function testGroupNotFound(): void
    {
        $c = $this->client();
        $this->expectException(NntpException::class);
        $c->group('no.such.group');
    }
}
