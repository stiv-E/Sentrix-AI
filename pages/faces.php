<?php

$flash = $_SESSION['face_registry_flash'] ?? null;
unset($_SESSION['face_registry_flash']);
$manageableProperties = [];
$profiles = [];
$queryFailed = false;

try {
    $manageableProperties = sentrixManagedProperties($pdo, $currentUser);
    $propertyIds = array_map(static fn (array $property): int => (int) $property['id'], $manageableProperties);
    if ($propertyIds) {
        $placeholders = implode(',', array_fill(0, count($propertyIds), '?'));
        $profiles = SentrixDatabase::fetchAll(
            $pdo,
            "SELECT fp.id, fp.property_id, fp.display_name, fp.created_at, p.name AS property_name
             FROM face_profiles fp
             INNER JOIN properties p ON p.id = fp.property_id
             WHERE fp.property_id IN ({$placeholders}) AND p.deleted_at IS NULL
             ORDER BY p.name, fp.display_name",
            $propertyIds
        );
    }
} catch (PDOException $exception) {
    error_log('SENTRIX face profile list failed: ' . $exception->getMessage());
    $queryFailed = true;
}
?>
<div class="page-header">
    <div><h1>Registered faces</h1><p>Enroll only people who have been informed and have explicitly consented.</p></div>
</div>
<?php if (is_array($flash)): ?>
    <div class="card panel <?= !empty($flash['error']) ? 'auth-error' : '' ?>" role="status">
        <?= htmlspecialchars((string) $flash['message'], ENT_QUOTES, 'UTF-8') ?>
    </div>
<?php endif; ?>
<div class="card panel">
    <span class="eyebrow">Privacy and safety</span>
    <p>Face matching runs locally on this server. Only encrypted face templates are retained; enrollment photos and event images are not stored or sent to Gemini, Groq, or WhatsApp. A match is a best-effort signal, not proof of identity. Keep a human verification path and do not use it as the sole control for a physical lock.</p>
    <p>To receive alerts for unmatched faces, enable the <strong>Unrecognized face</strong> rule under Alerts, then enable WhatsApp or Telegram for opted-in recipients in Settings. Face notifications contain event details only and do not include the captured image.</p>
</div>
<?php if ($queryFailed): ?>
    <div class="card panel"><span class="eyebrow">Data unavailable</span><h2>Face profiles could not be loaded</h2><p>Check that database migration 003 has been applied.</p></div>
<?php elseif (!$manageableProperties): ?>
    <div class="card panel"><span class="eyebrow">No managed properties</span><h2>You cannot enroll profiles yet</h2><p>Ask a property owner or manager to grant access.</p></div>
<?php else: ?>
    <section class="card panel">
        <div class="panel-header"><h2>Enroll a consenting person</h2></div>
        <form method="post" action="api/face_profiles.php" enctype="multipart/form-data" class="device-registration-form" id="faceEnrollmentForm">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(sentrixCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="create">
            <label class="field"><span>Property</span><select name="property_id" required><option value="">Select a property</option><?php foreach ($manageableProperties as $property): ?><option value="<?= (int) $property['id'] ?>"><?= htmlspecialchars($property['name'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></label>
            <label class="field"><span>Display name</span><input type="text" name="display_name" maxlength="120" autocomplete="off" required></label>
            <label class="field"><span>One clear face photo</span><input type="file" name="face_image" id="faceImageInput" accept="image/jpeg,image/png,image/webp" capture="user" required></label>
            <div class="face-capture-controls">
                <button class="button secondary" type="button" id="faceCameraCapture">Open camera &amp; auto-capture</button>
                <span id="faceCameraStatus" role="status" aria-live="polite">Or choose a face photo using the file picker.</span>
            </div>
            <div class="face-camera-preview" id="faceCameraPreview" hidden>
                <video id="faceCameraVideo" autoplay muted playsinline hidden></video>
                <img id="faceCapturedPreview" alt="Face photo preview" hidden>
            </div>
            <label class="preference-check"><input type="checkbox" name="consent" value="1" required><span>The person knows their face template will be used for local matching and has consented to enrollment.</span></label>
            <button class="button primary" type="submit">Enroll face</button>
        </form>
    </section>
    <section class="card panel">
        <div class="panel-header"><h2>Enrolled profiles</h2><span class="status-pill"><?= count($profiles) ?> profiles</span></div>
        <?php if (!$profiles): ?>
            <p class="empty-state">No face profiles are registered for your managed properties.</p>
        <?php else: ?>
            <div class="table-wrap"><table class="data-table"><thead><tr><th>Name</th><th>Property</th><th>Enrolled</th><th>Action</th></tr></thead><tbody>
            <?php foreach ($profiles as $profile): ?>
                <tr>
                    <td><strong><?= htmlspecialchars($profile['display_name'], ENT_QUOTES, 'UTF-8') ?></strong></td>
                    <td><?= htmlspecialchars($profile['property_name'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td><?= htmlspecialchars(date('M j, Y g:i A', strtotime($profile['created_at'])), ENT_QUOTES, 'UTF-8') ?></td>
                    <td><form method="post" action="api/face_profiles.php" onsubmit="return confirm('Delete this face profile and its encrypted template?');">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(sentrixCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="profile_id" value="<?= (int) $profile['id'] ?>">
                        <button class="button secondary" type="submit">Delete</button>
                    </form></td>
                </tr>
            <?php endforeach; ?>
            </tbody></table></div>
        <?php endif; ?>
        <script>
        (function () {
            var form = document.getElementById('faceEnrollmentForm');
            if (!form) return;

            var cameraButton = document.getElementById('faceCameraCapture');
            var cameraStatus = document.getElementById('faceCameraStatus');
            var cameraPreview = document.getElementById('faceCameraPreview');
            var video = document.getElementById('faceCameraVideo');
            var capturedPreview = document.getElementById('faceCapturedPreview');
            var imageInput = document.getElementById('faceImageInput');
            var stream = null;
            var captureTimer = null;
            var previewUrl = null;

            function stopCamera() {
                if (captureTimer !== null) {
                    window.clearInterval(captureTimer);
                    captureTimer = null;
                }
                if (stream) {
                    stream.getTracks().forEach(function (track) { track.stop(); });
                    stream = null;
                }
                video.srcObject = null;
                video.hidden = true;
            }

            function clearPreview() {
                if (previewUrl) URL.revokeObjectURL(previewUrl);
                previewUrl = null;
                capturedPreview.removeAttribute('src');
                capturedPreview.hidden = true;
                cameraPreview.hidden = true;
            }

            function showPreview(url) {
                if (previewUrl) URL.revokeObjectURL(previewUrl);
                previewUrl = url;
                capturedPreview.src = url;
                capturedPreview.hidden = false;
                cameraPreview.hidden = false;
            }

            async function captureFrame() {
                if (!video.videoWidth || !video.videoHeight) {
                    throw new Error('The camera did not provide an image. Try again or choose a photo file.');
                }

                var scale = Math.min(1, 1280 / Math.max(video.videoWidth, video.videoHeight));
                var canvas = document.createElement('canvas');
                canvas.width = Math.round(video.videoWidth * scale);
                canvas.height = Math.round(video.videoHeight * scale);
                var context = canvas.getContext('2d');
                context.drawImage(video, 0, 0, canvas.width, canvas.height);

                var blob = await new Promise(function (resolve) {
                    canvas.toBlob(resolve, 'image/jpeg', 0.9);
                });
                if (!blob) throw new Error('The camera photo could not be created. Try again or choose a photo file.');

                var transfer = new DataTransfer();
                transfer.items.add(new File([blob], 'face-enrollment.jpg', {
                    type: 'image/jpeg',
                    lastModified: Date.now()
                }));
                imageInput.files = transfer.files;
                showPreview(URL.createObjectURL(blob));
                stopCamera();
                cameraButton.textContent = 'Retake photo';
                cameraStatus.textContent = 'Photo captured. Review it, then enroll the consenting person.';
            }

            cameraButton.addEventListener('click', async function () {
                stopCamera();
                clearPreview();
                imageInput.value = '';

                if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
                    cameraStatus.textContent = 'Camera access requires HTTPS or localhost in a supported browser. You can still choose a photo file.';
                    return;
                }

                cameraButton.disabled = true;
                cameraStatus.textContent = 'Requesting camera permission…';
                try {
                    stream = await navigator.mediaDevices.getUserMedia({
                        video: {
                            facingMode: { ideal: 'user' },
                            width: { ideal: 1280 },
                            height: { ideal: 720 }
                        },
                        audio: false
                    });
                    video.srcObject = stream;
                    video.hidden = false;
                    cameraPreview.hidden = false;
                    await video.play();

                    var remaining = 3;
                    cameraStatus.textContent = 'Hold still. Capturing in ' + remaining + '…';
                    captureTimer = window.setInterval(async function () {
                        remaining -= 1;
                        if (remaining > 0) {
                            cameraStatus.textContent = 'Hold still. Capturing in ' + remaining + '…';
                            return;
                        }

                        window.clearInterval(captureTimer);
                        captureTimer = null;
                        try {
                            await captureFrame();
                        } catch (error) {
                            stopCamera();
                            cameraStatus.textContent = error instanceof Error ? error.message : 'Camera capture failed.';
                        } finally {
                            cameraButton.disabled = false;
                        }
                    }, 1000);
                } catch (error) {
                    stopCamera();
                    cameraButton.disabled = false;
                    cameraStatus.textContent = error instanceof Error
                        ? error.message + ' You can still choose a photo file.'
                        : 'Could not open the camera. You can still choose a photo file.';
                }
            });

            imageInput.addEventListener('change', function () {
                if (!imageInput.files || !imageInput.files[0]) return;
                showPreview(URL.createObjectURL(imageInput.files[0]));
                cameraStatus.textContent = 'Photo selected. Review it, then enroll the consenting person.';
            });

            form.addEventListener('submit', stopCamera);
            window.addEventListener('pagehide', stopCamera);
        })();
        </script>
    </section>
<?php endif; ?>
