SET @column_exists = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'property_notification_recipients'
        AND COLUMN_NAME = 'role_label'
);
SET @migration_sql = IF(
    @column_exists = 0,
    'ALTER TABLE property_notification_recipients ADD COLUMN role_label VARCHAR(80) NULL AFTER event_types',
    'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @column_exists = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'property_notification_recipients'
        AND COLUMN_NAME = 'shift_label'
);
SET @migration_sql = IF(
    @column_exists = 0,
    'ALTER TABLE property_notification_recipients ADD COLUMN shift_label VARCHAR(80) NULL AFTER role_label',
    'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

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
