<div class="page-header"><div><h1>AI intelligence</h1><p>Gemini Vision analysis observations and evidence previews.</p></div><div class="page-actions"><button class="button secondary" type="button" data-toast="Image upload opened">Upload image</button></div></div>
<?php if (!$demo): ?>
<div class="intelligence-layout">
<section class="card panel">
<div class="panel-header"><h2>Image analysis</h2><span class="status-pill warning" id="aiStatus">Not analyzed</span></div>
<form class="upload-zone" id="aiUploadForm" enctype="multipart/form-data">
<div class="upload-zone-inner"><span class="upload-icon"><?= icon('camera',24) ?></span><strong>Upload a security image</strong><p>JPEG, PNG or WebP up to 10 MB. No facial recognition is performed.</p><input type="file" name="image" id="aiImage" accept="image/jpeg,image/png,image/webp" required><button class="button primary" type="submit">Analyze image</button></div>
</form>
</section>
<section class="card panel"><div class="panel-header"><h2>Analysis summary</h2><span class="status-pill warning" id="analysisSource">Waiting for real API</span></div><div class="analysis-results" id="analysisResults"><div class="analysis-item"><strong>Analysis status</strong><span>Not submitted</span></div></div><hr style="border:0;border-top:1px solid var(--border);margin:14px 0"><p id="analysisDescription" style="color:var(--text-2);font-size:12px;line-height:1.6">Submit an image to make a real Gemini API request. No AI result is shown until the request succeeds.</p></section>
</div>
<script>
(function () {
    const form = document.getElementById('aiUploadForm');
    if (!form) return;
    form.addEventListener('submit', async function (event) {
        event.preventEvent?.();
        event.preventDefault();
        const status = document.getElementById('aiStatus');
        const source = document.getElementById('analysisSource');
        const results = document.getElementById('analysisResults');
        const description = document.getElementById('analysisDescription');
        status.className = 'status-pill warning';
        status.textContent = 'Processing';
        source.textContent = 'Contacting Gemini';
        results.innerHTML = '<div class="analysis-item"><strong>Analysis status</strong><span>Processing</span></div>';

        try {
            const response = await fetch('api/analyze_image.php', { method: 'POST', body: new FormData(form) });
            const payload = await response.json();
            if (!response.ok || !payload.success) throw new Error(payload.error || 'Gemini analysis failed.');

            const analysis = payload.analysis;
            status.className = 'status-pill online';
            status.textContent = 'Complete';
            source.textContent = 'Real Gemini API';
            results.innerHTML =
                '<div class="analysis-item"><strong>People observed</strong><span>' + (analysis.person_count === null ? 'Not reported' : String(analysis.person_count)) + '</span></div>' +
                '<div class="analysis-item"><strong>Objects detected</strong><span>' + (analysis.detected_objects.length ? analysis.detected_objects.join(', ') : 'None reported') + '</span></div>' +
                '<div class="analysis-item"><strong>Analysis status</strong><span>Complete</span></div>';
            description.textContent = analysis.description;
        } catch (error) {
            status.className = 'status-pill critical';
            status.textContent = 'Failed';
            source.textContent = 'No result';
            results.innerHTML = '<div class="analysis-item"><strong>Analysis status</strong><span>Failed</span></div>';
            description.textContent = error.message;
        }
    });
})();
</script>
<?php else: ?>
<div class="intelligence-layout">
<section class="card panel"><div class="panel-header"><h2>Image analysis</h2><span class="status-pill online">Gemini ready</span></div><div class="upload-zone"><div class="upload-zone-inner"><span class="upload-icon"><?= icon('camera',24) ?></span><strong>Upload a security image</strong><p>Analyze scenes for people, objects and context. No facial recognition is performed.</p><button class="button primary" type="button" data-toast="Choose an image to begin">Select image</button></div></div></section>
<section class="card panel"><div class="panel-header"><h2>Analysis summary</h2><span class="status-pill warning">Demo result</span></div><div class="analysis-results">
<div class="analysis-item"><strong>People observed</strong><span>2</span></div><div class="analysis-item"><strong>Objects detected</strong><span>Vehicle, bag</span></div><div class="analysis-item"><strong>Scene type</strong><span>Building entrance</span></div><div class="analysis-item"><strong>Analysis status</strong><span>Complete</span></div>
</div><hr style="border:0;border-top:1px solid var(--border);margin:14px 0"><p style="color:var(--text-2);font-size:12px;line-height:1.6">Illustrative observation: Two people appear near a covered entrance. This is an AI observation, not a verified security incident.</p></section>
</div>
<?php endif; ?>
