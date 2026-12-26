<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'auth.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'AiProviderService.php';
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
        $context = implode("\n", $contextParts);
    }

    $contextParts = [];
    if ($alertId !== null && $context !== '') {
        $contextParts[] = 'Selected alert or image-analysis context from the server: ' . $context;
    }

    $userProvidedContext = trim((string) ($_POST['context'] ?? ''));
    if ($userProvidedContext !== '') {
        $contextParts[] = 'Unverified browser-provided image context; not validated as a database record: '
            . $userProvidedContext;
    }

    [$propertyScope, $propertyParameters] = sentrixPropertyScope($currentUser, 'p');
    $recentEvents = SentrixDatabase::fetchAll(
        $pdo,
        "SELECT e.event_type, e.severity, e.title, e.description, e.occurred_at,
                p.name AS property_name, d.name AS device_name
         FROM events e
         INNER JOIN properties p ON p.id = e.property_id
         LEFT JOIN devices d ON d.id = e.device_id
         WHERE p.deleted_at IS NULL AND e.source <> 'demonstration'
            AND {$propertyScope}
         ORDER BY e.occurred_at DESC
         LIMIT 10",
        $propertyParameters
    );
    $devices = SentrixDatabase::fetchAll(
        $pdo,
        "SELECT d.name, d.camera_location, d.connection_status, d.last_seen_at,
                p.name AS property_name
         FROM devices d
         INNER JOIN properties p ON p.id = d.property_id
         WHERE d.deleted_at IS NULL AND p.deleted_at IS NULL
            AND {$propertyScope}
         ORDER BY d.name
         LIMIT 20",
        $propertyParameters
    );

    $databaseContext = ['Authorized database context retrieved for this response; records may be stale.'];
    if ($recentEvents) {
        $databaseContext[] = 'Recent recorded events (latest 10):';
        foreach ($recentEvents as $event) {
            $databaseContext[] = sprintf(
                '- %s | %s | %s | %s | %s | %s | %s',
                $event['occurred_at'],
                $event['severity'],
                $event['event_type'],
                $event['property_name'],
                $event['device_name'] ?? 'No linked device',
                $event['title'],
                $event['description'] ?? 'No event description recorded.'
            );
        }
    } else {
        $databaseContext[] = 'No recent non-DEMO events were returned for authorized properties.';
    }
    if ($devices) {
        $databaseContext[] = 'Authorized camera/device status (latest stored values):';
        foreach ($devices as $device) {
            $databaseContext[] = sprintf(
                '- %s | %s | %s | status: %s | last seen: %s',
                $device['property_name'],
                $device['name'],
                $device['camera_location'] ?? 'Location not configured',
                $device['connection_status'],
                $device['last_seen_at'] ?? 'Never recorded'
            );
        }
    } else {
        $databaseContext[] = 'No authorized device records were returned.';
    }
    $contextParts[] = implode("\n", $databaseContext);
    $context = implode("\n\n", $contextParts);

    $result = AiProviderService::chat($message, $context, $history);
    $reply = $result['reply'];
    analystRespond(200, ['success' => true, 'reply' => $reply]);
} catch (Throwable $exception) {
<<<<<<< HEAD
    error_log('SENTRIX analyst chat failed (' . get_class($exception) . ').');
    analystRespond(502, ['success' => false, 'error' => 'Analyst chat could not complete the request.']);
=======
    error_log('SENTRIX analyst chat failed: ' . $exception->getMessage());
    $payload = ['success' => false, 'error' => 'Analyst chat could not complete the request.'];
    if ($exception instanceof GroqApiException) {
        $payload['provider'] = 'Groq';
        $payload['http_status'] = $exception->getHttpStatus();
        $payload['api_error'] = $exception->getSafeProviderError();
        $payload['error'] = $exception->getMessage();
    }
    analystRespond(502, $payload);
>>>>>>> 4995e56bb80db870515be02cca58c1b7839b9f46
}
