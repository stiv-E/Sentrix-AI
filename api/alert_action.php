<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'auth.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'AlertReview.php';
sentrixStartSession();

function actionRespond(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    actionRespond(405, ['success' => false, 'error' => 'Method not allowed.']);
}

try {
    $pdo = sentrixDatabase();
    $currentUser = sentrixAuthenticatedUser($pdo);
    if ($currentUser === null) {
        actionRespond(401, ['success' => false, 'error' => 'Sign in is required.']);
    }
    if (!sentrixVerifyCsrfToken($_POST['csrf_token'] ?? null)) {
        actionRespond(400, ['success' => false, 'error' => 'Your request expired. Refresh and try again.']);
    }

    $alertId = filter_var($_POST['alert_id'] ?? null, FILTER_VALIDATE_INT);
    $status = (string) ($_POST['status'] ?? '');
    $alert = $alertId ? SentrixDatabase::fetchOne(
        $pdo,
        "SELECT a.id, a.event_id, a.property_id
         FROM alerts a
         LEFT JOIN events e ON e.id = a.event_id
         WHERE a.id = ? AND (a.event_id IS NULL OR e.source <> 'demonstration')",
        [(int) $alertId]
    ) : null;

    if (
        $alert === null
        || !in_array($status, ['acknowledged', 'resolved'], true)
        || !sentrixCanReviewProperty($pdo, $currentUser, (int) $alert['property_id'])
    ) {
        actionRespond(403, ['success' => false, 'error' => 'You cannot update that alert.']);
    }

    sentrixReviewAlert($pdo, $alert, $status, (int) $currentUser['id'], ['via' => 'ai_analyst']);
    actionRespond(200, ['success' => true, 'message' => 'Alert #' . $alert['id'] . ' marked as ' . $status . '.']);
} catch (Throwable $exception) {
    error_log('SENTRIX analyst alert action failed: ' . $exception->getMessage());
    actionRespond(500, ['success' => false, 'error' => 'The alert could not be updated.']);
}
