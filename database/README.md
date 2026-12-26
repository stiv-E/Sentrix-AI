# SENTRIX AI Database

## Import

1. Create a MySQL database (`sentrix_ai` locally, or use the database name provided by Aiven).
2. Select that database in phpMyAdmin or the MySQL client.
3. Import `database/schema.sql`.
4. Optionally import `database/seed.sql` only into a development database; it contains the legacy demonstration workspace.
5. To populate a clearly labeled operational baseline, apply migrations through 005 and run `database/seed_operational_baseline.sql`. It is additive and idempotent, creates the three Kenyan sites and baseline node/event rows, never deletes live records, and does not fabricate WhatsApp consent or phone numbers. Baseline rows are kept separate from authenticated device ingestion and are never escalated to WhatsApp.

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
GROQ_CHAT_MODEL=openai/gpt-oss-120b
GROQ_VISION_MODEL=qwen/qwen3.8-27b
AI_PROVIDER=groq
DEVICE_HEARTBEAT_TIMEOUT_SECONDS=180
ALLOW_DEVICE_SIMULATOR=0
SENTRIX_SIMULATOR_API_BASE_URL=http://127.0.0.1/Sentrix%20AI
SENTRIX_SIMULATOR_DEVICE_ID=
SENTRIX_SIMULATOR_DEVICE_TOKEN=
SENTRIX_SIMULATOR_JPEG=
WHATSAPP_ACCESS_TOKEN=
WHATSAPP_PHONE_NUMBER_ID=
WHATSAPP_BUSINESS_ACCOUNT_ID=
WHATSAPP_API_VERSION=
WHATSAPP_RECIPIENT_NUMBER=
WHATSAPP_TEMPLATE_NAME=
WHATSAPP_TEMPLATE_LANGUAGE=en
WHATSAPP_FACE_TEMPLATE_NAME=
WHATSAPP_FACE_TEMPLATE_LANGUAGE=en
TELEGRAM_BOT_TOKEN=
FACE_SERVICE_URL=http://127.0.0.1:8765
FACE_SERVICE_TOKEN=
FACE_TEMPLATE_ENCRYPTION_KEY=
FACE_TEMPLATE_ENCRYPTION_KEY_NEW=
FACE_MATCH_THRESHOLD=
```

Set `AI_PROVIDER=groq` to use Groq for both image analysis and analyst chat. Groq uses `https://api.groq.com/openai/v1/chat/completions`; the chat model defaults to `openai/gpt-oss-120b` and the vision model defaults to `qwen/qwen3.8-27b`. Gemini remains available by setting `AI_PROVIDER=gemini`. Never commit `.env` or API credentials. Provider keys belong in server-side environment configuration, not database rows or frontend code.

For Render with Aiven MySQL, set `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER` and `DB_PASS` from the Aiven service connection details in Render's environment settings. Configure `DB_SSL_CA` with the path to Aiven's CA certificate when certificate verification is required. Do not commit the certificate or credentials.

Render's local filesystem is ephemeral. Attach a persistent disk and set `AI_IMAGE_STORAGE_DIR` to its mount path (for example `/var/data/sentrix-images`) before enabling uploads. Do not use a public directory for evidence images.

<<<<<<< HEAD
For an existing database, apply `database/migrations/001_user_roles.sql` through `005_background_jobs_and_login_throttle.sql` once, in order. Migration 001 converts legacy `admin` accounts to property-scoped owners. Migration 005 adds the durable job queue, login-throttle records, device replay nonces, and analysis observations. Set `OWNER_SETUP_TOKEN` on the Render service to a long random value, visit `/owner_setup.php` over HTTPS to create the first owner, then remove `OWNER_SETUP_TOKEN` from the service environment and redeploy. The setup route serializes first-owner creation and refuses to create another owner after one exists. Do not import `database/seed.sql` into a production database.

The dashboard and image-analysis pages require an authenticated account. After applying migrations, register each ESP32 device in **Cameras & devices** and configure its one-time device token in the ignored local firmware header. Device uploads use an HMAC signature over the endpoint path, capture ID, a random nonce, and the uploaded image SHA-256. The server persists nonces to reject replay, and the worker prunes expired nonce rows. Reuse the same capture ID on network retries; generate a new nonce/signature for each HTTP request. General scene analysis uses `POST /api/device_event.php`, returns `202` after its analysis job is durably queued, and exposes status through authenticated `GET /api/device_result.php`. Manual dashboard image analysis also runs on the queue and polls its authenticated result endpoint. Face embeddings are still computed locally to preserve the camera's immediate match/retry flow; face alert notifications are queued. Original face images are not retained or sent to Gemini/Groq.

Run `php bin/worker.php` as a separate long-running process using the same environment, database, and persistent image directory as the web service. Jobs retry with exponential delay up to five attempts. Notification jobs are at-least-once: a provider timeout after acceptance but before the database records success may cause a duplicate. Monitor failed rows in `background_jobs` and failed delivery records in `notification_logs`.

To rotate an exposed face-template encryption key, stop web and worker traffic, set a distinct base64 32-byte `FACE_TEMPLATE_ENCRYPTION_KEY_NEW`, run `php bin/rotate_face_key.php`, then promote the new value to `FACE_TEMPLATE_ENCRYPTION_KEY`, remove the temporary variable, and resume traffic. The script locks and re-encrypts all templates in one transaction; do not simply replace the active key or existing templates will no longer decrypt.

The general device workflow classifies explicit visual observations (`person_presence`, `vehicle_presence`, `object_observed`, or `image_analysis`). Face matching records `recognized_face` or `unknown_face`; ambiguous matches are treated as unknown and explicitly described as ambiguous. An unknown-face notification requires an enabled `unknown_face` property rule. Calibrate `FACE_MATCH_THRESHOLD` against consented, labeled local test data before enabling matching; without a configured threshold the matcher fails closed. For Telegram, create a bot with @BotFather, store its token in server-side environment configuration, start the bot chat, and configure each recipient's chat ID, opt-in, notification setting and minimum severity in **Settings**. Enable Telegram on the desired property rule under **Alerts**. General image alerts include the evidence image; face alerts are text-only. Telegram must be started by the recipient before the bot can message them. Provider acceptance is recorded as `sent`; failed sends are retried by the worker, but delivery receipts are not implemented.
=======
For an existing database, apply each migration that has not already been applied, in numeric order. Migration 001 converts legacy `admin` accounts to property-scoped owners. Migration 002 adds device/alert workflow fields and alert rules. Migration 003 (`003_device_provisioning.sql`) adds camera location/description and active state, device communication history, heartbeat history, and event sensor readings. Migration 004 adds property-scoped notification recipient settings; it stores only recipient/user references and preferences, never provider credentials. Migration 005 adds notification role/shift labels and property monitoring schedules/zone overlays. Apply schema migrations to the intended MySQL database only after taking a backup. Set `OWNER_SETUP_TOKEN` on the Render service to a long random value, visit `/owner_setup.php` over HTTPS to create the first owner, then remove `OWNER_SETUP_TOKEN` from the service environment and redeploy. The setup route refuses to create another owner after one exists. Do not import `database/seed.sql` into a production database.

The dashboard and image-analysis pages require an authenticated account. After applying migrations, register each ESP32 camera in **Cameras & Devices** and save its one-time token. SENTRIX stores only the SHA-256 token hash. Device API requests must use HTTPS and include `X-Sentrix-Device-ID`, `X-Sentrix-Device-Token`, a current Unix `X-Sentrix-Timestamp` (within five minutes), and a unique 32-character hexadecimal `X-Sentrix-Nonce`. Reuse a stable `X-Sentrix-Capture-ID` for retries while generating a fresh timestamp and nonce for every request. Authenticated requests are limited to 120 per minute per device.

`POST /api/device_heartbeat.php` accepts JSON containing optional `firmware_version`, `reported_at`, and scalar `sensor_readings`. It records the heartbeat and last-seen time. `DEVICE_HEARTBEAT_TIMEOUT_SECONDS` controls offline detection (60–3600 seconds; default 180).

`POST /api/device_event.php` accepts a JSON event without an image, or multipart form data containing a JPEG image plus optional `captured_at`, `event_type`, `sensor_readings`, and `firmware_version`. Images are limited to 10 MB, stored outside the public directory, deduplicated by capture ID, and analyzed with the selected AI vision provider. Live Monitoring serves snapshots only to authorized users; a heartbeat is not a continuous stream. See `firmware/esp32-cam/README.md` for firmware setup. The private `sentrix_config.h` is ignored by Git and blocked by Apache.

For local development only, `tools/device_simulator.php` sends one heartbeat and one JPEG request for an already provisioned device. Set `ALLOW_DEVICE_SIMULATOR=1` plus its local URL, one-time credentials, and a JPEG fixture in the ignored `.env`. The simulator only targets loopback URLs, is rejected from non-local clients, marks communication/event records as **SIMULATION**, suppresses notifications, and does not change a camera's online/last-seen state. Leave the flag disabled in production. It still invokes the configured vision provider for the JPEG.

The vision workflow classifies explicit visual observations (`person_presence`, `vehicle_presence`, `object_observed`, or `image_analysis`). No alert rule matches by default; configure a property rule before image-analysis alerts are generated. Severity is informational without a matching rule and does not imply intent or criminality. Users must add their own E.164 WhatsApp number and opt in under Settings. Authorized property owners/managers can manage property-specific recipients, severity thresholds, event types, and channel state under **Notifications**. An administrator may not override a recipient's consent.

Set `APP_BASE_URL` to the public HTTPS address, a random `EVIDENCE_SIGNING_KEY` (at least 32 characters), and `WHATSAPP_ACCESS_TOKEN`, `WHATSAPP_PHONE_NUMBER_ID`, `WHATSAPP_BUSINESS_ACCOUNT_ID`, `WHATSAPP_API_VERSION`, and `WHATSAPP_RECIPIENT_NUMBER` in the server environment. `WHATSAPP_RECIPIENT_NUMBER` is used only by the explicit administrator test action. For real alerts, configure `WHATSAPP_TEMPLATE_NAME` and its approved language. The alert template must be Meta-approved with four body text parameters. SENTRIX supplies, in order: event title/severity/time; camera/location/property; observation and why it matters; recommended action and signed evidence reference (or "Not available"). SENTRIX sends template messages for security alerts, including outside the 24-hour customer-service window; it does not send arbitrary free-form business-initiated messages. The administrator-only connection check validates the phone-number endpoint; the separate `hello_world` action submits a test template to the configured test recipient. Provider acceptance and its message ID are recorded as `sent` (accepted by Meta), not delivered. Delivery receipts and automatic retries are not implemented. Do not run test sends against a recipient who has not agreed to receive them.

Only the currently implemented observation categories generate device image-analysis alerts. Restricted-zone entry/loitering, after-hours activity, face-obscuration event classification, camera tampering/offline events, and AI-failure alerts are preference categories only until those event sources and property-zone/duration configuration are implemented. They are never inferred from an isolated image. Owner and system-administrator accounts can view and manage all live properties; other accounts remain property-scoped. The monitoring/reporting pages may show explicit `Baseline` rows as sample operational history. Those rows are marked with `source = 'demonstration'`, never dispatched to WhatsApp, and are hidden when authenticated live hardware reports from the same property sector.
>>>>>>> 4995e56bb80db870515be02cca58c1b7839b9f46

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
| `face_profiles` | Consented registered identities and encrypted templates | Belongs to a property; referenced by recognized face events |
| `events` | Audit-friendly security and activity history | Belongs to a property; optionally references a device and reviewer |
| `event_images` | Secure image metadata | Optionally linked to an event, device or uploader |
| `image_analyses` | AI model requests and results | May link to an event and image; stores the provider model used, status, description, detections, errors and timestamps |
| `background_jobs` | Durable image-analysis and alert-dispatch queue | Deduplicated jobs with lease recovery, retry count, and terminal status |
| `device_request_nonces` | Short-lived request replay protection | Unique random nonce per device request; pruned by the worker |
| `auth_login_attempts` | Database-backed sign-in throttling | Hashed account/IP keys with rolling lockouts |
| `alerts` | Operational alerts and review state | Optionally associated with an event; belongs to a property |
| `alert_rules` | Per-property event and notification rules | Belongs to a property; optionally created by a user |
| `notification_logs` | Delivery attempts across channels | Optional alert and recipient references |
| `property_notification_recipients` | Property-scoped channel, severity, and event-type preferences | Links an authorized property recipient and the administrator who configured it |
| `user_settings` | Per-user application and notification preferences | One settings record per user |
| `audit_logs` | User and system actions | Optionally references a user and property |

## Integrity and deletion behaviour

- Property ownership and events use `RESTRICT`; deleting a property or owner is blocked while dependent records exist.
- Property memberships and user settings cascade when their parent user/property is removed.
- Devices use `RESTRICT` for property deletion. Deleted or retired devices can use `deleted_at` while preserving event history.
- Event deletion cascades to directly attached images and analyses, but this requires an explicit application action.
- Deleting a face profile immediately deletes its encrypted template; historical events retain their timestamp and category but lose the profile reference.
- Device references in events and analyses become `NULL` on device deletion so historical rows remain searchable.
- Alerts become detached from deleted events with `SET NULL`, preserving the alert audit row.
- `events.source` distinguishes `physical_device`, `uploaded_image`, `demonstration`, `manual`, and `api` records.
- `properties.data_source` and `devices.data_source` separate live records from simulation data. The development seed uses the live visibility scope so every dashboard can be exercised, but its records remain representative fixtures and must never be treated as production observations. The application dashboard, device intake, and property authorization use live records only.
- JSON columns hold flexible detection/object data; API credentials are never stored.
- Face enrollment images are processed in memory; only AES-GCM-encrypted embeddings are stored. Keep `FACE_TEMPLATE_ENCRYPTION_KEY` backed up securely and never commit it.

## Prepared statements

Use `SentrixDatabase::prepare()`, `fetchOne()`, or `fetchAll()` rather than interpolating user input into SQL.
