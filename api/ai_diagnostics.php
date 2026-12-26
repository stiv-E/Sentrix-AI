<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'auth.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'AiProviderService.php';
sentrixStartSession();

function aiDiagnosticRespond(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    aiDiagnosticRespond(405, ['success' => false, 'error' => 'Method not allowed']);
}

try {
    $pdo = sentrixDatabase();
} catch (Throwable $exception) {
    aiDiagnosticRespond(503, ['success' => false, 'error' => 'Database unavailable']);
}

$currentUser = sentrixAuthenticatedUser($pdo);
if ($currentUser === null) {
    aiDiagnosticRespond(401, ['success' => false, 'error' => 'Sign in is required']);
}
if (!sentrixVerifyCsrfToken($_POST['csrf_token'] ?? null)) {
    aiDiagnosticRespond(400, ['success' => false, 'error' => 'Invalid request token']);
}
if (!sentrixCanManageUsers($currentUser)) {
    aiDiagnosticRespond(403, ['success' => false, 'error' => 'Owner access is required']);
}

$statuses = [];
$provider = AiProviderService::selectedProvider();
$statuses['provider'] = ['status' => 'PASS', 'detail' => 'Selected provider: ' . ucfirst($provider)];

try {
    $pdo->query('SELECT 1')->fetchColumn();
    $statuses['database'] = ['status' => 'PASS', 'detail' => 'MySQL read succeeded'];

    $pdo->beginTransaction();
    SentrixDatabase::prepare(
        $pdo,
        "INSERT INTO image_analyses (gemini_model, status, processing_error)
         VALUES (?, 'processing', 'AI diagnostics transaction test')",
        ['SENTRIX_DIAGNOSTICS:' . $provider]
    );
    $testId = (int) $pdo->lastInsertId();
    SentrixDatabase::prepare($pdo, 'DELETE FROM image_analyses WHERE id = ?', [$testId]);
    $pdo->commit();
    $statuses['database_persistence'] = ['status' => 'PASS', 'detail' => 'MySQL write and rollback-safe cleanup succeeded'];
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('SENTRIX AI diagnostics database failure: ' . $exception->getMessage());
    $statuses['database'] = ['status' => 'FAIL', 'detail' => 'MySQL read or write failed'];
    $statuses['database_persistence'] = ['status' => 'FAIL', 'detail' => 'A diagnostic database write could not be completed'];
}

if ($provider === 'groq') {
    $key = trim((string) (getenv('GROQ_API_KEY') ?: ''));
    $chatModel = trim((string) (getenv('GROQ_CHAT_MODEL') ?: 'openai/gpt-oss-120b'));
    $visionModel = trim((string) (getenv('GROQ_VISION_MODEL') ?: 'qwen/qwen3.8-27b'));
    $baseUrl = trim((string) (getenv('GROQ_API_BASE_URL') ?: 'https://api.groq.com/openai/v1/chat/completions'));

    if ($key === '') {
        $statuses['credential'] = ['status' => 'BLOCKED', 'detail' => 'GROQ_API_KEY is missing'];
        $statuses['model'] = ['status' => 'BLOCKED', 'detail' => 'Groq credentials are unavailable'];
        $statuses['image'] = ['status' => 'BLOCKED', 'detail' => 'GROQ_API_KEY is not configured'];
        $statuses['chat'] = ['status' => 'BLOCKED', 'detail' => 'GROQ_API_KEY is not configured'];
        aiDiagnosticRespond(200, ['success' => true, 'statuses' => $statuses]);
    }

    $statuses['credential'] = ['status' => 'PASS', 'detail' => 'GROQ_API_KEY is present'];
    $statuses['model'] = [
        'status' => 'PASS',
        'detail' => 'Chat: ' . $chatModel . '; Vision: ' . $visionModel,
        'base_url' => $baseUrl,
    ];

    try {
        $service = new GroqService($key, $baseUrl, $chatModel, $visionModel);
        $chat = $service->chat(
            'Respond with one short security-operations sentence.',
            'DEMO alert context: perimeter motion at the north gate.'
        );
        $statuses['chat'] = [
            'status' => 'PASS',
            'detail' => 'Actual Groq chat response received',
            'http_status' => 200,
            'model' => $chat['model'],
            'response_preview' => substr($chat['reply'], 0, 160),
        ];
    } catch (Throwable $exception) {
        $httpStatus = $exception instanceof GroqApiException ? $exception->getHttpStatus() : 0;
        $apiError = $exception instanceof GroqApiException ? $exception->getSafeProviderError() : $exception->getMessage();
        error_log('SENTRIX Groq chat diagnostics failure: ' . $exception->getMessage());
        $statuses['chat'] = [
            'status' => 'BLOCKED',
            'detail' => $exception instanceof GroqApiException ? $exception->getMessage() : 'Groq chat test failed',
            'http_status' => $httpStatus,
            'api_error' => $apiError,
        ];
    }

    $tempPath = tempnam(sys_get_temp_dir(), 'sentrix-ai-');
    if ($tempPath === false) {
        $statuses['image'] = ['status' => 'FAIL', 'detail' => 'Could not create a local test image'];
        aiDiagnosticRespond(200, ['success' => true, 'statuses' => $statuses]);
    }

    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAACAAAAAgCAIAAAD8GO2jAAAAJklEQVR42u3NMQ0AAAwDoEqv9KrYsQQMkB6LQCAQCAQCgUAg+BIMLd4AWwUPN68AAAAASUVORK5CYII=', true);
    file_put_contents($tempPath, $png !== false ? $png : '');

    try {
        $service = new GroqService($key, $baseUrl, $chatModel, $visionModel);
        $imageResult = $service->analyzeImage($tempPath, 'image/png');
        $statuses['image'] = [
            'status' => 'PASS',
            'detail' => 'Actual Groq vision response received',
            'http_status' => 200,
            'model' => $imageResult['model'],
        ];
    } catch (Throwable $exception) {
        $httpStatus = $exception instanceof GroqApiException ? $exception->getHttpStatus() : 0;
        $apiError = $exception instanceof GroqApiException ? $exception->getSafeProviderError() : $exception->getMessage();
        error_log('SENTRIX Groq vision diagnostics failure: ' . $exception->getMessage());
        $statuses['image'] = [
            'status' => 'BLOCKED',
            'detail' => $exception instanceof GroqApiException ? $exception->getMessage() : 'Groq image test failed',
            'http_status' => $httpStatus,
            'api_error' => $apiError,
        ];
    }

    @unlink($tempPath);
    aiDiagnosticRespond(200, ['success' => true, 'statuses' => $statuses]);
}

$key = trim((string) (getenv('GEMINI_API_KEY') ?: ''));
$model = trim((string) (getenv('GEMINI_MODEL') ?: 'gemini-3.8-flash'));
if ($key === '') {
    $statuses['credential'] = ['status' => 'BLOCKED', 'detail' => 'GEMINI_API_KEY is missing'];
    $statuses['model'] = ['status' => 'BLOCKED', 'detail' => 'Gemini credentials are unavailable'];
    $statuses['image'] = ['status' => 'BLOCKED', 'detail' => 'GEMINI_API_KEY is not configured'];
    $statuses['chat'] = ['status' => 'BLOCKED', 'detail' => 'GEMINI_API_KEY is not configured'];
    aiDiagnosticRespond(200, ['success' => true, 'statuses' => $statuses]);
}

$statuses['credential'] = ['status' => 'PASS', 'detail' => 'GEMINI_API_KEY is present'];
$statuses['model'] = ['status' => 'PASS', 'detail' => 'Configured model: ' . $model];
$statuses['chat'] = ['status' => 'BLOCKED', 'detail' => 'Optional Gemini diagnostics are not implemented in this endpoint'];
$statuses['image'] = ['status' => 'BLOCKED', 'detail' => 'Optional Gemini diagnostics are not implemented in this endpoint'];
aiDiagnosticRespond(200, ['success' => true, 'statuses' => $statuses]);
