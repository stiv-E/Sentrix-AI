<div class="page-header"><div><h1>Live monitoring</h1><p>Review connected camera feeds and on-screen status.</p></div><div class="page-actions"><button class="button secondary" type="button" data-toast="View arrangement saved">Arrange</button><button class="button primary" type="button" data-modal="Add camera">Add camera</button></div></div>
<?php if (!$demo): ?>
<div class="card panel"><span class="eyebrow">Connection error</span><h2>No live camera service</h2><p>Camera streams are unavailable. Open <a href="?page=monitoring&amp;demo=1"><strong>demo mode</strong></a> to inspect the interface.</p></div>
<?php else: ?>
<div class="toolbar"><div class="filters"><select class="select"><option>All properties</option><option>Harbor Residence</option><option>Central Office</option></select><select class="select"><option>All cameras</option><option>Online only</option></select></div><div class="segmented-control"><button class="active" type="button">Grid</button><button type="button">Map</button></div></div>
<div class="monitor-grid">
<?php foreach ([['North Gate','Harbor Residence','Online'],['Front Drive','Harbor Residence','Online'],['Office Lobby','Central Office','Online'],['Main Entrance','Central Office','Online'],['Loading Bay','West Warehouse','Degraded'],['Warehouse 04','West Warehouse','Offline']] as $i => [$cam,$prop,$state]): ?>
<article class="card camera-card"><div class="camera-feed monitor-feed"><span class="feed-live"><i></i><?= $state === 'Offline' ? 'Offline' : 'Live' ?></span></div><div class="camera-meta"><div><strong><?= $cam ?></strong><small><?= $prop ?></small></div><span class="status-pill <?= $state === 'Degraded' ? 'warning' : ($state === 'Offline' ? 'critical' : 'online') ?>"><?= $state ?></span></div></article>
<?php endforeach;?>
</div>
<?php endif; ?>
