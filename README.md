# SENTRIX AI

SENTRIX AI is a web based security monitoring platform. ESP32 cameras (or users) send images, Google Gemini describes what is visible, and the system records events, raises alerts based on rules you set for each property, and can notify the team on WhatsApp with the image attached.

## Features

* **Security dashboard**: overview, live monitoring, properties, cameras and devices, events, alerts, reports, team and settings pages
* **AI image analysis**: scene description, person count and detected objects from JPEG, PNG or WebP images (up to 10 MB)
* **ESP32 camera intake**: token authenticated endpoint with duplicate capture protection
* **Alert rules**: choose the severity for each observation type, per property
* **WhatsApp alerts**: evidence images sent through the WhatsApp Cloud API using signed links that expire after one hour
* **AI Analyst chat**: ask about recent events, alerts and camera status, and mark alerts acknowledged or resolved after you tap Confirm
* **Role based access**: `owner`, `system_admin`, `admin`, `operator` and `viewer` accounts, with property level permissions

The AI reports what it sees. It is instructed not to identify people or infer intent, and its output should always be verified by a person.

## How it works

```
ESP32 camera  >  /api/device_event.php  >  Gemini analysis  >  Event saved
                                                                  |
                                        Alert rule matches?  >  Alert  >  WhatsApp (if enabled)
```

Observations are classified as `person_presence`, `vehicle_presence`, `object_observed` or `image_analysis`. No alert is raised until you configure a matching rule.

## Tech stack

| Layer | Technology |
|---|---|
| Backend | PHP 8.2 (PDO, cURL, mbstring) on Apache |
| Database | MySQL |
| Frontend | HTML, CSS, JavaScript |
| AI | Google Gemini API, with Groq as backup |
| Notifications | WhatsApp Cloud API |
| Deployment | Docker (notes for Render and Aiven MySQL included) |

## Getting started

### Requirements

* PHP 8.2 with `pdo_mysql`, `curl` and `mbstring` (XAMPP works), or Docker
* MySQL
* A Gemini API key

### 1. Clone

```bash
git clone https://github.com/stiv-E/Sentrix-AI.git
cd Sentrix-AI
```

### 2. Create the database

```bash
mysql -u root -p -e "CREATE DATABASE sentrix_ai CHARACTER SET utf8mb4;"
mysql -u root -p sentrix_ai < database/schema.sql
```

A new database only needs `schema.sql`. The files in `database/migrations/` are for upgrading an older database.

### 3. Configure

```bash
cp config/.env.example .env
```

Note that `.env` goes in the project root. Set at least:

```
DB_HOST=127.0.0.1
DB_NAME=sentrix_ai
DB_USER=root
DB_PASS=your_password
GEMINI_API_KEY=your_key
OWNER_SETUP_TOKEN=a_long_random_string
```

### 4. Run

With PHP's built in server (local development only):

```bash
php -S localhost:8000
```

With XAMPP, place the project folder in `htdocs` and open it in your browser.

With Docker:

```bash
docker build -t sentrix-ai .
docker run --env-file .env -p 8080:80 sentrix-ai
```

For Docker, set `DB_HOST` to a database the container can reach (`host.docker.internal` on Docker Desktop) and set `AI_IMAGE_STORAGE_DIR=/tmp/sentrix-images` for testing. Use a persistent volume in production.

### 5. Create the owner account

Open `/owner_setup.php`, enter your setup token and create the account (password of 12 characters or more). Then remove `OWNER_SETUP_TOKEN` from your environment.

## Environment variables

| Variable | Purpose |
|---|---|
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`, `DB_CHARSET` | Database connection |
| `DB_SSL_CA` | CA certificate path for a hosted database |
| `OWNER_SETUP_TOKEN` | One time owner account setup |
| `GEMINI_API_KEY`, `GEMINI_MODEL`, `GEMINI_API_BASE_URL` | Gemini access |
| `GROQ_API_KEY`, `GROQ_CHAT_MODEL`, `GROQ_VISION_MODEL` | Optional backup when Gemini fails (live lookups in chat need Gemini) |
| `AI_IMAGE_STORAGE_DIR` | Where uploaded images are stored |
| `APP_BASE_URL` | Public HTTPS address, used in evidence links |
| `EVIDENCE_SIGNING_KEY` | Signs evidence links (32 characters or more) |
| `WHATSAPP_ACCESS_TOKEN`, `WHATSAPP_PHONE_NUMBER_ID`, `WHATSAPP_API_VERSION` | WhatsApp Cloud API |
| `WHATSAPP_TEMPLATE_NAME`, `WHATSAPP_TEMPLATE_LANGUAGE` | Approved message template |

## Connecting an ESP32 camera

1. Sign in and register the camera under **Cameras & Devices**.
2. Save the device token. Put it, with the device key, in your firmware.
3. Send a multipart `POST` to `/api/device_event.php`.

```bash
curl -X POST https://your-domain/api/device_event.php \
  -H "X-Sentrix-Device-Key: YOUR_DEVICE_KEY" \
  -H "X-Sentrix-Device-Token: YOUR_DEVICE_TOKEN" \
  -H "X-Sentrix-Capture-ID: capture-0001" \
  -F "image=@photo.jpg"
```

Optional fields are `captured_at` (ISO 8601) and `firmware_version`. Reuse the same capture ID when retrying so the image is not processed twice.

## WhatsApp setup

Create an approved template with an image header and four body parameters: event title, severity, property and explanation. Each recipient must add a phone number in E.164 format, opt in and choose a minimum severity in Settings. Delivery receipts and automatic retries are not yet implemented.

## Project structure

```
api/        JSON endpoints (device intake, image analysis, analyst chat, evidence)
assets/     CSS and JavaScript
config/     Database, authentication and example environment file
database/   Schema, migrations, sample data and database notes
lib/        Database helpers and audit log
pages/      Dashboard pages
services/   Gemini, WhatsApp, image storage and notification logic
index.php   Main application entry point
```

## Security notes

* Never commit `.env` or API keys.
* Keep uploaded images outside the public web folder in production.
* Do not import `database/seed.sql` into a production database.

More database detail is in [`database/README.md`](database/README.md).
