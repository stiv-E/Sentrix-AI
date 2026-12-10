# SENTRIX AI Database

## Import

1. Create a MySQL database (`sentrix_ai` locally, or use the database name provided by Aiven).
2. Select that database in phpMyAdmin or the MySQL client.
3. Import `database/schema.sql`.
4. Optionally import `database/seed.sql` only into a development database; it creates a populated operational workspace with representative properties, devices, events, and alerts. These records are not production observations.

The schema and migrations run against the currently selected database. Make sure that database name matches `DB_NAME` on the application service.

## Credentials

Copy `config/.env.example` to `.env` at the project root. The default XAMPP MySQL user is `root` with an empty password.

```text
DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=sentrix_ai
DB_USER=root
DB_PASS=
DB_CHARSET=utf8mb4
DB_SSL_CA=
AI_IMAGE_STORAGE_DIR=
OWNER_SETUP_TOKEN=
APP_BASE_URL=
EVIDENCE_SIGNING_KEY=
GEMINI_API_KEY=
GEMINI_MODEL=gemini-3.8-flash
GEMINI_API_BASE_URL=https://generativelanguage.googleapis.com/v1beta
GROQ_API_KEY=
GROQ_CHAT_MODEL=llama-3.3-70b-versatile
GROQ_VISION_MODEL=meta-llama/llama-4-scout-17b-16e-instruct
WHATSAPP_ACCESS_TOKEN=
WHATSAPP_PHONE_NUMBER_ID=
WHATSAPP_API_VERSION=
WHATSAPP_TEMPLATE_NAME=
WHATSAPP_TEMPLATE_LANGUAGE=en
```

Gemini is the primary provider for image analysis and analyst chat. When a Gemini request fails, the application automatically retries with Groq when `GROQ_API_KEY` is configured, using Groq's OpenAI-compatible endpoint at `https://api.groq.com/openai/v1/chat/completions`. The Groq chat and vision models default to `llama-3.3-70b-versatile` and `meta-llama/llama-4-scout-17b-16e-instruct`. Never commit `.env` or API credentials. Provider keys belong in server-side environment configuration, not database rows or frontend code.

For Render with Aiven MySQL, set `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER` and `DB_PASS` from the Aiven service connection details in Render's environment settings. Configure `DB_SSL_CA` with the path to Aiven's CA certificate when certificate verification is required. Do not commit the certificate or credentials.

Render's local filesystem is ephemeral. Attach a persistent disk and set `AI_IMAGE_STORAGE_DIR` to its mount path (for example `/var/data/sentrix-images`) before enabling uploads. Do not use a public directory for evidence images.

For an existing database, apply `database/migrations/001_user_roles.sql` and `database/migrations/002_device_alert_workflow.sql` once, in order, before creating the first owner account. Migration 001 converts legacy `admin` accounts to property-scoped owners. Migration 003 is an optional data-only update for databases that already contain the bundled starter workspace; it changes no schema and promotes only its specifically named starter records into the app's visible operational scope. Apply it only when those records are the starter fixtures, not real customer data. Set `OWNER_SETUP_TOKEN` on the Render service to a long random value, visit `/owner_setup.php` over HTTPS to create the first owner, then remove `OWNER_SETUP_TOKEN` from the service environment and redeploy. The setup route refuses to create another owner after one exists. Do not import `database/seed.sql` into a production database.

The dashboard and image-analysis pages require an authenticated account. After applying migrations, register each ESP32 device in **Cameras & devices** and configure its one-time device token in firmware. The device sends a multipart `POST /api/device_event.php` with `image` and optional ISO-8601 `captured_at` fields, plus `X-Sentrix-Device-Key`, `X-Sentrix-Device-Token`, and a stable unique `X-Sentrix-Capture-ID` header. Keep the token secret and reuse the same capture ID on network retries.

The device workflow classifies only explicit visual observations (`person_presence`, `vehicle_presence`, `object_observed`, or `image_analysis`). No alert rule matches by default; configure a property rule before alerts are generated. Severity is informational without a matching rule and does not imply intent or criminality. Owners/operators must add their E.164 WhatsApp number, consent, and minimum severity in Settings. Set `APP_BASE_URL`, a random `EVIDENCE_SIGNING_KEY` (at least 32 characters), and the WhatsApp environment values above. Create an approved WhatsApp template with an image header and four body text parameters (event title, severity, property, explanation). Provider acceptance is recorded as `sent`; final delivery receipts and automatic retries are not implemented.

## PHP connection

`config/database.php` loads the environment and exposes `sentrixDatabase()`, which returns a shared PDO connection configured for:

- Exceptions
- Native prepared statements
- `utf8mb4`
- Associated-array fetches

`lib/Database.php` provides reusable prepared-query helpers.

After signing in as owner, open `database/test_connection.php` to verify MySQL connectivity. It reports only success or failure; it never displays credentials or server details.

## Relationships

| Table | Purpose | Key relationships |
|---|---|---|
| `users` | Accounts, authentication roles and account status | Owner of properties; member of properties; reviewer/requester for activity |
| `properties` | Managed locations | Owned by a user; has devices, members and events |
| `property_members` | Property-specific team access | Links users to properties with permission levels |
| `devices` | Cameras, sensors and gateways | Belongs to a property; optional source for events and analyses |
| `events` | Audit-friendly security and activity history | Belongs to a property; optionally references a device and reviewer |
| `event_images` | Secure image metadata | Optionally linked to an event, device or uploader |
| `image_analyses` | AI model requests and results | May link to an event and image; stores the provider model used, status, description, detections, errors and timestamps |
| `alerts` | Operational alerts and review state | Optionally associated with an event; belongs to a property |
| `alert_rules` | Per-property event and notification rules | Belongs to a property; optionally created by a user |
| `notification_logs` | Delivery attempts across channels | Optional alert and recipient references |
| `user_settings` | Per-user application and notification preferences | One settings record per user |
| `audit_logs` | User and system actions | Optionally references a user and property |

## Integrity and deletion behaviour

- Property ownership and events use `RESTRICT`; deleting a property or owner is blocked while dependent records exist.
- Property memberships and user settings cascade when their parent user/property is removed.
- Devices use `RESTRICT` for property deletion. Deleted or retired devices can use `deleted_at` while preserving event history.
- Event deletion cascades to directly attached images and analyses, but this requires an explicit application action.
- Device references in events and analyses become `NULL` on device deletion so historical rows remain searchable.
- Alerts become detached from deleted events with `SET NULL`, preserving the alert audit row.
- `events.source` distinguishes `physical_device`, `uploaded_image`, `demonstration`, `manual`, and `api` records.
- `properties.data_source` and `devices.data_source` separate live records from simulation data. The development seed uses the live visibility scope so every dashboard can be exercised, but its records remain representative fixtures and must never be treated as production observations. The application dashboard, device intake, and property authorization use live records only.
- JSON columns hold flexible detection/object data; API credentials are never stored.

## Prepared statements

Use `SentrixDatabase::prepare()`, `fetchOne()`, or `fetchAll()` rather than interpolating user input into SQL.
