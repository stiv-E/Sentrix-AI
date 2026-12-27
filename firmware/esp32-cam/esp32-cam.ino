#include <Arduino.h>
#include <HTTPClient.h>
#include <WiFi.h>
#include <WiFiClientSecure.h>
#include <esp_camera.h>
#include <time.h>
#include <limits.h>

#include "sentrix_config.h"

static const char *FIRMWARE_VERSION = "sentrix-esp32cam-1.0.0";
static const uint32_t HEARTBEAT_INTERVAL_MS = 60000;
static const uint32_t MOTION_COOLDOWN_MS = 5000;
static const uint8_t REQUEST_ATTEMPTS = 3;

uint32_t lastHeartbeatMs = 0;
uint32_t lastMotionMs = 0;
bool previousMotionState = false;

String sentrixBaseUrl()
{
    String base = SENTRIX_API_BASE_URL;
    while (base.endsWith("/")) {
        base.remove(base.length() - 1);
    }
    return base;
}

String utcTimestamp()
{
    time_t now = time(nullptr);
    struct tm timeInfo;
    gmtime_r(&now, &timeInfo);
    char buffer[25];
    strftime(buffer, sizeof(buffer), "%Y-%m-%dT%H:%M:%SZ", &timeInfo);
    return String(buffer);
}

String newNonce()
{
    char nonce[33];
    for (size_t i = 0; i < 16; ++i) {
        snprintf(nonce + (i * 2), 3, "%02x", static_cast<unsigned int>(esp_random() & 0xff));
    }
    nonce[32] = '\0';
    return String(nonce);
}

bool isConfiguredValue(const char *value, const char *placeholder)
{
    return value != nullptr
        && value[0] != '\0'
        && strcmp(value, placeholder) != 0;
}

bool hasTrustedRootCa()
{
    return strstr(SENTRIX_ROOT_CA, "-----BEGIN CERTIFICATE-----") != nullptr
        && strstr(SENTRIX_ROOT_CA, "-----END CERTIFICATE-----") != nullptr
        && strstr(SENTRIX_ROOT_CA, "YOUR_CA_CERTIFICATE") == nullptr
        && strstr(SENTRIX_ROOT_CA, "PASTE_YOUR_SERVER_ROOT_CA_HERE") == nullptr;
}

bool isPrivateIpv4Host(const String &host)
{
    uint16_t octets[4] = {};
    uint8_t octetIndex = 0;
    bool hasDigit = false;
    uint16_t current = 0;

    for (size_t index = 0; index <= host.length(); ++index) {
        const char character = index == host.length() ? '.' : host[index];
        if (character == '.') {
            if (!hasDigit || octetIndex >= 4) {
                return false;
            }
            octets[octetIndex++] = current;
            current = 0;
            hasDigit = false;
            continue;
        }
        if (character < '0' || character > '9') {
            return false;
        }
        current = static_cast<uint16_t>(current * 10 + character - '0');
        if (current > 255) {
            return false;
        }
        hasDigit = true;
    }

    return octetIndex == 4
        && (octets[0] == 10
            || (octets[0] == 172 && octets[1] >= 16 && octets[1] <= 31)
            || (octets[0] == 192 && octets[1] == 168));
}

bool isPrivateLanHttpUrl()
{
    String url = SENTRIX_API_BASE_URL;
    if (!url.startsWith("http://")) {
        return false;
    }
    while (url.endsWith("/")) {
        url.remove(url.length() - 1);
    }

    String authority = url.substring(7);
    if (
        authority.length() == 0
        || authority.indexOf('/') >= 0
        || authority.indexOf('@') >= 0
        || authority.indexOf('?') >= 0
        || authority.indexOf('#') >= 0
    ) {
        return false;
    }

    const int colon = authority.indexOf(':');
    String host = authority;
    if (colon >= 0) {
        if (authority.indexOf(':', colon + 1) >= 0) {
            return false;
        }
        const String port = authority.substring(colon + 1);
        if (port.length() == 0) {
            return false;
        }
        uint32_t portNumber = 0;
        for (size_t index = 0; index < port.length(); ++index) {
            const char character = port[index];
            if (character < '0' || character > '9') {
                return false;
            }
            portNumber = portNumber * 10 + character - '0';
            if (portNumber > 65535) {
                return false;
            }
        }
        if (portNumber == 0) {
            return false;
        }
        host = authority.substring(0, colon);
    }

    return isPrivateIpv4Host(host);
}

bool isHttpsBaseUrl()
{
    String url = SENTRIX_API_BASE_URL;
    if (!url.startsWith("https://")) {
        return false;
    }
    while (url.endsWith("/")) {
        url.remove(url.length() - 1);
    }
    const String authority = url.substring(8);
    return authority.length() > 0
        && authority.indexOf('/') < 0
        && authority.indexOf('@') < 0
        && authority.indexOf('?') < 0
        && authority.indexOf('#') < 0
        && authority.indexOf(' ') < 0;
}

bool validPrivateConfiguration()
{
    const bool validTransport = isPrivateLanHttpUrl()
        || (isHttpsBaseUrl() && hasTrustedRootCa());
    return isConfiguredValue(SENTRIX_WIFI_SSID, "YOUR_WIFI_SSID")
        && isConfiguredValue(SENTRIX_WIFI_PASSWORD, "YOUR_WIFI_PASSWORD")
        && isConfiguredValue(SENTRIX_DEVICE_ID, "YOUR_DEVICE_ID")
        && isConfiguredValue(SENTRIX_DEVICE_TOKEN, "YOUR_DEVICE_TOKEN")
        && validTransport;
}

void printConfigurationErrors()
{
    if (!isConfiguredValue(SENTRIX_WIFI_SSID, "YOUR_WIFI_SSID")) {
        Serial.println("Set SENTRIX_WIFI_SSID in sentrix_config.h.");
    }
    if (!isConfiguredValue(SENTRIX_WIFI_PASSWORD, "YOUR_WIFI_PASSWORD")) {
        Serial.println("Set SENTRIX_WIFI_PASSWORD in sentrix_config.h.");
    }
    if (!isConfiguredValue(SENTRIX_DEVICE_ID, "YOUR_DEVICE_ID")) {
        Serial.println("Set SENTRIX_DEVICE_ID in sentrix_config.h.");
    }
    if (!isConfiguredValue(SENTRIX_DEVICE_TOKEN, "YOUR_DEVICE_TOKEN")) {
        Serial.println("Set SENTRIX_DEVICE_TOKEN in sentrix_config.h.");
    }
    if (!isPrivateLanHttpUrl() && !isHttpsBaseUrl()) {
        Serial.println("Use HTTPS, or HTTP with a private LAN IPv4 origin such as http://192.168.1.25:8000.");
    } else if (isHttpsBaseUrl() && !hasTrustedRootCa()) {
        Serial.println("Set SENTRIX_ROOT_CA to the trusted PEM CA certificate for the HTTPS server.");
    }
}

bool beginSentrixRequest(
    HTTPClient &http,
    WiFiClient &plainClient,
    WiFiClientSecure &tlsClient,
    const String &url
)
{
    if (url.startsWith("https://")) {
        tlsClient.setCACert(SENTRIX_ROOT_CA);
        return http.begin(tlsClient, url);
    }
    return http.begin(plainClient, url);
}

bool connectWifi()
{
    if (WiFi.status() == WL_CONNECTED) {
        return true;
    }

    Serial.println("Connecting to configured Wi-Fi network...");
    WiFi.mode(WIFI_STA);
    WiFi.setSleep(false);
    WiFi.begin(SENTRIX_WIFI_SSID, SENTRIX_WIFI_PASSWORD);
    const uint32_t startedAt = millis();
    while (WiFi.status() != WL_CONNECTED && millis() - startedAt < 20000) {
        delay(400);
        Serial.print(".");
    }
    Serial.println();
    if (WiFi.status() != WL_CONNECTED) {
        Serial.println("Wi-Fi connection failed; will retry.");
        return false;
    }

    Serial.println("Wi-Fi connected.");
    configTime(0, 0, "pool.ntp.org", "time.nist.gov");
    const uint32_t clockStartedAt = millis();
    while (time(nullptr) < 1700000000 && millis() - clockStartedAt < 20000) {
        delay(250);
    }
    if (time(nullptr) < 1700000000) {
        Serial.println("Clock synchronization failed; HTTPS requests will wait for a valid clock.");
        return false;
    }
    return true;
}

camera_config_t cameraConfiguration()
{
    camera_config_t cameraConfig = {};
    cameraConfig.ledc_channel = LEDC_CHANNEL_0;
    cameraConfig.ledc_timer = LEDC_TIMER_0;
    cameraConfig.pin_d0 = SENTRIX_CAM_PIN_Y2;
    cameraConfig.pin_d1 = SENTRIX_CAM_PIN_Y3;
    cameraConfig.pin_d2 = SENTRIX_CAM_PIN_Y4;
    cameraConfig.pin_d3 = SENTRIX_CAM_PIN_Y5;
    cameraConfig.pin_d4 = SENTRIX_CAM_PIN_Y6;
    cameraConfig.pin_d5 = SENTRIX_CAM_PIN_Y7;
    cameraConfig.pin_d6 = SENTRIX_CAM_PIN_Y8;
    cameraConfig.pin_d7 = SENTRIX_CAM_PIN_Y9;
    cameraConfig.pin_xclk = SENTRIX_CAM_PIN_XCLK;
    cameraConfig.pin_pclk = SENTRIX_CAM_PIN_PCLK;
    cameraConfig.pin_vsync = SENTRIX_CAM_PIN_VSYNC;
    cameraConfig.pin_href = SENTRIX_CAM_PIN_HREF;
    cameraConfig.pin_sccb_sda = SENTRIX_CAM_PIN_SIOD;
    cameraConfig.pin_sccb_scl = SENTRIX_CAM_PIN_SIOC;
    cameraConfig.pin_pwdn = SENTRIX_CAM_PIN_PWDN;
    cameraConfig.pin_reset = SENTRIX_CAM_PIN_RESET;
    cameraConfig.xclk_freq_hz = 20000000;
    cameraConfig.pixel_format = PIXFORMAT_JPEG;
    cameraConfig.frame_size = FRAMESIZE_SVGA;
    cameraConfig.jpeg_quality = 12;
    cameraConfig.fb_count = 1;
    cameraConfig.grab_mode = CAMERA_GRAB_LATEST;
    cameraConfig.fb_location = CAMERA_FB_IN_PSRAM;
    return cameraConfig;
}

bool initializeCamera()
{
    camera_config_t config = cameraConfiguration();
    esp_err_t result = esp_camera_init(&config);
    if (result != ESP_OK) {
        Serial.printf("Camera initialization failed: 0x%x\n", result);
        return false;
    }
    return true;
}

void addAuthenticationHeaders(HTTPClient &http, const String &captureId = "")
{
    http.addHeader("X-Sentrix-Device-ID", SENTRIX_DEVICE_ID);
    http.addHeader("X-Sentrix-Device-Token", SENTRIX_DEVICE_TOKEN);
    http.addHeader("X-Sentrix-Timestamp", String(static_cast<uint32_t>(time(nullptr))));
    http.addHeader("X-Sentrix-Nonce", newNonce());
    if (captureId.length() > 0) {
        http.addHeader("X-Sentrix-Capture-ID", captureId);
    }
}

int sendHeartbeat()
{
    WiFiClient plainClient;
    WiFiClientSecure tls;
    HTTPClient http;
    const String url = sentrixBaseUrl() + "/api/device_heartbeat.php";
    if (!beginSentrixRequest(http, plainClient, tls, url)) {
        Serial.println("Heartbeat request could not be initialized.");
        return -1;
    }
    http.addHeader("Content-Type", "application/json");
    addAuthenticationHeaders(http);
    String payload = "{\"firmware_version\":\"" + String(FIRMWARE_VERSION)
        + "\",\"reported_at\":\"" + utcTimestamp()
        + "\",\"sensor_readings\":{\"wifi_rssi_dbm\":" + String(WiFi.RSSI()) + "}}";
    const int status = http.POST(payload);
    Serial.printf("Heartbeat HTTP status: %d\n", status);
    if (status > 0) {
        Serial.println(http.getString());
    }
    http.end();
    return status;
}

class MultipartStream : public Stream
{
public:
    MultipartStream(const String &prefix, camera_fb_t *frame, const String &suffix)
        : prefix_(prefix), frame_(frame), suffix_(suffix),
          totalLength_(prefix.length() + (frame == nullptr ? 0 : frame->len) + suffix.length())
    {
    }

    int available() override
    {
        const size_t remaining = totalLength_ - position_;
        return remaining > static_cast<size_t>(INT_MAX) ? INT_MAX : static_cast<int>(remaining);
    }

    int read() override
    {
        if (position_ >= totalLength_) {
            return -1;
        }
        const size_t prefixLength = prefix_.length();
        const size_t frameLength = frame_ == nullptr ? 0 : frame_->len;
        uint8_t value;
        if (position_ < prefixLength) {
            value = static_cast<uint8_t>(prefix_[position_]);
        } else if (position_ < prefixLength + frameLength) {
            value = frame_->buf[position_ - prefixLength];
        } else {
            value = static_cast<uint8_t>(suffix_[position_ - prefixLength - frameLength]);
        }
        ++position_;
        return value;
    }

    int peek() override
    {
        const size_t savedPosition = position_;
        const int value = read();
        position_ = savedPosition;
        return value;
    }

    void flush() override {}
    size_t write(uint8_t) override { return 0; }
    size_t totalLength() const { return totalLength_; }

private:
    String prefix_;
    camera_fb_t *frame_;
    String suffix_;
    size_t totalLength_;
    size_t position_ = 0;
};

int uploadFrame(camera_fb_t *frame, const String &captureId)
{
    if (frame == nullptr || frame->format != PIXFORMAT_JPEG) {
        Serial.println("Camera did not provide a JPEG frame.");
        return -1;
    }
    const String boundary = "SentrixBoundary" + String(esp_random(), HEX);
    const String capturedAt = utcTimestamp();
    const String prefix =
        "--" + boundary + "\r\n"
        "Content-Disposition: form-data; name=\"firmware_version\"\r\n\r\n"
        + String(FIRMWARE_VERSION) + "\r\n"
        "--" + boundary + "\r\n"
        "Content-Disposition: form-data; name=\"captured_at\"\r\n\r\n"
        + capturedAt + "\r\n"
        "--" + boundary + "\r\n"
        "Content-Disposition: form-data; name=\"event_type\"\r\n\r\n"
        "motion_detected\r\n"
        "--" + boundary + "\r\n"
        "Content-Disposition: form-data; name=\"sensor_readings\"\r\n\r\n"
        "{\"wifi_rssi_dbm\":" + String(WiFi.RSSI()) + "}\r\n"
        "--" + boundary + "\r\n"
        "Content-Disposition: form-data; name=\"image\"; filename=\"capture.jpg\"\r\n"
        "Content-Type: image/jpeg\r\n\r\n";
    const String suffix = "\r\n--" + boundary + "--\r\n";

    int lastStatus = -1;
    for (uint8_t attempt = 1; attempt <= REQUEST_ATTEMPTS; ++attempt) {
        if (!connectWifi()) {
            lastStatus = -1;
            continue;
        }
        WiFiClient plainClient;
        WiFiClientSecure tls;
        HTTPClient http;
        const String url = sentrixBaseUrl() + "/api/device_event.php";
        if (!beginSentrixRequest(http, plainClient, tls, url)) {
            lastStatus = -1;
            Serial.println("Image request could not be initialized.");
            continue;
        }
        http.addHeader("Content-Type", "multipart/form-data; boundary=" + boundary);
        addAuthenticationHeaders(http, captureId);
        MultipartStream body(prefix, frame, suffix);
        lastStatus = http.sendRequest("POST", &body, body.totalLength());
        Serial.printf("Image attempt %u HTTP status: %d\n", attempt, lastStatus);
        if (lastStatus > 0) {
            Serial.println(http.getString());
        }
        http.end();
        if (lastStatus >= 200 && lastStatus < 300) {
            return lastStatus;
        }
        if (lastStatus >= 400 && lastStatus < 500 && lastStatus != 429) {
            break;
        }
        delay(1000 * attempt);
    }
    return lastStatus;
}

void captureAndSend()
{
    camera_fb_t *frame = esp_camera_fb_get();
    if (frame == nullptr) {
        Serial.println("Camera capture failed.");
        return;
    }

    String captureId = String(static_cast<uint32_t>(time(nullptr)), HEX)
        + "-" + String(esp_random(), HEX);
    const int status = uploadFrame(frame, captureId);
    esp_camera_fb_return(frame);
    if (status < 200 || status >= 300) {
        Serial.println("Capture was not acknowledged after bounded retries.");
    }
}

void setup()
{
    Serial.begin(115200);
    if (!validPrivateConfiguration()) {
        Serial.println("Private configuration is incomplete or invalid:");
        printConfigurationErrors();
        return;
    }
    if (!connectWifi()) {
        Serial.println("Initial Wi-Fi or clock connection unavailable; the loop will retry.");
    }
    if (!initializeCamera()) {
        Serial.println("Check camera variant and pin assignments in sentrix_config.h.");
        return;
    }
#if SENTRIX_MOTION_PIN >= 0
    pinMode(SENTRIX_MOTION_PIN, INPUT);
#endif
    Serial.println("Camera initialized. No physical connection is confirmed until the server accepts an authenticated request.");
}

void loop()
{
    if (!validPrivateConfiguration()) {
        delay(1000);
        return;
    }
    if (WiFi.status() != WL_CONNECTED) {
        connectWifi();
        delay(250);
        return;
    }
    if (time(nullptr) < 1700000000) {
        connectWifi();
        delay(250);
        return;
    }

    const uint32_t now = millis();
    if (now - lastHeartbeatMs >= HEARTBEAT_INTERVAL_MS) {
        lastHeartbeatMs = now;
        sendHeartbeat();
    }

#if SENTRIX_MOTION_PIN >= 0
    const bool motionDetected = digitalRead(SENTRIX_MOTION_PIN) == HIGH;
    if (motionDetected && !previousMotionState && now - lastMotionMs >= MOTION_COOLDOWN_MS) {
        lastMotionMs = now;
        captureAndSend();
    }
    previousMotionState = motionDetected;
#endif
    delay(50);
}
