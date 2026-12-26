<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'AiProviderService.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'ImageStorage.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'BackgroundJobs.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'DeviceRequestAuth.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'Database.php';

function respond(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(405, ['success' => false, 'error' => 'Method not allowed']);
}

$deviceKey = trim($_SERVER['HTTP_X_SENTRIX_DEVICE_KEY'] ?? '');
$deviceToken = trim($_SERVER['HTTP_X_SENTRIX_DEVICE_TOKEN'] ?? '');
$captureId = trim($_SERVER['HTTP_X_SENTRIX_CAPTURE_ID'] ?? '');
if (
    $deviceKey === ''
    || $deviceToken === ''
    || !preg_match('/^[A-Za-z0-9._-]{1,120}$/', $captureId)
) {
    respond(401, ['success' => false, 'error' => 'Valid device credentials and capture ID are required.']);
}

try {
    $pdo = sentrixDatabase();
    $device = SentrixDatabase::fetchOne(
        $pdo,
        "SELECT d.id, d.property_id, d.api_token_hash, p.name AS property_name
         FROM devices d
         INNER JOIN properties p ON p.id = d.property_id
         WHERE d.external_device_key = ?
            AND d.device_type = 'camera'
            AND d.data_source = 'live'
            AND d.deleted_at IS NULL
            AND p.deleted_at IS NULL
         LIMIT 1",
        [$deviceKey]
    );
} catch (Throwable $exception) {
    error_log('SENTRIX ESP32 intake database lookup failed: ' . $exception->getMessage());
    respond(503, ['success' => false, 'error' => 'Device intake is temporarily unavailable.']);
}

if (
    $device === null
    || !is_string($device['api_token_hash'])
    || !hash_equals($device['api_token_hash'], hash('sha256', $deviceToken))
) {
    respond(401, ['success' => false, 'error' => 'Device credentials are invalid.']);
}

$upload = $_FILES['image'] ?? [];
if (
    ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
    || !is_string($upload['tmp_name'] ?? null)
) {
    respond(400, ['success' => false, 'error' => 'A valid image upload is required.']);
}
try {
    $authenticatedRequest = sentrixVerifyDeviceRequest(
        $pdo,
        (int) $device['id'],
        $deviceToken,
        $captureId,
        '/api/device_event.php',
        $upload['tmp_name']
    );
} catch (Throwable $exception) {
    error_log('SENTRIX device request authentication failed (' . get_class($exception) . ').');
    respond(503, ['success' => false, 'error' => 'Device intake is temporarily unavailable.']);
}
if (!$authenticatedRequest) {
    respond(401, ['success' => false, 'error' => 'Device request signature is invalid or has already been used.']);
}

$firmwareVersion = trim((string) ($_POST['firmware_version'] ?? ''));
if (strlen($firmwareVersion) > 80) {
    respond(422, ['success' => false, 'error' => 'Firmware version is too long.']);
}

$hasStreamUrl = array_key_exists('stream_url', $_POST);
$streamUrl = trim((string) ($_POST['stream_url'] ?? ''));
if ($streamUrl !== '') {
    $streamParts = parse_url($streamUrl);
    $streamHost = is_array($streamParts)
        ? filter_var($streamParts['host'] ?? '', FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
        : false;
    $requestHost = filter_var(
        $_SERVER['REMOTE_ADDR'] ?? '',
        FILTER_VALIDATE_IP,
        FILTER_FLAG_IPV4
    );
    $streamQuery = is_array($streamParts) ? (string) ($streamParts['query'] ?? '') : '';

    if (
        !is_array($streamParts)
        || ($streamParts['scheme'] ?? '') !== 'http'
        || $streamHost === false
        || $streamHost !== $requestHost
        || ($streamParts['port'] ?? null) !== 81
        || ($streamParts['path'] ?? '') !== '/stream'
        || isset($streamParts['user'])
        || isset($streamParts['pass'])
        || isset($streamParts['fragment'])
        || !preg_match('/^token=([a-f0-9]{16})$/D', $streamQuery, $streamTokenMatch)
    ) {
        respond(422, ['success' => false, 'error' => 'The camera stream URL is invalid.']);
    }

    $streamUrl = 'http://' . $streamHost . ':81/stream?token=' . $streamTokenMatch[1];
}

$externalReference = 'esp32:' . (int) $device['id'] . ':' . $captureId;
$existingEvent = SentrixDatabase::fetchOne(
    $pdo,
    'SELECT id, resolution_status FROM events WHERE external_reference = ?',
    [$externalReference]
);
if ($existingEvent !== null) {
    SentrixDatabase::prepare(
        $pdo,
        "UPDATE devices SET connection_status = 'online', last_seen_at = CURRENT_TIMESTAMP,
            firmware_version = COALESCE(NULLIF(?, ''), firmware_version),
            stream_url = CASE WHEN ? = 1 THEN NULLIF(?, '') ELSE stream_url END,
            updated_at = CURRENT_TIMESTAMP WHERE id = ?",
        [$firmwareVersion, $hasStreamUrl ? 1 : 0, $streamUrl, (int) $device['id']]
    );
    respond(200, [
        'success' => true,
        'duplicate' => true,
        'event_id' => (int) $existingEvent['id'],
        'status' => 'completed',
        'message' => 'This capture was already processed.',
    ]);
}

try {
    $existingAnalysis = SentrixDatabase::fetchOne(
        $pdo,
        'SELECT id, status FROM image_analyses WHERE request_id = ?',
        [$externalReference]
    );
    if ($existingAnalysis !== null) {
        if ($existingAnalysis['status'] === 'failed') {
            respond(503, ['success' => false, 'status' => 'failed', 'analysis_id' => (int) $existingAnalysis['id']]);
        }
        respond(202, [
            'success' => true,
            'duplicate' => true,
            'status' => $existingAnalysis['status'],
            'analysis_id' => (int) $existingAnalysis['id'],
            'message' => 'This capture is already queued or processing.',
        ]);
    }

    $pdo->beginTransaction();
    $image = sentrixStoreUploadedImage(
        $pdo,
        $upload,
        null,
        (int) $device['id'],
        isset($_POST['captured_at']) ? (string) $_POST['captured_at'] : null
    );
    SentrixDatabase::prepare(
        $pdo,
        "INSERT INTO image_analyses
            (event_image_id, device_id, property_id, gemini_model, status, request_id, requested_at)
         VALUES (?, ?, ?, ?, 'queued', ?, CURRENT_TIMESTAMP)",
        [
            $image['id'],
            (int) $device['id'],
            (int) $device['property_id'],
            AiProviderService::selectedProvider() === 'groq'
                ? trim(getenv('GROQ_VISION_MODEL') ?: 'qwen/qwen3.8-27b')
                : trim(getenv('GEMINI_MODEL') ?: 'gemini-3.8-flash'),
            $externalReference,
        ]
    );
    $analysisId = (int) $pdo->lastInsertId();

    sentrixEnqueueBackgroundJob(
        $pdo,
        'analyze_device_image',
        ['analysis_id' => $analysisId],
        'analysis:' . $analysisId
    );
    SentrixDatabase::prepare(
        $pdo,
        "UPDATE devices SET connection_status = 'online', last_seen_at = CURRENT_TIMESTAMP,
            firmware_version = COALESCE(NULLIF(?, ''), firmware_version),
            stream_url = CASE WHEN ? = 1 THEN NULLIF(?, '') ELSE stream_url END,
            updated_at = CURRENT_TIMESTAMP WHERE id = ?",
        [$firmwareVersion, $hasStreamUrl ? 1 : 0, $streamUrl, (int) $device['id']]
    );
    $pdo->commit();

    respond(202, [
        'success' => true,
        'duplicate' => false,
        'status' => 'queued',
        'analysis_id' => $analysisId,
        'message' => 'Capture accepted for background analysis.',
    ]);
} catch (InvalidArgumentException $exception) {
    respond(400, ['success' => false, 'error' => $exception->getMessage()]);
} catch (LengthException $exception) {
    respond(413, ['success' => false, 'error' => $exception->getMessage()]);
} catch (UnexpectedValueException $exception) {
    respond(415, ['success' => false, 'error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('SENTRIX device image could not be queued (' . get_class($exception) . ').');
    respond(503, ['success' => false, 'error' => 'Device image processing is temporarily unavailable.']);
}
