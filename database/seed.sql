INSERT INTO users (name, email, password_hash, role, status, email_verified_at)
VALUES
    ('Alex Rivera', 'alex@sentrix.demo', '$2y$10$p9x8JxJj..kpzFXNaU9GnuUHU4mqXyJ7FDpvjyHeRjNBEAkb.CmL6', 'owner', 'active', CURRENT_TIMESTAMP),
    ('Jordan Lee', 'jordan@sentrix.demo', '$2y$10$uB4WzR5oYcQp2u0N9N5TxeG9p7rS9bQz4SgJZr1P0fRzM8xYgN4gq', 'operator', 'active', CURRENT_TIMESTAMP),
    ('Sam Okafor', 'sam@sentrix.demo', '$2y$10$uB4WzR5oYcQp2u0N9N5TxeG9p7rS9bQz4SgJZr1P0fRzM8xYgN4gq', 'viewer', 'invited', NULL)
ON DUPLICATE KEY UPDATE name = VALUES(name), role = VALUES(role), status = VALUES(status);

INSERT INTO properties (owner_user_id, name, property_type, address, timezone, status, data_source)
SELECT id, 'DEMO · Harbor Residence', 'residential', 'Harbor District', 'UTC', 'active', 'simulation'
FROM users WHERE email = 'alex@sentrix.demo'
ON DUPLICATE KEY UPDATE name = VALUES(name), status = VALUES(status), data_source = 'simulation';

INSERT INTO properties (owner_user_id, name, property_type, address, timezone, status, data_source)
SELECT id, 'DEMO · Central Office', 'commercial', 'Central District', 'UTC', 'active', 'simulation'
FROM users WHERE email = 'alex@sentrix.demo'
ON DUPLICATE KEY UPDATE name = VALUES(name), status = VALUES(status), data_source = 'simulation';

INSERT INTO properties (owner_user_id, name, property_type, address, timezone, status, data_source)
SELECT id, 'DEMO · West Warehouse', 'commercial', 'West Industrial Zone', 'UTC', 'active', 'simulation'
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

UPDATE events
SET external_reference = 'DEMO-EVT-HR-PERIMETER-001',
    source = 'demonstration',
    title = 'DEMO · North perimeter motion observed',
    description = 'DEMO: Motion detected near the north perimeter gate. This simulated record must not be treated as a real incident.'
WHERE external_reference = 'DEMO-EVENT-PERIMETER-001';

UPDATE alerts a
INNER JOIN events e ON e.id = a.event_id
SET a.title = 'DEMO · North perimeter motion',
a.message = 'DEMO: Motion detected near the north perimeter gate. This simulated record must not be treated as a real incident.',
    a.severity = 'high'
WHERE e.external_reference = 'DEMO-EVT-HR-PERIMETER-001';

INSERT INTO devices (
    property_id, registered_by, name, external_device_key, device_type,
    data_source, model, firmware_version, connection_status, last_seen_at
)
SELECT p.id, u.id, 'DEMO · North Gate', 'DEMO-CAM-NORTH-01', 'camera', 'simulation',
       'Sentrix Vision S1', '2.8.1', 'online', CURRENT_TIMESTAMP
FROM properties p
JOIN users u ON u.email = 'alex@sentrix.demo'
WHERE p.name = 'DEMO · Harbor Residence'
ON DUPLICATE KEY UPDATE
    name = VALUES(name),
    data_source = 'simulation',
    connection_status = VALUES(connection_status);

INSERT INTO devices (
    property_id, registered_by, name, external_device_key, device_type,
    data_source, model, firmware_version, connection_status, last_seen_at
)
SELECT p.id, u.id, 'DEMO · Warehouse 04', 'DEMO-CAM-WH-04', 'camera', 'simulation',
       'Sentrix Vision S1', '2.7.4', 'offline', DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 28 MINUTE)
FROM properties p
JOIN users u ON u.email = 'alex@sentrix.demo'
WHERE p.name = 'DEMO · West Warehouse'
ON DUPLICATE KEY UPDATE
    name = VALUES(name),
    data_source = 'simulation',
    connection_status = VALUES(connection_status);

INSERT INTO devices (
    property_id, registered_by, name, external_device_key, device_type,
    data_source, model, firmware_version, connection_status, last_seen_at
)
SELECT p.id, u.id, 'DEMO · East Lobby', 'DEMO-CAM-EAST-02', 'camera', 'simulation',
       'Sentrix Vision S1', '2.8.1', 'online', CURRENT_TIMESTAMP
FROM properties p
JOIN users u ON u.email = 'alex@sentrix.demo'
WHERE p.name = 'DEMO · Central Office'
ON DUPLICATE KEY UPDATE name = VALUES(name), data_source = 'simulation',
    connection_status = VALUES(connection_status), last_seen_at = VALUES(last_seen_at);

INSERT INTO devices (
    property_id, registered_by, name, external_device_key, device_type,
    data_source, model, firmware_version, connection_status, last_seen_at
)
SELECT p.id, u.id, 'DEMO · Loading Bay', 'DEMO-CAM-WH-LOADING-01', 'camera', 'simulation',
       'Sentrix Vision S1', '2.8.0', 'online', CURRENT_TIMESTAMP
FROM properties p
JOIN users u ON u.email = 'alex@sentrix.demo'
WHERE p.name = 'DEMO · West Warehouse'
ON DUPLICATE KEY UPDATE name = VALUES(name), data_source = 'simulation',
    connection_status = VALUES(connection_status), last_seen_at = VALUES(last_seen_at);

INSERT INTO alert_rules (property_id, created_by, event_type, severity, enabled, whatsapp_enabled)
SELECT p.id, u.id, rule_data.event_type, rule_data.severity, 1, 0
FROM properties p
JOIN users u ON u.email = 'alex@sentrix.demo'
CROSS JOIN (
    SELECT 'person_presence' AS event_type, 'high' AS severity
    UNION ALL SELECT 'vehicle_presence', 'medium'
    UNION ALL SELECT 'object_observed', 'low'
) AS rule_data
WHERE p.owner_user_id = u.id AND p.name = 'DEMO · Harbor Residence'
ON DUPLICATE KEY UPDATE severity = VALUES(severity), enabled = 1, whatsapp_enabled = 0;

INSERT INTO events (
    property_id, device_id, created_by, event_type, severity, source,
    external_reference, title, description, occurred_at, resolution_status
)
SELECT p.id, d.id, u.id, 'perimeter_motion', 'high', 'demonstration',
       'DEMO-EVT-HR-PERIMETER-001',
       'DEMO · North perimeter motion observed',
       'DEMO: Motion detected near the north perimeter gate. This simulated record must not be treated as a real incident.',
       DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 2 MINUTE),
       'unreviewed'
FROM properties p
JOIN devices d ON d.external_device_key = 'DEMO-CAM-NORTH-01'
JOIN users u ON u.email = 'alex@sentrix.demo'
WHERE p.name = 'DEMO · Harbor Residence'
ON DUPLICATE KEY UPDATE
    title = VALUES(title),
    description = VALUES(description),
    source = VALUES(source),
    severity = VALUES(severity),
    occurred_at = VALUES(occurred_at);

INSERT INTO events (
    property_id, device_id, created_by, event_type, severity, source,
    external_reference, title, description, occurred_at, resolution_status
)
SELECT p.id, d.id, u.id, 'vehicle_presence', 'medium', 'demonstration',
       'DEMO-EVT-WH-LOADING-001',
       'DEMO · Vehicle activity near loading bay',
       'DEMO: A vehicle was observed near the loading bay. This simulated record must not be treated as a real incident.',
       DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 42 MINUTE),
       'unreviewed'
FROM properties p
JOIN devices d ON d.external_device_key = 'DEMO-CAM-WH-LOADING-01'
JOIN users u ON u.email = 'alex@sentrix.demo'
WHERE p.name = 'DEMO · West Warehouse'
ON DUPLICATE KEY UPDATE title = VALUES(title), description = VALUES(description),
    source = VALUES(source), severity = VALUES(severity), occurred_at = VALUES(occurred_at);

INSERT INTO events (
    property_id, device_id, created_by, event_type, severity, source,
    external_reference, title, description, occurred_at, resolution_status
)
SELECT p.id, d.id, u.id, 'object_observed', 'low', 'demonstration',
       'DEMO-EVT-CO-LOBBY-001',
       'DEMO · Item observed near east lobby',
       'DEMO: An unattended item is visible near the east lobby seating area. This simulated record must not be treated as a real incident.',
       DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 3 HOUR),
       'reviewing'
FROM properties p
JOIN devices d ON d.external_device_key = 'DEMO-CAM-EAST-02'
JOIN users u ON u.email = 'alex@sentrix.demo'
WHERE p.name = 'DEMO · Central Office'
ON DUPLICATE KEY UPDATE title = VALUES(title), description = VALUES(description),
    source = VALUES(source), severity = VALUES(severity), occurred_at = VALUES(occurred_at),
    resolution_status = VALUES(resolution_status);

INSERT INTO alerts (
    event_id, property_id, assigned_to, severity, title, message,
    delivery_status, review_status
)
SELECT e.id, e.property_id, u.id, 'high', 'DEMO · North perimeter motion',
       'DEMO: Motion detected near the north perimeter gate. This simulated record must not be treated as a real incident.',
       'delivered', 'unreviewed'
FROM events e
JOIN users u ON u.email = 'jordan@sentrix.demo'
WHERE e.external_reference = 'DEMO-EVT-HR-PERIMETER-001'
  AND NOT EXISTS (
      SELECT 1 FROM alerts existing_alert
      WHERE existing_alert.event_id = e.id AND existing_alert.title = 'DEMO · North perimeter motion'
  );
