<?php
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'AuditLog.php';

$alerts = [];
$rules = [];
$manageableProperties = [];
$queryFailed = false;
$actionMessage = '';
$actionFailed = false;
$selectedPropertyId = filter_var($_GET['property_id'] ?? null, FILTER_VALIDATE_INT);
$eventTypes = [
    'person_presence' => 'Person presence observed',
    'vehicle_presence' => 'Vehicle observed',
    'object_observed' => 'Object observed',
    'image_analysis' => 'Any analyzed image',
<<<<<<< HEAD
    'unknown_face' => 'Unrecognized face (manual verification required)',
    'restricted_area_loitering' => 'DEMO · Restricted-area loitering',
    'face_obscuration' => 'DEMO · Face covering or facial obstruction',
    'camera_tampering' => 'DEMO · Camera obstruction or tampering',
=======
    'motion_detected' => 'Device motion event',
    'manual_capture' => 'Device manual capture event',
    'sensor_event' => 'Device sensor event',
    'restricted_area_entry' => 'Restricted-area entry (not currently generated)',
    'restricted_area_loitering' => 'Prolonged presence (not currently generated)',
    'after_hours_activity' => 'After-hours activity (not currently generated)',
    'face_obscuration' => 'Face obscuration observation (not currently generated)',
    'camera_tampering' => 'Camera tampering (not currently generated)',
    'camera_offline' => 'Camera offline (not currently generated)',
    'ai_analysis_failure' => 'Critical AI-analysis failure (not currently generated)',
>>>>>>> 4995e56bb80db870515be02cca58c1b7839b9f46
];
$severityLevels = ['informational', 'low', 'medium', 'high', 'critical'];

try {
    $manageableProperties = sentrixManagedProperties($pdo, $currentUser);
} catch (PDOException $exception) {
    error_log('SENTRIX alert rule properties query failed: ' . $exception->getMessage());
    $queryFailed = true;
}
$eventSource = sentrixOperationalEventCondition('e');
$selectedPropertyFilter = '';
$selectedPropertyParameters = [];
if (
    $selectedPropertyId !== false
    && $selectedPropertyId !== null
    && $selectedPropertyId > 0
    && sentrixCanReviewProperty($pdo, $currentUser, (int) $selectedPropertyId)
) {
    $selectedPropertyFilter = ' AND p.id = ?';
    $selectedPropertyParameters[] = (int) $selectedPropertyId;
} else {
    $selectedPropertyId = null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$queryFailed) {
    if (!sentrixVerifyCsrfToken($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        $actionMessage = 'Your request expired. Refresh the page and try again.';
        $actionFailed = true;
    } elseif (($_POST['action'] ?? '') === 'save_rule') {
        $propertyId = filter_var($_POST['property_id'] ?? null, FILTER_VALIDATE_INT);
        $eventType = (string) ($_POST['event_type'] ?? '');
        $severity = (string) ($_POST['severity'] ?? '');
        if (
            $propertyId === false
            || $propertyId === null
            || !sentrixCanManageProperty($pdo, $currentUser, (int) $propertyId)
        ) {
            http_response_code(403);
            $actionMessage = 'You cannot change rules for that property.';
            $actionFailed = true;
        } elseif (!isset($eventTypes[$eventType]) || !in_array($severity, $severityLevels, true)) {
            http_response_code(422);
            $actionMessage = 'Choose a supported event category and severity.';
            $actionFailed = true;
        } else {
            try {
                SentrixDatabase::prepare(
                    $pdo,
                    'INSERT INTO alert_rules
                        (property_id, created_by, event_type, severity, enabled, whatsapp_enabled, telegram_enabled)
                     VALUES (?, ?, ?, ?, 1, ?, ?)
                     ON DUPLICATE KEY UPDATE severity = VALUES(severity),
                        enabled = 1, whatsapp_enabled = VALUES(whatsapp_enabled),
                        telegram_enabled = VALUES(telegram_enabled),
                        updated_at = CURRENT_TIMESTAMP',
                    [
                        (int) $propertyId,
                        (int) $currentUser['id'],
                        $eventType,
                        $severity,
                        isset($_POST['whatsapp_enabled']) ? 1 : 0,
                        isset($_POST['telegram_enabled']) ? 1 : 0,
                    ]
                );
                $actionMessage = 'The alert rule has been saved.';
            } catch (PDOException $exception) {
                error_log('SENTRIX alert rule update failed: ' . $exception->getMessage());
                $actionMessage = 'The rule could not be saved. Check the latest database migration.';
                $actionFailed = true;
            }
        }
    } elseif (($_POST['action'] ?? '') === 'toggle_rule') {
        $ruleId = filter_var($_POST['rule_id'] ?? null, FILTER_VALIDATE_INT);
        try {
            $rule = $ruleId ? SentrixDatabase::fetchOne($pdo, 'SELECT id, property_id FROM alert_rules WHERE id = ?', [(int) $ruleId]) : null;
            if ($rule === null || !sentrixCanManageProperty($pdo, $currentUser, (int) $rule['property_id'])) {
                http_response_code(403);
                $actionMessage = 'You cannot change that alert rule.';
                $actionFailed = true;
            } else {
                SentrixDatabase::prepare(
                    $pdo,
                    'UPDATE alert_rules SET enabled = IF(enabled = 1, 0, 1), updated_at = CURRENT_TIMESTAMP WHERE id = ?',
                    [(int) $rule['id']]
                );
                sentrixWriteAuditLog(
                    $pdo,
                    (int) $currentUser['id'],
                    (int) $rule['property_id'],
                    'alert_rule.toggled',
                    'alert_rule',
                    (int) $rule['id']
                );
                $actionMessage = 'The alert rule status has been updated.';
            }
        } catch (PDOException $exception) {
            error_log('SENTRIX alert rule status update failed: ' . $exception->getMessage());
            $actionMessage = 'The rule status could not be updated.';
            $actionFailed = true;
        }
    } elseif (($_POST['action'] ?? '') === 'review_alert') {
        $alertId = filter_var($_POST['alert_id'] ?? null, FILTER_VALIDATE_INT);
        $reviewStatus = (string) ($_POST['review_status'] ?? '');
        $reviewStatuses = ['acknowledged', 'resolved', 'dismissed'];
        try {
            $alert = $alertId ? SentrixDatabase::fetchOne(
                $pdo,
                "SELECT a.id, a.event_id, a.property_id
                 FROM alerts a
                 LEFT JOIN events e ON e.id = a.event_id
                 WHERE a.id = ? AND (a.event_id IS NULL OR {$eventSource})",
                [(int) $alertId]
            ) : null;

            if (
                $alert === null
                || !in_array($reviewStatus, $reviewStatuses, true)
                || !sentrixCanReviewProperty($pdo, $currentUser, (int) $alert['property_id'])
            ) {
                http_response_code(403);
                $actionMessage = 'You cannot update that alert.';
                $actionFailed = true;
            } else {
                $pdo->beginTransaction();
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
                    [
                        $reviewStatus,
                        (int) $currentUser['id'],
                        $reviewStatus,
                        $reviewStatus,
                        (int) $alert['id'],
                    ]
                );
                if ($alert['event_id'] !== null) {
                    $eventStatus = $reviewStatus === 'acknowledged' ? 'reviewing' : $reviewStatus;
                    SentrixDatabase::prepare(
                        $pdo,
                        'UPDATE events SET resolution_status = ?, reviewed_by = ?, reviewed_at = CURRENT_TIMESTAMP WHERE id = ?',
                        [$eventStatus, (int) $currentUser['id'], (int) $alert['event_id']]
                    );
                }
                sentrixWriteAuditLog(
                    $pdo,
                    (int) $currentUser['id'],
                    (int) $alert['property_id'],
                    'alert.' . $reviewStatus,
                    'alert',
                    (int) $alert['id']
                );
                $pdo->commit();
                $actionMessage = 'The alert response has been recorded.';
            }
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('SENTRIX alert review update failed: ' . $exception->getMessage());
            $actionMessage = 'The alert response could not be saved.';
            $actionFailed = true;
        }
    }
}

try {
    [$propertyScope, $propertyParameters] = sentrixPropertyScope($currentUser);
    $rules = SentrixDatabase::fetchAll(
        $pdo,
        "SELECT ar.id, ar.event_type, ar.severity, ar.enabled, ar.whatsapp_enabled, ar.telegram_enabled,
                p.id AS property_id, p.name AS property_name
         FROM alert_rules ar
         INNER JOIN properties p ON p.id = ar.property_id
         WHERE p.deleted_at IS NULL AND {$propertyScope}{$selectedPropertyFilter}
         ORDER BY p.name, ar.event_type",
        array_merge($propertyParameters, $selectedPropertyParameters)
    );
    $alerts = SentrixDatabase::fetchAll(
        $pdo,
        "        SELECT a.id, a.event_id, a.property_id, a.title, a.message, a.severity,
               e.external_reference,
                a.delivery_status, a.review_status, a.created_at, p.name AS property_name
         FROM alerts a
         INNER JOIN properties p ON p.id = a.property_id
         LEFT JOIN events e ON e.id = a.event_id
         WHERE p.deleted_at IS NULL
            AND (a.event_id IS NULL OR {$eventSource})
            AND {$propertyScope}{$selectedPropertyFilter}
         ORDER BY a.created_at DESC
         LIMIT 100",
        array_merge($propertyParameters, $selectedPropertyParameters)
    );
} catch (PDOException $exception) {
    error_log('SENTRIX alerts query failed: ' . $exception->getMessage());
    $queryFailed = true;
}
$alertSeverityClasses = ['critical' => 'critical', 'high' => 'critical', 'medium' => 'warning', 'low' => '', 'informational' => 'online'];
$alertCounts = ['unreviewed' => 0, 'acknowledged' => 0, 'critical' => 0];
foreach ($alerts as $alertSummary) {
    if (isset($alertCounts[$alertSummary['review_status']])) {
        $alertCounts[$alertSummary['review_status']]++;
    }
    if (in_array($alertSummary['severity'], ['critical', 'high'], true)) {
        $alertCounts['critical']++;
    }
}
?>
<div class="page-header"><div><h1>Alerts</h1><p>Configure evidence-based alert rules and review notification records.</p></div></div>
<?php if ($actionMessage !== ''): ?><div class="card panel <?= $actionFailed ? 'auth-error' : '' ?>" role="status"><?= htmlspecialchars($actionMessage, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
<?php if ($manageableProperties): ?>
    <section class="card panel">
        <div class="panel-header"><h2>Configure an alert rule</h2></div>
        <p class="rule-guidance">Rules apply only when a live event source reports the matching type. Current image analysis reports person, vehicle, object, or image observations; unsupported future categories are clearly marked. Person presence is not wrongdoing, and no identity or intent is inferred.</p>
        <form method="post" action="?page=alerts" class="device-registration-form">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(sentrixCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="save_rule">
            <label class="field"><span>Property</span><select name="property_id" required><option value="">Select a property</option><?php foreach ($manageableProperties as $property): ?><option value="<?= (int) $property['id'] ?>"><?= htmlspecialchars($property['name'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></label>
            <label class="field"><span>Detection category</span><select name="event_type" required><?php foreach ($eventTypes as $eventType => $label): ?><option value="<?= htmlspecialchars($eventType, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></label>
            <label class="field"><span>Severity</span><select name="severity" required><?php foreach ($severityLevels as $severity): ?><option value="<?= htmlspecialchars($severity, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(ucfirst($severity), ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></label>
<<<<<<< HEAD
            <label class="preference-check"><input type="checkbox" name="whatsapp_enabled" value="1"><span>Send WhatsApp template with evidence link</span></label>
            <label class="preference-check"><input type="checkbox" name="telegram_enabled" value="1"><span>Send Telegram alert</span></label>
=======
            <label class="preference-check"><input type="checkbox" name="whatsapp_enabled" value="1"><span>Enable WhatsApp template notification for this event type</span></label>
>>>>>>> 4995e56bb80db870515be02cca58c1b7839b9f46
            <button class="button primary" type="submit">Save rule</button>
        </form>
    </section>
<?php endif; ?>
<section class="card panel alert-property-filter">
    <form method="get" action="index.php" class="toolbar">
        <input type="hidden" name="page" value="alerts">
        <label class="field"><span>Property view</span><select name="property_id">
            <option value="">All authorized properties</option>
            <?php foreach ($manageableProperties as $property): ?>
                <option value="<?= (int) $property['id'] ?>" <?= (int) $selectedPropertyId === (int) $property['id'] ? 'selected' : '' ?>><?= htmlspecialchars($property['name'], ENT_QUOTES, 'UTF-8') ?></option>
            <?php endforeach; ?>
        </select></label>
        <button class="button secondary" type="submit">Apply filter</button>
    </form>
</section>
<?php if ($queryFailed): ?>
    <div class="card panel"><span class="eyebrow">Data unavailable</span><h2>Alert records could not be loaded</h2><p>Check that the latest database migrations are applied and review the application error log.</p></div>
<?php else: ?>
    <div class="metric-grid alert-metrics">
        <article class="card metric-card"><div class="metric-card-top"><span>Awaiting review</span><span class="status-pill warning">Unreviewed</span></div><strong class="metric-value"><?= (int) $alertCounts['unreviewed'] ?></strong><span class="metric-meta">Require operator attention</span></article>
        <article class="card metric-card"><div class="metric-card-top"><span>Acknowledged</span><span class="status-pill online">In progress</span></div><strong class="metric-value"><?= (int) $alertCounts['acknowledged'] ?></strong><span class="metric-meta">Assigned for follow-up</span></article>
        <article class="card metric-card"><div class="metric-card-top"><span>High priority</span><span class="status-pill critical">High / critical</span></div><strong class="metric-value"><?= (int) $alertCounts['critical'] ?></strong><span class="metric-meta">Across the current alert list</span></article>
    </div>
    <section class="card panel" style="margin-top:16px">
        <div class="panel-header"><h2>Configured rules</h2></div>
        <?php if (!$rules): ?><p class="empty-state">No alert rules are configured. New detections will be recorded as informational events only.</p><?php else: ?>
            <div class="card table-wrap"><table class="data-table"><thead><tr><th>Property</th><th>Detection</th><th>Severity</th><th>WhatsApp</th><th>Telegram</th><th>Status</th><th></th></tr></thead><tbody>
            <?php foreach ($rules as $rule): ?>
                <tr>
                    <td><?= htmlspecialchars($rule['property_name'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td><?= htmlspecialchars($eventTypes[$rule['event_type']] ?? $rule['event_type'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td><span class="status-pill <?= $alertSeverityClasses[$rule['severity']] ?? '' ?>"><?= htmlspecialchars(ucfirst($rule['severity']), ENT_QUOTES, 'UTF-8') ?></span></td>
                    <td><?= (int) $rule['whatsapp_enabled'] === 1 ? 'Enabled' : 'Off' ?></td>
                    <td><?= (int) $rule['telegram_enabled'] === 1 ? 'Enabled' : 'Off' ?></td>
                    <td><?= (int) $rule['enabled'] === 1 ? 'Active' : 'Paused' ?></td>
                    <td><form method="post" action="?page=alerts"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars(sentrixCsrfToken(), ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="action" value="toggle_rule"><input type="hidden" name="rule_id" value="<?= (int) $rule['id'] ?>"><button class="text-button" type="submit"><?= (int) $rule['enabled'] === 1 ? 'Pause' : 'Activate' ?></button></form></td>
                </tr>
            <?php endforeach; ?>
            </tbody></table></div>
        <?php endif; ?>
    </section>
    <section class="card panel" style="margin-top:16px">
        <div class="panel-header"><h2>Recent alerts</h2></div>
        <?php if (!$alerts): ?><p class="empty-state">No alerts have been created for your properties.</p><?php else: ?>
            <div class="card table-wrap"><table class="data-table"><thead><tr><th>Alert</th><th>Property</th><th>Severity</th><th>Delivery</th><th>Review</th><th>Created</th><th>Response</th></tr></thead><tbody>
            <?php foreach ($alerts as $alert): ?>
                <tr>
                    <td><strong><?= htmlspecialchars($alert['title'], ENT_QUOTES, 'UTF-8') ?></strong><?php if (sentrixIsBaselineEvent($alert)): ?> <span class="status-pill warning">Baseline</span><?php endif; ?><?php if ($alert['message']): ?><br><small><?= htmlspecialchars($alert['message'], ENT_QUOTES, 'UTF-8') ?></small><?php endif; ?></td>
                    <td><?= htmlspecialchars($alert['property_name'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td><span class="status-pill <?= $alertSeverityClasses[$alert['severity']] ?? '' ?>"><?= htmlspecialchars(ucfirst($alert['severity']), ENT_QUOTES, 'UTF-8') ?></span></td>
                    <td><?= htmlspecialchars(ucfirst($alert['delivery_status']), ENT_QUOTES, 'UTF-8') ?></td>
                    <td><?= htmlspecialchars(ucfirst($alert['review_status']), ENT_QUOTES, 'UTF-8') ?></td>
                    <td><?= htmlspecialchars(date('M j, Y g:i A', strtotime($alert['created_at'])), ENT_QUOTES, 'UTF-8') ?></td>
                    <td>
                        <?php if (
                            in_array($currentUser['role'], ['owner', 'system_admin', 'admin', 'operator'], true)
                            && !in_array($alert['review_status'], ['resolved', 'dismissed'], true)
                        ): ?>
                            <form method="post" action="?page=alerts" class="inline-response-form">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(sentrixCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="action" value="review_alert">
                                <input type="hidden" name="alert_id" value="<?= (int) $alert['id'] ?>">
                                <select name="review_status" aria-label="Alert response"><option value="acknowledged">Acknowledge</option><option value="resolved">Resolve</option><option value="dismissed">Dismiss</option></select>
                                <button class="text-button" type="submit">Record</button>
                            </form>
                            <button class="text-button analyst-alert-button" type="button" data-analyst-alert-id="<?= (int) $alert['id'] ?>">Ask analyst</button>
                        <?php else: ?><button class="text-button analyst-alert-button" type="button" data-analyst-alert-id="<?= (int) $alert['id'] ?>">Ask analyst</button><?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody></table></div>
        <?php endif; ?>
    </section>
    <?php include __DIR__ . DIRECTORY_SEPARATOR . 'partials' . DIRECTORY_SEPARATOR . 'analyst_chat.php'; ?>
<?php endif; ?>
