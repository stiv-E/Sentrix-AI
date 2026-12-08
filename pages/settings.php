<div class="page-header"><div><h1>Settings</h1><p>Control account preferences, privacy and application behavior.</p></div><div class="page-actions"><button class="button primary" type="button" data-toast="Settings saved">Save changes</button></div></div>
<div class="settings-grid">
<aside class="card settings-nav"><button class="active" type="button">General</button><button type="button">Notifications</button><button type="button">Privacy</button><button type="button">Security</button><button type="button">Integrations</button></aside>
<section class="card panel"><div class="panel-header"><h2>General preferences</h2></div>
<div class="setting-row"><div class="setting-copy"><strong>Time zone</strong><small>Used for event timestamps and reports.</small></div><select class="select"><option>UTC+03:00 — East Africa</option></select></div>
<div class="setting-row"><div class="setting-copy"><strong>Email notifications</strong><small>Receive alert summaries and system updates.</small></div><button class="toggle active" type="button" aria-label="Toggle email notifications"></button></div>
<div class="setting-row"><div class="setting-copy"><strong>Critical alert sounds</strong><small>Play an audible signal for critical events.</small></div><button class="toggle" type="button" aria-label="Toggle alert sounds"></button></div>
<div class="setting-row"><div class="setting-copy"><strong>Privacy-safe thumbnails</strong><small>Blur evidence previews in notification surfaces.</small></div><button class="toggle active" type="button" aria-label="Toggle thumbnail privacy"></button></div>
</section>
</div>
<script>document.querySelectorAll('.toggle').forEach(b=>b.addEventListener('click',()=>b.classList.toggle('active')));document.querySelectorAll('.settings-nav button').forEach(b=>b.addEventListener('click',()=>{b.parentElement.querySelectorAll('button').forEach(x=>x.classList.remove('active'));b.classList.add('active')}));</script>
