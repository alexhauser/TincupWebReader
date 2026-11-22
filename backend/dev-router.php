<?php
// Router script for PHP's built-in web server (local development only):
//   php -S 127.0.0.1:8080 -t public dev-router.php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (str_starts_with($path, '/api/')) {
    require __DIR__ . '/public/index.php';
    return true;
}
if ($path === '/' || $path === '/index.html') {
    // The built-in server would prefer index.php for "/"; serve the SPA instead.
    header('Content-Type: text/html; charset=utf-8');
    readfile(__DIR__ . '/public/index.html');
    return true;
}
return false; // let the built-in server serve static files
