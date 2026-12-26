ALTER TABLE users
    ADD COLUMN telegram_chat_id VARCHAR(64) NULL AFTER whatsapp_opt_in,
    ADD COLUMN telegram_opt_in TINYINT(1) NOT NULL DEFAULT 0 AFTER telegram_chat_id;

ALTER TABLE alert_rules
    ADD COLUMN telegram_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER whatsapp_enabled;

ALTER TABLE user_settings
    ADD COLUMN telegram_notifications_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER whatsapp_minimum_severity,
    ADD COLUMN telegram_minimum_severity
        ENUM('informational', 'low', 'medium', 'high', 'critical')
        NOT NULL DEFAULT 'high' AFTER telegram_notifications_enabled;

ALTER TABLE notification_logs
    MODIFY channel ENUM('in_app', 'whatsapp', 'telegram', 'email', 'sms', 'push', 'webhook') NOT NULL;
