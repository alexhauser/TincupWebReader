<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

// Applies pending database migrations.
$applied = tincup_app()->migrator()->migrate();
echo $applied ? 'Applied: ' . implode(', ', $applied) . "\n" : "Database is up to date.\n";
