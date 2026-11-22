<?php
declare(strict_types=1);

// API front controller. Static files (the SPA) are served directly by the web server.

// The application code normally lives one directory above the document root. If your host
// requires a different layout, create "tincup-root.php" next to this file returning the path.
$root = is_file(__DIR__ . '/tincup-root.php') ? require __DIR__ . '/tincup-root.php' : dirname(__DIR__);

require $root . '/vendor/autoload.php';

use Tincup\Api\Kernel;
use Tincup\App;
use Tincup\Http\Request;
use Tincup\Http\Response;

ini_set('display_errors', '0');

try {
    $app = App::fromConfigFile($root . '/config/config.php');
    $kernel = new Kernel($app);
    $response = $kernel->handle(Request::fromGlobals());
} catch (\Throwable $e) {
    error_log('[tincup] bootstrap failure: ' . $e->getMessage());
    $response = Response::error(500, 'bootstrap_error', 'Server is not configured correctly');
}
$response->send();
