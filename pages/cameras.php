<div class="page-header"><div><h1>Cameras & devices</h1><p>Register, configure and monitor physical camera devices.</p></div><div class="page-actions"><button class="button primary" type="button" data-modal="Register device">Register device</button></div></div>
<?php if (!$demo): ?>
<div class="card panel"><span class="eyebrow">No data</span><h2>Devices unavailable</h2><p>Connect the PHP/MySQL backend or open <a href="?page=cameras&amp;demo=1"><strong>demo mode</strong></a>.</p></div>
<?php else: ?>
<div class="toolbar"><div class="filters"><select class="select"><option>All statuses</option><option>Online</option><option>Offline</option></select><select class="select"><option>All properties</option></select></div></div>
<div class="card table-wrap"><table class="data-table"><thead><tr><th>Device</th><th>Property</th><th>Connection</th><th>Firmware</th><th>Last seen</th><th></th></tr></thead><tbody>
<tr><td><strong>North Gate</strong><br><small>CAM-NG-01</small></td><td>Harbor Residence</td><td><span class="status-pill online">Online</span></td><td>v2.8.1</td><td>Now</td><td><button class="text-button" type="button" data-toast="Device controls opened">Configure</button></td></tr>
<tr><td><strong>Office Lobby</strong><br><small>CAM-OL-02</small></td><td>Central Office</td><td><span class="status-pill online">Online</span></td><td>v2.8.1</td><td>1 min ago</td><td><button class="text-button" type="button" data-toast="Device controls opened">Configure</button></td></tr>
<tr><td><strong>Warehouse 04</strong><br><small>CAM-WH-04</small></td><td>West Warehouse</td><td><span class="status-pill critical">Offline</span></td><td>v2.7.4</td><td>28 min ago</td><td><button class="text-button" type="button" data-toast="Connection check started">Diagnose</button></td></tr>
</tbody></table></div>
<?php endif; ?>
