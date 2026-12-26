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
GROQ_CHAT_MODEL=openai/gpt-oss-20b
GROQ_VISION_MODEL=qwen/qwen3.8-27b
AI_PROVIDER=groq
WHATSAPP_ACCESS_TOKEN=
WHATSAPP_PHONE_NUMBER_ID=
WHATSAPP_API_VERSION=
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

Set `AI_PROVIDER=groq` to use Groq for both image analysis and analyst chat. Groq uses `https://api.groq.com/openai/v1/chat/completions`; the chat model defaults to `openai/gpt-oss-20b` and the vision model defaults to `qwen/qwen3.8-27b`. Gemini remains available by setting `AI_PROVIDER=gemini`. Never commit `.env` or API credentials. Provider keys belong in server-side environment configuration, not database rows or frontend code.

For Render with Aiven MySQL, set `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER` and `DB_PASS` from the Aiven service connection details in Render's environment settings. Configure `DB_SSL_CA` with the path to Aiven's CA certificate when certificate verification is required. Do not commit the certificate or credentials.

Render's local filesystem is ephemeral. Attach a persistent disk and set `AI_IMAGE_STORAGE_DIR` to its mount path (for example `/var/data/sentrix-images`) before enabling uploads. Do not use a public directory for evidence images.

For an existing database, apply `database/migrations/001_user_roles.sql` through `005_background_jobs_and_login_throttle.sql` once, in order. Migration 001 converts legacy `admin` accounts to property-scoped owners. Migration 005 adds the durable job queue, login-throttle records, device replay nonces, and analysis observations. Set `OWNER_SETUP_TOKEN` on the Render service to a long random value, visit `/owner_setup.php` over HTTPS to create the first owner, then remove `OWNER_SETUP_TOKEN` from the service environment and redeploy. The setup route serializes first-owner creation and refuses to create another owner after one exists. Do not import `database/seed.sql` into a production database.

The dashboard and image-analysis pages require an authenticated account. After applying migrations, register each ESP32 device in **Cameras & devices** and configure its one-time device token in the ignored local firmware header. Device uploads use an HMAC signature over the endpoint path, capture ID, a random nonce, and the uploaded image SHA-256. The server persists nonces to reject replay, and the worker prunes expired nonce rows. Reuse the same capture ID on network retries; generate a new nonce/signature for each HTTP request. General scene analysis uses `POST /api/device_event.php`, returns `202` after its analysis job is durably queued, and exposes status through authenticated `GET /api/device_result.php`. Manual dashboard image analysis also runs on the queue and polls its authenticated result endpoint. Face embeddings are still computed locally to preserve the camera's immediate match/retry flow; face alert notifications are queued. Original face images are not retained or sent to Gemini/Groq.

Run `php bin/worker.php` as a separate long-running process using the same environment, database, and persistent image directory as the web service. Jobs retry with exponential delay up to five attempts. Notification jobs are at-least-once: a provider timeout after acceptance but before the database records success may cause a duplicate. Monitor failed rows in `background_jobs` and failed delivery records in `notification_logs`.

To rotate an exposed face-template encryption key, stop web and worker traffic, set a distinct base64 32-byte `FACE_TEMPLATE_ENCRYPTION_KEY_NEW`, run `php bin/rotate_face_key.php`, then promote the new value to `FACE_TEMPLATE_ENCRYPTION_KEY`, remove the temporary variable, and resume traffic. The script locks and re-encrypts all templates in one transaction; do not simply replace the active key or existing templates will no longer decrypt.

The general device workflow classifies explicit visual observations (`person_presence`, `vehicle_presence`, `object_observed`, or `image_analysis`). Face matching records `recognized_face` or `unknown_face`; ambiguous matches are treated as unknown and explicitly described as ambiguous. An unknown-face notification requires an enabled `unknown_face` property rule. Calibrate `FACE_MATCH_THRESHOLD` against consented, labeled local test data before enabling matching; without a configured threshold the matcher fails closed. For Telegram, create a bot with @BotFather, store its token in server-side environment configuration, start the bot chat, and configure each recipient's chat ID, opt-in, notification setting and minimum severity in **Settings**. Enable Telegram on the desired property rule under **Alerts**. General image alerts include the evidence image; face alerts are text-only. Telegram must be started by the recipient before the bot can message them. Provider acceptance is recorded as `sent`; failed sends are retried by the worker, but delivery receipts are not implemented.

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
