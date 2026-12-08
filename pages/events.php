<div class="page-header"><div><h1>Security events</h1><p>Review detected activity and incident history.</p></div><div class="page-actions"><button class="button secondary" type="button" data-toast="Event report prepared">Export</button></div></div>
<?php if (!$demo): ?>
<div class="card panel"><span class="eyebrow">No events loaded</span><h2>Event history unavailable</h2><p>Connect the PHP/MySQL backend or open <a href="?page=events&amp;demo=1"><strong>demo mode</strong></a>.</p></div>
<?php else: ?>
<div class="toolbar"><div class="filters"><select class="select"><option>All severities</option><option>Critical</option><option>Warning</option></select><select class="select"><option>All properties</option></select><select class="select"><option>Today</option><option>Last 7 days</option></select></div></div>
<div class="card table-wrap"><table class="data-table"><thead><tr><th>Event</th><th>Property</th><th>Camera</th><th>Severity</th><th>Time</th><th>Status</th></tr></thead><tbody>
<tr><td><strong>Perimeter motion detected</strong></td><td>Harbor Residence</td><td>North Gate</td><td><span class="status-pill critical">Critical</span></td><td>05:20</td><td><button class="text-button" type="button" data-toast="Event opened">Review</button></td></tr>
<tr><td><strong>Person at restricted zone</strong></td><td>West Warehouse</td><td>Loading Bay</td><td><span class="status-pill warning">Warning</span></td><td>05:04</td><td><button class="text-button" type="button" data-toast="Event opened">Review</button></td></tr>
<tr><td><strong>Unusual entry pattern</strong></td><td>Central Office</td><td>Office Lobby</td><td><span class="status-pill online">Informational</span></td><td>04:41</td><td><button class="text-button" type="button" data-toast="Event opened">Review</button></td></tr>
</tbody></table></div>
<?php endif; ?>
