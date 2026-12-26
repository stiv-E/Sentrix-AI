<?php
$properties = [];
$propertiesLoadFailed = false;
<<<<<<< HEAD
$propertyError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create_property') {
    if (!sentrixVerifyCsrfToken($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        $propertyError = 'Your request expired. Refresh the page and try again.';
    } elseif (($currentUser['role'] ?? '') !== 'owner') {
        http_response_code(403);
        $propertyError = 'Only the account owner can create a property.';
    } else {
        $name = trim((string) ($_POST['name'] ?? ''));
        $propertyType = (string) ($_POST['property_type'] ?? '');
        $address = trim((string) ($_POST['address'] ?? ''));
        $allowedPropertyTypes = ['residential', 'commercial', 'institutional', 'other'];

        if (
            $name === ''
            || strlen($name) > 160
            || !in_array($propertyType, $allowedPropertyTypes, true)
            || strlen($address) > 255
        ) {
            http_response_code(422);
            $propertyError = 'Enter a property name, choose a property type, and keep the address to 255 characters or fewer.';
        } else {
            try {
                SentrixDatabase::prepare(
                    $pdo,
                    'INSERT INTO properties (owner_user_id, name, property_type, address)
                     VALUES (?, ?, ?, ?)',
                    [
                        (int) $currentUser['id'],
                        $name,
                        $propertyType,
                        $address !== '' ? $address : null,
                    ]
                );
                header('Location: ?page=properties', true, 303);
                exit;
            } catch (PDOException $exception) {
                error_log('SENTRIX property creation failed: ' . $exception->getMessage());
                $propertyError = $exception->getCode() === '23000'
                    ? 'A property with that name already exists for your account.'
                    : 'The property could not be created. Check the database configuration and application error log.';
            }
=======
$propertyMessage = '';
$propertyFailed = false;
$canAddProperty = sentrixCanManageUsers($currentUser);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create_property') {
    $name = trim((string) ($_POST['name'] ?? ''));
    $type = (string) ($_POST['property_type'] ?? '');
    $address = trim((string) ($_POST['address'] ?? ''));
    if (!sentrixVerifyCsrfToken($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        $propertyMessage = 'Your request expired. Refresh the page and try again.';
        $propertyFailed = true;
    } elseif (!$canAddProperty) {
        http_response_code(403);
        $propertyMessage = 'Only an owner or system administrator can add a property.';
        $propertyFailed = true;
    } elseif (
        $name === '' || strlen($name) > 160 || strlen($address) > 255
        || !in_array($type, ['residential', 'commercial', 'institutional', 'other'], true)
    ) {
        http_response_code(422);
        $propertyMessage = 'Enter a property name, valid type, and address within the allowed length.';
        $propertyFailed = true;
    } else {
        try {
            $pdo->beginTransaction();
            SentrixDatabase::prepare(
                $pdo,
                "INSERT INTO properties
                    (owner_user_id, name, property_type, address, timezone, status, data_source)
                 VALUES (?, ?, ?, ?, 'Africa/Nairobi', 'active', 'live')",
                [
                    (int) $currentUser['id'],
                    $name,
                    $type,
                    $address !== '' ? $address : null,
                ]
            );
            $propertyId = (int) $pdo->lastInsertId();
            SentrixDatabase::prepare(
                $pdo,
                'INSERT INTO property_monitoring_settings (property_id, armed, updated_by)
                 VALUES (?, 0, ?)',
                [$propertyId, (int) $currentUser['id']]
            );
            $pdo->commit();
            $propertyMessage = 'Property added. Monitoring is disarmed until configured.';
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('SENTRIX property creation failed: ' . $exception->getMessage());
            $propertyMessage = 'The property could not be added. Check for an existing property with the same name.';
            $propertyFailed = true;
>>>>>>> 4995e56bb80db870515be02cca58c1b7839b9f46
        }
    }
}

try {
    [$propertyScope, $propertyParameters] = sentrixPropertyScope($currentUser);
    $deviceSource = sentrixOperationalDeviceCondition('d');
    $baselineDeviceSource = sentrixOperationalDeviceCondition('baseline_device');
    $readingDeviceSource = sentrixOperationalDeviceCondition('reading_device');
    $eventSource = sentrixOperationalEventCondition('e');
    $properties = SentrixDatabase::fetchAll(
        $pdo,
        "SELECT p.id, p.name, p.property_type, p.address, p.status, p.data_source,
                ms.armed, ms.schedule_label,
                COUNT(DISTINCT CASE WHEN d.device_type = 'camera' THEN d.id END) AS node_count,
                COUNT(DISTINCT CASE WHEN d.device_type = 'camera'
                    AND d.connection_status = 'online' THEN d.id END) AS online_count,
                COUNT(DISTINCT CASE WHEN d.device_type = 'camera'
                    AND d.connection_status = 'degraded' THEN d.id END) AS degraded_count,
                COUNT(DISTINCT CASE WHEN d.device_type = 'camera'
                    AND d.connection_status IN ('offline', 'unknown') THEN d.id END) AS offline_count,
                MAX(e.occurred_at) AS latest_activity,
                (SELECT COUNT(*)
                 FROM devices baseline_device
                 WHERE baseline_device.property_id = p.id
                    AND baseline_device.device_type = 'camera'
                    AND baseline_device.data_source = 'simulation'
                    AND baseline_device.external_device_key LIKE 'BASELINE-%'
                    AND baseline_device.deleted_at IS NULL
                    AND {$baselineDeviceSource}) AS baseline_node_count,
                (SELECT JSON_UNQUOTE(JSON_EXTRACT(latest_heartbeat.sensor_readings, '$.pir_state'))
                 FROM device_heartbeats latest_heartbeat
                 INNER JOIN devices reading_device ON reading_device.id = latest_heartbeat.device_id
                 WHERE reading_device.property_id = p.id
                    AND reading_device.device_type = 'camera'
                    AND reading_device.deleted_at IS NULL
                    AND {$readingDeviceSource}
                 ORDER BY latest_heartbeat.received_at DESC, latest_heartbeat.id DESC
                 LIMIT 1) AS latest_pir_state,
                (SELECT latest_event.severity
                 FROM events latest_event
                 WHERE latest_event.property_id = p.id
                    AND (latest_event.source <> 'demonstration'
                        OR latest_event.external_reference LIKE 'BASELINE-%')
                 ORDER BY latest_event.occurred_at DESC
                 LIMIT 1) AS latest_severity,
                (SELECT COUNT(*)
                 FROM alerts active_alert
                 LEFT JOIN events alert_event ON alert_event.id = active_alert.event_id
                 WHERE active_alert.property_id = p.id
                    AND active_alert.review_status IN ('unreviewed', 'acknowledged')
                    AND (active_alert.event_id IS NULL
                        OR alert_event.source <> 'demonstration'
                        OR alert_event.external_reference LIKE 'BASELINE-%')) AS open_alerts,
                (SELECT COUNT(*)
                 FROM property_notification_recipients nr
                 INNER JOIN users recipient ON recipient.id = nr.user_id
                 WHERE nr.property_id = p.id AND nr.channel = 'whatsapp' AND nr.enabled = 1
                    AND recipient.status = 'active' AND recipient.deleted_at IS NULL
                    AND recipient.whatsapp_opt_in = 1
                    AND recipient.phone_number IS NOT NULL AND recipient.phone_number <> '') AS recipient_count
         FROM properties p
         LEFT JOIN devices d ON d.property_id = p.id AND d.deleted_at IS NULL
            AND {$deviceSource}
         LEFT JOIN events e ON e.property_id = p.id AND {$eventSource}
         LEFT JOIN property_monitoring_settings ms ON ms.property_id = p.id
         WHERE p.deleted_at IS NULL AND {$propertyScope}
         GROUP BY p.id
         ORDER BY p.name",
        $propertyParameters
    );
} catch (PDOException $exception) {
    error_log('SENTRIX properties query failed: ' . $exception->getMessage());
    $propertiesLoadFailed = true;
}

$propertyTotals = ['nodes' => 0, 'online' => 0, 'offline' => 0, 'open_alerts' => 0, 'recipients' => 0];
foreach ($properties as $property) {
    $propertyTotals['nodes'] += (int) $property['node_count'];
    $propertyTotals['online'] += (int) $property['online_count'];
    $propertyTotals['offline'] += (int) $property['offline_count'] + (int) $property['degraded_count'];
    $propertyTotals['open_alerts'] += (int) $property['open_alerts'];
    $propertyTotals['recipients'] += (int) $property['recipient_count'];
}
?>
<<<<<<< HEAD
<div class="page-header"><div><h1>Properties</h1><p>Locations and camera coverage assigned to your account.</p></div></div>
<?php if (($currentUser['role'] ?? '') === 'owner'): ?>
    <?php if ($propertyError !== ''): ?><div class="card panel auth-error" role="alert"><?= htmlspecialchars($propertyError, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
    <section class="card panel device-registration">
        <div class="panel-header"><h2><?= $properties ? 'Add a property' : 'Set up your first property' ?></h2></div>
        <p>Devices must be assigned to a property before they can be registered.</p>
        <form method="post" action="?page=properties" class="device-registration-form">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(sentrixCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="create_property">
            <label class="field"><span>Property name</span><input type="text" name="name" maxlength="160" required></label>
            <label class="field"><span>Type</span><select name="property_type" required><option value="">Select a type</option><option value="residential">Residential</option><option value="commercial">Commercial</option><option value="institutional">Institutional</option><option value="other">Other</option></select></label>
            <label class="field"><span>Address (optional)</span><input type="text" name="address" maxlength="255"></label>
            <button class="button primary" type="submit">Create property</button>
        </form>
    </section>
<?php endif; ?>
=======
<div class="page-header">
    <div><h1>Properties</h1><p>Site coverage, node health, arming schedules, and authorized alert routing.</p></div>
    <?php if ($canAddProperty): ?><a class="button primary" href="#add-property">Add Property</a><?php endif; ?>
</div>
<?php if ($propertyMessage !== ''): ?><div class="card panel <?= $propertyFailed ? 'auth-error' : '' ?>" role="status"><?= htmlspecialchars($propertyMessage, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
>>>>>>> 4995e56bb80db870515be02cca58c1b7839b9f46
<?php if ($propertiesLoadFailed): ?>
    <div class="card panel"><span class="eyebrow">Data unavailable</span><h2>Properties could not be loaded</h2><p>Review the application error log for the database error.</p></div>
<?php elseif (!$properties): ?>
<<<<<<< HEAD
    <div class="card panel"><span class="eyebrow">No properties</span><h2>No locations are assigned to your account</h2><p><?= ($currentUser['role'] ?? '') === 'owner' ? 'Create a property above, then register your ESP32 under Cameras & devices.' : 'Ask the account owner to create a property and assign it to your account.' ?></p></div>
=======
    <div class="card panel"><span class="eyebrow">No properties</span>
        <?php if ($canAddProperty): ?>
            <h2>No live properties have been added yet</h2><p>Owners and system administrators can add a site and then register its camera nodes.</p><a class="button primary" href="#add-property">Add Property</a>
        <?php else: ?>
            <h2>No locations are assigned to your account</h2><p>An owner or authorized administrator can assign an active property to your account.</p>
        <?php endif; ?>
    </div>
>>>>>>> 4995e56bb80db870515be02cca58c1b7839b9f46
<?php else: ?>
    <div class="metric-grid property-kpis">
        <article class="card metric-card"><div class="metric-card-top"><span>Sites</span></div><strong class="metric-value tabular-nums"><?= count($properties) ?></strong><span class="metric-meta">Authorized locations</span></article>
        <article class="card metric-card"><div class="metric-card-top"><span>Online nodes</span></div><strong class="metric-value tabular-nums"><?= $propertyTotals['online'] ?> / <?= $propertyTotals['nodes'] ?></strong><span class="metric-meta">Current selected baseline/live rows</span></article>
        <article class="card metric-card"><div class="metric-card-top"><span>Offline / degraded</span></div><strong class="metric-value tabular-nums"><?= $propertyTotals['offline'] ?></strong><span class="metric-meta">Requires follow-up</span></article>
        <article class="card metric-card"><div class="metric-card-top"><span>Open alerts</span></div><strong class="metric-value tabular-nums"><?= $propertyTotals['open_alerts'] ?></strong><span class="metric-meta">Unreviewed or acknowledged</span></article>
        <article class="card metric-card"><div class="metric-card-top"><span>Consented WhatsApp routes</span></div><strong class="metric-value tabular-nums"><?= $propertyTotals['recipients'] ?></strong><span class="metric-meta">Enabled and consented recipients</span></article>
    </div>
    <div class="site-grid">
        <?php foreach ($properties as $property): ?>
            <?php
            $health = (int) $property['node_count'] > 0
                ? (int) round((int) $property['online_count'] / (int) $property['node_count'] * 100)
                : null;
            $severity = $property['latest_severity'] ?: 'none';
            $severityClass = ['critical' => 'critical', 'high' => 'critical', 'medium' => 'warning', 'low' => '', 'informational' => 'online'][$severity] ?? '';
            ?>
            <article class="card site-card">
                <div class="site-card-heading">
                    <div><span class="eyebrow"><?= htmlspecialchars(ucfirst($property['property_type']), ENT_QUOTES, 'UTF-8') ?></span><h2><?= htmlspecialchars($property['name'], ENT_QUOTES, 'UTF-8') ?></h2></div>
                    <span class="status-pill <?= $property['status'] === 'active' ? 'online' : 'warning' ?>"><?= htmlspecialchars(ucfirst($property['status']), ENT_QUOTES, 'UTF-8') ?></span>
                </div>
                <p class="site-location"><?= htmlspecialchars($property['address'] ?: 'Location not set', ENT_QUOTES, 'UTF-8') ?></p>
                <div class="site-health-line"><span>Node health</span><strong class="tabular-nums"><?= (int) $property['online_count'] ?> / <?= (int) $property['node_count'] ?> online</strong></div>
                <div class="site-health-track"><span style="width:<?= $health === null ? 0 : $health ?>%"></span></div>
                <div class="site-kpi-row">
                    <div><small>Offline / degraded</small><strong class="tabular-nums"><?= (int) $property['offline_count'] + (int) $property['degraded_count'] ?></strong></div>
                    <div><small>Latest PIR state</small><strong><?= htmlspecialchars($property['latest_pir_state'] ?: 'No reading', ENT_QUOTES, 'UTF-8') ?></strong></div>
                    <div><small>Latest severity</small><strong><span class="status-pill <?= $severityClass ?>"><?= htmlspecialchars(ucfirst($severity), ENT_QUOTES, 'UTF-8') ?></span></strong></div>
                </div>
                <div class="site-schedule">
                    <span>Arming schedule</span>
                    <strong><?= (int) ($property['armed'] ?? 0) === 1 ? 'Armed' : 'Disarmed' ?></strong>
                    <small><?= htmlspecialchars($property['schedule_label'] ?: 'Schedule not configured', ENT_QUOTES, 'UTF-8') ?></small>
                </div>
                <?php if ($property['data_source'] === 'live' && (int) $property['node_count'] > 0): ?>
                    <?php if ((int) $property['baseline_node_count'] > 0): ?><p class="baseline-note">Seeded baseline rows are labeled and excluded automatically when live hardware reports from the same sector.</p><?php endif; ?>
                <?php endif; ?>
                <div class="site-actions">
                    <a class="button secondary" href="?page=monitoring&amp;property_id=<?= (int) $property['id'] ?>">Inspect Cameras</a>
                    <a class="text-button" href="?page=alerts&amp;property_id=<?= (int) $property['id'] ?>">View Alerts</a>
                    <a class="text-button" href="?page=notifications&amp;property_id=<?= (int) $property['id'] ?>">Manage Recipients · <?= (int) $property['recipient_count'] ?></a>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php if ($canAddProperty): ?>
    <details class="card panel add-property-panel" id="add-property">
        <summary>Add Property</summary>
        <form method="post" action="?page=properties" class="device-registration-form">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(sentrixCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="create_property">
            <label class="field"><span>Site name</span><input name="name" maxlength="160" required></label>
            <label class="field"><span>Type</span><select name="property_type" required><option value="residential">Residential</option><option value="commercial">Commercial</option><option value="institutional">Institutional</option><option value="other">Other</option></select></label>
            <label class="field"><span>City / address</span><input name="address" maxlength="255" placeholder="City, country"></label>
            <button class="button primary" type="submit">Save Property</button>
        </form>
    </details>
<?php endif; ?>
