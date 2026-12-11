<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'auth.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'WhatsAppCloudService.php';
sentrixStartSession();

function sentrixWhatsAppRespond(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    sentrixWhatsAppRespond(405, ['success' => false, 'error' => 'Method not allowed.']);
}

try {
    $pdo = sentrixDatabase();
} catch (Throwable $exception) {
    error_log('SENTRIX WhatsApp diagnostic database connection failed: ' . $exception->getMessage());
    sentrixWhatsAppRespond(503, ['success' => false, 'error' => 'WhatsApp diagnostics are unavailable.']);
}

$currentUser = sentrixAuthenticatedUser($pdo);
if ($currentUser === null || !sentrixCanManageUsers($currentUser)) {
    sentrixWhatsAppRespond(403, ['success' => false, 'error' => 'Administrator access is required.']);
}
if (!sentrixVerifyCsrfToken($_POST['csrf_token'] ?? null)) {
    sentrixWhatsAppRespond(400, ['success' => false, 'error' => 'Your request token is invalid. Refresh and try again.']);
}

$action = (string) ($_POST['action'] ?? '');
if (!in_array($action, ['validate', 'send_test'], true)) {
    sentrixWhatsAppRespond(422, ['success' => false, 'error' => 'Choose a supported diagnostic action.']);
}
try {
    $configuration = WhatsAppCloudService::environmentStatus();
    if (!$configuration['valid']) {
        sentrixWhatsAppRespond(422, [
            'success' => false,
            'status' => 'BLOCKED',
            'error' => 'Required WhatsApp configuration is missing or invalid.',
            'missing' => $configuration['missing'],
        ]);
    }

    $service = new WhatsAppCloudService();
    if ($action === 'validate') {
        $response = $service->validateConnectivity();
        sentrixWhatsAppRespond(200, [
            'success' => true,
            'status' => 'PASS',
            'alerts_ready' => $configuration['alert_template_valid'],
            'missing_alert_settings' => $configuration['alert_template_missing'],
            'message' => 'Meta accepted the authenticated phone-number connectivity check.',
            'verified_name' => is_string($response['verified_name'] ?? null)
                ? $response['verified_name']
                : null,
        ]);
    }

    $lastTest = $_SESSION['whatsapp_test_sent_at'] ?? null;
    if (is_int($lastTest) && $lastTest > time() - 60) {
        sentrixWhatsAppRespond(429, ['success' => false, 'error' => 'A test message was submitted recently. Wait one minute before trying again.']);
    }
    $_SESSION['whatsapp_test_sent_at'] = time();
    $messageId = $service->sendConfiguredHelloWorld();
    sentrixWhatsAppRespond(200, [
        'success' => true,
        'status' => 'PASS',
        'accepted' => true,
        'message_id' => $messageId,
        'message' => 'Meta accepted the hello_world template. This response does not confirm final delivery.',
    ]);
} catch (WhatsAppCloudException $exception) {
    $status = $exception->getHttpStatus();
    error_log('SENTRIX WhatsApp diagnostic failed: HTTP ' . $status);
    sentrixWhatsAppRespond(502, [
        'success' => false,
        'status' => 'FAIL',
        'error' => $exception->getMessage(),
        'http_status' => $status,
        'provider_code' => $exception->getProviderCode(),
    ]);
} catch (Throwable $exception) {
    error_log('SENTRIX WhatsApp diagnostic failed with an unexpected error.');
    sentrixWhatsAppRespond(502, [
        'success' => false,
        'status' => 'FAIL',
        'error' => 'The WhatsApp diagnostic could not complete.',
    ]);
}
