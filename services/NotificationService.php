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
    $event = SentrixDatabase::fetchOne(
        $pdo,
        "SELECT a.event_id, p.name AS property_name, p.timezone, e.event_type, e.occurred_at,
                d.name AS device_name, d.camera_location, ia.recommended_action
         FROM alerts a
         INNER JOIN properties p
            ON p.id = a.property_id AND p.deleted_at IS NULL AND p.data_source = 'live'
         LEFT JOIN events e ON e.id = a.event_id
         LEFT JOIN devices d ON d.id = e.device_id
         LEFT JOIN image_analyses ia ON ia.event_id = e.id
         WHERE a.id = ? AND a.property_id = ? AND a.event_id IS NOT NULL
            AND e.source <> 'demonstration'",
        [$alertId, $propertyId]
    );
    if ($event === null) {
        throw new RuntimeException('The security event is unavailable for notification.');
    }

    $recipients = SentrixDatabase::fetchAll(
        $pdo,
        "SELECT DISTINCT u.id, u.phone_number,
                us.whatsapp_minimum_severity, us.notification_preferences,
                nr.id AS property_preference_id, nr.enabled AS property_channel_enabled,
                nr.minimum_severity AS property_minimum_severity,
                nr.event_types AS property_event_types
         FROM properties p
         INNER JOIN users u
            ON u.status = 'active' AND u.deleted_at IS NULL
                AND u.whatsapp_opt_in = 1 AND u.phone_number IS NOT NULL
         INNER JOIN user_settings us ON us.user_id = u.id
         LEFT JOIN property_notification_recipients nr
            ON nr.property_id = p.id AND nr.user_id = u.id AND nr.channel = 'whatsapp'
         LEFT JOIN property_members pm
            ON pm.property_id = p.id AND pm.user_id = u.id AND pm.accepted_at IS NOT NULL
         WHERE p.id = ? AND p.deleted_at IS NULL AND p.data_source = 'live'
            AND (
                p.owner_user_id = u.id
                OR pm.permission_level IN ('owner', 'manager', 'operator')
            )
            AND (
                (nr.id IS NULL AND us.whatsapp_notifications_enabled = 1)
                OR (nr.id IS NOT NULL AND nr.enabled = 1)
            )
         ORDER BY u.id
         LIMIT 50",
        [$propertyId]
    );

    $severityRank = ['informational' => 0, 'low' => 1, 'medium' => 2, 'high' => 3, 'critical' => 4];
    $eventType = (string) ($event['event_type'] ?? '');
    $recipients = array_values(array_filter(
        $recipients,
        static function (array $recipient) use ($severity, $eventType, $severityRank): bool {
            $preferences = json_decode((string) ($recipient['notification_preferences'] ?? ''), true);
            $propertyEventTypes = json_decode((string) ($recipient['property_event_types'] ?? ''), true);
            $eventTypes = $recipient['property_preference_id'] !== null
                ? (is_array($propertyEventTypes) ? $propertyEventTypes : null)
                : (is_array($preferences) && is_array($preferences['event_types'] ?? null)
                    ? $preferences['event_types']
                    : null);
            $minimumSeverity = $recipient['property_preference_id'] !== null
                ? $recipient['property_minimum_severity']
                : $recipient['whatsapp_minimum_severity'];
            $eventRank = $severityRank[$severity] ?? 0;
            $minimumRank = $severityRank[$minimumSeverity] ?? 5;

            return $eventRank >= $minimumRank
                && (!is_array($eventTypes) || in_array($eventType, $eventTypes, true));
        }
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
        $inserted = SentrixDatabase::prepare(
            $pdo,
            "INSERT IGNORE INTO notification_logs
                (alert_id, event_id, recipient_user_id, channel, recipient_address, provider, status, attempt_count)
             VALUES (?, ?, ?, 'whatsapp', ?, 'meta_whatsapp', 'queued', 0)",
            [$alertId, $event['event_id'], (int) $recipient['id'], $recipient['phone_number']]
        )->rowCount();
        if ($inserted === 1) {
            $logs[] = [
                'id' => (int) $pdo->lastInsertId(),
                'recipient' => (string) $recipient['phone_number'],
            ];
        }
    }

    if (!$logs) {
        return 'duplicate';
    }

    try {
        $evidenceUrl = $eventImageId > 0 ? sentrixCreateEvidenceUrl($eventImageId) : '';
        $service = new WhatsAppCloudService();
    } catch (Throwable $exception) {
        $safeError = sentrixSafeNotificationError($exception);
        error_log('SENTRIX WhatsApp setup failed: ' . $safeError);
        foreach ($logs as $log) {
            SentrixDatabase::prepare(
                $pdo,
                "UPDATE notification_logs
                 SET status = 'failed', error_message = ?, attempt_count = attempt_count + 1,
                     updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?",
                [$safeError, $log['id']]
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
            $occurredAt = (string) ($event['occurred_at'] ?? '');
            if ($occurredAt !== '') {
                try {
                    $occurredAt = (new DateTimeImmutable($occurredAt, new DateTimeZone('UTC')))
                        ->setTimezone(new DateTimeZone((string) ($event['timezone'] ?: 'UTC')))
                        ->format('Y-m-d H:i T');
                } catch (Throwable) {
                    $occurredAt = 'Time unavailable';
                }
            } else {
                $occurredAt = 'Time unavailable';
            }
            $cameraName = (string) ($event['device_name'] ?? 'Unassigned device');
            $location = (string) ($event['camera_location'] ?? 'Location not configured');
            $whyItMatters = sprintf(
                'A configured %s severity rule matched the observed event; verify the evidence before responding.',
                $severity
            );
            $recommendedAction = (string) ($event['recommended_action'] ?? '');
            if ($recommendedAction === '') {
                $recommendedAction = sentrixRecommendedAction($severity);
            }

            $messageId = $service->sendEvidenceTemplate(
                $log['recipient'],
                $title,
                $severity,
                (string) $event['property_name'],
                $description,
                $evidenceUrl,
                $cameraName,
                $location,
                $occurredAt,
                $whyItMatters,
                $recommendedAction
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
            $safeError = sentrixSafeNotificationError($exception);
            error_log('SENTRIX WhatsApp delivery failed: ' . $safeError);
            SentrixDatabase::prepare(
                $pdo,
                "UPDATE notification_logs
                 SET status = 'failed', error_message = ?, attempt_count = attempt_count + 1,
                     updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?",
                [$safeError, $log['id']]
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

function sentrixSafeNotificationError(Throwable $exception): string
{
    $message = $exception->getMessage();
    $token = trim(getenv('WHATSAPP_ACCESS_TOKEN') ?: '');
    if ($token !== '') {
        $message = str_replace($token, '[redacted]', $message);
    }
    $message = preg_replace('/Bearer\s+\S+/i', 'Bearer [redacted]', $message) ?? 'WhatsApp delivery failed.';
    return mb_substr($message, 0, 1000);
}
