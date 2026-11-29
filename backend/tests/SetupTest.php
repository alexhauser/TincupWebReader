<?php
declare(strict_types=1);

namespace Tincup\Tests;

use PHPUnit\Framework\TestCase;
use Tincup\Api\Kernel;
use Tincup\App;
use Tincup\Crypto\SecretBox;
use Tincup\Http\Request;
use Tincup\Http\Response;

/** Installation over HTTP (FTP-only hosting): migrations, first admin, recovery, URL cron. */
final class SetupTest extends TestCase
{
    private const SETUP = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const CRON = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private function kernel(array $config = []): Kernel
    {
        return new Kernel(new App(array_replace(App::defaults(), [
            'db' => ['dsn' => 'sqlite::memory:'],
            'app_key' => SecretBox::generateKey(),
            'secure_cookies' => false,
            'setup_token' => self::SETUP,
            'cron_token' => self::CRON,
        ], $config)));
    }

    private function call(Kernel $k, string $method, string $path, array $body = [], array $query = [], array $headers = []): array
    {
        $req = new Request($method, $path, $query, $headers + ['host' => 'localhost'], [], $body ? json_encode($body) : '', [], [], '127.0.0.1');
        $res = $k->handle($req);
        return [$res->status, json_decode($res->body, true)];
    }

    public function testFreshInstallation(): void
    {
        $k = $this->kernel();
        // Before any migration: the session endpoint and the status endpoint still work
        [$status, $s] = $this->call($k, 'GET', '/api/setup');
        $this->assertSame(200, $status);
        $this->assertTrue($s['needsSetup']);
        $this->assertTrue($s['setupEnabled']);
        [$status, $s] = $this->call($k, 'GET', '/api/session');
        $this->assertSame(200, $status);
        $this->assertTrue($s['setupRequired']);

        // Wrong / missing token
        $this->assertSame(403, $this->call($k, 'POST', '/api/setup/migrate', [], [], ['x-setup-token' => 'nope'])[0]);
        $this->assertSame(403, $this->call($k, 'POST', '/api/setup/migrate')[0]);
        $this->assertSame(403, $this->call($k, 'POST', '/api/setup/migrate', [], [], ['x-setup-token' => self::CRON])[0]);

        [$status, $m] = $this->call($k, 'POST', '/api/setup/migrate', [], [], ['x-setup-token' => self::SETUP]);
        $this->assertSame(200, $status);
        $this->assertContains('001_init.sql', $m['applied']);
        $this->assertTrue($m['appKeyOk']);
        $this->assertSame([], $this->call($k, 'POST', '/api/setup/migrate', [], [], ['x-setup-token' => self::SETUP])[1]['applied']);

        // Opcache reset after a deployment (opcache is usually off on the CLI: reset = false)
        $this->assertSame(403, $this->call($k, 'POST', '/api/setup/opcache-reset', [], [], ['x-setup-token' => self::CRON])[0]);
        [$status, $o] = $this->call($k, 'POST', '/api/setup/opcache-reset', [], [], ['x-setup-token' => self::SETUP]);
        $this->assertSame(200, $status);
        $this->assertIsBool($o['reset']);

        // First admin via the setup form (token in the body)
        $admin = ['token' => self::SETUP, 'email' => 'Me@Example.com', 'displayName' => 'Me', 'password' => 'correct horse battery'];
        $this->assertSame(403, $this->call($k, 'POST', '/api/setup/admin', ['token' => 'x'] + $admin)[0]);
        [$status] = $this->call($k, 'POST', '/api/setup/admin', $admin);
        $this->assertSame(200, $status);
        $this->assertSame(1, (int)$k->app->db()->value('SELECT is_admin FROM users WHERE email = ?', ['me@example.com']));
        // Only once
        $this->assertSame(409, $this->call($k, 'POST', '/api/setup/admin', ['email' => 'other@example.com'] + $admin)[0]);
        $this->assertFalse($this->call($k, 'GET', '/api/setup')[1]['needsSetup']);
        $this->assertFalse($this->call($k, 'GET', '/api/session')[1]['setupRequired']);

        // Password recovery
        [$status] = $this->call($k, 'POST', '/api/setup/reset-password',
            ['email' => 'me@example.com', 'password' => 'another long password', 'disableTotp' => true], [], ['x-setup-token' => self::SETUP]);
        $this->assertSame(200, $status);
        [$status] = $this->call($k, 'POST', '/api/auth/login', ['email' => 'me@example.com', 'password' => 'another long password']);
        $this->assertSame(200, $status);
        $this->assertSame(404, $this->call($k, 'POST', '/api/setup/reset-password',
            ['email' => 'nobody@example.com', 'password' => 'another long password'], [], ['x-setup-token' => self::SETUP])[0]);
    }

    public function testCron(): void
    {
        $k = $this->kernel();
        $k->app->migrator()->migrate();
        $this->assertSame(403, $this->call($k, 'GET', '/api/cron', [], ['token' => self::SETUP])[0]);
        [$status, $r] = $this->call($k, 'GET', '/api/cron', [], ['token' => self::CRON]);
        $this->assertSame(200, $status);
        $this->assertFalse($r['locked']);
        $this->assertSame([], $r['servers']);
        $this->assertIsArray($r['purged']);
        // Second run the same day does not purge again
        $this->assertNull($this->call($k, 'POST', '/api/cron', [], [], ['x-cron-token' => self::CRON])[1]['purged']);
    }

    public function testDisabledWithoutTokens(): void
    {
        $k = $this->kernel(['setup_token' => '', 'cron_token' => 'short']);
        $this->assertSame(404, $this->call($k, 'POST', '/api/setup/migrate', ['token' => ''])[0]);
        $this->assertSame(404, $this->call($k, 'GET', '/api/cron', [], ['token' => 'short'])[0]);
        $this->assertFalse($this->call($k, 'GET', '/api/setup')[1]['setupEnabled']);
    }
}
