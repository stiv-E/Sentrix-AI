<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'auth.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'SecurityAnalysis.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'EvidenceLinks.php';
sentrixStartSession();

function analysisResultRespond(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    analysisResultRespond(405, ['success' => false, 'error' => 'Method not allowed.']);
}

$analysisId = filter_var($_GET['analysis_id'] ?? null, FILTER_VALIDATE_INT);
if ($analysisId === false || $analysisId === null || $analysisId < 1) {
    analysisResultRespond(400, ['success' => false, 'error' => 'A valid analysis ID is required.']);
}

try {
    $pdo = sentrixDatabase();
} catch (Throwable $exception) {
    error_log('SENTRIX analysis status database lookup failed (' . get_class($exception) . ').');
    analysisResultRespond(503, ['success' => false, 'error' => 'Analysis status is temporarily unavailable.']);
}

$currentUser = sentrixAuthenticatedUser($pdo);
if ($currentUser === null) {
    analysisResultRespond(401, ['success' => false, 'error' => 'Sign in is required.']);
}

[$propertyScope, $propertyParameters] = sentrixPropertyScope($currentUser);
try {
    $analysis = SentrixDatabase::fetchOne(
        $pdo,
        "SELECT ia.id, ia.status, ia.gemini_model, ia.detection_category, ia.description,
                ia.person_count, ia.detected_objects, ia.observations,
                ia.severity_reason, ia.recommended_action, ia.event_image_id
         FROM image_analyses ia
         LEFT JOIN properties p ON p.id = ia.property_id
         WHERE ia.id = ?
            AND (
                ia.requested_by = ?
                OR (ia.property_id IS NOT NULL AND p.deleted_at IS NULL AND {$propertyScope})
            )
         LIMIT 1",
        array_merge([(int) $analysisId, (int) $currentUser['id']], $propertyParameters)
    );
} catch (Throwable $exception) {
    error_log('SENTRIX analysis status lookup failed (' . get_class($exception) . ').');
    analysisResultRespond(503, ['success' => false, 'error' => 'Analysis status is temporarily unavailable.']);
}

if ($analysis === null) {
    analysisResultRespond(404, ['success' => false, 'error' => 'Analysis was not found.']);
}
if ($analysis['status'] === 'failed') {
    analysisResultRespond(200, ['success' => true, 'status' => 'failed', 'error' => 'Image analysis failed after retries.']);
}
if ($analysis['status'] !== 'completed') {
    analysisResultRespond(200, ['success' => true, 'status' => $analysis['status']]);
}

$decodeList = static function ($value): array {
    $decoded = json_decode((string) ($value ?? '[]'), true);
    return is_array($decoded) ? $decoded : [];
};
$imageId = (int) $analysis['event_image_id'];
$previewUrl = null;
try {
    $previewUrl = sentrixCreateEvidenceUrl($imageId);
} catch (RuntimeException $exception) {
    error_log('SENTRIX signed preview URL is unavailable.');
}

analysisResultRespond(200, [
    'success' => true,
    'status' => 'completed',
    'analysis_id' => (int) $analysis['id'],
    'image_id' => $imageId,
    'preview_url' => $previewUrl,
    'model' => $analysis['gemini_model'],
    'analysis' => [
        'description' => $analysis['description'],
        'person_count' => $analysis['person_count'] === null ? null : (int) $analysis['person_count'],
        'detected_objects' => $decodeList($analysis['detected_objects']),
        'observations' => $decodeList($analysis['observations']),
        'category' => $analysis['detection_category'],
        'severity' => 'informational',
        'severity_reason' => $analysis['severity_reason'],
        'recommended_action' => $analysis['recommended_action'],
    ],
]);
