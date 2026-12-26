SET FOREIGN_KEY_CHECKS = 1;

CREATE TABLE IF NOT EXISTS users (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(120) NOT NULL,
    email VARCHAR(190) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('owner', 'system_admin', 'admin', 'operator', 'viewer') NOT NULL DEFAULT 'viewer',
    status ENUM('active', 'invited', 'suspended') NOT NULL DEFAULT 'active',
    phone_number VARCHAR(20) NULL,
    whatsapp_opt_in TINYINT(1) NOT NULL DEFAULT 0,
    telegram_chat_id VARCHAR(64) NULL,
    telegram_opt_in TINYINT(1) NOT NULL DEFAULT 0,
    email_verified_at DATETIME NULL,
    last_login_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_email (email),
    KEY idx_users_role_status (role, status),
    KEY idx_users_deleted_at (deleted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS properties (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    owner_user_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(160) NOT NULL,
    property_type ENUM('residential', 'commercial', 'institutional', 'other') NOT NULL DEFAULT 'commercial',
    address VARCHAR(255) NULL,
    timezone VARCHAR(64) NOT NULL DEFAULT 'UTC',
    status ENUM('active', 'maintenance', 'inactive') NOT NULL DEFAULT 'active',
    data_source ENUM('live', 'simulation') NOT NULL DEFAULT 'live',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_properties_owner (owner_user_id),
    UNIQUE KEY uq_properties_owner_name (owner_user_id, name),
    KEY idx_properties_status (status),
    KEY idx_properties_deleted_at (deleted_at),
    CONSTRAINT fk_properties_owner FOREIGN KEY (owner_user_id)
        REFERENCES users (id) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS property_members (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    property_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    permission_level ENUM('owner', 'manager', 'operator', 'viewer') NOT NULL DEFAULT 'viewer',
    permissions JSON NULL,
    invited_by BIGINT UNSIGNED NULL,
    accepted_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_property_members_property_user (property_id, user_id),
    KEY idx_property_members_user (user_id),
    KEY idx_property_members_permission (permission_level),
    CONSTRAINT fk_property_members_property FOREIGN KEY (property_id)
        REFERENCES properties (id) ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_property_members_user FOREIGN KEY (user_id)
        REFERENCES users (id) ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_property_members_invited_by FOREIGN KEY (invited_by)
        REFERENCES users (id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS devices (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    property_id BIGINT UNSIGNED NOT NULL,
    registered_by BIGINT UNSIGNED NULL,
    name VARCHAR(160) NOT NULL,
    external_device_key VARCHAR(190) NULL,
    api_token_hash CHAR(64) NULL,
    camera_location VARCHAR(160) NULL,
    description TEXT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    data_source ENUM('live', 'simulation') NOT NULL DEFAULT 'live',
    device_type ENUM('camera', 'sensor', 'gateway', 'other') NOT NULL DEFAULT 'camera',
    model VARCHAR(120) NULL,
    firmware_version VARCHAR(80) NULL,
    connection_status ENUM('online', 'offline', 'degraded', 'unknown') NOT NULL DEFAULT 'unknown',
    stream_url VARCHAR(1024) NULL,
    last_seen_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_devices_external_key (external_device_key),
    KEY idx_devices_property_status (property_id, connection_status),
    KEY idx_devices_registered_by (registered_by),
    KEY idx_devices_deleted_at (deleted_at),
    CONSTRAINT fk_devices_property FOREIGN KEY (property_id)
        REFERENCES properties (id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_devices_registered_by FOREIGN KEY (registered_by)
        REFERENCES users (id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS device_communications (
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

CREATE TABLE IF NOT EXISTS device_heartbeats (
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

CREATE TABLE IF NOT EXISTS events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    property_id BIGINT UNSIGNED NOT NULL,
    device_id BIGINT UNSIGNED NULL,
    face_profile_id BIGINT UNSIGNED NULL,
    created_by BIGINT UNSIGNED NULL,
    reviewed_by BIGINT UNSIGNED NULL,
    event_type VARCHAR(80) NOT NULL,
    severity ENUM('informational', 'low', 'medium', 'high', 'critical') NOT NULL DEFAULT 'informational',
    source ENUM('physical_device', 'uploaded_image', 'demonstration', 'manual', 'api') NOT NULL,
    external_reference VARCHAR(190) NULL,
    title VARCHAR(190) NOT NULL,
    description TEXT NULL,
    sensor_readings JSON NULL,
    ai_generated_summary TEXT NULL,
    occurred_at DATETIME NOT NULL,
    reviewed_at DATETIME NULL,
    resolution_status ENUM('unreviewed', 'reviewing', 'resolved', 'dismissed') NOT NULL DEFAULT 'unreviewed',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_events_external_reference (external_reference),
    KEY idx_events_property_occurred (property_id, occurred_at),
    KEY idx_events_device_occurred (device_id, occurred_at),
    KEY idx_events_face_profile (face_profile_id),
    KEY idx_events_severity_status (severity, resolution_status),
    KEY idx_events_source_occurred (source, occurred_at),
    KEY idx_events_reviewed_by (reviewed_by),
    CONSTRAINT fk_events_property FOREIGN KEY (property_id)
        REFERENCES properties (id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_events_device FOREIGN KEY (device_id)
        REFERENCES devices (id) ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_events_created_by FOREIGN KEY (created_by)
        REFERENCES users (id) ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_events_reviewed_by FOREIGN KEY (reviewed_by)
        REFERENCES users (id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS event_images (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    event_id BIGINT UNSIGNED NULL,
    device_id BIGINT UNSIGNED NULL,
    uploaded_by BIGINT UNSIGNED NULL,
    original_filename VARCHAR(255) NULL,
    storage_path VARCHAR(1024) NOT NULL,
    public_url VARCHAR(1024) NULL,
    mime_type VARCHAR(100) NOT NULL,
    file_size BIGINT UNSIGNED NOT NULL,
    file_hash CHAR(64) NULL,
    width INT UNSIGNED NULL,
    height INT UNSIGNED NULL,
    captured_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_event_images_hash (file_hash),
    KEY idx_event_images_event (event_id),
    KEY idx_event_images_device (device_id),
    KEY idx_event_images_uploaded_by (uploaded_by),
    CONSTRAINT fk_event_images_event FOREIGN KEY (event_id)
        REFERENCES events (id) ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_event_images_device FOREIGN KEY (device_id)
        REFERENCES devices (id) ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_event_images_uploaded_by FOREIGN KEY (uploaded_by)
        REFERENCES users (id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS image_analyses (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    event_id BIGINT UNSIGNED NULL,
    event_image_id BIGINT UNSIGNED NULL,
    device_id BIGINT UNSIGNED NULL,
    property_id BIGINT UNSIGNED NULL,
    requested_by BIGINT UNSIGNED NULL,
    gemini_model VARCHAR(120) NOT NULL,
    status ENUM('queued', 'processing', 'completed', 'failed', 'cancelled') NOT NULL DEFAULT 'queued',
    detection_category VARCHAR(80) NOT NULL DEFAULT 'image_analysis',
    severity_reason TEXT NULL,
    recommended_action TEXT NULL,
    request_id VARCHAR(190) NULL,
    description TEXT NULL,
    person_count INT UNSIGNED NULL,
    detected_objects JSON NULL,
    observations JSON NULL,
    confidence_values JSON NULL,
    raw_response JSON NULL,
    processing_error TEXT NULL,
    requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    started_at DATETIME NULL,
    completed_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_image_analyses_request_id (request_id),
    KEY idx_image_analyses_event_status (event_id, status),
    KEY idx_image_analyses_image_status (event_image_id, status),
    KEY idx_image_analyses_property_completed (property_id, completed_at),
    KEY idx_image_analyses_requested_by (requested_by),
    CONSTRAINT fk_image_analyses_event FOREIGN KEY (event_id)
        REFERENCES events (id) ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_image_analyses_image FOREIGN KEY (event_image_id)
        REFERENCES event_images (id) ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_image_analyses_device FOREIGN KEY (device_id)
        REFERENCES devices (id) ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_image_analyses_property FOREIGN KEY (property_id)
        REFERENCES properties (id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_image_analyses_requested_by FOREIGN KEY (requested_by)
        REFERENCES users (id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS alert_rules (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    property_id BIGINT UNSIGNED NOT NULL,
    created_by BIGINT UNSIGNED NULL,
    event_type VARCHAR(80) NOT NULL,
    severity ENUM('informational', 'low', 'medium', 'high', 'critical') NOT NULL DEFAULT 'medium',
    enabled TINYINT(1) NOT NULL DEFAULT 1,
    whatsapp_enabled TINYINT(1) NOT NULL DEFAULT 0,
    telegram_enabled TINYINT(1) NOT NULL DEFAULT 0,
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

CREATE TABLE IF NOT EXISTS alerts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    event_id BIGINT UNSIGNED NULL,
    rule_id BIGINT UNSIGNED NULL,
    property_id BIGINT UNSIGNED NOT NULL,
    assigned_to BIGINT UNSIGNED NULL,
    reviewed_by BIGINT UNSIGNED NULL,
    severity ENUM('informational', 'low', 'medium', 'high', 'critical') NOT NULL DEFAULT 'informational',
    title VARCHAR(190) NOT NULL,
    message TEXT NULL,
    delivery_status ENUM('pending', 'sending', 'sent', 'delivered', 'failed', 'suppressed') NOT NULL DEFAULT 'pending',
    review_status ENUM('unreviewed', 'acknowledged', 'resolved', 'dismissed') NOT NULL DEFAULT 'unreviewed',
    acknowledged_at DATETIME NULL,
    resolved_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_alerts_event_rule (event_id, rule_id),
    KEY idx_alerts_property_review (property_id, review_status),
    KEY idx_alerts_event (event_id),
    KEY idx_alerts_assigned_review (assigned_to, review_status),
    KEY idx_alerts_severity_status (severity, delivery_status),
    CONSTRAINT fk_alerts_event FOREIGN KEY (event_id)
        REFERENCES events (id) ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_alerts_rule FOREIGN KEY (rule_id)
        REFERENCES alert_rules (id) ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_alerts_property FOREIGN KEY (property_id)
        REFERENCES properties (id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_alerts_assigned FOREIGN KEY (assigned_to)
        REFERENCES users (id) ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_alerts_reviewed_by FOREIGN KEY (reviewed_by)
        REFERENCES users (id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS notification_logs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    alert_id BIGINT UNSIGNED NULL,
    event_id BIGINT UNSIGNED NULL,
    recipient_user_id BIGINT UNSIGNED NULL,
    channel ENUM('in_app', 'whatsapp', 'telegram', 'email', 'sms', 'push', 'webhook') NOT NULL,
    recipient_address VARCHAR(255) NULL,
    provider VARCHAR(80) NULL,
    provider_message_id VARCHAR(190) NULL,
    status ENUM('queued', 'sent', 'delivered', 'failed', 'bounced', 'suppressed') NOT NULL DEFAULT 'queued',
    attempt_count INT UNSIGNED NOT NULL DEFAULT 0,
    error_message TEXT NULL,
    payload_snapshot JSON NULL,
    queued_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    sent_at DATETIME NULL,
    delivered_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_notification_logs_alert_status (alert_id, status),
    KEY idx_notification_logs_event_status (event_id, status),
    KEY idx_notification_logs_recipient_status (recipient_user_id, status),
    KEY idx_notification_logs_channel_status (channel, status),
    KEY idx_notification_logs_provider_message (provider, provider_message_id),
    UNIQUE KEY uq_notification_log_alert_user_channel (alert_id, recipient_user_id, channel),
    UNIQUE KEY uq_notification_log_event_user_channel (event_id, recipient_user_id, channel),
    CONSTRAINT fk_notification_logs_alert FOREIGN KEY (alert_id)
        REFERENCES alerts (id) ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_notification_logs_event FOREIGN KEY (event_id)
        REFERENCES events (id) ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_notification_logs_recipient FOREIGN KEY (recipient_user_id)
        REFERENCES users (id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS audit_logs (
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

CREATE TABLE IF NOT EXISTS auth_login_attempts (
    throttle_key CHAR(64) NOT NULL,
    failure_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    window_started_at DATETIME NOT NULL,
    locked_until DATETIME NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (throttle_key),
    KEY idx_auth_login_attempts_updated (updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS background_jobs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    job_type VARCHAR(60) NOT NULL,
    payload JSON NOT NULL,
    dedupe_key VARCHAR(190) NOT NULL,
    status ENUM('queued', 'running', 'completed', 'failed') NOT NULL DEFAULT 'queued',
    attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    max_attempts SMALLINT UNSIGNED NOT NULL DEFAULT 5,
    available_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    locked_at DATETIME NULL,
    completed_at DATETIME NULL,
    last_error VARCHAR(1000) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_background_jobs_dedupe (dedupe_key),
    KEY idx_background_jobs_ready (status, available_at, id),
    KEY idx_background_jobs_locked (status, locked_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS device_request_nonces (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    device_id BIGINT UNSIGNED NOT NULL,
    nonce CHAR(32) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_device_request_nonce (device_id, nonce),
    KEY idx_device_request_nonces_created (created_at),
    CONSTRAINT fk_device_request_nonces_device FOREIGN KEY (device_id)
        REFERENCES devices (id) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_settings (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    timezone VARCHAR(64) NOT NULL DEFAULT 'UTC',
    theme ENUM('dark', 'light', 'system') NOT NULL DEFAULT 'dark',
    email_notifications_enabled TINYINT(1) NOT NULL DEFAULT 1,
    whatsapp_notifications_enabled TINYINT(1) NOT NULL DEFAULT 0,
    whatsapp_minimum_severity ENUM('informational', 'low', 'medium', 'high', 'critical') NOT NULL DEFAULT 'high',
    telegram_notifications_enabled TINYINT(1) NOT NULL DEFAULT 0,
    telegram_minimum_severity ENUM('informational', 'low', 'medium', 'high', 'critical') NOT NULL DEFAULT 'high',
    push_notifications_enabled TINYINT(1) NOT NULL DEFAULT 1,
    critical_alert_sound_enabled TINYINT(1) NOT NULL DEFAULT 1,
    privacy_safe_thumbnails_enabled TINYINT(1) NOT NULL DEFAULT 1,
    notification_preferences JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_user_settings_user (user_id),
    CONSTRAINT fk_user_settings_user FOREIGN KEY (user_id)
        REFERENCES users (id) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

<<<<<<< HEAD
CREATE TABLE IF NOT EXISTS face_profiles (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    property_id BIGINT UNSIGNED NOT NULL,
    display_name VARCHAR(120) NOT NULL,
    encrypted_embedding MEDIUMBLOB NOT NULL,
    embedding_nonce VARBINARY(12) NOT NULL,
    embedding_tag VARBINARY(16) NOT NULL,
    consent_at DATETIME NOT NULL,
    enrolled_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_face_profiles_property_created (property_id, created_at),
    CONSTRAINT fk_face_profiles_property FOREIGN KEY (property_id)
        REFERENCES properties (id) ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_face_profiles_enrolled_by FOREIGN KEY (enrolled_by)
        REFERENCES users (id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE events
    ADD CONSTRAINT fk_events_face_profile FOREIGN KEY (face_profile_id)
        REFERENCES face_profiles (id) ON UPDATE CASCADE ON DELETE SET NULL;
=======
CREATE TABLE IF NOT EXISTS property_notification_recipients (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    property_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    channel ENUM('whatsapp') NOT NULL DEFAULT 'whatsapp',
    enabled TINYINT(1) NOT NULL DEFAULT 0,
    minimum_severity ENUM('informational', 'low', 'medium', 'high', 'critical') NOT NULL DEFAULT 'high',
    event_types JSON NULL,
    role_label VARCHAR(80) NULL,
    shift_label VARCHAR(80) NULL,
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

CREATE TABLE IF NOT EXISTS property_monitoring_settings (
    property_id BIGINT UNSIGNED NOT NULL,
    armed TINYINT(1) NOT NULL DEFAULT 0,
    schedule_label VARCHAR(120) NULL,
    zone_overlay JSON NULL,
    updated_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (property_id),
    CONSTRAINT fk_monitoring_settings_property FOREIGN KEY (property_id)
        REFERENCES properties (id) ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_monitoring_settings_updated_by FOREIGN KEY (updated_by)
        REFERENCES users (id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
>>>>>>> 4995e56bb80db870515be02cca58c1b7839b9f46
