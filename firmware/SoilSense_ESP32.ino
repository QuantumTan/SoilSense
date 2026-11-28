/*
 * ==============================================================================
 * SoilSense — IoT Soil Assessment & Crop Recommendation System
 * ESP32 Hardware Firmware Sketch
 * ==============================================================================
 * Compatible Boards: ESP32 DevKit V1 (30-pin / 38-pin), NodeMCU-32S, ESP32-WROOM-32
 *
 * Hardware Sensors Supported (4-Channel SoilSense Sensor Suite):
 * 1. Soil pH Sensor (Analog, e.g. DFRobot Gravity SEN0161 or pH-4502C) -> GPIO 34 (ADC1_CH6)
 * 2. Capacitive Soil Moisture Sensor v1.2 / v2.0 -> GPIO 35 (ADC1_CH7)
 * 3. DS18B20 Waterproof Temperature Sensor (OneWire) -> GPIO 4 (with 4.7k pullup)
 * 4. Electrical Conductivity (EC) Sensor (Analog) -> GPIO 32 (ADC1_CH4)
 *
 * Communication Protocol:
 * HTTPS (TLS via WiFiClientSecure + Root CA) POST application/json with Bearer
 * Token Authentication to Laravel Backend (/api/v1/readings).
 * For local LAN HTTP development ONLY, set SOILSENSE_ALLOW_INSECURE_LOCAL_HTTP to 1.
 * ==============================================================================
 */

#include <Arduino.h>
#include <math.h>
#include <string.h>
#include <WiFi.h>
#include <WiFiClient.h>
#include <WiFiClientSecure.h>
#include <HTTPClient.h>
#include <OneWire.h>
#include <DallasTemperature.h>
#include <esp_idf_version.h>
#include <esp_task_wdt.h>

// -----------------------------------------------------------------------------
// 1. NETWORK, TLS & API CONFIGURATION
// -----------------------------------------------------------------------------
// Compile-time TLS development toggle:
//   0 (Default / Recommended): Enforce HTTPS via WiFiClientSecure + SOILSENSE_ROOT_CA.
//   1 (Local LAN Dev ONLY):    Allow plaintext http:// URLs when testing against local artisan serve.
#ifndef SOILSENSE_ALLOW_INSECURE_LOCAL_HTTP
#define SOILSENSE_ALLOW_INSECURE_LOCAL_HTTP 0
#endif

const char* WIFI_SSID     = "REPLACE_WITH_WIFI_SSID";
const char* WIFI_PASSWORD = "REPLACE_WITH_WIFI_PASSWORD";

// Production HTTPS endpoint (or http://<LAN-IP>:8000/api/v1/readings ONLY when SOILSENSE_ALLOW_INSECURE_LOCAL_HTTP == 1)
const char* SERVER_URL    = "https://your-soilsense-host.example/api/v1/readings";

// Authentication Bearer Token: provision a dedicated device token in SoilSense
// (stored hashed in iot_devices.api_token_hash). NEVER commit live tokens to firmware.
const char* API_TOKEN     = "REPLACE_WITH_DEVICE_API_TOKEN";

// Target soil sample identifier (soil_samples.sample_code) and hardware device UID (iot_devices.device_uid;
// transmitted in JSON as "device_id" to match StoreSensorReadingApiRequest).
const char* SAMPLE_ID     = "SS-2025-018";
const char* DEVICE_UID    = "ESP32-01";

// PEM-encoded Root CA certificate for HTTPS verification (required when using https://).
// Replace the placeholder below with your server/CA root certificate chain, e.g. ISRG Root X1 for Let's Encrypt.
const char* SOILSENSE_ROOT_CA = R"EOF(
REPLACE_WITH_PEM_ROOT_CA_CERTIFICATE
)EOF";

// Reading transmission interval (30 seconds = 30000 ms)
const unsigned long TELEMETRY_INTERVAL_MS = 30000UL;
unsigned long lastTelemetryTime = 0;
bool hasSentInitialTelemetry = false;
bool missedTelemetryWhileOffline = false;
bool forceImmediateTelemetry = false;

// WiFi non-blocking reconnection with bounded exponential backoff (AUD-05)
const unsigned long WIFI_RECONNECT_BASE_MS     = 5000UL;   // 5s initial retry delay
const unsigned long WIFI_RECONNECT_MAX_MS      = 60000UL;  // 60s max backoff cap
const unsigned long WIFI_RECONNECT_MAX_ATTEMPTS = 3UL;     // Trigger full WiFi.begin cycle every 3 reconnects
bool wifiConnectedState = false;
unsigned long lastWifiReconnectMs = 0;
unsigned long wifiReconnectBackoffMs = WIFI_RECONNECT_BASE_MS;
unsigned long wifiReconnectAttempts = 0;

// HTTP client timeouts & bounded retry policy (AUD-19)
const uint16_t HTTP_CONNECT_TIMEOUT_MS = 5000U;
const uint16_t HTTP_READ_TIMEOUT_MS    = 10000U;
const uint8_t  HTTP_MAX_ATTEMPTS       = 3U;      // 1 initial + up to 2 retries on transient errors
const unsigned long HTTP_RETRY_BASE_MS = 1500UL;  // 1.5s -> 3.0s backoff

// ESP32 hardware task watchdog timeout (AUD-19)
const uint32_t WDT_TIMEOUT_SECONDS = 30U;

// -----------------------------------------------------------------------------
// 2. PIN DEFINITIONS (ESP32 ADC1 Pins only; ADC2 is disabled when WiFi is on)
// -----------------------------------------------------------------------------
#define PIN_PH_SENSOR          34   // Analog Input (ADC1_CH6)
#define PIN_MOISTURE_SENSOR    35   // Analog Input (ADC1_CH7)
#define PIN_EC_SENSOR          32   // Analog Input (ADC1_CH4)
#define PIN_ONEWIRE_TEMP       4    // Digital I/O with 4.7kΩ pull-up resistor
#define PIN_STATUS_LED         2    // On-board blue LED

// Setup OneWire & DallasTemperature
OneWire oneWire(PIN_ONEWIRE_TEMP);
DallasTemperature tempSensor(&oneWire);

// -----------------------------------------------------------------------------
// 3. CALIBRATION & BOUNDARY CONSTANTS
// -----------------------------------------------------------------------------
// ADC averaging and rail-fault thresholds (12-bit ADC: 0..4095)
const int   ADC_SAMPLES   = 20;
const float ADC_RAIL_LOW  = 5.0f;     // Shorted to GND / disconnected low rail
const float ADC_RAIL_HIGH = 4090.0f;  // Saturated to 3.3V / floating high rail

// Capacitive Moisture Sensor Calibration (tune with dry air vs submerged water readings)
const int AIR_VALUE   = 3200;  // Raw ADC value in open dry air (0% moisture)
const int WATER_VALUE = 1350;  // Raw ADC value in clean water (100% moisture)

// pH Sensor Calibration (based on 3.3V ADC and standard pH buffer solutions)
// Formula: pH = PH_SLOPE * voltage + PH_OFFSET
const float PH_SLOPE  = -5.70f;
const float PH_OFFSET = 21.34f;

// Electrical Conductivity (EC) Sensor Calibration (mS/cm at 25°C)
// Calibrate using distilled water (zero offset) and a 1.413 mS/cm standard solution:
//   EC_CALIBRATION_K = (1.413 * (1.0 + TEMP_COMP_COEFF * (tempC - 25.0))) / (V_std - EC_ZERO_OFFSET_V)
const float EC_ZERO_OFFSET_V   = 0.00f;   // Measured voltage in dry air / distilled water
const float EC_CALIBRATION_K   = 1.50f;   // Multiplier (mS/cm per volt above zero offset)
const float TEMP_COMP_COEFF    = 0.019f;  // 1.9% per °C temperature compensation coefficient
const float EC_MAX_VALID_MS_CM = 30.0f;   // Matches StoreSensorReadingApiRequest (0.0..30.0 mS/cm)

// Soil Temperature validity bounds (aligned with StoreSensorReadingApiRequest: -10.0..60.0 °C)
const float TEMP_MIN_VALID_C       = -10.0f;
const float TEMP_MAX_VALID_C       = 60.0f;
const float DS18B20_POR_SENTINEL_C = 85.0f;  // DS18B20 power-on-reset / incomplete conversion sentinel

// -----------------------------------------------------------------------------
// 4. WATCHDOG, DIAGNOSTIC LED & CONFIGURATION HELPERS
// -----------------------------------------------------------------------------
void initWatchdog() {
#if ESP_IDF_VERSION >= ESP_IDF_VERSION_VAL(5, 0, 0)
    esp_task_wdt_config_t twdt_config = {
        .timeout_ms     = WDT_TIMEOUT_SECONDS * 1000UL,
        .idle_core_mask = (1U << portNUM_PROCESSORS) - 1U,
        .trigger_panic  = true
    };
    esp_err_t initErr = esp_task_wdt_init(&twdt_config);
    if (initErr == ESP_ERR_INVALID_STATE) {
        // Arduino-ESP32 Core v3.x may pre-initialize TWDT before setup()
        esp_task_wdt_reconfigure(&twdt_config);
    }
    if (esp_task_wdt_status(NULL) != ESP_OK) {
        esp_task_wdt_add(NULL);
    }
#else
    esp_task_wdt_init(WDT_TIMEOUT_SECONDS, true);
    esp_task_wdt_add(NULL);
#endif
}

void delayWithWdt(unsigned long durationMs) {
    unsigned long start = millis();
    while (millis() - start < durationMs) {
        esp_task_wdt_reset();
        unsigned long elapsed = millis() - start;
        unsigned long remaining = durationMs - elapsed;
        delay(remaining > 250UL ? 250UL : remaining);
    }
    esp_task_wdt_reset();
}

void blinkErrorPattern(uint8_t blinks) {
    for (uint8_t i = 0; i < blinks; i++) {
        digitalWrite(PIN_STATUS_LED, HIGH);
        delay(120);
        digitalWrite(PIN_STATUS_LED, LOW);
        delay(120);
        esp_task_wdt_reset();
    }
}

bool isConfiguredValue(const char* value, const char* placeholderPrefix) {
    if (value == nullptr || value[0] == '\0') {
        return false;
    }
    if (strncmp(value, placeholderPrefix, strlen(placeholderPrefix)) == 0) {
        return false;
    }
    if (strcmp(value, "placeholder") == 0) {
        return false;
    }
    return true;
}

bool isServerUrlConfigured() {
    if (SERVER_URL == nullptr || SERVER_URL[0] == '\0') {
        return false;
    }
    if (strstr(SERVER_URL, "your-soilsense-host.example") != nullptr) {
        return false;
    }
    return true;
}

bool isRootCaConfigured() {
    if (SOILSENSE_ROOT_CA == nullptr) {
        return false;
    }
    return strstr(SOILSENSE_ROOT_CA, "-----BEGIN CERTIFICATE-----") != nullptr &&
           strstr(SOILSENSE_ROOT_CA, "REPLACE_WITH_") == nullptr;
}

void logStartupConfigWarnings() {
    if (!isConfiguredValue(WIFI_SSID, "REPLACE_WITH_") ||
        !isConfiguredValue(WIFI_PASSWORD, "REPLACE_WITH_")) {
        Serial.println(F("[WARN] WiFi credentials are still unconfigured placeholders. Update WIFI_SSID and WIFI_PASSWORD."));
    }
    if (!isConfiguredValue(API_TOKEN, "REPLACE_WITH_")) {
        Serial.println(F("[WARN] API_TOKEN is unconfigured! Replace REPLACE_WITH_DEVICE_API_TOKEN before deploying."));
    }
    if (!isServerUrlConfigured()) {
        Serial.println(F("[WARN] SERVER_URL is still set to the example placeholder. Update SERVER_URL to your SoilSense endpoint."));
    }
#if SOILSENSE_ALLOW_INSECURE_LOCAL_HTTP
    Serial.println(F("[WARN] SOILSENSE_ALLOW_INSECURE_LOCAL_HTTP=1 enabled (DEV ONLY). Disable (0) for production HTTPS."));
#else
    if (strncmp(SERVER_URL, "https://", 8) != 0) {
        Serial.println(F("[WARN] SERVER_URL must begin with https:// when SOILSENSE_ALLOW_INSECURE_LOCAL_HTTP is 0."));
    }
    if (!isRootCaConfigured()) {
        Serial.println(F("[WARN] SOILSENSE_ROOT_CA does not contain a valid PEM Root CA certificate."));
    }
#endif
}

// -----------------------------------------------------------------------------
// 5. SENSOR READING FUNCTIONS (WITH RAIL-FAULT & SENTINEL DETECTION)
// -----------------------------------------------------------------------------

// Read averaged 12-bit ADC count and reject grounded/saturated rail faults (AUD-20)
bool readAveragedAdc(uint8_t pin, const char* sensorName, float& outRawAdc) {
    long adcSum = 0;
    for (int i = 0; i < ADC_SAMPLES; i++) {
        adcSum += analogRead(pin);
        delay(10);
    }
    esp_task_wdt_reset();

    float rawAdc = static_cast<float>(adcSum) / ADC_SAMPLES;
    if (rawAdc <= ADC_RAIL_LOW || rawAdc >= ADC_RAIL_HIGH) {
        Serial.print(F("[WARN] "));
        Serial.print(sensorName);
        Serial.print(F(" ADC rail fault (rawAdc="));
        Serial.print(rawAdc, 1);
        Serial.println(F(") -> transmitting null."));
        return false;
    }

    outRawAdc = rawAdc;
    return true;
}

// Read Soil pH with multi-sample noise filtering and rail detection
float readSoilPH() {
    float rawAdc = 0.0f;
    if (!readAveragedAdc(PIN_PH_SENSOR, "Soil pH", rawAdc)) {
        return NAN;
    }

    float voltage = (rawAdc / 4095.0f) * 3.3f;  // ESP32 12-bit ADC (0-4095)
    float ph = (PH_SLOPE * voltage) + PH_OFFSET;

    // Physical boundary clamps for calibrated readings
    if (ph < 0.0f) ph = 0.0f;
    if (ph > 14.0f) ph = 14.0f;
    return ph;
}

// Read Soil Moisture percentage (% VWC) with rail detection
float readSoilMoisturePercent() {
    if (AIR_VALUE == WATER_VALUE) {
        Serial.println(F("[ERROR] Invalid moisture calibration: AIR_VALUE equals WATER_VALUE."));
        return NAN;
    }

    float rawAdc = 0.0f;
    if (!readAveragedAdc(PIN_MOISTURE_SENSOR, "Soil Moisture", rawAdc)) {
        return NAN;
    }

    // Map raw ADC to 0-100% volumetric moisture
    float moisture = (static_cast<float>(AIR_VALUE - rawAdc) / static_cast<float>(AIR_VALUE - WATER_VALUE)) * 100.0f;
    if (moisture < 0.0f) moisture = 0.0f;
    if (moisture > 100.0f) moisture = 100.0f;
    return moisture;
}

// Read Soil Temperature in Celsius using DS18B20 OneWire probe (AUD-20)
float readSoilTemperature() {
    tempSensor.requestTemperatures();
    float tempC = tempSensor.getTempCByIndex(0);

    // Reject DS18B20 85.0°C power-on-reset sentinel by performing 1 clean retry after conversion delay
    if (fabsf(tempC - DS18B20_POR_SENTINEL_C) < 0.01f) {
        Serial.println(F("[WARN] DS18B20 returned 85.0°C power-on-reset sentinel; retrying once..."));
        delayWithWdt(750UL);
        tempSensor.requestTemperatures();
        tempC = tempSensor.getTempCByIndex(0);
    }

    // Reject disconnected sentinel (-127°C), repeated 85.0°C POR fault, or values outside [-10.0, 60.0] °C
    if (isnan(tempC) ||
        tempC == DEVICE_DISCONNECTED_C ||
        fabsf(tempC - DS18B20_POR_SENTINEL_C) < 0.01f ||
        tempC < TEMP_MIN_VALID_C ||
        tempC > TEMP_MAX_VALID_C) {
        Serial.print(F("[WARN] DS18B20 temperature invalid or disconnected (tempC="));
        Serial.print(tempC, 2);
        Serial.println(F(") -> transmitting null."));
        return NAN;
    }

    return tempC;
}

// Read Electrical Conductivity (EC in mS/cm) with rail detection and 25°C temperature compensation
float readSoilEC(float tempC) {
    float rawAdc = 0.0f;
    if (!readAveragedAdc(PIN_EC_SENSOR, "Soil EC", rawAdc)) {
        return NAN;
    }

    float voltage = (rawAdc / 4095.0f) * 3.3f;
    Serial.print(F("    [EC Debug] rawAdc="));
    Serial.print(rawAdc, 1);
    Serial.print(F(", voltage="));
    Serial.print(voltage, 3);
    Serial.println(F(" V"));

    // Apply 25°C temperature compensation only when temperature reading is valid; otherwise use 25°C baseline (1.0)
    float tempOffset = (!isnan(tempC)) ? (tempC - 25.0f) : 0.0f;
    float tempCompensation = 1.0f + TEMP_COMP_COEFF * tempOffset;
    if (tempCompensation <= 0.1f) {
        tempCompensation = 1.0f;
    }

    float netVoltage = voltage - EC_ZERO_OFFSET_V;
    if (netVoltage < 0.0f) {
        netVoltage = 0.0f;
    }

    float ec = (netVoltage * EC_CALIBRATION_K) / tempCompensation;
    if (ec < 0.0f) ec = 0.0f;
    if (ec > EC_MAX_VALID_MS_CM) ec = EC_MAX_VALID_MS_CM;
    return ec;
}

void printSensorMetric(const __FlashStringHelper* label, float value, uint8_t decimals, const __FlashStringHelper* unit) {
    Serial.print(label);
    if (isnan(value)) {
        Serial.println(F("INVALID / DISCONNECTED (null)"));
    } else {
        Serial.print(value, decimals);
        Serial.println(unit);
    }
}

// -----------------------------------------------------------------------------
// 6. WIFI RECONNECTION & HTTP/HTTPS TELEMETRY TRANSMISSION
// -----------------------------------------------------------------------------
bool handleWiFiConnection(unsigned long currentMillis) {
    if (WiFi.status() == WL_CONNECTED) {
        if (!wifiConnectedState) {
            wifiConnectedState = true;
            wifiReconnectBackoffMs = WIFI_RECONNECT_BASE_MS;
            wifiReconnectAttempts = 0;
            digitalWrite(PIN_STATUS_LED, LOW);
            Serial.print(F("[WIFI] Connected! Assigned IP: "));
            Serial.println(WiFi.localIP());

            if (missedTelemetryWhileOffline) {
                missedTelemetryWhileOffline = false;
                // Trigger immediate telemetry send once WiFi recovers after a missed window
                forceImmediateTelemetry = true;
            }
        }
        return true;
    }

    // Handle transition from connected -> disconnected
    if (wifiConnectedState) {
        wifiConnectedState = false;
        wifiReconnectBackoffMs = WIFI_RECONNECT_BASE_MS;
        wifiReconnectAttempts = 0;
        lastWifiReconnectMs = currentMillis;
        digitalWrite(PIN_STATUS_LED, LOW);
        Serial.println(F("[WARN] WiFi disconnected. Entering non-blocking exponential backoff reconnect..."));
    }

    // Non-blocking bounded exponential backoff reconnection attempt
    if (currentMillis - lastWifiReconnectMs >= wifiReconnectBackoffMs) {
        lastWifiReconnectMs = currentMillis;
        wifiReconnectAttempts++;

        Serial.print(F("[WIFI] Reconnect attempt #"));
        Serial.print(wifiReconnectAttempts);
        Serial.print(F(" (next backoff cap "));
        Serial.print(WIFI_RECONNECT_MAX_MS / 1000UL);
        Serial.println(F("s)..."));

        if (wifiReconnectAttempts % WIFI_RECONNECT_MAX_ATTEMPTS == 0) {
            // Re-run full STA association every 3rd failure in case router changed channel/BSSID
            WiFi.disconnect(false);
            WiFi.begin(WIFI_SSID, WIFI_PASSWORD);
        } else {
            WiFi.reconnect();
        }

        unsigned long nextBackoff = wifiReconnectBackoffMs * 2UL;
        wifiReconnectBackoffMs = (nextBackoff > WIFI_RECONNECT_MAX_MS) ? WIFI_RECONNECT_MAX_MS : nextBackoff;
    }

    return false;
}

String buildTelemetryPayload(float ph, float moisture, float tempC, float ec) {
    String jsonPayload;
    jsonPayload.reserve(256);

    jsonPayload += F("{\"sample_id\":\"");
    jsonPayload += SAMPLE_ID;
    jsonPayload += F("\",\"device_id\":\"");
    jsonPayload += DEVICE_UID;
    jsonPayload += F("\",");

    if (!isnan(ph) && ph >= 0.0f && ph <= 14.0f) {
        jsonPayload += F("\"ph\":");
        jsonPayload += String(ph, 2);
        jsonPayload += F(",");
    } else {
        jsonPayload += F("\"ph\":null,");
    }

    if (!isnan(moisture) && moisture >= 0.0f && moisture <= 100.0f) {
        jsonPayload += F("\"moisture_percent\":");
        jsonPayload += String(moisture, 1);
        jsonPayload += F(",");
    } else {
        jsonPayload += F("\"moisture_percent\":null,");
    }

    if (!isnan(tempC) && tempC >= TEMP_MIN_VALID_C && tempC <= TEMP_MAX_VALID_C) {
        jsonPayload += F("\"temperature_c\":");
        jsonPayload += String(tempC, 1);
        jsonPayload += F(",");
    } else {
        jsonPayload += F("\"temperature_c\":null,");
    }

    if (!isnan(ec) && ec >= 0.0f && ec <= EC_MAX_VALID_MS_CM) {
        jsonPayload += F("\"ec_ms_cm\":");
        jsonPayload += String(ec, 2);
    } else {
        jsonPayload += F("\"ec_ms_cm\":null");
    }

    jsonPayload += F("}");
    return jsonPayload;
}

bool executeHttpPost(WiFiClient& client, const String& jsonPayload, const String& authHeader,
                     int& outHttpCode, String& outResponse) {
    HTTPClient http;
    if (!http.begin(client, SERVER_URL)) {
        Serial.println(F("[ERROR] http.begin() failed for SERVER_URL."));
        http.end();
        return false;
    }

    http.setConnectTimeout(HTTP_CONNECT_TIMEOUT_MS);
    http.setTimeout(HTTP_READ_TIMEOUT_MS);
    http.addHeader("Content-Type", "application/json");
    http.addHeader("Accept", "application/json");
    http.addHeader("Authorization", authHeader);

    digitalWrite(PIN_STATUS_LED, HIGH);
    outHttpCode = http.POST(jsonPayload);
    digitalWrite(PIN_STATUS_LED, LOW);
    esp_task_wdt_reset();

    outResponse = (outHttpCode > 0) ? http.getString() : http.errorToString(outHttpCode);
    http.end();
    return true;
}

bool sendTelemetry(float ph, float moisture, float tempC, float ec) {
    if (WiFi.status() != WL_CONNECTED) {
        Serial.println(F("[ERROR] WiFi not connected. Transmission skipped."));
        blinkErrorPattern(2);
        return false;
    }

    if (!isConfiguredValue(API_TOKEN, "REPLACE_WITH_")) {
        Serial.println(F("[ERROR] API_TOKEN is unconfigured. Update API_TOKEN before transmitting telemetry."));
        blinkErrorPattern(2);
        return false;
    }

    if (!isServerUrlConfigured()) {
        Serial.println(F("[ERROR] SERVER_URL is still set to the example placeholder. Update SERVER_URL before transmitting."));
        blinkErrorPattern(2);
        return false;
    }

    const bool isHttps = (strncmp(SERVER_URL, "https://", 8) == 0);

#if SOILSENSE_ALLOW_INSECURE_LOCAL_HTTP
    const bool isHttp  = (strncmp(SERVER_URL, "http://", 7) == 0);
    if (!isHttps && !isHttp) {
        Serial.println(F("[ERROR] SERVER_URL must begin with https:// or http://."));
        blinkErrorPattern(2);
        return false;
    }
    if (isHttps && !isRootCaConfigured()) {
        Serial.println(F("[ERROR] https:// SERVER_URL requires a valid PEM certificate in SOILSENSE_ROOT_CA."));
        blinkErrorPattern(2);
        return false;
    }
#else
    if (!isHttps) {
        Serial.println(F("[ERROR] Plaintext http:// SERVER_URL blocked (SOILSENSE_ALLOW_INSECURE_LOCAL_HTTP is 0)."));
        blinkErrorPattern(2);
        return false;
    }
    if (!isRootCaConfigured()) {
        Serial.println(F("[ERROR] SOILSENSE_ROOT_CA is not configured with a valid PEM Root CA certificate."));
        blinkErrorPattern(2);
        return false;
    }
#endif

    String jsonPayload = buildTelemetryPayload(ph, moisture, tempC, ec);
    String authHeader = String(F("Bearer ")) + API_TOKEN;

    Serial.println(F("=================================================="));
    Serial.print(F("[INFO] Sending POST to: "));
    Serial.println(SERVER_URL);
    Serial.print(F("[INFO] Payload: "));
    Serial.println(jsonPayload);

    for (uint8_t attempt = 1; attempt <= HTTP_MAX_ATTEMPTS; attempt++) {
        if (WiFi.status() != WL_CONNECTED) {
            Serial.println(F("[ERROR] WiFi dropped before retry attempt."));
            blinkErrorPattern(2);
            return false;
        }

        esp_task_wdt_reset();

        int httpResponseCode = -1;
        String response;
        bool beginOk = false;

        if (isHttps) {
            WiFiClientSecure secureClient;
            secureClient.setCACert(SOILSENSE_ROOT_CA);
            beginOk = executeHttpPost(secureClient, jsonPayload, authHeader, httpResponseCode, response);
        } else {
#if SOILSENSE_ALLOW_INSECURE_LOCAL_HTTP
            WiFiClient plainClient;
            beginOk = executeHttpPost(plainClient, jsonPayload, authHeader, httpResponseCode, response);
#else
            return false;
#endif
        }

        // Evaluate status code strictly: only 2xx is success (AUD-19)
        if (beginOk && httpResponseCode >= 200 && httpResponseCode < 300) {
            Serial.print(F("[SUCCESS] HTTP Response code: "));
            Serial.println(httpResponseCode);
            Serial.print(F("[RESPONSE] "));
            Serial.println(response);
            return true;
        }

        // Permanent 4xx client/auth/validation failure -> log [ERROR], blink error LED, do NOT retry
        if (beginOk && httpResponseCode >= 400 && httpResponseCode < 500) {
            Serial.print(F("[ERROR] Permanent HTTP 4xx error (code "));
            Serial.print(httpResponseCode);
            Serial.println(F("). Skipping retry."));
            Serial.print(F("[RESPONSE] "));
            Serial.println(response);
            blinkErrorPattern(3);
            return false;
        }

        // Transient failure (http.begin failure, negative transport error, or 5xx/unexpected status)
        Serial.print(F("[ERROR] Telemetry POST attempt "));
        Serial.print(attempt);
        Serial.print(F("/"));
        Serial.print(HTTP_MAX_ATTEMPTS);
        Serial.print(F(" failed (code="));
        Serial.print(httpResponseCode);
        Serial.print(F("): "));
        Serial.println(response);

        if (attempt < HTTP_MAX_ATTEMPTS) {
            unsigned long backoffMs = HTTP_RETRY_BASE_MS * (1UL << (attempt - 1U));
            Serial.print(F("[WARN] Backing off "));
            Serial.print(backoffMs);
            Serial.println(F(" ms before retry..."));
            delayWithWdt(backoffMs);
        }
    }

    blinkErrorPattern(4);
    return false;
}

// -----------------------------------------------------------------------------
// 7. SETUP & MAIN LOOP
// -----------------------------------------------------------------------------
void setup() {
    Serial.begin(115200);
    delay(1000);
    Serial.println();
    Serial.println(F("=================================================="));
    Serial.println(F("SoilSense — IoT Station Firmware Starting..."));
    Serial.println(F("=================================================="));

    pinMode(PIN_STATUS_LED, OUTPUT);
    digitalWrite(PIN_STATUS_LED, LOW);

    // Enable 30-second hardware task watchdog early to guard boot and telemetry
    initWatchdog();
    logStartupConfigWarnings();

    // Initialize 12-bit ADC and set attenuation (0-3.3V range)
    analogReadResolution(12);
    analogSetAttenuation(ADC_11db);

    // Initialize DS18B20 OneWire temperature bus
    tempSensor.begin();

    // Configure Station mode & automatic reconnect resilience (AUD-05)
    WiFi.mode(WIFI_STA);
    WiFi.setAutoReconnect(true);

    Serial.print(F("[WIFI] Connecting to "));
    Serial.println(WIFI_SSID);
    WiFi.begin(WIFI_SSID, WIFI_PASSWORD);

    int attempts = 0;
    while (WiFi.status() != WL_CONNECTED && attempts < 20) {
        delay(500);
        esp_task_wdt_reset();
        Serial.print(F("."));
        digitalWrite(PIN_STATUS_LED, !digitalRead(PIN_STATUS_LED));
        attempts++;
    }

    Serial.println();
    if (WiFi.status() == WL_CONNECTED) {
        wifiConnectedState = true;
        wifiReconnectBackoffMs = WIFI_RECONNECT_BASE_MS;
        wifiReconnectAttempts = 0;
        digitalWrite(PIN_STATUS_LED, LOW);
        Serial.print(F("[WIFI] Connected! Assigned IP: "));
        Serial.println(WiFi.localIP());
    } else {
        wifiConnectedState = false;
        lastWifiReconnectMs = millis();
        digitalWrite(PIN_STATUS_LED, LOW);
        Serial.println(F("[WIFI] Initial connection timed out. Non-blocking reconnect backoff active."));
    }
}

void loop() {
    esp_task_wdt_reset();

    unsigned long currentMillis = millis();
    bool wifiReady = handleWiFiConnection(currentMillis);

    // Transmit telemetry periodically (or immediately on WiFi recovery after a missed window)
    if (!hasSentInitialTelemetry || forceImmediateTelemetry || (currentMillis - lastTelemetryTime >= TELEMETRY_INTERVAL_MS)) {
        hasSentInitialTelemetry = true;
        forceImmediateTelemetry = false;
        lastTelemetryTime = currentMillis;

        Serial.println();
        Serial.println(F("[SENSOR] Acquiring analog and digital probe readings..."));

        float ph = readSoilPH();
        float moisture = readSoilMoisturePercent();
        float tempC = readSoilTemperature();
        float ec = readSoilEC(tempC);

        printSensorMetric(F(" -> Soil pH: "), ph, 2, F(""));
        printSensorMetric(F(" -> Moisture: "), moisture, 1, F(" %"));
        printSensorMetric(F(" -> Temperature: "), tempC, 1, F(" °C"));
        printSensorMetric(F(" -> Electrical Conductivity: "), ec, 2, F(" mS/cm"));

        if (wifiReady) {
            sendTelemetry(ph, moisture, tempC, ec);
        } else {
            missedTelemetryWhileOffline = true;
            Serial.println(F("[WARN] WiFi offline; skipping POST while non-blocking reconnect runs."));
            blinkErrorPattern(2);
        }
    }

    delay(100);
}
