<?php

declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'AuditLog.php';

/**
 * Record an operator's response to an alert. The caller must check permissions first.
 */
function sentrixReviewAlert(PDO $pdo, array $alert, string $reviewStatus, int $userId, array $auditDetails = []): void
{
    $pdo->beginTransaction();
    try {
        SentrixDatabase::prepare(
            $pdo,
            "UPDATE alerts
             SET review_status = ?, reviewed_by = ?,
                 acknowledged_at = CASE WHEN ? IN ('acknowledged', 'resolved', 'dismissed')
                     THEN COALESCE(acknowledged_at, CURRENT_TIMESTAMP) ELSE acknowledged_at END,
                 resolved_at = CASE WHEN ? IN ('resolved', 'dismissed')
                     THEN CURRENT_TIMESTAMP ELSE resolved_at END,
                 updated_at = CURRENT_TIMESTAMP
             WHERE id = ?",
            [$reviewStatus, $userId, $reviewStatus, $reviewStatus, (int) $alert['id']]
        );
        if ($alert['event_id'] !== null) {
            $eventStatus = $reviewStatus === 'acknowledged' ? 'reviewing' : $reviewStatus;
            SentrixDatabase::prepare(
                $pdo,
                'UPDATE events SET resolution_status = ?, reviewed_by = ?, reviewed_at = CURRENT_TIMESTAMP WHERE id = ?',
                [$eventStatus, $userId, (int) $alert['event_id']]
            );
        }
        sentrixWriteAuditLog(
            $pdo,
            $userId,
            (int) $alert['property_id'],
            'alert.' . $reviewStatus,
            'alert',
            (int) $alert['id'],
            $auditDetails
        );
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}
