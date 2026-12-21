<?php

declare(strict_types=1);

/**
 * Minimal HTTP fixture for Chromium network-emulation tests.
 *
 * Serves the real SPA shell and public assets from the repository while
 * answering the few API endpoints the exercised views read. CDP network
 * conditions (offline / blocked URLs) are applied by the test, not here.
 */

$root = dirname(__DIR__, 4);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$uri = $_SERVER['REQUEST_URI'] ?? '/';
$path = parse_url($uri, PHP_URL_PATH);
if (!is_string($path)) {
    http_response_code(400);
    exit;
}

if ($path === '/healthz') {
    header('Content-Type: text/plain; charset=utf-8');
    echo 'ok';
    exit;
}

if ($path === '/favicon.ico') {
    http_response_code(204);
    exit;
}

if ($method === 'POST' && $path === '/settings') {
    $body = file_get_contents('php://input');
    $data = is_string($body) ? json_decode($body, true) : null;
    $displayName = is_array($data) && is_string($data['displayName'] ?? null)
        ? $data['displayName']
        : 'Test Wizard';
    sendJson([
        'user' => [
            'id' => 1,
            'displayName' => $displayName,
            'accessLevel' => 400,
        ],
    ]);
}

if ($method === 'GET' && $path === '/api/session') {
    sendJson([
        'user' => [
            'id' => 1,
            'displayName' => 'Test Wizard',
            'accessLevel' => 400,
        ],
        'quickTagsEnabled' => false,
        'theme' => 'light',
        'csrfToken' => 'test-csrf-token',
    ]);
}

if ($method === 'GET' && $path === '/api/images') {
    sendJson([
        'images' => [],
        'total' => 0,
        'perPage' => 20,
        'page' => 1,
        'tags' => [],
    ]);
}

if ($method === 'GET' && $path === '/api/profile') {
    sendJson([
        'approvedTagSuggestions' => 4,
        'recentUploads' => [],
        'hasApiKey' => false,
    ]);
}

if (str_starts_with($path, '/api/')) {
    http_response_code(404);
    exit;
}

if (str_starts_with($path, '/public/')) {
    servePublicAsset($root, $path);
}

if ($method === 'GET') {
    header('Content-Type: text/html; charset=utf-8');
    readfile($root . '/private/assets/index.html');
    exit;
}

http_response_code(404);
exit;

/** @param array<string, mixed> $payload */
function sendJson(array $payload): never
{
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_THROW_ON_ERROR);
    exit;
}

function servePublicAsset(string $root, string $path): never
{
    $publicRoot = realpath($root . '/public');
    $file = realpath($root . $path);
    if ($publicRoot === false
        || $file === false
        || !str_starts_with($file, $publicRoot . DIRECTORY_SEPARATOR)
        || !is_file($file)) {
        http_response_code(404);
        exit;
    }

    $contentTypes = [
        'css' => 'text/css; charset=utf-8',
        'js' => 'text/javascript; charset=utf-8',
        'json' => 'application/json; charset=utf-8',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'svg' => 'image/svg+xml',
        'webp' => 'image/webp',
    ];
    $extension = pathinfo($file, PATHINFO_EXTENSION);
    header('Content-Type: ' . ($contentTypes[$extension] ?? 'application/octet-stream'));
    header('Content-Length: ' . (string) filesize($file));
    readfile($file);
    exit;
}
