<?php

declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'EvidenceLinks.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    exit;
}

$imageId = filter_var($_GET['image'] ?? null, FILTER_VALIDATE_INT);
$expires = filter_var($_GET['expires'] ?? null, FILTER_VALIDATE_INT);
$signature = (string) ($_GET['signature'] ?? '');
if (
    $imageId === false
    || $imageId === null
    || $expires === false
    || $expires === null
    || !sentrixIsEvidenceSignatureValid((int) $imageId, (int) $expires, $signature)
) {
    http_response_code(403);
    exit;
}

try {
    $image = SentrixDatabase::fetchOne(
        sentrixDatabase(),
        'SELECT storage_path, mime_type FROM event_images WHERE id = ?',
        [(int) $imageId]
    );
} catch (Throwable $exception) {
    error_log('SENTRIX signed evidence lookup failed: ' . $exception->getMessage());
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

header('Content-Type: ' . $image['mime_type']);
header('Content-Length: ' . filesize($path));
header('Content-Disposition: inline; filename="security-evidence"');
header('Cache-Control: private, no-store, max-age=0');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
readfile($path);
