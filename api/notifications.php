<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'auth.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'Database.php';

function sentrixNotificationsRespond(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sentrixNotificationsRespond(405, ['success' => false, 'error' => 'Method not allowed']);
}

$afterValue = $_GET['after'] ?? '0';
$after = filter_var($afterValue, FILTER_VALIDATE_INT);
if ($after === false || $after < 0) {
    sentrixNotificationsRespond(400, ['success' => false, 'error' => 'The alert cursor is invalid']);
}

try {
    $pdo = sentrixDatabase();
} catch (RuntimeException $exception) {
    error_log('SENTRIX live notification database connection failed: ' . $exception->getMessage());
    sentrixNotificationsRespond(503, ['success' => false, 'error' => 'Notifications are temporarily unavailable']);
}

$currentUser = sentrixAuthenticatedUser($pdo);
if ($currentUser === null) {
    sentrixNotificationsRespond(401, ['success' => false, 'error' => 'Sign in is required']);
}

try {
    [$propertyScope, $propertyParameters] = sentrixPropertyScope($currentUser);
    $where = "p.deleted_at IS NULL
        AND (a.event_id IS NULL OR e.source <> 'demonstration')
        AND {$propertyScope}";
    $summary = SentrixDatabase::fetchOne(
        $pdo,
        "SELECT
            COALESCE(MAX(a.id), 0) AS latest_id,
            COALESCE(SUM(CASE WHEN a.review_status = 'unreviewed' THEN 1 ELSE 0 END), 0) AS unread_count
         FROM alerts a
         INNER JOIN properties p ON p.id = a.property_id
         LEFT JOIN events e ON e.id = a.event_id
         WHERE {$where}",
        $propertyParameters
    ) ?? ['latest_id' => 0, 'unread_count' => 0];

    $notifications = SentrixDatabase::fetchAll(
        $pdo,
        "SELECT a.id, a.title, a.severity, a.created_at, p.name AS property_name
         FROM alerts a
         INNER JOIN properties p ON p.id = a.property_id
         LEFT JOIN events e ON e.id = a.event_id
         WHERE a.review_status = 'unreviewed' AND {$where}
         ORDER BY a.id DESC
         LIMIT 5",
        $propertyParameters
    );

    $newAlerts = SentrixDatabase::fetchAll(
        $pdo,
        "SELECT a.id, a.title, a.severity, a.created_at,
                p.name AS property_name, e.event_type
         FROM alerts a
         INNER JOIN properties p ON p.id = a.property_id
         LEFT JOIN events e ON e.id = a.event_id
         WHERE a.id > ? AND {$where}
         ORDER BY a.id DESC
         LIMIT 20",
        array_merge([$after], $propertyParameters)
    );

    $formatAlerts = static function (array $alerts): array {
        return array_map(
            static fn (array $alert): array => [
                'id' => (int) $alert['id'],
                'title' => (string) $alert['title'],
                'severity' => (string) $alert['severity'],
                'created_at' => date('M j, g:i A', strtotime((string) $alert['created_at'])),
                'property_name' => (string) $alert['property_name'],
            ],
            $alerts
        );
    };

    $newAlertPayload = array_map(
        static fn (array $alert): array => [
            'id' => (int) $alert['id'],
            'title' => (string) $alert['title'],
            'severity' => (string) $alert['severity'],
            'created_at' => date('M j, g:i A', strtotime((string) $alert['created_at'])),
            'property_name' => (string) $alert['property_name'],
            'event_type' => $alert['event_type'] === null ? null : (string) $alert['event_type'],
        ],
        $newAlerts
    );

    sentrixNotificationsRespond(200, [
        'success' => true,
        'latest_id' => (int) $summary['latest_id'],
        'unread_count' => (int) $summary['unread_count'],
        'notifications' => $formatAlerts($notifications),
        'new_alerts' => $newAlertPayload,
    ]);
} catch (PDOException $exception) {
    error_log('SENTRIX live notifications query failed: ' . $exception->getMessage());
    sentrixNotificationsRespond(503, ['success' => false, 'error' => 'Notifications are temporarily unavailable']);
}
