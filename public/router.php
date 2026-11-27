<?php
// Router for PHP's built-in server:  php -S 127.0.0.1:8000 -t public public/router.php
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$file = realpath(__DIR__ . $path);
if ($path !== '/' && $file && is_file($file) && str_starts_with($file, realpath(__DIR__) . DIRECTORY_SEPARATOR)
    && !preg_match('/\.(php|phtml|inc|sqlite|sql|env)$/i', $file)) {
    return false;   // serve real static files as-is
}
require __DIR__ . '/index.php';
