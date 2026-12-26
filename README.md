SENTRIX AI

SENTRIX AI is a web-based security monitoring platform. ESP32-CAM devices (or authorized users) submit images, the configured vision provider (Groq or Gemini) describes visible evidence, and the system records events, applies per-property alert rules, and can notify the team on WhatsApp.

Features
Security dashboard: overview, live monitoring, properties, cameras and devices, events, alerts, reports, team and settings pages
AI image analysis: scene description, person count and detected objects from JPEG, PNG or WebP images (up to 10 MB)
ESP32-CAM provisioning, per-device hashed credentials, authenticated heartbeat/event/image APIs, replay protection, rate limiting, and duplicate capture protection
Alert rules: choose the severity for each observation type, per property
<<<<<<< HEAD
Live dashboard alerts: the notification count and list refresh while the dashboard is open, with an in-app alert for newly detected events
WhatsApp and Telegram alerts: evidence images sent through the WhatsApp Cloud API or Telegram Bot API using signed links that expire after five minutes
AI Analyst chat: ask questions about an incident or a selected alert
=======
WhatsApp alerts: property-authorized, consent-based template messages through Meta's WhatsApp Cloud API with signed evidence links that expire after one hour
AI Analyst chat: ask about authorized event/device data or a selected alert; optional browser speech input and output
Notification settings: authorized property managers configure WhatsApp recipients, severity thresholds, event preferences, and channel state
>>>>>>> 4995e56bb80db870515be02cca58c1b7839b9f46
Role based access: owner, system_admin, admin, operator and viewer accounts, with property level permissions

The AI reports what it sees. It is instructed not to identify people or infer intent, and its output should always be verified by a person.

How it works
<<<<<<< HEAD
ESP32 camera  >  /api/device_event.php  >  durable queue  >  Gemini analysis  >  Event saved
                                                        Alert rule matches?  >  Alert dispatch queue
=======
ESP32-CAM heartbeat / JPEG upload  >  authenticated PHP API  >  Groq or Gemini analysis  >  Event saved
                                                                  |
                                        Alert rule matches?  >  Alert  >  WhatsApp (if enabled)
>>>>>>> 4995e56bb80db870515be02cca58c1b7839b9f46

Observations are classified as person_presence, vehicle_presence, object_observed or image_analysis. No alert is raised until you configure a matching rule.

Tech stack
Layer	Technology
Backend	PHP 8.2 (PDO, cURL, mbstring) on Apache
Database	MySQL
Frontend	HTML, CSS, JavaScript
AI	Groq or Google Gemini API
Notifications	WhatsApp Cloud API
Deployment	Docker (notes for Render and Aiven MySQL included)
Getting started
Requirements
PHP 8.2 with pdo_mysql, curl and mbstring (XAMPP works), or Docker
MySQL
A Groq or Gemini API key
1. Clone
bash
git clone https://github.com/stiv-E/Sentrix-AI.git
cd Sentrix-AI
2. Create the database
bash
mysql -u root -p -e "CREATE DATABASE sentrix_ai CHARACTER SET utf8mb4;"
mysql -u root -p sentrix_ai < database/schema.sql

A new database only needs schema.sql. The files in database/migrations/ are for upgrading an older database.

3. Configure
bash
cp config/.env.example .env

Note that .env goes in the project root. Set at least:

DB_HOST=127.0.0.1
DB_NAME=sentrix_ai
DB_USER=root
DB_PASS=your_password
GEMINI_API_KEY=your_key
GROQ_API_KEY=your_groq_key
AI_PROVIDER=groq
OWNER_SETUP_TOKEN=a_long_random_string
4. Run

With PHP's built in server (local development only):

bash
php -S 127.0.0.1:8000 -t public public/router.php

Run this from the project root. The `public` directory is the document root; do not run the built-in server against the project root because it may serve private files such as `.env`. With XAMPP Apache, place the project folder in htdocs and open it in your browser; the included `.htaccess` denies direct access to `.env`.

With Docker:

bash
docker build -t sentrix-ai .
docker run --env-file .env -p 8080:80 sentrix-ai

For Docker, set DB_HOST to a database the container can reach (host.docker.internal on Docker Desktop) and set AI_IMAGE_STORAGE_DIR=/var/data/sentrix-images. Attach the same persistent image volume to both the web and worker containers.

5. Start the background worker

Device-image scene analysis, manual image analysis, and alert delivery use a durable MySQL queue. Run one worker process continuously alongside the web app:

```powershell
php bin\worker.php
```

In another terminal, `php bin\worker.php --once` processes at most one ready job. In Docker, start a separate worker container from the same image and environment:

```bash
docker run --env-file .env -v sentrix-images:/var/data/sentrix-images --entrypoint php sentrix-ai bin/worker.php
```

Apply database migration `005_background_jobs_and_login_throttle.sql` before starting the worker on an existing database. Device uploads and dashboard image analyses return a queued status; the dashboard polls for completion. If the worker is stopped, jobs remain queued and are retried after it restarts. Delivery uses at-least-once retries, so a provider timeout at the exact moment it accepts a message can still result in a duplicate notification.

For Render, create a separate Background Worker service from the same repository with start command `php bin/worker.php`. Give it the same database and AI/notification environment variables as the web service and mount the same persistent image disk at the same path.

6. Start local face matching (optional)

The face-event endpoint uses a local Python service and does not send face images to the configured scene-analysis provider. In the project root, create a Python environment, install its dependencies, download the pinned YuNet and SFace models, and start the service:

```powershell
py -3.12 -m venv face_service\.venv
face_service\.venv\Scripts\python.exe -m pip install -r face_service\requirements.txt
face_service\.venv\Scripts\python.exe face_service\download_models.py
face_service\.venv\Scripts\python.exe -m uvicorn face_service.app:app --host 127.0.0.1 --port 8765
```

Set `FACE_SERVICE_TOKEN` and `FACE_TEMPLATE_ENCRYPTION_KEY` in the root `.env`. Generate a random service token and a base64-encoded 32-byte encryption key locally; keep both private. Bind the Python service only to `127.0.0.1`.

On **Registered faces**, use **Open camera & auto-capture** to take an enrollment photo after the three-second countdown; the file picker remains available as a fallback. Browser camera access requires HTTPS or `localhost` (plain HTTP on a LAN IP is blocked by browsers). The photo is sent only for local embedding and is not retained. `FACE_MATCH_THRESHOLD` must be explicitly configured from a consented, labeled validation set; the sample environment leaves it blank so face matching fails closed until you calibrate it. Do not treat an uncalibrated similarity score as identity verification.

7. Create the owner account

Open /owner_setup.php, enter your setup token and create the account (password of 12 characters or more). Then remove OWNER_SETUP_TOKEN from your environment.
Create a property from the Properties page before registering cameras under Cameras & Devices.

Environment variables
Variable	Purpose
DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS, DB_CHARSET	Database connection
DB_SSL_CA	CA certificate path for a hosted database
OWNER_SETUP_TOKEN	One time owner account setup
GEMINI_API_KEY, GEMINI_MODEL, GEMINI_API_BASE_URL	Gemini access
GROQ_API_KEY, GROQ_CHAT_MODEL, GROQ_VISION_MODEL, GROQ_API_BASE_URL	Groq chat and vision access
AI_PROVIDER	Select groq or gemini
DEVICE_HEARTBEAT_TIMEOUT_SECONDS	Device offline timeout, 60–3600 seconds (default 180)
ALLOW_DEVICE_SIMULATOR	Enable the loopback-only development simulator (default 0)
AI_IMAGE_STORAGE_DIR	Where uploaded images are stored
APP_BASE_URL	Public HTTPS address, used in evidence links
EVIDENCE_SIGNING_KEY	Signs evidence links (32 characters or more)
<<<<<<< HEAD
WHATSAPP_ACCESS_TOKEN, WHATSAPP_PHONE_NUMBER_ID, WHATSAPP_API_VERSION	WhatsApp Cloud API
WHATSAPP_TEMPLATE_NAME, WHATSAPP_TEMPLATE_LANGUAGE	Approved message template
WHATSAPP_FACE_TEMPLATE_NAME, WHATSAPP_FACE_TEMPLATE_LANGUAGE	Approved text-only face alert template
TELEGRAM_BOT_TOKEN	Telegram bot alerts
FACE_SERVICE_URL, FACE_SERVICE_TOKEN	Local Python service URL and shared secret
FACE_TEMPLATE_ENCRYPTION_KEY, FACE_TEMPLATE_ENCRYPTION_KEY_NEW	Current and temporary replacement embedding keys
FACE_MATCH_THRESHOLD	Calibrated cosine-match threshold; required for face matching
Connecting an ESP32 camera
Sign in and register the camera under Cameras & Devices. Put its key/token in the ignored local firmware configuration header, not in the sketch. Device uploads are HMAC-signed over the endpoint, capture ID, a random nonce, and the image SHA-256; the server rejects invalid signatures and reused nonces. Firmware generates these headers automatically. Reuse a capture ID when retrying the same capture. `POST /api/device_event.php` returns `202` with an analysis ID; poll `GET /api/device_result.php?analysis_id=...` with the device key and token to read its status. `captured_at`, when supplied, must be timezone-aware ISO 8601 within the previous 24 hours or five minutes in the future.

An Arduino sketch for an AI-Thinker ESP32-CAM, including setup and upload instructions, is in [firmware/README.md](firmware/README.md). Copy each `sentrix_secrets.example.h` to the ignored `sentrix_secrets.h` in its sketch folder and configure local values there. The examples contain placeholders only.
=======
WHATSAPP_ACCESS_TOKEN, WHATSAPP_PHONE_NUMBER_ID, WHATSAPP_BUSINESS_ACCOUNT_ID, WHATSAPP_API_VERSION	Meta WhatsApp Cloud API
WHATSAPP_RECIPIENT_NUMBER	E.164 recipient for the administrator-triggered hello_world test only
WHATSAPP_TEMPLATE_NAME, WHATSAPP_TEMPLATE_LANGUAGE	Approved four-parameter security alert template
Connecting an ESP32-CAM

Register a camera under **Cameras & Devices**, assign its property, and save the generated Device ID and one-time token. Copy the configuration example into `firmware/esp32-cam/sentrix_config.h`; fill in Wi-Fi settings, the HTTPS API URL, TLS root CA and device credentials locally. The private file is Git-ignored and Apache-blocked. Review the hardware pin map for your board. Motion sensing is disabled by default; configure it only if a PIR sensor is actually connected.

Firmware sends heartbeats to `/api/device_heartbeat.php` and JPEG snapshots/events to `/api/device_event.php`. Each request requires `X-Sentrix-Device-ID`, `X-Sentrix-Device-Token`, a current Unix `X-Sentrix-Timestamp`, and a fresh 32-character hex `X-Sentrix-Nonce`. The server rejects stale or reused requests and throttles each device to 120 requests/minute. Image uploads are deduplicated using a stable capture ID across retries. Heartbeat timeout defaults to 180 seconds and is configurable with `DEVICE_HEARTBEAT_TIMEOUT_SECONDS`.

Follow `firmware/esp32-cam/README.md` for wiring, certificate and upload steps. Live Monitoring displays the latest authenticated snapshot, not continuous video. A device is shown as online only after it sends a valid request.

For local integration testing when no board is available, `tools/device_simulator.php` can send a heartbeat and JPEG from a registered device's one-time credentials. It is disabled by default, accepts loopback URLs only, tags all records as **SIMULATION**, suppresses notifications, and does not mark the device online. Set `ALLOW_DEVICE_SIMULATOR=1` only in local development and configure its credentials and JPEG path in the ignored `.env`; keep it disabled in production.
>>>>>>> 4995e56bb80db870515be02cca58c1b7839b9f46

WhatsApp and Telegram setup

<<<<<<< HEAD
Create an approved template with an image header and four body parameters: event title, severity, property and explanation. Each recipient must add a phone number in E.164 format, opt in and choose a minimum severity in Settings. The worker retries failed sends up to five times; provider delivery receipts are not implemented. A provider timeout after it accepts a send may cause a duplicate on retry.

For Telegram, create a bot with [@BotFather](https://t.me/BotFather), put its token in the server-side `.env` as `TELEGRAM_BOT_TOKEN`, and start a chat with that bot by sending `/start`. Retrieve your numeric chat ID privately from the bot's `getUpdates` response, then enter it in **Settings**, opt in, and enable Telegram alerts. The bot token appears in the Bot API request URL, so never share that URL or its response. Choose Telegram for each desired rule under **Alerts**. General device alerts can include the evidence image; face alerts contain event details only. Telegram delivery requires the recipient to start the bot first. Only active users who opted in, enabled Telegram alerts, and meet the minimum severity receive alerts.

For WhatsApp face alerts, create a separate approved **text-only** template with the same four body fields and configure `WHATSAPP_FACE_TEMPLATE_NAME`. Face alerts contain event details only; they do not attach the captured face image. Configure an enabled `unknown_face` alert rule with WhatsApp enabled under **Alerts**. Only active users who opted in, enabled WhatsApp alerts, and meet the minimum severity receive it.
=======
Configure all WhatsApp values in the server environment; never put the access token in a database or frontend. The `Notifications` page provides an administrator-only authenticated connectivity check and a separate explicit test send using Meta's `hello_world` template and `WHATSAPP_RECIPIENT_NUMBER`. For operational alerts, create and approve a Meta template with four body parameters in this order: event title/severity/time; camera/location/property; observation/why it matters; recommended action/evidence reference. Enable the matching property alert rule and configure authorized recipients. Recipients must supply an E.164 number and consent in Settings; property-level configuration cannot override consent. The system uses approved templates for business-initiated notifications, including outside the 24-hour customer-service window. Meta API acceptance is logged as `sent`, not final delivery; delivery receipts and automatic retries are not implemented.

The current image workflow generates alerts for person presence, vehicle presence, generic object observations, and image analysis. Face obscuration, restricted-zone entry/loitering, after-hours activity, camera tampering/offline events, and AI-analysis failure categories are not yet emitted by event sources. Notification preferences can be configured for these future categories, but selecting them does not create alerts. A single image never establishes loitering or unauthorized entry.

Voice input uses the browser Web Speech recognition API where available and starts only after the user presses the microphone button. The browser may use its own speech service; SENTRIX does not store raw audio. Review/edit the transcription and press Send. Unsupported browsers retain ordinary text chat.
>>>>>>> 4995e56bb80db870515be02cca58c1b7839b9f46

Project structure
api/        JSON endpoints (device intake, image analysis, analyst chat, evidence)
assets/     CSS and JavaScript
config/     Database, authentication and example environment file
database/   Schema, migrations, sample data and database notes
lib/        Database helpers and audit log
pages/      Dashboard pages
<<<<<<< HEAD
services/   AI providers, local face matching, WhatsApp, Telegram, image storage and notifications
face_service/ Local Python face detection and embedding service
=======
services/   AI providers, device communication, WhatsApp, image storage and notifications
firmware/   ESP32-CAM integration example and setup guide
>>>>>>> 4995e56bb80db870515be02cca58c1b7839b9f46
index.php   Main application entry point
Security notes
Never commit .env or API keys.
Keep uploaded images outside the public web folder in production.
Do not import database/seed.sql into a production database.
<<<<<<< HEAD
Enroll only people who have been informed and have explicitly consented. Face matching can make false matches and is not proof of identity; do not rely on it as the sole control for a physical lock.
If a credential has been exposed, revoke or rotate it at its authority and provision the replacement on the devices/services. Replacing source text alone does not revoke a token. Rotate face-template encryption keys only during maintenance: stop web/worker traffic, set `FACE_TEMPLATE_ENCRYPTION_KEY_NEW`, run `php bin\rotate_face_key.php`, promote the new key to `FACE_TEMPLATE_ENCRYPTION_KEY`, remove the temporary variable, and restart services. The script re-encrypts templates transactionally without retaining face photos.
=======
For local operational baselines, apply migrations through 005 before running
database/seed_operational_baseline.sql. Baseline rows are explicitly labeled,
are additive, and are not live hardware observations or WhatsApp consent.
>>>>>>> 4995e56bb80db870515be02cca58c1b7839b9f46

More database detail is in database/README.md.
"# SENTRIX-AI" 
