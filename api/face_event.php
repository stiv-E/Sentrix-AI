<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'FaceRecognitionService.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'BackgroundJobs.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'CaptureTimestamp.php';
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
        "SELECT d.id, d.property_id, d.api_token_hash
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
    error_log('SENTRIX face event database lookup failed: ' . $exception->getMessage());
    respond(503, ['success' => false, 'error' => 'Face event processing is temporarily unavailable.']);
}

if (
    $device === null
    || !is_string($device['api_token_hash'])
    || !hash_equals($device['api_token_hash'], hash('sha256', $deviceToken))
) {
    respond(401, ['success' => false, 'error' => 'Device credentials are invalid.']);
}

$upload = $_FILES['image'] ?? [];
if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_string($upload['tmp_name'] ?? null)) {
    respond(400, ['success' => false, 'error' => 'A valid image upload is required.']);
}
try {
    $authenticatedRequest = sentrixVerifyDeviceRequest(
        $pdo,
        (int) $device['id'],
        $deviceToken,
        $captureId,
        '/api/face_event.php',
        $upload['tmp_name']
    );
} catch (Throwable $exception) {
    error_log('SENTRIX face request authentication failed (' . get_class($exception) . ').');
    respond(503, ['success' => false, 'error' => 'Face event processing is temporarily unavailable.']);
}
if (!$authenticatedRequest) {
    respond(401, ['success' => false, 'error' => 'Device request signature is invalid or has already been used.']);
}

$firmwareVersion = trim((string) ($_POST['firmware_version'] ?? ''));
if (strlen($firmwareVersion) > 80) {
    respond(422, ['success' => false, 'error' => 'Firmware version is too long.']);
}
$recognitionAttempt = 4;
if (array_key_exists('recognition_attempt', $_POST)) {
    $recognitionAttempt = filter_var($_POST['recognition_attempt'], FILTER_VALIDATE_INT);
    if ($recognitionAttempt === false || $recognitionAttempt < 1 || $recognitionAttempt > 4) {
        respond(422, ['success' => false, 'error' => 'Recognition attempt must be between 1 and 4.']);
    }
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

$capturedAt = null;
if (isset($_POST['captured_at']) && (string) $_POST['captured_at'] !== '') {
    try {
        $capturedAt = sentrixParseCaptureTimestamp((string) $_POST['captured_at']);
    } catch (InvalidArgumentException $exception) {
        respond(422, ['success' => false, 'error' => 'The capture timestamp is invalid.']);
    }
}

$externalReference = 'esp32:' . (int) $device['id'] . ':' . $captureId;
$existingEvent = SentrixDatabase::fetchOne(
    $pdo,
    'SELECT id, event_type FROM events WHERE external_reference = ?',
    [$externalReference]
);
if ($existingEvent !== null) {
    SentrixDatabase::prepare(
        $pdo,
        "UPDATE devices SET connection_status = 'online', last_seen_at = CURRENT_TIMESTAMP,
            firmware_version = COALESCE(NULLIF(?, ''), firmware_version),
            stream_url = CASE WHEN ? = 1 THEN NULLIF(?, '') ELSE stream_url END,
            updated_at = CURRENT_TIMESTAMP WHERE id = ?",
        [
            $firmwareVersion,
            $hasStreamUrl ? 1 : 0,
            $streamUrl,
            (int) $device['id'],
        ]
    );
    respond(200, [
        'success' => true,
        'duplicate' => true,
        'event_id' => (int) $existingEvent['id'],
        'face_status' => $existingEvent['event_type'] === 'recognized_face' ? 'recognized' : 'unknown',
    ]);
}

if ((int) ($upload['size'] ?? 0) < 1 || (int) $upload['size'] > 10 * 1024 * 1024) {
    respond(413, ['success' => false, 'error' => 'The image must be between 1 byte and 10 MB.']);
}

try {
    $faceService = new FaceRecognitionService();
    $embeddingResult = $faceService->createEmbedding((string) $upload['tmp_name']);
    if ($embeddingResult['status'] === 'ok') {
        $match = sentrixCompareFaceEmbedding(
            $pdo,
            (int) $device['property_id'],
            $embeddingResult['embedding']
        );
    } elseif (in_array($embeddingResult['status'], ['no_face', 'multiple_faces'], true)) {
        $match = ['status' => 'unknown'];
    } else {
        throw new RuntimeException('The local face service returned an unsupported result.');
    }

    $recognized = $match['status'] === 'recognized';
    $ambiguous = $match['status'] === 'ambiguous';
    $matchStatus = $ambiguous ? 'ambiguous' : ($recognized ? 'recognized' : 'unknown');
    if (!$recognized && $recognitionAttempt < 4) {
        SentrixDatabase::prepare(
            $pdo,
            "UPDATE devices SET connection_status = 'online', last_seen_at = CURRENT_TIMESTAMP,
                firmware_version = COALESCE(NULLIF(?, ''), firmware_version),
                stream_url = CASE WHEN ? = 1 THEN NULLIF(?, '') ELSE stream_url END,
                updated_at = CURRENT_TIMESTAMP WHERE id = ?",
            [
                $firmwareVersion,
                $hasStreamUrl ? 1 : 0,
                $streamUrl,
                (int) $device['id'],
            ]
        );
        respond(200, [
            'success' => true,
            'face_status' => 'unknown',
            'match_status' => $matchStatus,
            'retry_required' => true,
            'attempt' => $recognitionAttempt,
            'attempts_remaining' => 4 - $recognitionAttempt,
            'alert_created' => false,
        ]);
    }

    $eventType = $recognized ? 'recognized_face' : 'unknown_face';
    $title = $recognized ? 'Registered face detected' : 'Unrecognized face detected';
    $description = $recognized
        ? 'A registered face matched locally. Confirm identity before taking any consequential action.'
        : ($ambiguous
            ? 'The local matcher could not distinguish between similar registered profiles. Verify manually; no identity is established.'
            : 'No single registered face matched locally. Verify the person manually; this result does not establish intent.');
    $profileId = $recognized ? (int) $match['profile_id'] : null;
    $rule = $recognized ? null : SentrixDatabase::fetchOne(
        $pdo,
        'SELECT id, severity, whatsapp_enabled, telegram_enabled
         FROM alert_rules
         WHERE property_id = ? AND event_type = ? AND enabled = 1',
        [(int) $device['property_id'], 'unknown_face']
    );
    $severity = $rule['severity'] ?? 'informational';

    $pdo->beginTransaction();
    SentrixDatabase::prepare(
        $pdo,
        "INSERT INTO events
            (property_id, device_id, face_profile_id, event_type, severity, source, external_reference,
             title, description, occurred_at, resolution_status)
         VALUES (?, ?, ?, ?, ?, 'physical_device', ?, ?, ?, COALESCE(?, CURRENT_TIMESTAMP), 'unreviewed')",
        [
            (int) $device['property_id'],
            (int) $device['id'],
            $profileId,
            $eventType,
            $severity,
            $externalReference,
            $title,
            $description,
            $capturedAt,
        ]
    );
    $eventId = (int) $pdo->lastInsertId();

    $alertId = null;
    if ($rule !== null) {
        SentrixDatabase::prepare(
            $pdo,
            "INSERT INTO alerts
                (event_id, rule_id, property_id, severity, title, message, delivery_status, review_status)
             VALUES (?, ?, ?, ?, ?, ?, 'pending', 'unreviewed')",
            [
                $eventId,
                (int) $rule['id'],
                (int) $device['property_id'],
                $severity,
                $title,
                $description,
            ]
        );
        $alertId = (int) $pdo->lastInsertId();
    }

    if ($alertId !== null) {
        sentrixEnqueueBackgroundJob(
            $pdo,
            'dispatch_alert',
            ['alert_id' => $alertId],
            'alert:' . $alertId
        );
    }

    SentrixDatabase::prepare(
        $pdo,
        "UPDATE devices SET connection_status = 'online', last_seen_at = CURRENT_TIMESTAMP,
            firmware_version = COALESCE(NULLIF(?, ''), firmware_version),
            stream_url = CASE WHEN ? = 1 THEN NULLIF(?, '') ELSE stream_url END,
            updated_at = CURRENT_TIMESTAMP WHERE id = ?",
        [
            $firmwareVersion,
            $hasStreamUrl ? 1 : 0,
            $streamUrl,
            (int) $device['id'],
        ]
    );
    $pdo->commit();

    $whatsappStatus = $alertId !== null && (int) $rule['whatsapp_enabled'] === 1
        ? 'queued'
        : 'not_triggered';
    $telegramStatus = $alertId !== null && (int) $rule['telegram_enabled'] === 1
        ? 'queued'
        : 'not_triggered';

    respond(201, [
        'success' => true,
        'duplicate' => false,
        'event_id' => $eventId,
        'face_status' => $recognized ? 'recognized' : 'unknown',
        'match_status' => $matchStatus,
        'alert_created' => $alertId !== null,
        'whatsapp_status' => $whatsappStatus,
        'telegram_status' => $telegramStatus,
    ]);
} catch (InvalidArgumentException $exception) {
    respond(400, ['success' => false, 'error' => $exception->getMessage()]);
} catch (LengthException $exception) {
    respond(413, ['success' => false, 'error' => $exception->getMessage()]);
} catch (UnexpectedValueException $exception) {
    respond(415, ['success' => false, 'error' => $exception->getMessage()]);
} catch (RuntimeException $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('SENTRIX face event processing failed: ' . $exception->getMessage());
    respond(503, ['success' => false, 'error' => 'Local face matching is unavailable.']);
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('SENTRIX face event processing failed: ' . $exception->getMessage());
    respond(500, ['success' => false, 'error' => 'The face event could not be recorded.']);
}
