# SENTRIX ESP32-CAM firmware

This sketch targets the AI-Thinker ESP32-CAM board and uploads JPEG captures to SENTRIX. The two-board recognition workflow uses `api/face_event.php`; the general scene-analysis endpoint is `api/device_event.php` and requires a client that polls its asynchronous analysis result rather than treating it as a face-match result. The board needs Wi-Fi access to the PHP server and PSRAM is recommended.

## 1. Register the camera

1. Sign in to SENTRIX and open **Cameras & devices**.
2. If you do not have a property yet, open **Properties** and create one first.
3. Return to **Cameras & devices**, select **Add device**, choose the property, and register the camera.
4. Copy the device key and one-time device token from the confirmation panel. The token is not shown again; register a new device if it is lost.

## 2. Configure and upload

1. Install Arduino IDE and the Espressif ESP32 board support package.
2. Open `sentrix_esp32_cam/sentrix_esp32_cam.ino` from the project firmware folder.
3. Copy `sentrix_secrets.example.h` to `sentrix_secrets.h` in the sketch folder and set `WIFI_SSID`, `WIFI_PASSWORD`, `SENTRIX_SERVER_URL`, `SENTRIX_DEVICE_KEY`, and `SENTRIX_DEVICE_TOKEN` in that local header. The real header is ignored by Git; do not add it to source control.
   - `SENTRIX_SERVER_URL` is the server origin, not the endpoint path. For example, use `http://192.168.1.25:8000` for a PHP server running on a computer on the same Wi-Fi network. The sketch adds the path in `SENTRIX_CAPTURE_PATH`, which defaults to `/api/face_event.php`.
   - Keep `/api/face_event.php` for the two-board local face-matching workflow. Use `/api/device_event.php` only when your client implements its asynchronous analysis-status polling.
   - Do not use `localhost` or `127.0.0.1` for the server URL: on the ESP32 those refer to the ESP32 itself.
   - For HTTPS, put the server's trusted root CA certificate in `SENTRIX_ROOT_CA`. HTTPS is rejected if no certificate is configured. Local PHP development servers can use HTTP only on a trusted local network.
4. Choose **AI Thinker ESP32-CAM** in Arduino IDE's board menu. Select the correct serial port and an available partition scheme with enough application space.
5. Connect an FTDI/USB-to-serial adapter using 3.3V logic, connect GPIO0 to GND while uploading, then disconnect GPIO0 from GND and reset the board to run the sketch. Power the camera from a stable 5V supply; the adapter's 3.3V output may not provide enough current.
6. Open Serial Monitor at **115200 baud**. The sketch prints Wi-Fi status, capture results, and the HTTP response for troubleshooting.

## Two-board ToF trigger

The ESP32 DevKit reads a VL53L0X time-of-flight sensor over I2C and sends a trigger to the ESP32-CAM over the same Wi-Fi network. The ESP32-CAM handles capture, flash illumination, upload to SENTRIX, and the existing token-protected MJPEG stream. This is distance-zone detection rather than general-purpose motion tracking.

### Wiring

Connect the VL53L0X `VIN`/`VCC` and `GND` to the DevKit's suitable 3.3V supply and ground, and connect `SDA` to GPIO21 and `SCL` to GPIO22. The SSD1306 OLED shares that I2C bus; set its address to `0x3C` (the VL53L0X normally uses `0x29`). Connect the red LED to GPIO25 and green LED to GPIO26 through current-limiting resistors. Connect an active-high buzzer to GPIO27; use a transistor driver if its current exceeds the ESP32 GPIO rating. Check your module's voltage requirements before wiring. Do not connect these parts to the ESP32-CAM.

### Configure and upload the DevKit

1. Install **Adafruit VL53L0X**, **Adafruit GFX Library**, and **Adafruit SSD1306** through Arduino IDE's Library Manager.
2. Open `sentrix_esp32_devkit/sentrix_esp32_devkit.ino`.
3. Copy `sentrix_secrets.example.h` to `sentrix_secrets.h` in the DevKit sketch folder. Set its Wi-Fi credentials and `CAMERA_COMMAND_TOKEN` in that ignored local header. The DevKit discovers the camera as `sentrix-camera.local`; `CAMERA_CAPTURE_URL` is only a fallback if the router blocks mDNS, and can be set to `http://<camera-address>/capture`.
4. Set the same unique, randomly generated `CAMERA_COMMAND_TOKEN` in both sketches. Do not reuse the SENTRIX device token. Do not publish configured sketches or commit real credentials.
5. Set `TRIGGER_DISTANCE_MM` to the desired detection distance. The default is 1000 mm; `REARM_HYSTERESIS_MM` adds a 150 mm margin so the sensor re-arms only after the target has moved farther away. Two consecutive valid readings are required to trigger and to re-arm.
6. Choose the ESP32 Dev Module board and upload the sketch. Open Serial Monitor at 115200 baud to check sensor, Wi-Fi, and command status. Upload the camera sketch first so it advertises `sentrix-camera.local`; both boards must be on the same Wi-Fi network/subnet. mDNS relies on multicast, which some guest networks or access points block. If discovery fails, allow multicast between the boards or reserve the camera's DHCP address and configure the fallback URL.

When an object enters the configured range, the DevKit turns on red and sends a trigger, retrying the same ID until the camera accepts it. It then polls the camera's authenticated port 80 `/result` endpoint. An unknown result causes up to three additional fresh captures (four attempts total for that ToF trigger); intermediate unknowns are not recorded as events and do not create alerts. A match at any attempt turns on green. Only after the fourth attempt remains unknown does SENTRIX record the unknown-face event/alert and the DevKit sound the buzzer. After a match, the DevKit waits for the target to leave the re-arm range before accepting another ToF trigger. The OLED displays the current state. The camera's `/capture` and `/result` endpoints use the shared command token; the MJPEG stream remains on port 81. Keep these services on a trusted LAN and do not forward either port to the public internet.

The green indicator means only that the local matcher found a template above its configured threshold. It is not proof of identity; keep manual verification and do not use face matching as the sole control for a physical lock.

The onboard flash LED on GPIO4 lights for 150 ms before each capture. It draws extra current, so power the ESP32-CAM from a stable 5V supply; GPIO4 is also used by the microSD slot. Each upload includes the image hash, a random nonce, and an HMAC signature in addition to the device key/token and capture ID. The server verifies the signature and rejects a reused nonce. Retries reuse a deterministic capture ID for that trigger and attempt, while each HTTP retry gets a fresh nonce/signature. The default face endpoint matches locally and does not send or retain the captured image. Streaming is direct from the camera to the browser, so both must be reachable on the same local network. The dashboard retries interrupted streams and preserves the stream token on manual refresh; firmware streams at a lower bitrate to reduce Wi-Fi load. A remotely hosted dashboard needs a VPN or secure streaming relay.

## 3. Make the PHP server reachable

Start the PHP server bound to the computer's network interfaces:

```powershell
$env:Path += ";C:\xampp\php"
php -S 0.0.0.0:8000 -t public public/router.php
```

Find that computer's LAN IPv4 address with `ipconfig`, use it in `SENTRIX_SERVER_URL`, and allow inbound TCP port 8000 through the computer's firewall only on the trusted local network. Keep the server off the public internet. The PHP server, MySQL, and background worker (`php bin\worker.php`) must remain running. For face matching, also start the local Python service as described in the project README; it must listen only on `127.0.0.1`.

## Credentials and safety

Device tokens are secrets. Do not publish a configured sketch, commit local `sentrix_secrets.h` files, or expose the development PHP server directly to the internet. Use HTTPS with a trusted CA for deployments outside a trusted local network. If a Wi-Fi, device, or camera-command credential has been exposed, rotate it; changing source files alone does not invalidate credentials already provisioned on a device.
