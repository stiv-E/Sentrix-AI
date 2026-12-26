<?php

declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'auth.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'Database.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    exit;
}

$imageId = filter_var($_GET['image'] ?? null, FILTER_VALIDATE_INT);
if ($imageId === false || $imageId === null || $imageId < 1) {
    http_response_code(404);
    exit;
}

try {
    $pdo = sentrixDatabase();
} catch (Throwable $exception) {
    error_log('SENTRIX capture image database connection failed: ' . $exception->getMessage());
    http_response_code(503);
    exit;
}

$currentUser = sentrixAuthenticatedUser($pdo);
if ($currentUser === null) {
    http_response_code(401);
    exit;
}

[$propertyScope, $propertyParameters] = sentrixPropertyScope($currentUser);
try {
    $image = SentrixDatabase::fetchOne(
        $pdo,
        "SELECT ei.storage_path, ei.mime_type
         FROM event_images ei
         INNER JOIN devices d ON d.id = ei.device_id
         INNER JOIN properties p ON p.id = d.property_id
         WHERE ei.id = ? AND d.device_type = 'camera'
            AND d.deleted_at IS NULL AND d.data_source = 'live'
            AND p.deleted_at IS NULL AND {$propertyScope}
         LIMIT 1",
        array_merge([(int) $imageId], $propertyParameters)
    );
} catch (Throwable $exception) {
    error_log('SENTRIX capture image lookup failed: ' . $exception->getMessage());
    http_response_code(503);
    exit;
}

$configuredDirectory = trim(getenv('AI_IMAGE_STORAGE_DIR') ?: '');
$storageDirectory = $configuredDirectory !== ''
    ? $configuredDirectory
    : dirname(__DIR__) . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'ai-images';
$root = realpath($storageDirectory);
$path = $image === null ? false : realpath((string) $image['storage_path']);
$allowedMimeTypes = ['image/jpeg', 'image/png', 'image/webp'];
if (
    $root === false
    || $path === false
    || !str_starts_with($path, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)
    || !in_array($image['mime_type'], $allowedMimeTypes, true)
    || !is_readable($path)
) {
    http_response_code(404);
    exit;
}

$fileSize = filesize($path);
if ($fileSize === false) {
    http_response_code(404);
    exit;
}

header('Content-Type: ' . $image['mime_type']);
header('Content-Length: ' . $fileSize);
header('Content-Disposition: inline; filename="camera-capture"');
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
readfile($path);
