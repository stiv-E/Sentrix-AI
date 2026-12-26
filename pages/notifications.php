<?php
$properties = [];
$recipients = [];
$selectedPropertyId = filter_var($_POST['property_id'] ?? $_GET['property_id'] ?? null, FILTER_VALIDATE_INT);
$message = '';
$failed = false;
$severityLevels = ['informational', 'low', 'medium', 'high', 'critical'];
$recipientRoles = ['Owner', 'Site Manager', 'Guard', 'Operator', 'Other'];
$eventTypes = [
    'person_presence' => 'Person presence observed',
    'vehicle_presence' => 'Vehicle observed',
    'object_observed' => 'Object observed',
    'image_analysis' => 'Image analysis',
    'motion_detected' => 'Device motion event',
    'manual_capture' => 'Device manual capture event',
    'sensor_event' => 'Device sensor event',
    'restricted_area_entry' => 'Restricted-area entry (not yet generated)',
    'restricted_area_loitering' => 'Prolonged presence (not yet generated)',
    'after_hours_activity' => 'After-hours activity (not yet generated)',
    'face_obscuration' => 'Face obscuration observation (not yet generated)',
    'camera_tampering' => 'Camera tampering (not yet generated)',
    'camera_offline' => 'Camera offline (not yet generated)',
    'ai_analysis_failure' => 'Critical AI-analysis failure (not yet generated)',
];

try {
    $properties = sentrixManagedProperties($pdo, $currentUser);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $propertyId = filter_var($_POST['property_id'] ?? null, FILTER_VALIDATE_INT);
        $userId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
        $severity = (string) ($_POST['minimum_severity'] ?? '');
        $roleLabel = trim((string) ($_POST['role_label'] ?? ''));
        $shiftLabel = trim((string) ($_POST['shift_label'] ?? ''));
        $selectedTypes = $_POST['event_types'] ?? [];
        $allTypes = isset($_POST['all_event_types']);

        if (!sentrixVerifyCsrfToken($_POST['csrf_token'] ?? null)) {
            http_response_code(400);
            throw new InvalidArgumentException('Your request token is invalid. Refresh and try again.');
        }
        if (
            $propertyId === false || $propertyId === null
            || $userId === false || $userId === null
            || !sentrixCanManageProperty($pdo, $currentUser, (int) $propertyId)
        ) {
            http_response_code(403);
            throw new InvalidArgumentException('You cannot manage notification recipients for that property.');
        }
        if (
            !in_array($severity, $severityLevels, true)
            || !is_array($selectedTypes)
            || !in_array($roleLabel, $recipientRoles, true)
            || strlen($shiftLabel) > 80
        ) {
            http_response_code(422);
            throw new InvalidArgumentException('Choose a supported role, shift label, severity, and event preference.');
        }

        $recipient = SentrixDatabase::fetchOne(
            $pdo,
            "SELECT u.id
             FROM properties p
             INNER JOIN users u ON u.status = 'active' AND u.deleted_at IS NULL
             LEFT JOIN property_members pm
                ON pm.property_id = p.id AND pm.user_id = u.id AND pm.accepted_at IS NOT NULL
             WHERE p.id = ? AND (
                p.owner_user_id = u.id
                OR pm.permission_level IN ('owner', 'manager', 'operator')
             ) AND u.id = ?",
            [(int) $propertyId, (int) $userId]
        );
        if ($recipient === null) {
            http_response_code(403);
            throw new InvalidArgumentException('That user is not an authorized notification recipient for this property.');
        }
        foreach ($selectedTypes as $eventType) {
            if (!is_string($eventType) || !isset($eventTypes[$eventType])) {
                http_response_code(422);
                throw new InvalidArgumentException('The event type preference is invalid.');
            }
        }

        $eventTypesJson = $allTypes ? null : json_encode(array_values(array_unique($selectedTypes)));
        if (!$allTypes && $eventTypesJson === false) {
            throw new RuntimeException('Event preferences could not be saved.');
        }
        SentrixDatabase::prepare(
            $pdo,
            "INSERT INTO property_notification_recipients
                (property_id, user_id, channel, enabled, minimum_severity, event_types,
                 role_label, shift_label, created_by)
             VALUES (?, ?, 'whatsapp', ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE enabled = VALUES(enabled),
                minimum_severity = VALUES(minimum_severity),
                event_types = VALUES(event_types), role_label = VALUES(role_label),
                shift_label = VALUES(shift_label), created_by = VALUES(created_by),
                updated_at = CURRENT_TIMESTAMP",
            [
                (int) $propertyId,
                (int) $userId,
                isset($_POST['enabled']) ? 1 : 0,
                $severity,
                $eventTypesJson,
                $roleLabel,
                $shiftLabel !== '' ? $shiftLabel : null,
                (int) $currentUser['id'],
            ]
        );
        $message = 'Property notification preferences saved.';
        $selectedPropertyId = (int) $propertyId;
    }

    if ($selectedPropertyId && sentrixCanManageProperty($pdo, $currentUser, (int) $selectedPropertyId)) {
        $recipients = SentrixDatabase::fetchAll(
            $pdo,
            "SELECT u.id, u.name, u.email, u.phone_number, u.whatsapp_opt_in,
                    us.whatsapp_notifications_enabled AS personal_enabled,
                    nr.id AS property_preference_id, nr.enabled AS property_enabled,
                    nr.minimum_severity,
                    COALESCE(nr.role_label,
                        CASE WHEN p.owner_user_id = u.id THEN 'Owner'
                             WHEN pm.permission_level = 'manager' THEN 'Site Manager'
                             WHEN pm.permission_level = 'operator' THEN 'Operator'
                             ELSE 'Other' END) AS role_label,
                    nr.shift_label,
                    nr.event_types
             FROM properties p
             INNER JOIN users u ON u.status = 'active' AND u.deleted_at IS NULL
             LEFT JOIN property_members pm
                ON pm.property_id = p.id AND pm.user_id = u.id AND pm.accepted_at IS NOT NULL
             LEFT JOIN user_settings us ON us.user_id = u.id
             LEFT JOIN property_notification_recipients nr
                ON nr.property_id = p.id AND nr.user_id = u.id AND nr.channel = 'whatsapp'
             WHERE p.id = ? AND (
                p.owner_user_id = u.id
                OR pm.permission_level IN ('owner', 'manager', 'operator')
             )
             ORDER BY u.name",
            [(int) $selectedPropertyId]
        );
    }
} catch (InvalidArgumentException $exception) {
    $message = $exception->getMessage();
    $failed = true;
} catch (Throwable $exception) {
    error_log('SENTRIX notification settings failed: ' . $exception->getMessage());
    $message = 'Notification settings could not be loaded or saved. Check the latest database migration and application error log.';
    $failed = true;
}

if (!$properties) {
    http_response_code(403);
}
?>
<div class="page-header"><div><h1>Notification settings</h1><p>Manage authorized property routes. The recipient must opt in under Settings; administrators cannot grant consent on another person’s behalf.</p></div></div>
<?php if ($message !== ''): ?><div class="card panel <?= $failed ? 'auth-error' : '' ?>" role="status"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
<?php if (!$properties): ?>
    <section class="card panel"><h2>No manageable properties</h2><p>Only property owners, managers, and system administrators can manage recipients.</p></section>
<?php else: ?>
    <section class="card panel">
        <form method="get" action="index.php" class="toolbar">
            <input type="hidden" name="page" value="notifications">
            <label class="field"><span>Property</span><select name="property_id" required>
                <option value="">Select a property</option>
                <?php foreach ($properties as $property): ?>
                    <option value="<?= (int) $property['id'] ?>" <?= (int) $selectedPropertyId === (int) $property['id'] ? 'selected' : '' ?>><?= htmlspecialchars($property['name'], ENT_QUOTES, 'UTF-8') ?></option>
                <?php endforeach; ?>
            </select></label>
            <button class="button secondary" type="submit">Load recipients</button>
        </form>
        <?php if ($selectedPropertyId && $recipients): ?>
            <div class="card table-wrap"><table class="data-table">
                <thead><tr><th>Authorized user</th><th>Contact consent</th><th>Role / shift</th><th>Property WhatsApp</th><th>Minimum severity</th><th>Event types</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($recipients as $recipient): ?>
                    <?php
                    $storedTypes = json_decode((string) ($recipient['event_types'] ?? ''), true);
                    $selectedTypes = is_array($storedTypes) ? $storedTypes : array_keys($eventTypes);
                    $hasConsent = (int) $recipient['whatsapp_opt_in'] === 1
                        && is_string($recipient['phone_number'])
                        && preg_match('/^\+[1-9][0-9]{7,14}$/', $recipient['phone_number']) === 1;
                    $propertyEnabled = $recipient['property_enabled'] === null
                        ? (int) ($recipient['personal_enabled'] ?? 0)
                        : (int) $recipient['property_enabled'];
                    $roleLabel = $recipient['role_label'] ?: 'Owner';
                    ?>
                    <tr><td>
                        <strong><?= htmlspecialchars($recipient['name'], ENT_QUOTES, 'UTF-8') ?></strong><br>
                        <small><?= htmlspecialchars($recipient['email'], ENT_QUOTES, 'UTF-8') ?></small>
                    </td><td>
                        <label class="preference-check"><input type="checkbox" disabled <?= $hasConsent ? 'checked' : '' ?>><span><?= $hasConsent ? 'Consent on file' : 'Consent required' ?></span></label>
                        <?php if ($hasConsent): ?><small><?= htmlspecialchars($recipient['phone_number'], ENT_QUOTES, 'UTF-8') ?></small><?php else: ?><small><a href="?page=settings">User manages consent</a></small><?php endif; ?>
                    </td><td colspan="5">
                        <form method="post" action="?page=notifications" class="notification-recipient-form">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(sentrixCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                            <input type="hidden" name="property_id" value="<?= (int) $selectedPropertyId ?>">
                            <input type="hidden" name="user_id" value="<?= (int) $recipient['id'] ?>">
                            <label class="field"><span>Role</span><select name="role_label"><?php foreach ($recipientRoles as $role): ?><option value="<?= htmlspecialchars($role, ENT_QUOTES, 'UTF-8') ?>" <?= $roleLabel === $role ? 'selected' : '' ?>><?= htmlspecialchars($role, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></label>
                            <label class="field"><span>Shift</span><input name="shift_label" maxlength="80" placeholder="e.g. Night / On call" value="<?= htmlspecialchars((string) ($recipient['shift_label'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"></label>
                            <label class="preference-check"><input type="checkbox" name="enabled" value="1" <?= $propertyEnabled ? 'checked' : '' ?> <?= $hasConsent ? '' : 'disabled' ?>><span>Enabled<?= !$hasConsent ? ' · consent required' : '' ?></span></label>
                            <label class="field"><span class="sr-only">Minimum severity</span><select name="minimum_severity">
                                <?php foreach ($severityLevels as $severity): ?>
                                    <option value="<?= htmlspecialchars($severity, ENT_QUOTES, 'UTF-8') ?>" <?= ($recipient['minimum_severity'] ?? 'high') === $severity ? 'selected' : '' ?>><?= htmlspecialchars(ucfirst($severity), ENT_QUOTES, 'UTF-8') ?></option>
                                <?php endforeach; ?>
                            </select></label>
                            <details>
                                <summary>Event types</summary>
                                <label class="preference-check"><input type="checkbox" name="all_event_types" value="1" <?= $recipient['event_types'] === null ? 'checked' : '' ?>><span>All event types</span></label>
                                <?php foreach ($eventTypes as $eventType => $label): ?>
                                    <label class="preference-check"><input type="checkbox" name="event_types[]" value="<?= htmlspecialchars($eventType, ENT_QUOTES, 'UTF-8') ?>" <?= in_array($eventType, $selectedTypes, true) ? 'checked' : '' ?>><span><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></span></label>
                                <?php endforeach; ?>
                            </details>
                            <button class="text-button" type="submit"><?= $recipient['property_preference_id'] === null ? 'Add route' : 'Save route' ?></button>
                        </form>
                    </td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php elseif ($selectedPropertyId): ?>
            <p class="empty-state">No authorized users are available for this property. Add accepted property members first; each user must opt in personally before WhatsApp routing can be enabled.</p>
        <?php endif; ?>
    </section>
<?php endif; ?>

<?php if (sentrixCanManageUsers($currentUser)): ?>
    <section class="card panel" style="margin-top:16px">
        <div class="panel-header"><div><span class="eyebrow">Meta Cloud API</span><h2>Connection and template test</h2></div></div>
        <input type="hidden" id="whatsappCsrfToken" value="<?= htmlspecialchars(sentrixCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
        <p class="rule-guidance">The connection test checks the configured phone number. The separate test action submits Meta's approved hello_world template to WHATSAPP_RECIPIENT_NUMBER. A successful response means Meta accepted the message; it does not confirm delivery.</p>
        <div class="page-actions">
            <button class="button secondary" type="button" data-whatsapp-action="validate">Validate configuration and connection</button>
            <button class="button primary" type="button" data-whatsapp-action="send_test">Send hello_world test template</button>
        </div>
        <p class="diagnostic-note" id="whatsappTestStatus" role="status" aria-live="polite"></p>
    </section>
    <script>
    document.querySelectorAll('[data-whatsapp-action]').forEach(function (button) {
        button.addEventListener('click', async function () {
            const status = document.getElementById('whatsappTestStatus');
            document.querySelectorAll('[data-whatsapp-action]').forEach(function (item) { item.disabled = true; });
            status.textContent = button.dataset.whatsappAction === 'send_test'
                ? 'Submitting the approved hello_world template to the configured test recipient…'
                : 'Checking configuration and Meta connectivity…';
            const formData = new FormData();
            formData.set('csrf_token', document.getElementById('whatsappCsrfToken').value);
            formData.set('action', button.dataset.whatsappAction);
            try {
                const response = await fetch('api/whatsapp_diagnostics.php', { method: 'POST', body: formData });
                const payload = await response.json();
                if (!response.ok || !payload.success) {
                    const missing = Array.isArray(payload.missing) ? ' Missing: ' + payload.missing.join(', ') : '';
                    throw new Error((payload.error || 'WhatsApp diagnostics failed.') + missing);
                }
                const templateWarning = payload.alerts_ready === false
                    ? ' Security alerts are not ready. Configure: ' + (payload.missing_alert_settings || []).join(', ') + '.'
                    : '';
                status.textContent = payload.message + templateWarning;
            } catch (error) {
                status.textContent = error instanceof Error ? error.message : 'WhatsApp diagnostics failed.';
            } finally {
                document.querySelectorAll('[data-whatsapp-action]').forEach(function (item) { item.disabled = false; });
            }
        });
    });
    </script>
<?php endif; ?>
