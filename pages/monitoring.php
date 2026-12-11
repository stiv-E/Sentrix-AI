<?php
$recentDeviceEvents = [];
$heartbeatTimeout = 180;
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'DeviceCommunication.php';
$heartbeatTimeout = sentrixDeviceHeartbeatTimeout();
$cameras = [];
$queryFailed = false;

try {
    sentrixRefreshDeviceStatuses($pdo);
    [$propertyScope, $propertyParameters] = sentrixPropertyScope($currentUser);
    $cameras = SentrixDatabase::fetchAll(
        $pdo,
        "SELECT d.id, d.name, d.model, d.connection_status, d.last_seen_at, d.stream_url,
                d.camera_location, p.name AS property_name,
                ei.id AS latest_image_id, ei.captured_at AS latest_image_captured_at,
                ei.created_at AS latest_image_received_at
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
         WHERE d.device_type = 'camera' AND d.deleted_at IS NULL AND d.data_source = 'live'
            AND d.is_active = 1
            AND p.deleted_at IS NULL AND {$propertyScope}
         ORDER BY d.name",
        $propertyParameters
    );
    [$propertyScope, $propertyParameters] = sentrixPropertyScope($currentUser);
    $recentDeviceEvents = SentrixDatabase::fetchAll(
        $pdo,
        "SELECT e.title, e.severity, e.description, e.occurred_at, e.created_at,
                d.name AS device_name, p.name AS property_name
         FROM events e
         INNER JOIN devices d ON d.id = e.device_id
         INNER JOIN properties p ON p.id = e.property_id
         WHERE e.source = 'physical_device' AND p.deleted_at IS NULL
            AND {$propertyScope}
         ORDER BY e.created_at DESC
         LIMIT 8",
        $propertyParameters
    );
} catch (PDOException $exception) {
    error_log('SENTRIX monitoring query failed: ' . $exception->getMessage());
    $queryFailed = true;
}
$monitorStatusClasses = ['online' => 'online', 'offline' => 'critical', 'degraded' => 'warning', 'unknown' => 'warning'];
$demoCameras = [
    ['name' => 'DEMO · North Gate', 'property_name' => 'DEMO · Harbor Residence', 'connection_status' => 'online', 'last_seen_at' => date('Y-m-d H:i:s'), 'stream_url' => '', 'camera_location' => 'North gate', 'latest_image_id' => null, 'latest_image_captured_at' => null, 'latest_image_received_at' => null],
    ['name' => 'DEMO · East Lobby', 'property_name' => 'DEMO · Central Office', 'connection_status' => 'offline', 'last_seen_at' => date('Y-m-d H:i:s', strtotime('-28 minutes')), 'stream_url' => '', 'camera_location' => 'East lobby', 'latest_image_id' => null, 'latest_image_captured_at' => null, 'latest_image_received_at' => null],
    ['name' => 'DEMO · Loading Bay', 'property_name' => 'DEMO · West Warehouse', 'connection_status' => 'degraded', 'last_seen_at' => date('Y-m-d H:i:s', strtotime('-6 minutes')), 'stream_url' => '', 'camera_location' => 'Loading bay', 'latest_image_id' => null, 'latest_image_captured_at' => null, 'latest_image_received_at' => null],
];
$cameraSource = $cameras !== [] ? $cameras : $demoCameras;
$demoMode = $cameras === [];
?>
<div class="page-header">
    <div><h1>Live monitoring</h1><p><?= $demoMode ? 'Demo monitoring workspace — every camera and event below is simulated.' : 'Camera connection health and recent image intake.' ?></p></div>
    <?php if ($demoMode): ?>
        <div class="page-actions">
            <span class="status-pill warning">DEMO MODE</span>
            <?php if (sentrixCanManageUsers($currentUser)): ?>
                <button class="button secondary" type="button" id="resetDemoWorkspace"><span>Reset DEMO data</span></button>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>
<div id="demoResetStatus" role="status" aria-live="polite"></div>
<?php if ($queryFailed): ?>
    <div class="card panel"><span class="eyebrow">Data unavailable</span><h2>Camera status could not be loaded</h2><p>Check the database schema and application error log.</p></div>
<?php else: ?>
    <div class="soc-layout">
        <div class="monitor-grid soc-camera-grid">
        <?php foreach ($cameraSource as $camera):
            $connection = (string) $camera['connection_status'];
            $isOffline = in_array($connection, ['offline', 'unknown'], true);
            $statusClass = $monitorStatusClasses[$connection] ?? 'warning';
            $statusLabel = $demoMode ? 'DEMO · ' . ucfirst(str_replace('_', ' ', $connection)) : ucfirst(str_replace('_', ' ', $connection));
            $hasStream = !$demoMode && !empty($camera['stream_url']);
            $hasSnapshot = !$demoMode && !empty($camera['latest_image_id']);
        ?>
            <article class="card camera-card soc-camera" data-camera-feed>
                <div class="camera-feed <?= $demoMode ? 'demo-feed demo-feed-' . ((int) array_search($camera, $cameraSource) % 3) : 'monitor-feed' ?>">
                    <?php if ($hasStream): ?>
                        <img class="camera-stream-image" src="<?= htmlspecialchars($camera['stream_url'], ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($camera['name'], ENT_QUOTES, 'UTF-8') ?> live camera stream">
                    <?php elseif ($hasSnapshot): ?>
                        <img class="camera-snapshot-image" src="api/device_image.php?image=<?= (int) $camera['latest_image_id'] ?>" alt="<?= htmlspecialchars($camera['name'], ENT_QUOTES, 'UTF-8') ?> latest uploaded snapshot">
                    <?php endif; ?>
                    <span class="feed-live <?= $isOffline ? 'stale' : '' ?>"><i></i><?= $demoMode ? 'DEMO' : ($hasStream ? 'LIVE STREAM' : ($hasSnapshot ? 'SNAPSHOT' : 'NO IMAGE')) ?></span>
                    <?php if ($demoMode): ?><span class="demo-watermark">DEMO</span><?php endif; ?>
                    <?php if ($isOffline && $hasSnapshot): ?><span class="stale-frame-label">Previous snapshot · device offline</span><?php endif; ?>
                </div>
                <div class="camera-meta">
                    <div><strong><?= htmlspecialchars($camera['name'], ENT_QUOTES, 'UTF-8') ?></strong><small><?= htmlspecialchars($camera['property_name'], ENT_QUOTES, 'UTF-8') ?><?= !empty($camera['camera_location']) ? ' · ' . htmlspecialchars($camera['camera_location'], ENT_QUOTES, 'UTF-8') : '' ?></small></div>
                    <span class="status-pill <?= $statusClass ?>"><?= htmlspecialchars($statusLabel, ENT_QUOTES, 'UTF-8') ?></span>
                </div>
                <div class="camera-toolbar">
                    <button type="button" class="text-button camera-refresh" data-camera-refresh>Refresh</button>
                    <button type="button" class="text-button camera-fullscreen" data-camera-fullscreen>Fullscreen</button>
                </div>
                <p class="camera-health"><?= $camera['last_seen_at'] ? 'Last authenticated communication: ' . htmlspecialchars($camera['last_seen_at'], ENT_QUOTES, 'UTF-8') : 'No authenticated check-in recorded.' ?></p>
                <?php if ($hasSnapshot): ?><p class="camera-health">Captured: <?= htmlspecialchars($camera['latest_image_captured_at'] ?: 'Timestamp not reported', ENT_QUOTES, 'UTF-8') ?><br>Received: <?= htmlspecialchars($camera['latest_image_received_at'], ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
            </article>
        <?php endforeach; ?>
        </div>
        <aside class="soc-side-stack">
            <section class="card panel">
                <div class="panel-header"><h2>AI intelligence</h2><span class="status-pill <?= $demoMode ? 'warning' : 'online' ?>"><?= $demoMode ? 'DEMO' : 'Active' ?></span></div>
                <div class="soc-intelligence">
                    <strong><?= $demoMode ? 'DEMO · Perimeter motion' : 'Device image analysis' ?></strong>
                    <p><?= $demoMode ? 'A simulated person or object observation at the north gate. This is not a real incident.' : 'Uploaded snapshots are analyzed when received. A successful heartbeat does not mean a live video stream is available.' ?></p>
                    <a class="button secondary" href="?page=intelligence">Open AI Intelligence</a>
                </div>
            </section>
            <section class="card panel">
                <div class="panel-header"><h2>Camera health</h2><span class="status-pill"><?= count($cameraSource) ?> cameras</span></div>
                <div class="health-list">
                    <?php foreach ($cameraSource as $camera): ?>
                        <div class="health-row">
                            <span class="status-pill <?= $monitorStatusClasses[$camera['connection_status']] ?? 'warning' ?>"><?= htmlspecialchars(ucfirst(str_replace('_', ' ', $camera['connection_status'])), ENT_QUOTES, 'UTF-8') ?></span>
                            <span><?= htmlspecialchars($camera['name'], ENT_QUOTES, 'UTF-8') ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>
            <section class="card panel">
                <div class="panel-header"><h2>Recent device activity</h2></div>
                <div class="event-list">
                    <?php if ($demoMode): ?>
                        <div class="event-row"><span class="severity-dot warning"></span><div class="event-copy"><strong>DEMO · Motion observed</strong><small>North perimeter · simulated sample</small></div><time class="event-time">DEMO</time></div>
                    <?php elseif (!$recentDeviceEvents): ?>
                        <p class="empty-state">No device events have been received.</p>
                    <?php else: foreach ($recentDeviceEvents as $deviceEvent): ?>
                        <div class="event-row"><span class="severity-dot <?= htmlspecialchars($deviceEvent['severity'], ENT_QUOTES, 'UTF-8') ?>"></span><div class="event-copy"><strong><?= htmlspecialchars($deviceEvent['title'], ENT_QUOTES, 'UTF-8') ?></strong><small><?= htmlspecialchars($deviceEvent['device_name'], ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars($deviceEvent['property_name'], ENT_QUOTES, 'UTF-8') ?><?= $deviceEvent['description'] ? ' · ' . htmlspecialchars($deviceEvent['description'], ENT_QUOTES, 'UTF-8') : '' ?></small></div><time class="event-time"><?= htmlspecialchars($deviceEvent['occurred_at'], ENT_QUOTES, 'UTF-8') ?></time></div>
                    <?php endforeach; endif; ?>
                </div>
            </section>
        </aside>
    </div>
    <script>
    (function () {
        var resetButton = document.getElementById('resetDemoWorkspace');
        var resetStatus = document.getElementById('demoResetStatus');
        if (resetButton) {
            resetButton.addEventListener('click', async function () {
                resetButton.disabled = true;
                resetButton.classList.add('is-loading');
                resetButton.setAttribute('aria-busy', 'true');
                resetStatus.textContent = 'Resetting DEMO records…';
                var formData = new FormData();
                formData.set('csrf_token', <?= json_encode(sentrixCsrfToken()) ?>);
                try {
                    var response = await fetch('api/demo_reset.php', { method: 'POST', body: formData });
                    var payload = await response.json();
                    if (!response.ok || !payload.success) throw new Error(payload.error || 'DEMO reset failed');
                    resetStatus.textContent = payload.message;
                    window.setTimeout(function () { window.location.reload(); }, 900);
                } catch (error) {
                    resetStatus.textContent = error instanceof Error ? error.message : 'DEMO reset failed';
                } finally {
                    resetButton.disabled = false;
                    resetButton.classList.remove('is-loading');
                    resetButton.removeAttribute('aria-busy');
                }
            });
        }
        document.querySelectorAll('[data-camera-fullscreen]').forEach(function (button) {
            button.addEventListener('click', function () {
                var card = button.closest('[data-camera-feed]');
                if (card && card.requestFullscreen) card.requestFullscreen();
            });
        });
        document.querySelectorAll('[data-camera-refresh]').forEach(function (button) {
            button.addEventListener('click', function () {
                var card = button.closest('[data-camera-feed]');
                var image = card && card.querySelector('.camera-stream-image, .camera-snapshot-image');
                if (image) {
                    var source = image.src.split('?')[0];
                    var separator = source.indexOf('?') === -1 ? '?' : '&';
                    image.src = source + separator + 'refresh=' + Date.now();
                }
                var status = card.querySelector('.feed-live');
                if (image) {
                    status.textContent = 'REFRESHED';
                    setTimeout(function () {
                        status.textContent = image.classList.contains('camera-snapshot-image') ? 'SNAPSHOT' : 'LIVE STREAM';
                    }, 1200);
                } else {
                    status.textContent = 'NO IMAGE';
                }
            });
        });
    })();
    </script>
<?php endif; ?>
