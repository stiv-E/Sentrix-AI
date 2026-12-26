<?php
$devices = [];
$manageableProperties = [];
$queryFailed = false;
$deviceError = '';
$deviceSetup = $_SESSION['issued_device_setup'] ?? null;
unset($_SESSION['issued_device_setup']);

try {
    $manageableProperties = sentrixManagedProperties($pdo, $currentUser);
} catch (PDOException $exception) {
    error_log('SENTRIX managed properties query failed: ' . $exception->getMessage());
    $queryFailed = true;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!sentrixVerifyCsrfToken($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        $deviceError = 'Your request expired. Refresh the page and try again.';
    } else {
        $propertyId = filter_var($_POST['property_id'] ?? null, FILTER_VALIDATE_INT);
        $name = trim((string) ($_POST['name'] ?? ''));
        $deviceKey = trim((string) ($_POST['external_device_key'] ?? ''));
        $model = trim((string) ($_POST['model'] ?? ''));

        if (
            $propertyId === false
            || $propertyId === null
            || !sentrixCanManageProperty($pdo, $currentUser, (int) $propertyId)
        ) {
            http_response_code(403);
            $deviceError = 'You cannot register a device for that property.';
        } elseif (
            $name === ''
            || strlen($name) > 160
            || !preg_match('/^[A-Za-z0-9._-]{1,190}$/', $deviceKey)
            || strlen($model) > 120
        ) {
            http_response_code(422);
            $deviceError = 'Enter a device name, a unique key using letters, numbers, dots, underscores or hyphens, and a model of at most 120 characters.';
        } else {
            $deviceToken = bin2hex(random_bytes(32));
            try {
                SentrixDatabase::prepare(
                    $pdo,
                    "INSERT INTO devices
                        (property_id, registered_by, name, external_device_key, api_token_hash,
                         device_type, model, connection_status)
                     VALUES (?, ?, ?, ?, ?, 'camera', ?, 'unknown')",
                    [
                        (int) $propertyId,
                        (int) $currentUser['id'],
                        $name,
                        $deviceKey,
                        hash('sha256', $deviceToken),
                        $model !== '' ? $model : null,
                    ]
                );
                $_SESSION['issued_device_setup'] = ['key' => $deviceKey, 'token' => $deviceToken];
                header('Location: ?page=cameras', true, 303);
                exit;
            } catch (PDOException $exception) {
                error_log('SENTRIX device registration failed: ' . $exception->getMessage());
                $deviceError = 'The device could not be registered. Check that the device key is unique and the latest database migration is applied.';
            }
        }
    }
}

try {
    [$propertyScope, $propertyParameters] = sentrixPropertyScope($currentUser);
    $devices = SentrixDatabase::fetchAll(
        $pdo,
        "SELECT d.name, d.external_device_key, d.device_type, d.model, d.firmware_version,
                d.connection_status, d.last_seen_at, p.name AS property_name
         FROM devices d
         INNER JOIN properties p ON p.id = d.property_id
         WHERE d.deleted_at IS NULL AND d.data_source = 'live'
            AND p.deleted_at IS NULL AND {$propertyScope}
         ORDER BY d.name",
        $propertyParameters
    );
} catch (PDOException $exception) {
    error_log('SENTRIX devices query failed: ' . $exception->getMessage());
    $queryFailed = true;
}
$deviceStatusClasses = ['online' => 'online', 'offline' => 'critical', 'degraded' => 'warning', 'unknown' => 'warning'];
$deviceCounts = ['online' => 0, 'offline' => 0, 'degraded' => 0, 'unknown' => 0];
foreach ($devices as $device) {
    $deviceStatus = (string) $device['connection_status'];
    $deviceCounts[$deviceStatus] = ($deviceCounts[$deviceStatus] ?? 0) + 1;
}
?>
<div class="page-header">
    <div><h1>Cameras &amp; devices</h1><p>Register ESP32 cameras and view their latest reported connection status.</p></div>
    <?php if ($manageableProperties): ?>
        <button class="button primary" id="deviceRegistrationToggle" type="button" aria-controls="deviceRegistration" aria-expanded="<?= $deviceError !== '' ? 'true' : 'false' ?>"><?= $deviceError !== '' ? 'Cancel' : 'Add device' ?></button>
    <?php endif; ?>
</div>
<?php if ($deviceSetup): ?>
    <div class="card panel" role="status">
        <span class="eyebrow">Device credential · shown once</span>
        <h2>Save this token in your ESP32 configuration</h2>
        <p>Configure your ESP32 to POST JPEG images to <code>/api/device_event.php</code> using multipart field <code>image</code> and the device key and token headers below.</p>
        <p>Device key: <code><?= htmlspecialchars($deviceSetup['key'], ENT_QUOTES, 'UTF-8') ?></code></p>
        <p>Device token: <code><?= htmlspecialchars($deviceSetup['token'], ENT_QUOTES, 'UTF-8') ?></code></p>
    </div>
<?php endif; ?>
<?php if ($deviceError !== ''): ?><div class="card panel auth-error" role="alert"><?= htmlspecialchars($deviceError, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
<?php if ($manageableProperties): ?>
    <section class="card panel device-registration" id="deviceRegistration"<?= $deviceError === '' ? ' hidden' : '' ?>>
        <div class="panel-header"><h2>Register an ESP32 camera</h2></div>
        <form method="post" action="?page=cameras" class="device-registration-form">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(sentrixCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
            <label class="field"><span>Property</span><select name="property_id" required><option value="">Select a property</option><?php foreach ($manageableProperties as $property): ?><option value="<?= (int) $property['id'] ?>"><?= htmlspecialchars($property['name'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></label>
            <label class="field"><span>Device name</span><input type="text" name="name" maxlength="160" required></label>
            <label class="field"><span>Unique device key</span><input type="text" name="external_device_key" maxlength="190" pattern="[A-Za-z0-9._-]+" required></label>
            <label class="field"><span>Model (optional)</span><input type="text" name="model" maxlength="120"></label>
            <button class="button primary" type="submit">Register device</button>
        </form>
    </section>
<?php endif; ?>
<?php if (!$queryFailed): ?>
    <div class="metric-grid device-metrics">
        <?php foreach (['online' => 'Online', 'offline' => 'Offline', 'degraded' => 'Degraded', 'unknown' => 'Awaiting check-in'] as $statusKey => $statusLabel): ?>
            <article class="card metric-card"><div class="metric-card-top"><span><?= htmlspecialchars($statusLabel, ENT_QUOTES, 'UTF-8') ?></span><span class="status-pill <?= $deviceStatusClasses[$statusKey] ?? '' ?>"><?= htmlspecialchars(ucfirst($statusKey), ENT_QUOTES, 'UTF-8') ?></span></div><strong class="metric-value"><?= (int) $deviceCounts[$statusKey] ?></strong><span class="metric-meta">Registered devices</span></article>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
<?php if ($queryFailed): ?>
    <div class="card panel"><span class="eyebrow">Data unavailable</span><h2>Devices could not be loaded</h2><p>Check that the latest database migration is applied and review the application error log.</p></div>
<?php elseif (!$devices): ?>
    <div class="card panel"><span class="eyebrow">No devices</span><h2>No devices are registered</h2><p>Once devices are registered and connected, their reported status will appear here.</p></div>
<?php else: ?>
    <div class="card table-wrap"><table class="data-table"><thead><tr><th>Device</th><th>Property</th><th>Type</th><th>Connection</th><th>Firmware</th><th>Last seen</th></tr></thead><tbody>
    <?php foreach ($devices as $device): $connection = (string) $device['connection_status']; ?>
        <tr>
            <td><strong><?= htmlspecialchars($device['name'], ENT_QUOTES, 'UTF-8') ?></strong><br><small><?= htmlspecialchars($device['external_device_key'] ?? '', ENT_QUOTES, 'UTF-8') ?></small></td>
            <td><?= htmlspecialchars($device['property_name'], ENT_QUOTES, 'UTF-8') ?></td>
            <td><?= htmlspecialchars(ucfirst($device['device_type']), ENT_QUOTES, 'UTF-8') ?></td>
            <td><span class="status-pill <?= $deviceStatusClasses[$connection] ?? 'warning' ?>"><?= htmlspecialchars(ucfirst($connection), ENT_QUOTES, 'UTF-8') ?></span></td>
            <td><?= htmlspecialchars($device['firmware_version'] ?? 'Not reported', ENT_QUOTES, 'UTF-8') ?></td>
            <td><?= $device['last_seen_at'] ? htmlspecialchars(date('M j, Y g:i A', strtotime($device['last_seen_at'])), ENT_QUOTES, 'UTF-8') : 'No check-in' ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody></table></div>
<?php endif; ?>
