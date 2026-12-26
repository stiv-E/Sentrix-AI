ALTER TABLE notification_logs
    ADD COLUMN event_id BIGINT UNSIGNED NULL AFTER alert_id;

UPDATE notification_logs nl
INNER JOIN alerts a ON a.id = nl.alert_id
SET nl.event_id = a.event_id
WHERE nl.event_id IS NULL;

ALTER TABLE notification_logs
    ADD KEY idx_notification_logs_event_status (event_id, status),
    ADD UNIQUE KEY uq_notification_log_event_user_channel (event_id, recipient_user_id, channel),
    ADD CONSTRAINT fk_notification_logs_event FOREIGN KEY (event_id)
        REFERENCES events (id) ON UPDATE CASCADE ON DELETE SET NULL;

CREATE TABLE property_notification_recipients (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    property_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    channel ENUM('whatsapp') NOT NULL DEFAULT 'whatsapp',
    enabled TINYINT(1) NOT NULL DEFAULT 0,
    minimum_severity ENUM('informational', 'low', 'medium', 'high', 'critical') NOT NULL DEFAULT 'high',
    event_types JSON NULL,
    created_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_property_notification_recipient (property_id, user_id, channel),
    KEY idx_property_notification_enabled (property_id, channel, enabled),
    CONSTRAINT fk_property_notification_property FOREIGN KEY (property_id)
        REFERENCES properties (id) ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_property_notification_user FOREIGN KEY (user_id)
        REFERENCES users (id) ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_property_notification_created_by FOREIGN KEY (created_by)
        REFERENCES users (id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
