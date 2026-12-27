#include "esp_camera.h"
#include "esp_system.h"
#include "esp_heap_caps.h"
#include <WiFi.h>
#include <WiFiClient.h>
#include <WiFiClientSecure.h>
#include <ESPmDNS.h>
#include <HTTPClient.h>
#include "esp_http_server.h"
#include <mbedtls/md.h>
#include <stdlib.h>
#include <string.h>
#include "sentrix_secrets.h"

static const char *FIRMWARE_VERSION = "1.0.0";
static const uint8_t FLASH_LED_PIN = 4;
static const char *CAMERA_MDNS_HOSTNAME = "sentrix-camera";
static const unsigned long FLASH_SETTLE_MS = 150;
static const unsigned long WIFI_CONNECT_TIMEOUT_MS = 30000;
static const uint16_t HTTP_TIMEOUT_MS = 60000;
static const unsigned long WIFI_RETRY_INTERVAL_MS = 10000;
static const uint16_t STREAM_FRAME_INTERVAL_MS = 150;
static const uint8_t STREAM_MAX_FRAME_RETRIES = 3;
static volatile bool captureRequested = false;
static volatile bool captureInProgress = false;
static volatile uint8_t queuedRecognitionAttempt = 4;
static portMUX_TYPE captureStateMux = portMUX_INITIALIZER_UNLOCKED;
static char lastTriggerId[33] = {};
static char queuedTriggerId[33] = {};
static char faceResultTriggerId[33] = {};
static char faceResultStatus[16] = {};
static unsigned long lastWifiAttemptMs = 0;
static httpd_handle_t cameraCommandServer = nullptr;
static httpd_handle_t cameraStreamServer = nullptr;
static char cameraStreamToken[17] = {};
static bool cameraMdnsStarted = false;

static const char *STREAM_CONTENT_TYPE = "multipart/x-mixed-replace;boundary=frame";
static const char *STREAM_BOUNDARY = "\r\n--frame\r\n";
static const char *STREAM_PART_HEADER =
    "Content-Type: image/jpeg\r\nContent-Length: %u\r\n\r\n";

static bool readRequestHeader(httpd_req_t *request, const char *name,
                              char *value, size_t valueCapacity)
{
    const size_t valueLength = httpd_req_get_hdr_value_len(request, name);
    return valueLength > 0
        && valueLength < valueCapacity
        && httpd_req_get_hdr_value_str(request, name, value, valueCapacity) == ESP_OK;
}

static void setFaceResult(const char *triggerId, const char *status)
{
    portENTER_CRITICAL(&captureStateMux);
    snprintf(faceResultTriggerId, sizeof(faceResultTriggerId), "%s", triggerId);
    snprintf(faceResultStatus, sizeof(faceResultStatus), "%s", status);
    portEXIT_CRITICAL(&captureStateMux);
}

static esp_err_t faceResultHandler(httpd_req_t *request)
{
    char requestedToken[80] = {};
    char triggerId[sizeof(faceResultTriggerId)] = {};
    char result[sizeof(faceResultStatus)] = {};
    char query[64] = {};
    const size_t queryLength = httpd_req_get_url_query_len(request);
    if (
        !readRequestHeader(request, "X-Sentrix-Camera-Token",
                           requestedToken, sizeof(requestedToken))
        || strcmp(requestedToken, CAMERA_COMMAND_TOKEN) != 0
        || queryLength == 0
        || queryLength >= sizeof(query)
        || httpd_req_get_url_query_str(request, query, sizeof(query)) != ESP_OK
        || httpd_query_key_value(query, "trigger_id", triggerId, sizeof(triggerId)) != ESP_OK
    ) {
        httpd_resp_send_err(request, HTTPD_401_UNAUTHORIZED, "Invalid camera result request");
        return ESP_FAIL;
    }

    portENTER_CRITICAL(&captureStateMux);
    const bool found = strcmp(triggerId, faceResultTriggerId) == 0;
    if (found) {
        snprintf(result, sizeof(result), "%s", faceResultStatus);
    }
    portEXIT_CRITICAL(&captureStateMux);

    if (!found) {
        httpd_resp_send_err(request, HTTPD_404_NOT_FOUND, "Trigger result not found");
        return ESP_FAIL;
    }

    const bool processing = strcmp(result, "processing") == 0;
    httpd_resp_set_status(request, processing ? "202 Accepted" : "200 OK");
    httpd_resp_set_type(request, "application/json");
    const int responseLength = httpd_resp_send(
        request,
        processing ? "{\"status\":\"processing\"}"
                   : strcmp(result, "recognized") == 0
                       ? "{\"status\":\"recognized\"}"
                       : strcmp(result, "unknown") == 0
                           ? "{\"status\":\"unknown\"}"
                           : "{\"status\":\"error\"}",
        HTTPD_RESP_USE_STRLEN
    );
    return responseLength == ESP_OK ? ESP_OK : ESP_FAIL;
}

static esp_err_t captureCommandHandler(httpd_req_t *request)
{
    char requestedToken[80] = {};
    char triggerId[sizeof(lastTriggerId)] = {};
    char attemptValue[4] = {};
    uint8_t recognitionAttempt = 4;
    if (!readRequestHeader(request, "X-Sentrix-Camera-Token",
                           requestedToken, sizeof(requestedToken))
        || strcmp(requestedToken, CAMERA_COMMAND_TOKEN) != 0) {
        httpd_resp_send_err(request, HTTPD_401_UNAUTHORIZED, "Invalid camera command token");
        return ESP_FAIL;
    }

    if (!readRequestHeader(request, "X-Sentrix-Trigger-ID",
                           triggerId, sizeof(triggerId))) {
        httpd_resp_send_err(request, HTTPD_400_BAD_REQUEST, "Missing or invalid trigger ID");
        return ESP_FAIL;
    }

    if (readRequestHeader(request, "X-Sentrix-Recognition-Attempt",
                          attemptValue, sizeof(attemptValue))) {
        char *end = nullptr;
        const long parsedAttempt = strtol(attemptValue, &end, 10);
        if (end == attemptValue || *end != '\0' || parsedAttempt < 1 || parsedAttempt > 4) {
            httpd_resp_send_err(request, HTTPD_400_BAD_REQUEST, "Invalid recognition attempt");
            return ESP_FAIL;
        }
        recognitionAttempt = static_cast<uint8_t>(parsedAttempt);
    }

    portENTER_CRITICAL(&captureStateMux);
    const bool duplicate = strcmp(triggerId, lastTriggerId) == 0;
    const bool busy = captureRequested || captureInProgress;
    if (!duplicate && !busy) {
        memcpy(lastTriggerId, triggerId, strlen(triggerId) + 1);
        memcpy(queuedTriggerId, triggerId, strlen(triggerId) + 1);
        queuedRecognitionAttempt = recognitionAttempt;
        captureRequested = true;
    }
    portEXIT_CRITICAL(&captureStateMux);
    if (!duplicate && !busy) {
        setFaceResult(triggerId, "processing");
    }

    if (!duplicate && busy) {
        httpd_resp_set_status(request, "409 Conflict");
        httpd_resp_send(request, "Camera is busy", HTTPD_RESP_USE_STRLEN);
        return ESP_OK;
    }

    httpd_resp_set_status(request, "202 Accepted");
    httpd_resp_send(request, duplicate ? "Trigger already accepted" : "Capture queued",
                    HTTPD_RESP_USE_STRLEN);
    return ESP_OK;
}

static bool startCameraCommandServer()
{
    if (strcmp(CAMERA_COMMAND_TOKEN, "SET_A_LONG_RANDOM_SHARED_TOKEN") == 0) {
        Serial.println("Set a unique CAMERA_COMMAND_TOKEN before enabling camera commands.");
        return false;
    }

    httpd_config_t config = HTTPD_DEFAULT_CONFIG();
    config.stack_size = 6144;
    if (httpd_start(&cameraCommandServer, &config) != ESP_OK) {
        Serial.println("Could not start the camera command server.");
        return false;
    }

    httpd_uri_t captureUri = {};
    captureUri.uri = "/capture";
    captureUri.method = HTTP_POST;
    captureUri.handler = captureCommandHandler;
    if (httpd_register_uri_handler(cameraCommandServer, &captureUri) != ESP_OK) {
        httpd_stop(cameraCommandServer);
        cameraCommandServer = nullptr;
        Serial.println("Could not register the camera capture route.");
        return false;
    }

    httpd_uri_t resultUri = {};
    resultUri.uri = "/result";
    resultUri.method = HTTP_GET;
    resultUri.handler = faceResultHandler;
    if (httpd_register_uri_handler(cameraCommandServer, &resultUri) != ESP_OK) {
        httpd_stop(cameraCommandServer);
        cameraCommandServer = nullptr;
        Serial.println("Could not register the camera result route.");
        return false;
    }

    Serial.println("Camera command server started on port 80.");
    return true;
}

// AI-Thinker ESP32-CAM camera pin map.
static camera_config_t cameraConfig = {
    .pin_pwdn = 32,
    .pin_reset = -1,
    .pin_xclk = 0,
    .pin_sscb_sda = 26,
    .pin_sscb_scl = 27,
    .pin_d7 = 35,
    .pin_d6 = 34,
    .pin_d5 = 39,
    .pin_d4 = 36,
    .pin_d3 = 21,
    .pin_d2 = 19,
    .pin_d1 = 18,
    .pin_d0 = 5,
    .pin_vsync = 25,
    .pin_href = 23,
    .pin_pclk = 22,
    .xclk_freq_hz = 20000000,
    .ledc_timer = LEDC_TIMER_0,
    .ledc_channel = LEDC_CHANNEL_0,
    .pixel_format = PIXFORMAT_JPEG,
    .frame_size = FRAMESIZE_VGA,
    .jpeg_quality = 18,
    .fb_count = 2,
    .fb_location = CAMERA_FB_IN_PSRAM,
    .grab_mode = CAMERA_GRAB_LATEST,
};

static bool initializeCamera()
{
    cameraConfig.fb_location = psramFound() ? CAMERA_FB_IN_PSRAM : CAMERA_FB_IN_DRAM;
    cameraConfig.fb_count = psramFound() ? 2 : 1;
    const esp_err_t result = esp_camera_init(&cameraConfig);
    if (result != ESP_OK) {
        Serial.printf("Camera initialization failed: 0x%x\n", result);
        return false;
    }

    return true;
}

static esp_err_t cameraStreamHandler(httpd_req_t *request)
{
    char query[64] = {};
    char requestedToken[sizeof(cameraStreamToken)] = {};
    const size_t queryLength = httpd_req_get_url_query_len(request);
    if (
        queryLength == 0
        || queryLength >= sizeof(query)
        || httpd_req_get_url_query_str(request, query, sizeof(query)) != ESP_OK
        || httpd_query_key_value(query, "token", requestedToken, sizeof(requestedToken)) != ESP_OK
        || strcmp(requestedToken, static_cast<const char *>(request->user_ctx)) != 0
    ) {
        httpd_resp_send_err(request, HTTPD_401_UNAUTHORIZED, "Invalid stream token");
        return ESP_FAIL;
    }

    if (httpd_resp_set_type(request, STREAM_CONTENT_TYPE) != ESP_OK) {
        return ESP_FAIL;
    }
    httpd_resp_set_hdr(request, "Cache-Control", "no-store");

    uint8_t consecutiveFrameFailures = 0;
    while (true) {
        camera_fb_t *frame = esp_camera_fb_get();
        if (frame == nullptr) {
            if (++consecutiveFrameFailures >= STREAM_MAX_FRAME_RETRIES) {
                return ESP_FAIL;
            }
            vTaskDelay(pdMS_TO_TICKS(100));
            continue;
        }
        consecutiveFrameFailures = 0;

        char partHeader[64];
        const int partHeaderLength = snprintf(
            partHeader,
            sizeof(partHeader),
            STREAM_PART_HEADER,
            static_cast<unsigned int>(frame->len)
        );
        esp_err_t result = partHeaderLength > 0 && partHeaderLength < sizeof(partHeader)
            ? httpd_resp_send_chunk(request, STREAM_BOUNDARY, strlen(STREAM_BOUNDARY))
            : ESP_FAIL;
        if (result == ESP_OK) {
            result = httpd_resp_send_chunk(request, partHeader, partHeaderLength);
        }
        if (result == ESP_OK) {
            result = httpd_resp_send_chunk(
                request,
                reinterpret_cast<const char *>(frame->buf),
                frame->len
            );
        }

        esp_camera_fb_return(frame);
        if (result != ESP_OK) {
            return result;
        }

        vTaskDelay(pdMS_TO_TICKS(STREAM_FRAME_INTERVAL_MS));
    }
}

static bool startCameraStream()
{
    snprintf(
        cameraStreamToken,
        sizeof(cameraStreamToken),
        "%08lx%08lx",
        static_cast<unsigned long>(esp_random()),
        static_cast<unsigned long>(esp_random())
    );

    httpd_config_t config = HTTPD_DEFAULT_CONFIG();
    config.server_port = 81;
    config.ctrl_port = 32769;
    config.stack_size = 8192;

    if (httpd_start(&cameraStreamServer, &config) != ESP_OK) {
        Serial.println("Could not start the camera stream server.");
        return false;
    }

    httpd_uri_t streamUri = {};
    streamUri.uri = "/stream";
    streamUri.method = HTTP_GET;
    streamUri.handler = cameraStreamHandler;
    streamUri.user_ctx = cameraStreamToken;
    if (httpd_register_uri_handler(cameraStreamServer, &streamUri) != ESP_OK) {
        httpd_stop(cameraStreamServer);
        cameraStreamServer = nullptr;
        Serial.println("Could not register the camera stream route.");
        return false;
    }

    Serial.println("Camera stream server started on port 81.");
    return true;
}

static void startCameraMdns()
{
    if (cameraMdnsStarted) {
        MDNS.end();
    }

    cameraMdnsStarted = MDNS.begin(CAMERA_MDNS_HOSTNAME);
    if (!cameraMdnsStarted) {
        Serial.println("Could not start camera mDNS; use its current IP address.");
        return;
    }

    Serial.printf("Camera mDNS address: http://%s.local\n", CAMERA_MDNS_HOSTNAME);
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
    while (WiFi.status() != WL_CONNECTED &&
           millis() - startedAt < WIFI_CONNECT_TIMEOUT_MS) {
        delay(500);
        Serial.print('.');
    }
    Serial.println();

    if (WiFi.status() != WL_CONNECTED) {
        Serial.println("Wi-Fi connection timed out; will retry.");
        return false;
    }

    Serial.print("Connected. ESP32 address: ");
    Serial.println(WiFi.localIP());
    startCameraMdns();
    return true;
}

static String makeCaptureId(const char *triggerId)
{
    String mac = WiFi.macAddress();
    mac.replace(":", "");
    return "esp32-" + mac + "-" + String(triggerId);
}

static bool sha256Hex(const uint8_t *data, size_t length, char output[65])
{
    uint8_t digest[32];
    const mbedtls_md_info_t *info = mbedtls_md_info_from_type(MBEDTLS_MD_SHA256);
    if (info == nullptr || mbedtls_md(info, data, length, digest) != 0) {
        return false;
    }
    for (size_t index = 0; index < sizeof(digest); ++index) {
        snprintf(output + index * 2, 3, "%02x", digest[index]);
    }
    output[64] = '\0';
    return true;
}

static String makeRequestNonce()
{
    char nonce[33];
    for (size_t index = 0; index < 4; ++index) {
        snprintf(nonce + index * 8, 9, "%08lx",
                 static_cast<unsigned long>(esp_random()));
    }
    return String(nonce);
}

static bool makeRequestSignature(const String &captureId, const String &nonce,
                                 const String &imageHash, char output[65])
{
    const String message = String("POST\n") + SENTRIX_CAPTURE_PATH + "\n"
                         + captureId + "\n" + nonce + "\n" + imageHash;
    uint8_t digest[32];
    const mbedtls_md_info_t *info = mbedtls_md_info_from_type(MBEDTLS_MD_SHA256);
    if (info == nullptr || mbedtls_md_hmac(
            info,
            reinterpret_cast<const unsigned char *>(SENTRIX_DEVICE_TOKEN),
            strlen(SENTRIX_DEVICE_TOKEN),
            reinterpret_cast<const unsigned char *>(message.c_str()),
            message.length(),
            digest
        ) != 0) {
        return false;
    }
    for (size_t index = 0; index < sizeof(digest); ++index) {
        snprintf(output + index * 2, 3, "%02x", digest[index]);
    }
    output[64] = '\0';
    return true;
}

static int sendCaptureRequest(HTTPClient &http, const String &boundary,
                              uint8_t *payload, size_t payloadLength,
                              const String &captureId, const char *triggerId,
                              uint8_t recognitionAttempt, const String &imageHash)
{
    Serial.printf("Uploading face scan attempt %u for trigger %s.\n",
                  recognitionAttempt, triggerId);
    http.addHeader("Content-Type", "multipart/form-data; boundary=" + boundary);
    http.addHeader("X-Sentrix-Device-Key", SENTRIX_DEVICE_KEY);
    http.addHeader("X-Sentrix-Device-Token", SENTRIX_DEVICE_TOKEN);
    http.addHeader("X-Sentrix-Capture-ID", captureId);
    const String nonce = makeRequestNonce();
    char signature[65];
    if (!makeRequestSignature(captureId, nonce, imageHash, signature)) {
        Serial.println("Could not sign the device upload.");
        return -1;
    }
    http.addHeader("X-Sentrix-Request-Nonce", nonce);
    http.addHeader("X-Sentrix-Image-SHA256", imageHash);
    http.addHeader("X-Sentrix-Request-Signature", signature);

    const int statusCode = http.POST(payload, payloadLength);
    if (statusCode > 0) {
        Serial.printf("SENTRIX returned HTTP %d\n", statusCode);
        const String response = http.getString();
        Serial.println(response);
        if (statusCode >= 200 && statusCode < 300) {
            if (response.indexOf("\"face_status\":\"recognized\"") >= 0) {
                setFaceResult(triggerId, "recognized");
            } else if (response.indexOf("\"face_status\":\"unknown\"") >= 0) {
                setFaceResult(triggerId, "unknown");
            } else {
                setFaceResult(triggerId, "error");
            }
        }
    } else {
        Serial.printf("SENTRIX request failed: %s\n",
                      http.errorToString(statusCode).c_str());
    }
    http.end();
    return statusCode;
}

static int postCapture(WiFiClient &client, const String &url,
                       const String &boundary, uint8_t *payload,
                       size_t payloadLength, const String &captureId,
                       const char *triggerId, uint8_t recognitionAttempt,
                       const String &imageHash)
{
    HTTPClient http;
    http.setConnectTimeout(10000);
    http.setTimeout(HTTP_TIMEOUT_MS);
    if (!http.begin(client, url)) {
        Serial.println("Could not initialize the HTTP request.");
        return -1;
    }

    return sendCaptureRequest(http, boundary, payload, payloadLength, captureId,
                              triggerId, recognitionAttempt, imageHash);
}

static int postCapture(WiFiClientSecure &client, const String &url,
                       const String &boundary, uint8_t *payload,
                       size_t payloadLength, const String &captureId,
                       const char *triggerId, uint8_t recognitionAttempt,
                       const String &imageHash)
{
    HTTPClient http;
    http.setConnectTimeout(10000);
    http.setTimeout(HTTP_TIMEOUT_MS);
    if (!http.begin(client, url)) {
        Serial.println("Could not initialize the HTTPS request.");
        return -1;
    }

    return sendCaptureRequest(http, boundary, payload, payloadLength, captureId,
                              triggerId, recognitionAttempt, imageHash);
}

static bool uploadCapture(camera_fb_t *frame, const char *triggerId,
                          uint8_t recognitionAttempt)
{
    String serverUrl = SENTRIX_SERVER_URL;
    while (serverUrl.endsWith("/")) {
        serverUrl.remove(serverUrl.length() - 1);
    }
    const String endpoint = serverUrl + SENTRIX_CAPTURE_PATH;
    const String captureId = makeCaptureId(triggerId);
    char imageHashBuffer[65];
    if (!sha256Hex(frame->buf, frame->len, imageHashBuffer)) {
        esp_camera_fb_return(frame);
        Serial.println("Could not hash the camera capture.");
        return false;
    }
    const String imageHash(imageHashBuffer);
    const String boundary = "----SentrixESP32-" +
                           String(static_cast<unsigned long>(esp_random()), HEX);
    String streamUrl;
    if (cameraStreamServer != nullptr) {
        streamUrl = "http://" + WiFi.localIP().toString() +
                    ":81/stream?token=" + String(cameraStreamToken);
    }
    const String prefix =
        "--" + boundary + "\r\n"
        "Content-Disposition: form-data; name=\"firmware_version\"\r\n\r\n" +
        String(FIRMWARE_VERSION) + "\r\n"
        "--" + boundary + "\r\n"
        "Content-Disposition: form-data; name=\"recognition_attempt\"\r\n\r\n" +
        String(recognitionAttempt) + "\r\n"
        "--" + boundary + "\r\n"
        "Content-Disposition: form-data; name=\"stream_url\"\r\n\r\n" +
        streamUrl + "\r\n"
        "--" + boundary + "\r\n"
        "Content-Disposition: form-data; name=\"image\"; filename=\"capture.jpg\"\r\n"
        "Content-Type: image/jpeg\r\n\r\n";
    const String suffix = "\r\n--" + boundary + "--\r\n";

    const size_t payloadLength = prefix.length() + frame->len + suffix.length();
    uint8_t *payload = static_cast<uint8_t *>(
        heap_caps_malloc(payloadLength, MALLOC_CAP_SPIRAM | MALLOC_CAP_8BIT));
    if (payload == nullptr) {
        payload = static_cast<uint8_t *>(heap_caps_malloc(payloadLength, MALLOC_CAP_8BIT));
    }
    if (payload == nullptr) {
        esp_camera_fb_return(frame);
        Serial.println("Not enough memory to prepare the image upload; PSRAM is recommended.");
        return false;
    }

    size_t offset = 0;
    memcpy(payload + offset, prefix.c_str(), prefix.length());
    offset += prefix.length();
    memcpy(payload + offset, frame->buf, frame->len);
    offset += frame->len;
    memcpy(payload + offset, suffix.c_str(), suffix.length());
    esp_camera_fb_return(frame);

    int statusCode = -1;
    if (endpoint.startsWith("https://")) {
        if (SENTRIX_ROOT_CA[0] == '\0') {
            Serial.println("HTTPS requires a trusted root certificate in SENTRIX_ROOT_CA.");
        } else {
            WiFiClientSecure client;
            client.setCACert(SENTRIX_ROOT_CA);
            statusCode = postCapture(client, endpoint, boundary, payload,
                                     payloadLength, captureId, triggerId, recognitionAttempt,
                                     imageHash);
        }
    } else if (endpoint.startsWith("http://")) {
        WiFiClient client;
        statusCode = postCapture(client, endpoint, boundary, payload,
                                 payloadLength, captureId, triggerId, recognitionAttempt,
                                 imageHash);
    } else {
        Serial.println("SENTRIX_SERVER_URL must start with http:// or https://.");
    }

    heap_caps_free(payload);
    return statusCode >= 200 && statusCode < 300;
}

static bool captureAndSend(const char *triggerId, uint8_t recognitionAttempt)
{
    setFaceResult(triggerId, "processing");
    if (!connectToWifi()) {
        return false;
    }

    digitalWrite(FLASH_LED_PIN, HIGH);
    delay(FLASH_SETTLE_MS);
    camera_fb_t *frame = esp_camera_fb_get();
    digitalWrite(FLASH_LED_PIN, LOW);
    if (frame == nullptr) {
        Serial.println("Camera capture failed.");
        return false;
    }

    Serial.printf("Captured %u bytes; uploading to SENTRIX.\n",
                  static_cast<unsigned int>(frame->len));
    const bool uploaded = uploadCapture(frame, triggerId, recognitionAttempt);
    if (!uploaded) {
        Serial.println("Capture was not accepted.");
    }
    return uploaded;
}

void setup()
{
    Serial.begin(115200);
    delay(500);
    Serial.println("\nSENTRIX ESP32-CAM starting.");

    if (!initializeCamera()) {
        Serial.println("Fix the camera configuration and reset the board.");
        while (true) {
            delay(1000);
        }
    }

    pinMode(FLASH_LED_PIN, OUTPUT);
    digitalWrite(FLASH_LED_PIN, LOW);
    connectToWifi();
    lastWifiAttemptMs = millis();
    startCameraCommandServer();
    startCameraStream();
    Serial.println("Waiting for capture commands from the ESP32 DevKit.");
}

void loop()
{
    bool shouldCapture = false;
    uint8_t recognitionAttempt = 4;
    char triggerId[sizeof(queuedTriggerId)] = {};
    portENTER_CRITICAL(&captureStateMux);
    if (captureRequested && !captureInProgress) {
        captureRequested = false;
        captureInProgress = true;
        memcpy(triggerId, queuedTriggerId, strlen(queuedTriggerId) + 1);
        recognitionAttempt = queuedRecognitionAttempt;
        shouldCapture = true;
    }
    portEXIT_CRITICAL(&captureStateMux);

    if (shouldCapture) {
        Serial.printf("Capture command %s received; capturing image.\n", triggerId);
        const bool uploaded = captureAndSend(triggerId, recognitionAttempt);
        if (!uploaded) {
            delay(5000);
        }
        portENTER_CRITICAL(&captureStateMux);
        captureInProgress = false;
        if (!uploaded) {
            captureRequested = true;
        }
        portEXIT_CRITICAL(&captureStateMux);
    }

    if (WiFi.status() != WL_CONNECTED
        && millis() - lastWifiAttemptMs >= WIFI_RETRY_INTERVAL_MS) {
        lastWifiAttemptMs = millis();
        connectToWifi();
    }

    delay(10);
}
