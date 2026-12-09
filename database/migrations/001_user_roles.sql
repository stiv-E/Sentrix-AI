ALTER TABLE users
    MODIFY role ENUM('owner', 'system_admin', 'admin', 'operator', 'viewer')
    NOT NULL DEFAULT 'viewer';

UPDATE users SET role = 'owner' WHERE role = 'admin';
