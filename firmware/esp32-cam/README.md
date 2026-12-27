# SENTRIX ESP32-CAM integration

This example sends authenticated heartbeats and JPEG snapshots to SENTRIX. HTTPS is supported for deployments; HTTP is allowed only for a private IPv4 address on a trusted LAN. Uploads are periodic image snapshots, not a continuous video stream. It does not claim that a camera is connected until SENTRIX receives and authenticates a request.

## Requirements and board configuration

- Arduino IDE with Espressif ESP32 board support.
- `esp_camera` from the Espressif ESP32 Arduino core, plus `WiFi`, `HTTPClient` and `WiFiClientSecure`.
- An ESP32-CAM board and a compatible power supply.
- A PIR sensor only if motion-triggered capture is required. The firmware defaults motion sensing to disabled and does not assume a sensor is installed.

The supplied pin map in `sentrix_config.example.h` is a common AI Thinker ESP32-CAM mapping, not a detection of your board. Confirm the exact board variant and camera wiring before flashing. Change `SENTRIX_MOTION_PIN` only after connecting and verifying an external PIR sensor.

## Provision and configure

1. In SENTRIX, open **Cameras & Devices**, register a camera and assign it to the correct property.
2. Save the generated Device ID and one-time token. Rotate the token from the device row if it is lost.
3. Copy `sentrix_config.example.h` to `sentrix_config.h` in this directory. The private file is ignored by Git and denied by the included Apache rule.
4. Fill in the Wi-Fi SSID/password, the SENTRIX base URL (origin only, without `/api`), and the generated Device ID/token. For HTTPS, configure the trusted TLS root CA. For local development only, HTTP may use a private LAN IPv4 origin such as `http://192.168.1.25:8000`; leave the CA empty in that case.
5. Verify the camera pin map and optional motion-pin wiring. Do not copy real credentials into the example file.
6. Select the matching ESP32 board in Arduino IDE, compile, and upload `esp32-cam.ino`.
7. Open Serial Monitor at 115200 baud. The firmware reports Wi-Fi, heartbeat and image HTTP response codes. A successful heartbeat appears in Cameras & Devices.

The API base URL should look like `https://sentrix.example.com` or, for trusted-LAN development, `http://192.168.1.25:8000`; the firmware adds `/api/device_heartbeat.php` and `/api/device_event.php`. HTTP sends authentication headers without encryption, so use it only on a trusted private network and never expose the development server to the internet. The server validates device timestamps within five minutes, so the firmware synchronizes its clock before requests.

## Request behavior

- Heartbeat: every 60 seconds, including firmware version and Wi-Fi RSSI.
- Motion capture: only when `SENTRIX_MOTION_PIN` is configured; rising edges are debounced.
- Each HTTP request uses the Device ID/token, current Unix timestamp, and a fresh random nonce.
- Upload retries reuse a capture ID but generate a new request nonce, allowing server-side duplicate-event protection after a lost response.
- Retries are bounded to three attempts; HTTP response codes and response messages are printed without logging credentials.
- TLS certificate validation uses `SENTRIX_ROOT_CA`. Do not replace it with an insecure TLS mode.

Sensor readings are optional, are sent only when physically available, and are not treated as verified security evidence.
