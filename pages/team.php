<?php
$members = [];
$queryFailed = false;

try {
    if ($currentUser['role'] === 'system_admin') {
        $members = SentrixDatabase::fetchAll(
            $pdo,
            "SELECT id, name, email, role, status, last_login_at
             FROM users
             WHERE deleted_at IS NULL
             ORDER BY name"
        );
    } else {
        [$propertyScope, $propertyParameters] = sentrixPropertyScope($currentUser);
        $members = SentrixDatabase::fetchAll(
            $pdo,
            "SELECT DISTINCT u.id, u.name, u.email, u.role, u.status, u.last_login_at
             FROM users u
             WHERE u.deleted_at IS NULL
                AND (
                    u.id = ?
                    OR EXISTS (
                        SELECT 1
                        FROM property_members pm
                        INNER JOIN properties p ON p.id = pm.property_id
                        WHERE pm.user_id = u.id AND {$propertyScope}
                    )
                    OR EXISTS (
                        SELECT 1
                        FROM properties p
                        WHERE p.owner_user_id = u.id AND {$propertyScope}
                    )
                )
             ORDER BY u.name",
            array_merge([(int) $currentUser['id']], $propertyParameters, $propertyParameters)
        );
    }
} catch (PDOException $exception) {
    error_log('SENTRIX team query failed: ' . $exception->getMessage());
    $queryFailed = true;
}
?>
<div class="page-header"><div><h1>Team &amp; users</h1><p>Accounts associated with properties you own or manage.</p></div></div>
<?php if ($queryFailed): ?>
    <div class="card panel"><span class="eyebrow">Data unavailable</span><h2>Team accounts could not be loaded</h2><p>Check the database schema and application error log.</p></div>
<?php elseif (!$members): ?>
    <div class="card panel"><span class="eyebrow">No accounts</span><h2>No team accounts are available</h2><p>Accounts assigned to your properties will appear here.</p></div>
<?php else: ?>
    <div class="card table-wrap"><table class="data-table"><thead><tr><th>Member</th><th>Role</th><th>Status</th><th>Last sign-in</th></tr></thead><tbody>
    <?php foreach ($members as $member): ?>
        <tr>
            <td><strong><?= htmlspecialchars($member['name'], ENT_QUOTES, 'UTF-8') ?></strong><br><small><?= htmlspecialchars($member['email'], ENT_QUOTES, 'UTF-8') ?></small></td>
            <td><?= htmlspecialchars(ucwords(str_replace('_', ' ', $member['role'])), ENT_QUOTES, 'UTF-8') ?></td>
            <td><span class="status-pill <?= $member['status'] === 'active' ? 'online' : 'warning' ?>"><?= htmlspecialchars(ucfirst($member['status']), ENT_QUOTES, 'UTF-8') ?></span></td>
            <td><?= $member['last_login_at'] ? htmlspecialchars(date('M j, Y g:i A', strtotime($member['last_login_at'])), ENT_QUOTES, 'UTF-8') : 'Never' ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody></table></div>
<?php endif; ?>
