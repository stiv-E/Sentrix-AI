<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'auth.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'AiProviderService.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'ImageStorage.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'BackgroundJobs.php';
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

try {
    $pdo->beginTransaction();
    $image = sentrixStoreUploadedImage($pdo, $upload, (int) $currentUser['id'], null, null);
    SentrixDatabase::prepare(
        $pdo,
        "INSERT INTO image_analyses
            (event_id, event_image_id, device_id, property_id, requested_by, gemini_model,
             status, request_id, requested_at)
         VALUES (NULL, ?, NULL, NULL, ?, ?, 'queued', NULL, CURRENT_TIMESTAMP)",
        [
            $image['id'],
            (int) $currentUser['id'],
            AiProviderService::selectedProvider() === 'groq'
                ? trim(getenv('GROQ_VISION_MODEL') ?: 'qwen/qwen3.8-27b')
                : trim(getenv('GEMINI_MODEL') ?: 'gemini-3.8-flash'),
        ]
    );
    $analysisId = (int) $pdo->lastInsertId();
    sentrixEnqueueBackgroundJob(
        $pdo,
        'analyze_manual_image',
        ['analysis_id' => $analysisId],
        'manual-analysis:' . $analysisId
    );
    $pdo->commit();
    respond(202, [
        'success' => true,
        'analysis_id' => $analysisId,
        'status' => 'queued',
    ]);
} catch (InvalidArgumentException $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    respond(400, ['success' => false, 'error' => $exception->getMessage()]);
} catch (LengthException $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    respond(413, ['success' => false, 'error' => $exception->getMessage()]);
} catch (UnexpectedValueException $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    respond(415, ['success' => false, 'error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
<<<<<<< HEAD
    error_log('SENTRIX manual image analysis failed (' . get_class($exception) . ').');
    respond(503, ['success' => false, 'error' => 'Image analysis is temporarily unavailable.']);
=======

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
>>>>>>> 4995e56bb80db870515be02cca58c1b7839b9f46
}
