<?php

declare(strict_types=1);

function sentrixEnqueueBackgroundJob(PDO $pdo, string $type, array $payload, string $dedupeKey): int
{
    $encodedPayload = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    SentrixDatabase::prepare(
        $pdo,
        "INSERT INTO background_jobs (job_type, payload, dedupe_key, status)
         VALUES (?, ?, ?, 'queued')
         ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)",
        [$type, $encodedPayload, $dedupeKey]
    );
    return (int) $pdo->lastInsertId();
}

function sentrixClaimBackgroundJob(PDO $pdo): ?array
{
    $pdo->beginTransaction();
    try {
        SentrixDatabase::prepare(
            $pdo,
            "UPDATE background_jobs
             SET status = 'failed', locked_at = NULL,
                 last_error = 'Worker lease expired after the final attempt.'
             WHERE status = 'running'
                AND locked_at < DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 10 MINUTE)
                AND attempts >= max_attempts"
        );
        $job = SentrixDatabase::fetchOne(
            $pdo,
            "SELECT id, job_type, payload, attempts, max_attempts
             FROM background_jobs
             WHERE (status = 'queued' AND available_at <= CURRENT_TIMESTAMP)
                OR (status = 'running'
                    AND locked_at < DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 10 MINUTE)
                    AND attempts < max_attempts)
             ORDER BY available_at, id
             LIMIT 1
             FOR UPDATE"
        );
        if ($job === null) {
            $pdo->commit();
            return null;
        }

        SentrixDatabase::prepare(
            $pdo,
            "UPDATE background_jobs
             SET status = 'running', attempts = attempts + 1,
                 locked_at = CURRENT_TIMESTAMP
             WHERE id = ?",
            [(int) $job['id']]
        );
        $pdo->commit();
        $payload = json_decode((string) $job['payload'], true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($payload)) {
            throw new UnexpectedValueException('The queued job payload is invalid.');
        }
        $job['payload'] = $payload;
        $job['attempts'] = (int) $job['attempts'] + 1;
        $job['max_attempts'] = (int) $job['max_attempts'];
        return $job;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function sentrixCompleteBackgroundJob(PDO $pdo, int $jobId): void
{
    SentrixDatabase::prepare(
        $pdo,
        "UPDATE background_jobs
         SET status = 'completed', completed_at = CURRENT_TIMESTAMP,
             locked_at = NULL, last_error = NULL
         WHERE id = ? AND status = 'running'",
        [$jobId]
    );
}

function sentrixCleanupDeviceRequestNonces(PDO $pdo): void
{
    SentrixDatabase::prepare(
        $pdo,
        'DELETE FROM device_request_nonces WHERE created_at < DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 1 DAY)'
    );
}

function sentrixFailBackgroundJob(PDO $pdo, array $job, Throwable $exception): bool
{
    $attempts = (int) $job['attempts'];
    $maxAttempts = (int) $job['max_attempts'];
    $message = 'Background job failed with ' . get_class($exception) . '.';
    if ($attempts >= $maxAttempts) {
        SentrixDatabase::prepare(
            $pdo,
            "UPDATE background_jobs
             SET status = 'failed', locked_at = NULL, last_error = ?
             WHERE id = ?",
            [$message, (int) $job['id']]
        );
        return true;
    }

    $delaySeconds = min(900, 15 * (2 ** max(0, $attempts - 1)));
    SentrixDatabase::prepare(
        $pdo,
        "UPDATE background_jobs
         SET status = 'queued', locked_at = NULL, last_error = ?,
             available_at = DATE_ADD(CURRENT_TIMESTAMP, INTERVAL ? SECOND)
         WHERE id = ?",
        [$message, $delaySeconds, (int) $job['id']]
    );
    return false;
}
