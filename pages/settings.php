<?php
$saveMessage = '';
$saveFailed = false;
$settings = [
    'timezone' => 'UTC',
    'phone_number' => '',
    'whatsapp_opt_in' => 0,
    'whatsapp_notifications_enabled' => 0,
    'whatsapp_minimum_severity' => 'high',
    'telegram_chat_id' => '',
    'telegram_opt_in' => 0,
    'telegram_notifications_enabled' => 0,
    'telegram_minimum_severity' => 'high',
    'email_notifications_enabled' => 1,
    'critical_alert_sound_enabled' => 1,
    'privacy_safe_thumbnails_enabled' => 1,
];
$timezones = ['UTC', 'Africa/Nairobi', 'Africa/Kampala', 'Africa/Dar_es_Salaam'];
$severityLevels = ['informational', 'low', 'medium', 'high', 'critical'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!sentrixVerifyCsrfToken($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        $saveMessage = 'Your request expired. Refresh the page and try again.';
        $saveFailed = true;
    } else {
        $timezone = (string) ($_POST['timezone'] ?? 'UTC');
        $phoneNumber = trim((string) ($_POST['phone_number'] ?? ''));
        $whatsappOptIn = isset($_POST['whatsapp_opt_in']) ? 1 : 0;
        $whatsappEnabled = isset($_POST['whatsapp_notifications_enabled']) ? 1 : 0;
        $minimumSeverity = (string) ($_POST['whatsapp_minimum_severity'] ?? 'high');
        $telegramChatId = trim((string) ($_POST['telegram_chat_id'] ?? ''));
        $telegramOptIn = isset($_POST['telegram_opt_in']) ? 1 : 0;
        $telegramEnabled = isset($_POST['telegram_notifications_enabled']) ? 1 : 0;
        $telegramMinimumSeverity = (string) ($_POST['telegram_minimum_severity'] ?? 'high');

        if (
            !in_array($timezone, $timezones, true)
            || !in_array($minimumSeverity, $severityLevels, true)
            || !in_array($telegramMinimumSeverity, $severityLevels, true)
        ) {
            http_response_code(422);
            $saveMessage = 'Choose a supported time zone and notification severity thresholds.';
            $saveFailed = true;
        } elseif (
            ($phoneNumber !== '' && !preg_match('/^\+[1-9][0-9]{7,14}$/', $phoneNumber))
            || ($whatsappOptIn === 1 && $phoneNumber === '')
        ) {
            http_response_code(422);
            $saveMessage = 'Enter a valid phone number in international E.164 format before enabling consent.';
            $saveFailed = true;
        } elseif (
            ($telegramChatId !== '' && !preg_match('/^-?[1-9][0-9]{0,19}$/D', $telegramChatId))
            || ($telegramOptIn === 1 && $telegramChatId === '')
        ) {
            http_response_code(422);
            $saveMessage = 'Enter a valid Telegram chat ID before enabling Telegram consent.';
            $saveFailed = true;
        } else {
            $settings = [
                'timezone' => $timezone,
                'phone_number' => $phoneNumber,
                'whatsapp_opt_in' => $whatsappOptIn,
                'whatsapp_notifications_enabled' => $whatsappEnabled,
                'whatsapp_minimum_severity' => $minimumSeverity,
                'telegram_chat_id' => $telegramChatId,
                'telegram_opt_in' => $telegramOptIn,
                'telegram_notifications_enabled' => $telegramEnabled,
                'telegram_minimum_severity' => $telegramMinimumSeverity,
                'email_notifications_enabled' => isset($_POST['email_notifications_enabled']) ? 1 : 0,
                'critical_alert_sound_enabled' => isset($_POST['critical_alert_sound_enabled']) ? 1 : 0,
                'privacy_safe_thumbnails_enabled' => isset($_POST['privacy_safe_thumbnails_enabled']) ? 1 : 0,
            ];
            try {
                $pdo->beginTransaction();
                SentrixDatabase::prepare(
                    $pdo,
                    'UPDATE users
                     SET phone_number = ?, whatsapp_opt_in = ?, telegram_chat_id = ?, telegram_opt_in = ?
                     WHERE id = ?',
                    [
                        $phoneNumber !== '' ? $phoneNumber : null,
                        $whatsappOptIn,
                        $telegramChatId !== '' ? $telegramChatId : null,
                        $telegramOptIn,
                        (int) $currentUser['id'],
                    ]
                );
                SentrixDatabase::prepare(
                    $pdo,
                    "INSERT INTO user_settings
                        (user_id, timezone, email_notifications_enabled, whatsapp_notifications_enabled,
                         whatsapp_minimum_severity, telegram_notifications_enabled,
                         telegram_minimum_severity, critical_alert_sound_enabled,
                         privacy_safe_thumbnails_enabled)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE
                        timezone = VALUES(timezone),
                        email_notifications_enabled = VALUES(email_notifications_enabled),
                        whatsapp_notifications_enabled = VALUES(whatsapp_notifications_enabled),
                        whatsapp_minimum_severity = VALUES(whatsapp_minimum_severity),
                        telegram_notifications_enabled = VALUES(telegram_notifications_enabled),
                        telegram_minimum_severity = VALUES(telegram_minimum_severity),
                        critical_alert_sound_enabled = VALUES(critical_alert_sound_enabled),
                        privacy_safe_thumbnails_enabled = VALUES(privacy_safe_thumbnails_enabled)",
                    [
                        (int) $currentUser['id'],
                        $settings['timezone'],
                        $settings['email_notifications_enabled'],
                        $settings['whatsapp_notifications_enabled'],
                        $settings['whatsapp_minimum_severity'],
                        $settings['telegram_notifications_enabled'],
                        $settings['telegram_minimum_severity'],
                        $settings['critical_alert_sound_enabled'],
                        $settings['privacy_safe_thumbnails_enabled'],
                    ]
                );
                $pdo->commit();
                $saveMessage = 'Your preferences have been saved.';
            } catch (PDOException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('SENTRIX settings update failed: ' . $exception->getMessage());
                $saveMessage = 'Your preferences could not be saved. Check the latest database migration and application error log.';
                $saveFailed = true;
            }
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $saveFailed) {
    try {
        $account = SentrixDatabase::fetchOne(
            $pdo,
            'SELECT phone_number, whatsapp_opt_in, telegram_chat_id, telegram_opt_in
             FROM users WHERE id = ?',
            [(int) $currentUser['id']]
        );
        if ($account !== null) {
            $settings['phone_number'] = $account['phone_number'] ?? '';
            $settings['whatsapp_opt_in'] = (int) $account['whatsapp_opt_in'];
            $settings['telegram_chat_id'] = $account['telegram_chat_id'] ?? '';
            $settings['telegram_opt_in'] = (int) $account['telegram_opt_in'];
        }
        $storedSettings = SentrixDatabase::fetchOne(
            $pdo,
            'SELECT timezone, email_notifications_enabled, whatsapp_notifications_enabled,
                    whatsapp_minimum_severity, telegram_notifications_enabled,
                    telegram_minimum_severity, critical_alert_sound_enabled,
                    privacy_safe_thumbnails_enabled
             FROM user_settings
             WHERE user_id = ?',
            [(int) $currentUser['id']]
        );
        if ($storedSettings !== null) {
            $settings = array_merge($settings, $storedSettings);
        }
    } catch (PDOException $exception) {
        error_log('SENTRIX settings query failed: ' . $exception->getMessage());
        $saveMessage = 'Preferences could not be loaded. Check the database schema and application error log.';
        $saveFailed = true;
    }
}
?>
<div class="page-header"><div><h1>Settings</h1><p>Manage your personal time zone and notification preferences.</p></div></div>
<?php if ($saveMessage !== ''): ?><div class="card panel <?= $saveFailed ? 'auth-error' : '' ?>" role="status"><?= htmlspecialchars($saveMessage, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
<form method="post" action="?page=settings" class="settings-grid">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(sentrixCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
    <section class="card panel">
        <div class="panel-header"><h2>Personal preferences</h2></div>
        <div class="setting-row"><div class="setting-copy"><strong>Time zone</strong><small>Used for event timestamps and reports.</small></div>
            <select class="select" name="timezone">
                <?php foreach ($timezones as $timezone): ?><option value="<?= htmlspecialchars($timezone, ENT_QUOTES, 'UTF-8') ?>" <?= $settings['timezone'] === $timezone ? 'selected' : '' ?>><?= htmlspecialchars($timezone, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="setting-row"><div class="setting-copy"><strong>WhatsApp number</strong><small>Use international E.164 format, for example +15551234567.</small></div><input class="select" type="tel" name="phone_number" autocomplete="tel" maxlength="20" value="<?= htmlspecialchars($settings['phone_number'], ENT_QUOTES, 'UTF-8') ?>"></div>
        <div class="setting-row"><div class="setting-copy"><strong>WhatsApp consent</strong><small>Confirm that this number may receive security notifications.</small></div><label class="preference-check"><input type="checkbox" name="whatsapp_opt_in" value="1" <?= (int) $settings['whatsapp_opt_in'] === 1 ? 'checked' : '' ?>><span>I consent</span></label></div>
        <div class="setting-row"><div class="setting-copy"><strong>WhatsApp alerts</strong><small>Receive alerts that match your minimum severity.</small></div><label class="preference-check"><input type="checkbox" name="whatsapp_notifications_enabled" value="1" <?= (int) $settings['whatsapp_notifications_enabled'] === 1 ? 'checked' : '' ?>><span>Enabled</span></label></div>
        <div class="setting-row"><div class="setting-copy"><strong>Minimum WhatsApp severity</strong><small>Lower-severity events are not sent to your number.</small></div><select class="select" name="whatsapp_minimum_severity"><?php foreach ($severityLevels as $severity): ?><option value="<?= htmlspecialchars($severity, ENT_QUOTES, 'UTF-8') ?>" <?= $settings['whatsapp_minimum_severity'] === $severity ? 'selected' : '' ?>><?= htmlspecialchars(ucfirst($severity), ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></div>
        <div class="setting-row"><div class="setting-copy"><strong>Telegram chat ID</strong><small>Create a bot, open its chat, send /start, then enter your numeric chat ID.</small></div><input class="select" type="text" name="telegram_chat_id" autocomplete="off" maxlength="64" value="<?= htmlspecialchars($settings['telegram_chat_id'], ENT_QUOTES, 'UTF-8') ?>"></div>
        <div class="setting-row"><div class="setting-copy"><strong>Telegram consent</strong><small>Confirm that this Telegram chat may receive security notifications.</small></div><label class="preference-check"><input type="checkbox" name="telegram_opt_in" value="1" <?= (int) $settings['telegram_opt_in'] === 1 ? 'checked' : '' ?>><span>I consent</span></label></div>
        <div class="setting-row"><div class="setting-copy"><strong>Telegram alerts</strong><small>Receive alerts that match your minimum severity. The bot must be started by you first.</small></div><label class="preference-check"><input type="checkbox" name="telegram_notifications_enabled" value="1" <?= (int) $settings['telegram_notifications_enabled'] === 1 ? 'checked' : '' ?>><span>Enabled</span></label></div>
        <div class="setting-row"><div class="setting-copy"><strong>Minimum Telegram severity</strong><small>Lower-severity events are not sent to your chat.</small></div><select class="select" name="telegram_minimum_severity"><?php foreach ($severityLevels as $severity): ?><option value="<?= htmlspecialchars($severity, ENT_QUOTES, 'UTF-8') ?>" <?= $settings['telegram_minimum_severity'] === $severity ? 'selected' : '' ?>><?= htmlspecialchars(ucfirst($severity), ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></div>
        <?php foreach ([
            'email_notifications_enabled' => ['Email notifications', 'Receive alert summaries and system updates.'],
            'critical_alert_sound_enabled' => ['Critical alert sounds', 'Enable an audible signal for critical events.'],
            'privacy_safe_thumbnails_enabled' => ['Privacy-safe thumbnails', 'Blur evidence previews on notification surfaces.'],
        ] as $field => [$label, $description]): ?>
            <div class="setting-row">
                <div class="setting-copy"><strong><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></strong><small><?= htmlspecialchars($description, ENT_QUOTES, 'UTF-8') ?></small></div>
                <label class="preference-check"><input type="checkbox" name="<?= htmlspecialchars($field, ENT_QUOTES, 'UTF-8') ?>" value="1" <?= (int) $settings[$field] === 1 ? 'checked' : '' ?>><span>Enabled</span></label>
            </div>
        <?php endforeach; ?>
        <div class="page-actions"><button class="button primary" type="submit">Save preferences</button></div>
    </section>
</form>
