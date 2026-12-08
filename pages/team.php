<div class="page-header"><div><h1>Team & users</h1><p>Manage team access and property-level permissions.</p></div><div class="page-actions"><button class="button primary" type="button" data-modal="Invite team member">Invite member</button></div></div>
<?php if (!$demo): ?>
<div class="card panel"><span class="eyebrow">No data</span><h2>Team unavailable</h2><p>Connect the PHP/MySQL backend or open <a href="?page=team&amp;demo=1"><strong>demo mode</strong></a>.</p></div>
<?php else: ?>
<div class="toolbar"><div class="filters"><select class="select"><option>All roles</option><option>Administrator</option><option>Operator</option></select></div></div>
<div class="card table-wrap"><table class="data-table"><thead><tr><th>Member</th><th>Role</th><th>Properties</th><th>Status</th><th>Last active</th><th></th></tr></thead><tbody>
<tr><td><strong>Alex Rivera</strong><br><small>alex@sentrix.demo</small></td><td>Administrator</td><td>All</td><td><span class="status-pill online">Active</span></td><td>Now</td><td><button class="text-button" type="button" data-toast="Member settings opened">Manage</button></td></tr>
<tr><td><strong>Jordan Lee</strong><br><small>jordan@sentrix.demo</small></td><td>Operator</td><td>3 properties</td><td><span class="status-pill online">Active</span></td><td>12 min ago</td><td><button class="text-button" type="button" data-toast="Member settings opened">Manage</button></td></tr>
<tr><td><strong>Sam Okafor</strong><br><small>sam@sentrix.demo</small></td><td>Viewer</td><td>1 property</td><td><span class="status-pill warning">Pending</span></td><td>Invitation sent</td><td><button class="text-button" type="button" data-toast="Invitation resent">Resend</button></td></tr>
</tbody></table></div>
<?php endif; ?>
