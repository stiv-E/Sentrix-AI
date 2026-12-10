<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'auth.php';
sentrixStartSession();

function demoResetRespond(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    demoResetRespond(405, ['success' => false, 'error' => 'Method not allowed']);
}

try {
    $pdo = sentrixDatabase();
} catch (Throwable $exception) {
    demoResetRespond(503, ['success' => false, 'error' => 'Database unavailable']);
}
$currentUser = sentrixAuthenticatedUser($pdo);
if ($currentUser === null) {
    demoResetRespond(401, ['success' => false, 'error' => 'Sign in is required']);
}
if (!sentrixVerifyCsrfToken($_POST['csrf_token'] ?? null)) {
    demoResetRespond(400, ['success' => false, 'error' => 'Invalid request token']);
}
if (!sentrixCanManageUsers($currentUser)) {
    demoResetRespond(403, ['success' => false, 'error' => 'Owner access is required']);
}

try {
    $pdo->beginTransaction();

    $propertyRows = SentrixDatabase::fetchAll(
        $pdo,
        "SELECT id FROM properties
         WHERE data_source = 'simulation'
            AND (name LIKE 'DEMO %' OR name LIKE 'DEMO · %')",
    );

    foreach ($propertyRows as $property) {
        $propertyId = (int) $property['id'];
        SentrixDatabase::prepare(
            $pdo,
            "DELETE FROM alerts
             WHERE property_id = ?",
            [$propertyId]
        );
        SentrixDatabase::prepare(
            $pdo,
            "DELETE FROM events
             WHERE property_id = ? AND source = 'demonstration'",
            [$propertyId]
        );
        SentrixDatabase::prepare(
            $pdo,
            "DELETE FROM devices
             WHERE property_id = ? AND data_source = 'simulation'",
            [$propertyId]
        );
        SentrixDatabase::prepare(
            $pdo,
            "DELETE FROM properties
             WHERE id = ? AND data_source = 'simulation'",
            [$propertyId]
        );
    }

    $pdo->commit();
    demoResetRespond(200, [
        'success' => true,
        'removed_demo_properties' => count($propertyRows),
        'message' => 'DEMO records were removed. Real security records were not changed.',
    ]);
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('SENTRIX demo reset failed: ' . $exception->getMessage());
    demoResetRespond(500, ['success' => false, 'error' => 'DEMO records could not be reset']);
}
