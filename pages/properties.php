<?php
$properties = [];
$propertiesLoadFailed = false;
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
        }
    }
}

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
<?php if ($propertiesLoadFailed): ?>
    <div class="card panel"><span class="eyebrow">Data unavailable</span><h2>Properties could not be loaded</h2><p>Check that the latest database schema has been applied and review the application error log.</p></div>
<?php elseif (!$properties): ?>
    <div class="card panel"><span class="eyebrow">No properties</span><h2>No locations are assigned to your account</h2><p><?= ($currentUser['role'] ?? '') === 'owner' ? 'Create a property above, then register your ESP32 under Cameras & devices.' : 'Ask the account owner to create a property and assign it to your account.' ?></p></div>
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
