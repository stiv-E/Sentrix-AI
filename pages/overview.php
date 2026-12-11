<?php
$stats = [
    'properties' => 0,
    'online_cameras' => 0,
    'offline_cameras' => 0,
    'events_today' => 0,
    'open_alerts' => 0,
];
$cameras = [];
$events = [];
$properties = [];
$severityCounts = [];
$dataError = false;

try {
    [$propertyScope, $propertyParameters] = sentrixPropertyScope($currentUser);
    $deviceSource = sentrixOperationalDeviceCondition('d');
    $eventSource = sentrixOperationalEventCondition('e');
    $stats = SentrixDatabase::fetchOne(
        $pdo,
        "SELECT
            COUNT(DISTINCT p.id) AS properties,
            COUNT(DISTINCT CASE
                WHEN d.device_type = 'camera' AND d.connection_status = 'online' THEN d.id
            END) AS online_cameras,
            COUNT(DISTINCT CASE
                WHEN d.device_type = 'camera' AND d.connection_status IN ('offline', 'degraded') THEN d.id
            END) AS offline_cameras,
            COUNT(DISTINCT CASE
                WHEN d.device_type = 'camera' AND d.data_source = 'simulation' THEN d.id
            END) AS baseline_cameras
        FROM properties p
        LEFT JOIN devices d ON d.property_id = p.id AND d.deleted_at IS NULL
            AND {$deviceSource}
        WHERE p.deleted_at IS NULL AND {$propertyScope}",
        $propertyParameters
    ) ?? $stats;

    $stats['events_today'] = (int) (SentrixDatabase::fetchOne(
        $pdo,
        "SELECT COUNT(*) AS total
         FROM events e
         INNER JOIN properties p ON p.id = e.property_id
         WHERE p.deleted_at IS NULL
            AND {$eventSource}
            AND e.occurred_at >= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 24 HOUR)
            AND {$propertyScope}",
        $propertyParameters
    )['total'] ?? 0);

    $stats['open_alerts'] = (int) (SentrixDatabase::fetchOne(
        $pdo,
        "SELECT COUNT(*) AS total
         FROM alerts a
         INNER JOIN properties p ON p.id = a.property_id
         LEFT JOIN events e ON e.id = a.event_id
         WHERE p.deleted_at IS NULL
            AND a.review_status IN ('unreviewed', 'acknowledged')
            AND (a.event_id IS NULL OR {$eventSource})
            AND {$propertyScope}",
        $propertyParameters
    )['total'] ?? 0);

    $cameras = SentrixDatabase::fetchAll(
        $pdo,
        "SELECT d.name, d.model, d.data_source, d.connection_status, d.last_seen_at, p.name AS property_name
         FROM devices d
         INNER JOIN properties p ON p.id = d.property_id
         WHERE d.device_type = 'camera' AND d.deleted_at IS NULL AND {$deviceSource}
            AND p.deleted_at IS NULL AND {$propertyScope}
         ORDER BY d.last_seen_at DESC, d.name
         LIMIT 4",
        $propertyParameters
    );

    $events = SentrixDatabase::fetchAll(
        $pdo,
        "SELECT e.title, e.external_reference, e.severity, e.occurred_at, e.resolution_status,
                p.name AS property_name, d.name AS device_name
         FROM events e
         INNER JOIN properties p ON p.id = e.property_id
         LEFT JOIN devices d ON d.id = e.device_id
         WHERE p.deleted_at IS NULL AND {$eventSource}
            AND {$propertyScope}
         ORDER BY e.occurred_at DESC
         LIMIT 5",
        $propertyParameters
    );

    $properties = SentrixDatabase::fetchAll(
        $pdo,
        "SELECT p.name, p.property_type, p.status,
                COUNT(DISTINCT CASE WHEN d.device_type = 'camera' THEN d.id END) AS camera_count,
                MAX(e.occurred_at) AS last_activity
         FROM properties p
         LEFT JOIN devices d ON d.property_id = p.id AND d.deleted_at IS NULL
            AND {$deviceSource}
         LEFT JOIN events e ON e.property_id = p.id AND {$eventSource}
         WHERE p.deleted_at IS NULL AND {$propertyScope}
         GROUP BY p.id
         ORDER BY p.name
         LIMIT 4",
        $propertyParameters
    );

    $severityCounts = SentrixDatabase::fetchAll(
        $pdo,
        "SELECT e.severity, COUNT(*) AS total
         FROM events e
         INNER JOIN properties p ON p.id = e.property_id
         WHERE p.deleted_at IS NULL AND {$eventSource}
            AND e.occurred_at >= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 7 DAY)
            AND {$propertyScope}
         GROUP BY e.severity
         ORDER BY FIELD(e.severity, 'critical', 'high', 'medium', 'low', 'informational')",
        $propertyParameters
    );
} catch (PDOException $exception) {
    error_log('SENTRIX overview query failed: ' . $exception->getMessage());
    $dataError = true;
}

$statusClasses = ['online' => 'online', 'offline' => 'critical', 'degraded' => 'warning', 'unknown' => 'warning'];
?>
<div class="page-header">
    <div><h1>Security overview</h1><p>Current status and recorded activity for your authorized properties.</p></div>
    <div class="page-actions"><a class="button secondary" href="?page=reports">View reports</a><a class="button primary" href="?page=cameras">View devices</a></div>
</div>
<?php if ($dataError): ?>
    <div class="card panel"><span class="eyebrow">Data unavailable</span><h2>Dashboard records could not be loaded</h2><p>The database is reachable, but a dashboard query failed. Check the installed schema and application error log.</p></div>
<?php else: ?>
    <div class="metric-grid">
        <article class="card metric-card"><div class="metric-card-top"><span>Properties</span><span class="metric-icon"><?= icon('building', 16) ?></span></div><strong class="metric-value"><?= (int) $stats['properties'] ?></strong><span class="metric-meta">Authorized locations</span></article>
        <article class="card metric-card"><div class="metric-card-top"><span>Online cameras</span><span class="metric-icon"><?= icon('camera', 16) ?></span></div><strong class="metric-value"><?= (int) $stats['online_cameras'] ?></strong><span class="metric-meta"><?= (int) $stats['baseline_cameras'] > 0 ? 'Includes labeled baseline nodes' : 'Authenticated live-device status' ?></span></article>
        <article class="card metric-card"><div class="metric-card-top"><span>Offline / degraded</span><span class="metric-icon"><?= icon('camera', 16) ?></span></div><strong class="metric-value"><?= (int) $stats['offline_cameras'] ?></strong><span class="metric-meta">Current device status</span></article>
        <article class="card metric-card"><div class="metric-card-top"><span>Events · 24h</span><span class="metric-icon"><?= icon('shield', 16) ?></span></div><strong class="metric-value"><?= (int) $stats['events_today'] ?></strong><span class="metric-meta">Live + labeled baseline records</span></article>
        <article class="card metric-card"><div class="metric-card-top"><span>Open alerts</span><span class="metric-icon"><?= icon('bell', 16) ?></span></div><strong class="metric-value"><?= (int) $stats['open_alerts'] ?></strong><span class="metric-meta">Baseline entries are labeled and suppressed</span></article>
    </div>

    <div class="dashboard-grid">
        <section class="card panel">
            <div class="panel-header"><h2>Camera status</h2><a href="?page=monitoring">All devices</a></div>
            <?php if (!$cameras): ?><p class="empty-state">No camera devices are registered for your properties.</p><?php else: ?>
                <div class="property-list">
                    <?php foreach ($cameras as $camera): $cameraStatus = (string) $camera['connection_status']; ?>
                        <div class="property-row">
                            <span class="property-icon"><?= icon('camera', 18) ?></span>
                            <div><strong><?= htmlspecialchars($camera['name'], ENT_QUOTES, 'UTF-8') ?><?php if ($camera['data_source'] === 'simulation'): ?> <span class="status-pill warning">Baseline</span><?php endif; ?></strong><small><?= htmlspecialchars($camera['property_name'], ENT_QUOTES, 'UTF-8') ?> · <?= $camera['last_seen_at'] ? 'Last seen ' . htmlspecialchars(date('M j, g:i A', strtotime($camera['last_seen_at'])), ENT_QUOTES, 'UTF-8') : 'No device check-in recorded' ?></small></div>
                            <span class="status-pill <?= $statusClasses[$cameraStatus] ?? 'warning' ?>"><?= htmlspecialchars(ucfirst($cameraStatus), ENT_QUOTES, 'UTF-8') ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
        <section class="card panel">
            <div class="panel-header"><h2>Recent security events</h2><a href="?page=events">Event history</a></div>
            <?php if (!$events): ?><p class="empty-state">No security events have been recorded.</p><?php else: ?>
                <div class="event-list">
                    <?php foreach ($events as $event): ?>
                        <div class="event-row">
                            <span class="severity-dot <?= htmlspecialchars($event['severity'], ENT_QUOTES, 'UTF-8') ?>"></span>
                            <div class="event-copy"><strong><?= htmlspecialchars($event['title'], ENT_QUOTES, 'UTF-8') ?><?php if (sentrixIsBaselineEvent($event)): ?> <span class="status-pill warning">Baseline</span><?php endif; ?></strong><small><?= htmlspecialchars(trim($event['property_name'] . ($event['device_name'] ? ' · ' . $event['device_name'] : '')), ENT_QUOTES, 'UTF-8') ?></small></div>
                            <time class="event-time"><?= htmlspecialchars(date('M j, g:i A', strtotime($event['occurred_at'])), ENT_QUOTES, 'UTF-8') ?></time>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </div>

    <div class="secondary-grid">
        <section class="card panel">
            <div class="panel-header"><h2>Event severity · 7 days</h2><a href="?page=reports">Reports</a></div>
            <?php if (!$severityCounts): ?><p class="empty-state">No event trends are available yet.</p><?php else: ?>
                <div class="property-list">
                    <?php foreach ($severityCounts as $row): ?>
                        <div class="property-row"><span class="severity-dot <?= htmlspecialchars($row['severity'], ENT_QUOTES, 'UTF-8') ?>"></span><div><strong><?= htmlspecialchars(ucfirst($row['severity']), ENT_QUOTES, 'UTF-8') ?></strong></div><span class="status-pill"><?= (int) $row['total'] ?></span></div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
        <section class="card panel">
            <div class="panel-header"><h2>Property status</h2><a href="?page=properties">Manage properties</a></div>
            <?php if (!$properties): ?><p class="empty-state">No properties are assigned to your account.</p><?php else: ?>
                <div class="property-list">
                    <?php foreach ($properties as $property): ?>
                        <div class="property-row"><span class="property-icon"><?= icon('building', 18) ?></span><div><strong><?= htmlspecialchars($property['name'], ENT_QUOTES, 'UTF-8') ?></strong><small><?= (int) $property['camera_count'] ?> cameras · <?= htmlspecialchars(ucfirst($property['property_type']), ENT_QUOTES, 'UTF-8') ?></small></div><span class="status-pill <?= $property['status'] === 'active' ? 'online' : 'warning' ?>"><?= htmlspecialchars(ucfirst($property['status']), ENT_QUOTES, 'UTF-8') ?></span></div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </div>
<?php endif; ?>
