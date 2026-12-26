<?php

declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'EvidenceLinks.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'WhatsAppCloudService.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'TelegramBotService.php';

function sentrixUpdateAlertDeliveryStatus(PDO $pdo, int $alertId): string
{
    $delivery = SentrixDatabase::fetchOne(
        $pdo,
        "SELECT SUM(status IN ('sent', 'delivered')) AS successful,
                SUM(status = 'failed') AS failed,
                SUM(status = 'queued') AS queued
         FROM notification_logs
         WHERE alert_id = ?",
        [$alertId]
    );
    $successful = (int) ($delivery['successful'] ?? 0);
    $failed = (int) ($delivery['failed'] ?? 0);
    $queued = (int) ($delivery['queued'] ?? 0);
    $status = $successful > 0
        ? 'sent'
        : ($failed > 0 ? 'failed' : ($queued > 0 ? 'pending' : 'suppressed'));

    SentrixDatabase::prepare(
        $pdo,
        'UPDATE alerts SET delivery_status = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?',
        [$status, $alertId]
    );

    return $status;
}

function sentrixSendWhatsAppAlert(
    PDO $pdo,
    int $alertId,
    int $propertyId,
    ?int $eventImageId,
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
        sentrixUpdateAlertDeliveryStatus($pdo, $alertId);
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
        $logId = (int) $pdo->lastInsertId();
        $existingLog = SentrixDatabase::fetchOne(
            $pdo,
            'SELECT status FROM notification_logs WHERE id = ?',
            [$logId]
        );
        if (in_array($existingLog['status'] ?? '', ['sent', 'delivered'], true)) {
            continue;
        }
        SentrixDatabase::prepare(
            $pdo,
            "UPDATE notification_logs SET status = 'queued', error_message = NULL WHERE id = ?",
            [$logId]
        );
        $logs[] = ['id' => $logId, 'recipient' => $recipient['phone_number']];
    }
    if (!$logs) {
        sentrixUpdateAlertDeliveryStatus($pdo, $alertId);
        return 'sent';
    }

    try {
        $service = new WhatsAppCloudService();
        $evidenceUrl = $eventImageId === null ? null : sentrixCreateEvidenceUrl($eventImageId);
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
        sentrixUpdateAlertDeliveryStatus($pdo, $alertId);
        return 'failed';
    }

    $successful = 0;
    $failed = 0;
    foreach ($logs as $log) {
        try {
            $messageId = $eventImageId === null
                ? $service->sendFaceAlertTemplate(
                    (string) $log['recipient'],
                    $title,
                    $severity,
                    (string) $property['name'],
                    $description
                )
                : $service->sendEvidenceTemplate(
                    (string) $log['recipient'],
                    $title,
                    $severity,
                    (string) $property['name'],
                    $description,
                    (string) $evidenceUrl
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
            $failed++;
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

    $status = $failed > 0 || $successful === 0 ? 'failed' : 'sent';
    sentrixUpdateAlertDeliveryStatus($pdo, $alertId);

    return $status;
}

function sentrixSendTelegramAlert(
    PDO $pdo,
    int $alertId,
    int $propertyId,
    ?int $eventImageId,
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
        "SELECT DISTINCT u.id, u.telegram_chat_id, us.telegram_minimum_severity
         FROM properties p
         INNER JOIN users u
            ON u.status = 'active' AND u.telegram_opt_in = 1 AND u.telegram_chat_id IS NOT NULL
         INNER JOIN user_settings us
            ON us.user_id = u.id AND us.telegram_notifications_enabled = 1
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
            $eventRank >= ($severityRank[$recipient['telegram_minimum_severity']] ?? 5)
    ));

    if (!$recipients) {
        sentrixUpdateAlertDeliveryStatus($pdo, $alertId);
        return 'suppressed';
    }

    $logs = [];
    foreach ($recipients as $recipient) {
        SentrixDatabase::prepare(
            $pdo,
            "INSERT INTO notification_logs
                (alert_id, recipient_user_id, channel, recipient_address, provider, status, attempt_count)
             VALUES (?, ?, 'telegram', ?, 'telegram_bot_api', 'queued', 0)
             ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)",
            [$alertId, (int) $recipient['id'], $recipient['telegram_chat_id']]
        );
        $logId = (int) $pdo->lastInsertId();
        $existingLog = SentrixDatabase::fetchOne(
            $pdo,
            'SELECT status FROM notification_logs WHERE id = ?',
            [$logId]
        );
        if (in_array($existingLog['status'] ?? '', ['sent', 'delivered'], true)) {
            continue;
        }
        SentrixDatabase::prepare(
            $pdo,
            "UPDATE notification_logs SET status = 'queued', error_message = NULL WHERE id = ?",
            [$logId]
        );
        $logs[] = ['id' => $logId, 'recipient' => $recipient['telegram_chat_id']];
    }
    if (!$logs) {
        sentrixUpdateAlertDeliveryStatus($pdo, $alertId);
        return 'sent';
    }

    try {
        $service = new TelegramBotService();
        $evidenceUrl = $eventImageId === null ? null : sentrixCreateEvidenceUrl($eventImageId);
    } catch (RuntimeException $exception) {
        error_log('SENTRIX Telegram configuration unavailable: ' . $exception->getMessage());
        foreach ($logs as $log) {
            SentrixDatabase::prepare(
                $pdo,
                "UPDATE notification_logs
                 SET status = 'failed', error_message = ?, attempt_count = attempt_count + 1,
                     updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?",
                ['Telegram configuration unavailable.', $log['id']]
            );
        }
        sentrixUpdateAlertDeliveryStatus($pdo, $alertId);
        return 'failed';
    }

    $successful = 0;
    $failed = 0;
    foreach ($logs as $log) {
        try {
            $message = "Sentrix security alert\n"
                . $title . "\n"
                . 'Severity: ' . ucfirst($severity) . "\n"
                . 'Property: ' . $property['name'] . "\n\n"
                . $description;
            $messageId = $service->sendAlert(
                (string) $log['recipient'],
                $message,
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
            $failed++;
            error_log('SENTRIX Telegram delivery failed: ' . $exception->getMessage());
            SentrixDatabase::prepare(
                $pdo,
                "UPDATE notification_logs
                 SET status = 'failed', error_message = ?, attempt_count = attempt_count + 1,
                     updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?",
                ['Telegram delivery failed; check server logs and bot configuration.', $log['id']]
            );
        }
    }

    $status = $failed > 0 || $successful === 0 ? 'failed' : 'sent';
    sentrixUpdateAlertDeliveryStatus($pdo, $alertId);

    return $status;
}
