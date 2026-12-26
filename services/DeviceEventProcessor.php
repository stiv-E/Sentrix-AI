<?php

declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'AiProviderService.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'SecurityAnalysis.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'BackgroundJobs.php';

function sentrixProcessDeviceImageJob(PDO $pdo, array $payload): void
{
    $analysisId = filter_var($payload['analysis_id'] ?? null, FILTER_VALIDATE_INT);
    if ($analysisId === false || $analysisId === null || $analysisId < 1) {
        throw new UnexpectedValueException('The image analysis job has an invalid ID.');
    }

    $analysisRow = SentrixDatabase::fetchOne(
        $pdo,
        "SELECT ia.id, ia.event_image_id, ia.device_id, ia.property_id, ia.request_id,
                ei.storage_path, ei.mime_type, ei.captured_at
         FROM image_analyses ia
         INNER JOIN event_images ei ON ei.id = ia.event_image_id
         WHERE ia.id = ? AND ia.status IN ('queued', 'processing')",
        [$analysisId]
    );
    if ($analysisRow === null) {
        return;
    }
    if (!is_file((string) $analysisRow['storage_path']) || !is_readable((string) $analysisRow['storage_path'])) {
        throw new RuntimeException('The queued image file is unavailable.');
    }

    SentrixDatabase::prepare(
        $pdo,
        "UPDATE image_analyses
         SET status = 'processing', started_at = COALESCE(started_at, CURRENT_TIMESTAMP),
             updated_at = CURRENT_TIMESTAMP
         WHERE id = ?",
        [$analysisId]
    );

    $result = AiProviderService::analyzeImage(
        (string) $analysisRow['storage_path'],
        (string) $analysisRow['mime_type']
    );
    $analysis = $result['analysis'];
    $category = sentrixClassifyImageAnalysis($analysis);
    $rule = SentrixDatabase::fetchOne(
        $pdo,
        'SELECT id, severity, whatsapp_enabled, telegram_enabled
         FROM alert_rules
         WHERE property_id = ? AND event_type = ? AND enabled = 1',
        [(int) $analysisRow['property_id'], $category]
    );
    $severity = $rule['severity'] ?? 'informational';
    $severityReason = sentrixSeverityReason($rule, $category);
    $recommendedAction = sentrixRecommendedAction($severity);
    $title = [
        'person_presence' => 'Person presence observed',
        'vehicle_presence' => 'Vehicle observed',
        'object_observed' => 'Object observed',
        'image_analysis' => 'Security image analyzed',
    ][$category] ?? 'Security image analyzed';
    $externalReference = (string) $analysisRow['request_id'];

    $pdo->beginTransaction();
    try {
        $event = SentrixDatabase::fetchOne(
            $pdo,
            'SELECT id FROM events WHERE external_reference = ?',
            [$externalReference]
        );
        if ($event === null) {
            SentrixDatabase::prepare(
                $pdo,
                "INSERT INTO events
                    (property_id, device_id, event_type, severity, source, external_reference,
                     title, description, ai_generated_summary, occurred_at, resolution_status)
                 VALUES (?, ?, ?, ?, 'physical_device', ?, ?, ?, ?, COALESCE(?, CURRENT_TIMESTAMP), 'unreviewed')",
                [
                    (int) $analysisRow['property_id'],
                    (int) $analysisRow['device_id'],
                    $category,
                    $severity,
                    $externalReference,
                    $title,
                    $analysis['description'],
                    $analysis['description'],
                    $analysisRow['captured_at'],
                ]
            );
            $eventId = (int) $pdo->lastInsertId();
        } else {
            $eventId = (int) $event['id'];
        }

        SentrixDatabase::prepare(
            $pdo,
            'UPDATE event_images SET event_id = ? WHERE id = ?',
            [$eventId, (int) $analysisRow['event_image_id']]
        );
        SentrixDatabase::prepare(
            $pdo,
            "UPDATE image_analyses
             SET event_id = ?, gemini_model = ?, detection_category = ?, description = ?, person_count = ?,
                 detected_objects = ?, observations = ?, confidence_values = ?, recommended_action = ?,
                 severity_reason = ?, status = 'completed', completed_at = CURRENT_TIMESTAMP,
                 processing_error = NULL, updated_at = CURRENT_TIMESTAMP
             WHERE id = ?",
            [
                $eventId,
                $result['model'],
                $category,
                $analysis['description'],
                $analysis['person_count'],
                json_encode($analysis['detected_objects'], JSON_UNESCAPED_SLASHES),
                json_encode($analysis['observations'], JSON_UNESCAPED_SLASHES),
                $analysis['confidence_values'] === null
                    ? null
                    : json_encode($analysis['confidence_values'], JSON_UNESCAPED_SLASHES),
                $recommendedAction,
                $severityReason,
                $analysisId,
            ]
        );

        if ($rule !== null) {
            SentrixDatabase::prepare(
                $pdo,
                "INSERT INTO alerts
                    (event_id, rule_id, property_id, severity, title, message, delivery_status, review_status)
                 VALUES (?, ?, ?, ?, ?, ?, 'pending', 'unreviewed')
                 ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)",
                [
                    $eventId,
                    (int) $rule['id'],
                    (int) $analysisRow['property_id'],
                    $severity,
                    $title,
                    $analysis['description'],
                ]
            );
            $alertId = (int) $pdo->lastInsertId();
            sentrixEnqueueBackgroundJob(
                $pdo,
                'dispatch_alert',
                ['alert_id' => $alertId],
                'alert:' . $alertId
            );
        }
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function sentrixProcessManualImageJob(PDO $pdo, array $payload): void
{
    $analysisId = filter_var($payload['analysis_id'] ?? null, FILTER_VALIDATE_INT);
    if ($analysisId === false || $analysisId === null || $analysisId < 1) {
        throw new UnexpectedValueException('The manual image job has an invalid ID.');
    }

    $analysisRow = SentrixDatabase::fetchOne(
        $pdo,
        "SELECT ia.id, ia.event_image_id, ei.storage_path, ei.mime_type
         FROM image_analyses ia
         INNER JOIN event_images ei ON ei.id = ia.event_image_id
         WHERE ia.id = ? AND ia.status IN ('queued', 'processing') AND ia.requested_by IS NOT NULL",
        [(int) $analysisId]
    );
    if ($analysisRow === null) {
        return;
    }
    if (!is_file((string) $analysisRow['storage_path']) || !is_readable((string) $analysisRow['storage_path'])) {
        throw new RuntimeException('The queued image file is unavailable.');
    }

    SentrixDatabase::prepare(
        $pdo,
        "UPDATE image_analyses
         SET status = 'processing', started_at = COALESCE(started_at, CURRENT_TIMESTAMP),
             updated_at = CURRENT_TIMESTAMP
         WHERE id = ?",
        [(int) $analysisId]
    );
    $result = AiProviderService::analyzeImage(
        (string) $analysisRow['storage_path'],
        (string) $analysisRow['mime_type']
    );
    $analysis = $result['analysis'];
    $category = sentrixClassifyImageAnalysis($analysis);
    SentrixDatabase::prepare(
        $pdo,
        "UPDATE image_analyses
         SET status = 'completed', gemini_model = ?, detection_category = ?, description = ?,
             person_count = ?, detected_objects = ?, observations = ?, confidence_values = NULL,
             recommended_action = ?, severity_reason = ?, processing_error = NULL,
             completed_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP
         WHERE id = ?",
        [
            $result['model'],
            $category,
            $analysis['description'],
            $analysis['person_count'],
            json_encode($analysis['detected_objects'], JSON_UNESCAPED_SLASHES),
            json_encode($analysis['observations'], JSON_UNESCAPED_SLASHES),
            sentrixRecommendedAction('informational'),
            'Manual image analysis does not apply an alert rule or classify a verified incident.',
            (int) $analysisId,
        ]
    );
}

function sentrixDispatchAlertJob(PDO $pdo, array $payload): void
{
    $alertId = filter_var($payload['alert_id'] ?? null, FILTER_VALIDATE_INT);
    if ($alertId === false || $alertId === null || $alertId < 1) {
        throw new UnexpectedValueException('The alert dispatch job has an invalid ID.');
    }

    $alert = SentrixDatabase::fetchOne(
        $pdo,
        "SELECT a.id, a.property_id, a.title, a.severity, a.message,
                r.whatsapp_enabled, r.telegram_enabled, ei.id AS image_id
         FROM alerts a
         LEFT JOIN alert_rules r ON r.id = a.rule_id
         LEFT JOIN events e ON e.id = a.event_id
         LEFT JOIN event_images ei ON ei.event_id = e.id
         WHERE a.id = ?
         ORDER BY ei.id
         LIMIT 1",
        [(int) $alertId]
    );
    if ($alert === null) {
        return;
    }

    $enabled = false;
    $deliveryFailed = false;
    if ((int) ($alert['whatsapp_enabled'] ?? 0) === 1) {
        $enabled = true;
        $status = sentrixSendWhatsAppAlert(
            $pdo,
            (int) $alertId,
            (int) $alert['property_id'],
            $alert['image_id'] === null ? null : (int) $alert['image_id'],
            (string) $alert['title'],
            (string) $alert['severity'],
            (string) ($alert['message'] ?? '')
        );
        $deliveryFailed = $deliveryFailed || $status === 'failed';
    }
    if ((int) ($alert['telegram_enabled'] ?? 0) === 1) {
        $enabled = true;
        $status = sentrixSendTelegramAlert(
            $pdo,
            (int) $alertId,
            (int) $alert['property_id'],
            $alert['image_id'] === null ? null : (int) $alert['image_id'],
            (string) $alert['title'],
            (string) $alert['severity'],
            (string) ($alert['message'] ?? '')
        );
        $deliveryFailed = $deliveryFailed || $status === 'failed';
    }

    if (!$enabled) {
        SentrixDatabase::prepare(
            $pdo,
            "UPDATE alerts SET delivery_status = 'suppressed', updated_at = CURRENT_TIMESTAMP WHERE id = ?",
            [(int) $alertId]
        );
    }
    if ($deliveryFailed) {
        throw new RuntimeException('One or more alert notification deliveries failed.');
    }
}
