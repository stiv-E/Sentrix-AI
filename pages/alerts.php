<div class="page-header"><div><h1>Alerts</h1><p>Manage notification rules and active security alerts.</p></div><div class="page-actions"><button class="button primary" type="button" data-modal="Create alert rule">Create rule</button></div></div>
<?php if (!$demo): ?>
<div class="card panel"><span class="eyebrow">No data</span><h2>Alert centre unavailable</h2><p>Connect the PHP/MySQL backend or open <a href="?page=alerts&amp;demo=1"><strong>demo mode</strong></a>.</p></div>
<?php else: ?>
<div class="secondary-grid" style="grid-template-columns:1fr 1fr;margin-top:0">
<section class="card panel"><div class="panel-header"><h2>Active alerts</h2><span class="status-pill critical">3 open</span></div><div class="event-list">
<div class="event-row"><span class="severity-dot critical"></span><div class="event-copy"><strong>Perimeter motion</strong><small>North Gate · Awaiting review</small></div><time class="event-time">2m</time></div>
<div class="event-row"><span class="severity-dot warning"></span><div class="event-copy"><strong>Restricted zone activity</strong><small>Loading Bay · Assigned</small></div><time class="event-time">18m</time></div>
</div></section>
<section class="card panel"><div class="panel-header"><h2>Alert rules</h2><button class="text-button" type="button" data-toast="Rules refreshed">Refresh</button></div><div class="setting-row"><div class="setting-copy"><strong>Perimeter motion</strong><small>Critical · Immediate notification</small></div><button class="toggle active" type="button" aria-label="Toggle rule"></button></div><div class="setting-row"><div class="setting-copy"><strong>Camera offline</strong><small>Warning · 10 minute delay</small></div><button class="toggle active" type="button" aria-label="Toggle rule"></button></div></section>
</div>
<script>document.querySelectorAll('.toggle').forEach(b=>b.addEventListener('click',()=>b.classList.toggle('active')))</script>
<?php endif; ?>
