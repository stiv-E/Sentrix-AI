<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php';

if (getenv('ALLOW_DEVICE_SIMULATOR') !== '1') {
    fwrite(STDERR, "Simulator disabled. Set ALLOW_DEVICE_SIMULATOR=1 in local development only.\n");
    exit(2);
}

$baseUrl = rtrim(trim((string) (getenv('SENTRIX_SIMULATOR_API_BASE_URL') ?: '')), '/');
$deviceId = trim((string) (getenv('SENTRIX_SIMULATOR_DEVICE_ID') ?: ''));
$deviceToken = trim((string) (getenv('SENTRIX_SIMULATOR_DEVICE_TOKEN') ?: ''));
$jpegPath = trim((string) (getenv('SENTRIX_SIMULATOR_JPEG') ?: ''));
$urlParts = parse_url($baseUrl);
if (
    !is_array($urlParts)
    || !in_array($urlParts['scheme'] ?? '', ['http', 'https'], true)
    || !in_array(strtolower((string) ($urlParts['host'] ?? '')), ['localhost', '127.0.0.1', '::1'], true)
    || $deviceId === ''
    || !preg_match('/^[a-f0-9]{64}$/i', $deviceToken)
    || !is_file($jpegPath)
    || !is_readable($jpegPath)
    || filesize($jpegPath) < 1
    || filesize($jpegPath) > 10 * 1024 * 1024
    || (new finfo(FILEINFO_MIME_TYPE))->file($jpegPath) !== 'image/jpeg'
) {
    fwrite(STDERR, "Set a local SENTRIX API URL, registered device credentials, and a valid JPEG path in local environment settings.\n");
    exit(2);
}

function simulatorRequest(string $url, string $deviceId, string $deviceToken, string $captureId, array|string $fields): array
{
    for ($attempt = 1; $attempt <= 3; $attempt++) {
        $headers = [
            'X-Sentrix-Device-ID: ' . $deviceId,
            'X-Sentrix-Device-Token: ' . $deviceToken,
            'X-Sentrix-Timestamp: ' . time(),
            'X-Sentrix-Nonce: ' . bin2hex(random_bytes(16)),
            'X-Sentrix-Simulator: 1',
        ];
        if ($captureId !== '') {
            $headers[] = 'X-Sentrix-Capture-ID: ' . $captureId;
        }
        if (is_string($fields)) {
            $headers[] = 'Content-Type: application/json';
        }

        $curl = curl_init($url);
        if ($curl === false) {
            return ['status' => 0, 'success' => false, 'attempts' => $attempt];
        }
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $fields,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 90,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $transportFailed = $body === false;
        curl_close($curl);

        if (!$transportFailed && $status >= 200 && $status < 300) {
            $decoded = json_decode((string) $body, true);
            return [
                'status' => $status,
                'success' => is_array($decoded) && ($decoded['success'] ?? false) === true,
                'attempts' => $attempt,
                'result' => is_array($decoded) ? [
                    'acknowledged' => $decoded['acknowledged'] ?? false,
                    'simulated' => $decoded['simulated'] ?? false,
                    'event_id' => $decoded['event_id'] ?? null,
                    'analysis_status' => $decoded['analysis_status'] ?? null,
                ] : null,
            ];
        }

        if (!$transportFailed && $status >= 400 && $status < 500 && $status !== 429) {
            return ['status' => $status, 'success' => false, 'attempts' => $attempt];
        }
        if ($attempt < 3) {
            usleep(500000 * $attempt);
        }
    }

    return ['status' => $status, 'success' => false, 'attempts' => $attempt - 1];
}

$baseFields = [
    'firmware_version' => 'SENTRIX-SIMULATOR',
    'reported_at' => gmdate(DATE_ATOM),
    'sensor_readings' => ['wifi_rssi_dbm' => -45],
];
$heartbeat = simulatorRequest(
    $baseUrl . '/api/device_heartbeat.php',
    $deviceId,
    $deviceToken,
    '',
    json_encode($baseFields, JSON_UNESCAPED_SLASHES) ?: '{}'
);

$captureId = 'sim-' . gmdate('YmdHis') . '-' . bin2hex(random_bytes(6));
$imageFields = [
    'firmware_version' => 'SENTRIX-SIMULATOR',
    'captured_at' => gmdate(DATE_ATOM),
    'event_type' => 'motion_detected',
    'sensor_readings' => json_encode(['wifi_rssi_dbm' => -45], JSON_UNESCAPED_SLASHES),
    'image' => new CURLFile($jpegPath, 'image/jpeg', 'simulated-camera-capture.jpg'),
];
$image = simulatorRequest(
    $baseUrl . '/api/device_event.php',
    $deviceId,
    $deviceToken,
    $captureId,
    $imageFields
);

echo json_encode([
    'label' => 'SIMULATION ONLY — no physical hardware or device status is represented',
    'heartbeat' => $heartbeat,
    'jpeg_event' => $image,
], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), PHP_EOL;

exit($heartbeat['success'] && $image['success'] ? 0 : 1);
