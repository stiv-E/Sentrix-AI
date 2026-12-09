ALTER TABLE users
    ADD COLUMN phone_number VARCHAR(20) NULL AFTER status,
    ADD COLUMN whatsapp_opt_in TINYINT(1) NOT NULL DEFAULT 0 AFTER phone_number;

ALTER TABLE devices
    ADD COLUMN api_token_hash CHAR(64) NULL AFTER external_device_key;

ALTER TABLE properties
    ADD COLUMN data_source ENUM('live', 'simulation') NOT NULL DEFAULT 'live' AFTER status;
UPDATE properties p
INNER JOIN users u ON u.id = p.owner_user_id
SET p.data_source = 'simulation'
WHERE u.email LIKE '%@sentrix.demo';

ALTER TABLE devices
    ADD COLUMN data_source ENUM('live', 'simulation') NOT NULL DEFAULT 'live' AFTER api_token_hash;
UPDATE devices SET data_source = 'simulation' WHERE external_device_key LIKE 'DEMO-%';
UPDATE events e
INNER JOIN devices d ON d.id = e.device_id
SET e.source = 'demonstration'
WHERE d.data_source = 'simulation' AND e.source <> 'demonstration';

ALTER TABLE image_analyses
    ADD COLUMN detection_category VARCHAR(80) NOT NULL DEFAULT 'image_analysis' AFTER status,
    ADD COLUMN severity_reason TEXT NULL AFTER confidence_values,
    ADD COLUMN recommended_action TEXT NULL AFTER severity_reason;

ALTER TABLE events
    MODIFY severity ENUM('informational', 'low', 'medium', 'high', 'warning', 'critical')
        NOT NULL DEFAULT 'informational';
UPDATE events SET severity = 'medium' WHERE severity = 'warning';
ALTER TABLE events
    MODIFY severity ENUM('informational', 'low', 'medium', 'high', 'critical')
        NOT NULL DEFAULT 'informational';

ALTER TABLE alerts
    MODIFY severity ENUM('informational', 'low', 'medium', 'high', 'warning', 'critical')
        NOT NULL DEFAULT 'informational';
UPDATE alerts SET severity = 'medium' WHERE severity = 'warning';
ALTER TABLE alerts
    MODIFY severity ENUM('informational', 'low', 'medium', 'high', 'critical')
        NOT NULL DEFAULT 'informational';

CREATE TABLE alert_rules (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    property_id BIGINT UNSIGNED NOT NULL,
    created_by BIGINT UNSIGNED NULL,
    event_type VARCHAR(80) NOT NULL,
    severity ENUM('informational', 'low', 'medium', 'high', 'critical') NOT NULL DEFAULT 'medium',
    enabled TINYINT(1) NOT NULL DEFAULT 1,
    whatsapp_enabled TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_alert_rules_property_type (property_id, event_type),
    KEY idx_alert_rules_enabled (enabled, event_type),
    CONSTRAINT fk_alert_rules_property FOREIGN KEY (property_id)
        REFERENCES properties (id) ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_alert_rules_created_by FOREIGN KEY (created_by)
        REFERENCES users (id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE alerts
    ADD COLUMN rule_id BIGINT UNSIGNED NULL AFTER event_id,
    ADD UNIQUE KEY uq_alerts_event_rule (event_id, rule_id),
    ADD CONSTRAINT fk_alerts_rule FOREIGN KEY (rule_id)
        REFERENCES alert_rules (id) ON UPDATE CASCADE ON DELETE SET NULL;

ALTER TABLE user_settings
    ADD COLUMN whatsapp_notifications_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER email_notifications_enabled,
    ADD COLUMN whatsapp_minimum_severity
        ENUM('informational', 'low', 'medium', 'high', 'critical')
        NOT NULL DEFAULT 'high' AFTER whatsapp_notifications_enabled;

ALTER TABLE notification_logs
    MODIFY channel ENUM('in_app', 'whatsapp', 'email', 'sms', 'push', 'webhook') NOT NULL,
    ADD UNIQUE KEY uq_notification_log_alert_user_channel (alert_id, recipient_user_id, channel);

ALTER TABLE alerts
    MODIFY delivery_status ENUM('pending', 'sending', 'sent', 'delivered', 'failed', 'suppressed')
        NOT NULL DEFAULT 'pending';

ALTER TABLE event_images
    DROP INDEX uq_event_images_hash,
    ADD KEY idx_event_images_hash (file_hash);

CREATE TABLE audit_logs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NULL,
    property_id BIGINT UNSIGNED NULL,
    action VARCHAR(100) NOT NULL,
    entity_type VARCHAR(80) NOT NULL,
    entity_id BIGINT UNSIGNED NULL,
    details JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_audit_logs_property_created (property_id, created_at),
    KEY idx_audit_logs_user_created (user_id, created_at),
    CONSTRAINT fk_audit_logs_user FOREIGN KEY (user_id)
        REFERENCES users (id) ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_audit_logs_property FOREIGN KEY (property_id)
        REFERENCES properties (id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
