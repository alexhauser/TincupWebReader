<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

// Resets a user's password and optionally disables two-factor authentication.
// Usage: php bin/reset-password.php --email=me@example.com [--disable-totp]
$args = tincup_args($argv);
$email = strtolower(trim((string)($args['email'] ?? tincup_prompt('Email: '))));
$password = getenv('TINCUP_PASSWORD') ?: tincup_prompt('New password: ', true);
try {
    \Tincup\Auth\AuthService::assertPasswordStrength($password);
} catch (\Tincup\Http\HttpException $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    exit(1);
}
$db = tincup_app()->db();
$data = ['password_hash' => password_hash($password, PASSWORD_DEFAULT)];
if (isset($args['disable-totp'])) {
    $data += ['totp_secret_enc' => null, 'totp_last_step' => 0, 'recovery_codes' => null];
}
$n = $db->update('users', $data, 'email = :email', ['email' => $email]);
$db->exec('DELETE FROM sessions WHERE user_id = (SELECT id FROM users WHERE email = ?)', [$email]);
echo $n ? "Password updated.\n" : "No such user.\n";
