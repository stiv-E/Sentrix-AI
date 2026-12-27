#pragma once

#define SENTRIX_WIFI_SSID "Biggy home"
#define SENTRIX_WIFI_PASSWORD "Chs@16293"
#define SENTRIX_API_BASE_URL "http://192.168.0.107:8000/"
#define SENTRIX_DEVICE_ID "CAM-003"
#define SENTRIX_DEVICE_TOKEN "eb884dd42e14b0ebe6664495895b84cbf457d7dac283f355fff3a09c2e789f90"
#define SENTRIX_ROOT_CA "PASTE_YOUR_SERVER_ROOT_CA_HERE"

// Verify this pin map against the exact camera board before compiling.
#define SENTRIX_CAM_PIN_PWDN 32
#define SENTRIX_CAM_PIN_RESET -1
#define SENTRIX_CAM_PIN_XCLK 0
#define SENTRIX_CAM_PIN_SIOD 26
#define SENTRIX_CAM_PIN_SIOC 27
#define SENTRIX_CAM_PIN_Y9 35
#define SENTRIX_CAM_PIN_Y8 34
#define SENTRIX_CAM_PIN_Y7 39
#define SENTRIX_CAM_PIN_Y6 36
#define SENTRIX_CAM_PIN_Y5 21
#define SENTRIX_CAM_PIN_Y4 19
#define SENTRIX_CAM_PIN_Y3 18
#define SENTRIX_CAM_PIN_Y2 5
#define SENTRIX_CAM_PIN_VSYNC 25
#define SENTRIX_CAM_PIN_HREF 23
#define SENTRIX_CAM_PIN_PCLK 22

// Leave disabled (-1) unless a PIR sensor is physically installed and wired.
#define SENTRIX_MOTION_PIN -1
