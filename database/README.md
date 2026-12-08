# SENTRIX AI Database

## Import

1. Start Apache and MySQL from the XAMPP control panel.
2. Open phpMyAdmin at `http://localhost/phpmyadmin`.
3. Import `database/schema.sql`.
4. Optionally import `database/seed.sql` for explicitly marked demonstration records.

The schema creates and selects the `sentrix_ai` MySQL database.

## Credentials

Copy `config/.env.example` to `.env` at the project root. The default XAMPP MySQL user is `root` with an empty password.

```text
DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=sentrix_ai
DB_USER=root
DB_PASS=
DB_CHARSET=utf8mb4
```

Never commit `.env` or Gemini API credentials. API keys belong in server-side environment configuration, not database rows or frontend code.

## PHP connection

`config/database.php` loads the environment and exposes `sentrixDatabase()`, which returns a shared PDO connection configured for:

- Exceptions
- Native prepared statements
- `utf8mb4`
- Associated-array fetches

`lib/Database.php` provides reusable prepared-query helpers.

Open `database/test_connection.php` after importing the schema to verify MySQL connectivity. It reports only database status and MySQL/MariaDB server details; it never displays credentials.

## Relationships

| Table | Purpose | Key relationships |
|---|---|---|
| `users` | Accounts, authentication roles and account status | Owner of properties; member of properties; reviewer/requester for activity |
| `properties` | Managed locations | Owned by a user; has devices, members and events |
| `property_members` | Property-specific team access | Links users to properties with permission levels |
| `devices` | Cameras, sensors and gateways | Belongs to a property; optional source for events and analyses |
| `events` | Audit-friendly security and activity history | Belongs to a property; optionally references a device and reviewer |
| `event_images` | Secure image metadata | Optionally linked to an event, device or uploader |
| `image_analyses` | Gemini model requests and results | May link to an event and image; stores model, status, description, detections, errors and timestamps |
| `alerts` | Operational alerts and review state | Optionally associated with an event; belongs to a property |
| `notification_logs` | Delivery attempts across channels | Optional alert and recipient references |
| `user_settings` | Per-user application and notification preferences | One settings record per user |

## Integrity and deletion behaviour

- Property ownership and events use `RESTRICT`; deleting a property or owner is blocked while dependent records exist.
- Property memberships and user settings cascade when their parent user/property is removed.
- Devices use `RESTRICT` for property deletion. Deleted or retired devices can use `deleted_at` while preserving event history.
- Event deletion cascades to directly attached images and analyses, but this requires an explicit application action.
- Device references in events and analyses become `NULL` on device deletion so historical rows remain searchable.
- Alerts become detached from deleted events with `SET NULL`, preserving the alert audit row.
- `events.source` distinguishes `physical_device`, `uploaded_image`, `demonstration`, `manual`, and `api` records.
- JSON columns hold flexible detection/object data; API credentials are never stored.

## Prepared statements

Use `SentrixDatabase::prepare()`, `fetchOne()`, or `fetchAll()` rather than interpolating user input into SQL.
