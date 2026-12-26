<?php
$analyses = [];
$queryFailed = false;

try {
    $analyses = SentrixDatabase::fetchAll(
        $pdo,
        "SELECT ia.id, ia.status, ia.description, ia.person_count, ia.detected_objects,
                ia.detection_category, ia.severity_reason, ia.recommended_action,
                ia.requested_at, d.name AS device_name, p.name AS property_name
         FROM image_analyses ia
         LEFT JOIN devices d ON d.id = ia.device_id
         LEFT JOIN properties p ON p.id = ia.property_id
         WHERE ia.requested_by = ?
         ORDER BY ia.requested_at DESC
         LIMIT 20",
        [(int) $currentUser['id']]
    );
} catch (PDOException $exception) {
    error_log('SENTRIX AI analysis history query failed: ' . $exception->getMessage());
    $queryFailed = true;
}
?>
<div class="page-header"><div><h1>AI intelligence</h1><p>Evidence-based image analysis using the configured Groq or Gemini service. Results are observations, not verified incidents.</p></div></div>
<div class="intelligence-layout">
    <section class="card panel">
        <div class="panel-header"><h2>Image analysis</h2><span class="status-pill warning" id="aiStatus">Ready</span></div>
        <form class="upload-zone" id="aiUploadForm" enctype="multipart/form-data">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(sentrixCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
            <div class="upload-zone-inner">
                <span class="upload-icon"><?= icon('camera', 24) ?></span>
                <strong>Upload a security image</strong>
                <p>JPEG, PNG or WebP up to 10 MB. No facial recognition is performed.</p>
                <input type="file" name="image" id="aiImage" accept="image/jpeg,image/png,image/webp" required>
                <button class="button primary" type="submit"><span>Analyze image</span></button>
                <figure class="image-preview" id="imagePreview" hidden>
                    <img id="imagePreviewImage" alt="Selected security evidence preview">
                    <figcaption>Private evidence preview · available in this session</figcaption>
                </figure>
            </div>
        </form>
    </section>
    <section class="card panel">
        <div class="panel-header"><h2>Analysis result</h2><span class="status-pill warning" id="analysisSource">Waiting for image</span></div>
        <div class="analysis-results" id="analysisResults"><div class="analysis-item"><strong>Status</strong><span>Not submitted</span></div></div>
        <hr style="border:0;border-top:1px solid var(--border);margin:14px 0">
        <p id="analysisDescription" style="color:var(--text-2);font-size:12px;line-height:1.6">Submit an image to request an analysis. No result is shown until the request succeeds.</p>
    </section>
</div>
<section class="card panel" style="margin-top:16px">
    <div class="panel-header"><h2>Your recent analyses</h2></div>
    <?php if ($queryFailed): ?>
        <p class="empty-state">Analysis history could not be loaded. Check the database schema and application error log.</p>
    <?php elseif (!$analyses): ?>
        <p class="empty-state">No analyses have been recorded for your account.</p>
    <?php else: ?>
        <div class="card table-wrap"><table class="data-table"><thead><tr><th>Requested</th><th>Camera / property</th><th>Category / action</th><th>People</th><th>Objects</th><th>Status</th></tr></thead><tbody>
        <?php foreach ($analyses as $analysis): $objects = json_decode((string) ($analysis['detected_objects'] ?? '[]'), true); ?>
            <tr>
                <td><?= htmlspecialchars(date('M j, Y g:i A', strtotime($analysis['requested_at'])), ENT_QUOTES, 'UTF-8') ?></td>
                <td><?= htmlspecialchars(trim(($analysis['device_name'] ?? 'Manual upload') . ($analysis['property_name'] ? ' · ' . $analysis['property_name'] : '')), ENT_QUOTES, 'UTF-8') ?></td>
                <td><?= htmlspecialchars(ucwords(str_replace('_', ' ', $analysis['detection_category'])), ENT_QUOTES, 'UTF-8') ?><br><small><?= htmlspecialchars($analysis['recommended_action'] ?? '', ENT_QUOTES, 'UTF-8') ?></small></td>
                <td><?= $analysis['person_count'] === null ? 'Not reported' : (int) $analysis['person_count'] ?></td>
                <td><?= is_array($objects) && $objects ? htmlspecialchars(implode(', ', array_filter($objects, 'is_string')), ENT_QUOTES, 'UTF-8') : 'Not reported' ?></td>
                <td><?= htmlspecialchars(ucfirst($analysis['status']), ENT_QUOTES, 'UTF-8') ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody></table></div>
    <?php endif; ?>
</section>
<section class="card panel ai-diagnostics" style="margin-top:16px" id="aiDiagnostics">
    <div class="panel-header">
        <div><span class="eyebrow">Production diagnostics</span><h2>AI provider integration status</h2></div>
        <?php if (sentrixCanManageUsers($currentUser)): ?>
            <button class="button secondary" type="button" id="runAiDiagnostics"><span>Run live tests</span></button>
        <?php endif; ?>
    </div>
    <div class="diagnostic-grid" id="diagnosticGrid">
        <div class="diagnostic-row"><strong>Database</strong><span class="status-pill warning">Pending test</span></div>
        <div class="diagnostic-row"><strong>Provider credential</strong><span class="status-pill warning">Pending test</span></div>
        <div class="diagnostic-row"><strong>Database persistence</strong><span class="status-pill warning">Pending test</span></div>
        <div class="diagnostic-row"><strong>Model</strong><span class="status-pill warning">Pending test</span></div>
        <div class="diagnostic-row"><strong>Real image analysis</strong><span class="status-pill warning">Pending test</span></div>
        <div class="diagnostic-row"><strong>Real AI chat</strong><span class="status-pill warning">Pending test</span></div>
    </div>
    <p class="diagnostic-note" id="diagnosticNote">Diagnostics call the selected AI provider and test database writes. Credential values are never returned.</p>
</section>
<?php include __DIR__ . DIRECTORY_SEPARATOR . 'partials' . DIRECTORY_SEPARATOR . 'analyst_chat.php'; ?>
<script>
(function () {
    var diagnosticButton = document.getElementById('runAiDiagnostics');
    var diagnosticGrid = document.getElementById('diagnosticGrid');
    var diagnosticNote = document.getElementById('diagnosticNote');
    if (diagnosticButton) {
        diagnosticButton.addEventListener('click', async function () {
            diagnosticButton.disabled = true;
            diagnosticButton.classList.add('is-loading');
            diagnosticButton.setAttribute('aria-busy', 'true');
            diagnosticNote.textContent = 'Running live database, image and chat tests…';
            var formData = new FormData();
            formData.set('csrf_token', document.querySelector('#aiUploadForm [name="csrf_token"]').value);
            try {
                var response = await fetch('api/ai_diagnostics.php', { method: 'POST', body: formData });
                var payload = await response.json();
                if (!response.ok || !payload.success) throw new Error(payload.error || 'Diagnostics failed');
                var labels = {
                    database: 'Database',
                    credential: 'Provider credential',
                    database_persistence: 'Database persistence',
                    model: 'Model',
                    image: 'Real image analysis',
                    chat: 'Real AI chat'
                };
                diagnosticGrid.replaceChildren();
                Object.keys(labels).forEach(function (key) {
                    var result = payload.statuses[key] || { status: 'NOT CONFIGURED', detail: 'No result returned' };
                    var row = document.createElement('div');
                    var label = document.createElement('strong');
                    var status = document.createElement('span');
                    var detail = document.createElement('small');
                    row.className = 'diagnostic-row';
                    label.textContent = labels[key];
                    status.textContent = result.status;
                    status.className = 'status-pill ' + (result.status === 'PASS' ? 'online' : (result.status === 'FAIL' ? 'critical' : 'warning'));
                    detail.textContent = result.detail || '';
                    if (result.http_status) detail.textContent += ' (HTTP ' + result.http_status + ')';
                    if (result.api_error) detail.textContent += ' — ' + result.api_error;
                    row.append(label, status, detail);
                    diagnosticGrid.appendChild(row);
                });
                diagnosticNote.textContent = 'Live diagnostics completed. PASS means a real provider or database response was received; API and transport failures show their status or BLOCKED state.';
            } catch (error) {
                diagnosticNote.textContent = error instanceof Error ? error.message : 'Diagnostics could not run';
            } finally {
                diagnosticButton.disabled = false;
                diagnosticButton.classList.remove('is-loading');
                diagnosticButton.removeAttribute('aria-busy');
            }
        });
    }

    const form = document.getElementById('aiUploadForm');
    const imageInput = document.getElementById('aiImage');
    const preview = document.getElementById('imagePreview');
    const previewImage = document.getElementById('imagePreviewImage');
    const chatContext = document.querySelector('#analystChatForm [name="context"]');
    let localPreviewUrl = null;

    imageInput?.addEventListener('change', function () {
        const file = imageInput.files && imageInput.files[0];
        if (!file) return;
        if (localPreviewUrl) URL.revokeObjectURL(localPreviewUrl);
        localPreviewUrl = URL.createObjectURL(file);
        previewImage.src = localPreviewUrl;
        preview.hidden = false;
    });

    form?.addEventListener('submit', async function (event) {
        event.preventDefault();
        const status = document.getElementById('aiStatus');
        const source = document.getElementById('analysisSource');
        const results = document.getElementById('analysisResults');
        const description = document.getElementById('analysisDescription');
        const submitButton = form.querySelector('button[type="submit"]');
        const appendResult = (label, value) => {
            const row = document.createElement('div');
            const heading = document.createElement('strong');
            const detail = document.createElement('span');
            row.className = 'analysis-item';
            heading.textContent = label;
            detail.textContent = value;
            row.append(heading, detail);
            results.appendChild(row);
        };
        status.className = 'status-pill warning';
        status.textContent = 'Processing';
        source.textContent = 'Contacting analysis service';
        submitButton.disabled = true;
        submitButton.classList.add('is-loading');
        submitButton.setAttribute('aria-busy', 'true');
        results.replaceChildren();
        appendResult('Status', 'Processing');

        try {
            const response = await fetch('api/analyze_image.php', { method: 'POST', body: new FormData(form) });
            let payload = await response.json();
            if (!response.ok || !payload.success) throw new Error(payload.error || 'Image analysis failed.');
            if (payload.status === 'queued') {
                source.textContent = 'Queued for background analysis';
                for (let attempt = 0; attempt < 120; attempt += 1) {
                    await new Promise((resolve) => window.setTimeout(resolve, 1500));
                    const statusResponse = await fetch(
                        'api/analysis_result.php?analysis_id=' + encodeURIComponent(payload.analysis_id),
                        { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store' }
                    );
                    const statusPayload = await statusResponse.json();
                    if (!statusResponse.ok || !statusPayload.success) {
                        throw new Error(statusPayload.error || 'Could not retrieve analysis status.');
                    }
                    if (statusPayload.status === 'failed') {
                        throw new Error(statusPayload.error || 'Image analysis failed after retries.');
                    }
                    if (statusPayload.status === 'completed') {
                        payload = statusPayload;
                        break;
                    }
                    if (!['queued', 'processing'].includes(statusPayload.status)) {
                        throw new Error('Analysis returned an unexpected status.');
                    }
                    if (attempt === 119) {
                        throw new Error('Analysis is still pending. Check Recent analyses in a moment.');
                    }
                }
            }

            const analysis = payload.analysis;
            status.className = 'status-pill online';
            status.textContent = 'Complete';
            source.textContent = 'Configured Vision · ' + payload.model;
            results.replaceChildren();
            appendResult('Detection category', String(analysis.category || 'image_analysis').replaceAll('_', ' '));
            appendResult('Severity', analysis.severity + ' — ' + analysis.severity_reason);
            appendResult('People observed', analysis.person_count === null ? 'Not reported' : String(analysis.person_count));
            appendResult('Objects detected', analysis.detected_objects && analysis.detected_objects.length ? analysis.detected_objects.join(', ') : 'None reported');
            appendResult('Visible observations', analysis.observations && analysis.observations.length ? analysis.observations.join('; ') : 'No additional observations reported');
            appendResult('Recommended next action', analysis.recommended_action);
            description.textContent = analysis.description;
            chatContext.value = [
                'Latest image analysis (observations only; not a verified incident):',
                'Description: ' + analysis.description,
                'People observed: ' + (analysis.person_count === null ? 'Not reported' : analysis.person_count),
                'Objects observed: ' + ((analysis.detected_objects || []).join(', ') || 'None reported'),
                'Observations: ' + ((analysis.observations || []).join('; ') || 'None reported'),
                'Suggested next action: ' + analysis.recommended_action,
            ].join('\n');
            document.dispatchEvent(new CustomEvent('sentrix:analyst-context', {
                detail: { context: chatContext.value },
            }));
            if (payload.preview_url) {
                previewImage.onerror = function () {
                    if (localPreviewUrl && previewImage.src !== localPreviewUrl) previewImage.src = localPreviewUrl;
                };
                previewImage.src = payload.preview_url;
            }
        } catch (error) {
            status.className = 'status-pill critical';
            status.textContent = 'Failed';
            source.textContent = 'No result';
            results.replaceChildren();
            appendResult('Status', 'Failed');
            description.textContent = error instanceof Error ? error.message : 'Image analysis failed.';
        } finally {
            submitButton.disabled = false;
            submitButton.classList.remove('is-loading');
            submitButton.removeAttribute('aria-busy');
        }
    });
})();
</script>
