<?php
declare(strict_types=1);

namespace Tincup\Nntp;

final class ServerConfig
{
    public const SECURITY_NONE = 'none';
    public const SECURITY_TLS = 'tls';          // implicit TLS (usually port 563)
    public const SECURITY_STARTTLS = 'starttls';

    public function __construct(
        public readonly string $host,
        public readonly int $port = 119,
        public readonly string $security = self::SECURITY_NONE,
        public readonly bool $trustAllCerts = false,
        public readonly ?string $username = null,
        public readonly ?string $password = null,
        public readonly int $timeout = 20,
    ) {
    }
}
