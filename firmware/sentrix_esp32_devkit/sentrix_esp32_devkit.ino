#include <WiFi.h>
#include <ESPmDNS.h>
#include <HTTPClient.h>
#include <Wire.h>
#include <Adafruit_VL53L0X.h>
#include <Adafruit_GFX.h>
#include <Adafruit_SSD1306.h>
#include "esp_system.h"
#include "sentrix_secrets.h"
 
static const uint8_t I2C_SDA_PIN = 21;
static const uint8_t I2C_SCL_PIN = 22;
static const uint8_t RED_LED_PIN = 25;
static const uint8_t GREEN_LED_PIN = 26;
static const uint8_t BUZZER_PIN = 27;
static const uint8_t OLED_I2C_ADDRESS = 0x3C;
static const uint16_t TRIGGER_DISTANCE_MM = 1000;
static const uint16_t REARM_HYSTERESIS_MM = 150;
static const uint8_t REQUIRED_CONSECUTIVE_READINGS = 2;
static const uint8_t MAX_FACE_RECOGNITION_ATTEMPTS = 4;
static const char *CAMERA_MDNS_HOSTNAME = "sentrix-camera";
static const unsigned long SENSOR_POLL_INTERVAL_MS = 100;
static const unsigned long WIFI_RETRY_INTERVAL_MS = 10000;
static const unsigned long CAMERA_MDNS_RETRY_INTERVAL_MS = 5000;
static const unsigned long CAMERA_MDNS_REFRESH_INTERVAL_MS = 30000;
static const unsigned long TRIGGER_RETRY_INTERVAL_MS = 2000;
static const unsigned long RESULT_POLL_INTERVAL_MS = 500;
static const unsigned long RESULT_TIMEOUT_MS = 150000;
static const unsigned long UNKNOWN_BUZZER_DURATION_MS = 1500;

static Adafruit_VL53L0X tofSensor;
static Adafruit_SSD1306 display(128, 64, &Wire, -1);
static bool displayAvailable = false;
static bool armed = true;
static uint8_t inRangeReadings = 0;
static uint8_t outOfRangeReadings = 0;
static unsigned long lastSensorPollMs = 0;
static unsigned long lastWifiAttemptMs = 0;
static unsigned long lastTriggerAttemptMs = 0;
static unsigned long lastResultPollMs = 0;
static unsigned long resultStartedAtMs = 0;
static unsigned long buzzerStopAtMs = 0;
static bool triggerPending = false;
static bool resultPending = false;
static bool cameraMdnsStarted = false;
static bool cameraAddressResolved = false;
static uint8_t faceRecognitionAttempt = 1;
static char pendingTriggerId[24] = {};
static char activeTriggerId[sizeof(pendingTriggerId)] = {};
static unsigned long lastCameraMdnsAttemptMs = 0;
static String cameraBaseUrl;
static String cameraFallbackBaseUrl;

static String makeCameraBaseUrl(const char *captureUrl)
{
    String url = captureUrl;
    const String capturePath = "/capture";
    if (!url.endsWith(capturePath)) {
        return "";
    }

    url.remove(url.length() - capturePath.length());
    return url;
}

static void invalidateCameraAddress()
{
    cameraAddressResolved = false;
    cameraBaseUrl = cameraFallbackBaseUrl;
}

static void startCameraMdns()
{
    if (cameraMdnsStarted) {
        MDNS.end();
    }

    cameraMdnsStarted = MDNS.begin("sentrix-devkit");
    cameraAddressResolved = false;
    lastCameraMdnsAttemptMs = millis() - CAMERA_MDNS_RETRY_INTERVAL_MS;
    cameraBaseUrl = cameraFallbackBaseUrl;
    if (!cameraMdnsStarted) {
        Serial.println("Could not start mDNS; using CAMERA_CAPTURE_URL fallback.");
    }
}

static bool resolveCameraBaseUrl()
{
    if (WiFi.status() != WL_CONNECTED) {
        return false;
    }

    const unsigned long now = millis();
    if (cameraAddressResolved
        && now - lastCameraMdnsAttemptMs < CAMERA_MDNS_REFRESH_INTERVAL_MS) {
        return true;
    }
    if (now - lastCameraMdnsAttemptMs < CAMERA_MDNS_RETRY_INTERVAL_MS) {
        return cameraBaseUrl.length() > 0;
    }

    lastCameraMdnsAttemptMs = now;
    if (cameraMdnsStarted) {
        const IPAddress address = MDNS.queryHost(CAMERA_MDNS_HOSTNAME, 1500);
        if (address != IPAddress(0, 0, 0, 0)) {
            cameraBaseUrl = "http://" + address.toString();
            cameraAddressResolved = true;
            Serial.printf("Resolved camera mDNS to %s.\n", address.toString().c_str());
            return true;
        }
    }

    cameraAddressResolved = false;
    cameraBaseUrl = cameraFallbackBaseUrl;
    if (cameraBaseUrl.length() == 0) {
        Serial.printf("Could not resolve %s.local over mDNS.\n", CAMERA_MDNS_HOSTNAME);
        return false;
    }
    Serial.println("Camera mDNS unavailable; using CAMERA_CAPTURE_URL fallback.");
    return true;
}

static void displayStatus(const char *heading, const char *message)
{
    if (!displayAvailable) {
        return;
    }

    display.clearDisplay();
    display.setTextColor(SSD1306_WHITE);
    display.setTextSize(2);
    display.setCursor(0, 0);
    display.println(heading);
    display.setTextSize(1);
    display.println();
    display.println(message);
    display.display();
}

static void showReadyStatus()
{
    digitalWrite(RED_LED_PIN, LOW);
    digitalWrite(GREEN_LED_PIN, LOW);
    digitalWrite(BUZZER_PIN, LOW);
    buzzerStopAtMs = 0;
    displayStatus("SENTRIX", "Ready - approach sensor");
}

static void showScanningStatus()
{
    digitalWrite(RED_LED_PIN, HIGH);
    digitalWrite(GREEN_LED_PIN, LOW);
    digitalWrite(BUZZER_PIN, LOW);
    buzzerStopAtMs = 0;
    displayStatus("STOP", "Scanning face...");
}

static void showRetryStatus()
{
    digitalWrite(RED_LED_PIN, HIGH);
    digitalWrite(GREEN_LED_PIN, LOW);
    digitalWrite(BUZZER_PIN, LOW);
    buzzerStopAtMs = 0;
    if (displayAvailable) {
        char message[24];
        snprintf(message, sizeof(message), "Face scan %u of %u",
                 faceRecognitionAttempt, MAX_FACE_RECOGNITION_ATTEMPTS);
        displayStatus("RETRY", message);
    }
}

static void showRecognizedStatus()
{
    digitalWrite(RED_LED_PIN, LOW);
    digitalWrite(GREEN_LED_PIN, HIGH);
    digitalWrite(BUZZER_PIN, LOW);
    buzzerStopAtMs = 0;
    displayStatus("RECOGNIZED", "Verify before entry");
}

static void showUnknownStatus()
{
    digitalWrite(RED_LED_PIN, HIGH);
    digitalWrite(GREEN_LED_PIN, LOW);
    digitalWrite(BUZZER_PIN, HIGH);
    buzzerStopAtMs = millis() + UNKNOWN_BUZZER_DURATION_MS;
    displayStatus("UNKNOWN", "Manual check required");
}

static void showScanErrorStatus()
{
    digitalWrite(RED_LED_PIN, HIGH);
    digitalWrite(GREEN_LED_PIN, LOW);
    digitalWrite(BUZZER_PIN, LOW);
    buzzerStopAtMs = 0;
    displayStatus("SCAN ERROR", "Check camera/server");
}

static void updateBuzzer()
{
    if (buzzerStopAtMs != 0
        && static_cast<long>(millis() - buzzerStopAtMs) >= 0) {
        digitalWrite(BUZZER_PIN, LOW);
        buzzerStopAtMs = 0;
    }
}

static bool connectToWifi()
{
    if (WiFi.status() == WL_CONNECTED) {
        return true;
    }

    WiFi.mode(WIFI_STA);
    WiFi.begin(WIFI_SSID, WIFI_PASSWORD);
    Serial.print("Connecting to Wi-Fi");

    const unsigned long startedAt = millis();
    while (WiFi.status() != WL_CONNECTED && millis() - startedAt < 30000) {
        delay(250);
        Serial.print('.');
    }
    Serial.println();

    if (WiFi.status() != WL_CONNECTED) {
        Serial.println("Wi-Fi connection timed out; will retry.");
        return false;
    }

    Serial.print("Connected. DevKit address: ");
    Serial.println(WiFi.localIP());
    startCameraMdns();
    return true;
}

static void createTriggerId()
{
    faceRecognitionAttempt = 1;
    snprintf(pendingTriggerId, sizeof(pendingTriggerId), "%08lx%08lx",
             static_cast<unsigned long>(millis()),
             static_cast<unsigned long>(esp_random()));
    triggerPending = true;
    showScanningStatus();
    Serial.printf("Object entered range; trigger %s queued.\n", pendingTriggerId);
}

static void queueNextRecognitionAttempt()
{
    ++faceRecognitionAttempt;
    snprintf(pendingTriggerId, sizeof(pendingTriggerId), "%08lx%08lx",
             static_cast<unsigned long>(millis()),
             static_cast<unsigned long>(esp_random()));
    triggerPending = true;
    resultPending = false;
    lastTriggerAttemptMs = millis() - TRIGGER_RETRY_INTERVAL_MS;
    showRetryStatus();
    Serial.printf("Face was not recognized; queueing attempt %u of %u with trigger %s.\n",
                  faceRecognitionAttempt, MAX_FACE_RECOGNITION_ATTEMPTS, pendingTriggerId);
}

static void pollSensor()
{
    VL53L0X_RangingMeasurementData_t measurement = {};
    tofSensor.rangingTest(&measurement, false);
    if (measurement.RangeStatus != 0) {
        return;
    }

    const uint16_t distanceMm = measurement.RangeMilliMeter;
    if (armed) {
        outOfRangeReadings = 0;
        if (distanceMm <= TRIGGER_DISTANCE_MM) {
            if (inRangeReadings < REQUIRED_CONSECUTIVE_READINGS) {
                ++inRangeReadings;
            }
            if (inRangeReadings >= REQUIRED_CONSECUTIVE_READINGS) {
                armed = false;
                inRangeReadings = 0;
                if (!triggerPending && !resultPending) {
                    createTriggerId();
                }
            }
        } else {
            inRangeReadings = 0;
        }
        return;
    }

    inRangeReadings = 0;
    if (distanceMm >= TRIGGER_DISTANCE_MM + REARM_HYSTERESIS_MM) {
        if (outOfRangeReadings < REQUIRED_CONSECUTIVE_READINGS) {
            ++outOfRangeReadings;
        }
        if (outOfRangeReadings >= REQUIRED_CONSECUTIVE_READINGS) {
            armed = true;
            outOfRangeReadings = 0;
            Serial.println("Target left the zone; sensor re-armed.");
            if (!triggerPending && !resultPending) {
                showReadyStatus();
            }
        }
    } else {
        outOfRangeReadings = 0;
    }
}

static void sendCaptureTrigger()
{
    if (!triggerPending || WiFi.status() != WL_CONNECTED
        || millis() - lastTriggerAttemptMs < TRIGGER_RETRY_INTERVAL_MS) {
        return;
    }
    lastTriggerAttemptMs = millis();

    if (!resolveCameraBaseUrl()) {
        return;
    }

    HTTPClient http;
    http.setConnectTimeout(3000);
    http.setTimeout(5000);
    if (!http.begin(cameraBaseUrl + "/capture")) {
        Serial.println("Could not initialize the camera command request.");
        return;
    }

    http.addHeader("X-Sentrix-Camera-Token", CAMERA_COMMAND_TOKEN);
    http.addHeader("X-Sentrix-Trigger-ID", pendingTriggerId);
    http.addHeader("X-Sentrix-Recognition-Attempt", String(faceRecognitionAttempt));
    const int statusCode = http.POST("");
    if (statusCode >= 200 && statusCode < 300) {
        Serial.printf("Camera accepted trigger %s (HTTP %d).\n",
                      pendingTriggerId, statusCode);
        snprintf(activeTriggerId, sizeof(activeTriggerId), "%s", pendingTriggerId);
        resultStartedAtMs = millis();
        lastResultPollMs = 0;
        resultPending = true;
        triggerPending = false;
    } else if (statusCode < 0) {
        invalidateCameraAddress();
        Serial.printf("Camera connection failed (%d: %s); will retry.\n",
                      statusCode, http.errorToString(statusCode).c_str());
    } else {
        Serial.printf("Camera trigger request returned HTTP %d; will retry.\n", statusCode);
    }
    http.end();
}

static void pollCameraResult()
{
    const unsigned long now = millis();
    if (!resultPending
        || WiFi.status() != WL_CONNECTED
        || now - lastResultPollMs < RESULT_POLL_INTERVAL_MS) {
        return;
    }

    lastResultPollMs = now;
    if (now - resultStartedAtMs >= RESULT_TIMEOUT_MS) {
        resultPending = false;
        Serial.println("Camera result timed out.");
        showScanErrorStatus();
        return;
    }

    if (!resolveCameraBaseUrl()) {
        return;
    }

    HTTPClient http;
    http.setConnectTimeout(2000);
    http.setTimeout(3000);
    const String url = cameraBaseUrl + "/result?trigger_id=" + String(activeTriggerId);
    if (!http.begin(url)) {
        return;
    }

    http.addHeader("X-Sentrix-Camera-Token", CAMERA_COMMAND_TOKEN);
    const int statusCode = http.GET();
    if (statusCode == 200) {
        const String response = http.getString();
        if (response.indexOf("\"status\":\"recognized\"") >= 0) {
            resultPending = false;
            Serial.println("Face recognized by local matcher.");
            showRecognizedStatus();
        } else if (response.indexOf("\"status\":\"unknown\"") >= 0) {
            if (faceRecognitionAttempt < MAX_FACE_RECOGNITION_ATTEMPTS) {
                queueNextRecognitionAttempt();
            } else {
                resultPending = false;
                Serial.println("Face was not recognized after all attempts; check the alert dashboard.");
                showUnknownStatus();
            }
        } else {
            resultPending = false;
            Serial.println("Camera returned an invalid face result.");
            showScanErrorStatus();
        }
    } else if (statusCode != 202 && statusCode > 0) {
        Serial.printf("Camera result request returned HTTP %d.\n", statusCode);
    } else if (statusCode < 0) {
        invalidateCameraAddress();
    }
    http.end();
}

void setup()
{
    Serial.begin(115200);
    delay(500);
    Serial.println("\nSENTRIX ESP32 DevKit sensor controller starting.");

    if (strcmp(CAMERA_COMMAND_TOKEN, "SET_A_LONG_RANDOM_SHARED_TOKEN") == 0) {
        Serial.println("Set the same unique CAMERA_COMMAND_TOKEN on both ESP32 boards.");
        while (true) {
            delay(1000);
        }
    }

    pinMode(RED_LED_PIN, OUTPUT);
    pinMode(GREEN_LED_PIN, OUTPUT);
    pinMode(BUZZER_PIN, OUTPUT);
    showReadyStatus();

    Wire.begin(I2C_SDA_PIN, I2C_SCL_PIN);
    if (!tofSensor.begin()) {
        Serial.println("VL53L0X not found; check I2C wiring and power.");
        while (true) {
            delay(1000);
        }
    }
    displayAvailable = display.begin(SSD1306_SWITCHCAPVCC, OLED_I2C_ADDRESS);
    if (!displayAvailable) {
        Serial.println("SSD1306 display not found at I2C address 0x3C; continuing without OLED.");
    } else {
        showReadyStatus();
    }

    cameraFallbackBaseUrl = makeCameraBaseUrl(CAMERA_CAPTURE_URL);
    if (cameraFallbackBaseUrl.length() == 0) {
        Serial.println("CAMERA_CAPTURE_URL fallback must end with /capture.");
    }
    cameraBaseUrl = cameraFallbackBaseUrl;

    connectToWifi();
    lastWifiAttemptMs = millis();
    Serial.printf("VL53L0X ready; triggering at %u mm and re-arming at %u mm.\n",
                  TRIGGER_DISTANCE_MM,
                  TRIGGER_DISTANCE_MM + REARM_HYSTERESIS_MM);
}

void loop()
{
    const unsigned long now = millis();
    if (now - lastSensorPollMs >= SENSOR_POLL_INTERVAL_MS) {
        lastSensorPollMs = now;
        pollSensor();
    }

    if (WiFi.status() != WL_CONNECTED
        && now - lastWifiAttemptMs >= WIFI_RETRY_INTERVAL_MS) {
        lastWifiAttemptMs = now;
        connectToWifi();
    }

    sendCaptureTrigger();
    pollCameraResult();
    updateBuzzer();
    delay(5);
}
