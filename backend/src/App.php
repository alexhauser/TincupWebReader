<?php
declare(strict_types=1);

namespace Tincup;

use Tincup\Crypto\SecretBox;
use Tincup\Db\Db;
use Tincup\Db\Migrator;

/** Service container / configuration holder. */
final class App
{
    /** Release version (semantic versioning). Bumped by `php deploy/deploy.php release`, which also
     * updates frontend/package.json and tags the commit. */
    public const VERSION = '0.3.2';
    public const USER_AGENT = 'Tincup Web Reader/' . self::VERSION;

    private ?Db $db = null;

    /** Git commit of the deployed code ("84cb999", "-dirty" if built with uncommitted changes), written to
     * build.json by deploy.php. Null when running from a checkout. */
    public static function build(): ?string
    {
        static $build = false;
        if ($build === false) {
            $data = is_file($f = dirname(__DIR__) . '/build.json') ? json_decode((string)file_get_contents($f), true) : null;
            $build = is_array($data) && is_string($data['commit'] ?? null) && $data['commit'] !== ''
                ? $data['commit'] . (!empty($data['dirty']) ? '-dirty' : '')
                : null;
        }
        return $build;
    }
    private ?SecretBox $box = null;

    public function __construct(public readonly array $config)
    {
    }

    public static function fromConfigFile(?string $path = null): self
    {
        $path ??= dirname(__DIR__) . '/config/config.php';
        if (!is_file($path)) {
            throw new \RuntimeException("Configuration file not found: $path (copy config.example.php to config.php)");
        }
        $config = require $path;
        return new self(array_replace(self::defaults(), $config));
    }

    public static function defaults(): array
    {
        return [
            'app_key' => '',
            'base_url' => '',
            'secure_cookies' => true,
            'message_id_domain' => null,
            'retention_days' => 180,
            'body_retention_days' => 60,
            'body_prefetch_max_bytes' => 1000000,
            'web_sync_budget' => 20,
            'setup_token' => '',
            'cron_token' => '',
            'cron_budget' => 45,
            'max_upload_bytes' => 4 * 1024 * 1024,
            'mcp_fetch_budget' => 15,
        ];
    }

    public function db(): Db
    {
        if ($this->db === null) {
            $c = $this->config['db'];
            $this->db = new Db($c['dsn'], $c['user'] ?? null, $c['password'] ?? null);
        }
        return $this->db;
    }

    public function box(): SecretBox
    {
        return $this->box ??= new SecretBox($this->config['app_key']);
    }

    public function migrator(): Migrator
    {
        return new Migrator($this->db(), dirname(__DIR__) . '/migrations');
    }

    public function config(string $key, mixed $default = null): mixed
    {
        return $this->config[$key] ?? $default;
    }
}
