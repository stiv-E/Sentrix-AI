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
    ADD COLUMN face_profile_id BIGINT UNSIGNED NULL AFTER device_id,
    ADD KEY idx_events_face_profile (face_profile_id),
    ADD CONSTRAINT fk_events_face_profile FOREIGN KEY (face_profile_id)
        REFERENCES face_profiles (id) ON UPDATE CASCADE ON DELETE SET NULL;
