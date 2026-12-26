<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'AiProviderService.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'ImageStorage.php';
<<<<<<< HEAD
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'BackgroundJobs.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'DeviceRequestAuth.php';
=======
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'SecurityAnalysis.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'NotificationService.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'DeviceCommunication.php';
>>>>>>> 4995e56bb80db870515be02cca58c1b7839b9f46
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'Database.php';

function respond(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    respond(405, ['success' => false, 'error' => 'Method not allowed.']);
}

try {
    $pdo = sentrixDatabase();
    $hasImage = isset($_FILES['image']);
    $simulatedRequest = ($_SERVER['HTTP_X_SENTRIX_SIMULATOR'] ?? '') === '1';
    $device = sentrixAuthenticateDeviceRequest($pdo, $hasImage ? 'image' : 'event', $simulatedRequest);
} catch (SentrixDeviceRequestException $exception) {
    respond($exception->getHttpStatus(), ['success' => false, 'error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    error_log('SENTRIX ESP32 intake initialization failed: ' . $exception->getMessage());
    respond(503, ['success' => false, 'error' => 'Device intake is temporarily unavailable.']);
}

$communicationId = (int) $device['communication_id'];
$jsonPayload = [];
if (!$hasImage) {
    $contentLength = filter_var($_SERVER['CONTENT_LENGTH'] ?? 0, FILTER_VALIDATE_INT);
    if ($contentLength !== false && $contentLength > 8192) {
        sentrixFinishDeviceCommunication($pdo, $communicationId, 'rejected', 413, 'Event payload too large.');
        respond(413, ['success' => false, 'error' => 'Event payload exceeds 8 KB.']);
    }
    $rawJson = file_get_contents('php://input');
    $jsonPayload = is_string($rawJson) ? json_decode($rawJson, true) : null;
    if (!is_array($jsonPayload)) {
        sentrixFinishDeviceCommunication($pdo, $communicationId, 'rejected', 400, 'Invalid JSON event.');
        respond(400, ['success' => false, 'error' => 'A JSON event payload is required when no image is attached.']);
    }
}

<<<<<<< HEAD
$upload = $_FILES['image'] ?? [];
if (
    ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
    || !is_string($upload['tmp_name'] ?? null)
) {
    respond(400, ['success' => false, 'error' => 'A valid image upload is required.']);
=======
$captureIdValue = $_SERVER['HTTP_X_SENTRIX_CAPTURE_ID']
    ?? $_POST['capture_id']
    ?? ($jsonPayload['capture_id'] ?? '');
$captureId = is_string($captureIdValue) ? trim($captureIdValue) : '';
if (!preg_match('/^[A-Za-z0-9._-]{1,120}$/', $captureId)) {
    sentrixFinishDeviceCommunication($pdo, $communicationId, 'rejected', 422, 'Invalid capture identifier.');
    respond(422, ['success' => false, 'error' => 'A unique capture_id or X-Sentrix-Capture-ID is required.']);
>>>>>>> 4995e56bb80db870515be02cca58c1b7839b9f46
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

$firmwareVersion = trim((string) ($hasImage
    ? ($_POST['firmware_version'] ?? '')
    : ($jsonPayload['firmware_version'] ?? '')));
if (strlen($firmwareVersion) > 80) {
    sentrixFinishDeviceCommunication($pdo, $communicationId, 'rejected', 422, 'Firmware version too long.');
    respond(422, ['success' => false, 'error' => 'Firmware version must be at most 80 characters.']);
}

<<<<<<< HEAD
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
=======
$eventTypeInput = trim((string) ($hasImage
    ? ($_POST['event_type'] ?? 'motion_detected')
    : ($jsonPayload['event_type'] ?? 'motion_detected')));
if (!in_array($eventTypeInput, ['motion_detected', 'manual_capture', 'sensor_event'], true)) {
    sentrixFinishDeviceCommunication($pdo, $communicationId, 'rejected', 422, 'Invalid event type.');
    respond(422, ['success' => false, 'error' => 'Event type contains unsupported characters.']);
}
$capturedAtValue = $hasImage
    ? ($_POST['captured_at'] ?? null)
    : ($jsonPayload['captured_at'] ?? null);
try {
    $capturedAt = sentrixParseDeviceTimestamp(is_string($capturedAtValue) ? $capturedAtValue : null);
    $readingsInput = $hasImage
        ? ($_POST['sensor_readings'] ?? null)
        : ($jsonPayload['sensor_readings'] ?? null);
    $sensorReadings = sentrixValidateDeviceReadings($readingsInput);
} catch (InvalidArgumentException $exception) {
    sentrixFinishDeviceCommunication($pdo, $communicationId, 'rejected', 422, 'Invalid event fields.');
    respond(422, ['success' => false, 'error' => $exception->getMessage()]);
} catch (LengthException $exception) {
    sentrixFinishDeviceCommunication($pdo, $communicationId, 'rejected', 413, 'Event fields too large.');
    respond(413, ['success' => false, 'error' => $exception->getMessage()]);
}

$upload = null;
if ($hasImage) {
    $upload = $_FILES['image'];
    if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_string($upload['tmp_name'] ?? null)) {
        sentrixFinishDeviceCommunication($pdo, $communicationId, 'rejected', 400, 'Invalid image upload.');
        respond(400, ['success' => false, 'error' => 'A valid JPEG image upload is required.']);
    }
    $size = (int) ($upload['size'] ?? 0);
    $mimeType = (new finfo(FILEINFO_MIME_TYPE))->file($upload['tmp_name']);
    $dimensions = @getimagesize($upload['tmp_name']);
    if ($size < 1 || $size > 10 * 1024 * 1024) {
        sentrixFinishDeviceCommunication($pdo, $communicationId, 'rejected', 413, 'Image exceeds the 10 MB limit.');
        respond(413, ['success' => false, 'error' => 'The JPEG image must be between 1 byte and 10 MB.']);
    }
    if ($mimeType !== 'image/jpeg' || !is_array($dimensions) || ($dimensions['mime'] ?? '') !== 'image/jpeg') {
        sentrixFinishDeviceCommunication($pdo, $communicationId, 'rejected', 415, 'Only valid JPEG images are accepted from devices.');
        respond(415, ['success' => false, 'error' => 'Only valid JPEG images are accepted from devices.']);
    }
}

$externalReference = ($device['simulated'] ? 'simulator:' : 'esp32:')
    . (int) $device['id'] . ':' . $captureId;
>>>>>>> 4995e56bb80db870515be02cca58c1b7839b9f46
$existingEvent = SentrixDatabase::fetchOne(
    $pdo,
    'SELECT id, event_type, severity FROM events WHERE external_reference = ?',
    [$externalReference]
);
if ($existingEvent !== null) {
<<<<<<< HEAD
    SentrixDatabase::prepare(
        $pdo,
        "UPDATE devices SET connection_status = 'online', last_seen_at = CURRENT_TIMESTAMP,
            firmware_version = COALESCE(NULLIF(?, ''), firmware_version),
            stream_url = CASE WHEN ? = 1 THEN NULLIF(?, '') ELSE stream_url END,
            updated_at = CURRENT_TIMESTAMP WHERE id = ?",
        [$firmwareVersion, $hasStreamUrl ? 1 : 0, $streamUrl, (int) $device['id']]
    );
=======
    sentrixFinishDeviceCommunication($pdo, $communicationId, 'duplicate', 200, 'Capture was previously received.');
>>>>>>> 4995e56bb80db870515be02cca58c1b7839b9f46
    respond(200, [
        'success' => true,
        'acknowledged' => true,
        'duplicate' => true,
        'event_id' => (int) $existingEvent['id'],
<<<<<<< HEAD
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
=======
        'message' => 'This capture was already received.',
    ]);
}

$image = null;
$analysisId = null;
$eventId = null;
$eventOnlyAlertId = null;
$eventOnlyRule = null;
try {
    $pdo->beginTransaction();
    $eventSource = $device['simulated'] ? 'demonstration' : 'physical_device';
    SentrixDatabase::prepare(
        $pdo,
        "INSERT INTO events
            (property_id, device_id, event_type, severity, source, external_reference,
             title, description, sensor_readings, occurred_at, resolution_status)
         VALUES (?, ?, ?, 'informational', ?, ?, ?, ?, ?, COALESCE(?, CURRENT_TIMESTAMP), 'unreviewed')",
>>>>>>> 4995e56bb80db870515be02cca58c1b7839b9f46
        [
            (int) $device['property_id'],
<<<<<<< HEAD
            AiProviderService::selectedProvider() === 'groq'
                ? trim(getenv('GROQ_VISION_MODEL') ?: 'qwen/qwen3.8-27b')
                : trim(getenv('GEMINI_MODEL') ?: 'gemini-3.8-flash'),
            $externalReference,
=======
            (int) $device['id'],
            $hasImage ? 'motion_detected' : $eventTypeInput,
            $eventSource,
            $externalReference,
            $device['simulated']
                ? 'DEMO · Simulated device event'
                : ($hasImage ? 'Motion capture received' : 'Device event received'),
            $device['simulated']
                ? 'DEMO · Simulated communication; no hardware state is changed.'
                : ($hasImage ? 'Image received; AI analysis is pending.' : 'Authenticated device event received.'),
            $sensorReadings,
            $capturedAt,
>>>>>>> 4995e56bb80db870515be02cca58c1b7839b9f46
        ]
    );
    $eventId = (int) $pdo->lastInsertId();

<<<<<<< HEAD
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
=======
    if ($hasImage && is_array($upload)) {
        $image = sentrixStoreUploadedImage($pdo, $upload, null, (int) $device['id'], $capturedAt);
        SentrixDatabase::prepare(
            $pdo,
            'UPDATE event_images SET event_id = ?, captured_at = ? WHERE id = ?',
            [$eventId, $capturedAt, (int) $image['id']]
        );
        $model = AiProviderService::selectedProvider() === 'groq'
            ? trim(getenv('GROQ_VISION_MODEL') ?: 'qwen/qwen3.8-27b')
            : trim(getenv('GEMINI_MODEL') ?: 'gemini-3.8-flash');
        SentrixDatabase::prepare(
            $pdo,
            "INSERT INTO image_analyses
                (event_id, event_image_id, device_id, property_id, gemini_model, status, request_id, requested_at)
             VALUES (?, ?, ?, ?, ?, 'processing', ?, CURRENT_TIMESTAMP)",
            [
                $eventId,
                (int) $image['id'],
                (int) $device['id'],
                (int) $device['property_id'],
                $model,
                $externalReference . ':' . bin2hex(random_bytes(6)),
            ]
        );
        $analysisId = (int) $pdo->lastInsertId();
    } else {
        $eventOnlyRule = SentrixDatabase::fetchOne(
            $pdo,
            'SELECT id, severity, whatsapp_enabled
             FROM alert_rules
             WHERE property_id = ? AND event_type = ? AND enabled = 1',
            [(int) $device['property_id'], $eventTypeInput]
        );
        if ($eventOnlyRule !== null) {
            $eventTitle = $device['simulated']
                ? 'DEMO · Simulated device event'
                : ($eventTypeInput === 'motion_detected' ? 'Motion reported by device' : 'Device event received');
            $deliveryStatus = $device['simulated'] ? 'suppressed' : 'pending';
            SentrixDatabase::prepare(
                $pdo,
                "UPDATE events SET severity = ?, title = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?",
                [$eventOnlyRule['severity'], $eventTitle, $eventId]
            );
            SentrixDatabase::prepare(
                $pdo,
                "INSERT INTO alerts
                    (event_id, rule_id, property_id, severity, title, message, delivery_status, review_status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 'unreviewed')",
                [
                    $eventId,
                    (int) $eventOnlyRule['id'],
                    (int) $device['property_id'],
                    $eventOnlyRule['severity'],
                    $eventTitle,
                    'Authenticated device reported an event without an image.',
                    $deliveryStatus,
                ]
            );
            $eventOnlyAlertId = (int) $pdo->lastInsertId();
        }
    }

    if (!$device['simulated']) {
        SentrixDatabase::prepare(
            $pdo,
            "UPDATE devices SET connection_status = 'online', last_seen_at = CURRENT_TIMESTAMP,
                firmware_version = COALESCE(NULLIF(?, ''), firmware_version),
                updated_at = CURRENT_TIMESTAMP WHERE id = ?",
            [$firmwareVersion, (int) $device['id']]
        );
    }
    $pdo->commit();
} catch (PDOException $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($exception->getCode() === '23000') {
        $duplicate = SentrixDatabase::fetchOne(
            $pdo,
            'SELECT id FROM events WHERE external_reference = ?',
            [$externalReference]
        );
        if ($duplicate !== null) {
            sentrixFinishDeviceCommunication($pdo, $communicationId, 'duplicate', 200, 'Capture was previously received.');
            respond(200, [
                'success' => true,
                'acknowledged' => true,
                'duplicate' => true,
                'simulated' => $device['simulated'],
                'event_id' => (int) $duplicate['id'],
            ]);
        }
    }
    error_log('SENTRIX device event persistence failed: ' . $exception->getMessage());
    sentrixFinishDeviceCommunication($pdo, $communicationId, 'failed', 503, 'Event could not be stored.');
    respond(503, ['success' => false, 'error' => 'The device event could not be stored. Retry with a new request nonce.']);
} catch (InvalidArgumentException $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    sentrixFinishDeviceCommunication($pdo, $communicationId, 'rejected', 400, 'Invalid uploaded image.');
    respond(400, ['success' => false, 'error' => $exception->getMessage()]);
} catch (LengthException $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    sentrixFinishDeviceCommunication($pdo, $communicationId, 'rejected', 413, 'Uploaded data too large.');
    respond(413, ['success' => false, 'error' => $exception->getMessage()]);
} catch (UnexpectedValueException $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    sentrixFinishDeviceCommunication($pdo, $communicationId, 'rejected', 415, 'Unsupported image type.');
    respond(415, ['success' => false, 'error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('SENTRIX event intake failed: ' . $exception->getMessage());
    sentrixFinishDeviceCommunication($pdo, $communicationId, 'failed', 503, 'Event could not be stored.');
    respond(503, ['success' => false, 'error' => 'The device event could not be stored.']);
}

if (!$hasImage || $image === null || $analysisId === null) {
    $whatsappStatus = 'not_triggered';
    if ($eventOnlyAlertId !== null && (int) $eventOnlyRule['whatsapp_enabled'] === 1 && !$device['simulated']) {
        try {
            $whatsappStatus = sentrixSendWhatsAppAlert(
                $pdo,
                $eventOnlyAlertId,
                (int) $device['property_id'],
                0,
                (string) $eventTitle,
                (string) $eventOnlyRule['severity'],
                'Authenticated device reported a ' . str_replace('_', ' ', $eventTypeInput) . ' event; no image evidence was attached.'
            );
        } catch (Throwable $exception) {
            $safeError = sentrixSafeNotificationError($exception);
            error_log('SENTRIX WhatsApp dispatch could not complete: ' . $safeError);
            $whatsappStatus = 'failed';
            try {
                SentrixDatabase::prepare(
                    $pdo,
                    "UPDATE alerts SET delivery_status = 'failed', updated_at = CURRENT_TIMESTAMP WHERE id = ?",
                    [$eventOnlyAlertId]
                );
            } catch (PDOException $updateException) {
                error_log('SENTRIX failed to persist WhatsApp dispatch status.');
            }
        }
    }

    sentrixFinishDeviceCommunication($pdo, $communicationId, 'accepted', 201, 'Device event received.');
    respond(201, [
        'success' => true,
        'acknowledged' => true,
        'duplicate' => false,
        'simulated' => $device['simulated'],
        'event_id' => $eventId,
        'event_type' => $eventTypeInput,
        'severity' => $eventOnlyRule['severity'] ?? 'informational',
        'alert_created' => $eventOnlyAlertId !== null,
        'notification_status' => $device['simulated'] && $eventOnlyAlertId !== null
            ? 'simulation_suppressed'
            : $whatsappStatus,
        'analysis_status' => 'not_requested',
        'received_at' => gmdate(DATE_ATOM),
    ]);
}

try {
    $result = AiProviderService::analyzeImage($image['path'], $image['mime_type'], $image['base64_data']);
    unset($image['base64_data']);
    $analysis = $result['analysis'];
    $category = sentrixClassifyImageAnalysis($analysis);
    $rule = SentrixDatabase::fetchOne(
        $pdo,
        'SELECT id, severity, whatsapp_enabled
         FROM alert_rules
         WHERE property_id = ? AND event_type = ? AND enabled = 1',
        [(int) $device['property_id'], $category]
    );
    $severity = $rule['severity'] ?? 'informational';
    $severityReason = sentrixSeverityReason($rule, $category);
    $recommendedAction = sentrixRecommendedAction($severity);
    $title = [
        'person_presence' => 'Person presence observed',
        'vehicle_presence' => 'Vehicle observed',
        'object_observed' => 'Object observed',
        'image_analysis' => 'Security image analyzed',
    ][$category] ?? 'Security image analyzed';
    if ($device['simulated']) {
        $title = 'DEMO · ' . $title;
    }

    $pdo->beginTransaction();
    SentrixDatabase::prepare(
        $pdo,
        'UPDATE events
         SET event_type = ?, severity = ?, title = ?, description = ?, ai_generated_summary = ?,
             updated_at = CURRENT_TIMESTAMP
         WHERE id = ?',
        [$category, $severity, $title, $analysis['description'], $analysis['description'], $eventId]
    );
    SentrixDatabase::prepare(
        $pdo,
        "UPDATE image_analyses
         SET gemini_model = ?, detection_category = ?, description = ?, person_count = ?,
             detected_objects = ?, confidence_values = ?, recommended_action = ?,
             severity_reason = ?, status = 'completed', completed_at = CURRENT_TIMESTAMP,
             updated_at = CURRENT_TIMESTAMP
         WHERE id = ?",
        [
            $result['model'],
            $category,
            $analysis['description'],
            $analysis['person_count'],
            json_encode($analysis['detected_objects'], JSON_UNESCAPED_SLASHES),
            $analysis['confidence_values'] === null
                ? null
                : json_encode($analysis['confidence_values'], JSON_UNESCAPED_SLASHES),
            $recommendedAction,
            $severityReason,
            $analysisId,
        ]
    );

    $alertId = null;
    if ($rule !== null) {
        $deliveryStatus = $device['simulated'] ? 'suppressed' : 'pending';
        SentrixDatabase::prepare(
            $pdo,
            "INSERT INTO alerts
                (event_id, rule_id, property_id, severity, title, message, delivery_status, review_status)
             VALUES (?, ?, ?, ?, ?, ?, ?, 'unreviewed')",
            [
                $eventId,
                (int) $rule['id'],
                (int) $device['property_id'],
                $severity,
                $title,
                $analysis['description'],
                $deliveryStatus,
            ]
        );
        $alertId = (int) $pdo->lastInsertId();
    }
    $pdo->commit();
>>>>>>> 4995e56bb80db870515be02cca58c1b7839b9f46
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
<<<<<<< HEAD
    error_log('SENTRIX device image could not be queued (' . get_class($exception) . ').');
    respond(503, ['success' => false, 'error' => 'Device image processing is temporarily unavailable.']);
=======
    error_log('SENTRIX device image analysis failed: ' . $exception->getMessage());
    try {
        SentrixDatabase::prepare(
            $pdo,
            "UPDATE image_analyses SET status = 'failed',
                processing_error = 'Image analysis could not be completed.',
                completed_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP
             WHERE id = ?",
            [$analysisId]
        );
        SentrixDatabase::prepare(
            $pdo,
            "UPDATE events SET description = 'Image received; AI analysis could not be completed.',
                updated_at = CURRENT_TIMESTAMP WHERE id = ?",
            [$eventId]
        );
    } catch (Throwable $persistException) {
        error_log('SENTRIX failed to persist AI analysis error: ' . $persistException->getMessage());
    }
    sentrixFinishDeviceCommunication($pdo, $communicationId, 'accepted', 201, 'Image received; AI analysis failed.');
    respond(201, [
        'success' => true,
        'acknowledged' => true,
        'duplicate' => false,
        'simulated' => $device['simulated'],
        'event_id' => $eventId,
        'analysis_id' => $analysisId,
        'analysis_status' => 'failed',
        'message' => 'The image and event were received, but AI analysis could not be completed.',
    ]);
}

$whatsappStatus = 'not_triggered';
if ($alertId !== null && (int) $rule['whatsapp_enabled'] === 1 && !$device['simulated']) {
    try {
        $whatsappStatus = sentrixSendWhatsAppAlert(
            $pdo,
            $alertId,
            (int) $device['property_id'],
            (int) $image['id'],
            $title,
            $severity,
            $analysis['description']
        );
    } catch (Throwable $exception) {
        error_log('SENTRIX WhatsApp dispatch could not complete: ' . $exception->getMessage());
        $whatsappStatus = 'failed';
        try {
            SentrixDatabase::prepare(
                $pdo,
                "UPDATE alerts SET delivery_status = 'failed', updated_at = CURRENT_TIMESTAMP WHERE id = ?",
                [$alertId]
            );
        } catch (PDOException $updateException) {
            error_log('SENTRIX failed to persist WhatsApp dispatch status: ' . $updateException->getMessage());
        }
    }
>>>>>>> 4995e56bb80db870515be02cca58c1b7839b9f46
}

sentrixFinishDeviceCommunication($pdo, $communicationId, 'accepted', 201, 'Image and event received.');
respond(201, [
    'success' => true,
    'acknowledged' => true,
    'simulated' => $device['simulated'],
    'duplicate' => false,
    'simulated' => $device['simulated'],
    'event_id' => $eventId,
    'analysis_id' => $analysisId,
    'analysis_status' => 'completed',
    'category' => $category,
    'severity' => $severity,
    'severity_reason' => $severityReason,
    'recommended_action' => $recommendedAction,
    'analysis' => $analysis,
    'alert_created' => $alertId !== null,
    'whatsapp_status' => $whatsappStatus,
    'received_at' => gmdate(DATE_ATOM),
]);
