<?php
declare(strict_types=1);
/* Front controller: /api/* -> JSON API; pages mirror the Flask routes (/, /reset/<token>, /portal). */
require __DIR__ . '/../app/bootstrap.php';

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: same-origin');

$path = rtrim(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/', '/') ?: '/';
boot_session();

if ($path === '/api' || str_starts_with($path, '/api/')) { require __DIR__ . '/../app/api.php'; exit; }

function render_app(bool $isAuthPage): never {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    require __DIR__ . '/../views/app.php';
    exit;
}

if ($path === '/' || $path === '/index.php') {
    if (me_row()) { header('Location: /portal'); exit; }
    render_app(true);
}
if (preg_match('#^/reset/[^/]+$#', $path)) render_app(true);
if ($path === '/portal') {
    if (!me_row()) { header('Location: /'); exit; }
    render_app(false);
}
http_response_code(404);
header('Content-Type: text/plain; charset=utf-8');
echo 'Not found';
