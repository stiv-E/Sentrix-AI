<?php

declare(strict_types=1);

function sentrixLoginThrottleKeys(string $email, string $ipAddress): array
{
    return [
        hash('sha256', 'email:' . strtolower(trim($email))),
        hash('sha256', 'ip:' . $ipAddress),
    ];
}

function sentrixLoginIsThrottled(PDO $pdo, array $keys): bool
{
    if (!$keys) {
        return false;
    }

    $placeholders = implode(',', array_fill(0, count($keys), '?'));
    $row = SentrixDatabase::fetchOne(
        $pdo,
        "SELECT 1 AS blocked FROM auth_login_attempts
         WHERE throttle_key IN ($placeholders) AND locked_until > CURRENT_TIMESTAMP
         LIMIT 1",
        $keys
    );
    return $row !== null;
}

function sentrixRecordLoginFailure(PDO $pdo, array $keys): void
{
    foreach ($keys as $index => $key) {
        $limit = $index === 0 ? 5 : 20;
        SentrixDatabase::prepare(
            $pdo,
            "INSERT INTO auth_login_attempts
                (throttle_key, failure_count, window_started_at, locked_until)
             VALUES (?, 1, CURRENT_TIMESTAMP, NULL)
             ON DUPLICATE KEY UPDATE
                locked_until = CASE
                    WHEN window_started_at < DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 15 MINUTE) THEN NULL
                    WHEN failure_count + 1 >= ? THEN DATE_ADD(CURRENT_TIMESTAMP, INTERVAL 15 MINUTE)
                    ELSE locked_until
                END,
                failure_count = CASE
                    WHEN window_started_at < DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 15 MINUTE) THEN 1
                    ELSE failure_count + 1
                END,
                window_started_at = CASE
                    WHEN window_started_at < DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 15 MINUTE) THEN CURRENT_TIMESTAMP
                    ELSE window_started_at
                END",
            [$key, $limit]
        );
    }
}

function sentrixClearLoginFailures(PDO $pdo, array $keys): void
{
    if (!$keys) {
        return;
    }

    $placeholders = implode(',', array_fill(0, count($keys), '?'));
    SentrixDatabase::prepare(
        $pdo,
        "DELETE FROM auth_login_attempts WHERE throttle_key IN ($placeholders)",
        $keys
    );
}
