<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'auth.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'GeminiService.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'AnalystTools.php';
sentrixStartSession();

function analystRespond(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    analystRespond(405, ['success' => false, 'error' => 'Method not allowed.']);
}

try {
    $pdo = sentrixDatabase();
} catch (Throwable $exception) {
    error_log('SENTRIX analyst chat database connection failed: ' . $exception->getMessage());
    analystRespond(503, ['success' => false, 'error' => 'Analyst chat is temporarily unavailable.']);
}

$currentUser = sentrixAuthenticatedUser($pdo);
if ($currentUser === null) {
    analystRespond(401, ['success' => false, 'error' => 'Sign in is required.']);
}
if (!sentrixVerifyCsrfToken($_POST['csrf_token'] ?? null)) {
    analystRespond(400, ['success' => false, 'error' => 'Your request token is invalid. Refresh and try again.']);
}

$message = trim((string) ($_POST['message'] ?? ''));
$context = trim((string) ($_POST['context'] ?? ''));
$alertIdValue = trim((string) ($_POST['alert_id'] ?? ''));
$alertId = $alertIdValue === '' ? null : filter_var($alertIdValue, FILTER_VALIDATE_INT);
if ($message === '' || strlen($message) > 2000 || strlen($context) > 5000) {
    analystRespond(422, ['success' => false, 'error' => 'Enter a question up to 2,000 characters and provide a shorter incident context.']);
}
if ($alertIdValue !== '' && ($alertId === false || $alertId === null || $alertId <= 0)) {
    analystRespond(422, ['success' => false, 'error' => 'The selected alert is invalid.']);
}

$history = [];
$historyJson = (string) ($_POST['history'] ?? '[]');
$decodedHistory = json_decode($historyJson, true);
if (!is_array($decodedHistory) || count($decodedHistory) > 10) {
    analystRespond(422, ['success' => false, 'error' => 'The conversation could not be continued. Start a new conversation and try again.']);
}
$historyLength = 0;
foreach ($decodedHistory as $turn) {
    $role = is_array($turn) ? ($turn['role'] ?? null) : null;
    $maxLength = $role === 'assistant' ? 5000 : 2000;
    if (
        !is_array($turn)
        || !in_array($role, ['user', 'assistant'], true)
        || !is_string($turn['content'] ?? null)
        || strlen($turn['content']) > $maxLength
    ) {
        analystRespond(422, ['success' => false, 'error' => 'The conversation contains an invalid message.']);
    }
    $historyLength += strlen($turn['content']);
    if ($historyLength > 15000) {
        analystRespond(422, ['success' => false, 'error' => 'The conversation is too long. Start a new conversation and try again.']);
    }
    $history[] = ['role' => $role, 'content' => $turn['content']];
}

try {
    $requestTimes = $_SESSION['analyst_chat_requests'] ?? [];
    $requestTimes = is_array($requestTimes)
        ? array_values(array_filter($requestTimes, static fn ($time): bool => is_int($time) && $time > time() - 60))
        : [];
    if (count($requestTimes) >= 12) {
        analystRespond(429, ['success' => false, 'error' => 'Chat is temporarily rate-limited. Wait a minute before sending another message.']);
    }
    $requestTimes[] = time();
    $_SESSION['analyst_chat_requests'] = $requestTimes;

    if ($alertId !== null) {
        [$propertyScope, $propertyParameters] = sentrixPropertyScope($currentUser);
        $alert = SentrixDatabase::fetchOne(
            $pdo,
            "SELECT a.title, a.message, a.severity, a.review_status, a.created_at,
                    p.name AS property_name, e.description AS event_description,
                    e.occurred_at, d.name AS device_name
             FROM alerts a
             INNER JOIN properties p ON p.id = a.property_id
             LEFT JOIN events e ON e.id = a.event_id
             LEFT JOIN devices d ON d.id = e.device_id
             WHERE a.id = ? AND p.deleted_at IS NULL
                AND (a.event_id IS NULL OR e.source <> 'demonstration')
                AND {$propertyScope}",
            array_merge([(int) $alertId], $propertyParameters)
        );
        if ($alert === null) {
            analystRespond(404, ['success' => false, 'error' => 'That alert is unavailable in your authorized properties.']);
        }

        $contextParts = [
            'Alert: ' . $alert['title'],
            'Property: ' . $alert['property_name'],
            'Severity: ' . $alert['severity'],
            'Review status: ' . $alert['review_status'],
            'Created: ' . $alert['created_at'],
            'Device: ' . ($alert['device_name'] ?? 'Not linked'),
            'Alert details: ' . ($alert['message'] ?? ''),
            'Event observation: ' . ($alert['event_description'] ?? 'No linked event description.'),
            'Event time: ' . ($alert['occurred_at'] ?? 'Not available'),
        ];
        if ($context !== '') {
            $contextParts[] = 'Additional operator-provided image context: ' . $context;
        }
        $context = implode("\n", $contextParts);
    }

    $tools = new SentrixAnalystTools($pdo, $currentUser);
    $reply = (new GeminiService())->chat(
        $message,
        $context,
        $history,
        SentrixAnalystTools::declarations(),
        [$tools, 'execute']
    );
    analystRespond(200, ['success' => true, 'reply' => $reply, 'pending_action' => $tools->pendingAction()]);
} catch (Throwable $exception) {
    error_log('SENTRIX analyst chat failed: ' . $exception->getMessage());
    $message = $exception instanceof RuntimeException
        && str_contains($exception->getMessage(), 'credentials')
        ? 'Gemini credentials are not configured.'
        : 'Analyst chat could not complete the request.';
    analystRespond(502, ['success' => false, 'error' => $message]);
}
