<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

// Creates an invitation link.
// Usage: php bin/invite.php [--email=friend@example.com] [--days=7] [--note="..."]
$args = tincup_args($argv);
$email = isset($args['email']) && is_string($args['email']) ? $args['email'] : null;
$inv = (new \Tincup\Auth\AuthService(tincup_app()))->createInvite(0, $email, (string)($args['note'] ?? ''), (int)($args['days'] ?? 7));
echo $inv['url'], "\n", 'Valid until ', gmdate('Y-m-d H:i', $inv['expiresAt']), " UTC\n";
