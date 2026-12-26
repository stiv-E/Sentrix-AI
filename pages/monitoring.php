<?php
$cameras = [];
$queryFailed = false;

try {
    [$propertyScope, $propertyParameters] = sentrixPropertyScope($currentUser);
    $cameras = SentrixDatabase::fetchAll(
        $pdo,
        "SELECT d.name, d.model, d.connection_status, d.last_seen_at, d.stream_url,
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
$captures = [];
$capturesLoadFailed = false;
try {
    [$capturePropertyScope, $capturePropertyParameters] = sentrixPropertyScope($currentUser);
    $captures = SentrixDatabase::fetchAll(
        $pdo,
        "SELECT ei.id, ei.captured_at, ei.created_at, d.name AS device_name,
                p.name AS property_name
         FROM event_images ei
         INNER JOIN devices d ON d.id = ei.device_id
         INNER JOIN properties p ON p.id = d.property_id
         WHERE d.device_type = 'camera' AND d.deleted_at IS NULL AND d.data_source = 'live'
            AND p.deleted_at IS NULL AND {$capturePropertyScope}
         ORDER BY COALESCE(ei.captured_at, ei.created_at) DESC, ei.id DESC
         LIMIT 12",
        $capturePropertyParameters
    );
} catch (PDOException $exception) {
    error_log('SENTRIX recent camera captures query failed: ' . $exception->getMessage());
    $capturesLoadFailed = true;
}
$monitorStatusClasses = ['online' => 'online', 'offline' => 'critical', 'degraded' => 'warning', 'unknown' => 'warning'];
$demoCameras = [
    ['name' => 'DEMO · North Gate', 'property_name' => 'DEMO · Harbor Residence', 'connection_status' => 'online', 'last_seen_at' => date('Y-m-d H:i:s'), 'stream_url' => '', 'activity' => 'Person observed at perimeter gate'],
    ['name' => 'DEMO · East Lobby', 'property_name' => 'DEMO · Central Office', 'connection_status' => 'offline', 'last_seen_at' => date('Y-m-d H:i:s', strtotime('-28 minutes')), 'stream_url' => '', 'activity' => 'No frame received · stale preview'],
    ['name' => 'DEMO · Loading Bay', 'property_name' => 'DEMO · West Warehouse', 'connection_status' => 'reconnecting', 'last_seen_at' => date('Y-m-d H:i:s', strtotime('-6 minutes')), 'stream_url' => '', 'activity' => 'Connection retry in progress'],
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
            $statusClass = $connection === 'reconnecting' ? 'warning' : ($monitorStatusClasses[$connection] ?? 'warning');
            $statusLabel = $demoMode ? 'DEMO · ' . ucfirst(str_replace('_', ' ', $connection)) : ucfirst(str_replace('_', ' ', $connection));
        ?>
            <article class="card camera-card soc-camera" data-camera-feed>
                <div class="camera-feed <?= $demoMode ? 'demo-feed demo-feed-' . ((int) array_search($camera, $cameraSource) % 3) : 'monitor-feed' ?>">
                    <?php if (!$demoMode && !empty($camera['stream_url'])): ?>
                        <img class="camera-stream-image" src="<?= htmlspecialchars($camera['stream_url'], ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($camera['name'], ENT_QUOTES, 'UTF-8') ?> camera stream">
                    <?php endif; ?>
                    <span class="feed-live <?= $isOffline ? 'stale' : '' ?>"><i></i><?= $isOffline ? 'STALE' : ($connection === 'reconnecting' ? 'RECONNECTING' : 'LIVE') ?></span>
                    <?php if ($demoMode): ?><span class="demo-watermark">DEMO</span><?php endif; ?>
                    <?php if ($isOffline): ?><span class="stale-frame-label">Last successful frame</span><?php endif; ?>
                </div>
                <div class="camera-meta">
                    <div><strong><?= htmlspecialchars($camera['name'], ENT_QUOTES, 'UTF-8') ?></strong><small><?= htmlspecialchars($camera['property_name'], ENT_QUOTES, 'UTF-8') ?></small></div>
                    <span class="status-pill <?= $statusClass ?>"><?= htmlspecialchars($statusLabel, ENT_QUOTES, 'UTF-8') ?></span>
                </div>
                <div class="camera-toolbar">
                    <button type="button" class="text-button camera-refresh" data-camera-refresh>Refresh</button>
                    <button type="button" class="text-button camera-snapshot" data-camera-snapshot>Snapshot</button>
                    <button type="button" class="text-button camera-fullscreen" data-camera-fullscreen>Fullscreen</button>
                </div>
                <p class="camera-health"><?= $camera['last_seen_at'] ? 'Last frame/check-in ' . htmlspecialchars(date('M j, g:i A', strtotime($camera['last_seen_at'])), ENT_QUOTES, 'UTF-8') : 'No frame or check-in recorded.' ?></p>
            </article>
        <?php endforeach; ?>
        </div>
        <aside class="soc-side-stack">
            <section class="card panel">
                <div class="panel-header"><h2>AI intelligence</h2><span class="status-pill <?= $demoMode ? 'warning' : 'online' ?>"><?= $demoMode ? 'DEMO' : 'Active' ?></span></div>
                <div class="soc-intelligence">
                    <strong><?= $demoMode ? 'DEMO · Perimeter motion' : 'Awaiting latest frame analysis' ?></strong>
                    <p><?= $demoMode ? 'A simulated person or object observation at the north gate. This is not a real incident.' : 'Gemini image findings appear here after a device or operator submits an image.' ?></p>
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
                <div class="panel-header"><h2>Recent activity</h2></div>
                <div class="event-list">
                    <div class="event-row"><span class="severity-dot warning"></span><div class="event-copy"><strong>DEMO · Motion observed</strong><small>North perimeter · simulated sample</small></div><time class="event-time">Now</time></div>
                    <div class="event-row"><span class="severity-dot low"></span><div class="event-copy"><strong>DEMO · Camera reconnect</strong><small>East lobby · simulated sample</small></div><time class="event-time">28m</time></div>
                </div>
            </section>
        </aside>
    </div>
    <section class="card panel capture-gallery">
        <div class="panel-header"><div><h2>Recent captures</h2><p>Latest still images uploaded by your authorized cameras.</p></div><span class="status-pill"><?= count($captures) ?></span></div>
        <?php if ($capturesLoadFailed): ?>
            <p class="empty-state">Camera captures could not be loaded. Check the application error log.</p>
        <?php elseif (!$captures): ?>
            <p class="empty-state">No camera captures yet. Captures appear here after a device successfully uploads an image.</p>
        <?php else: ?>
            <div class="capture-grid">
                <?php foreach ($captures as $capture):
                    $captureTime = $capture['captured_at'] ?: $capture['created_at'];
                    $imageUrl = 'api/capture_image.php?image=' . (int) $capture['id'];
                ?>
                    <article class="capture-card">
                        <a href="<?= htmlspecialchars($imageUrl, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener">
                            <img src="<?= htmlspecialchars($imageUrl, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($capture['device_name'] . ' camera capture', ENT_QUOTES, 'UTF-8') ?>" loading="lazy">
                        </a>
                        <div class="capture-card-meta">
                            <strong><?= htmlspecialchars($capture['device_name'], ENT_QUOTES, 'UTF-8') ?></strong>
                            <small><?= htmlspecialchars($capture['property_name'], ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars(date('M j, Y g:i A', strtotime($captureTime)), ENT_QUOTES, 'UTF-8') ?></small>
                            <a href="<?= htmlspecialchars($imageUrl, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener">Open full image</a>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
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
        document.querySelectorAll('.camera-stream-image').forEach(function (image) {
            var card = image.closest('[data-camera-feed]');
            var retryTimer = null;
            var retryAttempt = 0;
            function setStatus(message) {
                var status = card && card.querySelector('.feed-live');
                if (status) status.textContent = message;
            }
            function retryStream() {
                if (retryTimer !== null) return;
                var delay = Math.min(15000, 1000 * Math.pow(2, Math.min(retryAttempt, 4)));
                retryAttempt += 1;
                setStatus('RECONNECTING');
                retryTimer = window.setTimeout(function () {
                    retryTimer = null;
                    var source = new URL(image.src, window.location.href);
                    source.searchParams.set('_retry', String(Date.now()));
                    image.src = source.toString();
                }, delay);
            }
            image.addEventListener('error', retryStream);
            image.addEventListener('load', function () {
                if (retryTimer !== null) {
                    window.clearTimeout(retryTimer);
                    retryTimer = null;
                }
                retryAttempt = 0;
                setStatus('LIVE');
            });
            window.addEventListener('pagehide', function () {
                if (retryTimer !== null) window.clearTimeout(retryTimer);
            });
        });
        document.querySelectorAll('[data-camera-refresh]').forEach(function (button) {
            button.addEventListener('click', function () {
                var card = button.closest('[data-camera-feed]');
                var image = card && card.querySelector('.camera-stream-image');
                if (image) {
                    var source = new URL(image.src, window.location.href);
                    source.searchParams.set('_refresh', String(Date.now()));
                    image.src = source.toString();
                }
                var status = card && card.querySelector('.feed-live');
                if (status) status.textContent = image ? 'RECONNECTING' : 'NO STREAM';
            });
        });
        document.querySelectorAll('[data-camera-snapshot]').forEach(function (button) {
            button.addEventListener('click', function () {
                var card = button.closest('[data-camera-feed]');
                var title = card.querySelector('.camera-meta strong')?.textContent || 'SENTRIX snapshot';
                var canvas = document.createElement('canvas');
                canvas.width = 960;
                canvas.height = 540;
                var context = canvas.getContext('2d');
                context.fillStyle = '#111827';
                context.fillRect(0, 0, canvas.width, canvas.height);
                context.fillStyle = '#38bdf8';
                context.font = '28px Arial';
                context.fillText(title, 32, 55);
                context.fillStyle = '#94a3b8';
                context.font = '20px Arial';
                context.fillText(new Date().toLocaleString(), 32, 490);
                var link = document.createElement('a');
                link.download = title.replace(/[^a-z0-9]+/gi, '-').toLowerCase() + '-snapshot.png';
                link.href = canvas.toDataURL('image/png');
                link.click();
            });
        });
    })();
    </script>
<?php endif; ?>
