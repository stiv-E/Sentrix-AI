<?php

declare(strict_types=1);

function sentrixVerifyDeviceRequest(
    PDO $pdo,
    int $deviceId,
    string $deviceToken,
    string $captureId,
    string $expectedPath,
    string $uploadedImagePath
): bool {
    if (!is_file($uploadedImagePath) || !is_readable($uploadedImagePath)) {
        return false;
    }

    $nonce = trim($_SERVER['HTTP_X_SENTRIX_REQUEST_NONCE'] ?? '');
    $providedImageHash = strtolower(trim($_SERVER['HTTP_X_SENTRIX_IMAGE_SHA256'] ?? ''));
    $providedSignature = strtolower(trim($_SERVER['HTTP_X_SENTRIX_REQUEST_SIGNATURE'] ?? ''));
    $requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    $imageHash = hash_file('sha256', $uploadedImagePath);
    if (
        !is_string($requestPath)
        || $requestPath !== $expectedPath
        || !preg_match('/^[a-f0-9]{32}$/D', $nonce)
        || !preg_match('/^[a-f0-9]{64}$/D', $providedImageHash)
        || !preg_match('/^[a-f0-9]{64}$/D', $providedSignature)
        || !is_string($imageHash)
        || !hash_equals($imageHash, $providedImageHash)
    ) {
        return false;
    }

    $message = "POST\n" . $expectedPath . "\n" . $captureId . "\n" . $nonce . "\n" . $imageHash;
    $expectedSignature = hash_hmac('sha256', $message, $deviceToken);
    if (!hash_equals($expectedSignature, $providedSignature)) {
        return false;
    }

    try {
        SentrixDatabase::prepare(
            $pdo,
            'INSERT INTO device_request_nonces (device_id, nonce) VALUES (?, ?)',
            [$deviceId, $nonce]
        );
    } catch (PDOException $exception) {
        if ($exception->getCode() === '23000') {
            return false;
        }
        throw $exception;
    }

    return true;
}
