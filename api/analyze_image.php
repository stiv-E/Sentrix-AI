<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'auth.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'AiProviderService.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'ImageStorage.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'SecurityAnalysis.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'EvidenceLinks.php';
sentrixStartSession();

function respond(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(405, ['success' => false, 'error' => 'Method not allowed']);
}

try {
    $pdo = sentrixDatabase();
} catch (Throwable $exception) {
    error_log('SENTRIX manual image analysis database connection failed: ' . $exception->getMessage());
    respond(503, ['success' => false, 'error' => 'Image analysis is temporarily unavailable.']);
}

$currentUser = sentrixAuthenticatedUser($pdo);
if ($currentUser === null) {
    respond(401, ['success' => false, 'error' => 'Sign in is required.']);
}
if (!sentrixVerifyCsrfToken($_POST['csrf_token'] ?? null)) {
    respond(400, ['success' => false, 'error' => 'Invalid request token']);
}

$upload = $_FILES['image'] ?? [];
$image = null;
$analysisId = null;

try {
    $image = sentrixStoreUploadedImage($pdo, $upload, (int) $currentUser['id'], null, null);
    SentrixDatabase::prepare(
        $pdo,
        "INSERT INTO image_analyses
            (event_id, event_image_id, device_id, property_id, requested_by, gemini_model,
             status, request_id, requested_at)
         VALUES (NULL, ?, NULL, NULL, ?, ?, 'processing', NULL, CURRENT_TIMESTAMP)",
        [
            $image['id'],
            (int) $currentUser['id'],
            AiProviderService::selectedProvider() === 'groq'
                ? trim(getenv('GROQ_VISION_MODEL') ?: 'qwen/qwen3.8-27b')
                : trim(getenv('GEMINI_MODEL') ?: 'gemini-3.8-flash'),
        ]
    );
    $analysisId = (int) $pdo->lastInsertId();

    $result = AiProviderService::analyzeImage($image['path'], $image['mime_type'], $image['base64_data']);
    unset($image['base64_data']);
    $analysis = $result['analysis'];
    $category = sentrixClassifyImageAnalysis($analysis);

    SentrixDatabase::prepare(
        $pdo,
        "UPDATE image_analyses
         SET status = 'completed', gemini_model = ?, detection_category = ?, description = ?, person_count = ?,
             detected_objects = ?, confidence_values = ?, recommended_action = ?,
             severity_reason = ?, processing_error = NULL, completed_at = CURRENT_TIMESTAMP,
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
            sentrixRecommendedAction('informational'),
            'Manual image analysis does not apply an alert rule or classify a verified incident.',
            $analysisId,
        ]
    );

    $previewUrl = null;
    try {
        $previewUrl = sentrixCreateEvidenceUrl((int) $image['id']);
    } catch (RuntimeException $exception) {
        error_log('SENTRIX signed preview URL unavailable: ' . $exception->getMessage());
    }

    respond(200, [
        'success' => true,
        'source' => 'real_api',
        'analysis_id' => $analysisId,
        'image_id' => $image['id'],
        'preview_url' => $previewUrl,
        'model' => $result['model'],
        'analysis' => array_merge($analysis, [
            'category' => $category,
            'severity' => 'informational',
            'severity_reason' => 'Manual image analysis does not apply an alert rule or classify a verified incident.',
            'recommended_action' => sentrixRecommendedAction('informational'),
        ]),
    ]);
} catch (InvalidArgumentException $exception) {
    respond(400, ['success' => false, 'error' => $exception->getMessage()]);
} catch (LengthException $exception) {
    respond(413, ['success' => false, 'error' => $exception->getMessage()]);
} catch (UnexpectedValueException $exception) {
    respond(415, ['success' => false, 'error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    error_log('SENTRIX manual image analysis failed: ' . $exception->getMessage());
    if ($analysisId !== null) {
        try {
            SentrixDatabase::prepare(
                $pdo,
                "UPDATE image_analyses
                 SET status = 'failed', processing_error = ?, completed_at = CURRENT_TIMESTAMP,
                     updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?",
                ['Image analysis processing failed.', $analysisId]
            );
        } catch (PDOException $updateException) {
            error_log('SENTRIX failed to persist manual analysis failure status: ' . $updateException->getMessage());
        }
    }

    $payload = [
        'success' => false,
        'error' => 'Image analysis is unavailable.',
        'provider' => AiProviderService::selectedProvider(),
    ];
    if ($exception instanceof GroqApiException) {
        $payload['http_status'] = $exception->getHttpStatus();
        $payload['api_error'] = $exception->getSafeProviderError();
        $payload['error'] = $exception->getMessage();
    } elseif ($exception instanceof RuntimeException && str_contains($exception->getMessage(), 'credentials')) {
        $payload['error'] = 'The selected AI provider credentials are not configured.';
    }
    respond($pdo instanceof PDO ? 502 : 503, $payload);
}
