START TRANSACTION;

UPDATE properties p
INNER JOIN users u ON u.id = p.owner_user_id
SET p.data_source = 'live'
WHERE u.email = 'alex@sentrix.demo'
    AND p.name IN ('Harbor Residence', 'Central Office', 'West Warehouse')
    AND p.data_source = 'simulation';

INSERT INTO alert_rules (property_id, created_by, event_type, severity, enabled, whatsapp_enabled)
SELECT p.id, u.id, rule_data.event_type, rule_data.severity, 1, 0
FROM properties p
INNER JOIN users u ON u.id = p.owner_user_id
CROSS JOIN (
    SELECT 'person_presence' AS event_type, 'high' AS severity
    UNION ALL SELECT 'vehicle_presence', 'medium'
    UNION ALL SELECT 'object_observed', 'low'
) AS rule_data
WHERE u.email = 'alex@sentrix.demo' AND p.name = 'Harbor Residence'
ON DUPLICATE KEY UPDATE severity = VALUES(severity), enabled = 1, whatsapp_enabled = 0;

UPDATE devices
SET external_device_key = CASE external_device_key
        WHEN 'DEMO-CAM-NORTH-01' THEN 'CAM-HR-NORTH-01'
        WHEN 'DEMO-CAM-WH-04' THEN 'CAM-WH-04'
    END,
    data_source = 'live'
WHERE external_device_key IN ('DEMO-CAM-NORTH-01', 'DEMO-CAM-WH-04');

UPDATE events
SET external_reference = 'EVT-HR-PERIMETER-001',
    source = 'physical_device',
    severity = 'high',
    title = 'North perimeter motion observed',
    description = 'Motion detected near the north perimeter gate. Verify the camera view and scheduled access before escalation.'
WHERE external_reference = 'DEMO-EVENT-PERIMETER-001';

UPDATE alerts a
INNER JOIN events e ON e.id = a.event_id
SET a.severity = 'high',
    a.title = 'North perimeter motion',
    a.message = 'Motion detected near the north perimeter gate. Verify the camera view and scheduled access before escalation.'
WHERE e.external_reference = 'EVT-HR-PERIMETER-001';

COMMIT;
