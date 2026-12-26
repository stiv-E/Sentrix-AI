<?php
$events = [];
$queryFailed = false;
$selectedDeviceId = filter_var($_GET['device_id'] ?? null, FILTER_VALIDATE_INT);

try {
    [$propertyScope, $propertyParameters] = sentrixPropertyScope($currentUser);
    $eventSource = sentrixOperationalEventCondition('e');
    $deviceFilter = '';
    $queryParameters = $propertyParameters;
    if ($selectedDeviceId !== false && $selectedDeviceId !== null && $selectedDeviceId > 0) {
        $deviceFilter = ' AND e.device_id = ?';
        $queryParameters[] = (int) $selectedDeviceId;
    } else {
        $selectedDeviceId = null;
    }
    $events = SentrixDatabase::fetchAll(
        $pdo,
        "SELECT e.title, e.event_type, e.severity, e.description, e.occurred_at,
                e.external_reference,
                e.resolution_status, e.source,
                p.name AS property_name, d.name AS device_name
         FROM events e
         INNER JOIN properties p ON p.id = e.property_id
         LEFT JOIN devices d ON d.id = e.device_id
         WHERE p.deleted_at IS NULL AND {$eventSource}
            AND {$propertyScope}{$deviceFilter}
         ORDER BY e.occurred_at DESC
         LIMIT 100",
        $queryParameters
    );
} catch (PDOException $exception) {
    error_log('SENTRIX event history query failed: ' . $exception->getMessage());
    $queryFailed = true;
}
$severityClasses = [
    'critical' => 'critical',
    'high' => 'critical',
    'medium' => 'warning',
    'warning' => 'warning',
    'low' => '',
    'informational' => 'online',
];
?>
<div class="page-header"><div><h1>Security events</h1><p>Recorded activity and review status for your authorized properties<?= $selectedDeviceId ? ' · filtered to one device' : '' ?>.</p></div><?php if ($selectedDeviceId): ?><a class="button secondary" href="?page=events">Clear device filter</a><?php endif; ?></div>
<?php if ($queryFailed): ?>
    <div class="card panel"><span class="eyebrow">Data unavailable</span><h2>Event history could not be loaded</h2><p>Check that the latest database schema has been applied and review the application error log.</p></div>
<?php elseif (!$events): ?>
    <div class="card panel"><span class="eyebrow">No events</span><h2>No security events have been recorded</h2><p>Events will appear here after a connected device or authorized user submits activity.</p></div>
<?php else: ?>
    <div class="card table-wrap"><table class="data-table"><thead><tr><th>Event</th><th>Property</th><th>Camera / device</th><th>Severity</th><th>Time</th><th>Review status</th></tr></thead><tbody>
    <?php foreach ($events as $event): ?>
        <tr>
            <td><strong><?= htmlspecialchars($event['title'], ENT_QUOTES, 'UTF-8') ?></strong><?php if (sentrixIsBaselineEvent($event)): ?> <span class="status-pill warning">Baseline</span><?php endif; ?><?php if ($event['description']): ?><br><small><?= htmlspecialchars($event['description'], ENT_QUOTES, 'UTF-8') ?></small><?php endif; ?></td>
            <td><?= htmlspecialchars($event['property_name'], ENT_QUOTES, 'UTF-8') ?></td>
            <td><?= htmlspecialchars($event['device_name'] ?? 'Not linked', ENT_QUOTES, 'UTF-8') ?></td>
            <td><span class="status-pill <?= $severityClasses[$event['severity']] ?? '' ?>"><?= htmlspecialchars(ucfirst($event['severity']), ENT_QUOTES, 'UTF-8') ?></span></td>
            <td><?= htmlspecialchars(date('M j, Y g:i A', strtotime($event['occurred_at'])), ENT_QUOTES, 'UTF-8') ?></td>
            <td><?= htmlspecialchars(ucfirst(str_replace('_', ' ', $event['resolution_status'])), ENT_QUOTES, 'UTF-8') ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody></table></div>
<?php endif; ?>
