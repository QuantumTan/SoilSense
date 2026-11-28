# SoilSense ESP32 Hardware Wiring & Setup Guide

This guide covers the bill of materials, exact GPIO pin connections, WiFi/HTTPS credential configuration, sensor calibration (Moisture, pH, and EC in `mS/cm`), hardware diagnostics, and flashing instructions for `firmware/SoilSense_ESP32.ino`.

---

## 1. Hardware Bill of Materials (BOM)

| Component | Recommended Model | Interface | Operating Voltage |
| :--- | :--- | :--- | :--- |
| **Microcontroller** | ESP32 DevKit V1 (30-pin or 38-pin) | Micro-USB / USB-C | 5V via USB (3.3V logic) |
| **Soil pH Sensor** | Analog pH Sensor kit (DFRobot SEN0161 or pH-4502C) | Analog (0–3.3V) | 5V / 3.3V |
| **Soil Moisture Sensor** | Capacitive Soil Moisture Sensor v1.2 / v2.0 | Analog (0–3.3V) | 3.3V |
| **Soil Temperature Sensor**| DS18B20 Waterproof Probe | OneWire (Digital) | 3.3V – 5.0V |
| **Soil EC Sensor** | Analog Electrical Conductivity Sensor Probe | Analog (0–3.3V) | 3.3V – 5.0V |
| **Resistor** | 4.7 kΩ (Yellow-Purple-Red) | Pull-up | DS18B20 Data Line |
| **Breadboard & Jumpers** | Standard breadboard with M-M & M-F jumper wires | — | — |

> [!IMPORTANT]
> **Why Capacitive Soil Moisture?** Avoid cheap resistive fork sensors with exposed copper traces; they corrode rapidly due to electrolysis. Capacitive sensors measure dielectric permittivity without bare metal electrolysis.
>
> **3.3V ADC Safety:** ESP32 ADC1 inputs are rated for **0–3.3V max**. If a pH or EC interface board is powered from `5V (VIN)`, verify via multimeter or voltage divider that its analog signal output never exceeds `3.3V`.

---

## 2. Wiring Diagram & Pin Connections

### Pin Assignment Table (Matches `SoilSense_ESP32.ino`)

| Firmware Constant | Sensor / Function | Sensor Pin | ESP32 Pin | Notes |
| :--- | :--- | :--- | :--- | :--- |
| `PIN_PH_SENSOR` | **Soil pH Sensor** | VCC / GND / PO | 5V (or 3V3) / GND / **GPIO 34** (`ADC1_CH6`) | Input-only ADC1 pin (ensure PO ≤ 3.3V) |
| `PIN_MOISTURE_SENSOR` | **Capacitive Moisture** | VCC / GND / AOUT | 3V3 / GND / **GPIO 35** (`ADC1_CH7`) | Input-only ADC1 pin |
| `PIN_EC_SENSOR` | **Analog EC Probe** | VCC / GND / AOUT | 3V3 (or 5V) / GND / **GPIO 32** (`ADC1_CH4`) | EC voltage signal (`mS/cm`) |
| `PIN_ONEWIRE_TEMP` | **DS18B20 Temperature** | VDD (Red) / GND (Black) / DATA (Yellow/White) | 3V3 / GND / **GPIO 4** | Connect **4.7 kΩ** pull-up resistor between `3V3` and `DATA` |
| `PIN_STATUS_LED` | **On-Board Status LED** | — | **GPIO 2** | Active transmission & diagnostic error blinks |

> [!NOTE]
> - **ADC1 vs. ADC2:** Always use **ADC1** pins (`GPIO 32, 33, 34, 35, 36, 39`) for analog probes. **ADC2** channels are disabled while ESP32 WiFi is active.
> - **Unused Analog Channels:** If you deploy without one of the analog probes (e.g., EC not connected), tie that unused ADC pin (`PIN_EC_SENSOR` = `GPIO 32`) directly to **GND** rather than leaving it floating. The firmware's rail-fault detector (`rawAdc <= 5`) will automatically send `null` for that channel.

---

## 3. Arduino IDE Setup & Flashing

1. **Install Arduino IDE** (version 2.x recommended).
2. **Add ESP32 Board Support**:
   - Open `File` > `Preferences`.
   - In *Additional Boards Manager URLs*, add:
     `https://raw.githubusercontent.com/espressif/arduino-esp32/gh-pages/package_esp32_index.json`
   - Open `Tools` > `Board` > `Boards Manager`, search for `esp32` by Espressif Systems, and click **Install** (supports both Core v2.x / ESP-IDF 4.x and Core v3.x / ESP-IDF 5.x).
3. **Install Required Libraries**:
   - Open `Tools` > `Manage Libraries...` and install:
     - `OneWire` by Jim Studt, Paul Stoffregen
     - `DallasTemperature` by Miles Burton
   - (`WiFi`, `WiFiClientSecure`, `HTTPClient`, and `esp_task_wdt` are built into the ESP32 Arduino Core.)
4. **Open Firmware**:
   - Open `firmware/SoilSense_ESP32.ino`.
5. **Upload**:
   - Select board: `Tools` > `Board` > `esp32` > `ESP32 Dev Module`.
   - Select COM port: `Tools` > `Port` > `COMx`.
   - Click **Upload**, then open `Tools` > `Serial Monitor` at **115200 baud**.

---

## 4. Network, Credentials & TLS Configuration

Before flashing, edit Section 1 (`NETWORK, TLS & API CONFIGURATION`) in `firmware/SoilSense_ESP32.ino`:

### A. Device Identity, Sample Target & Credentials

```cpp
const char* WIFI_SSID     = "Your_WiFi_Name";
const char* WIFI_PASSWORD = "Your_WiFi_Password";

const char* SERVER_URL    = "https://soilsense.example.com/api/v1/readings";
const char* API_TOKEN     = "your-provisioned-device-bearer-token";

const char* SAMPLE_ID     = "SS-2025-018";
const char* DEVICE_UID    = "ESP32-01";
```

| Constant | What to Set | Where It Matches in SoilSense |
| :--- | :--- | :--- |
| `DEVICE_UID` | Unique hardware identifier (e.g., `ESP32-01`) | Matches `iot_devices.device_uid` (transmitted in the JSON `"device_id"` field; mismatch returns HTTP `403 DEVICE_IDENTITY_MISMATCH`). |
| `API_TOKEN` | Secret device Bearer token for `DEVICE_UID` | Verified via `Authorization: Bearer <API_TOKEN>` against `iot_devices.api_token_hash` (missing/invalid returns HTTP `401`). Never commit live tokens to Git. |
| `SAMPLE_ID` | Target sample code assigned to this device | Matches `soil_samples.sample_code` owned by the same device/user (unknown returns HTTP `404`; unowned returns `403`). |

> [!WARNING]
> The firmware refuses to transmit and logs `[ERROR]` / `[WARN]` in Serial Monitor if `WIFI_SSID`, `WIFI_PASSWORD`, `API_TOKEN` (`REPLACE_WITH_DEVICE_API_TOKEN`), or `SERVER_URL` (`https://your-soilsense-host.example/api/v1/readings`) remain set to placeholder strings.

### B. HTTPS TLS (`SOILSENSE_ROOT_CA`) vs. Local LAN HTTP Flag

By default, SoilSense firmware enforces **HTTPS TLS certificate verification** using `WiFiClientSecure`:

```cpp
#define SOILSENSE_ALLOW_INSECURE_LOCAL_HTTP 0

const char* SOILSENSE_ROOT_CA = R"EOF(
-----BEGIN CERTIFICATE-----
...paste your server's Root CA PEM certificate here...
-----END CERTIFICATE-----
)EOF";
```

- **Production / Staging HTTPS (`SOILSENSE_ALLOW_INSECURE_LOCAL_HTTP 0`, default):**
  1. Keep `SOILSENSE_ALLOW_INSECURE_LOCAL_HTTP` at `0`.
  2. Set `SERVER_URL` to your `https://.../api/v1/readings` endpoint.
  3. Paste the **Root CA PEM certificate** (for example, Let's Encrypt *ISRG Root X1* or your private reverse-proxy CA root) inside `SOILSENSE_ROOT_CA`. You can inspect your server's chain with:
     ```bash
     openssl s_client -showcerts -connect your-soilsense-host.example:443 </dev/null
     ```
  4. Plaintext `http://` URLs and missing/placeholder `SOILSENSE_ROOT_CA` values are **blocked at runtime** when `SOILSENSE_ALLOW_INSECURE_LOCAL_HTTP` is `0`.

- **Local LAN HTTP Development Only (`SOILSENSE_ALLOW_INSECURE_LOCAL_HTTP 1`):**
  1. When testing locally against `php artisan serve --host=0.0.0.0 --port=8000` over a trusted local WiFi LAN without TLS, change:
     ```cpp
     #define SOILSENSE_ALLOW_INSECURE_LOCAL_HTTP 1
     const char* SERVER_URL = "http://192.168.1.100:8000/api/v1/readings";
     ```
     *(Find your host LAN IP with `ipconfig` on Windows or `ip addr` on Linux.)*
  2. At boot, the firmware prints `[WARN] SOILSENSE_ALLOW_INSECURE_LOCAL_HTTP=1 enabled (DEV ONLY)`. **Always revert this flag back to `0` before field deployment.**

---

## 5. Sensor Calibration Instructions

All SoilSense measurements use standard units enforced by `StoreSensorReadingApiRequest`:
- **pH:** `0.0 – 14.0`
- **Moisture:** `0.0 – 100.0 % VWC`
- **Temperature:** `-10.0 – 60.0 °C`
- **Electrical Conductivity (EC):** `0.0 – 30.0 mS/cm` (note: **1 mS/cm = 1 dS/m = 1,000 µS/cm**)

### 1. Capacitive Soil Moisture Sensor (`AIR_VALUE`, `WATER_VALUE`)
1. Hold the dry sensor blade in open air and observe the ADC count (or temporarily print `analogRead(PIN_MOISTURE_SENSOR)`). Set `AIR_VALUE` (default `3200`).
2. Submerge the sensor blade in clean water **only up to the printed depth line** (never wet the top PCB electronics) and note the reading. Set `WATER_VALUE` (default `1350`).
3. Verify Serial Monitor reads ~`0.0 %` in dry air and ~`100.0 %` submerged.

### 2. Soil pH Sensor (`PH_SLOPE`, `PH_OFFSET`)
1. Rinse the glass bulb with distilled water and blot gently with clean tissue (do not rub).
2. Submerge into **pH 6.86** (or **7.00**) buffer solution, wait 60 seconds, and record the GPIO 34 voltage $V_{6.86}$ (if your module has a calibration potentiometer, adjust it toward neutral midpoint first).
3. Rinse with distilled water, submerge into **pH 4.01** buffer solution, wait 60 seconds, and record voltage $V_{4.01}$.
4. Compute and update Section 3 constants in `SoilSense_ESP32.ino`:
   $$\text{PH\_SLOPE} = \frac{6.86 - 4.01}{V_{6.86} - V_{4.01}}, \qquad \text{PH\_OFFSET} = 6.86 - (\text{PH\_SLOPE} \times V_{6.86})$$
   *(Defaults: `PH_SLOPE = -5.70f`, `PH_OFFSET = 21.34f`.)*

### 3. Electrical Conductivity (EC) Sensor (`EC_ZERO_OFFSET_V`, `EC_CALIBRATION_K`, `mS/cm`)
SoilSense evaluates EC strictly in **`mS/cm`** normalized to **25 °C** (`TEMP_COMP_COEFF = 0.019f`, i.e., 1.9% per °C).

1. **Zero-Point Check (`EC_ZERO_OFFSET_V`):**
   - Rinse the EC probe in distilled/deionized water and shake dry in clean air.
   - Open the Serial Monitor (`115200` baud) and read `[EC Debug] rawAdc=..., voltage=... V` in dry air / distilled water.
   - Set `EC_ZERO_OFFSET_V` to that baseline voltage (typically `0.00f`–`0.05f`; default `0.00f`).
2. **Prepare Known Standard (`1.413 mS/cm`):**
   - Pour fresh **`1.413 mS/cm`** (`1413 µS/cm`) KCl conductivity calibration solution into a clean plastic or glass beaker.
3. **Measure Voltage & Temperature Simultaneously:**
   - Submerge both the EC probe and the DS18B20 temperature probe into the `1.413 mS/cm` solution. Swirl gently to dislodge any trapped air bubbles around the electrodes and wait **30–60 seconds** for thermal equilibrium.
   - From the Serial Monitor, record:
     - `[EC Debug] voltage = V_std` (in Volts)
     - `-> Temperature: T °C`
4. **Compute Temperature-Compensated Factor & `EC_CALIBRATION_K`:**
   $$\text{tempComp} = 1.0 + 0.019 \times (T - 25.0)$$
   $$\text{EC\_CALIBRATION\_K} = \frac{1.413 \times \text{tempComp}}{V_{\text{std}} - \text{EC\_ZERO\_OFFSET\_V}}$$
   *Example:* If $V_{\text{std}} = 0.980\text{ V}$, $\text{EC\_ZERO\_OFFSET\_V} = 0.020\text{ V}$, and $T = 27.0\,^\circ\text{C}$:
   $$\text{tempComp} = 1.0 + 0.019 \times 2.0 = 1.038, \qquad \text{EC\_CALIBRATION\_K} = \frac{1.413 \times 1.038}{0.980 - 0.020} \approx 1.528$$
5. **Flash & Verify:**
   - Update `EC_ZERO_OFFSET_V` and `EC_CALIBRATION_K` in `firmware/SoilSense_ESP32.ino`, re-upload, and verify the Serial Monitor prints `~1.41 mS/cm` in the `1.413 mS/cm` standard.
   - Rinse with distilled water before inserting into soil. *(If working with high-salinity soils above `5 mS/cm`, repeat verification with a `12.88 mS/cm` standard.)*

---

## 6. Reliability, Diagnostics & Troubleshooting

### Sensor Fault & Rail Detection (Partial Telemetry Preservation)
Rather than clamping broken probes to extreme valid numbers or letting out-of-range faults trigger HTTP `422` (which drops all 4 sensors in the packet), `SoilSense_ESP32.ino` sends `null` for any faulty channel so the remaining healthy channels are still saved:

| Symptom in Serial Monitor | Root Cause | Firmware Behavior | Hardware Fix |
| :--- | :--- | :--- | :--- |
| `DS18B20 returned 85.0°C power-on-reset sentinel` | First read occurred before temperature conversion finished or after power brownout | Automatically waits **750 ms** and performs **1 clean retry**; if still `85.0°C`, sends `"temperature_c": null` | Check stable 3.3V supply, decoupling capacitor, and **4.7 kΩ** pull-up on GPIO 4 |
| `DS18B20 temperature invalid or disconnected (tempC=-127.00)` | `DEVICE_DISCONNECTED_C` (`-127°C`) or temperature outside `-10.0..60.0°C` | Logs `[WARN]` and sends `"temperature_c": null` | Verify DATA/VDD/GND continuity and 4.7 kΩ pull-up resistor between 3V3 and GPIO 4 |
| `<Sensor> ADC rail fault (rawAdc=0.0)` | Signal pin shorted to `GND` or probe intentionally grounded when unused (`rawAdc <= 5`) | Sends `null` for that sensor instead of saturating (`ph=14.0` / `moisture=100%`) | Reconnect probe signal wire, or leave tied to `GND` if sensor is omitted |
| `<Sensor> ADC rail fault (rawAdc=4095.0)` | Open/floating pin pulled high or saturated `3.3V` output (`rawAdc >= 4090`) | Sends `null` for that sensor instead of clamping (`moisture=0%` / saturated EC) | Check probe power/ground, module potentiometer, and ensure input ≤ 3.3V |

### WiFi Recovery, HTTP Retries & Hardware Watchdog
- **WiFi Resilience (`WiFi.mode(WIFI_STA)` + `WiFi.setAutoReconnect(true)`):** On boot failure or router reboot, `loop()` runs non-blocking exponential backoff reconnection (`5s → 10s → 20s → 40s → 60s` cap, performing a fresh `WiFi.disconnect(false); WiFi.begin(...)` every 3rd attempt) without blocking sensor monitoring or rebooting.
- **HTTP Timeouts & Bounded Retries:** `http.begin(client, SERVER_URL)` uses `5000 ms` connect timeout and `10000 ms` read timeout. Only `200–299` responses log `[SUCCESS]`. Transient `5xx` and negative transport errors retry up to 3 total attempts with `1.5s / 3.0s` backoff; permanent `4xx` errors (`401`, `403`, `404`, `422`) do **not** retry.
- **30-Second Hardware Task Watchdog (`esp_task_wdt`):** Resets the ESP32 automatically if firmware execution ever hangs for more than 30 seconds.

### Status LED (`GPIO 2`) Diagnostic Patterns

| LED Pattern | Meaning |
| :--- | :--- |
| **Alternating toggle (boot)** | Initial WiFi association in progress (up to 10 seconds) |
| **Solid ON during POST, then OFF** | HTTP/HTTPS POST completed with `2xx` `[SUCCESS]` |
| **2 fast blinks** | WiFi offline (reconnect backoff running) or unconfigured placeholder/TLS check blocked send |
| **3 fast blinks** | Permanent HTTP `4xx` error — check `API_TOKEN`, `DEVICE_UID`, `SAMPLE_ID`, or JSON fields in Serial Monitor |
| **4 fast blinks** | Transient `5xx` or network/TLS failure exhausted all 3 attempts — check server health, URL, or `SOILSENSE_ROOT_CA` |
