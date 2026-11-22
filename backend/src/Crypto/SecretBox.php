<?php
declare(strict_types=1);

namespace Tincup\Crypto;

/** Authenticated symmetric encryption (AES-256-GCM via OpenSSL) for secrets stored in the DB. */
final class SecretBox
{
    private const CIPHER = 'aes-256-gcm';
    private string $key;

    public function __construct(string $base64Key)
    {
        $key = base64_decode($base64Key, true);
        if ($key === false || strlen($key) !== 32) {
            throw new \RuntimeException('Invalid app_key: expected 32 bytes, base64 encoded. Run bin/generate-key.php.');
        }
        $this->key = $key;
    }

    public function encrypt(string $plaintext): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($plaintext, self::CIPHER, $this->key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        if ($ct === false) {
            throw new \RuntimeException('Encryption failed');
        }
        return 'v1:' . base64_encode($iv . $tag . $ct);
    }

    public function decrypt(string $payload): string
    {
        if (!str_starts_with($payload, 'v1:')) {
            throw new \RuntimeException('Unknown ciphertext format');
        }
        $raw = base64_decode(substr($payload, 3), true);
        if ($raw === false || strlen($raw) < 28) {
            throw new \RuntimeException('Corrupt ciphertext');
        }
        $pt = openssl_decrypt(substr($raw, 28), self::CIPHER, $this->key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        if ($pt === false) {
            throw new \RuntimeException('Decryption failed (wrong app_key?)');
        }
        return $pt;
    }

    public static function generateKey(): string
    {
        return base64_encode(random_bytes(32));
    }
}
