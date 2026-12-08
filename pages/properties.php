<?php
$properties = [];
$propertiesLoadFailed = false;

if (!$demo && $databaseStatus === 'connected') {
    try {
        $properties = SentrixDatabase::fetchAll(
            sentrixDatabase(),
            "SELECT
                p.name,
                p.property_type,
                p.address,
                p.status,
                COUNT(DISTINCT d.id) AS camera_count,
                MAX(e.occurred_at) AS last_activity
            FROM properties p
            LEFT JOIN devices d
                ON d.property_id = p.id
                AND d.device_type = 'camera'
                AND d.deleted_at IS NULL
            LEFT JOIN events e ON e.property_id = p.id
            WHERE p.deleted_at IS NULL
            GROUP BY p.id
            ORDER BY p.name"
        );
    } catch (PDOException $exception) {
        error_log('SENTRIX properties query failed: ' . $exception->getMessage());
        $propertiesLoadFailed = true;
    }
}
?>
<div class="page-header"><div><h1>Properties</h1><p>Manage locations, permissions and camera coverage.</p></div><div class="page-actions"><button class="button primary" type="button" data-modal="Add property">Add property</button></div></div>
<?php if ($demo): ?>
<div class="card table-wrap"><table class="data-table"><thead><tr><th>Property</th><th>Type</th><th>Cameras</th><th>Status</th><th>Last activity</th><th></th></tr></thead><tbody>
<tr><td><strong>Harbor Residence</strong></td><td>Residential</td><td>6</td><td><span class="status-pill online">Operational</span></td><td>2 min ago</td><td><button class="text-button" type="button" data-toast="Property selected">Open</button></td></tr>
<tr><td><strong>Central Office</strong></td><td>Commercial</td><td>8</td><td><span class="status-pill online">Operational</span></td><td>7 min ago</td><td><button class="text-button" type="button" data-toast="Property selected">Open</button></td></tr>
<tr><td><strong>West Warehouse</strong></td><td>Commercial</td><td>5</td><td><span class="status-pill warning">Review</span></td><td>18 min ago</td><td><button class="text-button" type="button" data-toast="Property selected">Open</button></td></tr>
</tbody></table></div>
<?php elseif ($databaseStatus !== 'connected'): ?>
<div class="card panel"><span class="eyebrow">Connection unavailable</span><h2>Properties could not be loaded</h2><p>Check the PHP/MySQL backend connection, or <a href="?page=properties&amp;demo=1"><strong>open demo mode</strong></a>.</p></div>
<?php elseif ($propertiesLoadFailed): ?>
<div class="card panel"><span class="eyebrow">Data unavailable</span><h2>Properties could not be loaded</h2><p>The database is connected, but the properties query failed. Check the database schema and application error log.</p></div>
<?php elseif (!$properties): ?>
<div class="card panel"><span class="eyebrow">No properties yet</span><h2>Your properties will appear here</h2><p>The database is connected, but there are no properties to display. Add a property or <a href="?page=properties&amp;demo=1"><strong>view demo mode</strong></a>.</p></div>
<?php else: ?>
<div class="card table-wrap"><table class="data-table"><thead><tr><th>Property</th><th>Type</th><th>Cameras</th><th>Status</th><th>Last activity</th><th></th></tr></thead><tbody>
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
    <td><button class="text-button" type="button" data-toast="Property selected">Open</button></td>
</tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
