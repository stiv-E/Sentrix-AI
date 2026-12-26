<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'Database.php';

function deviceResultRespond(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    deviceResultRespond(405, ['success' => false, 'error' => 'Method not allowed.']);
}

$deviceKey = trim($_SERVER['HTTP_X_SENTRIX_DEVICE_KEY'] ?? '');
$deviceToken = trim($_SERVER['HTTP_X_SENTRIX_DEVICE_TOKEN'] ?? '');
$analysisId = filter_var($_GET['analysis_id'] ?? null, FILTER_VALIDATE_INT);
if ($deviceKey === '' || $deviceToken === '' || $analysisId === false || $analysisId === null || $analysisId < 1) {
    deviceResultRespond(400, ['success' => false, 'error' => 'Valid device credentials and analysis ID are required.']);
}

try {
    $pdo = sentrixDatabase();
    $analysis = SentrixDatabase::fetchOne(
        $pdo,
        "SELECT ia.id, ia.status, ia.detection_category, ia.event_id, d.api_token_hash
         FROM image_analyses ia
         INNER JOIN devices d ON d.id = ia.device_id
         WHERE ia.id = ?
            AND d.external_device_key = ?
            AND d.device_type = 'camera'
            AND d.data_source = 'live'
            AND d.deleted_at IS NULL
         LIMIT 1",
        [(int) $analysisId, $deviceKey]
    );
} catch (Throwable $exception) {
    error_log('SENTRIX device analysis status lookup failed (' . get_class($exception) . ').');
    deviceResultRespond(503, ['success' => false, 'error' => 'Analysis status is temporarily unavailable.']);
}

if (
    $analysis === null
    || !is_string($analysis['api_token_hash'])
    || !hash_equals($analysis['api_token_hash'], hash('sha256', $deviceToken))
) {
    deviceResultRespond(404, ['success' => false, 'error' => 'Analysis was not found for this device.']);
}

$response = [
    'success' => true,
    'status' => $analysis['status'],
    'analysis_id' => (int) $analysis['id'],
];
if ($analysis['status'] === 'completed') {
    $response['event_id'] = $analysis['event_id'] === null ? null : (int) $analysis['event_id'];
    $response['category'] = $analysis['detection_category'];
} elseif ($analysis['status'] === 'failed') {
    $response['error'] = 'Image analysis failed after retries.';
}

deviceResultRespond(200, $response);
