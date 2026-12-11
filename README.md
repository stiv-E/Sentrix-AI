SENTRIX AI

SENTRIX AI is a web-based security monitoring platform. ESP32-CAM devices (or authorized users) submit images, the configured vision provider (Groq or Gemini) describes visible evidence, and the system records events, applies per-property alert rules, and can notify the team on WhatsApp.

Features
Security dashboard: overview, live monitoring, properties, cameras and devices, events, alerts, reports, team and settings pages
AI image analysis: scene description, person count and detected objects from JPEG, PNG or WebP images (up to 10 MB)
ESP32-CAM provisioning, per-device hashed credentials, authenticated heartbeat/event/image APIs, replay protection, rate limiting, and duplicate capture protection
Alert rules: choose the severity for each observation type, per property
WhatsApp alerts: property-authorized, consent-based template messages through Meta's WhatsApp Cloud API with signed evidence links that expire after one hour
AI Analyst chat: ask about authorized event/device data or a selected alert; optional browser speech input and output
Notification settings: authorized property managers configure WhatsApp recipients, severity thresholds, event preferences, and channel state
Role based access: owner, system_admin, admin, operator and viewer accounts, with property level permissions

The AI reports what it sees. It is instructed not to identify people or infer intent, and its output should always be verified by a person.

How it works
ESP32-CAM heartbeat / JPEG upload  >  authenticated PHP API  >  Groq or Gemini analysis  >  Event saved
                                                                  |
                                        Alert rule matches?  >  Alert  >  WhatsApp (if enabled)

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
php -S localhost:8000

With XAMPP, place the project folder in htdocs and open it in your browser.

With Docker:

bash
docker build -t sentrix-ai .
docker run --env-file .env -p 8080:80 sentrix-ai

For Docker, set DB_HOST to a database the container can reach (host.docker.internal on Docker Desktop) and set AI_IMAGE_STORAGE_DIR=/tmp/sentrix-images for testing. Use a persistent volume in production.

5. Create the owner account

Open /owner_setup.php, enter your setup token and create the account (password of 12 characters or more). Then remove OWNER_SETUP_TOKEN from your environment.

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
WHATSAPP_ACCESS_TOKEN, WHATSAPP_PHONE_NUMBER_ID, WHATSAPP_BUSINESS_ACCOUNT_ID, WHATSAPP_API_VERSION	Meta WhatsApp Cloud API
WHATSAPP_RECIPIENT_NUMBER	E.164 recipient for the administrator-triggered hello_world test only
WHATSAPP_TEMPLATE_NAME, WHATSAPP_TEMPLATE_LANGUAGE	Approved four-parameter security alert template
Connecting an ESP32-CAM

Register a camera under **Cameras & Devices**, assign its property, and save the generated Device ID and one-time token. Copy the configuration example into `firmware/esp32-cam/sentrix_config.h`; fill in Wi-Fi settings, the HTTPS API URL, TLS root CA and device credentials locally. The private file is Git-ignored and Apache-blocked. Review the hardware pin map for your board. Motion sensing is disabled by default; configure it only if a PIR sensor is actually connected.

Firmware sends heartbeats to `/api/device_heartbeat.php` and JPEG snapshots/events to `/api/device_event.php`. Each request requires `X-Sentrix-Device-ID`, `X-Sentrix-Device-Token`, a current Unix `X-Sentrix-Timestamp`, and a fresh 32-character hex `X-Sentrix-Nonce`. The server rejects stale or reused requests and throttles each device to 120 requests/minute. Image uploads are deduplicated using a stable capture ID across retries. Heartbeat timeout defaults to 180 seconds and is configurable with `DEVICE_HEARTBEAT_TIMEOUT_SECONDS`.

Follow `firmware/esp32-cam/README.md` for wiring, certificate and upload steps. Live Monitoring displays the latest authenticated snapshot, not continuous video. A device is shown as online only after it sends a valid request.

For local integration testing when no board is available, `tools/device_simulator.php` can send a heartbeat and JPEG from a registered device's one-time credentials. It is disabled by default, accepts loopback URLs only, tags all records as **SIMULATION**, suppresses notifications, and does not mark the device online. Set `ALLOW_DEVICE_SIMULATOR=1` only in local development and configure its credentials and JPEG path in the ignored `.env`; keep it disabled in production.

WhatsApp setup

Configure all WhatsApp values in the server environment; never put the access token in a database or frontend. The `Notifications` page provides an administrator-only authenticated connectivity check and a separate explicit test send using Meta's `hello_world` template and `WHATSAPP_RECIPIENT_NUMBER`. For operational alerts, create and approve a Meta template with four body parameters in this order: event title/severity/time; camera/location/property; observation/why it matters; recommended action/evidence reference. Enable the matching property alert rule and configure authorized recipients. Recipients must supply an E.164 number and consent in Settings; property-level configuration cannot override consent. The system uses approved templates for business-initiated notifications, including outside the 24-hour customer-service window. Meta API acceptance is logged as `sent`, not final delivery; delivery receipts and automatic retries are not implemented.

The current image workflow generates alerts for person presence, vehicle presence, generic object observations, and image analysis. Face obscuration, restricted-zone entry/loitering, after-hours activity, camera tampering/offline events, and AI-analysis failure categories are not yet emitted by event sources. Notification preferences can be configured for these future categories, but selecting them does not create alerts. A single image never establishes loitering or unauthorized entry.

Voice input uses the browser Web Speech recognition API where available and starts only after the user presses the microphone button. The browser may use its own speech service; SENTRIX does not store raw audio. Review/edit the transcription and press Send. Unsupported browsers retain ordinary text chat.

Project structure
api/        JSON endpoints (device intake, image analysis, analyst chat, evidence)
assets/     CSS and JavaScript
config/     Database, authentication and example environment file
database/   Schema, migrations, sample data and database notes
lib/        Database helpers and audit log
pages/      Dashboard pages
services/   AI providers, device communication, WhatsApp, image storage and notifications
firmware/   ESP32-CAM integration example and setup guide
index.php   Main application entry point
Security notes
Never commit .env or API keys.
Keep uploaded images outside the public web folder in production.
Do not import database/seed.sql into a production database.
For local operational baselines, apply migrations through 005 before running
database/seed_operational_baseline.sql. Baseline rows are explicitly labeled,
are additive, and are not live hardware observations or WhatsApp consent.

More database detail is in database/README.md.
