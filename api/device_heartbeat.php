<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'Database.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'DeviceCommunication.php';

function sentrixHeartbeatRespond(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    sentrixHeartbeatRespond(405, ['success' => false, 'error' => 'Method not allowed.']);
}

$contentLength = filter_var($_SERVER['CONTENT_LENGTH'] ?? 0, FILTER_VALIDATE_INT);
if ($contentLength !== false && $contentLength > 8192) {
    sentrixHeartbeatRespond(413, ['success' => false, 'error' => 'Heartbeat payload exceeds 8 KB.']);
}

try {
    $pdo = sentrixDatabase();
    $simulatedRequest = ($_SERVER['HTTP_X_SENTRIX_SIMULATOR'] ?? '') === '1';
    $device = sentrixAuthenticateDeviceRequest($pdo, 'heartbeat', $simulatedRequest);
} catch (SentrixDeviceRequestException $exception) {
    sentrixHeartbeatRespond($exception->getHttpStatus(), ['success' => false, 'error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    error_log('SENTRIX heartbeat initialization failed: ' . $exception->getMessage());
    sentrixHeartbeatRespond(503, ['success' => false, 'error' => 'Device heartbeat service is temporarily unavailable.']);
}

$communicationId = (int) $device['communication_id'];
$rawPayload = file_get_contents('php://input');
$payload = is_string($rawPayload) ? json_decode($rawPayload, true) : null;
if (!is_array($payload)) {
    sentrixFinishDeviceCommunication($pdo, $communicationId, 'rejected', 400, 'Invalid JSON payload.');
    sentrixHeartbeatRespond(400, ['success' => false, 'error' => 'A valid JSON heartbeat payload is required.']);
}

$firmwareVersion = trim((string) ($payload['firmware_version'] ?? ''));
if (strlen($firmwareVersion) > 80) {
    sentrixFinishDeviceCommunication($pdo, $communicationId, 'rejected', 422, 'Firmware version is too long.');
    sentrixHeartbeatRespond(422, ['success' => false, 'error' => 'Firmware version must be at most 80 characters.']);
}

try {
    $reportedAt = sentrixParseDeviceTimestamp(
        isset($payload['reported_at']) && is_string($payload['reported_at'])
            ? $payload['reported_at']
            : null
    );
    $readings = sentrixValidateDeviceReadings($payload['sensor_readings'] ?? null);
    $pdo->beginTransaction();
    SentrixDatabase::prepare(
        $pdo,
        'INSERT INTO device_heartbeats
            (device_id, communication_id, firmware_version, reported_at, sensor_readings)
         VALUES (?, ?, ?, ?, ?)',
        [
            (int) $device['id'],
            $communicationId,
            $firmwareVersion !== '' ? $firmwareVersion : null,
            $reportedAt,
            $readings,
        ]
    );
    if (!$device['simulated']) {
        SentrixDatabase::prepare(
            $pdo,
            "UPDATE devices
             SET connection_status = 'online', last_seen_at = CURRENT_TIMESTAMP,
                 firmware_version = COALESCE(NULLIF(?, ''), firmware_version),
                 updated_at = CURRENT_TIMESTAMP
             WHERE id = ?",
            [$firmwareVersion, (int) $device['id']]
        );
    }
    sentrixFinishDeviceCommunication($pdo, $communicationId, 'accepted', 200, 'Heartbeat received.');
    $pdo->commit();
    sentrixHeartbeatRespond(200, [
        'success' => true,
        'acknowledged' => true,
        'simulated' => $device['simulated'],
        'server_time' => gmdate(DATE_ATOM),
        'heartbeat_interval_seconds' => 60,
    ]);
} catch (InvalidArgumentException $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    sentrixFinishDeviceCommunication($pdo, $communicationId, 'rejected', 422, 'Invalid heartbeat fields.');
    sentrixHeartbeatRespond(422, ['success' => false, 'error' => $exception->getMessage()]);
} catch (LengthException $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    sentrixFinishDeviceCommunication($pdo, $communicationId, 'rejected', 413, 'Heartbeat data is too large.');
    sentrixHeartbeatRespond(413, ['success' => false, 'error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('SENTRIX heartbeat persistence failed: ' . $exception->getMessage());
    sentrixFinishDeviceCommunication($pdo, $communicationId, 'failed', 503, 'Heartbeat could not be stored.');
    sentrixHeartbeatRespond(503, ['success' => false, 'error' => 'Heartbeat could not be stored. Retry with a new request nonce.']);
}
