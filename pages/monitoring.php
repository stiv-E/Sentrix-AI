<?php
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'DeviceCommunication.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'NotificationService.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'AuditLog.php';

$cameras = [];
$queryFailed = false;
$actionMessage = '';
$actionFailed = false;
$heartbeatTimeout = sentrixDeviceHeartbeatTimeout();
$sectors = ['Gate & Perimeter', 'Loading Bay', 'Reception', 'Courtyard'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['acknowledge', 'escalate'], true)) {
    $action = (string) $_POST['action'];
    $eventId = filter_var($_POST['event_id'] ?? null, FILTER_VALIDATE_INT);
    if (!sentrixVerifyCsrfToken($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        $actionMessage = 'Your request expired. Refresh and try again.';
        $actionFailed = true;
    } elseif ($eventId === false || $eventId === null || $eventId < 1) {
        http_response_code(422);
        $actionMessage = 'Select an event before taking action.';
        $actionFailed = true;
    } else {
        try {
            $event = SentrixDatabase::fetchOne(
                $pdo,
                "SELECT e.id, e.property_id, e.source, e.external_reference, e.title, e.severity,
                        e.description, p.data_source, a.id AS alert_id,
                        (SELECT ei.id
                         FROM event_images ei
                         WHERE ei.event_id = e.id AND ei.device_id = e.device_id
                         ORDER BY ei.created_at DESC, ei.id DESC LIMIT 1) AS image_id
                 FROM events e
                 INNER JOIN properties p ON p.id = e.property_id
                 LEFT JOIN alerts a ON a.id = (
                    SELECT latest_alert.id FROM alerts latest_alert
                    WHERE latest_alert.event_id = e.id
                    ORDER BY latest_alert.created_at DESC, latest_alert.id DESC LIMIT 1
                 )
                 WHERE e.id = ? AND p.deleted_at IS NULL AND p.data_source = 'live'",
                [(int) $eventId]
            );
            if ($event === null || !sentrixCanReviewProperty($pdo, $currentUser, (int) $event['property_id'])) {
                http_response_code(403);
                throw new InvalidArgumentException('You are not authorized to review this event.');
            }

            if ($action === 'acknowledge') {
                $pdo->beginTransaction();
                SentrixDatabase::prepare(
                    $pdo,
                    "UPDATE events
                     SET resolution_status = 'reviewing', reviewed_by = ?, reviewed_at = CURRENT_TIMESTAMP
                     WHERE id = ?",
                    [(int) $currentUser['id'], (int) $eventId]
                );
                if ($event['alert_id'] !== null) {
                    SentrixDatabase::prepare(
                        $pdo,
                        "UPDATE alerts SET review_status = 'acknowledged', reviewed_by = ?,
                            acknowledged_at = COALESCE(acknowledged_at, CURRENT_TIMESTAMP),
                            updated_at = CURRENT_TIMESTAMP WHERE id = ?",
                        [(int) $currentUser['id'], (int) $event['alert_id']]
                    );
                }
                sentrixWriteAuditLog(
                    $pdo,
                    (int) $currentUser['id'],
                    (int) $event['property_id'],
                    'event.acknowledged',
                    'event',
                    (int) $eventId
                );
                $pdo->commit();
                $actionMessage = 'Event acknowledged.';
            } elseif ($event['source'] === 'physical_device' && $event['data_source'] === 'live' && $event['alert_id'] !== null) {
                $deliveryStatus = sentrixSendWhatsAppAlert(
                    $pdo,
                    (int) $event['alert_id'],
                    (int) $event['property_id'],
                    (int) ($event['image_id'] ?? 0),
                    (string) $event['title'],
                    (string) $event['severity'],
                    (string) ($event['description'] ?? '')
                );
                $actionMessage = match ($deliveryStatus) {
                    'sent' => 'Meta accepted the WhatsApp alert. Final delivery is not confirmed here.',
                    'duplicate' => 'This event already has a WhatsApp delivery attempt.',
                    'suppressed' => 'No authorized, opted-in recipient matches this event.',
                    default => 'WhatsApp escalation failed. Check the delivery log and provider configuration.',
                };
                $actionFailed = $deliveryStatus === 'failed';
            } else {
                $actionMessage = 'Only an actual live-device event with an alert can be escalated. Baseline records are never sent.';
                $actionFailed = true;
            }
        } catch (InvalidArgumentException $exception) {
            $actionMessage = $exception->getMessage();
            $actionFailed = true;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('SENTRIX monitoring action failed: ' . $exception->getMessage());
            $actionMessage = 'The event action could not be completed. Check the application error log.';
            $actionFailed = true;
        }
    }
}

try {
    sentrixRefreshDeviceStatuses($pdo);
    $properties = sentrixManagedProperties($pdo, $currentUser);
    [$propertyScope, $propertyParameters] = sentrixPropertyScope($currentUser);
    $deviceSource = sentrixOperationalDeviceCondition('d');
    $eventSource = sentrixOperationalEventCondition('latest_event');
    $requestedPropertyId = filter_var($_GET['property_id'] ?? null, FILTER_VALIDATE_INT);
    $propertyFilter = '';
    $queryParameters = $propertyParameters;
    if ($requestedPropertyId !== false && $requestedPropertyId !== null && $requestedPropertyId > 0) {
        $propertyFilter = ' AND p.id = ?';
        $queryParameters[] = (int) $requestedPropertyId;
    }
    $cameras = SentrixDatabase::fetchAll(
        $pdo,
        "SELECT d.id, d.name, d.model, d.data_source, d.connection_status, d.last_seen_at,
                d.stream_url, d.camera_location, d.external_device_key,
                p.id AS property_id, p.name AS property_name,
                ms.armed AS property_armed,
                hb.sensor_readings AS latest_readings, hb.received_at AS heartbeat_received_at,
                ei.id AS latest_image_id, ei.captured_at AS latest_image_captured_at,
                ei.created_at AS latest_image_received_at,
                latest_event.id AS latest_event_id, latest_event.title AS latest_event_title,
                latest_event.severity AS latest_event_severity,
                latest_event.description AS latest_event_description,
                latest_event.occurred_at AS latest_event_at,
                latest_event.ai_generated_summary AS latest_ai_note,
                latest_event.external_reference AS latest_event_reference,
                latest_alert.id AS latest_alert_id
         FROM devices d
         INNER JOIN properties p ON p.id = d.property_id
         LEFT JOIN property_monitoring_settings ms ON ms.property_id = p.id
         LEFT JOIN device_heartbeats hb ON hb.id = (
            SELECT latest_heartbeat.id FROM device_heartbeats latest_heartbeat
            WHERE latest_heartbeat.device_id = d.id
            ORDER BY latest_heartbeat.received_at DESC, latest_heartbeat.id DESC LIMIT 1
         )
         LEFT JOIN event_images ei ON ei.id = (
            SELECT latest_image.id
            FROM event_images latest_image
            WHERE latest_image.device_id = d.id
                AND EXISTS (
                    SELECT 1 FROM events image_event
                    WHERE image_event.id = latest_image.event_id
                        AND image_event.source = 'physical_device'
                )
            ORDER BY latest_image.created_at DESC, latest_image.id DESC LIMIT 1
         )
         LEFT JOIN events latest_event ON latest_event.id = (
            SELECT latest_event.id FROM events latest_event
            WHERE latest_event.device_id = d.id AND {$eventSource}
            ORDER BY latest_event.occurred_at DESC, latest_event.id DESC LIMIT 1
         )
         LEFT JOIN alerts latest_alert ON latest_alert.id = (
            SELECT event_alert.id FROM alerts event_alert
            WHERE event_alert.event_id = latest_event.id
            ORDER BY event_alert.created_at DESC, event_alert.id DESC LIMIT 1
         )
         WHERE d.device_type = 'camera' AND d.deleted_at IS NULL AND d.is_active = 1
            AND {$deviceSource} AND p.deleted_at IS NULL AND {$propertyScope}{$propertyFilter}
         ORDER BY p.name, d.camera_location, d.name",
        $queryParameters
    );
} catch (PDOException $exception) {
    error_log('SENTRIX monitoring query failed: ' . $exception->getMessage());
    $queryFailed = true;
}
<<<<<<< HEAD
$captures = [];
$capturesLoadFailed = false;
try {
    [$capturePropertyScope, $capturePropertyParameters] = sentrixPropertyScope($currentUser);
    $captures = SentrixDatabase::fetchAll(
        $pdo,
        "SELECT ei.id, ei.captured_at, ei.created_at, d.name AS device_name,
                p.name AS property_name
         FROM event_images ei
         INNER JOIN devices d ON d.id = ei.device_id
         INNER JOIN properties p ON p.id = d.property_id
         WHERE d.device_type = 'camera' AND d.deleted_at IS NULL AND d.data_source = 'live'
            AND p.deleted_at IS NULL AND {$capturePropertyScope}
         ORDER BY COALESCE(ei.captured_at, ei.created_at) DESC, ei.id DESC
         LIMIT 12",
        $capturePropertyParameters
    );
} catch (PDOException $exception) {
    error_log('SENTRIX recent camera captures query failed: ' . $exception->getMessage());
    $capturesLoadFailed = true;
}
$monitorStatusClasses = ['online' => 'online', 'offline' => 'critical', 'degraded' => 'warning', 'unknown' => 'warning'];
$demoCameras = [
    ['name' => 'DEMO · North Gate', 'property_name' => 'DEMO · Harbor Residence', 'connection_status' => 'online', 'last_seen_at' => date('Y-m-d H:i:s'), 'stream_url' => '', 'activity' => 'Person observed at perimeter gate'],
    ['name' => 'DEMO · East Lobby', 'property_name' => 'DEMO · Central Office', 'connection_status' => 'offline', 'last_seen_at' => date('Y-m-d H:i:s', strtotime('-28 minutes')), 'stream_url' => '', 'activity' => 'No frame received · stale preview'],
    ['name' => 'DEMO · Loading Bay', 'property_name' => 'DEMO · West Warehouse', 'connection_status' => 'reconnecting', 'last_seen_at' => date('Y-m-d H:i:s', strtotime('-6 minutes')), 'stream_url' => '', 'activity' => 'Connection retry in progress'],
];
$cameraSource = $cameras !== [] ? $cameras : $demoCameras;
$demoMode = $cameras === [];
=======

$firstVisible = null;
foreach ($cameras as &$camera) {
    $camera['readings'] = json_decode((string) ($camera['latest_readings'] ?? ''), true);
    if (!is_array($camera['readings'])) {
        $camera['readings'] = [];
    }
    $camera['heartbeat_at'] = $camera['heartbeat_received_at'] ?: $camera['last_seen_at'];
    $camera['heartbeat_age'] = $camera['heartbeat_at']
        ? max(0, time() - strtotime((string) $camera['heartbeat_at']))
        : null;
    $rssi = $camera['readings']['wifi_rssi_dbm'] ?? null;
    $camera['rssi'] = is_numeric($rssi) && (int) $rssi >= -120 && (int) $rssi <= -10
        ? (int) $rssi
        : null;
    $camera['pir_state'] = is_string($camera['readings']['pir_state'] ?? null)
        ? $camera['readings']['pir_state']
        : 'Unknown';
    $camera['armed_state'] = is_string($camera['readings']['armed_state'] ?? null)
        ? $camera['readings']['armed_state']
        : ((int) ($camera['property_armed'] ?? 0) === 1 ? 'Armed' : 'Disarmed');
    $camera['sector'] = in_array($camera['camera_location'], $sectors, true)
        ? $camera['camera_location']
        : 'Unassigned sector';
    $camera['safe_stream_url'] = '';
    if (is_string($camera['stream_url']) && filter_var($camera['stream_url'], FILTER_VALIDATE_URL)) {
        $scheme = strtolower((string) parse_url($camera['stream_url'], PHP_URL_SCHEME));
        if (in_array($scheme, ['http', 'https'], true)) {
            $camera['safe_stream_url'] = $camera['stream_url'];
        }
    }
    $camera['source_label'] = $camera['safe_stream_url'] !== ''
        ? 'ESP32-CAM Live'
        : (!empty($camera['latest_image_id']) ? 'Last Snapshot' : 'No snapshot available');
    if ($firstVisible === null) {
        $firstVisible = (int) $camera['id'];
    }
}
unset($camera);
>>>>>>> 4995e56bb80db870515be02cca58c1b7839b9f46
?>
<div class="page-header">
    <div><h1>Live monitoring</h1><p>Sector camera wall, authenticated device health, PIR state, and event triage.</p></div>
    <a class="button secondary" href="?page=cameras">Manage cameras &amp; devices</a>
</div>
<?php if ($actionMessage !== ''): ?><div class="card panel <?= $actionFailed ? 'auth-error' : '' ?>" role="status"><?= htmlspecialchars($actionMessage, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
<?php if ($queryFailed): ?>
    <div class="card panel"><span class="eyebrow">Data unavailable</span><h2>Camera status could not be loaded</h2><p>The monitoring query failed. The complete PDO error was written to the PHP application error log.</p></div>
<?php else: ?>
    <section class="card panel monitor-filter-bar">
        <label class="field"><span>Site</span><select id="monitorSiteFilter"><option value="">All sites</option><?php foreach ($properties as $property): ?><option value="<?= (int) $property['id'] ?>"><?= htmlspecialchars($property['name'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></label>
        <label class="field"><span>Sector</span><select id="monitorSectorFilter"><option value="">All sectors</option><?php foreach ($sectors as $sector): ?><option value="<?= htmlspecialchars($sector, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($sector, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></label>
        <span class="monitor-total tabular-nums"><?= count($cameras) ?> nodes · <?= (int) $heartbeatTimeout ?>s heartbeat timeout</span>
    </section>
    <?php if (!$cameras): ?>
        <div class="card panel"><h2>No camera nodes assigned</h2><p>Register ESP32-CAM hardware in Cameras &amp; Devices. Monitoring displays authenticated frames and heartbeats only.</p><a class="button primary" href="?page=cameras">Register a camera</a></div>
    <?php else: ?>
        <div class="monitor-wall" id="monitorWall">
            <?php foreach ($cameras as $camera):
                $status = (string) $camera['connection_status'];
                $statusClass = ['online' => 'online', 'offline' => 'critical', 'degraded' => 'warning', 'unknown' => 'warning'][$status] ?? 'warning';
                $streamUrl = (string) $camera['safe_stream_url'];
                $isBaseline = $camera['data_source'] === 'simulation';
                $observation = $camera['latest_ai_note'] ?: $camera['latest_event_description'] ?: 'No event observation has been recorded for this node.';
                $ageLabel = $camera['heartbeat_age'] === null
                    ? 'No heartbeat'
                    : ($camera['heartbeat_age'] < 60
                        ? (int) $camera['heartbeat_age'] . 's ago'
                        : (int) floor($camera['heartbeat_age'] / 60) . 'm ago');
            ?>
                <article class="card monitor-node <?= $firstVisible === (int) $camera['id'] ? 'is-selected' : '' ?>"
                    data-monitor-node data-node-id="<?= (int) $camera['id'] ?>"
                    data-property-id="<?= (int) $camera['property_id'] ?>"
                    data-property-name="<?= htmlspecialchars($camera['property_name'], ENT_QUOTES, 'UTF-8') ?>"
                    data-sector="<?= htmlspecialchars($camera['sector'], ENT_QUOTES, 'UTF-8') ?>"
                    data-name="<?= htmlspecialchars($camera['name'], ENT_QUOTES, 'UTF-8') ?>"
                    data-status="<?= htmlspecialchars(ucfirst($status), ENT_QUOTES, 'UTF-8') ?>"
                    data-source="<?= htmlspecialchars($camera['source_label'], ENT_QUOTES, 'UTF-8') ?>"
                    data-baseline="<?= $isBaseline ? '1' : '0' ?>"
                    data-pir="<?= htmlspecialchars($camera['pir_state'], ENT_QUOTES, 'UTF-8') ?>"
                    data-armed="<?= htmlspecialchars($camera['armed_state'], ENT_QUOTES, 'UTF-8') ?>"
                    data-heartbeat="<?= htmlspecialchars($ageLabel, ENT_QUOTES, 'UTF-8') ?>"
                    data-rssi="<?= $camera['rssi'] === null ? '—' : (int) $camera['rssi'] . ' dBm' ?>"
                    data-event-id="<?= (int) ($camera['latest_event_id'] ?? 0) ?>"
                    data-alert-id="<?= (int) ($camera['latest_alert_id'] ?? 0) ?>"
                    data-event-title="<?= htmlspecialchars((string) ($camera['latest_event_title'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                    data-event-severity="<?= htmlspecialchars((string) ($camera['latest_event_severity'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                    data-event-reference="<?= htmlspecialchars((string) ($camera['latest_event_reference'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                    data-observation="<?= htmlspecialchars((string) $observation, ENT_QUOTES, 'UTF-8') ?>"
                    data-event-url="?page=events&amp;device_id=<?= (int) $camera['id'] ?>"
                    data-ai-url="?page=intelligence&amp;event_id=<?= (int) ($camera['latest_event_id'] ?? 0) ?>">
                    <button class="monitor-node-select" type="button" data-select-node aria-label="Focus <?= htmlspecialchars($camera['name'], ENT_QUOTES, 'UTF-8') ?>">
                        <div class="monitor-feed">
                            <?php if ($streamUrl !== ''): ?>
                                <img class="camera-stream-image" src="<?= htmlspecialchars($streamUrl, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($camera['name'], ENT_QUOTES, 'UTF-8') ?> ESP32-CAM stream">
                                <span class="feed-source">ESP32-CAM Live</span>
                            <?php elseif (!empty($camera['latest_image_id'])): ?>
                                <img class="camera-snapshot-image" src="api/device_image.php?image=<?= (int) $camera['latest_image_id'] ?>" alt="<?= htmlspecialchars($camera['name'], ENT_QUOTES, 'UTF-8') ?> last uploaded camera snapshot">
                                <span class="feed-source">Last Snapshot</span>
                            <?php else: ?>
                                <span class="feed-empty"><?= $isBaseline ? 'No camera frame · baseline node' : 'No camera frame received' ?></span>
                            <?php endif; ?>
                            <video class="webcam-video" autoplay playsinline muted hidden></video>
                            <div class="zone-overlay" hidden><span>Illustrative perimeter overlay</span></div>
                        </div>
                        <div class="monitor-node-meta">
                            <span><strong><?= htmlspecialchars($camera['name'], ENT_QUOTES, 'UTF-8') ?></strong><small><?= htmlspecialchars($camera['property_name'], ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars($camera['sector'], ENT_QUOTES, 'UTF-8') ?></small></span>
                            <span class="status-pill <?= $statusClass ?>"><?= htmlspecialchars(ucfirst($status), ENT_QUOTES, 'UTF-8') ?></span>
                        </div>
                    </button>
                    <div class="monitor-node-stats">
                        <span><?= htmlspecialchars($camera['armed_state'], ENT_QUOTES, 'UTF-8') ?></span>
                        <span class="<?= $camera['pir_state'] === 'Motion Triggered' ? 'pir-motion' : '' ?>">PIR · <?= htmlspecialchars($camera['pir_state'], ENT_QUOTES, 'UTF-8') ?></span>
                        <span class="tabular-nums">HB · <?= htmlspecialchars($ageLabel, ENT_QUOTES, 'UTF-8') ?></span>
                        <span class="tabular-nums"><?= $camera['rssi'] === null ? 'RSSI · —' : 'RSSI · ' . (int) $camera['rssi'] . ' dBm' ?></span>
                        <?php if ($isBaseline): ?><span class="status-pill warning">Baseline</span><?php endif; ?>
                    </div>
                    <div class="monitor-node-actions">
                        <?php if ($streamUrl === '' && empty($camera['latest_image_id'])): ?><button class="text-button" type="button" data-webcam-toggle>Start local webcam</button><?php endif; ?>
                        <button class="text-button" type="button" data-overlay-toggle>Zone overlay</button>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
        <section class="card panel pir-strip-panel">
            <div class="panel-header"><h2>Latest PIR / vision activity</h2><a href="?page=events">Event history</a></div>
            <div class="pir-strip">
                <?php $stripEvents = array_values(array_filter($cameras, static fn(array $camera): bool => !empty($camera['latest_event_id']))); ?>
                <?php if (!$stripEvents): ?>
                    <p class="empty-state">No device events have been received for these sectors.</p>
                <?php else: foreach ($stripEvents as $stripEvent): ?>
                    <button class="pir-strip-item" type="button" data-focus-camera="<?= (int) $stripEvent['id'] ?>">
                        <span class="severity-dot <?= htmlspecialchars($stripEvent['latest_event_severity'] ?? 'informational', ENT_QUOTES, 'UTF-8') ?>"></span>
                        <span><strong><?= htmlspecialchars($stripEvent['latest_event_title'], ENT_QUOTES, 'UTF-8') ?><?php if (sentrixIsBaselineEvent($stripEvent)): ?> <span class="status-pill warning">Baseline</span><?php endif; ?></strong><small><?= htmlspecialchars($stripEvent['property_name'], ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars($stripEvent['sector'], ENT_QUOTES, 'UTF-8') ?></small></span>
                        <time class="tabular-nums"><?= htmlspecialchars(date('M j, H:i', strtotime($stripEvent['latest_event_at'])), ENT_QUOTES, 'UTF-8') ?></time>
                    </button>
                <?php endforeach; endif; ?>
            </div>
        </section>
        <section class="card panel monitor-focus" id="monitorFocus">
            <div class="panel-header"><div><span class="eyebrow">Focus stage</span><h2 id="focusTitle">Select a sector</h2></div><span class="status-pill" id="focusSource">No source</span></div>
            <div class="focus-grid">
                <div class="focus-camera-column">
                    <div class="focus-feed" id="focusFeed">
                        <img id="focusImage" alt="Selected camera view" hidden>
                        <video id="focusVideo" autoplay playsinline muted hidden></video>
                        <div class="zone-overlay focus-zone-overlay" id="focusZoneOverlay" hidden><span>Illustrative perimeter tripwire</span></div>
                        <p id="focusFeedPlaceholder">No camera frame is available for this node.</p>
                    </div>
                    <button class="text-button" id="focusOverlayToggle" type="button" disabled>Show perimeter overlay</button>
                </div>
                <div class="focus-details">
                    <p class="focus-location" id="focusLocation"></p>
                    <p id="focusObservation" class="focus-observation">Select a node to inspect its latest recorded observation.</p>
                    <div class="focus-stats">
                        <span><small>Node state</small><strong id="focusStatus">—</strong></span>
                        <span><small>Arming</small><strong id="focusArmed">—</strong></span>
                        <span><small>PIR</small><strong id="focusPir">—</strong></span>
                        <span><small>Heartbeat</small><strong class="tabular-nums" id="focusHeartbeat">—</strong></span>
                        <span><small>Wi-Fi RSSI</small><strong class="tabular-nums" id="focusRssi">—</strong></span>
                    </div>
                </div>
<<<<<<< HEAD
            </section>
        </aside>
    </div>
    <section class="card panel capture-gallery">
        <div class="panel-header"><div><h2>Recent captures</h2><p>Latest still images uploaded by your authorized cameras.</p></div><span class="status-pill"><?= count($captures) ?></span></div>
        <?php if ($capturesLoadFailed): ?>
            <p class="empty-state">Camera captures could not be loaded. Check the application error log.</p>
        <?php elseif (!$captures): ?>
            <p class="empty-state">No camera captures yet. Captures appear here after a device successfully uploads an image.</p>
        <?php else: ?>
            <div class="capture-grid">
                <?php foreach ($captures as $capture):
                    $captureTime = $capture['captured_at'] ?: $capture['created_at'];
                    $imageUrl = 'api/capture_image.php?image=' . (int) $capture['id'];
                ?>
                    <article class="capture-card">
                        <a href="<?= htmlspecialchars($imageUrl, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener">
                            <img src="<?= htmlspecialchars($imageUrl, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($capture['device_name'] . ' camera capture', ENT_QUOTES, 'UTF-8') ?>" loading="lazy">
                        </a>
                        <div class="capture-card-meta">
                            <strong><?= htmlspecialchars($capture['device_name'], ENT_QUOTES, 'UTF-8') ?></strong>
                            <small><?= htmlspecialchars($capture['property_name'], ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars(date('M j, Y g:i A', strtotime($captureTime)), ENT_QUOTES, 'UTF-8') ?></small>
                            <a href="<?= htmlspecialchars($imageUrl, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener">Open full image</a>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
    <script>
    (function () {
        var resetButton = document.getElementById('resetDemoWorkspace');
        var resetStatus = document.getElementById('demoResetStatus');
        if (resetButton) {
            resetButton.addEventListener('click', async function () {
                resetButton.disabled = true;
                resetButton.classList.add('is-loading');
                resetButton.setAttribute('aria-busy', 'true');
                resetStatus.textContent = 'Resetting DEMO records…';
                var formData = new FormData();
                formData.set('csrf_token', <?= json_encode(sentrixCsrfToken()) ?>);
=======
                <form method="post" action="?page=monitoring" id="monitorActionForm" class="focus-actions">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(sentrixCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="event_id" id="focusEventId">
                    <input type="hidden" name="action" id="focusAction">
                    <button class="button secondary" type="submit" data-focus-action="acknowledge" disabled>Acknowledge</button>
                    <button class="button primary" type="submit" data-focus-action="escalate" disabled>Escalate to WhatsApp</button>
                    <a class="button secondary" id="focusEventsLink" href="?page=events">Event history</a>
                    <a class="button secondary" id="focusAiLink" href="?page=intelligence">Open in AI Intelligence</a>
                </form>
            </div>
            <figure class="entryway-reference">
                <img src="assets/images/entryway-reference.svg" alt="Illustration of a person near an entryway">
                <figcaption>Local reference illustration · not camera evidence</figcaption>
            </figure>
        </section>
    <?php endif; ?>
<?php endif; ?>
<script>
(function () {
    var nodes = Array.from(document.querySelectorAll('[data-monitor-node]'));
    var siteFilter = document.getElementById('monitorSiteFilter');
    var sectorFilter = document.getElementById('monitorSectorFilter');
    var selectedNode = null;
    var streams = new Map();
    var actionForm = document.getElementById('monitorActionForm');
    var focusImage = document.getElementById('focusImage');
    var focusVideo = document.getElementById('focusVideo');
    var focusPlaceholder = document.getElementById('focusFeedPlaceholder');
    var focusOverlay = document.getElementById('focusZoneOverlay');
    var focusOverlayToggle = document.getElementById('focusOverlayToggle');

    function setFocus(node) {
        if (!node) return;
        if (selectedNode) selectedNode.classList.remove('is-selected');
        selectedNode = node;
        node.classList.add('is-selected');
        document.getElementById('focusTitle').textContent = node.dataset.name;
        document.getElementById('focusLocation').textContent = node.dataset.propertyName + ' · ' + node.dataset.sector;
        document.getElementById('focusSource').textContent = node.dataset.source;
        document.getElementById('focusObservation').textContent = node.dataset.observation;
        document.getElementById('focusStatus').textContent = node.dataset.status + (node.dataset.baseline === '1' ? ' · Baseline' : '');
        document.getElementById('focusArmed').textContent = node.dataset.armed;
        document.getElementById('focusPir').textContent = node.dataset.pir;
        document.getElementById('focusHeartbeat').textContent = node.dataset.heartbeat;
        document.getElementById('focusRssi').textContent = node.dataset.rssi;
        var tileVideo = node.querySelector('.webcam-video');
        var tileImage = node.querySelector('.camera-stream-image, .camera-snapshot-image');
        if (tileVideo && !tileVideo.hidden && tileVideo.srcObject) {
            focusImage.hidden = true;
            focusVideo.srcObject = tileVideo.srcObject;
            focusVideo.hidden = false;
            focusPlaceholder.hidden = true;
        } else if (tileImage) {
            focusVideo.srcObject = null;
            focusVideo.hidden = true;
            focusImage.src = tileImage.currentSrc || tileImage.src;
            focusImage.alt = node.dataset.name + ' camera view';
            focusImage.hidden = false;
            focusPlaceholder.hidden = true;
        } else {
            focusVideo.srcObject = null;
            focusVideo.hidden = true;
            focusImage.hidden = true;
            focusPlaceholder.hidden = false;
        }
        focusOverlay.hidden = true;
        focusOverlayToggle.textContent = 'Show perimeter overlay';
        focusOverlayToggle.disabled = focusPlaceholder.hidden === false;
        document.getElementById('focusEventId').value = node.dataset.eventId;
        document.getElementById('focusEventsLink').href = node.dataset.eventUrl.replace('&amp;', '&');
        document.getElementById('focusAiLink').href = node.dataset.aiUrl.replace('&amp;', '&');
        actionForm.querySelectorAll('[data-focus-action]').forEach(function (button) {
            button.disabled = Number(node.dataset.eventId) < 1;
            if (button.dataset.focusAction === 'escalate') {
                button.disabled = Number(node.dataset.eventId) < 1
                    || Number(node.dataset.alertId) < 1
                    || node.dataset.baseline === '1'
                    || node.dataset.eventReference.indexOf('BASELINE-') === 0;
            }
        });
    }

    function applyFilters() {
        var firstMatch = null;
        nodes.forEach(function (node) {
            var matches = (!siteFilter.value || node.dataset.propertyId === siteFilter.value)
                && (!sectorFilter.value || node.dataset.sector === sectorFilter.value);
            node.hidden = !matches;
            if (matches && firstMatch === null) firstMatch = node;
        });
        if (!selectedNode || selectedNode.hidden) setFocus(firstMatch);
    }

    nodes.forEach(function (node) {
        node.querySelector('[data-select-node]').addEventListener('click', function () { setFocus(node); });
        var overlayButton = node.querySelector('[data-overlay-toggle]');
        overlayButton.addEventListener('click', function () {
            var overlay = node.querySelector('.zone-overlay');
            overlay.hidden = !overlay.hidden;
            overlayButton.textContent = overlay.hidden ? 'Zone overlay' : 'Hide zone overlay';
        });
        var webcamButton = node.querySelector('[data-webcam-toggle]');
        if (webcamButton) {
            webcamButton.addEventListener('click', async function () {
                var video = node.querySelector('.webcam-video');
                var feed = node.querySelector('.monitor-feed');
                var runningStream = streams.get(node.dataset.nodeId);
                if (runningStream) {
                    runningStream.getTracks().forEach(function (track) { track.stop(); });
                    streams.delete(node.dataset.nodeId);
                    video.srcObject = null;
                    video.hidden = true;
                    var emptyFeed = feed.querySelector('.feed-empty');
                    if (!emptyFeed && node.dataset.nativeFeedEmpty) {
                        emptyFeed = document.createElement('span');
                        emptyFeed.className = 'feed-empty';
                        emptyFeed.textContent = node.dataset.nativeFeedEmpty;
                        feed.insertBefore(emptyFeed, video);
                    }
                    var sourceLabel = feed.querySelector('.feed-source');
                    if (sourceLabel) sourceLabel.remove();
                    node.dataset.source = node.dataset.nativeSource;
                    webcamButton.textContent = 'Start local webcam';
                    if (node === selectedNode) setFocus(node);
                    return;
                }
                if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
                    webcamButton.textContent = 'Webcam unavailable';
                    return;
                }
                webcamButton.disabled = true;
>>>>>>> 4995e56bb80db870515be02cca58c1b7839b9f46
                try {
                    var stream = await navigator.mediaDevices.getUserMedia({ video: true, audio: false });
                    streams.set(node.dataset.nodeId, stream);
                    video.srcObject = stream;
                    video.hidden = false;
                    node.dataset.nativeSource = node.dataset.source;
                    var emptyFeed = feed.querySelector('.feed-empty');
                    if (emptyFeed) {
                        node.dataset.nativeFeedEmpty = emptyFeed.textContent;
                        emptyFeed.remove();
                    }
                    node.dataset.source = 'Webcam Feed';
                    var label = document.createElement('span');
                    label.className = 'feed-source webcam-source';
                    label.textContent = 'Webcam Feed';
                    feed.appendChild(label);
                    webcamButton.textContent = 'Stop local webcam';
                    if (node === selectedNode) setFocus(node);
                } catch (error) {
                    webcamButton.textContent = error && error.name === 'NotAllowedError'
                        ? 'Camera permission denied'
                        : 'Webcam could not start';
                } finally {
                    webcamButton.disabled = false;
                }
            });
        }
<<<<<<< HEAD
        document.querySelectorAll('[data-camera-fullscreen]').forEach(function (button) {
            button.addEventListener('click', function () {
                var card = button.closest('[data-camera-feed]');
                if (card && card.requestFullscreen) card.requestFullscreen();
            });
        });
        document.querySelectorAll('.camera-stream-image').forEach(function (image) {
            var card = image.closest('[data-camera-feed]');
            var retryTimer = null;
            var retryAttempt = 0;
            function setStatus(message) {
                var status = card && card.querySelector('.feed-live');
                if (status) status.textContent = message;
            }
            function retryStream() {
                if (retryTimer !== null) return;
                var delay = Math.min(15000, 1000 * Math.pow(2, Math.min(retryAttempt, 4)));
                retryAttempt += 1;
                setStatus('RECONNECTING');
                retryTimer = window.setTimeout(function () {
                    retryTimer = null;
                    var source = new URL(image.src, window.location.href);
                    source.searchParams.set('_retry', String(Date.now()));
                    image.src = source.toString();
                }, delay);
            }
            image.addEventListener('error', retryStream);
            image.addEventListener('load', function () {
                if (retryTimer !== null) {
                    window.clearTimeout(retryTimer);
                    retryTimer = null;
                }
                retryAttempt = 0;
                setStatus('LIVE');
            });
            window.addEventListener('pagehide', function () {
                if (retryTimer !== null) window.clearTimeout(retryTimer);
            });
        });
        document.querySelectorAll('[data-camera-refresh]').forEach(function (button) {
            button.addEventListener('click', function () {
                var card = button.closest('[data-camera-feed]');
                var image = card && card.querySelector('.camera-stream-image');
                if (image) {
                    var source = new URL(image.src, window.location.href);
                    source.searchParams.set('_refresh', String(Date.now()));
                    image.src = source.toString();
                }
                var status = card && card.querySelector('.feed-live');
                if (status) status.textContent = image ? 'RECONNECTING' : 'NO STREAM';
=======
    });

    document.querySelectorAll('[data-focus-camera]').forEach(function (button) {
        button.addEventListener('click', function () {
            var node = nodes.find(function (item) { return item.dataset.nodeId === button.dataset.focusCamera; });
            if (node) {
                if (node.hidden) {
                    if (siteFilter) siteFilter.value = '';
                    if (sectorFilter) sectorFilter.value = '';
                    applyFilters();
                }
                setFocus(node);
                document.getElementById('monitorFocus').scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
        });
    });

    if (focusOverlayToggle) {
        focusOverlayToggle.addEventListener('click', function () {
            focusOverlay.hidden = !focusOverlay.hidden;
            focusOverlayToggle.textContent = focusOverlay.hidden ? 'Show perimeter overlay' : 'Hide perimeter overlay';
        });
    }

    if (siteFilter) siteFilter.addEventListener('change', applyFilters);
    if (sectorFilter) sectorFilter.addEventListener('change', applyFilters);
    if (actionForm) {
        actionForm.querySelectorAll('[data-focus-action]').forEach(function (button) {
            button.addEventListener('click', function (event) {
                if (button.disabled) {
                    event.preventDefault();
                    return;
                }
                document.getElementById('focusAction').value = button.dataset.focusAction;
>>>>>>> 4995e56bb80db870515be02cca58c1b7839b9f46
            });
        });
    }
    window.addEventListener('pagehide', function () {
        streams.forEach(function (stream) { stream.getTracks().forEach(function (track) { track.stop(); }); });
        streams.clear();
    });
    if (nodes.length) setFocus(nodes[0]);
})();
</script>
