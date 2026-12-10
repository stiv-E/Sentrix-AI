<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'AiProviderService.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'ImageStorage.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'SecurityAnalysis.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'NotificationService.php';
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
if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    respond(400, ['success' => false, 'error' => 'A valid image upload is required.']);
}

$firmwareVersion = trim((string) ($_POST['firmware_version'] ?? ''));
if (strlen($firmwareVersion) > 80) {
    respond(422, ['success' => false, 'error' => 'Firmware version is too long.']);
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
            updated_at = CURRENT_TIMESTAMP WHERE id = ?",
        [(int) $device['id']]
    );
    respond(200, [
        'success' => true,
        'duplicate' => true,
        'event_id' => (int) $existingEvent['id'],
        'message' => 'This capture was already processed.',
    ]);
}

$analysisId = null;
try {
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
         VALUES (?, ?, ?, ?, 'processing', ?, CURRENT_TIMESTAMP)",
        [
            $image['id'],
            (int) $device['id'],
            (int) $device['property_id'],
            AiProviderService::selectedProvider() === 'groq'
                ? trim(getenv('GROQ_VISION_MODEL') ?: 'qwen/qwen3.8-27b')
                : trim(getenv('GEMINI_MODEL') ?: 'gemini-3.8-flash'),
            $externalReference . ':' . bin2hex(random_bytes(6)),
        ]
    );
    $analysisId = (int) $pdo->lastInsertId();

    SentrixDatabase::prepare(
        $pdo,
        "UPDATE devices SET connection_status = 'online', last_seen_at = CURRENT_TIMESTAMP,
            firmware_version = COALESCE(NULLIF(?, ''), firmware_version),
            updated_at = CURRENT_TIMESTAMP WHERE id = ?",
        [$firmwareVersion, (int) $device['id']]
    );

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

    $pdo->beginTransaction();
    SentrixDatabase::prepare(
        $pdo,
        "INSERT INTO events
            (property_id, device_id, event_type, severity, source, external_reference,
             title, description, ai_generated_summary, occurred_at, resolution_status)
         VALUES (?, ?, ?, ?, 'physical_device', ?, ?, ?, ?, COALESCE(?, CURRENT_TIMESTAMP), 'unreviewed')",
        [
            (int) $device['property_id'],
            (int) $device['id'],
            $category,
            $severity,
            $externalReference,
            $title,
            $analysis['description'],
            $analysis['description'],
            $image['captured_at'],
        ]
    );
    $eventId = (int) $pdo->lastInsertId();

    SentrixDatabase::prepare(
        $pdo,
        "UPDATE event_images SET event_id = ?, captured_at = ? WHERE id = ?",
        [$eventId, $image['captured_at'], $image['id']]
    );
    SentrixDatabase::prepare(
        $pdo,
        "UPDATE image_analyses
         SET event_id = ?, gemini_model = ?, detection_category = ?, description = ?, person_count = ?,
             detected_objects = ?, confidence_values = ?, recommended_action = ?,
             severity_reason = ?, status = 'completed', completed_at = CURRENT_TIMESTAMP,
             updated_at = CURRENT_TIMESTAMP
         WHERE id = ?",
        [
            $eventId,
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
                $analysis['description'],
            ]
        );
        $alertId = (int) $pdo->lastInsertId();
    }
    $pdo->commit();

    $whatsappStatus = 'not_triggered';
    if ($alertId !== null && (int) $rule['whatsapp_enabled'] === 1) {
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
    }

    respond(201, [
        'success' => true,
        'duplicate' => false,
        'event_id' => $eventId,
        'analysis_id' => $analysisId,
        'category' => $category,
        'severity' => $severity,
        'severity_reason' => $severityReason,
        'recommended_action' => $recommendedAction,
        'analysis' => $analysis,
        'alert_created' => $alertId !== null,
        'whatsapp_status' => $whatsappStatus,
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
    error_log('SENTRIX ESP32 analysis failed: ' . $exception->getMessage());
    if ($analysisId !== null) {
        try {
            SentrixDatabase::prepare(
                $pdo,
                "UPDATE image_analyses
                 SET status = 'failed', processing_error = ?, completed_at = CURRENT_TIMESTAMP,
                     updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?",
                ['Device image analysis failed.', $analysisId]
            );
        } catch (PDOException $updateException) {
            error_log('SENTRIX failed to persist device analysis error: ' . $updateException->getMessage());
        }
    }
    $payload = [
        'success' => false,
        'error' => 'Device image analysis could not be completed.',
        'provider' => AiProviderService::selectedProvider(),
    ];
    if ($exception instanceof GroqApiException) {
        $payload['http_status'] = $exception->getHttpStatus();
        $payload['api_error'] = $exception->getProviderError();
        $payload['error'] = $exception->getMessage();
    }
    respond(502, $payload);
}
