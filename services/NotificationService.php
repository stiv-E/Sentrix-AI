<?php

declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'EvidenceLinks.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'WhatsAppCloudService.php';

function sentrixSendWhatsAppAlert(
    PDO $pdo,
    int $alertId,
    int $propertyId,
    int $eventImageId,
    string $title,
    string $severity,
    string $description
): string {
    $property = SentrixDatabase::fetchOne(
        $pdo,
        'SELECT name FROM properties WHERE id = ? AND deleted_at IS NULL',
        [$propertyId]
    );
    if ($property === null) {
        throw new RuntimeException('The alert property is unavailable.');
    }

    $recipients = SentrixDatabase::fetchAll(
        $pdo,
        "SELECT DISTINCT u.id, u.phone_number, us.whatsapp_minimum_severity
         FROM properties p
         INNER JOIN users u
            ON u.status = 'active' AND u.whatsapp_opt_in = 1 AND u.phone_number IS NOT NULL
         INNER JOIN user_settings us
            ON us.user_id = u.id AND us.whatsapp_notifications_enabled = 1
         LEFT JOIN property_members pm
            ON pm.property_id = p.id AND pm.user_id = u.id
         WHERE p.id = ?
            AND p.deleted_at IS NULL
            AND (
                p.owner_user_id = u.id
                OR pm.permission_level IN ('owner', 'manager', 'operator')
            )
         ORDER BY u.id
         LIMIT 50",
        [$propertyId]
    );

    $severityRank = ['informational' => 0, 'low' => 1, 'medium' => 2, 'high' => 3, 'critical' => 4];
    $eventRank = $severityRank[$severity] ?? 0;
    $recipients = array_values(array_filter(
        $recipients,
        static fn (array $recipient): bool =>
            $eventRank >= ($severityRank[$recipient['whatsapp_minimum_severity']] ?? 5)
    ));

    if (!$recipients) {
        SentrixDatabase::prepare(
            $pdo,
            "UPDATE alerts SET delivery_status = 'suppressed', updated_at = CURRENT_TIMESTAMP WHERE id = ?",
            [$alertId]
        );
        return 'suppressed';
    }

    $logs = [];
    foreach ($recipients as $recipient) {
        SentrixDatabase::prepare(
            $pdo,
            "INSERT INTO notification_logs
                (alert_id, recipient_user_id, channel, recipient_address, provider, status, attempt_count)
             VALUES (?, ?, 'whatsapp', ?, 'meta_whatsapp', 'queued', 0)
             ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)",
            [$alertId, (int) $recipient['id'], $recipient['phone_number']]
        );
        $logs[] = ['id' => (int) $pdo->lastInsertId(), 'recipient' => $recipient['phone_number']];
    }

    try {
        $evidenceUrl = sentrixCreateEvidenceUrl($eventImageId);
        $service = new WhatsAppCloudService();
    } catch (RuntimeException $exception) {
        error_log('SENTRIX WhatsApp configuration unavailable: ' . $exception->getMessage());
        foreach ($logs as $log) {
            SentrixDatabase::prepare(
                $pdo,
                "UPDATE notification_logs
                 SET status = 'failed', error_message = ?, attempt_count = attempt_count + 1,
                     updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?",
                ['WhatsApp configuration unavailable.', $log['id']]
            );
        }
        SentrixDatabase::prepare(
            $pdo,
            "UPDATE alerts SET delivery_status = 'failed', updated_at = CURRENT_TIMESTAMP WHERE id = ?",
            [$alertId]
        );
        return 'failed';
    }

    $successful = 0;
    foreach ($logs as $log) {
        try {
            $messageId = $service->sendEvidenceTemplate(
                (string) $log['recipient'],
                $title,
                $severity,
                (string) $property['name'],
                $description,
                $evidenceUrl
            );
            SentrixDatabase::prepare(
                $pdo,
                "UPDATE notification_logs
                 SET status = 'sent', provider_message_id = ?, error_message = NULL,
                     attempt_count = attempt_count + 1, sent_at = CURRENT_TIMESTAMP,
                     updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?",
                [$messageId, $log['id']]
            );
            $successful++;
        } catch (Throwable $exception) {
            error_log('SENTRIX WhatsApp delivery failed: ' . $exception->getMessage());
            SentrixDatabase::prepare(
                $pdo,
                "UPDATE notification_logs
                 SET status = 'failed', error_message = ?, attempt_count = attempt_count + 1,
                     updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?",
                ['WhatsApp delivery failed; check server logs and provider configuration.', $log['id']]
            );
        }
    }

    $status = $successful > 0 ? 'sent' : 'failed';
    SentrixDatabase::prepare(
        $pdo,
        'UPDATE alerts SET delivery_status = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?',
        [$status, $alertId]
    );

    return $status;
}
