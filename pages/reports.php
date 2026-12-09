<?php
$severityTotals = [];
$propertyAvailability = [];
$queryFailed = false;

try {
    [$propertyScope, $propertyParameters] = sentrixPropertyScope($currentUser);
    $severityTotals = SentrixDatabase::fetchAll(
        $pdo,
        "SELECT e.severity, COUNT(*) AS total
         FROM events e
         INNER JOIN properties p ON p.id = e.property_id
         WHERE p.deleted_at IS NULL AND e.source <> 'demonstration'
            AND e.occurred_at >= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 30 DAY)
            AND {$propertyScope}
         GROUP BY e.severity
         ORDER BY FIELD(e.severity, 'critical', 'warning', 'low', 'informational')",
        $propertyParameters
    );

    $propertyAvailability = SentrixDatabase::fetchAll(
        $pdo,
        "SELECT p.name,
                COUNT(DISTINCT CASE WHEN d.device_type = 'camera' THEN d.id END) AS camera_count,
                COUNT(DISTINCT CASE WHEN d.device_type = 'camera' AND d.connection_status = 'online' THEN d.id END) AS online_count
         FROM properties p
         LEFT JOIN devices d ON d.property_id = p.id AND d.deleted_at IS NULL AND d.data_source = 'live'
         WHERE p.deleted_at IS NULL AND {$propertyScope}
         GROUP BY p.id
         ORDER BY p.name",
        $propertyParameters
    );
} catch (PDOException $exception) {
    error_log('SENTRIX reports query failed: ' . $exception->getMessage());
    $queryFailed = true;
}
?>
<div class="page-header"><div><h1>Reports &amp; analytics</h1><p>Database-backed event totals and camera availability for the last 30 days.</p></div></div>
<?php if ($queryFailed): ?>
    <div class="card panel"><span class="eyebrow">Data unavailable</span><h2>Report data could not be loaded</h2><p>Check the database schema and application error log.</p></div>
<?php else: ?>
    <div class="secondary-grid" style="margin-top:0">
        <section class="card panel">
            <div class="panel-header"><h2>Events by severity</h2><span class="status-pill">Last 30 days</span></div>
            <?php if (!$severityTotals): ?><p class="empty-state">No events were recorded in this period.</p><?php else: ?>
                <div class="property-list">
                    <?php foreach ($severityTotals as $row): ?>
                        <div class="property-row"><span class="severity-dot <?= htmlspecialchars($row['severity'], ENT_QUOTES, 'UTF-8') ?>"></span><div><strong><?= htmlspecialchars(ucfirst($row['severity']), ENT_QUOTES, 'UTF-8') ?></strong></div><span class="status-pill"><?= (int) $row['total'] ?></span></div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
        <section class="card panel">
            <div class="panel-header"><h2>Camera availability</h2></div>
            <?php if (!$propertyAvailability): ?><p class="empty-state">No properties are assigned to your account.</p><?php else: ?>
                <div class="property-list">
                    <?php foreach ($propertyAvailability as $property): ?>
                        <?php $cameraCount = (int) $property['camera_count']; $onlineCount = (int) $property['online_count']; $percent = $cameraCount > 0 ? (int) round($onlineCount / $cameraCount * 100) : null; ?>
                        <div class="property-row"><span class="property-icon"><?= icon('camera', 18) ?></span><div><strong><?= htmlspecialchars($property['name'], ENT_QUOTES, 'UTF-8') ?></strong><small><?= $onlineCount ?> of <?= $cameraCount ?> cameras reporting online</small></div><span class="status-pill <?= $percent === 100 ? 'online' : 'warning' ?>"><?= $percent === null ? '—' : $percent . '%' ?></span></div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </div>
<?php endif; ?>
