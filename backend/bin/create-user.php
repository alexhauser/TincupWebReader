<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

// Creates a user.
// Usage: php bin/create-user.php --email=me@example.com [--name="My Name"] [--admin]
// The password is read interactively (or from the TINCUP_PASSWORD environment variable).
$args = tincup_args($argv);
$email = $args['email'] ?? tincup_prompt('Email: ');
$name = $args['name'] ?? tincup_prompt('Display name: ');
$password = getenv('TINCUP_PASSWORD') ?: tincup_prompt('Password (min. 10 characters): ', true);
$isAdmin = isset($args['admin']);
try {
    $id = (new \Tincup\Auth\AuthService(tincup_app()))->createUser($email, $name, $password, $isAdmin);
    echo "Created user #$id ($email)" . ($isAdmin ? ' with admin rights' : '') . "\n";
} catch (\Tincup\Http\HttpException $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    exit(1);
}
