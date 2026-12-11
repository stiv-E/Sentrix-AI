<?php

declare(strict_types=1);

final class SentrixDeviceRequestException extends RuntimeException
{
    public function __construct(
        string $message,
        private readonly int $httpStatus
    ) {
        parent::__construct($message);
    }

    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }
}

function sentrixDeviceRequestIsSecure(): bool
{
    if ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower((string) ($_SERVER['REQUEST_SCHEME'] ?? '')) === 'https'
    ) {
        return true;
    }

    function sentrixDeviceRequestIsLocal(): bool
    {
        return in_array((string) ($_SERVER['REMOTE_ADDR'] ?? ''), ['127.0.0.1', '::1'], true);
    }

    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $host = preg_replace('/:\d+$/', '', $host) ?? $host;
    $remoteAddress = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    if (
        in_array($host, ['localhost', '127.0.0.1'], true)
        && in_array($remoteAddress, ['127.0.0.1', '::1'], true)
    ) {
        return true;
    }

    $forwardedHttps = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    if (!$forwardedHttps || filter_var($remoteAddress, FILTER_VALIDATE_IP) === false) {
        return false;
    }

    return filter_var(
        $remoteAddress,
        FILTER_VALIDATE_IP,
        FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
    ) === false;
}

function sentrixDeviceHeartbeatTimeout(): int
{
    $timeout = filter_var(getenv('DEVICE_HEARTBEAT_TIMEOUT_SECONDS') ?: '180', FILTER_VALIDATE_INT);
    return $timeout === false ? 180 : max(60, min(3600, $timeout));
}

function sentrixRefreshDeviceStatuses(PDO $pdo): void
{
    $timeout = sentrixDeviceHeartbeatTimeout();
    SentrixDatabase::prepare(
        $pdo,
        "UPDATE devices
         SET connection_status = CASE
             WHEN last_seen_at IS NULL THEN 'unknown'
             WHEN last_seen_at < DATE_SUB(CURRENT_TIMESTAMP, INTERVAL {$timeout} SECOND) THEN 'offline'
             ELSE 'online'
         END
         WHERE device_type = 'camera' AND deleted_at IS NULL AND data_source = 'live' AND is_active = 1"
    );
}

function sentrixAuthenticateDeviceRequest(PDO $pdo, string $requestType, bool $simulated = false): array
{
    if (!in_array($requestType, ['heartbeat', 'event', 'image'], true)) {
        throw new LogicException('Unsupported device request type.');
    }
    if (!sentrixDeviceRequestIsSecure()) {
        throw new SentrixDeviceRequestException('HTTPS is required for device communication.', 426);
    }
    if ($simulated && (getenv('ALLOW_DEVICE_SIMULATOR') !== '1' || !sentrixDeviceRequestIsLocal())) {
        throw new SentrixDeviceRequestException('The local device simulator is disabled.', 403);
    }

    $deviceId = trim((string) ($_SERVER['HTTP_X_SENTRIX_DEVICE_ID'] ?? $_SERVER['HTTP_X_SENTRIX_DEVICE_KEY'] ?? ''));
    $token = trim((string) ($_SERVER['HTTP_X_SENTRIX_DEVICE_TOKEN'] ?? ''));
    $timestamp = filter_var($_SERVER['HTTP_X_SENTRIX_TIMESTAMP'] ?? null, FILTER_VALIDATE_INT);
    $nonce = trim((string) ($_SERVER['HTTP_X_SENTRIX_NONCE'] ?? ''));

    if ($deviceId === '' || $token === '') {
        throw new SentrixDeviceRequestException('Device credentials are invalid.', 401);
    }

    $device = SentrixDatabase::fetchOne(
        $pdo,
        "SELECT id, property_id, api_token_hash, is_active, firmware_version
         FROM devices
         WHERE external_device_key = ? AND device_type = 'camera'
            AND data_source = 'live' AND deleted_at IS NULL
         LIMIT 1",
        [$deviceId]
    );

    if (
        $device === null
        || (int) $device['is_active'] !== 1
        || !is_string($device['api_token_hash'])
        || !preg_match('/^[a-f0-9]{64}$/i', $token)
        || !hash_equals($device['api_token_hash'], hash('sha256', $token))
    ) {
        if ($device !== null) {
            sentrixRecordAuthenticationFailure($pdo, (int) $device['id'], $requestType);
        }
        throw new SentrixDeviceRequestException('Device credentials are invalid.', 401);
    }

    $nonceIsValid = preg_match('/^[a-f0-9]{32}$/i', $nonce) === 1;
    $timestampIsValid = $timestamp !== false
        && $timestamp !== null
        && abs(time() - (int) $timestamp) <= 300;
    if (!$nonceIsValid || !$timestampIsValid) {
        sentrixRecordDeviceCommunication(
            $pdo,
            (int) $device['id'],
            $requestType,
            bin2hex(random_bytes(16)),
            'rejected',
            400,
            'Request timestamp or nonce is invalid.'
        );
        throw new SentrixDeviceRequestException(
            'A current request timestamp and a unique 32-character hexadecimal nonce are required.',
            400
        );
    }

    $recentRequests = SentrixDatabase::fetchOne(
        $pdo,
        "SELECT COUNT(*) AS request_count
         FROM device_communications
         WHERE device_id = ? AND received_at >= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 1 MINUTE)
            AND outcome <> 'authentication_failed'",
        [(int) $device['id']]
    );
    if ((int) ($recentRequests['request_count'] ?? 0) >= 120) {
        sentrixRecordDeviceCommunication(
            $pdo,
            (int) $device['id'],
            $requestType,
            bin2hex(random_bytes(16)),
            'rate_limited',
            429,
            'Device request limit exceeded.'
        );
        throw new SentrixDeviceRequestException('Device request limit exceeded. Retry shortly.', 429);
    }

    try {
        $communicationId = sentrixRecordDeviceCommunication(
            $pdo,
            (int) $device['id'],
            $requestType,
            strtolower($nonce),
            'received',
            0,
            $simulated ? 'SIMULATION request received.' : null,
            (int) $timestamp,
            $simulated
        );
    } catch (PDOException $exception) {
        if ($exception->getCode() === '23000') {
            throw new SentrixDeviceRequestException('This request nonce has already been used.', 409);
        }
        throw $exception;
    }

    if (!$simulated) {
        SentrixDatabase::prepare(
            $pdo,
            "UPDATE devices
             SET last_seen_at = CURRENT_TIMESTAMP, connection_status = 'online',
                 updated_at = CURRENT_TIMESTAMP
             WHERE id = ?",
            [(int) $device['id']]
        );
    }

    return [
        'id' => (int) $device['id'],
        'property_id' => (int) $device['property_id'],
        'firmware_version' => $device['firmware_version'],
        'communication_id' => $communicationId,
        'simulated' => $simulated,
    ];
}

function sentrixRecordDeviceCommunication(
    PDO $pdo,
    int $deviceId,
    string $requestType,
    string $nonce,
    string $outcome,
    int $httpStatus,
    ?string $detail,
    ?int $requestTimestamp = null,
    bool $simulated = false
): int {
    $timestamp = $requestTimestamp !== null
        ? gmdate('Y-m-d H:i:s', $requestTimestamp)
        : gmdate('Y-m-d H:i:s');

    SentrixDatabase::prepare(
        $pdo,
        'INSERT INTO device_communications
            (device_id, request_type, request_nonce, request_timestamp, is_simulated, http_status, outcome, detail)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        [
            $deviceId,
            $requestType,
            $nonce,
            $timestamp,
            $simulated ? 1 : 0,
            max(0, min(599, $httpStatus)),
            $outcome,
            $detail === null ? null : substr($detail, 0, 255),
        ]
    );
    return (int) $pdo->lastInsertId();
}

function sentrixRecordAuthenticationFailure(PDO $pdo, int $deviceId, string $requestType): void
{
    $recentFailures = SentrixDatabase::fetchOne(
        $pdo,
        "SELECT COUNT(*) AS failure_count
         FROM device_communications
         WHERE device_id = ? AND outcome = 'authentication_failed'
            AND received_at >= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 5 MINUTE)",
        [$deviceId]
    );
    if ((int) ($recentFailures['failure_count'] ?? 0) >= 20) {
        return;
    }

    sentrixRecordDeviceCommunication(
        $pdo,
        $deviceId,
        $requestType,
        bin2hex(random_bytes(16)),
        'authentication_failed',
        401,
        'Device authentication failed.'
    );
}

function sentrixFinishDeviceCommunication(
    PDO $pdo,
    int $communicationId,
    string $outcome,
    int $httpStatus,
    ?string $detail = null
): void {
    SentrixDatabase::prepare(
        $pdo,
        "UPDATE device_communications
         SET outcome = ?, http_status = ?,
             detail = CASE WHEN is_simulated = 1
                 THEN CONCAT('SIMULATION: ', COALESCE(?, 'Request processed.'))
                 ELSE ? END
         WHERE id = ?",
        [$outcome, max(0, min(599, $httpStatus)), $detail, $detail, $communicationId]
    );
}

function sentrixValidateDeviceReadings(mixed $readings): ?string
{
    if ($readings === null || $readings === '') {
        return null;
    }
    if (is_string($readings)) {
        if (strlen($readings) > 4000) {
            throw new LengthException('Sensor readings exceed the allowed size.');
        }
        $readings = json_decode($readings, true);
    }
    if (!is_array($readings) || count($readings) > 20) {
        throw new InvalidArgumentException('Sensor readings must be a JSON object with at most 20 values.');
    }

    foreach ($readings as $key => $value) {
        if (
            !is_string($key)
            || strlen($key) > 50
            || !(is_string($value) || is_int($value) || is_float($value) || is_bool($value) || $value === null)
            || (is_string($value) && strlen($value) > 120)
            || (is_float($value) && !is_finite($value))
        ) {
            throw new InvalidArgumentException('Sensor readings contain an unsupported value.');
        }
    }

    $json = json_encode($readings, JSON_UNESCAPED_SLASHES);
    if ($json === false || strlen($json) > 4000) {
        throw new LengthException('Sensor readings exceed the allowed size.');
    }
    return $json;
}

function sentrixParseDeviceTimestamp(?string $value): ?string
{
    if ($value === null || trim($value) === '') {
        return null;
    }
    try {
        return (new DateTimeImmutable($value))
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d H:i:s');
    } catch (Exception $exception) {
        throw new InvalidArgumentException('The device timestamp is invalid.');
    }
}
