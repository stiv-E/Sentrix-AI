INSERT INTO users (name, email, password_hash, role, status, email_verified_at)
VALUES
    ('Alex Rivera', 'alex@sentrix.demo', '$2y$10$p9x8JxJj..kpzFXNaU9GnuUHU4mqXyJ7FDpvjyHeRjNBEAkb.CmL6', 'owner', 'active', CURRENT_TIMESTAMP),
    ('Jordan Lee', 'jordan@sentrix.demo', '$2y$10$uB4WzR5oYcQp2u0N9N5TxeG9p7rS9bQz4SgJZr1P0fRzM8xYgN4gq', 'operator', 'active', CURRENT_TIMESTAMP),
    ('Sam Okafor', 'sam@sentrix.demo', '$2y$10$uB4WzR5oYcQp2u0N9N5TxeG9p7rS9bQz4SgJZr1P0fRzM8xYgN4gq', 'viewer', 'invited', NULL)
ON DUPLICATE KEY UPDATE name = VALUES(name), role = VALUES(role), status = VALUES(status);

INSERT INTO properties (owner_user_id, name, property_type, address, timezone, status, data_source)
SELECT id, 'Harbor Residence', 'residential', 'Harbor District', 'UTC', 'active', 'simulation'
FROM users WHERE email = 'alex@sentrix.demo'
ON DUPLICATE KEY UPDATE name = VALUES(name), status = VALUES(status), data_source = 'simulation';

INSERT INTO properties (owner_user_id, name, property_type, address, timezone, status, data_source)
SELECT id, 'Central Office', 'commercial', 'Central District', 'UTC', 'active', 'simulation'
FROM users WHERE email = 'alex@sentrix.demo'
ON DUPLICATE KEY UPDATE name = VALUES(name), status = VALUES(status), data_source = 'simulation';

INSERT INTO properties (owner_user_id, name, property_type, address, timezone, status, data_source)
SELECT id, 'West Warehouse', 'commercial', 'West Industrial Zone', 'UTC', 'active', 'simulation'
FROM users WHERE email = 'alex@sentrix.demo'
ON DUPLICATE KEY UPDATE name = VALUES(name), status = VALUES(status), data_source = 'simulation';

INSERT INTO property_members (property_id, user_id, permission_level, accepted_at, invited_by)
SELECT p.id, u.id, 'manager', CURRENT_TIMESTAMP, owner.id
FROM properties p
JOIN users u ON u.email = 'jordan@sentrix.demo'
JOIN users owner ON owner.email = 'alex@sentrix.demo'
WHERE p.owner_user_id = owner.id
ON DUPLICATE KEY UPDATE permission_level = VALUES(permission_level), accepted_at = VALUES(accepted_at);

INSERT INTO user_settings (
    user_id, timezone, theme, email_notifications_enabled,
    push_notifications_enabled, critical_alert_sound_enabled,
    privacy_safe_thumbnails_enabled
)
SELECT id, 'UTC', 'dark', 1, 1, 1, 1
FROM users
ON DUPLICATE KEY UPDATE timezone = VALUES(timezone), theme = VALUES(theme);

INSERT INTO devices (
    property_id, registered_by, name, external_device_key, device_type,
    data_source, model, firmware_version, connection_status, last_seen_at
)
SELECT p.id, u.id, 'North Gate', 'DEMO-CAM-NORTH-01', 'camera', 'simulation',
       'Sentrix Vision S1', '2.8.1', 'online', CURRENT_TIMESTAMP
FROM properties p
JOIN users u ON u.email = 'alex@sentrix.demo'
WHERE p.name = 'Harbor Residence'
ON DUPLICATE KEY UPDATE
    name = VALUES(name),
    data_source = 'simulation',
    connection_status = VALUES(connection_status);

INSERT INTO devices (
    property_id, registered_by, name, external_device_key, device_type,
    data_source, model, firmware_version, connection_status, last_seen_at
)
SELECT p.id, u.id, 'Warehouse 04', 'DEMO-CAM-WH-04', 'camera', 'simulation',
       'Sentrix Vision S1', '2.7.4', 'offline', DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 28 MINUTE)
FROM properties p
JOIN users u ON u.email = 'alex@sentrix.demo'
WHERE p.name = 'West Warehouse'
ON DUPLICATE KEY UPDATE
    name = VALUES(name),
    data_source = 'simulation',
    connection_status = VALUES(connection_status);

INSERT INTO events (
    property_id, device_id, created_by, event_type, severity, source,
    external_reference, title, description, occurred_at, resolution_status
)
SELECT p.id, d.id, u.id, 'perimeter_motion', 'critical', 'demonstration',
       'DEMO-EVENT-PERIMETER-001',
       'Perimeter motion detected',
       'Demonstration record: illustrative perimeter activity.',
       DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 2 MINUTE),
       'unreviewed'
FROM properties p
JOIN devices d ON d.external_device_key = 'DEMO-CAM-NORTH-01'
JOIN users u ON u.email = 'alex@sentrix.demo'
WHERE p.name = 'Harbor Residence'
ON DUPLICATE KEY UPDATE
    title = VALUES(title),
    description = VALUES(description),
    severity = VALUES(severity);

INSERT INTO alerts (
    event_id, property_id, assigned_to, severity, title, message,
    delivery_status, review_status
)
SELECT e.id, e.property_id, u.id, 'critical', 'Perimeter motion',
       'Demonstration alert awaiting operator review.',
       'delivered', 'unreviewed'
FROM events e
JOIN users u ON u.email = 'jordan@sentrix.demo'
WHERE e.external_reference = 'DEMO-EVENT-PERIMETER-001'
ON DUPLICATE KEY UPDATE
    title = VALUES(title),
    review_status = VALUES(review_status);
