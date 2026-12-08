<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'Database.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'GeminiService.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

function respond(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

$upload = $_FILES['image'] ?? null;
if (!is_array($upload) || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    respond(400, ['success' => false, 'error' => 'A valid image upload is required.']);
}

$allowedMimeTypes = [
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
    'image/webp' => 'webp',
];

$finfo = new finfo(FILEINFO_MIME_TYPE);
$mimeType = $finfo->file($upload['tmp_name']);
if (!is_string($mimeType) || !isset($allowedMimeTypes[$mimeType])) {
    respond(415, ['success' => false, 'error' => 'Only JPEG, PNG and WebP images are supported.']);
}

if (!isset($upload['size']) || $upload['size'] < 1 || $upload['size'] > 10 * 1024 * 1024) {
    respond(413, ['success' => false, 'error' => 'The image must be between 1 byte and 10 MB.']);
}

$uploadDirectory = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'ai-images';
if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0700, true) && !is_dir($uploadDirectory)) {
    respond(500, ['success' => false, 'error' => 'The secure upload directory is unavailable.']);
}

$sha256 = hash_file('sha256', $upload['tmp_name']);
if (!is_string($sha256)) {
    respond(500, ['success' => false, 'error' => 'The uploaded image could not be verified.']);
}

$extension = $allowedMimeTypes[$mimeType];
$storedFilename = $sha256 . '.' . $extension;
$storedPath = $uploadDirectory . DIRECTORY_SEPARATOR . $storedFilename;

if (!is_file($storedPath) && !move_uploaded_file($upload['tmp_name'], $storedPath)) {
    respond(500, ['success' => false, 'error' => 'The uploaded image could not be stored securely.']);
}

try {
    $pdo = sentrixDatabase();
    $dimensions = @getimagesize($storedPath);
    $width = is_array($dimensions) ? (int) $dimensions[0] : null;
    $height = is_array($dimensions) ? (int) $dimensions[1] : null;

    $existingImage = SentrixDatabase::fetchOne(
        $pdo,
        'SELECT id FROM event_images WHERE file_hash = ?',
        [$sha256]
    );

    if ($existingImage !== null) {
        $eventImageId = (int) $existingImage['id'];
    } else {
        SentrixDatabase::prepare(
            $pdo,
            'INSERT INTO event_images
             (event_id, device_id, uploaded_by, original_filename, storage_path, public_url,
              mime_type, file_size, file_hash, width, height, captured_at)
             VALUES (NULL, NULL, NULL, ?, ?, NULL, ?, ?, ?, ?, ?, NULL)',
            [
                basename((string) ($upload['name'] ?? 'uploaded-image')),
                $storedPath,
                $mimeType,
                filesize($storedPath),
                $sha256,
                $width,
                $height,
            ]
        );
        $eventImageId = (int) $pdo->lastInsertId();
    }

    SentrixDatabase::prepare(
        $pdo,
        'INSERT INTO image_analyses
         (event_id, event_image_id, device_id, property_id, requested_by, gemini_model,
          status, request_id, requested_at)
         VALUES (NULL, ?, NULL, NULL, NULL, ?, \'processing\', NULL, CURRENT_TIMESTAMP)',
        [
            $eventImageId,
            trim(getenv('GEMINI_MODEL') ?: 'gemini-2.0-flash'),
        ]
    );
    $analysisId = (int) $pdo->lastInsertId();

    $service = new GeminiService();
    $result = $service->analyzeImage($storedPath, $mimeType);
    $analysis = $result['analysis'];

    SentrixDatabase::prepare(
        $pdo,
        'UPDATE image_analyses
         SET status = \'completed\', description = ?, person_count = ?, detected_objects = ?,
             confidence_values = ?, processing_error = NULL, completed_at = CURRENT_TIMESTAMP,
             updated_at = CURRENT_TIMESTAMP
         WHERE id = ?',
        [
            $analysis['description'],
            $analysis['person_count'],
            json_encode($analysis['detected_objects'], JSON_UNESCAPED_SLASHES),
            $analysis['confidence_values'] === null
                ? null
                : json_encode($analysis['confidence_values'], JSON_UNESCAPED_SLASHES),
            $analysisId,
        ]
    );

    respond(200, [
        'success' => true,
        'source' => 'real_api',
        'analysis_id' => $analysisId,
        'model' => $result['model'],
        'analysis' => $analysis,
    ]);
} catch (Throwable $exception) {
    $status = isset($analysisId) ? $analysisId : null;
    if (isset($pdo, $status)) {
        try {
            SentrixDatabase::prepare(
                $pdo,
                'UPDATE image_analyses
                 SET status = \'failed\', processing_error = ?, completed_at = CURRENT_TIMESTAMP,
                     updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?',
                ['Gemini analysis processing failed.', $status]
            );
        } catch (Throwable $ignored) {
            error_log('SENTRIX failed to update the Gemini analysis status');
        }
    }

    $genericMessage = 'Gemini analysis is unavailable.';
    if ($exception instanceof InvalidArgumentException) {
        $genericMessage = 'The uploaded image could not be analyzed.';
    } elseif ($exception instanceof RuntimeException && str_contains($exception->getMessage(), 'credentials')) {
        $genericMessage = 'Gemini credentials are not configured.';
    }

    http_response_code(isset($pdo) ? 502 : 503);
    echo json_encode([
        'success' => false,
        'source' => 'real_api',
        'error' => $genericMessage,
    ], JSON_UNESCAPED_SLASHES);
}
