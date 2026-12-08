<div class="page-header"><div><h1>Properties</h1><p>Manage locations, permissions and camera coverage.</p></div><div class="page-actions"><button class="button primary" type="button" data-modal="Add property">Add property</button></div></div>
<?php if (!$demo): ?>
<div class="card panel"><span class="eyebrow">No data</span><h2>Properties unavailable</h2><p>Connect the PHP/MySQL backend or open <a href="?page=properties&amp;demo=1"><strong>demo mode</strong></a>.</p></div>
<?php else: ?>
<div class="card table-wrap"><table class="data-table"><thead><tr><th>Property</th><th>Type</th><th>Cameras</th><th>Status</th><th>Last activity</th><th></th></tr></thead><tbody>
<tr><td><strong>Harbor Residence</strong></td><td>Residential</td><td>6</td><td><span class="status-pill online">Operational</span></td><td>2 min ago</td><td><button class="text-button" type="button" data-toast="Property selected">Open</button></td></tr>
<tr><td><strong>Central Office</strong></td><td>Commercial</td><td>8</td><td><span class="status-pill online">Operational</span></td><td>7 min ago</td><td><button class="text-button" type="button" data-toast="Property selected">Open</button></td></tr>
<tr><td><strong>West Warehouse</strong></td><td>Commercial</td><td>5</td><td><span class="status-pill warning">Review</span></td><td>18 min ago</td><td><button class="text-button" type="button" data-toast="Property selected">Open</button></td></tr>
</tbody></table></div>
<?php endif; ?>
