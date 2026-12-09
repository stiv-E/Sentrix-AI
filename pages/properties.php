<?php
$properties = [];
$propertiesLoadFailed = false;

try {
    [$propertyScope, $propertyParameters] = sentrixPropertyScope($currentUser);
    $properties = SentrixDatabase::fetchAll(
        $pdo,
        "SELECT
            p.name, p.property_type, p.address, p.status,
            COUNT(DISTINCT d.id) AS camera_count,
            MAX(e.occurred_at) AS last_activity
         FROM properties p
         LEFT JOIN devices d
            ON d.property_id = p.id AND d.device_type = 'camera'
                AND d.deleted_at IS NULL AND d.data_source = 'live'
         LEFT JOIN events e
            ON e.property_id = p.id AND e.source <> 'demonstration'
         WHERE p.deleted_at IS NULL AND {$propertyScope}
         GROUP BY p.id
         ORDER BY p.name",
        $propertyParameters
    );
} catch (PDOException $exception) {
    error_log('SENTRIX properties query failed: ' . $exception->getMessage());
    $propertiesLoadFailed = true;
}
?>
<div class="page-header"><div><h1>Properties</h1><p>Locations and camera coverage assigned to your account.</p></div></div>
<?php if ($propertiesLoadFailed): ?>
    <div class="card panel"><span class="eyebrow">Data unavailable</span><h2>Properties could not be loaded</h2><p>Check that the latest database schema has been applied and review the application error log.</p></div>
<?php elseif (!$properties): ?>
    <div class="card panel"><span class="eyebrow">No properties</span><h2>No locations are assigned to your account</h2><p>An owner or authorized administrator can assign properties to your account.</p></div>
<?php else: ?>
    <div class="card table-wrap"><table class="data-table"><thead><tr><th>Property</th><th>Type</th><th>Cameras</th><th>Status</th><th>Last activity</th></tr></thead><tbody>
    <?php foreach ($properties as $property): ?>
        <?php
            $status = (string) $property['status'];
            $statusClass = ['active' => 'online', 'maintenance' => 'warning', 'inactive' => 'critical'][$status] ?? '';
            $lastActivity = $property['last_activity']
                ? date('M j, Y g:i A', strtotime($property['last_activity']))
                : 'No activity';
        ?>
        <tr>
            <td><strong><?= htmlspecialchars($property['name'], ENT_QUOTES, 'UTF-8') ?></strong><?php if ($property['address']): ?><br><small><?= htmlspecialchars($property['address'], ENT_QUOTES, 'UTF-8') ?></small><?php endif; ?></td>
            <td><?= htmlspecialchars(ucfirst($property['property_type']), ENT_QUOTES, 'UTF-8') ?></td>
            <td><?= (int) $property['camera_count'] ?></td>
            <td><span class="status-pill <?= $statusClass ?>"><?= htmlspecialchars(ucfirst($status), ENT_QUOTES, 'UTF-8') ?></span></td>
            <td><?= htmlspecialchars($lastActivity, ENT_QUOTES, 'UTF-8') ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody></table></div>
<?php endif; ?>
