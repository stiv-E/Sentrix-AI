<?php
$cameras = [];
$queryFailed = false;

try {
    [$propertyScope, $propertyParameters] = sentrixPropertyScope($currentUser);
    $cameras = SentrixDatabase::fetchAll(
        $pdo,
        "SELECT d.name, d.model, d.connection_status, d.last_seen_at,
                p.name AS property_name
         FROM devices d
         INNER JOIN properties p ON p.id = d.property_id
         WHERE d.device_type = 'camera' AND d.deleted_at IS NULL AND d.data_source = 'live'
            AND p.deleted_at IS NULL AND {$propertyScope}
         ORDER BY d.name",
        $propertyParameters
    );
} catch (PDOException $exception) {
    error_log('SENTRIX monitoring query failed: ' . $exception->getMessage());
    $queryFailed = true;
}
$monitorStatusClasses = ['online' => 'online', 'offline' => 'critical', 'degraded' => 'warning', 'unknown' => 'warning'];
?>
<div class="page-header"><div><h1>Live monitoring</h1><p>Camera connection health and image intake status.</p></div></div>
<?php if ($queryFailed): ?>
    <div class="card panel"><span class="eyebrow">Data unavailable</span><h2>Camera status could not be loaded</h2><p>Check the database schema and application error log.</p></div>
<?php elseif (!$cameras): ?>
    <div class="card panel"><span class="eyebrow">No cameras</span><h2>No cameras are registered</h2><p>Camera health and image updates will appear after a device is assigned to a property.</p></div>
<?php else: ?>
    <div class="monitor-grid">
        <?php foreach ($cameras as $camera): $connection = (string) $camera['connection_status']; ?>
            <article class="card camera-card">
                <div class="camera-feed monitor-feed">
                    <span class="feed-live">Image intake is not connected</span>
                </div>
                <div class="camera-meta">
                    <div><strong><?= htmlspecialchars($camera['name'], ENT_QUOTES, 'UTF-8') ?></strong><small><?= htmlspecialchars($camera['property_name'], ENT_QUOTES, 'UTF-8') ?></small></div>
                    <span class="status-pill <?= $monitorStatusClasses[$connection] ?? 'warning' ?>"><?= htmlspecialchars(ucfirst($connection), ENT_QUOTES, 'UTF-8') ?></span>
                </div>
                <p class="camera-health"><?= $camera['last_seen_at'] ? 'Last check-in ' . htmlspecialchars(date('M j, g:i A', strtotime($camera['last_seen_at'])), ENT_QUOTES, 'UTF-8') : 'The device has not reported a check-in.' ?></p>
            </article>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
