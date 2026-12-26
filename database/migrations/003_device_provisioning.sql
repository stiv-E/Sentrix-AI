ALTER TABLE devices
    ADD COLUMN camera_location VARCHAR(160) NULL AFTER api_token_hash,
    ADD COLUMN description TEXT NULL AFTER camera_location,
    ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1 AFTER description;

ALTER TABLE events
    ADD COLUMN sensor_readings JSON NULL AFTER description;

CREATE TABLE device_communications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    device_id BIGINT UNSIGNED NOT NULL,
    request_type ENUM('heartbeat', 'event', 'image') NOT NULL,
    request_nonce CHAR(32) NOT NULL,
    request_timestamp DATETIME NOT NULL,
    received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    is_simulated TINYINT(1) NOT NULL DEFAULT 0,
    http_status SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    outcome ENUM('received', 'accepted', 'duplicate', 'authentication_failed', 'rejected', 'rate_limited', 'failed')
        NOT NULL DEFAULT 'received',
    detail VARCHAR(255) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_device_communications_nonce (device_id, request_nonce),
    KEY idx_device_communications_device_received (device_id, received_at),
    KEY idx_device_communications_outcome_received (device_id, outcome, received_at),
    CONSTRAINT fk_device_communications_device FOREIGN KEY (device_id)
        REFERENCES devices (id) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE device_heartbeats (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    device_id BIGINT UNSIGNED NOT NULL,
    communication_id BIGINT UNSIGNED NOT NULL,
    firmware_version VARCHAR(80) NULL,
    reported_at DATETIME NULL,
    sensor_readings JSON NULL,
    received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_device_heartbeats_communication (communication_id),
    KEY idx_device_heartbeats_device_received (device_id, received_at),
    CONSTRAINT fk_device_heartbeats_device FOREIGN KEY (device_id)
        REFERENCES devices (id) ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_device_heartbeats_communication FOREIGN KEY (communication_id)
        REFERENCES device_communications (id) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
