<?php
$severityTotals = [];
$propertyAvailability = [];
$dailyEventRows = [];
$queryFailed = false;

try {
    [$propertyScope, $propertyParameters] = sentrixPropertyScope($currentUser);
    $deviceSource = sentrixOperationalDeviceCondition('d');
    $eventSource = sentrixOperationalEventCondition('e');
    $severityTotals = SentrixDatabase::fetchAll(
        $pdo,
        "SELECT e.severity, COUNT(*) AS total
         FROM events e
         INNER JOIN properties p ON p.id = e.property_id
         WHERE p.deleted_at IS NULL AND {$eventSource}
            AND e.occurred_at >= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 30 DAY)
            AND {$propertyScope}
         GROUP BY e.severity
         ORDER BY FIELD(e.severity, 'critical', 'high', 'medium', 'low', 'informational')",
        $propertyParameters
    );

    $propertyAvailability = SentrixDatabase::fetchAll(
        $pdo,
        "SELECT p.name,
                COUNT(DISTINCT CASE WHEN d.device_type = 'camera' THEN d.id END) AS camera_count,
               COUNT(DISTINCT CASE WHEN d.device_type = 'camera' AND d.connection_status = 'online' THEN d.id END) AS online_count,
               COUNT(DISTINCT CASE WHEN d.device_type = 'camera' AND d.data_source = 'simulation' THEN d.id END) AS baseline_count
         FROM properties p
         LEFT JOIN devices d ON d.property_id = p.id AND d.deleted_at IS NULL
            AND {$deviceSource}
         WHERE p.deleted_at IS NULL AND {$propertyScope}
         GROUP BY p.id
         ORDER BY p.name",
        $propertyParameters
    );

    $dailyEventRows = SentrixDatabase::fetchAll(
        $pdo,
        "SELECT DATE(e.occurred_at) AS event_date, COUNT(*) AS total
         FROM events e
         INNER JOIN properties p ON p.id = e.property_id
         WHERE p.deleted_at IS NULL AND {$eventSource}
            AND e.occurred_at >= DATE_SUB(CURRENT_DATE(), INTERVAL 13 DAY)
            AND {$propertyScope}
         GROUP BY DATE(e.occurred_at)
         ORDER BY event_date",
        $propertyParameters
    );
} catch (PDOException $exception) {
    error_log('SENTRIX reports query failed: ' . $exception->getMessage());
    $queryFailed = true;
}
$dailyEventCounts = [];
foreach ($dailyEventRows as $row) {
    $dailyEventCounts[(string) $row['event_date']] = (int) $row['total'];
}
$dailyTrend = [];
for ($dayOffset = 13; $dayOffset >= 0; $dayOffset--) {
    $day = date('Y-m-d', strtotime('-' . $dayOffset . ' days'));
    $dailyTrend[] = ['date' => $day, 'total' => $dailyEventCounts[$day] ?? 0];
}
$eventTotal = array_sum(array_map(static fn (array $row): int => (int) $row['total'], $severityTotals));
$cameraTotal = array_sum(array_map(static fn (array $row): int => (int) $row['camera_count'], $propertyAvailability));
$onlineTotal = array_sum(array_map(static fn (array $row): int => (int) $row['online_count'], $propertyAvailability));
$cameraAvailability = $cameraTotal > 0 ? (int) round($onlineTotal / $cameraTotal * 100) : null;
$chartMaximum = max(1, ...array_column($dailyTrend, 'total'));
?>
<div class="page-header"><div><h1>Reports &amp; analytics</h1><p>Database-backed operational totals. Explicitly labeled baseline rows appear only where live hardware has not superseded them.</p></div></div>
<?php if ($queryFailed): ?>
    <div class="card panel"><span class="eyebrow">Data unavailable</span><h2>Report data could not be loaded</h2><p>Check the database schema and application error log.</p></div>
<?php else: ?>
    <div class="report-summary-grid">
        <article class="card metric-card"><div class="metric-card-top"><span>Events · 30 days</span><span class="metric-icon"><?= icon('shield', 16) ?></span></div><strong class="metric-value"><?= $eventTotal ?></strong><span class="metric-meta">Recorded observations</span></article>
        <article class="card metric-card"><div class="metric-card-top"><span>Node availability</span><span class="metric-icon"><?= icon('camera', 16) ?></span></div><strong class="metric-value"><?= $cameraAvailability === null ? '—' : $cameraAvailability . '%' ?></strong><span class="metric-meta"><?= $onlineTotal ?> of <?= $cameraTotal ?> online rows (live + baseline)</span></article>
        <article class="card metric-card"><div class="metric-card-top"><span>Properties reporting</span><span class="metric-icon"><?= icon('building', 16) ?></span></div><strong class="metric-value"><?= count($propertyAvailability) ?></strong><span class="metric-meta">Authorized locations</span></article>
    </div>
    <section class="card panel">
        <div class="panel-header"><h2>Daily event activity</h2><span class="status-pill">Last 14 days</span></div>
        <?php if (!$eventTotal): ?><p class="empty-state">No events were recorded in the last 30 days.</p><?php else: ?>
            <div class="report-chart" role="img" aria-label="Daily security event totals for the last 14 days">
                <?php foreach ($dailyTrend as $point): $barHeight = max(3, (int) round((int) $point['total'] / $chartMaximum * 115)); ?>
                    <div class="report-chart-column" title="<?= htmlspecialchars(date('M j', strtotime($point['date'])) . ': ' . $point['total'] . ' events', ENT_QUOTES, 'UTF-8') ?>">
                        <strong><?= (int) $point['total'] ?></strong>
                        <div class="report-chart-bar" style="height:<?= $barHeight ?>px"></div>
                        <small><?= htmlspecialchars(date('M j', strtotime($point['date'])), ENT_QUOTES, 'UTF-8') ?></small>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
    <div class="secondary-grid" style="margin-top:0">
        <section class="card panel">
            <div class="panel-header"><h2>Events by severity</h2><span class="status-pill">Last 30 days</span></div>
            <?php if (!$severityTotals): ?><p class="empty-state">No events were recorded in this period.</p><?php else: ?>
                <div class="property-list">
                    <?php foreach ($severityTotals as $row): $severityTotal = (int) $row['total']; $severityPercent = $eventTotal > 0 ? (int) round($severityTotal / $eventTotal * 100) : 0; ?>
                        <div class="report-severity-row"><div class="report-severity-heading"><span><span class="severity-dot <?= htmlspecialchars($row['severity'], ENT_QUOTES, 'UTF-8') ?>"></span> <?= htmlspecialchars(ucfirst($row['severity']), ENT_QUOTES, 'UTF-8') ?></span><strong><?= $severityTotal ?> <small><?= $severityPercent ?>%</small></strong></div><div class="severity-track"><div class="severity-fill" style="width:<?= $severityPercent ?>%"></div></div></div>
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
                        <div class="property-row"><span class="property-icon"><?= icon('camera', 18) ?></span><div><strong><?= htmlspecialchars($property['name'], ENT_QUOTES, 'UTF-8') ?><?php if ((int) $property['baseline_count'] > 0): ?> <span class="status-pill warning">Baseline</span><?php endif; ?></strong><small><?= $onlineCount ?> of <?= $cameraCount ?> nodes online</small></div><span class="status-pill <?= $percent === 100 ? 'online' : 'warning' ?>"><?= $percent === null ? '—' : $percent . '%' ?></span></div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </div>
<?php endif; ?>
