SET @baseline_owner_id = (
    SELECT id
    FROM users
    WHERE role = 'owner' AND status = 'active' AND deleted_at IS NULL
    ORDER BY id
    LIMIT 1
);

INSERT IGNORE INTO properties
    (owner_user_id, name, property_type, address, timezone, status, data_source)
SELECT @baseline_owner_id, sites.name, sites.property_type, sites.address,
       'Africa/Nairobi', 'active', 'live'
FROM (
    SELECT 'Nyali Residence' AS name, 'residential' AS property_type,
           'Nyali, Mombasa, Kenya' AS address
    UNION ALL SELECT 'Westlands Office', 'commercial', 'Westlands, Nairobi, Kenya'
    UNION ALL SELECT 'Changamwe Depot', 'commercial', 'Changamwe, Mombasa, Kenya'
) sites
WHERE @baseline_owner_id IS NOT NULL;

INSERT IGNORE INTO devices
    (property_id, registered_by, name, external_device_key, camera_location, description,
     device_type, data_source, model, firmware_version, connection_status, last_seen_at)
SELECT p.id, @baseline_owner_id, nodes.name, nodes.device_key, nodes.sector,
       CONCAT('Operational baseline record, ESP32-CAM with PIR sensor. State: ', nodes.node_state, '.'),
       'camera', 'simulation', 'ESP32-CAM + PIR', 'baseline-1',
       nodes.connection_status, DATE_SUB(CURRENT_TIMESTAMP, INTERVAL nodes.age_seconds SECOND)
FROM (
    SELECT 'Nyali Residence' AS property_name, 'BASELINE-NYALI-GATE-01' AS device_key,
           'Nyali Gate 01' AS name, 'Gate & Perimeter' AS sector, 'online' AS connection_status,
           12 AS age_seconds, -61 AS rssi, 'Idle' AS pir_state, 'Armed' AS node_state
    UNION ALL SELECT 'Nyali Residence', 'BASELINE-NYALI-COURT-02', 'Nyali Courtyard 02',
           'Courtyard', 'online', 18, -58, 'Idle', 'Armed'
    UNION ALL SELECT 'Nyali Residence', 'BASELINE-NYALI-RECEPTION-03', 'Nyali Reception 03',
           'Reception', 'degraded', 44, -82, 'Idle', 'Armed'
    UNION ALL SELECT 'Westlands Office', 'BASELINE-WESTLANDS-RECEPTION-04', 'Westlands Reception 04',
           'Reception', 'online', 9, -55, 'Idle', 'Armed'
    UNION ALL SELECT 'Westlands Office', 'BASELINE-WESTLANDS-GATE-05', 'Westlands Gate 05',
           'Gate & Perimeter', 'online', 14, -63, 'Motion Triggered', 'Armed'
    UNION ALL SELECT 'Westlands Office', 'BASELINE-WESTLANDS-LOADING-06', 'Westlands Loading 06',
           'Loading Bay', 'online', 21, -67, 'Idle', 'Armed'
    UNION ALL SELECT 'Changamwe Depot', 'BASELINE-CHANGAMWE-LOADING-07', 'Changamwe Loading 07',
           'Loading Bay', 'offline', 10800, -91, 'Unknown', 'Maintenance'
    UNION ALL SELECT 'Changamwe Depot', 'BASELINE-CHANGAMWE-GATE-08', 'Changamwe Gate 08',
           'Gate & Perimeter', 'online', 16, -60, 'Idle', 'Armed'
) nodes
INNER JOIN properties p
    ON p.owner_user_id = @baseline_owner_id
    AND p.name = nodes.property_name
    AND p.deleted_at IS NULL
    AND p.data_source = 'live'
WHERE @baseline_owner_id IS NOT NULL;

INSERT IGNORE INTO device_communications
    (device_id, request_type, request_nonce, request_timestamp, received_at,
     is_simulated, http_status, outcome, detail)
SELECT d.id, 'heartbeat', MD5(d.external_device_key), d.last_seen_at, d.last_seen_at,
       1, 200, 'accepted', 'Seeded operational baseline heartbeat.'
FROM devices d
WHERE d.external_device_key LIKE 'BASELINE-%'
    AND d.data_source = 'simulation'
    AND d.deleted_at IS NULL;

INSERT IGNORE INTO device_heartbeats
    (device_id, communication_id, firmware_version, reported_at, sensor_readings, received_at)
SELECT d.id, dc.id, d.firmware_version, d.last_seen_at,
       JSON_OBJECT(
           'armed_state', nodes.node_state,
           'pir_state', nodes.pir_state,
           'wifi_rssi_dbm', nodes.rssi,
           'sensor', 'PIR'
       ),
       d.last_seen_at
FROM (
    SELECT 'BASELINE-NYALI-GATE-01' AS device_key, -61 AS rssi, 'Idle' AS pir_state, 'Armed' AS node_state
    UNION ALL SELECT 'BASELINE-NYALI-COURT-02', -58, 'Idle', 'Armed'
    UNION ALL SELECT 'BASELINE-NYALI-RECEPTION-03', -82, 'Idle', 'Armed'
    UNION ALL SELECT 'BASELINE-WESTLANDS-RECEPTION-04', -55, 'Idle', 'Armed'
    UNION ALL SELECT 'BASELINE-WESTLANDS-GATE-05', -63, 'Motion Triggered', 'Armed'
    UNION ALL SELECT 'BASELINE-WESTLANDS-LOADING-06', -67, 'Idle', 'Armed'
    UNION ALL SELECT 'BASELINE-CHANGAMWE-LOADING-07', -91, 'Unknown', 'Maintenance'
    UNION ALL SELECT 'BASELINE-CHANGAMWE-GATE-08', -60, 'Idle', 'Armed'
) nodes
INNER JOIN devices d ON d.external_device_key = nodes.device_key
INNER JOIN device_communications dc
    ON dc.device_id = d.id AND dc.request_nonce = MD5(d.external_device_key)
WHERE d.data_source = 'simulation';

INSERT IGNORE INTO events
    (property_id, device_id, created_by, event_type, severity, source, external_reference,
     title, description, sensor_readings, occurred_at, resolution_status)
SELECT p.id, d.id, @baseline_owner_id, samples.event_type, samples.severity, 'demonstration',
       samples.event_ref, CONCAT('Baseline · ', samples.title),
       'Seeded operational baseline record, not a live camera observation.',
       JSON_OBJECT('source', 'seeded_baseline', 'pir_state', samples.pir_state),
       DATE_SUB(CURRENT_TIMESTAMP, INTERVAL samples.age_minutes MINUTE), samples.resolution_status
FROM (
    SELECT 'BASELINE-EVT-001' AS event_ref, 'BASELINE-NYALI-GATE-01' AS device_key,
           'motion_detected' AS event_type, 'high' AS severity, 'PIR motion at perimeter' AS title,
           'Motion Triggered' AS pir_state, 4 AS age_minutes, 'unreviewed' AS resolution_status
    UNION ALL SELECT 'BASELINE-EVT-002', 'BASELINE-WESTLANDS-GATE-05',
           'motion_detected', 'medium', 'PIR motion at entry', 'Motion Triggered', 17, 'reviewing'
    UNION ALL SELECT 'BASELINE-EVT-003', 'BASELINE-WESTLANDS-LOADING-06',
           'motion_detected', 'medium', 'PIR motion at loading bay', 'Motion Triggered', 39, 'resolved'
    UNION ALL SELECT 'BASELINE-EVT-004', 'BASELINE-NYALI-COURT-02',
           'motion_detected', 'low', 'PIR motion in courtyard', 'Motion Triggered', 72, 'resolved'
    UNION ALL SELECT 'BASELINE-EVT-005', 'BASELINE-WESTLANDS-RECEPTION-04',
           'motion_detected', 'low', 'PIR motion at reception', 'Motion Triggered', 118, 'resolved'
    UNION ALL SELECT 'BASELINE-EVT-006', 'BASELINE-NYALI-GATE-01',
           'motion_detected', 'medium', 'PIR perimeter activity', 'Motion Triggered', 165, 'resolved'
    UNION ALL SELECT 'BASELINE-EVT-007', 'BASELINE-WESTLANDS-GATE-05',
           'motion_detected', 'low', 'PIR motion at entry', 'Motion Triggered', 223, 'resolved'
    UNION ALL SELECT 'BASELINE-EVT-008', 'BASELINE-CHANGAMWE-GATE-08',
           'motion_detected', 'medium', 'PIR motion at depot gate', 'Motion Triggered', 286, 'resolved'
    UNION ALL SELECT 'BASELINE-EVT-009', 'BASELINE-WESTLANDS-LOADING-06',
           'motion_detected', 'low', 'PIR motion at loading bay', 'Motion Triggered', 351, 'resolved'
    UNION ALL SELECT 'BASELINE-EVT-010', 'BASELINE-NYALI-COURT-02',
           'motion_detected', 'low', 'PIR motion in courtyard', 'Motion Triggered', 430, 'resolved'
    UNION ALL SELECT 'BASELINE-EVT-011', 'BASELINE-WESTLANDS-RECEPTION-04',
           'motion_detected', 'informational', 'PIR activity at reception', 'Motion Triggered', 518, 'resolved'
    UNION ALL SELECT 'BASELINE-EVT-012', 'BASELINE-CHANGAMWE-GATE-08',
           'motion_detected', 'low', 'PIR motion at depot gate', 'Motion Triggered', 624, 'resolved'
    UNION ALL SELECT 'BASELINE-EVT-013', 'BASELINE-NYALI-GATE-01',
           'motion_detected', 'medium', 'PIR perimeter activity', 'Motion Triggered', 792, 'resolved'
    UNION ALL SELECT 'BASELINE-EVT-014', 'BASELINE-WESTLANDS-LOADING-06',
           'motion_detected', 'low', 'PIR motion at loading bay', 'Motion Triggered', 1190, 'resolved'
    UNION ALL SELECT 'BASELINE-EVT-015', 'BASELINE-CHANGAMWE-GATE-08',
           'motion_detected', 'medium', 'PIR motion at depot gate', 'Motion Triggered', 1720, 'resolved'
    UNION ALL SELECT 'BASELINE-EVT-016', 'BASELINE-NYALI-COURT-02',
           'image_analysis', 'low', 'Vision triage sample at courtyard', 'Not applicable', 2860, 'resolved'
    UNION ALL SELECT 'BASELINE-EVT-017', 'BASELINE-WESTLANDS-RECEPTION-04',
           'sensor_event', 'low', 'PIR activity at reception', 'Motion Triggered', 4420, 'resolved'
    UNION ALL SELECT 'BASELINE-EVT-018', 'BASELINE-NYALI-GATE-01',
           'person_presence', 'medium', 'Vision triage: person visible near entry', 'Not applicable', 7210, 'resolved'
    UNION ALL SELECT 'BASELINE-EVT-019', 'BASELINE-CHANGAMWE-LOADING-07',
           'sensor_event', 'informational', 'Maintenance-state sensor check', 'Unknown', 9700, 'resolved'
    UNION ALL SELECT 'BASELINE-EVT-020', 'BASELINE-WESTLANDS-GATE-05',
           'motion_detected', 'low', 'PIR motion at entry', 'Motion Triggered', 9850, 'resolved'
) samples
INNER JOIN devices d ON d.external_device_key = samples.device_key
INNER JOIN properties p ON p.id = d.property_id
WHERE @baseline_owner_id IS NOT NULL
    AND d.data_source = 'simulation'
    AND NOT EXISTS (
        SELECT 1 FROM events existing
        WHERE existing.external_reference = samples.event_ref
    );

INSERT INTO alerts
    (event_id, property_id, assigned_to, reviewed_by, severity, title, message,
     delivery_status, review_status, acknowledged_at, resolved_at)
SELECT e.id, e.property_id, @baseline_owner_id,
       CASE WHEN e.resolution_status = 'unreviewed' THEN NULL ELSE @baseline_owner_id END,
       e.severity, e.title, e.description, 'suppressed',
       CASE e.external_reference
           WHEN 'BASELINE-EVT-001' THEN 'unreviewed'
           WHEN 'BASELINE-EVT-002' THEN 'acknowledged'
           ELSE 'resolved'
       END,
       CASE WHEN e.external_reference IN ('BASELINE-EVT-002', 'BASELINE-EVT-004',
            'BASELINE-EVT-005', 'BASELINE-EVT-006')
            THEN DATE_ADD(e.occurred_at, INTERVAL 4 MINUTE) ELSE NULL END,
       CASE WHEN e.external_reference IN ('BASELINE-EVT-003', 'BASELINE-EVT-004',
            'BASELINE-EVT-005', 'BASELINE-EVT-006')
            THEN DATE_ADD(e.occurred_at, INTERVAL 11 MINUTE) ELSE NULL END
FROM events e
WHERE e.external_reference IN (
    'BASELINE-EVT-001', 'BASELINE-EVT-002', 'BASELINE-EVT-003',
    'BASELINE-EVT-004', 'BASELINE-EVT-005', 'BASELINE-EVT-006'
)
AND NOT EXISTS (
    SELECT 1 FROM alerts existing
    WHERE existing.event_id = e.id AND existing.title = e.title
);

INSERT IGNORE INTO property_monitoring_settings
    (property_id, armed, schedule_label, zone_overlay, updated_by)
SELECT p.id, 1, '24/7 · baseline schedule',
       JSON_OBJECT('label', 'Perimeter tripwire', 'illustrative', true),
       @baseline_owner_id
FROM properties p
WHERE p.owner_user_id = @baseline_owner_id
    AND p.name IN ('Nyali Residence', 'Westlands Office', 'Changamwe Depot')
    AND p.data_source = 'live';

INSERT IGNORE INTO property_notification_recipients
    (property_id, user_id, channel, enabled, minimum_severity, event_types,
     role_label, shift_label, created_by)
SELECT eligible.property_id, eligible.user_id, 'whatsapp', 1, 'high', NULL,
       eligible.role_label, NULL, @baseline_owner_id
FROM (
    SELECT MIN(p.id) AS property_id, u.id AS user_id,
           CASE WHEN MAX(p.owner_user_id = u.id) = 1 THEN 'Owner'
                WHEN MAX(pm.permission_level = 'manager') = 1 THEN 'Site Manager'
                WHEN MAX(pm.permission_level = 'operator') = 1 THEN 'Operator'
                ELSE 'Other' END AS role_label
    FROM properties p
    INNER JOIN users u
        ON u.status = 'active' AND u.deleted_at IS NULL
            AND u.whatsapp_opt_in = 1
            AND u.phone_number REGEXP '^\\+[1-9][0-9]{7,14}$'
    INNER JOIN user_settings us ON us.user_id = u.id
    LEFT JOIN property_members pm
        ON pm.property_id = p.id AND pm.user_id = u.id AND pm.accepted_at IS NOT NULL
    WHERE p.owner_user_id = u.id
        OR pm.permission_level IN ('owner', 'manager', 'operator')
    GROUP BY u.id
    ORDER BY u.id
    LIMIT 3
) eligible;
