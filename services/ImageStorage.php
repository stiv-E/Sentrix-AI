<?php

declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'CaptureTimestamp.php';

function sentrixStoreUploadedImage(
    PDO $pdo,
    array $upload,
    ?int $userId,
    ?int $deviceId,
    ?string $capturedAt
): array
{
    $allowedMimeTypes = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_string($upload['tmp_name'] ?? null)) {
        throw new InvalidArgumentException('A valid image upload is required.');
    }

    if (!isset($upload['size']) || (int) $upload['size'] < 1 || (int) $upload['size'] > 10 * 1024 * 1024) {
        throw new LengthException('The image must be between 1 byte and 10 MB.');
    }

    $tmpPath = $upload['tmp_name'];
    $mimeType = (new finfo(FILEINFO_MIME_TYPE))->file($tmpPath);
    if (!is_string($mimeType) || !isset($allowedMimeTypes[$mimeType])) {
        throw new UnexpectedValueException('Only JPEG, PNG and WebP images are supported.');
    }

    $dimensions = @getimagesize($tmpPath);
    $imageTypes = [
        'image/jpeg' => IMAGETYPE_JPEG,
        'image/png' => IMAGETYPE_PNG,
        'image/webp' => IMAGETYPE_WEBP,
    ];
    if (
        !is_array($dimensions)
        || !isset($dimensions[0], $dimensions[1])
        || ($dimensions[2] ?? null) !== $imageTypes[$mimeType]
        || (int) $dimensions[0] < 1
        || (int) $dimensions[1] < 1
        || (int) $dimensions[0] * (int) $dimensions[1] > 16_000_000
    ) {
        throw new LengthException('The image dimensions are invalid or too large.');
    }

    $timestamp = sentrixParseCaptureTimestamp($capturedAt);

    $sha256 = hash_file('sha256', $tmpPath);
    if (!is_string($sha256)) {
        throw new RuntimeException('The uploaded image could not be verified.');
    }

    $configuredDirectory = trim(getenv('AI_IMAGE_STORAGE_DIR') ?: '');
    $uploadDirectory = $configuredDirectory !== ''
        ? $configuredDirectory
        : dirname(__DIR__) . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'ai-images';
    if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0700, true) && !is_dir($uploadDirectory)) {
        throw new RuntimeException('The secure image storage directory is unavailable.');
    }

    $storedPath = rtrim($uploadDirectory, DIRECTORY_SEPARATOR)
        . DIRECTORY_SEPARATOR . $sha256 . '.' . $allowedMimeTypes[$mimeType];
    if (!is_file($storedPath) && !move_uploaded_file($tmpPath, $storedPath)) {
        throw new RuntimeException('The uploaded image could not be stored securely.');
    }

    $width = (int) $dimensions[0];
    $height = (int) $dimensions[1];
    $originalName = substr(basename((string) ($upload['name'] ?? 'security-image')), 0, 255);
    $fileSize = filesize($storedPath);
    if ($fileSize === false) {
        throw new RuntimeException('The stored image size could not be determined.');
    }

    SentrixDatabase::prepare(
        $pdo,
        'INSERT INTO event_images
            (event_id, device_id, uploaded_by, original_filename, storage_path, public_url,
             mime_type, file_size, file_hash, width, height, captured_at)
         VALUES (NULL, ?, ?, ?, ?, NULL, ?, ?, ?, ?, ?, ?)',
        [
            $deviceId,
            $userId,
            $originalName,
            $storedPath,
            $mimeType,
            $fileSize,
            $sha256,
            $width,
            $height,
            $timestamp,
        ]
    );

    return [
        'id' => (int) $pdo->lastInsertId(),
        'path' => $storedPath,
        'hash' => $sha256,
        'mime_type' => $mimeType,
        'captured_at' => $timestamp,
    ];
}
