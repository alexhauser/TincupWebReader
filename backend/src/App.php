<?php
declare(strict_types=1);

namespace Tincup;

use Tincup\Crypto\SecretBox;
use Tincup\Db\Db;
use Tincup\Db\Migrator;

/** Service container / configuration holder. */
final class App
{
    public const VERSION = '0.1.0';
    public const USER_AGENT = 'Tincup Web Reader/' . self::VERSION;

    private ?Db $db = null;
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
            'web_sync_budget' => 20,
            'setup_token' => '',
            'cron_token' => '',
            'cron_budget' => 45,
            'max_upload_bytes' => 4 * 1024 * 1024,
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
