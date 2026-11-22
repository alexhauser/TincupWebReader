<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

// Prints a new random app_key for config.php
echo \Tincup\Crypto\SecretBox::generateKey(), "\n";
