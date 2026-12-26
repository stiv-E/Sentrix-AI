<?php

declare(strict_types=1);

$projectRoot = dirname(__DIR__);
$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (!is_string($requestPath)) {
    http_response_code(400);
    exit;
}

$requestPath = str_replace('\\', '/', rawurldecode($requestPath));
$segments = explode('/', trim($requestPath, '/'));
if (
    preg_match('~(?:^|/)\.[^/]+(?:/|$)~', $requestPath) === 1
    || in_array('..', $segments, true)
) {
    http_response_code(404);
    exit;
}

$entryPoints = ['index.php', 'login.php', 'logout.php', 'owner_setup.php'];
$scriptPath = null;
if ($requestPath === '/' || $requestPath === '/index.php') {
    $scriptPath = $projectRoot . DIRECTORY_SEPARATOR . 'index.php';
} elseif (in_array(ltrim($requestPath, '/'), $entryPoints, true)) {
    $scriptPath = $projectRoot . DIRECTORY_SEPARATOR . ltrim($requestPath, '/');
} elseif (preg_match('~^/api/[a-z0-9_-]+\.php$~i', $requestPath) === 1) {
    $candidate = realpath($projectRoot . $requestPath);
    $apiRoot = realpath($projectRoot . DIRECTORY_SEPARATOR . 'api');
    if (
        $candidate !== false
        && $apiRoot !== false
        && str_starts_with($candidate, $apiRoot . DIRECTORY_SEPARATOR)
        && is_file($candidate)
    ) {
        $scriptPath = $candidate;
    }
}

if ($scriptPath !== null && is_file($scriptPath)) {
    require $scriptPath;
    exit;
}

if (preg_match('~^/assets/.+~', $requestPath) === 1) {
    $assetsRoot = realpath($projectRoot . DIRECTORY_SEPARATOR . 'assets');
    $assetPath = realpath($projectRoot . $requestPath);
    if (
        $assetPath !== false
        && $assetsRoot !== false
        && str_starts_with($assetPath, $assetsRoot . DIRECTORY_SEPARATOR)
        && is_file($assetPath)
    ) {
        $mimeTypes = [
            'css' => 'text/css; charset=utf-8',
            'js' => 'application/javascript; charset=utf-8',
            'svg' => 'image/svg+xml',
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            'ico' => 'image/x-icon',
            'woff' => 'font/woff',
            'woff2' => 'font/woff2',
        ];
        $extension = strtolower(pathinfo($assetPath, PATHINFO_EXTENSION));
        header('Content-Type: ' . ($mimeTypes[$extension] ?? 'application/octet-stream'));
        header('Cache-Control: no-store');
        readfile($assetPath);
        exit;
    }
}

http_response_code(404);
