<div class="page-header">
    <div>
        <h1>Security overview</h1>
        <p>Operational status across your monitored properties.</p>
    </div>
    <div class="page-actions">
        <button class="button secondary" type="button" data-toast="Report prepared">Export report</button>
        <button class="button primary" type="button" data-modal="Add camera">Add camera</button>
    </div>
</div>

<?php if (!$demo): ?>
    <div class="card panel">
        <span class="eyebrow">Data unavailable</span>
        <h2>Backend connection required</h2>
        <p>Live property and security data could not be loaded. Enable PHP/MySQL integration or open <a href="?page=overview&amp;demo=1"><strong>explicit demonstration mode</strong></a>.</p>
    </div>
<?php else: ?>
    <div class="metric-grid">
        <article class="card metric-card"><div class="metric-card-top"><span>Total properties</span><span class="metric-icon"><?= icon('building',16) ?></span></div><strong class="metric-value">8</strong><span class="metric-meta positive">All regions active</span></article>
        <article class="card metric-card"><div class="metric-card-top"><span>Connected cameras</span><span class="metric-icon"><?= icon('camera',16) ?></span></div><strong class="metric-value">24</strong><span class="metric-meta positive">96% availability</span></article>
        <article class="card metric-card"><div class="metric-card-top"><span>Offline cameras</span><span class="metric-icon"><?= icon('camera',16) ?></span></div><strong class="metric-value">1</strong><span class="metric-meta alert">Needs attention</span></article>
        <article class="card metric-card"><div class="metric-card-top"><span>People detected</span><span class="metric-icon"><?= icon('users',16) ?></span></div><strong class="metric-value">147</strong><span class="metric-meta positive">Last 24 hours</span></article>
        <article class="card metric-card"><div class="metric-card-top"><span>Events today</span><span class="metric-icon"><?= icon('shield',16) ?></span></div><strong class="metric-value">31</strong><span class="metric-meta">12 resolved</span></article>
        <article class="card metric-card"><div class="metric-card-top"><span>Unreviewed alerts</span><span class="metric-icon"><?= icon('bell',16) ?></span></div><strong class="metric-value">3</strong><span class="metric-meta alert">1 critical</span></article>
    </div>

    <div class="dashboard-grid">
        <section class="card panel">
            <div class="panel-header"><h2>Recent camera activity</h2><a href="?page=monitoring&amp;demo=1">Open monitoring</a></div>
            <div class="activity-grid">
                <?php foreach ([['North Gate','Harbor Residence'],['Office Lobby','Central Office'],['Loading Bay','West Warehouse']] as [$camera,$property]): ?>
                    <article class="camera-card">
                        <div class="camera-feed"><span class="feed-live"><i></i> Live</span></div>
                        <div class="camera-meta"><div><strong><?= $camera ?></strong><small><?= $property ?></small></div><span class="camera-state"><i class="status-dot"></i> Online</span></div>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>
        <section class="card panel">
            <div class="panel-header"><h2>Latest security events</h2><a href="?page=events&amp;demo=1">View all</a></div>
            <div class="event-list">
                <div class="event-row"><span class="severity-dot critical"></span><div class="event-copy"><strong>Perimeter motion detected</strong><small>North Gate · Harbor Residence</small></div><time class="event-time">2m</time></div>
                <div class="event-row"><span class="severity-dot warning"></span><div class="event-copy"><strong>Person at restricted zone</strong><small>Loading Bay · West Warehouse</small></div><time class="event-time">18m</time></div>
                <div class="event-row"><span class="severity-dot info"></span><div class="event-copy"><strong>Unusual entry pattern</strong><small>Office Lobby · Central Office</small></div><time class="event-time">41m</time></div>
            </div>
        </section>
    </div>

    <div class="secondary-grid">
        <section class="card panel">
            <div class="panel-header"><h2>Events over time</h2><div class="segmented-control"><button type="button" class="active">7D</button><button type="button">30D</button><button type="button">90D</button></div></div>
            <div class="chart-wrap">
                <?php foreach ([42,58,38,72,64,88,68] as $i => $height): ?>
                    <div class="chart-column"><div class="chart-bar" style="height:<?= $height ?>%"></div><span><?= ['Mon','Tue','Wed','Thu','Fri','Sat','Sun'][$i] ?></span></div>
                <?php endforeach; ?>
            </div>
        </section>
        <section class="card panel">
            <div class="panel-header"><h2>Property status</h2><a href="?page=properties&amp;demo=1">Manage</a></div>
            <div class="property-list">
                <div class="property-row"><span class="property-icon"><?= icon('building',18) ?></span><div><strong>Harbor Residence</strong><small>6 cameras · Residential</small></div><span class="status-pill online">Operational</span></div>
                <div class="property-row"><span class="property-icon"><?= icon('building',18) ?></span><div><strong>Central Office</strong><small>8 cameras · Commercial</small></div><span class="status-pill online">Operational</span></div>
                <div class="property-row"><span class="property-icon"><?= icon('building',18) ?></span><div><strong>West Warehouse</strong><small>5 cameras · Commercial</small></div><span class="status-pill warning">Review</span></div>
            </div>
        </section>
    </div>
<?php endif; ?>
