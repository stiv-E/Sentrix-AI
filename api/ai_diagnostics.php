<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'auth.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'GeminiService.php';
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

try {
    $pdo->query('SELECT 1')->fetchColumn();
    $statuses['database'] = ['status' => 'PASS', 'detail' => 'MySQL query succeeded'];
} catch (Throwable $exception) {
    error_log('SENTRIX AI diagnostics database failure: ' . $exception->getMessage());
    $statuses['database'] = ['status' => 'FAIL', 'detail' => 'MySQL connection or query failed'];
}

$key = trim((string) (getenv('GEMINI_API_KEY') ?: ''));
$model = trim((string) (getenv('GEMINI_MODEL') ?: 'gemini-3.8-flash'));
$baseUrl = rtrim(trim((string) (getenv('GEMINI_API_BASE_URL') ?: 'https://generativelanguage.googleapis.com/v1beta')), '/');
if ($key === '') {
    $statuses['credential'] = ['status' => 'NOT CONFIGURED', 'detail' => 'GEMINI_API_KEY is missing'];
    $statuses['image'] = ['status' => 'BLOCKED', 'detail' => 'Add GEMINI_API_KEY to Render environment variables'];
    $statuses['chat'] = ['status' => 'BLOCKED', 'detail' => 'Add GEMINI_API_KEY to Render environment variables'];
    $statuses['model'] = ['status' => 'NOT CONFIGURED', 'detail' => 'GEMINI_MODEL is not available'];
    aiDiagnosticRespond(200, ['success' => true, 'statuses' => $statuses]);
}

$statuses['credential'] = ['status' => 'PASS', 'detail' => 'GEMINI_API_KEY is present'];
$statuses['model'] = ['status' => 'PASS', 'detail' => 'Configured model: ' . $model];

$tempPath = tempnam(sys_get_temp_dir(), 'sentrix-ai-');
if ($tempPath === false) {
    $statuses['image'] = ['status' => 'FAIL', 'detail' => 'Could not create a local test image'];
    $statuses['chat'] = ['status' => 'FAIL', 'detail' => 'Could not create a local test image'];
    aiDiagnosticRespond(200, ['success' => true, 'statuses' => $statuses]);
}
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true);
file_put_contents($tempPath, $png !== false ? $png : '');

$service = new GeminiService($key, $model, $baseUrl);

try {
    $imageResult = $service->analyzeImage($tempPath, 'image/png');
    $statuses['image'] = [
        'status' => 'PASS',
        'detail' => 'Real Gemini image response received via inline_data',
        'model' => $imageResult['model'],
    ];
} catch (Throwable $exception) {
    error_log('SENTRIX AI diagnostics image failure: ' . $exception->getMessage());
    $statuses['image'] = ['status' => 'FAIL', 'detail' => 'Gemini image analysis request failed'];
}

try {
    $reply = $service->chat(
        'What immediate containment steps should we take?',
        'DEMO alert context: perimeter motion at the north gate. The observation is not proof of a real incident.'
    );
    $statuses['chat'] = [
        'status' => 'PASS',
        'detail' => 'Real Gemini chat response received',
        'response_preview' => substr(trim($reply), 0, 160),
    ];
} catch (Throwable $exception) {
    error_log('SENTRIX AI diagnostics chat failure: ' . $exception->getMessage());
    $statuses['chat'] = ['status' => 'FAIL', 'detail' => 'Gemini chat request failed'];
}

@unlink($tempPath);
aiDiagnosticRespond(200, ['success' => true, 'statuses' => $statuses]);
