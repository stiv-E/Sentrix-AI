<?php

declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'AuditLog.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'DeviceCommunication.php';

$devices = [];
$manageableProperties = [];
$communicationsByDevice = [];
$queryFailed = false;
$deviceError = '';
$deviceSetup = $_SESSION['issued_device_setup'] ?? null;
$deviceNotice = $_SESSION['device_notice'] ?? '';
unset($_SESSION['issued_device_setup'], $_SESSION['device_notice']);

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
        $action = trim((string) ($_POST['action'] ?? ''));
        $deviceId = filter_var($_POST['device_id'] ?? null, FILTER_VALIDATE_INT);
        try {
            if ($action === 'create') {
                $propertyId = filter_var($_POST['property_id'] ?? null, FILTER_VALIDATE_INT);
                $name = trim((string) ($_POST['name'] ?? ''));
                $model = trim((string) ($_POST['model'] ?? ''));
                $location = trim((string) ($_POST['camera_location'] ?? ''));
                $description = trim((string) ($_POST['description'] ?? ''));
                if (
                    $propertyId === false
                    || $propertyId === null
                    || !sentrixCanManageProperty($pdo, $currentUser, (int) $propertyId)
                ) {
                    throw new DomainException('You cannot register a device for that property.');
                }
                if (
                    $name === ''
                    || strlen($name) > 160
                    || strlen($model) > 120
                    || strlen($location) > 160
                    || strlen($description) > 2000
                ) {
                    throw new InvalidArgumentException('Enter a device name and keep the model, camera location and description within their limits.');
                }

                $externalDeviceId = 'SNX-' . strtoupper(bin2hex(random_bytes(12)));
                $deviceToken = bin2hex(random_bytes(32));
                $pdo->beginTransaction();
                SentrixDatabase::prepare(
                    $pdo,
                    "INSERT INTO devices
                        (property_id, registered_by, name, external_device_key, api_token_hash,
                         camera_location, description, device_type, model, connection_status)
                     VALUES (?, ?, ?, ?, ?, ?, ?, 'camera', ?, 'unknown')",
                    [
                        (int) $propertyId,
                        (int) $currentUser['id'],
                        $name,
                        $externalDeviceId,
                        hash('sha256', $deviceToken),
                        $location !== '' ? $location : null,
                        $description !== '' ? $description : null,
                        $model !== '' ? $model : null,
                    ]
                );
                $newDeviceId = (int) $pdo->lastInsertId();
                sentrixWriteAuditLog(
                    $pdo,
                    (int) $currentUser['id'],
                    (int) $propertyId,
                    'device.registered',
                    'device',
                    $newDeviceId,
                    ['device_id' => $externalDeviceId]
                );
                $pdo->commit();
                $_SESSION['issued_device_setup'] = ['id' => $externalDeviceId, 'token' => $deviceToken];
                $_SESSION['device_notice'] = 'Device registered. Save the one-time token before leaving this page.';
                header('Location: ?page=cameras', true, 303);
                exit;
            }

            if (!in_array($action, ['edit', 'rotate', 'revoke', 'deactivate', 'reactivate'], true)
                || $deviceId === false || $deviceId === null || $deviceId <= 0
            ) {
                throw new InvalidArgumentException('Select a valid device action.');
            }

            $deviceRecord = SentrixDatabase::fetchOne(
                $pdo,
                "SELECT id, property_id, external_device_key
                 FROM devices
                 WHERE id = ? AND device_type = 'camera' AND deleted_at IS NULL
                    AND data_source = 'live'",
                [(int) $deviceId]
            );
            if (
                $deviceRecord === null
                || !sentrixCanManageProperty($pdo, $currentUser, (int) $deviceRecord['property_id'])
            ) {
                throw new DomainException('You cannot manage that device.');
            }

            if ($action === 'edit') {
                $newPropertyId = filter_var($_POST['property_id'] ?? null, FILTER_VALIDATE_INT);
                $name = trim((string) ($_POST['name'] ?? ''));
                $model = trim((string) ($_POST['model'] ?? ''));
                $location = trim((string) ($_POST['camera_location'] ?? ''));
                $description = trim((string) ($_POST['description'] ?? ''));
                if (
                    $newPropertyId === false
                    || $newPropertyId === null
                    || !sentrixCanManageProperty($pdo, $currentUser, (int) $newPropertyId)
                ) {
                    throw new DomainException('You cannot assign the device to that property.');
                }
                if (
                    $name === ''
                    || strlen($name) > 160
                    || strlen($model) > 120
                    || strlen($location) > 160
                    || strlen($description) > 2000
                ) {
                    throw new InvalidArgumentException('Enter a device name and keep the model, camera location and description within their limits.');
                }
                SentrixDatabase::prepare(
                    $pdo,
                    'UPDATE devices
                     SET property_id = ?, name = ?, model = ?, camera_location = ?, description = ?,
                         updated_at = CURRENT_TIMESTAMP
                     WHERE id = ?',
                    [
                        (int) $newPropertyId,
                        $name,
                        $model !== '' ? $model : null,
                        $location !== '' ? $location : null,
                        $description !== '' ? $description : null,
                        (int) $deviceId,
                    ]
                );
                sentrixWriteAuditLog(
                    $pdo,
                    (int) $currentUser['id'],
                    (int) $newPropertyId,
                    'device.updated',
                    'device',
                    (int) $deviceId
                );
                $_SESSION['device_notice'] = 'Device details updated.';
            } elseif ($action === 'rotate') {
                $deviceToken = bin2hex(random_bytes(32));
                SentrixDatabase::prepare(
                    $pdo,
                    'UPDATE devices SET api_token_hash = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?',
                    [hash('sha256', $deviceToken), (int) $deviceId]
                );
                sentrixWriteAuditLog(
                    $pdo,
                    (int) $currentUser['id'],
                    (int) $deviceRecord['property_id'],
                    'device.token_rotated',
                    'device',
                    (int) $deviceId
                );
                $_SESSION['issued_device_setup'] = [
                    'id' => (string) $deviceRecord['external_device_key'],
                    'token' => $deviceToken,
                ];
                $_SESSION['device_notice'] = 'Credentials rotated. The old token is no longer valid.';
            } elseif ($action === 'revoke') {
                SentrixDatabase::prepare(
                    $pdo,
                    "UPDATE devices SET api_token_hash = NULL, connection_status = 'unknown',
                        updated_at = CURRENT_TIMESTAMP WHERE id = ?",
                    [(int) $deviceId]
                );
                sentrixWriteAuditLog(
                    $pdo,
                    (int) $currentUser['id'],
                    (int) $deviceRecord['property_id'],
                    'device.token_revoked',
                    'device',
                    (int) $deviceId
                );
                $_SESSION['device_notice'] = 'Device credentials revoked. Generate a new token before reconnecting this device.';
            } else {
                $active = $action === 'reactivate' ? 1 : 0;
                SentrixDatabase::prepare(
                    $pdo,
                    "UPDATE devices
                     SET is_active = ?, connection_status = 'unknown', updated_at = CURRENT_TIMESTAMP
                     WHERE id = ?",
                    [$active, (int) $deviceId]
                );
                sentrixWriteAuditLog(
                    $pdo,
                    (int) $currentUser['id'],
                    (int) $deviceRecord['property_id'],
                    $active ? 'device.reactivated' : 'device.deactivated',
                    'device',
                    (int) $deviceId
                );
                $_SESSION['device_notice'] = $active
                    ? 'Device reactivated. Ensure it has a valid token before connecting.'
                    : 'Device deactivated. Its credentials will no longer authenticate.';
            }

            header('Location: ?page=cameras', true, 303);
            exit;
        } catch (DomainException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            http_response_code(403);
            $deviceError = $exception->getMessage();
        } catch (InvalidArgumentException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            http_response_code(422);
            $deviceError = $exception->getMessage();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('SENTRIX device management failed: ' . $exception->getMessage());
            $deviceError = 'The device change could not be saved. Check the database migration and application log.';
        }
    }
}

$heartbeatTimeout = sentrixDeviceHeartbeatTimeout();
try {
    sentrixRefreshDeviceStatuses($pdo);

    [$propertyScope, $propertyParameters] = sentrixPropertyScope($currentUser);
    $deviceSource = sentrixOperationalDeviceCondition('d');
    $devices = SentrixDatabase::fetchAll(
        $pdo,
        "SELECT d.id, d.name, d.external_device_key, d.device_type, d.data_source,
                d.model, d.firmware_version,
                d.connection_status, d.last_seen_at, d.camera_location, d.description, d.is_active,
                (d.api_token_hash IS NOT NULL) AS has_token,
                p.id AS property_id, p.name AS property_name,
                ei.id AS latest_image_id, ei.captured_at AS latest_image_captured_at,
                ei.created_at AS latest_image_received_at,
                (SELECT dc.received_at
                 FROM device_communications dc
                 WHERE dc.device_id = d.id AND dc.outcome = 'authentication_failed'
                    AND dc.received_at >= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 10 MINUTE)
                 ORDER BY dc.received_at DESC LIMIT 1) AS latest_auth_failure_at,
                (SELECT dc.received_at
                 FROM device_communications dc
                 WHERE dc.device_id = d.id AND dc.outcome IN ('failed', 'rejected', 'rate_limited')
                    AND dc.received_at >= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 10 MINUTE)
                 ORDER BY dc.received_at DESC LIMIT 1) AS latest_error_at
         FROM devices d
         INNER JOIN properties p ON p.id = d.property_id
         LEFT JOIN event_images ei
            ON ei.id = (
                SELECT latest_image.id
                FROM event_images latest_image
                WHERE latest_image.device_id = d.id
                    AND EXISTS (
                        SELECT 1 FROM events latest_event
                        WHERE latest_event.id = latest_image.event_id
                            AND latest_event.source = 'physical_device'
                    )
                ORDER BY latest_image.created_at DESC, latest_image.id DESC
                LIMIT 1
            )
         WHERE d.device_type = 'camera' AND d.deleted_at IS NULL AND {$deviceSource}
            AND p.deleted_at IS NULL AND {$propertyScope}
         ORDER BY d.is_active DESC, d.name",
        $propertyParameters
    );

    if ($devices) {
        $deviceIds = array_map(static fn (array $device): int => (int) $device['id'], $devices);
        $placeholders = implode(',', array_fill(0, count($deviceIds), '?'));
        $communications = SentrixDatabase::fetchAll(
            $pdo,
            "SELECT device_id, request_type, outcome, http_status, detail, received_at, is_simulated
             FROM device_communications
             WHERE device_id IN ({$placeholders})
             ORDER BY received_at DESC LIMIT 300",
            $deviceIds
        );
        foreach ($communications as $communication) {
            $communicationsByDevice[(int) $communication['device_id']][] = $communication;
        }
    }
} catch (PDOException $exception) {
    error_log('SENTRIX devices query failed: ' . $exception->getMessage());
    $queryFailed = true;
}

$deviceCounts = ['online' => 0, 'offline' => 0, 'degraded' => 0, 'unknown' => 0, 'authentication_failed' => 0];
foreach ($devices as &$device) {
    $status = (string) $device['connection_status'];
    if ($device['data_source'] === 'simulation') {
        $status = (string) $device['connection_status'];
    } elseif (!(bool) $device['is_active']) {
        $status = 'inactive';
    } elseif (!(bool) $device['has_token']) {
        $status = 'authentication_failed';
    } elseif (
        $device['latest_auth_failure_at'] !== null
        && ($device['last_seen_at'] === null || strtotime($device['latest_auth_failure_at']) > strtotime($device['last_seen_at']))
    ) {
        $status = 'authentication_failed';
    } elseif (
        $device['latest_error_at'] !== null
        && ($device['last_seen_at'] === null || strtotime($device['latest_error_at']) > strtotime($device['last_seen_at']))
    ) {
        $status = 'degraded';
    }
    $device['display_status'] = $status;
    if (array_key_exists($status, $deviceCounts)) {
        $deviceCounts[$status]++;
    }
}
unset($device);

$firmwareConfig = [
    '#define SENTRIX_WIFI_SSID ""',
    '#define SENTRIX_WIFI_PASSWORD ""',
    '#define SENTRIX_API_BASE_URL "https://YOUR-SENTRIX-HOST"',
    '#define SENTRIX_DEVICE_ID "' . (string) ($deviceSetup['id'] ?? 'YOUR_DEVICE_ID') . '"',
    '#define SENTRIX_DEVICE_TOKEN "' . (string) ($deviceSetup['token'] ?? 'YOUR_DEVICE_TOKEN') . '"',
    '#define SENTRIX_ROOT_CA "PASTE_YOUR_SERVER_ROOT_CA_HERE"',
];
$firmwareConfigText = implode("\n", $firmwareConfig);
$deviceStatusLabels = [
    'online' => 'Online',
    'offline' => 'Offline',
    'degraded' => 'Degraded',
    'unknown' => 'Awaiting first check-in',
    'authentication_failed' => 'Authentication failed',
    'inactive' => 'Inactive',
];
$deviceStatusClasses = [
    'online' => 'online',
    'offline' => 'critical',
    'degraded' => 'warning',
    'unknown' => 'warning',
    'authentication_failed' => 'critical',
    'inactive' => 'warning',
];
?>
<div class="page-header">
<<<<<<< HEAD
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
=======
    <div><h1>Cameras &amp; devices</h1><p>Provision cameras, manage per-device credentials, and review authenticated connection activity.</p></div>
</div>
<?php if ($deviceNotice !== ''): ?><div class="card panel" role="status"><?= htmlspecialchars($deviceNotice, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
<?php if ($deviceError !== ''): ?><div class="card panel auth-error" role="alert"><?= htmlspecialchars($deviceError, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>

<?php if ($deviceSetup): ?>
    <section class="card panel" role="status">
        <span class="eyebrow">One-time credentials · save before leaving</span>
        <h2>Provision <?= htmlspecialchars((string) $deviceSetup['id'], ENT_QUOTES, 'UTF-8') ?></h2>
        <p>This authentication token is shown only once. The server stores its SHA-256 hash; it cannot be retrieved after this page.</p>
        <p>Device ID: <code><?= htmlspecialchars((string) $deviceSetup['id'], ENT_QUOTES, 'UTF-8') ?></code>
            <button type="button" class="text-button" data-copy-value="<?= htmlspecialchars((string) $deviceSetup['id'], ENT_QUOTES, 'UTF-8') ?>">Copy ID</button>
        </p>
        <p>Device token: <code><?= htmlspecialchars((string) $deviceSetup['token'], ENT_QUOTES, 'UTF-8') ?></code>
            <button type="button" class="text-button" data-copy-value="<?= htmlspecialchars((string) $deviceSetup['token'], ENT_QUOTES, 'UTF-8') ?>">Copy token</button>
        </p>
        <label class="field" for="firmwareConfigText">Copy this template into your private <code>sentrix_config.h</code>; fill in Wi-Fi and HTTPS CA settings on your computer.</label>
        <textarea id="firmwareConfigText" rows="7" readonly><?= htmlspecialchars($firmwareConfigText, ENT_QUOTES, 'UTF-8') ?></textarea>
        <button type="button" class="button secondary" data-copy-config>Copy firmware configuration</button>
>>>>>>> 4995e56bb80db870515be02cca58c1b7839b9f46
    </section>
<?php endif; ?>

<section class="card panel">
    <div class="panel-header"><h2>Connection wizard</h2><span class="status-pill warning">Snapshot uploads · not continuous video</span></div>
    <ol class="device-wizard">
        <li>Create a device below and assign it to the correct property.</li>
        <li>SENTRIX generates a unique Device ID and a one-time authentication token.</li>
        <li>Copy the credentials now. A token is never shown again; rotate it if it is lost.</li>
        <li>Copy the configuration template into <code>firmware/esp32-cam/sentrix_config.h</code>.</li>
        <li>Set Wi-Fi credentials, HTTPS API base URL, and the trusted server root CA in that private file.</li>
        <li>Install the Arduino ESP32 camera libraries and check the camera pin map for your board variant.</li>
        <li>Upload the firmware. Configure a motion input only if an external PIR sensor is actually connected.</li>
        <li>Connect the board to Wi-Fi and ensure its clock is synchronized for timestamp validation.</li>
        <li>Confirm an authenticated heartbeat appears below; a device is not shown as connected before that request succeeds.</li>
        <li>Open Live Monitoring to view received snapshots. A periodic JPEG upload is not a continuous stream.</li>
    </ol>
    <p><a href="firmware/esp32-cam/README.md">Open ESP32-CAM firmware integration guide</a></p>
    <label class="field" for="firmwareConfigExample">Configuration example (copyable; placeholders only)</label>
    <textarea id="firmwareConfigExample" rows="7" readonly><?= htmlspecialchars(implode("\n", [
        '#define SENTRIX_WIFI_SSID ""',
        '#define SENTRIX_WIFI_PASSWORD ""',
        '#define SENTRIX_API_BASE_URL "https://YOUR-SENTRIX-HOST"',
        '#define SENTRIX_DEVICE_ID "YOUR_DEVICE_ID"',
        '#define SENTRIX_DEVICE_TOKEN "YOUR_DEVICE_TOKEN"',
        '#define SENTRIX_ROOT_CA "PASTE_YOUR_SERVER_ROOT_CA_HERE"',
    ]), ENT_QUOTES, 'UTF-8') ?></textarea>
    <button type="button" class="button secondary" data-copy-example>Copy placeholder example</button>
</section>

<?php if ($manageableProperties): ?>
    <section class="card panel device-registration">
        <div class="panel-header"><h2>Register an ESP32-CAM</h2><span class="status-pill online">Owner-authorized properties</span></div>
        <form method="post" action="?page=cameras" class="device-registration-form">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(sentrixCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="create">
            <label class="field"><span>Property</span><select name="property_id" required><option value="">Select a property</option><?php foreach ($manageableProperties as $property): ?><option value="<?= (int) $property['id'] ?>"><?= htmlspecialchars($property['name'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></label>
            <label class="field"><span>Device name</span><input type="text" name="name" maxlength="160" required></label>
            <label class="field"><span>Camera location (optional)</span><input type="text" name="camera_location" maxlength="160" placeholder="e.g. North entrance"></label>
            <label class="field"><span>Model / board variant (optional)</span><input type="text" name="model" maxlength="120"></label>
            <label class="field"><span>Description (optional)</span><textarea name="description" rows="2" maxlength="2000"></textarea></label>
            <button class="button primary" type="submit">Register and generate credentials</button>
        </form>
    </section>
<?php else: ?>
    <section class="card panel"><h2>No manageable properties</h2><p>An owner or authorized property manager must assign you device-management permissions before you can register cameras.</p></section>
<?php endif; ?>

<div class="metric-grid device-metrics">
    <?php foreach ([
        'online' => 'Online',
        'offline' => 'Offline',
        'degraded' => 'Degraded',
        'unknown' => 'Awaiting first check-in',
        'authentication_failed' => 'Authentication failed',
    ] as $statusKey => $statusLabel): ?>
        <article class="card metric-card"><div class="metric-card-top"><span><?= htmlspecialchars($statusLabel, ENT_QUOTES, 'UTF-8') ?></span><span class="status-pill <?= $deviceStatusClasses[$statusKey] ?>"><?= htmlspecialchars($statusLabel, ENT_QUOTES, 'UTF-8') ?></span></div><strong class="metric-value"><?= (int) $deviceCounts[$statusKey] ?></strong><span class="metric-meta">Authorized cameras</span></article>
    <?php endforeach; ?>
</div>

<?php if ($queryFailed): ?>
    <div class="card panel"><span class="eyebrow">Data unavailable</span><h2>Devices could not be loaded</h2><p>Apply database migration 003 and review the application error log.</p></div>
<?php elseif (!$devices): ?>
    <div class="card panel"><span class="eyebrow">No devices</span><h2>No cameras are registered</h2><p>Registered cameras will appear here after you add them to a property.</p></div>
<?php else: ?>
    <div class="card table-wrap"><table class="data-table"><thead><tr><th>Device</th><th>Property / location</th><th>Connection</th><th>Latest snapshot</th><th>Last communication</th><th>Manage</th></tr></thead><tbody>
    <?php foreach ($devices as $device):
        $status = (string) $device['display_status'];
        $deviceComms = $communicationsByDevice[(int) $device['id']] ?? [];
    ?>
        <tr>
            <td><strong><?= htmlspecialchars($device['name'], ENT_QUOTES, 'UTF-8') ?></strong><?php if ($device['data_source'] === 'simulation'): ?> <span class="status-pill warning">Baseline</span><?php endif; ?><br><small><?= htmlspecialchars($device['external_device_key'], ENT_QUOTES, 'UTF-8') ?></small><br><small><?= htmlspecialchars($device['model'] ?: 'ESP32-CAM', ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars($device['firmware_version'] ?: 'Firmware not reported', ENT_QUOTES, 'UTF-8') ?></small></td>
            <td><?= htmlspecialchars($device['property_name'], ENT_QUOTES, 'UTF-8') ?><br><small><?= htmlspecialchars($device['camera_location'] ?: 'Location not set', ENT_QUOTES, 'UTF-8') ?></small></td>
            <td><span class="status-pill <?= $deviceStatusClasses[$status] ?? 'warning' ?>"><?= htmlspecialchars($deviceStatusLabels[$status] ?? ucfirst($status), ENT_QUOTES, 'UTF-8') ?></span><br><small>Heartbeat timeout: <?= (int) $heartbeatTimeout ?>s</small></td>
            <td><?php if ($device['latest_image_id'] !== null): ?><a href="api/device_image.php?image=<?= (int) $device['latest_image_id'] ?>" target="_blank" rel="noopener">View snapshot</a><br><small>Captured: <?= htmlspecialchars($device['latest_image_captured_at'] ?: 'Time not reported', ENT_QUOTES, 'UTF-8') ?><br>Received: <?= htmlspecialchars($device['latest_image_received_at'], ENT_QUOTES, 'UTF-8') ?></small><?php else: ?>No image received<?php endif; ?></td>
            <td><?= $device['last_seen_at'] ? htmlspecialchars($device['last_seen_at'], ENT_QUOTES, 'UTF-8') : 'Awaiting first authenticated check-in' ?><br>
            <details><summary>Activity (<?= count($deviceComms) ?>)</summary>
                <?php if (!$deviceComms): ?><small>No device communication recorded.</small><?php else: ?><ul class="device-activity"><?php foreach ($deviceComms as $communication): ?><li><strong><?= !empty($communication['is_simulated']) ? 'SIMULATION · ' : '' ?><?= htmlspecialchars(ucfirst(str_replace('_', ' ', $communication['request_type'])), ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars(ucfirst(str_replace('_', ' ', $communication['outcome'])), ENT_QUOTES, 'UTF-8') ?></strong><br><small><?= htmlspecialchars($communication['received_at'], ENT_QUOTES, 'UTF-8') ?> · HTTP <?= (int) $communication['http_status'] ?><?= $communication['detail'] ? ' · ' . htmlspecialchars($communication['detail'], ENT_QUOTES, 'UTF-8') : '' ?></small></li><?php endforeach; ?></ul><?php endif; ?>
                </details>
            </td>
            <td>
                <?php if ($device['data_source'] === 'simulation'): ?>
                    <small>Baseline row only. Register a live ESP32-CAM at this sector; its authenticated heartbeat and frames take precedence.</small>
                <?php else: ?>
                <details><summary>Edit details</summary>
                    <form method="post" action="?page=cameras" class="device-edit-form">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(sentrixCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="edit">
                        <input type="hidden" name="device_id" value="<?= (int) $device['id'] ?>">
                        <label class="field"><span>Name</span><input type="text" name="name" value="<?= htmlspecialchars($device['name'], ENT_QUOTES, 'UTF-8') ?>" maxlength="160" required></label>
                        <label class="field"><span>Property</span><select name="property_id" required><?php foreach ($manageableProperties as $property): ?><option value="<?= (int) $property['id'] ?>" <?= (int) $property['id'] === (int) $device['property_id'] ? 'selected' : '' ?>><?= htmlspecialchars($property['name'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></label>
                        <label class="field"><span>Location</span><input type="text" name="camera_location" value="<?= htmlspecialchars($device['camera_location'] ?? '', ENT_QUOTES, 'UTF-8') ?>" maxlength="160"></label>
                        <label class="field"><span>Model</span><input type="text" name="model" value="<?= htmlspecialchars($device['model'] ?? '', ENT_QUOTES, 'UTF-8') ?>" maxlength="120"></label>
                        <label class="field"><span>Description</span><textarea name="description" rows="2" maxlength="2000"><?= htmlspecialchars($device['description'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea></label>
                        <button class="button secondary" type="submit">Save details</button>
                    </form>
                </details>
                <div class="device-actions">
                    <form method="post" action="?page=cameras">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(sentrixCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="device_id" value="<?= (int) $device['id'] ?>">
                        <input type="hidden" name="action" value="rotate">
                        <button class="text-button" type="submit">Rotate token</button>
                    </form>
                    <form method="post" action="?page=cameras" data-device-confirm="<?= $device['is_active'] ? 'Deactivate this device? Its API credentials will stop working.' : 'Reactivate this device?' ?>">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(sentrixCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="device_id" value="<?= (int) $device['id'] ?>">
                        <input type="hidden" name="action" value="<?= $device['is_active'] ? 'deactivate' : 'reactivate' ?>">
                        <button class="text-button" type="submit"><?= $device['is_active'] ? 'Deactivate' : 'Reactivate' ?></button>
                    </form>
                    <form method="post" action="?page=cameras" data-device-confirm="Revoke the current token? This cannot be undone.">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(sentrixCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="device_id" value="<?= (int) $device['id'] ?>">
                        <input type="hidden" name="action" value="revoke">
                        <button class="text-button danger" type="submit">Revoke token</button>
                    </form>
                </div>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody></table></div>
<?php endif; ?>
<script>
(function () {
    document.querySelectorAll('[data-copy-value]').forEach(function (button) {
        button.addEventListener('click', async function () {
            try {
                await navigator.clipboard.writeText(button.dataset.copyValue);
                button.textContent = 'Copied';
            } catch (error) {
                button.textContent = 'Copy unavailable';
            }
        });
    });
    document.querySelectorAll('[data-copy-config], [data-copy-example]').forEach(function (button) {
        button.addEventListener('click', async function () {
            var target = document.getElementById(button.hasAttribute('data-copy-config') ? 'firmwareConfigText' : 'firmwareConfigExample');
            try {
                await navigator.clipboard.writeText(target.value);
                button.textContent = 'Copied';
            } catch (error) {
                target.focus();
                target.select();
                button.textContent = 'Select and copy';
            }
        });
    });
    document.querySelectorAll('[data-device-confirm]').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (!window.confirm(form.dataset.deviceConfirm)) event.preventDefault();
        });
    });
})();
</script>
